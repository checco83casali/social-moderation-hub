<?php
// src/Config/container.php
declare(strict_types=1);

use DI\ContainerBuilder;
use Monolog\Logger;
use ModerationHub\Services\ModerationService;
use ModerationHub\Services\ClaudeService;
use ModerationHub\Services\MetaGraphService;
use ModerationHub\Services\BanService;
use ModerationHub\Services\OAuthService;
use ModerationHub\Services\LicenseService;
use ModerationHub\Services\ApiUsageService;
use Illuminate\Database\Capsule\Manager as Capsule;

return function (ContainerBuilder $builder) {

    $builder->addDefinitions([

        // ── Database (Eloquent via Illuminate) ─────────────────────────
        'db' => function () {
            $capsule = new Capsule;
            $capsule->addConnection([
                'driver'    => 'mysql',
                'host'      => $_ENV['DB_HOST'],
                'port'      => $_ENV['DB_PORT'] ?? 3306,
                'database'  => $_ENV['DB_DATABASE'],
                'username'  => $_ENV['DB_USERNAME'],
                'password'  => $_ENV['DB_PASSWORD'],
                'charset'   => $_ENV['DB_CHARSET'] ?? 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix'    => '',
            ]);
            $capsule->setAsGlobal();
            $capsule->bootEloquent();
            return $capsule;
        },

        // ── Logger ─────────────────────────────────────────────────────
        Logger::class => function () {
            $log = new Logger('moderation-hub');
            // Un file al giorno, conservati 14 giorni. 0664: lo scrivono sia il web sia i cron.
            // WhatFailureGroupHandler: un log non scrivibile non deve mai interrompere la moderazione.
            $log->pushHandler(new \Monolog\Handler\WhatFailureGroupHandler([
                new \Monolog\Handler\RotatingFileHandler(__DIR__ . '/../../logs/app.log', 14, Logger::INFO, true, 0664),
            ]));
            return $log;
        },

        // ── Services ───────────────────────────────────────────────────
        ClaudeService::class => function (\DI\Container $c) {
            // DB-first: read from app_settings if already bootstrapped (runtime overrides)
            // Falls back to .env defaults if the table doesn't exist yet
            $haikuThreshold  = (float) ($_ENV['HAIKU_CONFIDENCE_THRESHOLD']  ?? 0.80);
            $sonnetThreshold = (float) ($_ENV['SONNET_CONFIDENCE_THRESHOLD'] ?? 0.70);
            // Modelli e livello di ragionamento: impostazioni > .env > predefiniti
            $ai = [
                'ai_model_fast'  => ($_ENV['CLAUDE_MODEL_FAST'] ?? '') ?: ClaudeService::DEFAULT_MODEL_FAST,
                'ai_model_deep'  => ($_ENV['CLAUDE_MODEL_DEEP'] ?? '') ?: ClaudeService::DEFAULT_MODEL_DEEP,
                'ai_effort_fast' => 'medium',
                'ai_effort_deep' => 'medium',
                'ai_prompt_cache'     => '0',
                'ai_prompt_cache_ttl' => '5m',
            ];
            try {
                foreach (\Illuminate\Database\Capsule\Manager::table('app_settings')
                    ->whereIn('key', array_keys($ai))->pluck('value', 'key') as $k => $v) {
                    if (trim((string) $v) !== '') $ai[$k] = trim((string) $v);
                }
            } catch (\Throwable) { /* tabella non ancora migrata */ }
            try {
                $h = \Illuminate\Database\Capsule\Manager::table('app_settings')
                    ->where('key', 'haiku_confidence_threshold')->value('value');
                $s = \Illuminate\Database\Capsule\Manager::table('app_settings')
                    ->where('key', 'sonnet_confidence_threshold')->value('value');
                if ($h !== null) $haikuThreshold  = (float) $h;
                if ($s !== null) $sonnetThreshold = (float) $s;
            } catch (\Throwable) { /* table not yet migrated or DB not ready */ }

            // Cache del prompt: solo se acceso nelle impostazioni E la licenza lo consente
            $license  = $c->get(LicenseService::class);
            $cacheTtl = ($ai['ai_prompt_cache'] === '1' && $license->canUsePromptCache()
                && in_array($ai['ai_prompt_cache_ttl'], ClaudeService::CACHE_TTLS, true))
                ? $ai['ai_prompt_cache_ttl'] : '';

            return new ClaudeService(
                apiKey:          $_ENV['ANTHROPIC_API_KEY'],
                haikuThreshold:  $haikuThreshold,
                sonnetThreshold: $sonnetThreshold,
                license:         $license,
                logger:          $c->get(Logger::class),
                usage:           new ApiUsageService($c->get(Logger::class)),
                modelFast:       $ai['ai_model_fast'],
                modelDeep:       $ai['ai_model_deep'],
                effortFast:      $ai['ai_effort_fast'],
                effortDeep:      $ai['ai_effort_deep'],
                promptCacheTtl:  $cacheTtl,
            );
        },

        MetaGraphService::class => function () {
            return new MetaGraphService(
                appId: $_ENV['META_APP_ID'],
                appSecret: $_ENV['META_APP_SECRET'],
            );
        },

        BanService::class => DI\autowire(BanService::class),
        // Il parametro opzionale postExcerpt non viene autowired da solo (ha un default): si indica a mano.
        ModerationService::class => DI\autowire(ModerationService::class)
            ->constructorParameter('postExcerpt', DI\get(\ModerationHub\Services\PostExcerptService::class)),
        LicenseService::class => DI\autowire(LicenseService::class),

        OAuthService::class => function () {
            return new OAuthService(
                appUrl: $_ENV['APP_URL'],
                providers: [
                    'google' => [
                        'clientId'     => ($_ENV['OAUTH_GOOGLE_CLIENT_ID'] ?? ''),
                        'clientSecret' => ($_ENV['OAUTH_GOOGLE_CLIENT_SECRET'] ?? ''),
                    ],
                    'meta' => [
                        'clientId'     => ($_ENV['OAUTH_META_CLIENT_ID'] ?? ''),
                        'clientSecret' => ($_ENV['OAUTH_META_CLIENT_SECRET'] ?? ''),
                    ],
                    'microsoft' => [
                        'clientId'     => ($_ENV['OAUTH_MICROSOFT_CLIENT_ID'] ?? ''),
                        'clientSecret' => ($_ENV['OAUTH_MICROSOFT_CLIENT_SECRET'] ?? ''),
                    ],
                ]
            );
        },
    ]);
};