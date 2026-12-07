<?php

declare(strict_types=1);

namespace ModerationHub\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Intestazioni di sicurezza sulle risposte servite da PHP (dashboard, API, pagine pubbliche).
 * Sono impostate qui e non solo in .htaccess, perché molte installazioni usano
 * `AllowOverride None` e quel file non viene letto.
 */
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public const HEADERS = [
        'X-Content-Type-Options'  => 'nosniff',
        // Nessun altro sito può incorniciare le pagine (clickjacking su approva/banna).
        'X-Frame-Options'         => 'SAMEORIGIN',
        'Content-Security-Policy' => "frame-ancestors 'self'; object-src 'none'; base-uri 'self'",
        'Referrer-Policy'         => 'strict-origin-when-cross-origin',
        'Permissions-Policy'      => 'camera=(), microphone=(), geolocation=()',
    ];

    /** Solo su HTTPS: il browser da lì in poi rifiuta l'HTTP per un anno. */
    public const HSTS = 'max-age=31536000';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        foreach (self::HEADERS as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }
        if ($request->getUri()->getScheme() === 'https') {
            $response = $response->withHeader('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }
}
