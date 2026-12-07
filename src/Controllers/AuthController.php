<?php
// src/Controllers/AuthController.php
declare(strict_types=1);

namespace ModerationHub\Controllers;

use ModerationHub\Middleware\AccessGuardMiddleware;
use ModerationHub\Services\LoginThrottle;
use ModerationHub\Services\AuditService;
use ModerationHub\Services\OAuthService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Response;

/**
 * OAuth2 login flow: redirect → callback → JWT
 */
class AuthController
{
    public function __construct(
        private readonly OAuthService $oauth,
    ) {}

    // ── GET /auth/{provider}  ────────────────────────────────────────
    /**
     * Redirect to the OAuth provider.
     *
     * @param array<string,string> $args
     */
    public function redirect(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $providerName = $args['provider'];
        $provider     = $this->oauth->getProvider($providerName);

        $authUrl = $provider->getAuthorizationUrl();
        $_SESSION['oauth2_state'] = $provider->getState();

        return $response
            ->withHeader('Location', $authUrl)
            ->withStatus(302);
    }

    // ── GET /auth/{provider}/callback  ───────────────────────────────
    /**
     * Handle the OAuth callback, issue JWT.
     *
     * @param array<string,string> $args
     */
    public function callback(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $params       = $request->getQueryParams();
        $providerName = $args['provider'];

        // CSRF state check
        $storedState = $_SESSION['oauth2_state'] ?? '';
        unset($_SESSION['oauth2_state']);

        if (empty($params['state']) || !is_string($params['state']) || !hash_equals((string) $storedState, $params['state'])) {
            return $this->error($response, 'Invalid OAuth state (CSRF check failed)', 400);
        }

        if (isset($params['error'])) {
            return $this->error($response, $params['error_description'] ?? $params['error'], 401);
        }

        if (empty($params['code']) || !is_string($params['code'])) {
            return $this->error($response, 'Codice di autorizzazione mancante.', 400);
        }

        try {
            $result = $this->oauth->handleCallback($providerName, $params['code'], $params['state']);
        } catch (\PDOException $e) {
            return $this->internalError($response, $e);
        } catch (\RuntimeException $e) {
            return $this->error($response, $e->getMessage(), 401);
        } catch (\Throwable $e) {
            return $this->internalError($response, $e);
        }

        // JWT nel fragment (#): non arriva a log del server, proxy o header Referer.
        // Il nonce, ripetuto in un cookie di breve durata, dimostra che il login è partito
        // da questo browser: un link preparato da altri con un loro token viene ignorato.
        $token   = urlencode($result['token']);
        $appUrl  = rtrim($_ENV['APP_URL'], '/');
        $nonce   = bin2hex(random_bytes(16));
        $secure  = str_starts_with($appUrl, 'https://') ? '; Secure' : '';
        return $response
            ->withHeader('Location', "{$appUrl}/dashboard.html#token={$token}&n={$nonce}")
            ->withAddedHeader('Set-Cookie', "mh_oauth={$nonce}; Path=/; Max-Age=120; SameSite=Lax{$secure}")
            ->withStatus(302);
    }

    // ── POST /auth/local  ────────────────────────────────────────────
    /** Local login with email + password. Returns JSON { token, user }. */
    public function localLogin(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $body     = (array) $request->getParsedBody();
        $email    = trim((string) ($body['email']    ?? ''));
        $password =       (string) ($body['password'] ?? '');

        if (empty($email) || empty($password)) {
            return $this->error($response, 'Email e password sono obbligatorie.', 400);
        }

        // 5 tentativi falliti per IP + email, 20 per IP, in 15 minuti.
        $throttle = new LoginThrottle();
        $ip       = (new AccessGuardMiddleware())->clientIp($request) ?? 'unknown';
        $ipKey    = 'login-ip|' . $ip;
        $pairKey  = 'login|' . $ip . '|' . mb_strtolower($email);
        $wait     = $throttle->hit($ipKey, 20) ?: $throttle->hit($pairKey, 5);
        if ($wait > 0) {
            return $this->tooManyAttempts($response, $wait);
        }

        try {
            $result = $this->oauth->loginLocal($email, $password);
        } catch (\PDOException $e) {
            return $this->internalError($response, $e);
        } catch (\RuntimeException $e) {
            return $this->error($response, $e->getMessage(), 401);
        }
        $throttle->clear($pairKey);
        $throttle->forgive($ipKey);

        $response->getBody()->write((string) json_encode($result));
        return $response->withHeader('Content-Type', 'application/json');
    }

    // ── GET /api/me  ─────────────────────────────────────────────────
    /** Return current user info from JWT, including whether a local password is set. */
    public function me(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        $response->getBody()->write((string) json_encode([
            'id'           => $auth->sub,
            'name'         => $auth->name,
            'email'        => $auth->email,
            'role'         => $auth->role,
            'has_password' => $this->oauth->hasPassword((int) $auth->sub),
            'must_change_password'     => $this->oauth->mustChangePassword((int) $auth->sub),
            'password_change_required' => (bool) ($auth->password_change_required ?? false),
            'app_version'  => \ModerationHub\Version::CURRENT,
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    // ── POST /api/me/password  ───────────────────────────────────────
    /** Set or change the local password for the currently authenticated user. */
    public function setPassword(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        $body = (array) $request->getParsedBody();

        $newPassword    = (string) ($body['password']         ?? '');
        $confirmPassword = (string) ($body['password_confirm'] ?? '');

        if (empty($newPassword)) {
            return $this->error($response, 'La password non può essere vuota.', 400);
        }
        if ($newPassword !== $confirmPassword) {
            return $this->error($response, 'Le password non coincidono.', 400);
        }

        $userId = (int) $auth->sub;
        // Con un token rubato non si deve poter cambiare la password senza conoscere quella attuale.
        if ($this->oauth->currentPasswordRequired($userId)) {
            $throttle = new LoginThrottle();
            $key      = 'password|' . $userId;
            $wait     = $throttle->hit($key, 5);
            if ($wait > 0) {
                return $this->tooManyAttempts($response, $wait);
            }
            if (!$this->oauth->checkPassword($userId, (string) ($body['current_password'] ?? ''))) {
                return $this->error($response, 'La password attuale non è corretta.', 422);
            }
            $throttle->clear($key);
        }

        try {
            $this->oauth->setPassword($userId, $newPassword);
            $token = $this->oauth->reissueToken($auth);
        } catch (\PDOException $e) {
            return $this->internalError($response, $e);
        } catch (\RuntimeException $e) {
            return $this->error($response, $e->getMessage(), 422);
        }

        $response->getBody()->write((string) json_encode(['ok' => true, 'token' => $token]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    // ── GET /api/users/local  ───────────────────────────────────────
    /** List all local-password users (admin only). */
    public function listLocalUsers(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if ($auth->role !== 'admin') {
            return $this->error($response, 'Accesso negato.', 403);
        }

        $users = \Illuminate\Database\Capsule\Manager::table('admin_users')
            ->whereNotNull('password_hash')
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'last_login_at', 'is_active'])
            ->toArray();

        $response->getBody()->write((string) json_encode(array_values($users)));
        return $response->withHeader('Content-Type', 'application/json');
    }

    // ── POST /api/users/local  ───────────────────────────────────────
    /** Create a new local user (admin only). Returns the one-time temp password. */
    public function createLocalUser(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if ($auth->role !== 'admin') {
            return $this->error($response, 'Accesso negato.', 403);
        }

        $body  = (array) $request->getParsedBody();
        $name  = trim((string) ($body['name']  ?? ''));
        $email = trim((string) ($body['email'] ?? ''));
        $role  =       (string) ($body['role']  ?? 'moderator');

        if (empty($name) || empty($email)) {
            return $this->error($response, 'Nome ed email sono obbligatori.', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->error($response, 'Email non valida.', 400);
        }
        if (!in_array($role, ['admin', 'moderator', 'supervisor'], true)) {
            $role = 'moderator';
        }

        $existing = \Illuminate\Database\Capsule\Manager::table('admin_users')
            ->where('email', $email)->first();
        if ($existing) {
            return $this->error($response, 'Esiste già un account con questa email.', 409);
        }

        try {
            $result = $this->oauth->setPasswordForNewUser($name, $email, $role);
        } catch (\Throwable $e) {
            return $this->error($response, $e->getMessage(), 422);
        }

        AuditService::log($auth, 'user.create', ['details' => ['email' => $email, 'role' => $role]]);

        $response->getBody()->write((string) json_encode([
            'ok'            => true,
            'temp_password' => $result['temp_password'],
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withStatus(201);
    }

    // ── POST /api/users/local/{id}/reset-password  ───────────────────
    /**
     * Admin: genera una password temporanea per un altro utente locale. L'utente dovrà
     * cambiarla al primo accesso. La password è mostrata una sola volta, mai salvata in chiaro.
     *
     * @param array<string,string> $args
     */
    public function resetLocalUserPassword(ServerRequestInterface $request, Response $response, array $args): ResponseInterface
    {
        $auth = $request->getAttribute('auth_user');
        if ($auth->role !== 'admin') {
            return $this->error($response, 'Accesso negato.', 403);
        }

        $targetId = (int) $args['id'];
        if ($targetId === (int) $auth->sub) {
            return $this->error($response, 'Per la tua password usa «Cambia password» dal menù del profilo.', 409);
        }

        $target = \Illuminate\Database\Capsule\Manager::table('admin_users')
            ->where('id', $targetId)
            ->whereNotNull('password_hash')
            ->first(['id', 'name', 'email', 'role']);
        if (!$target) {
            return $this->error($response, 'Utente locale non trovato.', 404);
        }

        try {
            $result = $this->oauth->resetPasswordWithTemp($targetId);
        } catch (\Throwable $e) {
            return $this->error($response, $e->getMessage(), 422);
        }

        AuditService::log($auth, 'user.password_reset', ['details' => ['user_id' => $targetId, 'email' => $target->email, 'role' => $target->role]]);

        $response->getBody()->write((string) json_encode([
            'ok'            => true,
            'email'         => $target->email,
            'temp_password' => $result['temp_password'],
        ]));
        return $response->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }

    // ── GET /auth/providers  ─────────────────────────────────────────
    /** Public: returns which OAuth providers are configured (no credentials exposed). */
    public function providers(ServerRequestInterface $request, Response $response): ResponseInterface
    {
        $configured = [
            'google'    => !empty($_ENV['OAUTH_GOOGLE_CLIENT_ID'])    && !empty($_ENV['OAUTH_GOOGLE_CLIENT_SECRET']),
            'meta'      => !empty($_ENV['OAUTH_META_CLIENT_ID'])      && !empty($_ENV['OAUTH_META_CLIENT_SECRET']),
            'microsoft' => !empty($_ENV['OAUTH_MICROSOFT_CLIENT_ID']) && !empty($_ENV['OAUTH_MICROSOFT_CLIENT_SECRET']),
        ];
        $response->getBody()->write((string) json_encode($configured));
        return $response->withHeader('Content-Type', 'application/json');
    }

    private function tooManyAttempts(Response $response, int $wait): ResponseInterface
    {
        $minutes = (int) ceil($wait / 60);
        return $this->error($response, "Troppi tentativi. Riprova tra {$minutes} minuti.", 429)
            ->withHeader('Retry-After', (string) $wait);
    }

    /** I dettagli vanno nel log, mai al client. */
    private function internalError(Response $response, \Throwable $e): ResponseInterface
    {
        error_log('Auth: ' . $e::class . ': ' . $e->getMessage());
        return $this->error($response, 'Errore interno. Riprova più tardi.', 500);
    }

    private function error(Response $response, string $message, int $status): ResponseInterface
    {
        $response->getBody()->write((string) json_encode(['error' => $message]));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}