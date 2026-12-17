<p align="center">
  <img src="public/favicon.svg" width="84" height="84" alt="Social Moderation Hub logo">
</p>

<h1 align="center">Social Moderation Hub</h1>

<p align="center">
  <strong>Two-stage AI + human content moderation for Facebook pages.</strong><br>
  Self-hosted · PHP 8.3+ · MySQL 8 · Claude AI · Meta Graph API · MIT License
</p>

---

## What it does

Every comment posted on your Facebook page is evaluated by Claude AI in a two-stage
escalation pipeline, with a human review queue as the final safety net:

```
Facebook comment received
        │
        ▼
  Claude Haiku   ──── confident decision ────▶  Allow / Hide / Remove
        │
   uncertain or low confidence
        │
        ▼
  Claude Sonnet  ──── confident decision ────▶  Allow / Hide / Remove
        │
   still uncertain
        │
        ▼
  Human review queue ──▶ Moderator decides ──▶  Allow / Hide / Remove
```

**Recidivism tracking** — repeated violations escalate automatically: comment
removal → temporary ban → longer temporary bans (there is no permanent ban).

**Human decisions feed back** to the system as structured learning data, useful
for policy refinement.

**GDPR-friendly by default** — hide-with-appeal is the preferred action over
deletion; sensitive fields are anonymised on a configurable schedule.

---

## Features

### Community edition (free, MIT)

The core moderation pipeline and dashboard are fully functional without any
license. A self-hosted Community install can moderate one Facebook page end-to-end.

- **Two-stage AI pipeline** — Claude Haiku (fast/cheap) → Sonnet (deeper) → Human
- **Context-aware moderation** — account age, follower count, internal violation history sent to Claude as context
- **Advanced threat detection** — scam patterns (pig butchering, fake giveaways, wallet theft), grooming signals, coordinated spam
- **Auto-hide of dangerous content** — the AI continues to auto-hide potentially illegal comments on Free installs too; what's gated is the *review dashboard* for those reports (see Pro below)
- **Versioned policy management** — edit system prompts from the UI; full version history preserved
- **Human review queue** — prioritised dashboard with AI reasoning per comment; moderators see only a pseudonymised ID (never the real name), eliminating identity bias; each comment also shows the first words of the post it was written on (configurable, 25 by default, 0 = off); comments hidden and then edited by their author sit in the same list with an "edited" badge; emoji-only comments are approved without calling the AI (switchable)
- **Appeals workflow** — hidden comments can be contested via a signed-URL form; admins decide
- **Progressive ban system** — comment removal → 1-day → 7-day → 30-day → permanent
- **Basic dashboard counters** — pending queue, hidden, appeals, active bans (live)
- **1 Facebook page** — connect a single page (multi-page requires Enterprise)
- **Full audit trail** — every AI and human decision logged with model, confidence, latency
- **Local login + optional OAuth2** — the first admin logs in with email and password; Google, Meta and Microsoft sign-in can be added later
- **Self-hosted & private** — your data never leaves your server
- **Docker support** — `docker-compose up` to run
- **MIT License** — use, fork, deploy freely

### Pro license features

Unlocked with a license key validated against the license server (or via the
offline-mode setting for fully air-gapped installs).

- **Per-page AI thresholds** — custom Haiku / Sonnet confidence per page
- **AI fact-check** — when a comment contains a verifiable claim, Sonnet drafts a public reply; a web search decides, and the reply is auto-published with verified sources only if they show the claim is false
- **AI function switches** — fact-check, whataboutism and editorial criticism (comments criticising journalists or the outlet, always sent to a human) can each be turned off in Settings and, per page, in the page AI settings (editorial switch needs migration 021). A function runs only if licence (where required), global switch and page switch are all on; off means the AI behaves as if it did not exist (no flags, drafts, searches or human review for that reason). Everything is on by default
- **Custom reply templates** — editable hide / reportable / ban reply templates
- **Configurable data retention** — custom GDPR anonymisation window via nightly cron
- **Moderation log export** — CSV / JSON export with date and decision filters
- **Post context for the AI** — at the first comment on a post, Haiku summarises the post (text, shared link, image) and the summary is sent with every comment of that post, so the AI understands what people are replying to; toggle in Settings → AI (feature key `post_context`). In the comment detail, "Open the discussion context" expands the post summary together with the parent comment, the previous and following comments on the post and the replies — authors are shown only as internal pseudonyms (`User #ID`), never names or profiles
- **Edited-comment re-analysis** — an approved or queued comment edited by its author is re-evaluated by the AI after a configurable quiet delay (each new edit restarts it, up to three times the delay from the first edit; no delay for authors with previous violations or bans), and only if the words really changed (case, punctuation, spaces and accents are ignored). Settings → AI choose which states to watch and whether a problem hides the comment or sends it to the queue; an edited text is treated like a new comment, whoever had decided on the previous one. A hidden comment edited by its author becomes visible again (violation and related ban removed) when this feature is on and the AI is confident the new text is fine; otherwise it stays hidden, is marked *modified* and waits for a human, who sees the text before and after (a supervisor or admin can accept it). Reports and open appeals always wait for a human. Admins can also re-evaluate any approved, queued or hidden comment from its ⋯ menu. Needs the `bin/recheck-edits.php` cron every minute (feature key `edit_recheck`)

### Enterprise license features

Unlocked by the Enterprise license, which includes every Pro feature (each is a separate feature key on the license server).

- **Multi-page Facebook integration** — connect and moderate several pages from one dashboard
- **AI whataboutism detection** — rhetorical-deflection detection with an educational draft reply that brings the discussion back on topic; always reviewed by a moderator, never auto-published — *NEW*
- **Dangerous reports queue** — dedicated lane, for supervisors and admins only, to review auto-hidden potentially-illegal content and escalate to authorities, with legal-dossier PDF export
- **Advanced statistics** — 30-day dashboard, AI stage distribution, decision charts, category trends
- **Audit log** — who did what on comments, bans, appeals, policy and settings; admin-only screen + CSV export (the log is always recorded; the license unlocks reading and exporting it)
- **Mentions on other pages** — read-only list of comments that tag a connected page under posts of other pages (not moderable with the page token): excerpt, links to the comment and the post, date; pseudonymised authors (feature key `mentions`; licenses with `prompt_stats` get it too)
- **Prompt cache** — Settings → AI: caches the moderation system prompt (5-minute or 1-hour cache) to lower the AI input cost on busy pages; answer quality is unchanged (feature key `prompt_cache`; licenses with `prompt_stats` get it too)
- **AI training** — when enabled in Settings → AI, moderators must write a note whenever a decision reinforces or corrects the AI verdict (escalations, hiding an approved comment, restoring a hidden one, deciding an appeal); notes can also be added afterwards from the comment menu. After N notes collection stops by itself and Sonnet proposes a revised (inactive) moderation prompt to review in the Prompt AI screen (feature key `ai_training`)
- **Moderation test** — admin-only "Test" screen before Settings: a fictitious post and comment go through the real moderation pipeline with the global settings, and the screen shows the decision, drafts, verified sources, the Facebook actions that *would* run and the cost. Nothing is saved or published (database writes are rolled back, Facebook is simulated, no push notifications); only the API usage is recorded because it is real (feature key `sandbox`; licenses with `prompt_stats` get it too)
- **Prompt usage & effectiveness** — in the Prompt AI screen (admins and supervisors): for every prompt version, how many evaluations it produced, how many autonomous AI decisions a moderator later overturned (too permissive / too strict), how many cases were escalated to a human and how they were resolved, the average confidence and the error rate per confidence band (to tune the thresholds). A switch includes or excludes the data collected in development mode. The same figures appear as four summary cards on the public policy page and in its JSON (`statistics`). An *error* is a final comment state that contradicts the latest autonomous AI verdict; verdicts nobody contested count as correct, so effectiveness is an estimate (feature key `prompt_stats`)

---

## Requirements

| Requirement      | Version                                                       |
|------------------|---------------------------------------------------------------|
| PHP              | ≥ 8.3                                                         |
| MySQL            | ≥ 8.0                                                         |
| Composer         | ≥ 2.0                                                         |
| Web server       | Apache (mod_rewrite) or Nginx                                 |
| Anthropic API    | [console.anthropic.com](https://console.anthropic.com)        |
| Meta App         | [developers.facebook.com](https://developers.facebook.com)    |

---

## Quick start

```bash
# 1. Clone
git clone https://github.com/checco83casali/social-moderation-hub.git
cd social-moderation-hub

# 2. Install dependencies
composer install --no-dev --optimize-autoloader

# 3. Configure (for the command-line installer)
cp .env.example .env
# Edit .env: DB credentials, ANTHROPIC_API_KEY, META_APP_ID/SECRET, OAuth providers

# 4. Run the installer (creates DB, runs migrations, validates config)
php install.php
#    WEB alternative: skip step 3 (leave .env missing or identical to .env.example),
#    point the document root to public/ and open /install.php in a browser.
#    The web installer refuses to run once .env holds real credentials.

# 5. Point the web server document root to public/

# 6. Harden the deployment — REQUIRED for production
#    Restrict everything except the Meta webhook to internal IPs.
#    Full guide: docs/deployment-security.md
```

> ⚠️ **Before going to production, read [docs/deployment-security.md](docs/deployment-security.md).**
> Only the Meta webhook (`/webhook/meta`) needs to be reachable from the public
> internet — the dashboard, API, login and page-connect must be restricted to
> internal/trusted IPs via the server firewall (and optionally the built-in
> `INTERNAL_IP_ALLOWLIST` / `PUBLIC_DOMAIN` safety net).

**Useful guides:**
- [docs/meta-app-setup.md](docs/meta-app-setup.md) — step-by-step guide to create and configure the Meta app
- [docs/go-live-checklist.md](docs/go-live-checklist.md) — production go-live checklist
- [docs/webhook-setup.md](docs/webhook-setup.md) — webhook technical reference
- [docs/deployment-security.md](docs/deployment-security.md) — network hardening guide

### Docker (local dev)

```bash
cp .env.example .env
docker-compose up -d

# With phpMyAdmin:
docker-compose --profile dev up -d
```

App: `http://localhost:8080` · phpMyAdmin: `http://localhost:8081`

To finish the setup open `/install.php` (database host `db`, same credentials as in `.env`). If you
changed the credentials or secrets in `.env`, the web installer is blocked: run
`docker-compose exec app php install.php` instead.

---

## First login

1. The first administrator is a **local account** (email + password) created by the
   **guided installer** (`/install.php` in the browser, or `php install.php`) and saved in the
   `admin_users` table (password stored only as a bcrypt hash).
   Recovery only: if no administrator can log in any more, `php bin/create-admin.php` adds one
   directly in the database.
2. Open `https://yourdomain.com` and log in with that email and password.
   OAuth (Google, Meta, Microsoft) is **optional**: fill in `OAUTH_*_CLIENT_ID` and `_SECRET` in `.env`
   to enable a provider. OAuth works **only for accounts an administrator has already created**
   (user menu → *Gestione utenti*): the first OAuth login with the same email is linked to that account.
   Unknown emails and deactivated accounts are refused — there is no self-registration.
3. Go to **Pagine Facebook** → **+ Aggiungi pagine** → Facebook Login → pick the pages you want to moderate
4. Webhook subscription happens automatically on connection
5. Comments will start flowing into the queue

---

## Data retention (GDPR)

Three windows, configurable under **Impostazioni → Retention dati** (Pro and
Enterprise). When one expires, PII fields are anonymised; statistical columns
(AI decision, severity, timestamps, ban counts) are preserved.

| Window | Applies to | New installations |
|--------|------------|-------------------|
| General | approved comments, webhook payloads, users with nothing hidden | 15 days |
| Violations | hidden, removed or under-review comments and their authors | 60 days |
| Reports | reportable, escalated or forwarded comments, from the last decision; not erased on request | 180 days |

Appeal links are valid for 30 days. Installations created before these defaults
keep their own settings (reports default to 180 days and are never shorter than
violations).

The work is done by a nightly cron entry:

```cron
0 3 * * * /usr/bin/php /path/to/social-moderation-hub/bin/retention-purge.php \
    >> /path/to/social-moderation-hub/logs/retention.log 2>&1
```

The Settings panel shows the last cron execution and warns if it's stale.

To wipe operational data and restart from scratch (configuration preserved):

```bash
mysql -u <user> -p <db> < database/scripts/reset-operational-data.sql
```

---

## Project structure

```
social-moderation-hub/
├── bin/
│   ├── retention-purge.php       # Nightly anonymisation (cron)
│   └── recheck-edits.php         # Re-analysis of edited comments after 5 min (cron, every minute)
├── public/
│   ├── index.php                 # Slim 4 entry point + all routes
│   ├── dashboard.html            # Admin SPA (no framework, dark theme)
│   ├── connect_page.php          # Standalone FB pages connect (legacy fallback)
│   ├── privacy.php               # Privacy policy template (editable from dashboard)
│   ├── appeal/                   # Public appeal form (signed URL)
│   └── assets/                   # CSS + JS
├── src/
│   ├── Config/
│   │   └── container.php         # DI container (PHP-DI)
│   ├── Controllers/
│   │   ├── AuthController.php
│   │   ├── LicenseController.php
│   │   ├── ModerationController.php
│   │   ├── PagesController.php
│   │   └── WebhookController.php
│   ├── Middleware/
│   │   └── AuthMiddleware.php    # JWT guard
│   └── Services/
│       ├── ClaudeService.php     # Haiku → Sonnet pipeline
│       ├── MetaGraphService.php  # Facebook Graph API
│       ├── ModerationService.php # Orchestration + context enrichment
│       ├── BanService.php        # Recidivism & ban lifecycle
│       ├── OAuthService.php      # Multi-provider OAuth2 + JWT
│       ├── LicenseService.php    # Pro feature gating
│       ├── RetentionService.php  # GDPR anonymisation
│       └── PolicyController.php  # Policy versioning
├── database/
│   ├── migrations/
│   │   └── 001_initial_schema.sql
│   └── scripts/
│       └── reset-operational-data.sql
├── widget/
│   └── connect.js                # Embeddable page-connection widget
├── docs/
├── docker-compose.yml
├── Dockerfile
├── install.php                   # Interactive CLI installer
└── .env.example
```

---

## API reference

All `/api/*` routes require an `Authorization: Bearer <jwt>` header.

| Method | Path                                | Description                                       |
|--------|-------------------------------------|---------------------------------------------------|
| GET    | `/auth/{provider}`                  | OAuth redirect (google / meta / microsoft)        |
| GET    | `/auth/{provider}/callback`         | OAuth callback                                    |
| GET    | `/api/me`                           | Current user info                                 |
| GET    | `/api/queue`                        | Human review queue (paginated)                    |
| POST   | `/api/comments/{id}/decide`         | Human decision `{decision, note}`                 |
| GET    | `/api/stats`                        | Dashboard stats (last 30 days)                    |
| GET    | `/api/users/{id}`                   | Social user + ban history                         |
| POST   | `/api/users/{id}/ban`               | Manual user ban                                   |
| DELETE | `/api/users/{id}/ban`               | Lift a ban                                        |
| GET    | `/api/policies`                     | List policy versions                              |
| GET    | `/api/policies/active`              | Active policy                                     |
| POST   | `/api/policies`                     | Create new policy version                         |
| POST   | `/api/policies/{id}/activate`       | Activate a policy                                 |
| GET    | `/api/pages`                        | Connected Facebook pages                          |
| GET    | `/api/pages/login-config`           | Facebook SDK config for the dashboard modal       |
| POST   | `/api/pages/available`              | List manageable pages from a FB user token        |
| POST   | `/api/pages/connect`                | Connect a single page (legacy)                    |
| POST   | `/api/pages/connect-batch`          | Connect multiple pages in one call                |
| POST   | `/api/pages/{id}/webhook/retry`     | Re-subscribe webhook for a page                   |
| PUT    | `/api/pages/{id}/toggle`            | Enable / pause moderation                         |
| DELETE | `/api/pages/{id}`                   | Disconnect a page                                 |
| GET    | `/api/retention/status`             | Retention window + last cron run (admin)          |
| GET    | `/api/license`                      | License status (admin)                            |
| GET    | `/webhook/meta`                     | Meta webhook verification                         |
| POST   | `/webhook/meta`                     | Meta webhook event receiver                       |

---

## Configuration reference

Key `.env` variables:

| Variable                       | Default        | Description                                                  |
|--------------------------------|----------------|--------------------------------------------------------------|
| `APP_URL`                      | *(required)*   | Public URL of your installation                              |
| `HAIKU_CONFIDENCE_THRESHOLD`   | `0.80`         | Below this → escalate to Sonnet                              |
| `SONNET_CONFIDENCE_THRESHOLD`  | `0.70`         | Below this → escalate to human                               |
| `RECIDIVISM_COMMENT_BAN_LIMIT` | `3`            | Violations before user ban                                   |
| `OAUTH_ALLOWED_EMAIL_DOMAINS`  | *(empty)*      | Restrict logins by domain (e.g. `mycompany.com`)             |
| `META_FB_LOGIN_CONFIG_ID`      | *(empty)*      | Facebook Login for Business saved config id (optional)       |
| `LICENSE_SERVER_URL`           | set in `.env.example` | License server; ignored when `LICENSE_OFFLINE_MODE=true` |
| `APP_ENV`                      | `production`   | Set to `development` for verbose errors                      |

---

## Roadmap

See [CHANGELOG.md](CHANGELOG.md) for the full feature list.

### Planned for the Community edition
- Slack / email alerts when the human review queue exceeds a threshold
- Instagram support (via Meta Graph API)

### Planned for the current Pro tier
- Flame detection & post lock — auto-lock comments on a post when a flame
  pattern is detected (spike of negative comments or borderline content cluster)
- Bot & coordinated campaign detection (cross-user behavioural analysis)
- Scheduled CSV/PDF report export
- Policy test mode — evaluate a sample comment against a new policy version
  before activating it

### In design — Enterprise tier

A higher tier aimed at high-volume pages, focused on **proactive risk
prediction** and **editorial intelligence**. These features are in design
and will be added to the Enterprise license when released.

- **Dual confidence scoring** — the AI scores not only "probability of
  violation" (current) but also "probability of genuine value", so the
  dashboard can sort/filter by either axis (e.g. surface high-quality comments
  worth amplifying, not only the ones to moderate).
- **Topic-aware analytics & proactive per-post alerts** — built on the Pro
  *Post context* feature. Posts get auto-tagged by topic (sport, culture, environment,
  politics, foreign affairs…). The stats dashboard then shows engagement and
  incident rates per topic over time. When a new post is published the system
  predicts a risk score based on historical patterns ("this topic averages
  40% problematic comments — pre-alert"), so moderators are notified *before*
  the wave of comments arrives, not after.

---

## Continuous Integration

Every push to `main` or `beta`, and every pull request targeting either, runs a
GitHub Actions workflow that:

- Lints all PHP files (`php -l`) under `src/`, `bin/`, `public/`.
- Runs **PHPStan** static analysis at **level 8** on PHP 8.3 (`composer analyse`).

The workflow lives in [`.github/workflows/ci.yml`](.github/workflows/ci.yml). PHPStan's
config is in `phpstan.neon`: the whole codebase passes level 8 with no baseline, analysed as
PHP 8.3 (the minimum supported version) so results are the same locally and in CI.

## Auto-deploy via GitHub webhook (optional)

The endpoint `POST /webhook/github` performs a fast-forward `git pull` in the
project root when GitHub notifies a push on the configured branch. The handler
verifies the payload signature (HMAC-SHA256) and is **fail-closed** without a
configured secret. Configure with:

```ini
GITHUB_WEBHOOK_SECRET=<shared random secret>
GITHUB_WEBHOOK_BRANCH=main
```

Then add a webhook in **Settings → Webhooks** pointing at
`https://your-host/webhook/github`, content type `application/json`, with the
same secret. Each successful pull is appended to `logs/deploy.log`.

After the pull the handler runs `composer install --no-dev` **only when `composer.lock`
changed** since the last successful install, then applies pending migrations. Composer
is looked up as `COMPOSER_BIN` (optional, in `.env`), then `composer` in the web user's
`PATH`, then `composer.phar` in the project root. If Composer is missing or fails (for
example because the server's PHP is older than the required version), the deploy is
**not** interrupted: the previous `vendor/` stays in place and the outcome is logged.
The JSON response sent back to GitHub includes `composer.status` (`installed`,
`unchanged`, `failed`, `not_found`), so you can check it in **Settings → Webhooks →
Recent Deliveries → Response** even without access to the server. A long Composer run
may exceed GitHub's 10-second wait: the deploy still completes, but the delivery shows
a timeout instead of the response.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

[MIT](LICENSE) — free to use, modify, and distribute.

---

## Author

Built by [Francesco Casali](https://github.com/checco83casali).
Feedback, issues and PRs welcome — see [CONTRIBUTING.md](CONTRIBUTING.md).
