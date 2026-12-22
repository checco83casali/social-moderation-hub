# Changelog

🇬🇧 English · [🇮🇹 Italiano](CHANGELOG.it.md)

All notable changes to this project will be documented in this file.  
Format based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).  
This project adheres to [Semantic Versioning](https://semver.org/).

---

## [2.7.5] — 2026-12-22

### Changed
- Statistics, daily trend chart: much lighter look. Smooth curves (monotone spline, never below zero), thinner lines and dots, barely visible grid, legend and buttons without borders. The chart is now drawn at the real width of its panel and redrawn when the window is resized, so lines and text stay thin and small also in full screen (before they grew with the canvas). Date labels follow the available space. No migrations.

## [2.7.4] — 2026-12-22

### Added
- Statistics: "Andamento giornaliero (30gg)" line chart with received comments, hidden, passed to human review, approved by a human and hidden by a human, one point per day. Units switch between numbers and % of received comments (to see the rates fall over time), the legend turns each line on or off, hovering (or the arrow keys) reads every line for a day, and a "Tabella" view lists all values. The axis starts at the first day with data. No migrations.

## [2.7.3] — 2026-12-22

### Fixed
- Statistics of the human review: AI escalations ("uncertain") are no longer counted as human decisions. The "Per stage" chart now shows "Decisione umana" only for rows a person decided on, and "In attesa di un umano" for escalations still open. "Decisioni AI → Incerto" now counts the escalations too (before it showed 0, because they carry the `human` stage).
- AI re-evaluations ("Rivalutazione richiesta da un admin") left the previous escalation row `pending_human` forever. When a person decides or a re-evaluation resolves the comment, the earlier open rows are now closed with the same outcome. Migration 025 closes the existing stale ones (only for comments already approved or hidden).

### Added
- Statistics: new "Revisione umana (30gg)" panel with the comments passed to a person, how many were approved or hidden by a human, and how many are waiting now.

## [2.7.2] — 2026-12-22

### Changed
- Tagged users are now highlighted also where admins and supervisors see the real name, not only where the placeholder replaces it. The highlight is lighter and more discreet (soft background, no bold).
- Slightly higher contrast for the text of comments and AI reasons in the queue and lists (new `--text-soft` colour). No migrations.

## [2.7.1] — 2026-12-22

### Changed
- Tagged names (v2.7.0): in the hidden, approved, reported and banned lists, admins and supervisors now see the real name of the tagged user; moderators keep the placeholder. In the review queue, thread context and appeals the placeholder stays for everyone. No migrations.

## [2.7.0] — 2026-12-22

### Added
- Privacy: the names of users tagged in a comment (personal profiles only; pages stay by name) are replaced with a placeholder («[UTENTE_TAGGATO_1]», same person = same number) before the text reaches the AI: moderation, re-analysis after an edit, fact-check search and AI training. The AI is told the placeholder is a real, identifiable person, so the rules on insinuations and defamation still apply. The comment saved in the database stays unchanged.
- The tags are read from Facebook (`message_tags`, which the webhook does not carry) with one short extra call per new comment; if it fails, the original text is sent and a warning is logged. They are saved in the new `comments.message_tags` column (migration 024).
- Dashboard: tagged names are shown as a highlighted placeholder in the review queue, history and thread context. Legal-report documents keep the full text.
- Privacy notice and DPIA mention the replacement. Comments received before this version have no saved tags and show the names as before. A name written without a tag stays in the text.

## [2.6.2] — 2026-12-21

### Fixed
- Review queue: when the thread context is opened from a comment that already shows "Post context", the "Estratto del post" block is no longer repeated. No migrations.

## [2.6.1] — 2026-12-17

### Changed
- The "Filters before the AI" switch now also covers empty comments: text that is empty or made only of spaces and invisible characters (e.g. a photo or sticker with no text) is approved without calling the AI. The log row carries the note "Commento senza testo" with model `rule:empty`. No migrations.

## [2.6.0] — 2026-12-17

**After updating:** no migrations.

### Added
- **Emoji-only filter** — a new comment made only of emoji (and spaces or punctuation), such as ❤️ or 👏👏, is approved at once without calling the AI and without going to the queue. A row is left in the log (stage `system`, model `rule:emoji-only`, note "Solo emoji"). Comments with even one word, one digit or an emoji from the built-in list of possibly offensive ones (🖕 💩 🐷 🤡 🔫 🔪 💀 and similar) still go to the AI. Edited comments and manual re-evaluations are not affected. New switch **Approve emoji-only comments without the AI** in Settings → Moderation → "Filters before the AI" (free, on by default), which also shows the list of emoji that always go to the AI.

### Changed
- **Hidden-then-edited comments are now in the review queue list**, together with the others and sorted by date, with an "✏️ modificato" badge and the AI opinion if already available; clicking opens the before/after text with "Accept the new text" and "Leave hidden" in the review panel. The separate panel above the queue is gone from the queue (the Reports screen keeps its own). The "In queue" counter is unchanged.

---

## [2.5.0] — 2026-12-16

**After updating:** migration 023 (it runs with the deploy).

### Added
- **Start of the post in the review queue** — each comment waiting for a human (queue, reports for supervisors and admins, hidden-then-edited comments, appeals) now shows the first words of the post it was written on, so the moderator gets the context without opening Facebook. Free for every licence; independent of the AI post summary (Pro). The post text is read from Facebook once per post (a single Graph call, 400 characters kept, no HTML, no tokens) and stored in the new `post_excerpts` table (migration 023). Comments already in the queue are filled lazily: at most 5 missing posts per load and 4 seconds in total (the rest on the next load); on a new comment at most one post is read per webhook request, with a 2-second timeout. Concurrent requests never read the same post twice. Never blocking: if Facebook does not answer, moderation goes on as before. No calls in dev mode.
- New setting **Start of the post in the review queue (words)** in Settings → Moderation (default 25, 0–100; 0 = hidden and no Facebook calls for this).

### Changed
- Data retention also deletes the stored post starts (general window) when no comment of that post is still waiting for review.

---

## [2.4.0] — 2026-12-16

**After updating:** migrations 021 and 022 (they run with the deploy).

### Added
- **On/off switches for three AI functions** — fact-check, whataboutism and editorial criticism (comments that criticise journalists or the outlet, always sent to a human) can now be turned off. Global switches in Settings (fact-check in its "Fact-check — Automatic publishing" panel, the others in "AI functions") and, per page, in the page AI settings (new switch "Editorial review active on this page", migration 021). A function runs only if the licence (where required), the global switch and the page switch are all on; everything stays on by default.
- With a function off the AI behaves as if it did not exist: no flags, drafts, sources, web searches or dedicated calls, no publishing, and no comment goes to human review for that reason alone. Comments already classified and the statistics are unchanged.

### Changed
- The fact-check automatic publishing threshold panel is dimmed (value kept) while the fact-check is off.
- Settings: panels are ordered by license level — free first, then Pro, then Enterprise.

### Fixed
- Turning fact-check off was incomplete: the first AI stage still asked for the flag and could mark a doubtful claim as "uncertain", so the comment still reached human review. It no longer does.

### Removed
- The unused setting `whataboutism_auto_publish_threshold` (migration 022): whataboutism is never auto-published.

---

## [2.3.2] — 2026-12-08

Security fixes. **After updating:** no migration. If `public/install.php` is still on the server, delete it (an update that changes it brings it back).

### Changed
- **CSV exports** (moderation log and audit) — every field is now quoted, header included. A `'` is added before anything a spreadsheet could run as a formula, also inside a text after `;` or `,`, tabs and line breaks: programs that import these files may find it in the values (e.g. comments starting with `@` or `-`).
- **Web installer** — it no longer reinstalls over a database that already has users.

### Fixed
- The web installer could run on an installation set up without the `.installed` file (e.g. with `php install.php`): it is now also blocked when `.env` or the database are already configured, never pre-fills secrets, and the CLI installer creates the lock.
- Formula injection in the moderation log CSV export.
- The installation URL accepts only valid `http`/`https` addresses, also checked on previously saved values.
- Webhook debug no longer breaks on malformed bodies.
- The webhook verification reply is sent as `text/plain`; fact-check source texts are no longer cut in the middle of a character.

---

## [2.3.1] — 2026-12-08

**After updating:** migration 020 (runs with the webhook deploy).

### Changed
- **Re-analysis delay** — each edit restarts it, so the final text is evaluated; it still runs within three times the delay from the first edit. Still immediate for authors with a record.

### Fixed
- The `bin/recheck-edits.php` cron no longer overlaps a run still in progress.

---

## [2.3.0] — 2026-12-08

Clearer rules on who can restore, restricted reports, fixed violation counter. **After updating:** migration 019 runs with the webhook deploy (otherwise `php bin/migrate.php`).

### Changed
- **Restoring** — without an appeal only a supervisor or admin can make a hidden comment visible.
- **Reports restricted** — moderators see "Access not allowed" on the screen; the screen, API, decisions, replies, modified texts and appeals on reports are for supervisors and admins only; moderators do not see them in lists, user history or context either.
- **Re-analysis delay** — counted from the first edit; no delay for authors with previous violations or bans.
- **Reports** — those hidden by the AI now count as a violation and can trigger a ban. Earlier ones are not counted retroactively.
- **Approved comments edited later** — the new text is treated as a new comment, even if a person had decided on the previous one. If it becomes potentially unlawful it goes to the reports.
- **Hidden comments edited later** — with `edit_recheck` active, when the AI is confident the new text is fine the comment becomes visible again and the violation and related ban are removed. It happens once per comment (then a person decides) and only if approved comments are being watched. Privacy notice 1.5.
- A comment hidden once before is re-analysed with no delay.
- Reports still to be assessed now accept the author's appeal.

### Fixed
- A moderator could obtain a comment's appeal link and file it in the author's name.
- "Keep hidden" accepted any comment, a comment with an open appeal could be decided elsewhere, and a stale appeal could be accepted.
- A queued comment edited into unlawful content stayed public; an unreadable text was re-analysed forever.
- An edit arriving while the AI was analysing the comment was never reviewed.
- A moderator could make a hidden comment visible by calling the API directly.
- Restoring removes a violation only if that comment had been counted.
- After an accepted appeal, a comment hidden again can be appealed again.

---

## [2.2.0] — 2026-12-07

Hidden comments edited by their author now wait for a human. **After updating:** migration 018 runs with the webhook deploy (otherwise `php bin/migrate.php`).

### Added
- **"Modified" review** — a hidden comment edited by its author stays hidden and appears in the review queue (reports in *Segnalazioni*, open appeals in *Ricorsi*) with the text before and after. A supervisor or admin can accept the new text (visible again, violation removed, related ban revoked); anyone reviewing can leave it hidden (no new violation, no new notice). With `edit_recheck` active the AI adds an opinion that executes nothing.
- Accepting a former report keeps the original text protected.

### Changed
- Editing a hidden comment no longer triggers an automatic re-analysis.
- On those comments "Re-evaluate with AI" is not available, no AI training note is asked, and a reviewer must reload if the text changed after they read it.
- Reposting the edited text is evaluated again; reposting the original hidden text is still recognised.

### Fixed
- That automatic re-analysis failed with a database error.
- A moderator decision taken after an edit is recorded on the evaluation, not on the "comment edited" log row.

### Privacy (GDPR)
- Previous text and AI opinion follow retention, erasure and export like the comment. Privacy notice 1.4.

## [2.1.1] — 2026-12-07

Reports stay protected; documents match the software. **After updating:** migration 017 runs with the webhook deploy (otherwise `php bin/migrate.php`).

### Fixed
- **Reports stay protected** when the author edits the comment, when a new AI evaluation or a later action changes its status; the original reported text is kept for the dossier. Only a moderator who finds the content lawful releases it (migration 017).
- **"Start the reporting procedure" failed** with a database error (two values missing from the schema).
- Retention no longer builds huge ID lists (MySQL parameter limit); audit rows and webhook events of reports are kept; the processing record states the three windows.

### Privacy (GDPR)
- **Documents no longer claim what the software does not do** — no enforced multi-factor authentication or Azure AD sign-in, no 12-month administrator access log; sign-in data and log retention now described as they are. Privacy notice 1.3. **Controllers:** if you do rely on MFA or on web server access logs, describe it in your own documents.

## [2.1.0] — 2026-12-07

GDPR: protected reports, three retention windows, complete erasure and export.

**After updating:** migration 016 runs with the webhook deploy (otherwise `php bin/migrate.php`). Logs move to `logs/app-YYYY-MM-DD.log`.

### Privacy (GDPR)
- **Reports are protected** — comments that may be criminal offences (reportable, escalated, forwarded) are no longer erased on a data subject request and have their own retention window (default 180 days from the last decision). A rejected appeal no longer downgrades them (migration 016).
- **Retention windows** — under-review comments now follow the violations window. New installations start at 15 / 60 / 180 days; existing settings are not changed. Privacy notice 1.2.
- **Erasure removes every copy** — anonymising a user now also blanks the raw webhook events that mention them, deletes AI training notes on their comments, clears ban reasons, text fingerprints and search terms in the GDPR request log, all in one transaction. Retention also clears text fingerprints and old ban reasons.
- **Access/portability export** now includes AI training notes, audit log entries, GDPR requests and the user's own part of webhook events (never other people's data).
- **Logs** — raw AI replies are no longer written; one log file per day (`logs/app-YYYY-MM-DD.log`), kept 14 days, level INFO. The old `logs/app.log` can be deleted.

## [2.0.2] — 2026-12-07

Privacy notice 1.1 and safer sign-in.

### Privacy (GDPR)
- **Privacy notice 1.1** — new section on political opinions, religious beliefs and other special categories (art. 9.2.e), and on the only profiling performed (violation count and ban status). Version and date now ship with the code: every updated installation shows them without touching Settings (a later date set by the operator still wins).
- **Documents match the code** — removed the sample-review claim from the privacy policy; DPIA, processing register and README no longer mention permanent bans (none exist); the DPIA describes Art. 9 data in comments.

### Security
- **Sessions follow the account** — every API request checks the account in the database: deactivation, role changes and password changes now apply immediately instead of when the token expires. Existing sessions stay valid.
- **Login attempt limit** — 5 failed attempts per IP and email (20 per IP) in 15 minutes, then HTTP 429. Counters live in `storage/ratelimit/`.
- **Temporary passwords** — the forced password change is now enforced by the server, not only by the dashboard.
- **Changing the password** asks for the current one, requires at least 12 characters (existing passwords keep working) and signs out the other sessions (tokens issued before this update last until they expire).
- **Client IP behind a proxy** — with `TRUSTED_PROXIES`, `X-Forwarded-For` is now read from the right, so a client can no longer forge its address (this also affects the IP allowlist: list every proxy in the chain).
- **Smaller hardening** — same response time whether or not an email exists, no internal error details sent to the client, `HttpOnly`/`SameSite` session cookie, stricter OAuth callback checks.

## [2.0.1] — 2026-12-07

Security bugfix release.

### Security
- **Stored XSS from a Facebook display name** — a crafted name could run code in the moderator's browser when clicking "Revoke" on a banned user, exposing the session token.
- **XSS from AI categories** — categories returned by the model (which reads strangers' text) were rendered unescaped; they are now escaped in the dashboard and reduced to plain labels on the server.
- **OAuth account linking** — an account is linked by email only if the provider guarantees the address: Google with `email_verified`, Meta, Microsoft only with a specific `OAUTH_MICROSOFT_TENANT_ID` (with `common`, anyone could claim an administrator's email). **Action needed** if you use Microsoft login with `common`: set your tenant id before new accounts sign in for the first time.
- **Connecting Facebook pages is admin only** — moderators could connect pages or replace their tokens through the API.
- **Login token** — after OAuth sign-in the token travels in the URL fragment instead of the query string (no server logs), and is accepted only by the browser that started the login.
- **Security headers** — `nosniff`, framing protection, `Referrer-Policy`, `Permissions-Policy` and HSTS on HTTPS set by the application itself, plus `.htaccess` for static files (`mod_headers`, now enabled in the Docker image).

### Fixed
- **Apache with `.htaccess`** — `public/.htaccess` contained `LimitRequestLine`, which Apache does not allow there: installs reading the file (including Docker) answered with error 500. Set it in the VirtualHost if needed.
- **Version in the dashboard** — the subtitle under the logo was hardcoded to "v1.6"; it now shows the installed version from `/api/me`, which replaces the line added under the user menu in 2.0.0.

## [2.0.0] — 2026-12-06

### Added
- **Version in the dashboard** — the sidebar shows the installed version under the user menu (from `/api/me`); the version now lives in one place, `src/Version.php`, also used by the DPIA and LIA documents.

### Changed
- **Static analysis at level 8** — PHPStan now runs at level 8 (values that may be `null`) with no baseline.

### Fixed
- **Appeal form** — if the appeal link expired between opening the page and submitting the form, the appeal was saved without a comment and the user got a database error; now the page says the link has expired.
- **Robustness** — removing the ```` ```json ```` fence from Claude's replies and the comments from the prompt no longer passes `null` on if the regular expression fails; a human decision on a comment with no moderation log stops with a clear error if the log cannot be created.

## [1.6.0] — 2026-12-05

### Security
- **OAuth only for existing accounts** — Google, Meta and Microsoft sign-in no longer creates accounts (previously any unknown user joined as moderator unless `OAUTH_ALLOWED_EMAIL_DOMAINS` was set): the account must be created by an administrator first and is linked by email on the first OAuth login. Deactivated accounts can no longer log in through OAuth.
- **Self-hosted fonts (GDPR)** — the dashboard, the public pages and the landing page no longer load fonts from Google Fonts (which received visitors' IP addresses): DM Sans/DM Mono and Inter/Syne are now served locally (`public/assets/fonts/`, `docs/assets/fonts/`, OFL license included). No other JS or CSS was loaded from external CDNs. The service worker no longer caches Google font requests.
- **Dependencies updated** — `composer audit` reported 21 advisories in 5 packages (Guzzle, guzzlehttp/psr7, Dompdf, Slim, php-jwt); all are fixed: Guzzle 7.17, psr7 2.13, Dompdf 3.1.6, Slim 4.16, **php-jwt 7** plus minor updates. php-jwt 7 rejects HMAC keys shorter than 32 bytes: `APP_SECRET` must be at least 32 characters (installers generate 64). The auto-deploy runs `composer install` by itself; without it, run `composer install --no-dev` after updating.

### Fixed
- **`.env` writing** (e.g. when saving the license key) — if the file could not be read, it would have been overwritten with a single line; now the operation stops with an error. Values containing `$1` or backslashes are written literally, and a failed write no longer leaves a partial file.
- **License activation** — a malformed `app_url` no longer passes `false` as the domain.
- **Push notifications** — a push subscription with a malformed endpoint no longer interrupts delivery to the other subscribers: it counts as failed. Hardened the handling of unreadable keys.

### Changed
- **Public page: screenshots and link previews** — new "What your moderators see" section with three dashboard screenshots (review queue, statistics, fact-check reply with sources) taken with made-up demo data; Open Graph and Twitter card tags with a 1200×630 preview image, so shared links show a title, description and picture; favicon on every page (the legal pages pointed to a `/favicon.svg` that does not exist on GitHub Pages). Copy fixes: the threat detection card no longer says "trained policy" (it is a moderation prompt you can read and edit), the decision log card says the full audit log is Enterprise, and the fact-check lane mentions the automatic posting when verified sources disprove a claim.
- **Public page: pricing updated** — plans now match the license server: Pro (fact-check, post context, edited-comment re-analysis, per-page settings, templates, log export, retention) and **Enterprise** (formerly "Advanced": every Pro feature plus multi-page, whataboutism, reports queue, advanced statistics, audit log, AI training, prompt statistics, mentions, moderation test, prompt cache). Pro and Enterprise are available now; features in design are listed as coming soon. Annual prices are translated too. README aligned.
- **First login is local** — the guided installer (web and CLI) creates the first administrator with email and password (stored only as a bcrypt hash in `admin_users`); `php bin/create-admin.php` is there only to recover access. OAuth (Google, Meta, Microsoft) is now optional: the installer no longer requires Google, `.env.example` ships empty OAuth keys, and an OAuth login can no longer create the first administrator.
- **PHP 8.3 or later is now required** (was 8.1, which no longer receives security fixes): `composer.json`, installers, Docker image (`php:8.3-apache`) and CI updated.
- **Static analysis** — PHPStan now runs at level 7 with no baseline (467 known issues at the start), analysed as PHP 8.3 so local and CI results match: typed array/row docblocks across controllers and services, redundant checks removed.
- **Whataboutism is never auto-published** — the draft always goes to the human queue (the setting `whataboutism_auto_publish_threshold`, its Settings panel and the cold verification call are removed; stored values are ignored).
- **High reasoning for fact-check and whataboutism** — the assessment, the web research and the whataboutism draft always run at `high` reasoning, regardless of the AI settings.
- **"Not verified" label** — in the review queue, fact-check sources that did not go through web research and the relevance check (e.g. those suggested by the model from memory) are marked "non verificata".
- **Moderation test** — results show fact-check and whataboutism as badges next to the moderation categories; long texts are collapsed with "Show all"; "Modify and retry" puts the post and comment back in the form.

### Added
- **Auto-deploy installs PHP dependencies** — after `git pull` the GitHub webhook runs `composer install --no-dev` when `composer.lock` changed since the last successful install (fingerprint in `storage/deploy/`). A missing or failing Composer never blocks the deploy: `vendor/` stays as it was, the outcome goes to `logs/deploy.log` and to the webhook response (`composer.status`, visible in GitHub's Recent Deliveries). Optional `COMPOSER_BIN` in `.env`.
- **Prompt cache (Enterprise, `prompt_cache`)** — new option in Settings → AI (admin only, off by default): the moderation system prompt (operator prompt + technical part, identical for every comment) is cached, so reads cost about 5–10% of normal input. Choose the 5-minute cache (default, +25% write) or the 1-hour one (double write, for irregular traffic). Output quality is unchanged; the cost estimate accounts for cache writes (1 hour included) and reads. Licenses with `prompt_stats` get it too.
- **Moderation test (Enterprise, admin only)** — new "Test" screen before Settings: enter a fictitious post and comment and watch them go through the real moderation pipeline with the global settings (models, thresholds, active prompt, fact-check, whataboutism, post context). The result shows the decision, drafts, verified sources, the Facebook actions that *would* run (hide, reply, delete) and the cost. Nothing is saved or published: database writes run in a transaction that is always rolled back, Facebook is simulated and push notifications are off; only the API usage is kept (the cost is real). Feature key `sandbox`; licenses with `prompt_stats` get it too.
- **AI models and reasoning in Settings → AI** (all licenses) — the fast and the deep model can be chosen (empty = default,
  or `CLAUDE_MODEL_FAST` / `CLAUDE_MODEL_DEEP` in `.env`) with a reasoning level (low / medium / high) for 5.x models (high adds token headroom so replies are not cut).
  Default models are unchanged; "medium" is recommended after a side-by-side test of Haiku 5.5 / Sonnet 5.5 against
  Haiku 4.5 / Sonnet 4.6. The price list for the cost estimate now includes the 5.5 models.
- **Estimated AI costs** — every Anthropic API response records tokens, web searches and an estimated cost (table
  `api_usage`, migration 015; no text or personal data). Last-30-days summary per feature in Settings → AI (admin
  only, `GET /api/usage/costs`). Off-by-default option to show only the average moderation cost per comment on the
  public policy page. It is a list-price estimate (discounts, credits and taxes excluded) and starts when the update
  is installed. Without auto-deploy run `php bin/migrate.php`.
- **Default license server** — `.env.example` now ships `LICENSE_SERVER_URL`, so new installations get it already
  set; existing `.env` files are not modified. Offline mode ignores it.
- **Mentions on other pages (Enterprise, `mentions`)** — `mention` webhook events (comments tagging a connected
  page under posts of *other* pages: the `post_id` prefix differs from `entry.id`) stay out of the moderation
  queue, since the page token cannot hide or delete them, but are no longer dropped silently: they trigger a
  push notification ("Mention: …") and, with an Enterprise license (`mentions`, or any license with
  `prompt_stats`), appear in the read-only **Mentions** list with an excerpt, links to the comment and the post
  on Facebook and the date. Authors are pseudonymised like in the other lists; rows follow the general retention
  window, are included in the GDPR export and deleted by the right to erasure. `GET /api/mentions`, table
  `mentions` (migration 014).
- **Discussion context in the detail view** — "Open the discussion context" shows the post summary, the parent
  comment, up to 3 previous and 3 following comments on the post and the replies, with their state
  (visible / hidden / queued); authors are internal pseudonyms only (`User #ID`). Parent ids are stored from the
  webhook (migration 013) and looked up on Facebook for older comments. `GET /api/comments/{id}/context`.
- **Post context for the AI (Pro, `post_context`)** — at the first comment on a post Haiku summarises it
  (text, shared link, image) in two short lines (max 1000 characters); the summary is sent with every
  comment of that post and shown, truncated, in the comment detail. Non-blocking: failures never delay
  moderation. Toggle in Settings → AI. Table `post_contexts` (migration 009).
- **AI training (Advanced / Enterprise, `ai_training`)** — with the collection on, moderators write a note
  whenever a decision reinforces or corrects the AI verdict (queue decisions, hiding an approved comment,
  restoring a hidden one, deciding an appeal); notes can also be added afterwards from the ⋯ menu. After N
  notes collection stops and Sonnet proposes a new, inactive prompt version to review. Works in development
  mode too. Tables `ai_training_sessions`, `ai_training_notes` (migration 010).
- **Edited-comment re-analysis (Pro, `edit_recheck`)** — an approved or queued comment edited by its author
  is re-evaluated after a configurable quiet delay (each edit restarts the wait), only if the words really
  changed (case, punctuation, spaces and accents are ignored). Settings choose which states to watch and
  whether a problem hides the comment or queues it; a moderator's decision is never overturned
  automatically. Needs the `bin/recheck-edits.php` cron every minute (migrations 011, 012).
- **Manual re-evaluation (admins)** — "Re-evaluate with AI" in the ⋯ menu of the review queue, Approved and
  Hidden lists; rereads the current text from Facebook and runs the full pipeline again.
- **Prompt usage & effectiveness (Enterprise, `prompt_stats`)** — per prompt version: evaluations, autonomous
  decisions later overturned by a moderator (too permissive / too strict), escalations and how they were
  resolved, average confidence and error rate per confidence band; filter for production / development data.
  Four summary cards on the public policy page (and `statistics` in its JSON).
- **Push notifications and installable PWA** — Web Push for review, report, appeal and test events with a
  short "Review: / Report: / Appeal:" prefix; service worker with offline page; bottom tab bar.
- **Admin password reset** — admins can reset another local user's password with a one-time temporary
  password (forced change at next login); audited, never on their own account.
- **Custom branding** — an uploaded icon becomes the menu logo, favicon and PWA icon (default fallback).
- **Per-page AI thresholds** — slider and integer percentages, toggles for fact-check / whataboutism.
- **Webhook debug (`advanced_audit`)** — diagnostic view of Meta events; now stores an "in progress" state
  and records interrupted runs (timeouts, fatal errors) instead of leaving the result empty.
- **GDPR data-subject rights — access/export/anonymisation (arts. 15/17/20 GDPR)** — new admin panel in
  Settings → Privacy: search by Facebook ID, internal ID or appeal token; full JSON export of linked data;
  irreversible anonymisation with double confirmation and mandatory reason (never a physical DELETE, same
  scheme as `RetentionService`). Every action is logged in `gdpr_audit_log` (accountability, art. 5.2).
  `GET/POST /api/gdpr/*`, `GdprService`/`GdprController`, admin-only.
- **LIA — Legitimate Interest Assessment (art. 6.1.f GDPR)** — balancing document generated dynamically like
  the DPIA, with the three standard EDPB/WP29 tests (purpose/necessity/balancing) and the installation's real
  statistics. Includes the balancing on minors (Recital 38). `GET /api/lia`, template `public/lia.php`.
- **Automatic SQL migrations on deploy** — the auto-deploy webhook (`/webhook/github`) now applies pending
  `.sql` files in `database/migrations/` after every `git pull`, tracked in `schema_migrations`. Historic
  non-idempotent migrations (002, 003) are detected by checking the column they introduce. Manual use:
  `php bin/migrate.php`.
- **`beta` (test) / `main` (customers) release channels** — `beta` auto-deploys to staging; `main` is promoted
  with a fast-forward merge once `beta` is verified. See `docs/deployment-security.md` §9.
- **Anonymised review queue** — human moderators only see an internal pseudonym (`User #ID`), never the real
  Facebook name; `display_name` is excluded from `/api/queue` and `/api/queue/reportable`.
- **DPIA export (art. 35 GDPR)** — generated dynamically from Settings → Privacy Policy with the installation's
  real data (controller, retention, live statistics); covers processing, legal basis, WP248 risk factors,
  8 risks with initial/residual level, mitigations, DPO opinion, art. 36 consultation and signature block.
  `GET /api/dpia`, template `public/dpia.php`.
- **DPIA — data breach section (arts. 33–34 GDPR)** — 6 breach scenarios with likelihood, impact and notification
  duty; detection measures; 6-phase response procedure with the mandatory timings.

### Changed
- **Webhook debug: mentions** — a mention event now reports "menzione su post di un'altra pagina, non
  moderabile" with `comment_id`, `post_id` and a message excerpt instead of the generic "no comment to
  moderate"; the debug panel shows it with a "Mention" tag and filter.
- **Review queue and comment lists share one layout** — same order of badges (who decided · AI verdict ·
  signals/categories · states), notes under the comment text, ⋯ menu in the corner (also on mobile), tags
  aligned to the right; AI verdict shown as one badge coloured by outcome ("AI: Approved · 97%"), manual
  decisions with the same style ("Hidden manually"); moderator names visible only to supervisors and admins.
- "Policy AI" renamed **Prompt AI**; toggles instead of checkboxes in Settings.
- Sidebar badges hidden when the count is 0.

### Fixed
- **Fact-check: the web search is now the deciding judgment** — before auto-publishing, the search must confirm the claim is false (verdict `refuted`); the first assessment only uses the model's memory and may be wrong on recent facts. If the search finds the claim accurate or inconclusive, the draft goes to the human queue. Sources can revise the draft.
- **Fact-check: source whitelist** — search results from every turn of the search loop now feed the URL whitelist, and with no results no source is accepted (previously the filter was skipped). Source pages are only downloaded from public addresses (private ranges and redirects to them are blocked).
- **Whataboutism: the cold verification now receives the post summary** — a deflection is judged against the post topic.
- **Models that reason before answering** — the reply was read from the first content block only, so a leading `thinking`
  block produced an empty answer and sent the comment to the human queue. Text blocks are now collected by type, a
  reply with no text or cut by `max_tokens` is logged, and `ClaudeService` finally receives the logger.
- **Apache log noise** — optional OAuth keys missing from `.env` (Google, Microsoft) no longer raise an "Undefined array
  key" warning on every request; a provider without keys stays disabled, as before.
- **Retention: hidden and removed comments** — their content (and the free text of their moderation log and
  appeals) was anonymised after the general window, while their authors followed the violation window. Comments
  in a violation state (hidden, hidden reportable, awaiting legal review, removed, reported, appeal pending) now
  follow `violation_retention_days`, and an author with such a comment counts as a user with violations even if
  the counter did not increase (e.g. AI auto-hide awaiting legal review).
- The AI evaluation of a comment was replaced in the detail view by the "edited" system log entry after an edit.
- Training notes were skipped entirely while development mode was on.
- Mobile: document overflow made the tab bar scroll; settings tabs scrolled vertically; the detail sheet header
  was transparent over the notch area.
- **Privacy policy — §5.4 automatic ban** — no longer mentions a "permanent ban with prior human review" (a
  concept that does not exist in the code: `BanService` never applies permanent bans). Reworded: bans are always
  temporary and contestable afterwards by appeal.
- **Privacy policy — §11 minors** — no longer denies a foreseeable presence on a public Facebook page where age
  cannot be verified; now acknowledges it and justifies the existing safeguards (blind review, no ban on first
  violation, appeal always available) as a proportionate response under Recital 38 GDPR.
- **Public privacy policy and processing register** — removed every reference to comment "removal"; the correct
  term is "temporary hiding" (`public/privacy.php`, `public/registro.php`, `public/dpia.php`).

### Security
- **Direct access to compliance documents** — `public/.htaccess` only routed to `index.php` when the requested
  file did not exist on disk. `dpia.php`, `registro.php` and `lia.php` exist as real files, so a direct request
  served them bypassing the JWT authentication of `/api/dpia`, `/api/registro-trattamenti`, `/api/lia`. They are
  now forced through `index.php` like `dashboard.html`.

### Planned (Community edition)
- Slack / email notifications when the human queue exceeds a threshold
- Instagram support (same pipeline via Meta Graph API)

### Planned (current Pro tier)
- Flame detection & post lock
- Bot & coordinated campaign detection
- Meta account metadata integration (account age, follower count)
- Scheduled report export (PDF/CSV)
- Policy test mode

### In design — Advanced tier (launching soon, separate license)
A higher tier for high-volume pages, focused on proactive risk prediction and editorial intelligence. These
features will require a separate license key when released.
- **Dual confidence scoring** — alongside the "probability of violation" the AI will score a "probability of
  genuine value" for each comment, so the dashboard can sort by either axis and surface high-quality comments
  worth amplifying.
- **Topic-aware analytics & proactive per-post alerts** — posts auto-tagged by topic; engagement and incident
  rates per topic; a risk score predicted from historical patterns when a new post is published.

---

## [1.5.0] — 2026-05-29

### Added
- **Whataboutism detection (PRO)** — detects the rhetorical deflection fallacy ("what about the foibe?", "but X
  did worse?") with an editorial draft reply that brings the discussion back on topic; parallel to fact-check but
  without web search. Auto-publishes above a threshold (default `0.95`) after a cold-check by a second Sonnet
  call; below it → human queue with the draft ready. New `moderation_log` fields: `ai_whataboutism_suggested`,
  `ai_whataboutism_draft`, `ai_whataboutism_confidence`, `ai_whataboutism_latency_ms`. New `final_action` value
  `auto_whataboutism_replied`. Per-page toggle `whataboutism_enabled`; global setting
  `whataboutism_auto_publish_threshold`. Collision policy: if fact-check is also active it wins and
  whataboutism goes to human review without auto-publishing.
- **AI signal badges in approved and hidden comments** — dedicated chips ("🔍 Fact-check", "↩️ Whataboutism")
  independent of the final decision, to see WHAT the AI had flagged even after a human override.
- **Filter by AI signals** — query param `signal` on `/api/comments/approved`, `/api/comments/hidden`,
  `/api/bans/comments`; filter bar in both screens, combinable with `decided_by`.
- **Filter by AI category** — query param `category` (sanitised `JSON_CONTAINS`) and a dropdown fed by `CAT_LABELS`.
- **Per-category coloured chips** — thematic palette via the new `categoryChip(cat)` helper in `config.js`.
- **Sonnet sub-calls counter** — new `sonnet_subcalls` metric (fact_check + whataboutism) in `/api/stats`.
- **Pro wall counter** — the locked Reports screen shows how many reports have accumulated.
- **Hidden queue includes pending reportable** — `escalated_reportable` comments now also appear in Hidden
  comments, marked "⏳ awaiting legal review", distinct from the generic "⚠️ reportable".
- **Explicit decider badge** — when `human_user_id` is missing the chip shows "Hidden by AI" (it was empty).

### Changed
- **Pro/Free alignment** — `reportable_queue` and `advanced_stats` are now really gated by the license server
  (they were declared Pro on the landing page but free in the code). The UI hides them behind the Pro wall.
- **Stats split** — `/api/stats` always returns the basic counters; chart fields (`by_stage`, `by_ai_decision`,
  `sonnet_subcalls`, 30-day trends) only with the `advanced_stats` feature.
- **Unified landing pricing cards** — 3 cards (Free / Pro / Advanced) with the same anatomy.
- **Advanced pricing** — €29.90/month or €299/year (17% yearly discount); follows the billing toggle with Pro.
- **Slack/email + Instagram** moved from "Pro coming soon" to "Community coming soon" (basic utility, not
  editorial gating).
- **README + landing** — separate Pro/Free sections; "Newsroom" renamed Advanced everywhere; license feature
  keys are not published in public docs (they remain only in `LicenseService::KNOWN_FEATURES`).
- **URLs in replies** — removed the "no link" warnings from the fact-check and whataboutism prompts and modals:
  Facebook accepts links in Page replies.
- **Commit identity tracking** — local git config fixed to `checco83casali <checco83@gmail.com>`.

### Fixed
- **Broken stats `by_stage`** — the `(array)` cast on an Illuminate Collection exposed internal properties as JSON
  keys, hiding the real data. Replaced with `->all()` + `array_map('intval')`; same preventive fix on
  `by_ai_decision`.
- **Invisible prices on the landing** — the CSS selector `.plan-price span` also squashed the
  `<span id="price-display">` and `<span id="adv-price-display">` holding the whole price on Pro/Advanced.
  Narrowed to `.price-suffix`.

### Migration required
- **`002_whataboutism.sql`** — ALTER on `moderation_log` (+4 whataboutism columns), `page_settings` (+toggle),
  `app_settings` (+threshold). Run once on existing installations.

---

## [1.0.0] — 2025-01-01

### Added
- **AI moderation pipeline**: Claude Haiku → Sonnet → Human escalation
- **Meta Graph API integration**: Facebook page webhooks, comment capture and deletion
- **OAuth2 authentication**: Google, Meta (Facebook), Microsoft
- **Ban system**: comment-level and user-level bans with recidivism tracking (temp → permanent)
- **Policy management**: versioned system prompts, one active policy at a time
- **Human review queue**: prioritised dashboard with AI context per comment
- **Admin dashboard**: dark-theme SPA (HTML/JS, no framework dependency)
- **Embeddable widget**: `connect.js` for Facebook page connection
- **CLI installer**: `install.php` with guided setup
- **Full audit trail**: every AI and human decision logged with model, confidence, latency
- **Learning data export**: human ban decisions available as structured data for policy refinement
- **MIT License**

[Unreleased]: https://github.com/checco83casali/social-moderation-hub/compare/v2.0.1...HEAD
[2.0.1]: https://github.com/checco83casali/social-moderation-hub/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/checco83casali/social-moderation-hub/compare/v1.6.0...v2.0.0
[1.6.0]: https://github.com/checco83casali/social-moderation-hub/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/checco83casali/social-moderation-hub/compare/v1.0.0...v1.5.0
[1.0.0]: https://github.com/checco83casali/social-moderation-hub/releases/tag/v1.0.0
