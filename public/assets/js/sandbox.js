// Test della moderazione (Enterprise, solo admin): logica della schermata.
// Markup: <template id="sb-tpl-*"> in dashboard.html · stili: classi .sb-* in app.css.
// Backend: POST /api/sandbox/moderate (SandboxController) — annulla ogni scrittura e simula Facebook.

let sandboxLicensed = true;
let sandboxHistory  = [];
let sandboxBound    = false;

const SB_ACTIONS = {
  auto_fact_checked:         'Approvato + fact-check pubblicato in automatico',
  fact_check_queued_human:   'Approvato, ma la bozza di fact-check va in coda umana',
  whataboutism_queued_human: 'Approvato, ma la bozza whataboutism va in coda umana',
  duplicate_approved:        'Approvato (commento già visto)',
  auto_hidden_banned_user:   'Nascosto (utente sospeso)',
};
const SB_STATUS = {
  approved: 'Approvato', hidden: 'Nascosto', hidden_reportable: 'Nascosto (segnalabile)',
  escalated_human: 'In coda di revisione', removed: 'Rimosso', reported_legal: 'Segnalato', pending: 'In attesa',
};
const SB_FACEBOOK = {
  hide:   'Nasconderebbe il commento',
  delete: 'Eliminerebbe il commento',
  unhide: 'Ripristinerebbe il commento',
  reply:  'Risponderebbe al commento con:',
};

// ── Utilità DOM (nessun HTML costruito a stringhe) ───────────────────────────
const sbEl     = id => document.getElementById(id);
const sbClone  = id => sbEl(id).content.firstElementChild.cloneNode(true);
const sbField  = (root, name) => root.querySelector(`[data-f="${name}"]`);
const sbShow   = (el, on) => el.classList.toggle('sb-hidden', !on);
const sbPct    = v => (v == null ? '–' : Math.round(v * 100) + '%');

function sbSet(root, name, text) {
  const el = sbField(root, name);
  const has = text !== null && text !== undefined && text !== '';
  el.textContent = has ? text : '';
  return has;
}
// Mostra/nasconde la riga contenitore in base al testo
function sbRow(root, rowName, valueName, text) {
  sbShow(sbField(root, rowName), sbSet(root, valueName, text));
}

// ── Licenza e avvio schermata ────────────────────────────────────────────────
function setSandboxLicensed(ok) {
  sandboxLicensed = !!ok;
  sbShow(sbEl('sandbox-upgrade-wall'), !ok);
  sbShow(sbEl('sandbox-content'), ok);
}

function initSandbox() {
  if (!sandboxBound) {
    sandboxBound = true;
    sbEl('sb-run').addEventListener('click', runSandbox);
    sbEl('sb-clear').addEventListener('click', clearSandbox);
    sbEl('sb-wall-btn').addEventListener('click', () => document.querySelector('[data-screen=settings]').click());
    sbEl('sb-comment').addEventListener('keydown', e => {
      if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) runSandbox();
    });
  }
  setSandboxLicensed(sandboxLicensed);
  renderSandbox();
}

// ── Esecuzione ───────────────────────────────────────────────────────────────
async function runSandbox() {
  const comment = sbEl('sb-comment').value.trim();
  const post    = sbEl('sb-post').value.trim();
  const status  = sbEl('sb-status');
  const btn     = sbEl('sb-run');
  if (!comment) { status.textContent = 'Scrivi un commento da provare.'; return; }

  btn.disabled = true;
  status.textContent = 'Moderazione in corso…';
  let item;
  try {
    const data = await api('/sandbox/moderate', 'POST', { post, comment });
    item = { comment, post, data };
    sbEl('sb-comment').value = '';
  } catch (e) {
    if (e.data?.feature === 'sandbox') setSandboxLicensed(false);
    item = { comment, post, error: e.message || 'Errore' };
  } finally {
    btn.disabled = false;
    status.textContent = '';
  }
  sandboxHistory = [item, ...sandboxHistory].slice(0, 30);
  renderSandbox();
}

// Riporta post e commento di una prova nel modulo, per modificarli e rilanciare
function reuseSandbox(item) {
  sbEl('sb-post').value    = item.post;
  sbEl('sb-comment').value = item.comment;
  sbEl('sb-comment').focus();
  sbEl('sb-comment').scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function clearSandbox() {
  sandboxHistory = [];
  renderSandbox();
}

// ── Resa ─────────────────────────────────────────────────────────────────────
function sbOutcome(d) {
  return SB_ACTIONS[d.action] || SB_STATUS[d.comment_status] || d.comment_status || d.action || '–';
}

function sbResultNode(item) {
  const node = sbClone('sb-tpl-result');
  sbSet(node, 'comment', item.comment);
  sbField(node, 'reuse').addEventListener('click', () => reuseSandbox(item));
  const rows = ['outcome-row', 'ai-meta', 'categories', 'reason-row', 'public-row', 'fc-row', 'wb-row', 'fb-row', 'ctx-note', 'cost', 'calls-table'];

  if (item.error) {
    rows.forEach(r => sbShow(sbField(node, r), false));
    sbShow(sbField(node, 'error'), sbSet(node, 'error', item.error));
    return node;
  }

  const d  = item.data;
  const ai = d.ai || {};
  sbSet(node, 'outcome', sbOutcome(d));
  sbSet(node, 'detail', d.action_detail?.reason ? `(${d.action_detail.reason})` : '');

  // Decisione AI
  const meta = ai.decision
    ? `Fase ${ai.stage} · decisione ${ai.decision} · confidenza ${sbPct(ai.confidence)}`
      + (ai.severity ? ` · gravità ${ai.severity}` : '') + (ai.model ? ` · ${ai.model}` : '')
    : '';
  sbShow(sbField(node, 'ai-meta'), sbSet(node, 'ai-meta', meta));

  // Badge: categorie di moderazione + fact-check / whataboutism
  const badges = (ai.categories || []).map(c => ({ text: c, kind: '' }));
  if (ai.fact_check?.suggested || ai.fact_check?.draft) badges.push({ text: 'fact-check', kind: 'fc' });
  if (ai.whataboutism?.suggested || ai.whataboutism?.draft) badges.push({ text: 'whataboutism', kind: 'wb' });
  const cats = sbField(node, 'categories');
  badges.forEach(b => {
    const chip = sbClone('sb-tpl-chip');
    chip.textContent = b.text;
    if (b.kind) chip.classList.add(`sb-chip--${b.kind}`);
    cats.appendChild(chip);
  });
  sbShow(cats, badges.length > 0);
  sbRow(node, 'reason-row', 'reason', ai.reason);
  sbRow(node, 'public-row', 'public', ai.public_reason);

  // Bozze
  const fc = ai.fact_check || {};
  sbShow(sbField(node, 'fc-row'), !!fc.draft);
  if (fc.draft) {
    sbSet(node, 'fc-conf', `(confidenza ${sbPct(fc.confidence)})`);
    sbSet(node, 'fc-draft', fc.draft);
    const src = sbField(node, 'fc-sources');
    (fc.sources || []).forEach((s, i) => {
      src.append(i === 0 ? 'Fonti: ' : ' · ');
      const a = sbClone('sb-tpl-link');
      a.href = s.url;
      a.textContent = s.title || s.url;
      src.appendChild(a);
      if (!s.verified) src.append(' (non verificata)');
    });
  }
  const wb = ai.whataboutism || {};
  sbShow(sbField(node, 'wb-row'), !!wb.draft);
  if (wb.draft) {
    sbSet(node, 'wb-conf', `(confidenza ${sbPct(wb.confidence)})`);
    sbSet(node, 'wb-draft', wb.draft);
  }

  // Azioni simulate su Facebook
  const fb = d.facebook || [];
  sbShow(sbField(node, 'fb-row'), fb.length > 0);
  const fbList = sbField(node, 'fb-list');
  fb.forEach(a => {
    const li = sbClone('sb-tpl-fb');
    sbSet(li, 'fb-text', SB_FACEBOOK[a.type] || a.type);
    const reply = sbField(li, 'fb-reply');
    sbShow(reply, a.type === 'reply' && !!sbSet(li, 'fb-reply', a.text));
    fbList.appendChild(li);
  });

  sbShow(sbField(node, 'ctx-note'), !!item.post && !d.post_context_used);

  // Costi e chiamate
  sbSet(node, 'cost', `Costo prova: $${d.cost_usd} · ${(d.duration_ms / 1000).toFixed(1)} s`);
  const body = sbField(node, 'calls');
  (d.calls || []).forEach(c => {
    const tr = sbClone('sb-tpl-call');
    sbSet(tr, 'type', c.type);
    sbSet(tr, 'model', c.model);
    sbSet(tr, 'in', String(c.in));
    sbSet(tr, 'out', String(c.out));
    sbSet(tr, 'cost', c.cost == null ? '–' : `$${c.cost}`);
    body.appendChild(tr);
  });
  sbShow(sbField(node, 'calls-table'), (d.calls || []).length > 0);
  return node;
}

// Testi lunghi: ridotti a poche righe, con «Mostra tutto» solo se servono davvero.
// Va chiamata a nodi già inseriti nella pagina, altrimenti non si può misurare l'altezza.
function sbCollapse(root) {
  root.querySelectorAll('.sb-clamp').forEach(el => {
    if (el.scrollHeight <= el.clientHeight + 1) return;
    const btn = sbClone('sb-tpl-more');
    btn.addEventListener('click', () => {
      const open = el.classList.toggle('sb-open');
      btn.textContent = open ? 'Mostra meno' : 'Mostra tutto';
    });
    el.after(btn);
  });
}

function renderSandbox() {
  const list = sbEl('sb-results');
  list.replaceChildren(...sandboxHistory.map(sbResultNode));
  sbCollapse(list);
  sbShow(sbEl('sb-results-panel'), sandboxHistory.length > 0);
}
