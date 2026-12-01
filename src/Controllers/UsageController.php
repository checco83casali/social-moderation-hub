<?php
// src/Controllers/UsageController.php
declare(strict_types=1);

namespace ModerationHub\Controllers;

use ModerationHub\Services\ApiUsageService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

/** Costi stimati dell'API Anthropic (solo amministratori). */
class UsageController
{
    // ── GET /api/usage/costs ────────────────────────────────────────
    public function costs(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        if (($request->getAttribute('auth_user')->role ?? '') !== 'admin') {
            return $this->json($response, ['error' => 'Admin required'], 403);
        }
        try {
            return $this->json($response, (new ApiUsageService())->summary(30));
        } catch (\Throwable $e) {
            error_log('[api cost] ' . $e->getMessage());
            return $this->json($response, ['error' => 'Dati non disponibili: verifica che la migrazione 015 sia applicata.'], 503);
        }
    }

    /** @param array<string,mixed> $data */
    private function json(Response $response, array $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_UNICODE));
        return $response->withHeader('Content-Type', 'application/json')->withStatus($status);
    }
}
