<?php
// src/Services/SandboxPostContext.php
declare(strict_types=1);

namespace ModerationHub\Services;

/**
 * Contesto del post per la sezione Test: il riassunto è il testo del post fittizio, senza
 * chiamate a Facebook né all'AI. Rispetta licenza e interruttore `post_context`, come in produzione.
 */
class SandboxPostContext extends PostContextService
{
    public function __construct(
        ClaudeService    $claude,
        MetaGraphService $meta,
        LicenseService   $license,
        private readonly ?string $summary,
    ) {
        parent::__construct($claude, $meta, $license);
    }

    public function forPost(array $page, string $platformPostId): ?string
    {
        return $this->isEnabled() ? $this->summary : null;
    }
}
