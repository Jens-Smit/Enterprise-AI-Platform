<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Audit\AuditChainVerifier;
use App\Audit\AuditLogger;
use App\Controller\AbstractAppController;
use App\Enum\AuditOutcome;
use App\Enum\Permission;
use App\Repository\AuditLogRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/audit')]
final class AuditController extends AbstractAppController
{
    #[Route('', name: 'admin_audit', methods: ['GET'])]
    public function index(Request $request, AuditLogRepository $logs): Response
    {
        $this->denyUnlessPermission(Permission::AuditRead);
        $filters = $this->filters($request);
        $page = max(1, $request->query->getInt('page', 1));
        $entries = $logs->search($this->tenant()->getId()->toRfc4122(), $filters, $page, 51);

        return $this->render('admin/audit.html.twig', [
            'entries' => \array_slice($entries, 0, 50),
            'hasNext' => \count($entries) > 50,
            'page' => $page,
            'filters' => $filters,
            'outcomes' => AuditOutcome::cases(),
        ]);
    }

    #[Route('/export', name: 'admin_audit_export', methods: ['GET'])]
    public function export(Request $request, AuditLogRepository $logs, AuditLogger $audit): StreamedResponse
    {
        $this->denyUnlessPermission(Permission::AuditRead);
        $tenantId = $this->tenant()->getId()->toRfc4122();
        $filters = $this->filters($request);
        $audit->log('audit.export', context: ['filters' => array_filter($filters)]);

        $response = new StreamedResponse(static function () use ($logs, $tenantId, $filters): void {
            $out = fopen('php://output', 'w');
            if (false === $out) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['id', 'zeit_utc', 'aktion', 'ergebnis', 'akteur_typ', 'akteur', 'ressource_typ', 'ressource_id', 'kontext', 'korrelation', 'hash'], ';', '"', '');
            for ($page = 1; $page <= 200; ++$page) {
                $rows = $logs->search($tenantId, $filters, $page, 500);
                foreach ($rows as $row) {
                    fputcsv($out, [
                        $row->getId(), $row->getCreatedAt()->format('Y-m-d H:i:s'), $row->getAction(), $row->getOutcome(), $row->getActorType(),
                        self::csvSafe((string) $row->getActorLabel()), $row->getResourceType(), $row->getResourceId(),
                        self::csvSafe((string) json_encode($row->getContext(), \JSON_UNESCAPED_UNICODE)), $row->getCorrelationId(), $row->getHash(),
                    ], ';', '"', '');
                }
                if (\count($rows) < 500) {
                    break;
                }
            }
            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="audit-'.date('Y-m-d').'.csv"');

        return $response;
    }

    #[Route('/verify', name: 'admin_audit_verify', methods: ['POST'])]
    public function verify(Request $request, AuditChainVerifier $verifier, AuditLogger $audit): Response
    {
        $this->denyUnlessPermission(Permission::AuditRead);
        $this->requireCsrf($request, 'audit_verify');
        $result = $verifier->verify();
        $audit->log('audit.verify', $result['valid'] ? AuditOutcome::Success : AuditOutcome::Failure, context: ['checked' => $result['checked'], 'brokenAtId' => $result['brokenAtId']]);
        if ($result['valid']) {
            $this->addFlash('success', \sprintf('Integrität bestätigt: %d Einträge der gesamten Hash-Kette sind unverändert.', $result['checked']));
        } else {
            $this->addFlash('error', \sprintf('Integritätsverletzung bei Eintrag %s: %s Bitte den Plattformbetrieb informieren.', $result['brokenAtId'], $result['reason']));
        }

        return $this->redirectToRoute('admin_audit');
    }

    /**
     * Neutralises spreadsheet formula injection in exported free-text cells.
     */
    public static function csvSafe(string $value): string
    {
        return '' !== $value && \in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * @return array{action: string|null, outcome: string|null, actor: string|null}
     */
    private function filters(Request $request): array
    {
        $get = static function (string $key) use ($request): ?string {
            $v = $request->query->get($key);

            return \is_string($v) && '' !== trim($v) ? mb_substr(trim($v), 0, 100) : null;
        };

        return ['action' => $get('action'), 'outcome' => $get('outcome'), 'actor' => $get('actor')];
    }
}
