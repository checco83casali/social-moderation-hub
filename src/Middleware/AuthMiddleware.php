<?php
// src/Middleware/AuthMiddleware.php
declare(strict_types=1);

namespace ModerationHub\Middleware;

use ModerationHub\Services\OAuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Validates the Bearer JWT on every protected API request.
 * Attaches the decoded payload to the request as 'auth_user'.
 */
class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly OAuthService $oauth,
        private readonly string       $requiredRole = 'moderator', // 'moderator' | 'admin'
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $authHeader = $request->getHeaderLine('Authorization');

        if (!str_starts_with($authHeader, 'Bearer ')) {
            return $this->unauthorized('Missing authorization header');
        }

        $token = substr($authHeader, 7);

        try {
            $payload = $this->oauth->verifyJwt($token);
        } catch (\Throwable) {
            return $this->unauthorized('Invalid or expired token');
        }

        // Stato attuale dell'account: il database prevale su quanto scritto nel token.
        $payload = $this->oauth->currentSession($payload);
        if ($payload === null) {
            return $this->unauthorized('Session no longer valid');
        }

        $path = rtrim($request->getUri()->getPath(), '/');
        if ($payload->password_change_required
            && !str_ends_with($path, '/api/me') && !str_ends_with($path, '/api/me/password')) {
            return $this->forbidden('Devi prima cambiare la password temporanea.', 'password_change_required');
        }

        // Role check
        $roles = ['moderator' => 1, 'admin' => 2];
        $required = $roles[$this->requiredRole] ?? 1;
        $actual   = $roles[$payload->role ?? 'moderator'] ?? 1;

        if ($actual < $required) {
            return $this->forbidden("Requires {$this->requiredRole} role");
        }

        // Inject into request attributes
        $request = $request->withAttribute('auth_user', $payload);

        return $handler->handle($request);
    }

    private function unauthorized(string $message): Response
    {
        $response = new Response();
        $response->getBody()->write((string) json_encode(['error' => $message]));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(401);
    }

    private function forbidden(string $message, ?string $code = null): Response
    {
        $response = new Response();
        $response->getBody()->write((string) json_encode(array_filter(['error' => $message, 'code' => $code])));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(403);
    }
}
