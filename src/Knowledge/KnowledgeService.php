<?php

declare(strict_types=1);

namespace App\Knowledge;

use App\Audit\AuditActor;
use App\Audit\AuditLogger;
use App\Entity\Agent;
use App\Entity\Document;
use App\Entity\KnowledgeBase;
use App\Entity\KnowledgeProposal;
use App\Entity\OrgUnit;
use App\Entity\User;
use App\Enum\DataCategory;
use App\Message\IndexDocument;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Use cases of the knowledge module. Authorization is checked by the callers
 * (controllers via voters, tools via ToolContext); this service enforces tenant
 * consistency and records audit events.
 */
class KnowledgeService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UploadPolicy $uploadPolicy,
        private readonly DocumentStorageInterface $storage,
        private readonly ChunkStore $chunks,
        private readonly MessageBusInterface $bus,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param iterable<OrgUnit> $restrictedUnits
     */
    public function upload(User $user, KnowledgeBase $kb, UploadedFile $file, ?string $title, iterable $restrictedUnits = []): Document
    {
        $this->assertTenant($user, $kb);
        $info = $this->uploadPolicy->validate($file);
        $original = UploadPolicy::sanitizeFilename($file->getClientOriginalName());
        $stored = $this->storage->store($kb->getTenant(), $file->getPathname());

        $document = new Document($kb, '' !== trim((string) $title) ? trim((string) $title) : $original, Document::SOURCE_UPLOAD, $user);
        $document->attachFile($original, $info['mime'], $stored['path'], $stored['sha256'], $stored['size']);
        $this->applyRestrictions($document, $restrictedUnits);
        $this->em->persist($document);
        $this->em->flush();

        $this->audit->log('knowledge.document.upload', resourceType: 'document', resourceId: $document->getId()->toRfc4122(), context: [
            'knowledgeBase' => $kb->getId()->toRfc4122(), 'mime' => $info['mime'], 'size' => $stored['size'], 'sha256' => $stored['sha256'],
        ], tenant: $kb->getTenant(), actor: AuditActor::user($user));
        $this->dispatchIndexing($document);

        return $document;
    }

    /**
     * @param iterable<OrgUnit> $restrictedUnits
     */
    public function createEntry(User $user, KnowledgeBase $kb, string $title, string $content, iterable $restrictedUnits = []): Document
    {
        $this->assertTenant($user, $kb);
        $document = new Document($kb, $title, Document::SOURCE_MANUAL, $user);
        $document->setContent($content);
        $this->applyRestrictions($document, $restrictedUnits);
        $this->em->persist($document);
        $this->em->flush();
        $this->audit->log('knowledge.document.create', resourceType: 'document', resourceId: $document->getId()->toRfc4122(), context: ['knowledgeBase' => $kb->getId()->toRfc4122()], tenant: $kb->getTenant(), actor: AuditActor::user($user));
        $this->dispatchIndexing($document);

        return $document;
    }

    public function updateEntry(User $user, Document $document, string $title, string $content): void
    {
        $this->assertTenant($user, $document->getKnowledgeBase());
        if (Document::SOURCE_UPLOAD === $document->getSourceType()) {
            throw new \DomainException('Hochgeladene Dateien können nicht bearbeitet werden. Bitte neue Version hochladen.');
        }
        $document->setTitle($title);
        $document->setContent($content);
        $document->incrementVersion();
        $document->markPending();
        $this->em->flush();
        $this->audit->log('knowledge.document.update', resourceType: 'document', resourceId: $document->getId()->toRfc4122(), context: ['version' => $document->getVersion()], tenant: $document->getTenant(), actor: AuditActor::user($user));
        $this->dispatchIndexing($document);
    }

    public function revoke(User $user, Document $document): void
    {
        $this->assertTenant($user, $document->getKnowledgeBase());
        $document->revoke($user);
        $this->chunks->deleteForDocument($document);
        $this->em->flush();
        $this->audit->log('knowledge.document.revoke', resourceType: 'document', resourceId: $document->getId()->toRfc4122(), tenant: $document->getTenant(), actor: AuditActor::user($user));
    }

    public function restore(User $user, Document $document): void
    {
        $this->assertTenant($user, $document->getKnowledgeBase());
        $document->restore();
        $this->em->flush();
        $this->audit->log('knowledge.document.restore', resourceType: 'document', resourceId: $document->getId()->toRfc4122(), tenant: $document->getTenant(), actor: AuditActor::user($user));
        $this->dispatchIndexing($document);
    }

    public function reindex(User $user, Document $document): void
    {
        $this->assertTenant($user, $document->getKnowledgeBase());
        if ($document->isRevoked()) {
            throw new \DomainException('Widerrufene Dokumente werden nicht indexiert.');
        }
        $document->markPending();
        $this->em->flush();
        $this->dispatchIndexing($document);
    }

    public function reindexKnowledgeBase(KnowledgeBase $kb): int
    {
        $count = 0;
        foreach ($this->em->getRepository(Document::class)->findBy(['knowledgeBase' => $kb]) as $document) {
            if ($document->isRevoked()) {
                continue;
            }
            $document->markPending();
            ++$count;
        }
        $this->em->flush();
        foreach ($this->em->getRepository(Document::class)->findBy(['knowledgeBase' => $kb]) as $document) {
            if (!$document->isRevoked()) {
                $this->dispatchIndexing($document);
            }
        }

        return $count;
    }

    public function delete(User $user, Document $document): void
    {
        $this->assertTenant($user, $document->getKnowledgeBase());
        $id = $document->getId()->toRfc4122();
        $path = $document->getStoragePath();
        $this->chunks->deleteForDocument($document);
        $this->em->remove($document);
        $this->em->flush();
        if (null !== $path) {
            $this->storage->delete($path);
        }
        $this->audit->log('knowledge.document.delete', resourceType: 'document', resourceId: $id, tenant: $document->getTenant(), actor: AuditActor::user($user));
    }

    /**
     * Deletes a knowledge base with all documents, chunks and stored files.
     */
    public function deleteKnowledgeBase(User $user, KnowledgeBase $kb): void
    {
        $this->assertTenant($user, $kb);
        $id = $kb->getId()->toRfc4122();
        $paths = [];
        foreach ($this->em->getRepository(Document::class)->findBy(['knowledgeBase' => $kb]) as $document) {
            if (null !== $document->getStoragePath()) {
                $paths[] = $document->getStoragePath();
            }
            $this->chunks->deleteForDocument($document);
            $this->em->remove($document);
        }
        foreach ($this->em->getRepository(KnowledgeProposal::class)->findBy(['knowledgeBase' => $kb]) as $proposal) {
            $this->em->remove($proposal);
        }
        $this->em->remove($kb);
        $this->em->flush();
        foreach ($paths as $path) {
            $this->storage->delete($path);
        }
        $this->audit->log('knowledge.base.delete', resourceType: 'knowledge_base', resourceId: $id, context: ['documents' => \count($paths)], tenant: $kb->getTenant(), actor: AuditActor::user($user));
    }

    public function propose(KnowledgeBase $kb, string $title, string $content, DataCategory $category, ?User $user, ?Agent $agent, ?string $origin): KnowledgeProposal
    {
        if (null !== $user) {
            $this->assertTenant($user, $kb);
        }
        $proposal = new KnowledgeProposal($kb, $title, $content, $category, $user, $agent, $origin);
        $this->em->persist($proposal);
        $this->em->flush();
        $this->audit->log(
            'knowledge.proposal.create',
            resourceType: 'knowledge_proposal',
            resourceId: $proposal->getId()->toRfc4122(),
            context: ['knowledgeBase' => $kb->getId()->toRfc4122(), 'category' => $category->value, 'origin' => $origin],
            tenant: $kb->getTenant(),
            actor: null !== $agent ? AuditActor::agent($agent, $user) : null,
        );

        return $proposal;
    }

    public function approveProposal(User $reviewer, KnowledgeProposal $proposal, ?string $editedContent, ?string $comment): Document
    {
        $this->assertTenant($reviewer, $proposal->getKnowledgeBase());
        $kb = $proposal->getKnowledgeBase();
        if ($proposal->getDataCategory()->isSensitive() && !$kb->getDataCategory()->isSensitive()) {
            throw new \DomainException(\sprintf('Der Vorschlag ist als "%s" eingestuft, die Wissensdatenbank "%s" aber als "%s". Passen Sie zuerst die Einstufung der Wissensdatenbank an.', $proposal->getDataCategory()->label(), $kb->getName(), $kb->getDataCategory()->label()));
        }
        if (null !== $editedContent && '' !== trim($editedContent)) {
            $proposal->setContent(trim($editedContent));
        }
        $document = new Document($proposal->getKnowledgeBase(), $proposal->getTitle(), Document::SOURCE_PROPOSAL, $reviewer);
        $document->setContent($proposal->getContent());
        $proposal->approve($reviewer, $document, $comment);
        $this->em->persist($document);
        $this->em->flush();
        $this->audit->log('knowledge.proposal.approve', resourceType: 'knowledge_proposal', resourceId: $proposal->getId()->toRfc4122(), context: ['document' => $document->getId()->toRfc4122()], tenant: $proposal->getTenant(), actor: AuditActor::user($reviewer));
        $this->dispatchIndexing($document);

        return $document;
    }

    public function rejectProposal(User $reviewer, KnowledgeProposal $proposal, ?string $comment): void
    {
        $this->assertTenant($reviewer, $proposal->getKnowledgeBase());
        $proposal->reject($reviewer, $comment);
        $this->em->flush();
        $this->audit->log('knowledge.proposal.reject', resourceType: 'knowledge_proposal', resourceId: $proposal->getId()->toRfc4122(), tenant: $proposal->getTenant(), actor: AuditActor::user($reviewer));
    }

    /**
     * Replaces the document-level access restriction. Takes effect immediately for
     * retrieval because the ACL is evaluated in SQL at query time (no re-indexing needed).
     *
     * @param iterable<OrgUnit> $units empty = every reader of the knowledge base
     */
    public function updateRestrictions(User $user, Document $document, iterable $units): void
    {
        $this->assertTenant($user, $document->getKnowledgeBase());
        $document->getRestrictedUnits()->clear();
        $this->applyRestrictions($document, $units);
        $this->em->flush();
        $this->audit->log('knowledge.document.restrict', resourceType: 'document', resourceId: $document->getId()->toRfc4122(), context: [
            'units' => array_values(array_map(static fn (OrgUnit $u): string => $u->getId()->toRfc4122(), $document->getRestrictedUnits()->toArray())),
        ], tenant: $document->getTenant(), actor: AuditActor::user($user));
    }

    private function dispatchIndexing(Document $document): void
    {
        $this->bus->dispatch(new IndexDocument($document->getId()->toRfc4122(), $document->getTenant()->getId()->toRfc4122()));
    }

    /**
     * @param iterable<OrgUnit> $units
     */
    private function applyRestrictions(Document $document, iterable $units): void
    {
        foreach ($units as $unit) {
            if (!$unit->getTenant()->getId()->equals($document->getTenant()->getId())) {
                throw new \DomainException('Cross-tenant restriction.');
            }
            if (!$document->getRestrictedUnits()->contains($unit)) {
                $document->getRestrictedUnits()->add($unit);
            }
        }
    }

    private function assertTenant(User $user, KnowledgeBase $kb): void
    {
        if (!$user->belongsTo($kb->getTenant())) {
            throw new \DomainException('Cross-tenant access denied.');
        }
    }
}
