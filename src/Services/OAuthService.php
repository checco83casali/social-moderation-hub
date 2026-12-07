<?php
// src/Services/OAuthService.php
declare(strict_types=1);

namespace ModerationHub\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use League\OAuth2\Client\Provider\Google;
use League\OAuth2\Client\Provider\Facebook;
use TheNetworg\OAuth2\Client\Provider\Azure;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Handles OAuth2 login via Google, Meta (Facebook), and Microsoft.
 * Issues signed JWT session tokens after successful login.
 */
class OAuthService
{
    private const JWT_ALGO = 'HS256';

    /**
     * @param array<string,array<string,mixed>> $providers
     */
    public function __construct(
        private readonly string $appUrl,
        private readonly array  $providers, // ['google' => [...], 'meta' => [...], ...]
    ) {}

    // ──────────────────────────────────────────────────────────────────
    // Provider factory
    // ──────────────────────────────────────────────────────────────────

    public function getProvider(string $name): mixed
    {
        $cfg          = $this->providers[$name] ?? throw new \InvalidArgumentException("Unknown provider: {$name}");
        $redirectUri  = "{$this->appUrl}/auth/{$name}/callback";

        return match ($name) {
            'google'    => new Google([
                'clientId'     => $cfg['clientId'],
                'clientSecret' => $cfg['clientSecret'],
                'redirectUri'  => $redirectUri,
                'scopes'       => ['email', 'profile'],
            ]),
            'meta'      => new Facebook([
                'clientId'        => $cfg['clientId'],
                'clientSecret'    => $cfg['clientSecret'],
                'redirectUri'     => $redirectUri,
                'graphApiVersion' => 'v19.0',
            ]),
            'microsoft' => new Azure([
                'clientId'                  => $cfg['clientId'],
                'clientSecret'              => $cfg['clientSecret'],
                'redirectUri'               => $redirectUri,
                'tenant'                    => $_ENV['OAUTH_MICROSOFT_TENANT_ID'] ?? 'common',
                'defaultEndPointVersion'    => '2.0',
                'scopes'                    => ['openid', 'profile', 'email', 'User.Read'],
                'responseMode'              => 'query',
            ]),
            default     => throw new \InvalidArgumentException("Unsupported provider: {$name}"),
        };
    }

    // ──────────────────────────────────────────────────────────────────
    // User upsert & JWT
    // ──────────────────────────────────────────────────────────────────

    /**
     * After successful OAuth callback, upsert the admin user and return a JWT.
     * Only accounts already created by an administrator can log in: the account is found by
     * OAuth identity or, the first time, by email (the OAuth identity is then linked to it, so
     * either login method works). Unknown emails and deactivated accounts are refused.
     *
     * @return array<string,mixed>
     */
    public function handleCallback(string $providerName, string $code, string $state): array
    {
        $provider    = $this->getProvider($providerName);
        $accessToken = $provider->getAccessToken('authorization_code', ['code' => $code]);
        $ownerRaw    = $provider->getResourceOwner($accessToken);

        // Normalize across providers
        $profile = match ($providerName) {
            'google' => [
                'oauth_id'   => $ownerRaw->getId(),
                'name'       => $ownerRaw->getName(),
                'email'      => $ownerRaw->getEmail(),
                'avatar_url' => $ownerRaw->getAvatar(),
            ],
            'meta' => [
                'oauth_id'   => $ownerRaw->getId(),
                'name'       => $ownerRaw->getName(),
                'email'      => $ownerRaw->getEmail(),
                'avatar_url' => null,
            ],
            'microsoft' => [
                'oauth_id'   => $ownerRaw->getId(),
                'name'       => $ownerRaw->getFirstname() . ' ' . $ownerRaw->getLastname(),
                'email'      => $ownerRaw->getEmail(),
                'avatar_url' => null,
            ],
            default => throw new \InvalidArgumentException("Unsupported OAuth provider: {$providerName}"),
        };

        $profile['email'] = trim((string) $profile['email']);
        if ($profile['email'] === '') {
            throw new \RuntimeException('Il provider non ha fornito un indirizzo email: accedi con email e password.');
        }

        // Check domain / allow-list (optional, enforced via env)
        $allowedDomains = array_filter(explode(',', $_ENV['OAUTH_ALLOWED_EMAIL_DOMAINS'] ?? ''));
        if (!empty($allowedDomains)) {
            $emailDomain = substr((string) strrchr($profile['email'], '@'), 1);
            if (!in_array($emailDomain, $allowedDomains, true)) {
                throw new \RuntimeException("Email domain not allowed: {$emailDomain}");
            }
        }

        $now = date('Y-m-d H:i:s');

        // 1. Look up by OAuth identity
        $existing = DB::table('admin_users')
            ->where('oauth_provider', $providerName)
            ->where('oauth_id', $profile['oauth_id'])
            ->first();

        // 2. If not found by OAuth, look for an account created by an admin with the same email
        //    (the OAuth identity is then linked to it, so either login method works).
        if (!$existing) {
            $existing = DB::table('admin_users')
                ->where('email', $profile['email'])
                ->first();

            // Il collegamento per email vale solo se il provider garantisce che l'indirizzo
            // appartiene a chi sta entrando: altrimenti chiunque potrebbe dichiarare l'email di un admin.
            if ($existing && !self::emailIsTrusted(
                $providerName,
                $ownerRaw->toArray(),
                (string) ($_ENV['OAUTH_MICROSOFT_TENANT_ID'] ?? 'common'),
            )) {
                throw new \RuntimeException($providerName === 'microsoft'
                    ? 'Per collegare un account Microsoft serve OAUTH_MICROSOFT_TENANT_ID con l\'ID del tuo tenant (non "common").'
                    : 'Il provider non ha verificato questo indirizzo email.');
            }
        }

        // OAuth vale SOLO per account già creati da un amministratore: nessuna registrazione
        // automatica, nemmeno come moderatore. Gli account disattivati non entrano.
        if (!$existing) {
            throw new \RuntimeException('Nessun account associato a questa email: chiedi a un amministratore di crearlo.');
        }
        if (!(bool) $existing->is_active) {
            throw new \RuntimeException('Account disattivato: contatta un amministratore.');
        }

        $update = [
            'name'          => $profile['name'],
            'avatar_url'    => $profile['avatar_url'] ?? $existing->avatar_url,
            'last_login_at' => $now,
            'updated_at'    => $now,
        ];
        if ($existing->oauth_provider !== $providerName || (string) $existing->oauth_id !== (string) $profile['oauth_id']) {
            // Collega l'identità OAuth all'account esistente
            $update['oauth_provider'] = $providerName;
            $update['oauth_id']       = $profile['oauth_id'];
        }
        DB::table('admin_users')->where('id', $existing->id)->update($update);
        $userId = (int) $existing->id;
        $role   = (string) $existing->role;

        $jwt = $this->issueJwt($userId, $role, $profile['name'], $profile['email']);

        return [
            'token'  => $jwt,
            'user'   => [
                'id'         => $userId,
                'name'       => $profile['name'],
                'email'      => $profile['email'],
                'role'       => $role,
                'avatar_url' => $profile['avatar_url'],
            ],
        ];
    }

    /**
     * Local (username + password) login.
     * Returns a JWT on success, throws on failure.
     *
     * @return array<string,mixed>
     */
    public function loginLocal(string $email, string $password): array
    {
        $user = DB::table('admin_users')
            ->where('email', $email)
            ->where('is_active', 1)
            ->first();

        if (!$user || !$user->password_hash) {
            throw new \RuntimeException('Credenziali non valide.');
        }

        if (!password_verify($password, $user->password_hash)) {
            throw new \RuntimeException('Credenziali non valide.');
        }

        DB::table('admin_users')->where('id', $user->id)->update([
            'last_login_at' => date('Y-m-d H:i:s'),
            'updated_at'    => date('Y-m-d H:i:s'),
        ]);

        $jwt = $this->issueJwt($user->id, $user->role, $user->name, $user->email);

        return [
            'token'                => $jwt,
            'must_change_password' => (bool) ($user->must_change_password ?? false),
            'user'                 => [
                'id'         => $user->id,
                'name'       => $user->name,
                'email'      => $user->email,
                'role'       => $user->role,
                'avatar_url' => $user->avatar_url,
            ],
        ];
    }

    /**
     * Set or update the password for an existing user.
     * Can be called both by the user themselves (from dashboard) and by an admin.
     * Throws if the new password is too short.
     */
    public function setPassword(int $userId, string $newPassword): void
    {
        if (mb_strlen($newPassword) < 8) {
            throw new \RuntimeException('La password deve essere di almeno 8 caratteri.');
        }

        $hash = password_hash($newPassword, PASSWORD_BCRYPT);

        $affected = DB::table('admin_users')
            ->where('id', $userId)
            ->update([
                'password_hash'        => $hash,
                'must_change_password' => 0,
                'updated_at'           => date('Y-m-d H:i:s'),
            ]);

        if (!$affected) {
            throw new \RuntimeException('Utente non trovato.');
        }
    }

    /**
     * Admin: assegna a un utente locale una NUOVA password temporanea (16 caratteri, 128 bit di
     * entropia) e lo obbliga a cambiarla al prossimo accesso. Ritorna la password in chiaro una
     * sola volta: nel database resta solo l'hash.
     *
     * @return array{temp_password: string}
     */
    public function resetPasswordWithTemp(int $userId): array
    {
        $tempPassword = bin2hex(random_bytes(8));
        $affected = DB::table('admin_users')
            ->where('id', $userId)
            ->whereNotNull('password_hash')
            ->update([
                'password_hash'        => password_hash($tempPassword, PASSWORD_BCRYPT),
                'must_change_password' => 1,
                'updated_at'           => date('Y-m-d H:i:s'),
            ]);
        if (!$affected) {
            throw new \RuntimeException('Utente locale non trovato.');
        }
        return ['temp_password' => $tempPassword];
    }

    /**
     * Returns true if the given user already has a local password set.
     */
    public function hasPassword(int $userId): bool
    {
        return (bool) DB::table('admin_users')
            ->where('id', $userId)
            ->value('password_hash');
    }

    /**
     * Create a brand-new local-only user with an auto-generated temporary password (no OAuth).
     * Used by admin to create moderator/supervisor/admin accounts.
     *
     * @return array{user_id: int, temp_password: string}
     */
    public function setPasswordForNewUser(string $name, string $email, string $role): array
    {
        $tempPassword = bin2hex(random_bytes(8)); // 16-char hex, 128-bit entropy
        $hash         = password_hash($tempPassword, PASSWORD_BCRYPT);
        $now          = date('Y-m-d H:i:s');

        $userId = (int) DB::table('admin_users')->insertGetId([
            'name'                 => $name,
            'email'                => $email,
            'password_hash'        => $hash,
            'must_change_password' => 1,
            'role'                 => $role,
            'is_active'            => 1,
            'created_at'           => $now,
            'updated_at'           => $now,
        ]);

        return ['user_id' => $userId, 'temp_password' => $tempPassword];
    }

    /**
     * L'email restituita dal provider è affidabile abbastanza da collegarla a un account esistente?
     * Google: solo con email_verified. Meta: l'API restituisce solo email confermate.
     * Microsoft: l'attributo email non è verificato, quindi si accetta solo da un tenant specifico
     * (con "common", "organizations" o "consumers" chiunque può creare un tenant con qualsiasi email).
     *
     * @param array<mixed> $claims dati grezzi del profilo restituiti dal provider
     */
    public static function emailIsTrusted(string $provider, array $claims, string $microsoftTenant): bool
    {
        return match ($provider) {
            'google'    => filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOL),
            'meta'      => true,
            'microsoft' => !in_array(strtolower(trim($microsoftTenant)), ['', 'common', 'organizations', 'consumers', '9188040d-6c67-4c5b-b112-36a304b66dad'], true),
            default     => false,
        };
    }

    /**
     * Validate a JWT and return its payload, or throw on failure.
     */
    public function verifyJwt(string $token): object
    {
        return JWT::decode($token, new Key($_ENV['APP_SECRET'], self::JWT_ALGO));
    }

    // ──────────────────────────────────────────────────────────────────

    private function issueJwt(int $userId, string $role, string $name, string $email): string
    {
        $ttl     = (int) ($_ENV['SESSION_LIFETIME'] ?? 86400);
        $payload = [
            'iss'  => $_ENV['APP_URL'],
            'iat'  => time(),
            'exp'  => time() + $ttl,
            'sub'  => $userId,
            'role' => $role,
            'name' => $name,
            'email' => $email,
        ];
        return JWT::encode($payload, $_ENV['APP_SECRET'], self::JWT_ALGO);
    }
}