// ── Settings tab switcher ─────────────────────────────────────────
function switchSettingsTab(tab) {
  ['moderazione','messaggi','ai','privacy','sistema','licenza'].forEach(t => {
    const panel = document.getElementById('stab-' + t);
    const btn   = document.getElementById('stab-btn-' + t);
    if (panel) panel.style.display = t === tab ? '' : 'none';
    if (btn) {
      btn.style.color        = t === tab ? 'var(--text)' : 'var(--muted)';
      btn.style.borderBottom = t === tab ? '2px solid var(--accent)' : '2px solid transparent';
    }
  });
}

// ── Settings ──────────────────────────────────────────────────────
async function loadSettings() {
  try {
    const d = await api('/settings');
    const h = Math.round(parseFloat(d.haiku_confidence_threshold  ?? 0.80) * 100);
    const s = Math.round(parseFloat(d.sonnet_confidence_threshold ?? 0.70) * 100);
    const r = parseInt(d.recidivism_comment_ban_limit  ?? 3, 10);

    document.getElementById('set-haiku-range').value  = h;
    document.getElementById('set-haiku-val').value    = h;
    document.getElementById('set-sonnet-range').value = s;
    document.getElementById('set-sonnet-val').value   = s;
    document.getElementById('set-recid').value        = r;

    const rmw = parseInt(d.reason_max_words ?? 40, 10);
    const rmwEl = document.getElementById('set-reason-max-words');
    if (rmwEl) rmwEl.value = rmw;
    const pxEl = document.getElementById('set-queue-post-excerpt-words');
    if (pxEl) pxEl.value = parseInt(d.queue_post_excerpt_words ?? 25, 10);

    // Filtri prima dell'AI
    const emojiOn = document.getElementById('set-emoji-filter-enabled');
    if (emojiOn) emojiOn.checked = d.emoji_filter_enabled !== false;
    const emojiList = document.getElementById('emoji-filter-blacklist');
    if (emojiList) emojiList.textContent = (d.emoji_filter_blacklist || []).join(' ');

    // Ban escalation
    const bl1 = document.getElementById('set-ban-l1-hours'); if (bl1) bl1.value = parseInt(d.ban_level_1_hours ?? 1, 10);
    const bl2 = document.getElementById('set-ban-l2-days');  if (bl2) bl2.value = parseInt(d.ban_level_2_days  ?? 7, 10);
    const bl3 = document.getElementById('set-ban-l3-days');  if (bl3) bl3.value = parseInt(d.ban_level_3_days  ?? 30, 10);

    // Timezone
    const tzEl = document.getElementById('set-timezone'); if (tzEl) tzEl.value = d.app_timezone ?? 'Europe/Rome';

    const replyEnabled = !!d.removal_reply_enabled;
    const replyToggle  = document.getElementById('set-reply-enabled');
    if (replyToggle) replyToggle.checked = replyEnabled;
    onReplyEnabledChange(replyEnabled);

    // Dev mode toggle
    const devToggle = document.getElementById('set-dev-mode');
    if (devToggle) {
      devToggle.checked = !!d.dev_mode;
      onDevModeChange(!!d.dev_mode);
    }

    // ── Privacy Policy fields (admin only) ──────────────────────────
    const setVal = (id, val) => { const el = document.getElementById(id); if (el) el.value = val ?? ''; };
    setVal('set-app-url',              d.app_url                       ?? '');
    setVal('set-privacy-org-name',     d.privacy_org_name              ?? '');
    setVal('set-privacy-org-address',  d.privacy_org_address           ?? '');
    setVal('set-privacy-org-email',    d.privacy_org_email             ?? '');
    setVal('set-privacy-org-country',  d.privacy_org_country           ?? '');
    setVal('set-privacy-policy-date',  d.privacy_policy_date           ?? '');
    setVal('set-privacy-supervisory',  d.privacy_supervisory_authority ?? '');

    // Update preview links with actual app_url if available, else use relative path
    const appUrlForLinks = /^https?:\/\//i.test(d.app_url ?? '') ? d.app_url.replace(/\/$/, '') : '';
    const privLink   = document.getElementById('privacy-preview-link');
    const policyLink = document.getElementById('public-policy-link');
    if (privLink)   privLink.href   = appUrlForLinks ? appUrlForLinks + '/privacy'        : '/privacy';
    if (policyLink) policyLink.href = appUrlForLinks ? appUrlForLinks + '/public/policy'  : '/public/policy';

    const me      = await api('/me');
    const isAdmin = me.role === 'admin';
    document.getElementById('settings-save-btn').disabled = !isAdmin;
    document.getElementById('settings-admin-note').style.display = isAdmin ? 'none' : 'block';

    // Privacy panel, Dev mode panel e diritti dell'interessato: solo admin
    const privPanel  = document.getElementById('privacy-settings-panel');
    const devPanel   = document.getElementById('dev-mode-panel');
    const replyPanel = document.getElementById('reply-settings-panel');
    const gdprPanel  = document.getElementById('gdpr-dsar-panel');
    if (privPanel)  privPanel.style.display  = isAdmin ? 'block' : 'none';
    if (devPanel)   devPanel.style.display   = isAdmin ? 'block' : 'none';
    if (replyPanel) replyPanel.style.display = isAdmin ? 'block' : 'none';
    if (gdprPanel)  gdprPanel.style.display  = isAdmin ? 'block' : 'none';
    if (gdprPanel && isAdmin) loadGdprAuditLog();
    const featPanel = document.getElementById('ai-features-panel');
    if (featPanel) featPanel.classList.toggle('ai-panel--hidden', !isAdmin);
    const modelPanel = document.getElementById('ai-model-panel');
    if (modelPanel) modelPanel.style.display = isAdmin ? 'block' : 'none';
    const costPanel = document.getElementById('ai-cost-panel');
    if (costPanel) costPanel.style.display = isAdmin ? 'block' : 'none';
    const brandingPanel = document.getElementById('branding-panel');
    if (brandingPanel) brandingPanel.style.display = isAdmin ? 'block' : 'none';
    if (brandingPanel && isAdmin && typeof loadBranding === 'function') loadBranding();
    const whdPanel = document.getElementById('webhook-debug-panel');
    // Debug webhook: admin + licenza del registro audit (come LicenseService::canViewAudit())
    const lf = d.license?.features ?? [];
    const canDebug = isAdmin && (lf.includes('advanced_audit') || lf.includes('advanced_stats'));
    if (whdPanel) whdPanel.style.display = canDebug ? 'block' : 'none';
    if (whdPanel && canDebug && typeof loadWebhookDebug === 'function') loadWebhookDebug();

    if (!isAdmin) {
      document.getElementById('settings-save-btn').style.opacity = '.4';
      document.getElementById('settings-save-btn').style.cursor  = 'not-allowed';
    }

    // ── Claude AI key panel (admin only) ────────────────────────────
    const claudePanel = document.getElementById('claude-key-panel');
    if (claudePanel) claudePanel.style.display = isAdmin ? 'block' : 'none';
    if (isAdmin) {
      const keyInput = document.getElementById('set-anthropic-key');
      if (keyInput) {
        keyInput.placeholder = d.anthropic_api_key_set
          ? 'Attuale: ' + (d.anthropic_api_key_masked ?? '…') + ' — lascia vuoto per non modificare'
          : 'Inserisci la chiave sk-ant-…';
        keyInput.value = '';
      }
    }

    // ── License & Pro panels (admin only) ───────────────────────────
    if (isAdmin) {
      const lic = d.license ?? {};
      applyLicensePanel(lic);
      applyProFieldLocks(lic);

      // PRO: data retention
      const retEl = document.getElementById('set-data-retention-days');
      if (retEl) retEl.value = parseInt(d.data_retention_days ?? 0, 10);
      const violRetEl = document.getElementById('set-violation-retention-days');
      if (violRetEl) violRetEl.value = parseInt(d.violation_retention_days ?? 0, 10);
      const repRetEl = document.getElementById('set-reportable-retention-days');
      if (repRetEl) repRetEl.value = parseInt(d.reportable_retention_days ?? 180, 10);
      loadRetentionStatus();

      // Funzioni AI accese/spente. Fact-check e whataboutism senza licenza: interruttore
      // bloccato con la nota, e il valore salvato non viene toccato.
      const fcOn = document.getElementById('set-fact-check-enabled');
      if (fcOn) fcOn.onchange = () => applyFactCheckPublishState(fcOn.checked && !fcOn.disabled);
      const wbOn = document.getElementById('set-whataboutism-enabled');
      const edOn = document.getElementById('set-editorial-enabled');
      if (fcOn) { fcOn.checked = !!d.fact_check_enabled;   fcOn.disabled = !d.fact_check_available; }
      if (wbOn) { wbOn.checked = !!d.whataboutism_enabled; wbOn.disabled = !d.whataboutism_available; }
      if (edOn) edOn.checked = !!d.editorial_review_enabled;
      document.getElementById('whataboutism-locked')?.classList.toggle('is-on', !d.whataboutism_available);

      // Soglia di pubblicazione automatica: vale solo con il fact-check acceso
      applyFactCheckPublishState(!!d.fact_check_enabled && !!d.fact_check_available);

      // Modelli e ragionamento AI
      const mf = document.getElementById('set-model-fast'), md = document.getElementById('set-model-deep');
      if (mf) { mf.value = d.ai_model_fast || ''; mf.placeholder = d.ai_model_fast_default || 'predefinito'; }
      if (md) { md.value = d.ai_model_deep || ''; md.placeholder = d.ai_model_deep_default || 'predefinito'; }
      const ef = document.getElementById('set-effort-fast'), ed = document.getElementById('set-effort-deep');
      if (ef) ef.value = d.ai_effort_fast || 'medium';
      if (ed) ed.value = d.ai_effort_deep || 'medium';

      // Cache del prompt (Enterprise): senza licenza il pannello resta visibile ma bloccato
      const cachePanel = document.getElementById('ai-cache-panel');
      if (cachePanel) {
        cachePanel.style.display = 'block';
        const cacheOn = document.getElementById('set-prompt-cache');
        const cacheTtl = document.getElementById('set-prompt-cache-ttl');
        const allowed = !!d.prompt_cache_available;
        cacheOn.checked  = allowed && !!d.ai_prompt_cache;
        cacheTtl.value   = d.ai_prompt_cache_ttl || '5m';
        cacheOn.disabled = cacheTtl.disabled = !allowed;
        document.getElementById('prompt-cache-locked').style.display = allowed ? 'none' : 'block';
      }

      // Costi AI stimati
      const costEl = document.getElementById('set-public-cost-enabled');
      if (costEl) costEl.checked = !!d.public_cost_enabled;
      loadAiCosts();

      // PRO: training AI
      loadAiTraining();

      // PRO: contesto del post
      const pcEl = document.getElementById('set-post-context-enabled');
      if (pcEl) pcEl.checked = !!d.post_context_enabled;

      // PRO: rianalisi commenti modificati
      const erSet = (id, fn) => { const el = document.getElementById(id); if (el) fn(el); };
      erSet('set-edit-recheck-enabled',  el => el.checked = !!d.edit_recheck_enabled);
      erSet('set-edit-recheck-delay',    el => el.value   = parseInt(d.edit_recheck_delay_min ?? 5, 10));
      erSet('set-edit-recheck-approved', el => el.checked = !!d.edit_recheck_approved);
      erSet('set-edit-recheck-queue',    el => el.checked = !!d.edit_recheck_queue);
      erSet('set-edit-recheck-action',   el => el.value   = d.edit_recheck_action === 'queue' ? 'queue' : 'hide');

      // PRO: fact-check auto-publish threshold
      const fcEl = document.getElementById('set-fact-check-threshold');
      if (fcEl) {
        const fcPct = Math.round(parseFloat(d.fact_check_auto_publish_threshold ?? 0.90) * 100);
        fcEl.value = fcPct;
        const fcRange = document.getElementById('set-fc-range');
        if (fcRange) fcRange.value = fcPct;
      }

      // PRO: hide reply templates
      setVal('set-hide-reply-template',            d.hide_reply_template            ?? '');
      setVal('set-hide-reportable-reply-template', d.hide_reportable_reply_template ?? '');

      // PRO: ban notification templates
      setVal('set-ban-warning-template',       d.ban_warning_template       ?? '');
      setVal('set-ban-notification-template',  d.ban_notification_template  ?? '');
      setVal('set-banned-user-hide-template',  d.banned_user_hide_template  ?? '');
    }

  } catch (e) { toast('Errore caricamento impostazioni', 'err'); }
}

// ── License panel display ─────────────────────────────────────────
function applyLicensePanel(lic) {
  const panel = document.getElementById('license-panel');
  if (!panel) return;
  panel.style.display = 'block';

  const statusEl  = document.getElementById('lic-status');
  const planEl    = document.getElementById('lic-plan');
  const featEl    = document.getElementById('lic-features');
  const expiresEl = document.getElementById('lic-expires');
  const offlineEl = document.getElementById('lic-offline-warn');
  const keyInput  = document.getElementById('lic-key-input');

  const statusLabels = {
    valid:       '✅ Attiva',
    free:        '○ Community (gratuita)',
    invalid:     '✗ Non valida',
    expired:     '⚠ Scaduta',
    unreachable: '⚠ Server irraggiungibile',
  };

  if (statusEl)  statusEl.textContent  = statusLabels[lic.status] ?? lic.status ?? '—';
  if (planEl)    planEl.textContent    = lic.plan ? lic.plan.toUpperCase() : '—';
  if (expiresEl) expiresEl.textContent = lic.expires_at ? new Date(lic.expires_at).toLocaleDateString('it-IT') : '—';
  if (offlineEl) offlineEl.style.display = lic.offline_mode ? 'block' : 'none';

  if (featEl) {
    const display = lic.features_display ?? [];
    featEl.innerHTML = display.length
      ? display.map(f =>
          f.active
            ? `<span class="badge badge-pro">${esc(f.label)}</span>`
            : `<span style="font-size:11px;color:var(--muted);padding:2px 9px;border:1px solid var(--border);border-radius:10px;display:inline-block;margin:2px 2px">${esc(f.label)}</span>`
        ).join(' ')
      : '<span style="color:var(--muted);font-size:12px">Nessuna funzionalità Pro attiva</span>';
  }

  if (keyInput && lic.key_masked) keyInput.placeholder = lic.key_masked;

  // External licensing disabled (LICENSE_OFFLINE_MODE=true):
  // hide the whole activate/refresh/deactivate flow, show the explanatory banner.
  const externalDisabled = !!lic.external_disabled;
  const extMsg     = document.getElementById('lic-external-disabled-msg');
  const actForm    = document.getElementById('lic-activate-form');
  const actButtons = document.getElementById('lic-activate-buttons');
  const offlineEl2 = document.getElementById('lic-offline-warn');
  if (extMsg)     extMsg.style.display     = externalDisabled ? 'block' : 'none';
  if (actForm)    actForm.style.display    = externalDisabled ? 'none'  : 'grid';
  if (actButtons) actButtons.style.display = externalDisabled ? 'none'  : 'flex';
  // The "server unreachable" warning is irrelevant when we don't talk to a server.
  if (externalDisabled && offlineEl2) offlineEl2.style.display = 'none';

  // Show/hide deactivate button (only relevant when not in external_disabled mode)
  const deactBtn = document.getElementById('lic-deactivate-btn');
  if (deactBtn) deactBtn.style.display = (!externalDisabled && lic.status === 'valid') ? 'inline-flex' : 'none';
}

// ── Pro field lock overlay ────────────────────────────────────────
// Interruttori delle funzioni AI: un interruttore bloccato (senza licenza) non si invia mai.
function aiFeaturePayload() {
  const out = {};
  [['set-fact-check-enabled', 'fact_check_enabled'],
   ['set-whataboutism-enabled', 'whataboutism_enabled'],
   ['set-editorial-enabled', 'editorial_review_enabled']].forEach(([id, key]) => {
    const el = document.getElementById(id);
    if (el && !el.disabled) out[key] = el.checked;
  });
  return out;
}

// Soglia di pubblicazione automatica: attenuata e con nota se il fact-check è spento, valore intatto.
function applyFactCheckPublishState(factCheckOn) {
  document.getElementById('fact-check-threshold-box')?.classList.toggle('ai-dim', !factCheckOn);
  document.getElementById('fact-check-publish-disabled-note')?.classList.toggle('is-on', !factCheckOn);
}

function applyProFieldLocks(lic) {
  const isPro = lic.is_pro ?? false;
  const proSections = document.querySelectorAll('[data-pro-feature]');
  proSections.forEach(section => {
    const feature  = section.dataset.proFeature;
    const unlocked = isPro && (lic.features ?? []).includes(feature);
    const lockEl   = section.querySelector('.pro-lock-overlay');
    const inputs   = section.querySelectorAll('input, textarea, select, button:not(.pro-lock-ignore)');

    if (lockEl) lockEl.style.display = unlocked ? 'none' : 'flex';
    inputs.forEach(el => { el.disabled = !unlocked; });
  });
}

// ── Costi AI stimati (admin) ──────────────────────────────────────
async function loadAiCosts() {
  const box = document.getElementById('ai-cost-body');
  if (!box) return;
  let d;
  try { d = await api('/usage/costs'); }
  catch (e) { box.textContent = 'Costi non disponibili: ' + e.message; return; }
  // Dimensione reale del prompt, nel testo del pannello «Cache del prompt»
  const sizeEl = document.getElementById('prompt-cache-size');
  if (sizeEl && d.prompt_tokens_avg) sizeEl.textContent = `circa ${Number(d.prompt_tokens_avg).toLocaleString('it-IT')} token, misurati sulle ultime chiamate`;
  if (!d.by_type.length) {
    box.textContent = 'Ancora nessun dato: la registrazione parte dalle prossime chiamate all’AI.';
    return;
  }
  const usd = (v, digits = 2) => Number(v).toLocaleString('it-IT', { minimumFractionDigits: digits, maximumFractionDigits: digits }) + ' USD';
  const num = v => Number(v).toLocaleString('it-IT');
  const cell = 'padding:6px 8px;border-bottom:1px solid var(--border);text-align:right;white-space:nowrap';
  const first = 'padding:6px 8px;border-bottom:1px solid var(--border);text-align:left';
  const rows = d.by_type.map(r => `<tr><td style="${first}">${esc(r.label)}</td><td style="${cell}">${num(r.calls)}</td>
    <td style="${cell}">${num(r.input_tokens)}</td><td style="${cell}">${num(r.cache_read_tokens)}</td><td style="${cell}">${num(r.output_tokens)}</td><td style="${cell}">${usd(r.cost_usd, 4)}</td></tr>`).join('');
  const t = d.totals;
  const bold = 'font-weight:600;';
  const totalRow = `<tr><td style="${first}${bold}">Totale</td><td style="${cell}${bold}">${num(t.calls)}</td>
    <td style="${cell}${bold}">${num(t.input_tokens)}</td><td style="${cell}${bold}">${num(t.cache_read_tokens)}</td><td style="${cell}${bold}">${num(t.output_tokens)}</td><td style="${cell}${bold}">${usd(t.cost_usd, 4)}</td></tr>`;
  box.innerHTML = `<div style="margin-bottom:10px">Ultimi ${num(d.period_days)} giorni: <strong>${usd(d.total_usd)}</strong>
      · media moderazione per commento: <strong>${d.moderation_avg_usd === null ? '—' : usd(d.moderation_avg_usd, 4)}</strong>
      (${num(d.evaluations)} valutazioni)</div>
    <table style="width:100%;border-collapse:collapse;margin-bottom:10px">
      <thead><tr><th style="${first}">Funzione</th><th style="${cell}">Chiamate</th><th style="${cell}">Token input</th><th style="${cell}">Da cache</th><th style="${cell}">Token output</th><th style="${cell}">Costo</th></tr></thead>
      <tbody>${rows}${totalRow}</tbody>
    </table>`
    + (d.unpriced_calls ? `<div style="color:var(--warn)">${num(d.unpriced_calls)} chiamate di un modello non a listino non sono incluse nel costo.</div>` : '');
}

// ── Training AI (Pro) ─────────────────────────────────────────────
async function loadAiTraining() {
  const tg = document.getElementById('set-ai-training-enabled');
  if (!tg) return;
  let d;
  try { d = await api('/ai-training'); } catch (_) { return; }
  const limitEl = document.getElementById('set-ai-training-limit');
  tg.checked = !!d.active;
  document.getElementById('ai-training-label').textContent = d.active ? 'Training AI attivo' : 'Training AI disattivo';
  if (limitEl) { limitEl.value = d.active ? d.target : (d.limit || 30); limitEl.disabled = !!d.active || !d.licensed; }
  const prog = document.getElementById('ai-training-progress');
  prog.style.display = d.active ? 'block' : 'none';
  if (d.active) {
    document.getElementById('ai-training-count').textContent = `${d.count} / ${d.target}`;
    document.getElementById('ai-training-bar').style.width = Math.min(100, d.target ? (d.count / d.target) * 100 : 0) + '%';
  }
  renderAiTrainingLast(d.last);
}

function renderAiTrainingLast(l) {
  const box = document.getElementById('ai-training-last');
  if (!box) return;
  if (!l) { box.style.display = 'none'; return; }
  const states = { active: 'in corso', analyzing: 'analisi in corso…', done: 'completata', stopped: 'fermata', failed: 'analisi non riuscita' };
  let h = `<div style="font-weight:600;margin-bottom:6px">Ultima raccolta: ${esc(states[l.status] || l.status)}</div>
    <div style="color:var(--muted)">${l.count} note (${l.reinforce} rinforzi · ${l.correct} correzioni)</div>`;
  if (l.status === 'done' && l.summary) {
    h += `<div style="margin-top:10px;white-space:pre-wrap">${esc(l.summary)}</div>`;
    if (l.proposed_policy_id) h += `<button class="btn-primary" style="margin-top:12px" onclick="openProposedPrompt(${l.proposed_policy_id})">Apri la proposta di prompt</button>`;
  }
  if (l.status === 'failed' && l.error) h += `<div style="margin-top:8px;color:var(--danger)">${esc(l.error)}</div>`;
  if (['failed', 'stopped', 'done'].includes(l.status) && l.count >= 3) h += `<button class="btn-secondary" style="margin-top:12px;margin-left:${l.status === 'done' && l.proposed_policy_id ? '8px' : '0'}" onclick="retryAiTraining()">${l.status === 'done' ? 'Rigenera la proposta' : 'Analizza ora'}</button>`;
  if (l.status === 'analyzing') { setTimeout(loadAiTraining, 8000); }
  box.innerHTML = h;
  box.style.display = 'block';
}

async function toggleAiTraining(on) {
  const tg = document.getElementById('set-ai-training-enabled');
  try {
    const limit = parseInt(document.getElementById('set-ai-training-limit').value, 10) || 30;
    await api('/ai-training', 'POST', { enabled: on, limit });
    toast(on ? 'Training AI attivato' : 'Training AI fermato', 'ok');
  } catch (e) {
    if (tg) tg.checked = !on;
    toast('Errore: ' + e.message, 'err');
  }
  loadAiTraining();
  if (typeof loadTrainingStatus === 'function') loadTrainingStatus();
}

async function retryAiTraining() {
  try {
    await api('/ai-training/analyze', 'POST');
    toast('Analisi avviata: ci vuole circa un minuto', 'ok');
  } catch (e) { toast('Errore: ' + e.message, 'err'); }
  setTimeout(loadAiTraining, 1500);
}

function openProposedPrompt(policyId) {
  document.querySelector('[data-screen="policy"]')?.click();
  setTimeout(() => { if (typeof viewPolicy === 'function') viewPolicy(policyId); }, 400);
}

// ── Activate license ──────────────────────────────────────────────
async function activateLicense() {
  const keyEl    = document.getElementById('lic-key-input');
  const domainEl = document.getElementById('lic-domain-input');
  const key      = keyEl?.value?.trim() ?? '';
  if (!key) { toast('Inserisci una chiave di licenza', 'err'); return; }

  try {
    const res = await api('/license', 'PUT', {
      key,
      domain: domainEl?.value?.trim() ?? '',
    });
    if (res.ok) {
      toast('Licenza attivata con successo', 'ok');
      loadSettings(); // reload to update all Pro panels
    } else {
      toast('Attivazione fallita: ' + (res.error ?? res.status), 'err');
    }
  } catch (e) { toast('Errore attivazione licenza', 'err'); }
}

// ── Deactivate license ────────────────────────────────────────────
async function deactivateLicense() {
  if (!(await confirmDialog({
    title: 'Disattivare la licenza Pro?',
    message: 'Le funzionalità Pro verranno disabilitate immediatamente.',
    confirmLabel: 'Disattiva',
    danger: true,
  }))) return;
  try {
    await api('/license', 'DELETE');
    toast('Licenza disattivata', 'ok');
    loadSettings();
  } catch (e) { toast('Errore disattivazione', 'err'); }
}

// ── Force refresh license ─────────────────────────────────────────
async function refreshLicense() {
  try {
    const res = await api('/license/refresh', 'POST');
    toast(res.ok ? 'Licenza aggiornata' : ('Aggiornamento: ' + res.status), res.ok ? 'ok' : 'warn');
    loadSettings();
  } catch (e) { toast('Errore aggiornamento licenza', 'err'); }
}

async function saveSettings() {
  const haikuPct  = parseInt(document.getElementById('set-haiku-val').value, 10);
  const sonnetPct = parseInt(document.getElementById('set-sonnet-val').value, 10);
  const haiku     = haikuPct  / 100;
  const sonnet    = sonnetPct / 100;
  const recid     = parseInt(document.getElementById('set-recid').value, 10);
  const devMode   = document.getElementById('set-dev-mode')?.checked ?? false;

  if (isNaN(haikuPct) || haikuPct < 1 || haikuPct > 100 ||
      isNaN(sonnetPct) || sonnetPct < 1 || sonnetPct > 100 ||
      isNaN(recid) || recid < 1) {
    toast('Valori non validi', 'err');
    return;
  }
  if (sonnetPct >= haikuPct) {
    toast('La soglia Sonnet deve essere inferiore alla soglia Haiku', 'err');
    return;
  }
  const reasonMaxWords   = parseInt(document.getElementById('set-reason-max-words')?.value ?? 40, 10);
  const excerptWords     = parseInt(document.getElementById('set-queue-post-excerpt-words')?.value, 10);
  const replyEnabled     = document.getElementById('set-reply-enabled')?.checked ?? true;

  // Ban escalation
  const banL1Hours = parseInt(document.getElementById('set-ban-l1-hours')?.value ?? 1, 10);
  const banL2Days  = parseInt(document.getElementById('set-ban-l2-days')?.value  ?? 7, 10);
  const banL3Days  = parseInt(document.getElementById('set-ban-l3-days')?.value  ?? 30, 10);
  if (isNaN(banL1Hours) || banL1Hours < 1 || isNaN(banL2Days) || banL2Days < 1 || isNaN(banL3Days) || banL3Days < 1) {
    toast('Valori escalation ban non validi', 'err'); return;
  }

  // Timezone
  const timezone = document.getElementById('set-timezone')?.value ?? 'Europe/Rome';

  // ── Privacy Policy fields ────────────────────────────────────────
  const privEmail = document.getElementById('set-privacy-org-email')?.value?.trim() ?? '';
  if (privEmail && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(privEmail)) {
    toast('Email privacy non valida', 'err'); return;
  }
  const appUrl = (document.getElementById('set-app-url')?.value?.trim() ?? '').replace(/\/$/, '');
  if (appUrl && !/^https?:\/\/.+/.test(appUrl)) {
    toast('URL installazione non valido (deve iniziare con http:// o https://)', 'err'); return;
  }

  try {
    const payload = {
      haiku_confidence_threshold:    haiku,
      sonnet_confidence_threshold:   sonnet,
      recidivism_comment_ban_limit:  recid,
      dev_mode:                      devMode,
      reason_max_words:              reasonMaxWords,
      ...(Number.isInteger(excerptWords) ? { queue_post_excerpt_words: excerptWords } : {}),
      emoji_filter_enabled:          document.getElementById('set-emoji-filter-enabled')?.checked ?? true,
      removal_reply_enabled:         replyEnabled,
      public_cost_enabled:           document.getElementById('set-public-cost-enabled')?.checked ?? false,
      ai_model_fast:                 document.getElementById('set-model-fast')?.value.trim() ?? '',
      ai_model_deep:                 document.getElementById('set-model-deep')?.value.trim() ?? '',
      ai_effort_fast:                document.getElementById('set-effort-fast')?.value ?? 'medium',
      ai_effort_deep:                document.getElementById('set-effort-deep')?.value ?? 'medium',
      ...(document.getElementById('set-prompt-cache')?.disabled ? {} : {
        ai_prompt_cache:             document.getElementById('set-prompt-cache')?.checked ?? false,
        ai_prompt_cache_ttl:         document.getElementById('set-prompt-cache-ttl')?.value ?? '5m',
      }),
      ...aiFeaturePayload(),
      ban_level_1_hours:             banL1Hours,
      ban_level_2_days:              banL2Days,
      ban_level_3_days:              banL3Days,
      app_timezone:                  timezone,
      // Privacy
      app_url:                       appUrl,
      privacy_org_name:              document.getElementById('set-privacy-org-name')?.value?.trim()    ?? '',
      privacy_org_address:           document.getElementById('set-privacy-org-address')?.value?.trim() ?? '',
      privacy_org_email:             privEmail,
      privacy_org_country:           document.getElementById('set-privacy-org-country')?.value?.trim() ?? '',
      privacy_policy_date:           document.getElementById('set-privacy-policy-date')?.value?.trim() ?? '',
      privacy_supervisory_authority: document.getElementById('set-privacy-supervisory')?.value?.trim() ?? '',
    };

    // PRO fields — only send if the input exists and is enabled (not locked)
    const retEl = document.getElementById('set-data-retention-days');
    if (retEl && !retEl.disabled) {
      const retDays = parseInt(retEl.value, 10);
      if (!isNaN(retDays) && retDays >= 0) payload.data_retention_days = retDays;
    }
    const violRetEl = document.getElementById('set-violation-retention-days');
    if (violRetEl && !violRetEl.disabled) {
      const violRetDays = parseInt(violRetEl.value, 10);
      if (!isNaN(violRetDays) && violRetDays >= 0) payload.violation_retention_days = violRetDays;
    }
    const repRetEl = document.getElementById('set-reportable-retention-days');
    if (repRetEl && !repRetEl.disabled) {
      const repRetDays = parseInt(repRetEl.value, 10);
      if (!isNaN(repRetDays) && repRetDays >= 0) payload.reportable_retention_days = repRetDays;
    }
    const hideEl = document.getElementById('set-hide-reply-template');
    if (hideEl && !hideEl.disabled) payload.hide_reply_template = hideEl.value.trim();
    const hideRepEl = document.getElementById('set-hide-reportable-reply-template');
    if (hideRepEl && !hideRepEl.disabled) payload.hide_reportable_reply_template = hideRepEl.value.trim();
    const banWarnEl = document.getElementById('set-ban-warning-template');
    if (banWarnEl && !banWarnEl.disabled) payload.ban_warning_template = banWarnEl.value.trim();
    const banNotifEl = document.getElementById('set-ban-notification-template');
    if (banNotifEl && !banNotifEl.disabled) payload.ban_notification_template = banNotifEl.value.trim();
    const banHideEl = document.getElementById('set-banned-user-hide-template');
    if (banHideEl && !banHideEl.disabled) payload.banned_user_hide_template = banHideEl.value.trim();
    const pcEl = document.getElementById('set-post-context-enabled');
    if (pcEl && !pcEl.disabled) payload.post_context_enabled = pcEl.checked;
    const erOn = document.getElementById('set-edit-recheck-enabled');
    if (erOn && !erOn.disabled) {
      payload.edit_recheck_enabled   = erOn.checked;
      payload.edit_recheck_delay_min = Math.max(1, Math.min(60, parseInt(document.getElementById('set-edit-recheck-delay').value, 10) || 5));
      payload.edit_recheck_approved  = document.getElementById('set-edit-recheck-approved').checked;
      payload.edit_recheck_queue     = document.getElementById('set-edit-recheck-queue').checked;
      payload.edit_recheck_action    = document.getElementById('set-edit-recheck-action').value;
    }
    const fcThEl = document.getElementById('set-fact-check-threshold');
    if (fcThEl && !fcThEl.disabled) {
      const fcPct = parseInt(fcThEl.value, 10);
      if (!isNaN(fcPct) && fcPct >= 50 && fcPct <= 100) payload.fact_check_auto_publish_threshold = fcPct / 100;
    }
    // Anthropic API key — solo se l'utente ha inserito qualcosa
    const apiKeyEl = document.getElementById('set-anthropic-key');
    if (apiKeyEl && apiKeyEl.value.trim()) {
      payload.anthropic_api_key = apiKeyEl.value.trim();
    }

    await api('/settings', 'PUT', payload);

    // Reset campo chiave dopo salvataggio riuscito
    if (apiKeyEl && apiKeyEl.value.trim()) {
      apiKeyEl.value = '';
      await loadSettings(); // ricarica per aggiornare il placeholder con la nuova chiave mascherata
      return;
    }

    // Aggiorna i link di anteprima con il nuovo app_url
    const privLinkAfter   = document.getElementById('privacy-preview-link');
    const policyLinkAfter = document.getElementById('public-policy-link');
    if (privLinkAfter)   privLinkAfter.href   = appUrl ? appUrl + '/privacy'       : '/privacy';
    if (policyLinkAfter) policyLinkAfter.href = appUrl ? appUrl + '/public/policy' : '/public/policy';

    applyDevModeBadge(devMode);
    toast('Impostazioni salvate', 'ok');
  } catch (e) { toast(e.code === 'invalid_app_url' ? e.message : 'Errore nel salvataggio', 'err'); }
}

// ── Export log moderazione (PRO) ─────────────────────────────────
async function exportLog(format) {
  const from  = document.getElementById('export-from')?.value ?? '';
  const to    = document.getElementById('export-to')?.value   ?? '';
  const token = localStorage.getItem('mh_token');

  const params = new URLSearchParams({ format });
  if (from) params.set('from', from);
  if (to)   params.set('to',   to);

  try {
    const res = await fetch('/api/export/moderation-log?' + params.toString(), {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (res.status === 403) { toast('Funzionalità Pro richiesta', 'err'); return; }
    if (!res.ok)            { toast('Errore export log', 'err'); return; }

    const blob     = await res.blob();
    const ext      = format === 'json' ? 'json' : 'csv';
    const filename = `moderation-log-${new Date().toISOString().slice(0,10)}.${ext}`;
    const url      = URL.createObjectURL(blob);
    const a        = document.createElement('a');
    a.href         = url;
    a.download     = filename;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 10000);
    toast('Download avviato', 'ok');
  } catch (e) { toast('Errore export log', 'err'); }
}
async function openRegistro() {
  try {
    const token = localStorage.getItem('mh_token');
    const res   = await fetch('/api/registro-trattamenti', {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (!res.ok) { toast('Errore apertura registro', 'err'); return; }
    const html = await res.text();
    const blob = new Blob([html], { type: 'text/html' });
    const url  = URL.createObjectURL(blob);
    window.open(url, '_blank');
    // Revoca l'URL dopo 60s per non tenere il blob in memoria
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  } catch (e) { toast('Errore apertura registro', 'err'); }
}
async function openDpia() {
  try {
    const token = localStorage.getItem('mh_token');
    const res   = await fetch('/api/dpia', {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (!res.ok) { toast('Errore apertura DPIA', 'err'); return; }
    const html = await res.text();
    const blob = new Blob([html], { type: 'text/html' });
    const url  = URL.createObjectURL(blob);
    window.open(url, '_blank');
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  } catch (e) { toast('Errore apertura DPIA', 'err'); }
}
async function openLia() {
  try {
    const token = localStorage.getItem('mh_token');
    const res   = await fetch('/api/lia', {
      headers: { 'Authorization': `Bearer ${token}` }
    });
    if (!res.ok) { toast('Errore apertura LIA', 'err'); return; }
    const html = await res.text();
    const blob = new Blob([html], { type: 'text/html' });
    const url  = URL.createObjectURL(blob);
    window.open(url, '_blank');
    setTimeout(() => URL.revokeObjectURL(url), 60000);
  } catch (e) { toast('Errore apertura LIA', 'err'); }
}
function onDevModeChange(checked) {
  const label = document.getElementById('dev-mode-label');
  if (label) {
    label.textContent = checked ? '⚠ Modalità sviluppo ATTIVA' : 'Modalità sviluppo disattiva';
    label.style.color = checked ? 'var(--warn)' : '';
  }
}

function applyDevModeBadge(active) {
  let badge = document.getElementById('topbar-devmode-badge');
  if (active) {
    if (!badge) {
      badge = document.createElement('div');
      badge.id = 'topbar-devmode-badge';
      badge.className = 'topbar-badge';
      badge.style.cssText = 'background:rgba(247,178,68,.15);color:#f7b244;border:1px solid rgba(247,178,68,.3);font-weight:600;cursor:default';
      badge.title = 'Modalità sviluppo attiva — nessuna azione reale su Facebook o DB';
      badge.textContent = '⚠ DEV MODE';
      document.getElementById('topbar').appendChild(badge);
    }
    document.body.classList.add('dev-mode-active');
  } else {
    badge?.remove();
    document.body.classList.remove('dev-mode-active');
  }
}

// ── Reply enabled toggle ─────────────────────────────────────────
function onReplyEnabledChange(checked) {
  const gdprWarn = document.getElementById('reply-gdpr-warning');
  if (gdprWarn) {
    gdprWarn.style.display = checked ? 'none' : 'block';
    if (!checked) {
      gdprWarn.style.animation = 'none';
      setTimeout(() => { gdprWarn.style.animation = 'gdpr-pulse 0.4s ease 2'; }, 10);
    }
  }
}

// ── Local users (admin only) ──────────────────────────────────────
function openCreateUser() {
  ['cu-name', 'cu-email'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('cu-role').value = 'moderator';
  document.getElementById('cu-err').style.display = 'none';
  openModal('modal-create-user');
}

async function createLocalUser() {
  const name  = document.getElementById('cu-name').value.trim();
  const email = document.getElementById('cu-email').value.trim();
  const role  = document.getElementById('cu-role').value;
  const errEl = document.getElementById('cu-err');
  errEl.style.display = 'none';
  if (!name || !email) {
    errEl.textContent = 'Nome ed email sono obbligatori.';
    errEl.style.display = 'block';
    return;
  }
  try {
    const res = await api('/users/local', 'POST', { name, email, role });
    closeModal('modal-create-user');
    loadLocalUsers();
    showTempPassword(email, res.temp_password, false);
  } catch (e) {
    errEl.textContent = e.message || 'Errore nella creazione.';
    errEl.style.display = 'block';
  }
}

// Finestra con la password temporanea (creazione utente o reset): mostrata una sola volta.
function showTempPassword(email, password, isReset) {
  document.getElementById('tp-title').textContent = isReset ? 'Password reimpostata' : 'Utente creato';
  document.getElementById('tp-text').textContent  = isReset
    ? 'Comunica questa password temporanea all\'utente. Quella vecchia non funziona più: al prossimo accesso gli verrà chiesto di sceglierne una nuova.'
    : 'Condividi queste credenziali con l\'utente. La password è temporanea: verrà richiesto di cambiarla al primo accesso.';
  document.getElementById('tp-email').textContent    = email;
  document.getElementById('tp-password').textContent = password;
  document.getElementById('tp-copy-btn').textContent = 'Copia';
  openModal('modal-temp-password');
}

async function resetUserPassword(id, name, email) {
  if (!(await confirmDialog({
    title: 'Reimpostare la password?',
    message: `Verrà generata una nuova password temporanea per ${name || email} (${email}).\n\nLa password attuale smette di funzionare e all'accesso successivo l'utente dovrà sceglierne una nuova.`,
    confirmLabel: 'Genera password temporanea',
    danger: true,
  }))) return;
  try {
    const res = await api(`/users/local/${id}/reset-password`, 'POST');
    showTempPassword(res.email || email, res.temp_password, true);
    loadLocalUsers();
  } catch (e) {
    toast('Errore: ' + e.message, 'err');
  }
}

function copyTempPassword() {
  const pwd = document.getElementById('tp-password').textContent;
  navigator.clipboard.writeText(pwd).then(() => {
    const btn = document.getElementById('tp-copy-btn');
    btn.textContent = 'Copiata!';
    setTimeout(() => { btn.textContent = 'Copia'; }, 2000);
  });
}

async function loadLocalUsers() {
  const el = document.getElementById('local-users-list');
  if (!el) return;
  try {
    const users = await api('/users/local');
    if (!users.length) {
      el.innerHTML = '<div style="font-size:13px;color:var(--muted);padding:8px 0">Nessun utente locale creato.</div>';
      return;
    }
    el.innerHTML = `
      <table style="width:100%;border-collapse:collapse;font-size:13px">
        <thead><tr style="border-bottom:1px solid var(--border)">
          <th style="text-align:left;padding:6px 8px;color:var(--muted);font-weight:500">Nome</th>
          <th style="text-align:left;padding:6px 8px;color:var(--muted);font-weight:500">Email</th>
          <th style="text-align:left;padding:6px 8px;color:var(--muted);font-weight:500">Ruolo</th>
          <th style="text-align:left;padding:6px 8px;color:var(--muted);font-weight:500">Ultimo accesso</th>
          <th style="padding:6px 8px"></th>
        </tr></thead>
        <tbody>${users.map(u => `
          <tr style="border-bottom:1px solid var(--border)">
            <td style="padding:8px">${esc(u.name)}</td>
            <td style="padding:8px;color:var(--muted)">${esc(u.email)}</td>
            <td style="padding:8px">${{ admin: 'Admin', supervisor: 'Supervisore' }[u.role] || 'Moderatore'}</td>
            <td style="padding:8px;color:var(--muted)">${u.last_login_at ? new Date(u.last_login_at).toLocaleDateString('it-IT') : '—'}</td>
            <td style="padding:8px;text-align:right;white-space:nowrap">${Number(u.id) === currentUserId ? '' : `<button class="btn-sm" data-uid="${Number(u.id)}" data-uname="${esc(u.name)}" data-uemail="${esc(u.email)}" onclick="resetUserPassword(Number(this.dataset.uid), this.dataset.uname, this.dataset.uemail)">Reset password</button>`}</td>
          </tr>`).join('')}
        </tbody>
      </table>`;
  } catch (e) {
    el.innerHTML = '<div style="font-size:13px;color:var(--danger)">Errore caricamento utenti.</div>';
  }
}

// ── Retention status ──────────────────────────────────────────────
async function loadRetentionStatus() {
  const el = document.getElementById('retention-status-info');
  if (!el) return;

  try {
    const s = await api('/retention/status');

    if (!s.enabled) {
      el.innerHTML = '<div style="padding:10px 12px;background:var(--bg-hover);border-radius:var(--radius)">⚪ Retention disabilitata — nessuna anonimizzazione attiva.</div>';
      return;
    }

    const violNote = s.violation_retention_days > 0
      ? `, violazioni/ban <strong>${s.effective_violation_retention_days}</strong> giorni`
      : (s.retention_days > 0 ? `, violazioni/ban eredita la finestra generale (${s.effective_violation_retention_days} giorni)` : '');

    const repNote = s.effective_reportable_retention_days > 0
      ? `, segnalazioni <strong>${s.effective_reportable_retention_days}</strong> giorni` : '';

    const lr = s.last_run;
    if (!lr) {
      el.innerHTML = `<div style="padding:10px 12px;background:var(--warning-bg,#fff7ed);border:1px solid var(--warning,#fdba74);color:var(--warning-text,#9a3412);border-radius:var(--radius)">
        ⚠️ Retention impostata a <strong>${s.retention_days}</strong> giorni${violNote}${repNote} ma il cron non ha mai girato. Configura il cron sul server (vedi sotto).
      </div>`;
      return;
    }

    const finishedAt = lr.finished_at || lr.started_at;
    const finished = new Date(finishedAt.replace(' ', 'T'));
    const hoursAgo = (Date.now() - finished.getTime()) / 3.6e6;
    const stale = hoursAgo > 48; // > 2 days = cron probably not configured

    const stats = lr.anonymised || {};
    const totals = Object.values(stats).reduce((a, b) => a + (Number(b) || 0), 0);

    const palette = stale
      ? { bg: 'var(--warning-bg,#fff7ed)', bd: 'var(--warning,#fdba74)', fg: 'var(--warning-text,#9a3412)', icon: '⚠️' }
      : { bg: 'var(--success-bg,#f0fdf4)', bd: 'var(--success,#86efac)', fg: 'var(--success-text,#166534)', icon: '✅' };

    el.innerHTML = `<div style="padding:10px 12px;background:${palette.bg};border:1px solid ${palette.bd};color:${palette.fg};border-radius:var(--radius)">
      <div><strong>${palette.icon} Ultima esecuzione:</strong> ${relTime(finishedAt)} (${esc(finishedAt)})</div>
      ${lr.skipped
        ? `<div style="margin-top:4px">Esecuzione saltata: ${esc(lr.reason || '')}</div>`
        : `<div style="margin-top:4px">Cutoff: <code>${esc(lr.cutoff ?? 'n/d')}</code>${lr.violation_cutoff ? ` · Cutoff violazioni: <code>${esc(lr.violation_cutoff)}</code>` : ''} · Anonimizzati ${totals} record (commenti ${stats.comments||0}, utenti ${stats.social_users||0}, log ${stats.moderation_log||0}, ricorsi ${stats.appeal_records||0}, webhook ${stats.webhook_events||0}) · ${lr.duration_ms||0}ms</div>`
      }
      ${stale ? '<div style="margin-top:6px;font-weight:500">Il cron sembra non girare regolarmente — verifica la configurazione.</div>' : ''}
    </div>`;
  } catch (e) {
    el.innerHTML = '<div style="font-size:12px;color:var(--danger)">Errore caricamento stato retention.</div>';
  }
}