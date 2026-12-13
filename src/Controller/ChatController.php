<?php

declare(strict_types=1);

namespace App\Controller;

use App\Agent\AgentRuntimeResolver;
use App\Ai\LlmException;
use App\Chat\ChatService;
use App\Entity\Conversation;
use App\Repository\AgentRepository;
use App\Repository\ConversationRepository;
use App\Security\Voter\AppVoter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Private conversations. Only the owner can read or write a conversation;
 * inspection by administrators happens exclusively via Admin\ConversationInspectController.
 */
#[Route('/chat')]
final class ChatController extends AbstractAppController
{
    public function __construct(
        private readonly ChatService $chat,
        private readonly ConversationRepository $conversations,
    ) {
    }

    #[Route('', name: 'app_chat_index', methods: ['GET'])]
    public function index(AgentRepository $agents): Response
    {
        $user = $this->member();
        $usable = array_values(array_filter($agents->findPublished($user->requireTenant()), fn ($a): bool => $this->isGranted(AppVoter::AGENT_USE, $a)));

        return $this->render('chat/index.html.twig', [
            'agents' => $usable,
            'conversations' => $this->conversations->findForUser($user, 200),
        ]);
    }

    #[Route('/start/{agentId}', name: 'app_chat_start', methods: ['POST'])]
    public function start(Request $request, string $agentId, AgentRepository $agents): Response
    {
        $this->requireCsrf($request, 'chat_start');
        $agent = $this->findOr404($agents, $agentId);
        $this->denyAccessUnlessGranted(AppVoter::AGENT_USE, $agent);
        $conversation = $this->chat->start($this->member(), $agent, false);

        return $this->redirectToRoute('app_chat_show', ['id' => $conversation->getId()]);
    }

    #[Route('/{id}', name: 'app_chat_show', methods: ['GET'])]
    public function show(string $id, AgentRuntimeResolver $resolver): Response
    {
        $conversation = $this->ownConversation($id);
        $provider = null;
        try {
            $provider = $resolver->forConversation($conversation)->model->getProvider();
        } catch (LlmException) {
            // Shown as "currently unavailable" in the view; sending will report the reason.
        }

        return $this->render('chat/show.html.twig', [
            'conversation' => $conversation,
            'maxChars' => ChatService::MAX_INPUT_CHARS,
            'writable' => $this->isWritable($conversation),
            'provider' => $provider,
            'conversations' => $this->conversations->findForUser($this->member(), 50),
        ]);
    }

    #[Route('/{id}/messages', name: 'app_chat_send', methods: ['POST'])]
    public function send(
        Request $request,
        string $id,
        #[Autowire(service: 'limiter.chat_message')] RateLimiterFactory $chatMessageLimiter,
    ): Response {
        $conversation = $this->ownConversation($id);
        $this->requireCsrf($request, 'chat_send');
        $wantsJson = 'json' === $request->getPreferredFormat() || str_contains((string) $request->headers->get('Accept'), 'application/json');

        $error = null;
        $reply = null;
        $limit = $chatMessageLimiter->create($this->member()->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            $error = 'Zu viele Nachrichten in kurzer Zeit. Bitte warten Sie einen Moment.';
        } elseif (!$this->isWritable($conversation)) {
            $error = 'Sie können diesen Agenten derzeit nicht verwenden.';
        } else {
            try {
                $reply = $this->chat->send($conversation, $this->member(), (string) $request->request->get('message'));
            } catch (\DomainException|\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        if ($wantsJson) {
            if (null !== $error) {
                return new JsonResponse(['error' => $error], $limit->isAccepted() ? 422 : 429);
            }
            $count = $conversation->getMessages()->count();
            $messages = $conversation->getMessages()->slice(max(0, $count - 2));

            return new JsonResponse(['html' => $this->renderView('chat/_messages.html.twig', ['messages' => $messages])]);
        }
        if (null !== $error) {
            $this->addFlash('error', $error);
        }

        return $this->redirectToRoute('app_chat_show', ['id' => $conversation->getId(), '_fragment' => 'ende']);
    }

    /**
     * Server-Sent-Events variant of {@see self::send()}: streams the answer tokens while
     * the agent is generating. Events: "delta" (text chunk), "tool" (tool activity) and
     * "done" (final message html; the streamed bubble is replaced by it). Validation and
     * transport errors are reported as "error".
     */
    #[Route('/{id}/stream', name: 'app_chat_stream', methods: ['POST'])]
    public function streamMessage(
        Request $request,
        string $id,
        #[Autowire(service: 'limiter.chat_message')] RateLimiterFactory $chatMessageLimiter,
    ): Response {
        $conversation = $this->ownConversation($id);
        $this->requireCsrf($request, 'chat_send');

        $limit = $chatMessageLimiter->create($this->member()->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            return new JsonResponse(['error' => 'Zu viele Nachrichten in kurzer Zeit. Bitte warten Sie einen Moment.'], 429);
        }
        if (!$this->isWritable($conversation)) {
            return new JsonResponse(['error' => 'Sie können diesen Agenten derzeit nicht verwenden.'], 422);
        }

        $message = (string) $request->request->get('message');
        $send = function () use ($conversation, $message): \Generator {
            return $this->chat->sendStream($conversation, $this->member(), $message);
        };
        $render = fn (array $messages): string => $this->renderView('chat/_messages.html.twig', ['messages' => $messages]);
        $emit = static function (string $event, array $data): void {
            echo 'event: '.$event."\n".'data: '.json_encode($data, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n\n";
            if (ob_get_length() > 0) {
                @ob_flush();
            }
            flush();
        };

        return new StreamedResponse(static function () use ($send, $render, $emit): void {
            $events = 0;
            try {
                $stream = $send();
                foreach ($stream as $event) {
                    if ('delta' === $event['type']) {
                        $emit('delta', ['text' => $event['text']]);
                        ++$events;
                    } elseif ('tool' === $event['type']) {
                        $emit('tool', ['tool' => $event['tool'], 'status' => $event['status']]);
                    }
                }
                $result = $stream->getReturn();
            } catch (\DomainException|\InvalidArgumentException $e) {
                $emit('error', ['message' => $e->getMessage()]);

                return;
            }

            // Only the final message: the user message is rendered client-side while
            // the request is still in flight, so it never appears twice.
            $emit('done', [
                'html' => $render([$result]),
                'role' => $result->getRole()->value,
                'deltas' => $events,
            ]);
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    #[Route('/{id}/delete', name: 'app_chat_delete', methods: ['POST'])]
    public function delete(Request $request, string $id): Response
    {
        $conversation = $this->ownConversation($id);
        $this->requireCsrf($request, 'chat_delete');
        $test = $conversation->isTest();
        $agentId = $conversation->getAgent()->getId();
        $this->chat->delete($conversation, $this->member());
        $this->addFlash('success', 'Die Unterhaltung wurde gelöscht.');

        return $test ? $this->redirectToRoute('app_agent_show', ['id' => $agentId]) : $this->redirectToRoute('app_chat_index');
    }

    private function ownConversation(string $id): Conversation
    {
        $conversation = $this->findOr404($this->conversations, $id);
        // Foreign conversations answer with 404 (not 403) to avoid leaking their existence.
        if (!$this->isGranted(AppVoter::CONVERSATION_OWNER, $conversation)) {
            throw $this->createNotFoundException();
        }

        return $conversation;
    }

    private function isWritable(Conversation $conversation): bool
    {
        $agent = $conversation->getAgent();

        return $conversation->isTest()
            ? $this->isGranted(AppVoter::AGENT_TEST, $agent)
            : $this->isGranted(AppVoter::AGENT_USE, $agent);
    }
}
