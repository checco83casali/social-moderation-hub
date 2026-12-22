// Badge "TEST" per i commenti ricevuti con dev_mode attivo (nessuna azione reale su Facebook).
function devChip(x) {
  return x && Number(x.is_dev) === 1
    ? '<span class="chip" style="background:rgba(247,178,68,.15);color:#f7b244;border:1px solid rgba(247,178,68,.3);font-weight:600;cursor:default" title="Commento gestito in dev mode: nessuna azione reale eseguita su Facebook">⚠ TEST</span>'
    : '';
}

// ── Stats (quick bar in queue screen) ────────────────────────────

// ── Training AI (Pro) ───────────────────────────────────────────────
// Con la raccolta attiva il server chiede una nota quando una decisione rinforza o corregge il
// verdetto dell'AI (422 + code 'training_note_required'): qui si apre la finestra della nota e si
// rinvia la stessa decisione con `training_note`.
let TRAINING = { active: false, count: 0, target: 0, min_note_chars: 15 };

// Rivalutazione manuale AI (admin, Pro edit_recheck, toggle attivo nelle impostazioni)
let REEVALUATE = false;
// Contesto della discussione nel dettaglio (licenza Pro `post_context` + interruttore attivo)
let CONTEXT_ON = false;

async function reevaluateComment(id) {
  if (!(await confirmDialog({
    title: 'Rivaluta con AI',
    message: 'Il commento viene rimesso in pipeline per una seconda valutazione AI, sul testo attuale. Se l\'esito cambia può essere nascosto, ripristinato o rimandato in coda.',
    confirmLabel: 'Rivaluta',
  }))) return;
  try {
    const r = await api(`/comments/${id}/reevaluate`, 'POST', {});
    const msg = { approved: 'Approvato', hidden: 'Nascosto', pending_human: 'In coda di revisione' }[r.action] || r.action;
    toast(`Rivalutato: ${msg}`, 'ok');
    loadStats();
    for (const fn of ['loadApprovedComments', 'loadHiddenComments', 'loadQueue']) {
      if (typeof window[fn] === 'function') window[fn]();
    }
  } catch (e) {
    toast('Errore: ' + e.message, 'err');
  }
}

async function loadTrainingStatus() {
  const before = REEVALUATE;
  try {
    const st = await api('/reevaluate/status');
    REEVALUATE = !!st.available;
    CONTEXT_ON = !!st.context;
  } catch (_) { REEVALUATE = false; CONTEXT_ON = false; }
  // La coda può essere già disegnata prima che lo stato arrivi: ridisegna per mostrare/nascondere il ⋯
  if (before !== REEVALUATE && document.getElementById('queue-list')?.children.length) loadQueue();
  try {
    const d = await api('/ai-training');
    TRAINING = Object.assign({ active: false, count: 0, target: 0, min_note_chars: 15 }, d);
  } catch (_) { TRAINING = { active: false, count: 0, target: 0, min_note_chars: 15 }; }
}

async function decideCall(id, payload) {
  try {
    const res = await api(`/comments/${id}/decide`, 'POST', payload);
    if (res && res.training) { TRAINING.count = res.training.count; TRAINING.target = res.training.target; if (res.training.completed) { TRAINING.active = false; toast('Training AI: raccolta completata, analisi in corso', 'ok'); } }
    return res;
  } catch (e) {
    if (e.code !== 'training_note_required') throw e;
    const note = await askTrainingNote({ kind: e.data?.kind, min: e.data?.min_chars });
    if (note === null) throw new Error('Decisione non applicata: nota di addestramento non inserita');
    return decideCall(id, Object.assign({}, payload, { training_note: note }));
  }
}

let _trainingResolve = null;
function askTrainingNote({ kind, min, title } = {}) {
  return new Promise(resolve => {
    _trainingResolve = resolve;
    const need = min || TRAINING.min_note_chars || 15;
    document.getElementById('training-note-min').textContent = need;
    document.getElementById('training-note-title').textContent = title || 'Nota di addestramento';
    const kindEl = document.getElementById('training-note-kind');
    kindEl.textContent = kind === 'rinforzo' ? 'Stai rinforzando la valutazione dell\'AI'
      : kind === 'correzione' ? 'Stai correggendo la valutazione dell\'AI' : 'L\'AI non aveva indicato una direzione';
    kindEl.style.display = kind ? '' : 'none';
    document.getElementById('training-note-text').value = '';
    document.getElementById('training-note-err').style.display = 'none';
    openModal('modal-training-note');
    setTimeout(() => document.getElementById('training-note-text').focus(), 80);
  });
}

function submitTrainingNote() {
  const v = document.getElementById('training-note-text').value.trim();
  const need = parseInt(document.getElementById('training-note-min').textContent, 10) || 15;
  if (v.length < need) {
    const err = document.getElementById('training-note-err');
    err.textContent = `Scrivi almeno ${need} caratteri: spiega perché la decisione dell'AI era giusta o sbagliata.`;
    err.style.display = 'block';
    return;
  }
  closeModal('modal-training-note');
  const r = _trainingResolve; _trainingResolve = null; if (r) r(v);
}

function cancelTrainingNote() {
  closeModal('modal-training-note');
  const r = _trainingResolve; _trainingResolve = null; if (r) r(null);
}

// Nota "postuma" dal menù del commento (con la raccolta attiva).
async function addTrainingNote(commentId) {
  const note = await askTrainingNote({ title: 'Nota di addestramento' });
  if (note === null) return;
  try {
    const r = await api(`/comments/${commentId}/training-note`, 'POST', { note });
    TRAINING.count = r.count; TRAINING.target = r.target;
    toast(r.completed ? 'Nota salvata: raccolta completata, analisi in corso' : `Nota salvata (${r.count}/${r.target})`, 'ok');
    if (r.completed) TRAINING.active = false;
  } catch (e) {
    toast('Errore: ' + e.message, 'err');
  }
}

async function loadStats() {
  loadTrainingStatus();
  try {
    const d = await api('/stats');
    document.getElementById('s-queue').textContent    = d.queue_pending  ?? '—';
    document.getElementById('s-removed').textContent  = d.hidden_30d    ?? '—';
    document.getElementById('s-approved').textContent = d.approved_30d  ?? '—';
    document.getElementById('s-bans').textContent     = d.active_bans   ?? '—';
    // Badge del menu: visibili solo se c'è qualcosa in attesa
    const queueBadge = document.getElementById('nav-queue-count');
    const queueTodo = (d.queue_pending ?? 0) + (d.queue_modified ?? 0);
    queueBadge.textContent = queueTodo;
    queueBadge.style.display = queueTodo > 0 ? '' : 'none';

    const appealsBadge = document.getElementById('nav-appeals-count');
    if (appealsBadge) {
      appealsBadge.textContent = d.appeals_pending ?? '0';
      appealsBadge.style.display = (d.appeals_pending ?? 0) > 0 ? '' : 'none';
    }

    const reportEl = document.getElementById('s-reportable');
    if (reportEl) {
      reportEl.textContent = d.queue_reportable ?? '0';
      reportEl.closest('.stat-card')?.classList.toggle('danger', (d.queue_reportable ?? 0) > 0);
    }

    // Reportable badge in nav
    const repNav = document.getElementById('nav-reportable-count');
    if (repNav) {
      const repTodo = (d.queue_reportable ?? 0) + (d.reportable_modified ?? 0);
      repNav.textContent = repTodo;
      repNav.style.display = repTodo > 0 ? '' : 'none';
    }

    // Pro wall reportable: counter "live" delle segnalazioni accumulate.
    // Visibile solo se il wall stesso è aperto (cioè licenza Pro mancante).
    const wallCounter = document.getElementById('reportable-wall-counter');
    const wallCount   = document.getElementById('reportable-wall-count');
    if (wallCounter && wallCount) {
      const n = d.queue_reportable ?? 0;
      wallCount.textContent = n;
      // Mostra il riquadro solo quando ci sono effettivamente segnalazioni —
      // così a count=0 il messaggio non dà urgenza inutile.
      wallCounter.style.display = n > 0 ? 'block' : 'none';
    }
  } catch (e) {}
}

async function loadStatsScreen() {
  try {
    const d = await api('/stats');
    document.getElementById('ss-total').textContent    = d.total_comments_30d ?? '—';
    document.getElementById('ss-hidden').textContent   = d.hidden_30d         ?? '—';
    document.getElementById('ss-approved').textContent = d.approved_30d       ?? '—';
    document.getElementById('ss-bans').textContent     = d.active_bans        ?? '—';
    document.getElementById('ss-appeals').textContent  = d.appeals_pending    ?? '—';

    const stageColors = { haiku:'#4f8ef7', sonnet:'#f7b244', human:'#f75252', system:'#9ca3af', pending:'#f7a244' };
    // keepZero=true: mostra tutti gli stage anche se il conteggio è 0,
    // così Sonnet/Sistema non spariscono quando non sono stati invocati.
    renderBarChart('stage-chart', d.by_stage || {}, stageColors,
      { haiku:'Haiku', sonnet:'Sonnet', human:'Decisione umana', system:'Sistema', pending:'In attesa di un umano' }, true, false, true);

    // Sonnet sub-calls (fact-check + whataboutism): chiamate API che non
    // appaiono in by_stage perché il log porta lo stage della moderazione.
    const subCalls = d.sonnet_subcalls || { fact_check: 0, whataboutism: 0 };
    const subEl = document.getElementById('sonnet-subcalls');
    if (subEl) {
      const total = (subCalls.fact_check || 0) + (subCalls.whataboutism || 0);
      subEl.innerHTML = total === 0
        ? '<div style="padding:14px 20px;font-size:12px;color:var(--muted)">Nessuna sub-call Sonnet negli ultimi 30 giorni</div>'
        : `
        <div style="display:grid;grid-template-columns:1fr 1fr">
          <div style="padding:16px 20px;border-right:1px solid var(--border)">
            <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">🔍 Fact-check</div>
            <div style="font-size:24px;font-weight:600;color:var(--accent)">${subCalls.fact_check ?? 0}</div>
            <div style="font-size:11px;color:var(--muted);margin-top:4px">call Sonnet (assess + grounding)</div>
          </div>
          <div style="padding:16px 20px">
            <div style="font-size:11px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px">↩️ Whataboutism</div>
            <div style="font-size:24px;font-weight:600;color:#a855f7">${subCalls.whataboutism ?? 0}</div>
            <div style="font-size:11px;color:var(--muted);margin-top:4px">call Sonnet (assess + verify)</div>
          </div>
        </div>`;
    }

    // Andamento giornaliero: commenti, nascosti, passaggi alla revisione umana e decisioni umane
    renderLineChart('trend-chart', {
      days: d.daily || [],
      base: 'received',
      series: [
        { key: 'received',    label: 'Commenti ricevuti',           color: 'var(--lc-1)' },
        { key: 'hidden',      label: 'Nascosti',                    color: 'var(--lc-2)' },
        { key: 'escalated',   label: 'Passati alla revisione umana', color: 'var(--lc-3)' },
        { key: 'human_allow', label: 'Approvati da umano',          color: 'var(--lc-4)' },
        { key: 'human_hide',  label: 'Nascosti da umano',           color: 'var(--lc-5)' },
      ],
    });

    // Revisione umana: quanti commenti sono passati a una persona e come ha deciso (gli «incerti» sfociano qui)
    const hr = d.human_review || {};
    renderBarChart('human-chart',
      { escalated: hr.escalated || 0, allow: hr.allow || 0, hide: hr.hide || 0, pending: hr.pending || 0 },
      { escalated:'#f7b244', allow:'#3ecf8e', hide:'#f75252', pending:'#9ca3af' },
      { escalated:'Passati alla revisione', allow:'Approvati da umano', hide:'Nascosti da umano', pending:'In attesa ora' },
      false, true, true);

    const decColors = { allow:'#3ecf8e', remove:'#f75252', uncertain:'#f7b244', hide:'#f7a244', reportable:'#e055a3' };
    renderBarChart('decision-chart', d.by_ai_decision || {}, decColors,
      { allow:'Approvato', remove:'Rimosso', uncertain:'Incerto', hide:'Nascosto', reportable:'Segnalato' }, true);
  } catch (e) {
    console.error('Stats error:', e);
  }

  try {
    const d = await api('/bans/stats');
    const catColors = {
      scam:'#f75252', spam:'#f7b244', grooming:'#d44', hate_speech:'#e055a3',
      harassment:'#e08c44', misinformation:'#7c6ef7', violence:'#e05050',
      sexual:'#d03', coordinated_behaviour:'#4fa8f7', illegal_content:'#991b1b',
    };
    // Categories: sorted by count desc, bars normalised to max value
    renderBarChart('ban-cat-chart', d.removed_by_category || {}, catColors, {}, true, true);
    const decData = { ai: d.removed_by_decider?.ai ?? 0, human: d.removed_by_decider?.human ?? 0 };
    renderBarChart('ban-decider-chart', decData, { ai:'#4f8ef7', human:'#3ecf8e' },
      { ai:'AI automatica', human:'Moderatore' }, true);
  } catch (e) {
    console.error('Ban stats error:', e);
  }
}

// ── Riga della coda: chip valutazione AI (le azioni sono nel dettaglio) ──
// Inizio del post su cui è stato scritto il commento (testo di Facebook: NON fidato, sempre esc()).
function postLine(item) {
  return item && item.post_excerpt
    ? `<div class="post-line" title="Inizio del post commentato"><span aria-hidden="true">📝</span> <span class="post-line-label">Post:</span> <span class="post-line-text">${esc(item.post_excerpt)}</span></div>`
    : '';
}

function queueUserChips(item) {
  const n = item.violation_count || 0;
  const statusMap = {
    clean:       { label: 'Regolare',        cls: 'chip-user' },
    warned:      { label: 'Avvisato',        cls: 'chip-warn' },
    temp_banned: { label: 'Ban temporaneo',  cls: 'chip-danger' },
    perm_banned: { label: 'Ban permanente',  cls: 'chip-danger' },
  };
  const st = statusMap[item.ban_status || 'clean'] || { label: item.ban_status, cls: 'chip-user' };
  return `
    <span class="chip ${n > 0 ? 'chip-warn' : 'chip-user'}" title="Violazioni registrate per questo utente">${n} ${n === 1 ? 'violazione' : 'violazioni'}</span>
    <span class="chip ${st.cls}" title="Stato dell'utente">${esc(st.label)}</span>
    ${item.page_name ? `<span class="bc-page" title="Pagina di riferimento">${esc(item.page_name)}</span>` : ''}`;
}

// Tono del verdetto AI: verde = approvato, ambra = incerto, rosso = nascosto/segnalato
function aiTone(decision) {
  if (decision === 'allow') return 'ok';
  if (decision === 'uncertain') return 'warn';
  if (['hide', 'remove', 'reportable'].includes(decision)) return 'danger';
  return '';
}

function aiPctText(confidence) {
  return confidence ? Math.round(confidence * 100) + '%' : '';
}

// ── Elementi comuni delle liste di commenti ─────────────────────────
// Ogni lista usa lo stesso ordine nel piede: chi ha deciso · verdetto AI (esito + %) ·
// segnali (fact-check / whataboutism) · categorie · stati (ricorso, segnalazione).
// Motivazione AI e note stanno sempre sotto il testo del commento.

// Verdetto AI in un solo badge: "AI: Approvato · 97%" (il modello si vede nel dettaglio).
// Vuoto se l'ultima voce del registro non ha un verdetto.
function aiVerdictChip(c, who = 'AI') {
  if (!c.ai_decision && !c.ai_confidence) return '';
  const label = { allow:'Approvato', remove:'Rimosso', uncertain:'Incerto', hide:'Nascosto', reportable:'Segnalato' }[c.ai_decision]
    || c.ai_decision || '';
  const pct  = aiPctText(c.ai_confidence);
  const tone = aiTone(c.ai_decision);
  return `<span class="chip chip-ai ${tone ? 'chip-ai--' + tone : ''}" title="Valutazione AI${pct ? ' — confidenza ' + pct : ''}"><span class="ai-dot"></span>${esc(who)}${label ? ': ' + esc(label) : ''}${pct ? ` <span class="ai-pct">· ${pct}</span>` : ''}</span>`;
}

// Chi ha deciso + verdetto AI. Se ha deciso l'AI basta il badge del verdetto;
// se ha deciso un moderatore: badge verde col nome + cosa aveva detto l'AI.
// Il badge del moderatore ha lo stesso stile di quello dell'AI e segue l'esito:
// rosso se ha nascosto, verde se ha approvato.
function decisionChips(c, humanLabel, tone = '') {
  if (humanLabel) return `<span class="chip chip-ai ${tone ? 'chip-ai--' + tone : ''}" title="Decisione di un moderatore"><span class="ai-dot"></span>${humanLabel}</span> ${aiVerdictChip(c)}`;
  return aiVerdictChip(c) || `<span class="badge-ai">AI</span>`;
}

// Ha deciso un umano? Sì se il registro lo dice, ma anche quando l'esito finale contraddice
// il verdetto dell'AI (es. nascosto ma l'AI aveva approvato): l'AI da sola non l'avrebbe fatto.
function humanDecided(c, finalOutcome) {
  if (c.decided_by === 'human' || c.hidden_by_human || c.human_decision) return true;
  if (!c.ai_decision) return false;
  const aiHid = ['hide', 'remove', 'reportable'].includes(c.ai_decision);
  return finalOutcome === 'hidden' ? !aiHid : c.ai_decision !== 'allow';
}
// "Nascosto da: Nome" per supervisori e admin (il server manda il nome solo a loro);
// ai moderatori resta "Nascosto manualmente" / "Approvato manualmente".
function humanLabel(c, verb) {
  return c.decided_by_name ? `${verb} da: ${esc(c.decided_by_name)}` : `${verb} manualmente`;
}

function commentNotes(c) {
  return (c.ai_reason ? `<div class="bc-note">Motivazione AI: ${escTags(c.ai_reason)}</div>` : '')
       + (c.human_note ? `<div class="bc-note">📝 Nota: ${esc(c.human_note)}</div>` : '');
}

// Tag allineati a destra nel piede della riga: segnali dell'AI (fact-check, whataboutism)
// e categorie delle violazioni, insieme.
function tagsGroup(c, cats) {
  const all = `${aiSignalChips(c)} ${cats}`.trim();
  return all ? `<span class="bc-cats">${all}</span>` : '';
}

function queueAiChips(item) {
  const cats = (item.ai_categories || []).slice(0, 2).map(cat => categoryChip(cat)).join(' ');
  return `${aiVerdictChip(item)} ${tagsGroup(item, cats)}`;
}

// ── Queue (uncertain AI decisions only) ──────────────────────────
// ⋯ della coda di revisione: il clic non deve aprire il dettaglio del commento
function openQueueMenu(ev, id) {
  ev.stopPropagation();
  const items = [];
  if (REEVALUATE) items.push({ label: 'Rivaluta con AI…', icon: MENU_ICONS.check, onClick: () => reevaluateComment(id) });
  openRowMenu(ev.currentTarget, items);
}

// Riga di un commento nascosto e poi modificato: sta nella stessa lista, con il badge "modificato".
// Il verdetto dell'AI sul testo nuovo (se già arrivato) è solo un parere.
function queueModifiedRow(item) {
  let advice = null;
  try { advice = JSON.parse(item.modified_ai || 'null'); } catch (_) {}
  const adviceChip = advice ? aiVerdictChip({ ai_decision: advice.decision, ai_confidence: advice.confidence }, 'Parere AI') : '';
  return `
      <div class="q-item${currentComment && currentComment.id === item.id ? ' selected' : ''}" data-id="${item.id}" onclick="selectComment(${item.id})">
        <div class="q-avatar">U</div>
        <div class="q-body">
          <div class="q-header">
            <span class="q-name">Utente #${item.social_user_id}</span>${devChip(item)}
            <span class="chip chip-warn" title="Nascosto e poi modificato dall'autore: serve una decisione sul testo nuovo">✏️ modificato</span>
            ${queueUserChips(item)}
            <span class="q-time">${relTime(item.modified_at)}</span>
          </div>
          <div class="q-text">${escTags(item.content)}</div>
          ${postLine(item)}
          <div class="q-footer">
            <div class="q-ai">${adviceChip}</div>
          </div>
        </div>
      </div>`;
}

function queueRow(item) {
  return `
      <div class="q-item${currentComment && currentComment.id === item.id ? ' selected' : ''}" data-id="${item.id}" onclick="selectComment(${item.id})">
        <div class="q-avatar">U</div>
        <div class="q-body">
          <div class="q-header">
            <span class="q-name">Utente #${item.social_user_id}</span>${devChip(item)}
            ${item.ai_severity==='high'   ? '<span class="chip chip-danger">alto rischio</span>' : ''}
            ${item.ai_severity==='medium' ? '<span class="chip chip-warn">medio</span>' : ''}
            ${queueUserChips(item)}
            <span class="q-time">${relTime(item.received_at)}</span>
            ${REEVALUATE ? rowMenuButton(`openQueueMenu(event, ${item.id})`) : ''}
          </div>
          <div class="q-text">${escTags(item.content)}</div>
          ${postLine(item)}
          <div class="q-footer">
            <div class="q-ai">${queueAiChips(item)}</div>
          </div>
        </div>
      </div>`;
}

// Un'unica lista, dal più recente: i commenti modificati si collocano per data di modifica.
function queueSortKey(item) {
  return item.is_modified ? (item.modified_at || '') : (item.received_at || '');
}

async function loadQueue() {
  const list = document.getElementById('queue-list');
  try {
    const [d, modified] = await Promise.all([api('/queue?limit=50'), fetchQueueModified()]);
    const items = [...(d.items || []), ...modified]
      .sort((a, b) => queueSortKey(b).localeCompare(queueSortKey(a)));
    if (items.length === 0) {
      list.innerHTML = '<div class="empty">Nessun commento in attesa ✓</div>';
      if (currentComment) {
        toast('Il commento che stavi revisionando è già stato gestito da un altro operatore.', 'warn');
      }
      return;
    }
    items.forEach(item => { queueMap[item.id] = item; });
    list.innerHTML = items.map(item => item.is_modified ? queueModifiedRow(item) : queueRow(item)).join('');

    // Se stai revisionando un commento che nel frattempo è uscito dalla coda
    // (gestito da un altro operatore), avvisa invece di lasciarti decidere a vuoto.
    if (currentComment && !items.some(item => item.id === currentComment.id)) {
      toast('Il commento che stavi revisionando è già stato gestito da un altro operatore.', 'warn');
    }
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

// Menù ⋯ minimo (solo "Vedi su Facebook") per le liste senza altre azioni per riga
const linkMap = {};
function openLinkMenu(ev, id) {
  const href = linkMap[id];
  const items = href ? [{ label: 'Vedi su Facebook', icon: MENU_ICONS.link, href }] : [];
  if (CONTEXT_ON && document.getElementById(`ctx-thread-${id}`)) {
    items.push({ label: 'Contesto della discussione', icon: MENU_ICONS.check, onClick: () => toggleListContext(id) });
  }
  openRowMenu(ev.currentTarget, items);
}

// ── Reportable queue (dangerous content, auto-hidden by AI) ───────
async function loadReportableQueue() {
  const list    = document.getElementById('reportable-list');
  const countEl = document.getElementById('reportable-count');
  if (!list) return;
  loadModified('reportable');
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const d = await api('/queue/reportable?limit=50');
    countEl && (countEl.textContent = `${d.total} segnalazioni`);
    if (!d.items || d.items.length === 0) {
      list.innerHTML = '<div class="empty">Nessuna segnalazione pericolosa in attesa ✓</div>';
      return;
    }
    d.items.forEach(item => { queueMap[item.id] = item; });
    list.innerHTML = d.items.map(item => {
      const cats = (item.ai_categories||[]).map(c => categoryChip(c)).join(' ');
      const fbLink = item.platform_comment_id && item.platform_post_id
        ? `https://www.facebook.com/permalink.php?story_fbid=${(item.platform_post_id.split('_')[1]||item.platform_post_id)}&id=${item.facebook_page_id}&comment_id=${item.platform_comment_id}`
        : '';
      linkMap[item.id] = fbLink;
      return `
        <div class="bc-item" id="rep-${item.id}" style="border-left:3px solid var(--danger)">
          <div class="bc-header has-menu">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px;background:var(--danger)">U</div>
            <span class="bc-user">Utente #${item.social_user_id}</span>
            <span class="bc-page">${esc(item.page_name)}</span>${devChip(item)}
            <span class="bc-time">${relTime(item.received_at)}</span>
            ${rowMenuButton(`openLinkMenu(event, ${item.id})`)}
          </div>
          ${postLine(item)}
          ${editedBlock(item) || `<div class="bc-content">${escTags(item.content)}</div>`}
          ${commentNotes(item)}
          <div class="bc-footer">
            ${decisionChips(item)} ${cats}
            ${item.violation_count > 0 ? `<span class="chip chip-warn">${item.violation_count} ${item.violation_count === 1 ? 'violazione' : 'violazioni'}</span>` : ''}
            <div style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap">
              <button class="btn btn-approve" style="padding:5px 12px;font-size:12px"
                onclick="resolveReportable(${item.id}, 'approve')">✓ Falso positivo — ripristina</button>
              <button class="btn" style="padding:5px 12px;font-size:12px;background:var(--warn-bg);color:var(--warn);border:1px solid rgba(247,178,68,.3)"
                onclick="resolveReportable(${item.id}, 'keep')">Mantieni nascosto</button>
              <button class="btn btn-remove" style="padding:5px 12px;font-size:12px"
                onclick="resolveReportable(${item.id}, 'report')">⚠️ Avvia iter segnalazione</button>
            </div>
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

async function resolveReportable(commentId, action) {
  const labels = {
    approve: 'ripristinare il commento (falso positivo)',
    keep:    'mantenere il commento nascosto',
    report:  'avviare l\'iter di segnalazione alle autorità',
  };
  const dlg = {
    approve: { title: 'Ripristinare il commento?',        confirmLabel: 'Ripristina',        danger: false },
    keep:    { title: 'Mantenere il commento nascosto?',  confirmLabel: 'Mantieni nascosto', danger: false },
    report:  { title: 'Avviare l\'iter di segnalazione?', confirmLabel: 'Avvia iter',        danger: true  },
  }[action];
  if (!(await confirmDialog({ ...dlg, message: `Confermi di voler ${labels[action]}?` }))) return;

  try {
    if (action === 'approve') {
      await decideCall(commentId, { decision: 'unhide', note: 'Falso positivo — ripristinato da moderatore', content_hash: queueMap[commentId]?.content_hash });
      toast('Commento ripristinato', 'ok');
    } else if (action === 'keep') {
      await decideCall(commentId, { decision: 'keep_hidden', note: 'Confermato nascosto — iter segnalazione non avviato' });
      toast('Commento mantenuto nascosto', 'ok');
    } else if (action === 'report') {
      await api(`/comments/${commentId}/report-legal`, 'POST', { note: 'Iter segnalazione avviato — in attesa di ufficio legale' });
      toast('Iter avviato — scarico il dossier PDF', 'ok');
      await downloadLegalDossier(commentId);
      loadReportableArchive();
    }
    document.getElementById(`rep-${commentId}`)?.remove();
    loadStats();
  } catch (e) {
    toast('Errore: ' + e.message, 'err');
  }
}

// Scarica il dossier PDF (richiede header Authorization, quindi fetch + blob).
async function downloadLegalDossier(commentId) {
  try {
    const r = await fetch(HUB_URL + '/api/comments/' + commentId + '/legal-dossier', {
      headers: { 'Authorization': 'Bearer ' + TOKEN },
    });
    if (!r.ok) {
      // Il server risponde JSON in caso d'errore: mostra il motivo reale.
      let msg = 'HTTP ' + r.status;
      try { const j = await r.json(); if (j && j.error) msg = j.error; } catch (_) {}
      throw new Error(msg);
    }
    const blob = await r.blob();
    const url  = URL.createObjectURL(blob);
    const a    = document.createElement('a');
    a.href = url;
    a.download = `dossier-segnalazione-${commentId}.pdf`;
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  } catch (e) {
    toast('Errore nel download del dossier: ' + (e.message || ''), 'err');
  }
}

async function loadReportableArchive() {
  const list    = document.getElementById('reportable-archive-list');
  const countEl = document.getElementById('reportable-archive-count');
  if (!list) return;
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const d = await api('/queue/reportable/archive?limit=50');
    countEl && (countEl.textContent = `${d.total} segnalati`);
    if (!d.items?.length) {
      list.innerHTML = '<div class="empty">Nessuna segnalazione inoltrata alle autorità.</div>';
      return;
    }
    list.innerHTML = d.items.map(c => {
      const cats = (c.ai_categories||[]).map(cat => categoryChip(cat)).join(' ');
      return `
        <div class="bc-item">
          <div class="bc-header">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px;background:var(--danger)">${(c.display_name||'?')[0].toUpperCase()}</div>
            <span class="bc-user">${esc(c.display_name||'Anonimo')}</span>
            <span class="bc-page">${esc(c.page_name)}</span>${devChip(c)}
            <span class="bc-time">${relTime(c.processed_at||c.received_at)}</span>
          </div>
          ${editedBlock(c) || `<div class="bc-content">${escTags(c.content)}</div>`}
          ${commentNotes(c)}
          <div class="bc-footer">
            ${decisionChips(c, c.reported_by ? 'Segnalato da: ' + esc(c.reported_by) : 'Segnalato manualmente', 'danger')} ${cats}
            <span class="chip chip-danger">⚠️ segnalato alle autorità</span>
            <button class="btn btn-sm" style="margin-left:auto;padding:5px 12px;font-size:12px"
              onclick="downloadLegalDossier(${c.id})">📄 Scarica dossier PDF</button>
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

// ── Contesto della discussione (estratto + commento padre + vicini + risposte) ──
const CTX_STATE = { visible: 'Visibile', hidden: 'Nascosto', pending: 'In coda' };

function ctxItem(it, role) {
  if (!it) return '';
  if (it.unavailable) return `<div class="ctx-item ctx-gone"><div class="ctx-text">Commento non registrato da questo sistema.</div></div>`;
  return `<div class="ctx-item ctx-${it.state}${role === 'current' ? ' ctx-current' : ''}">
    <div class="ctx-head">
      <span class="ctx-who">${role === 'current' ? 'Questo commento' : esc(it.who)}</span>
      ${it.same_author && role !== 'current' ? '<span class="ctx-tag">stesso autore</span>' : ''}
      ${role !== 'current' ? `<span class="ctx-state ctx-state--${it.state}">${CTX_STATE[it.state] || ''}</span>` : ''}
      <span class="ctx-time">${relTime(it.received_at)}</span>
    </div>
    <div class="ctx-text">${it.text ? escTags(it.text) : '<i>testo non più disponibile</i>'}</div>
  </div>`;
}

function ctxGroup(title, items, role) {
  return items && items.length ? `<div class="ctx-label">${title}</div>${items.map(i => ctxItem(i, role)).join('')}` : '';
}

function ctxCurrentState(cur) {
  if (['approved'].includes(cur.status)) return 'visible';
  if (['hidden', 'hidden_reportable', 'removed', 'reported_legal', 'appeal_pending'].includes(cur.status)) return 'hidden';
  return 'pending';
}

// Dalle liste (nascosti, approvati, bannati) il contesto si apre dal menù ⋯ della riga.
function toggleListContext(id) {
  const box = document.getElementById(`ctx-thread-${id}`);
  if (!box) return;
  toggleCommentContext(id, null);
  if (!box.hidden) box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
}

async function toggleCommentContext(id, btn) {
  const box = document.getElementById(`ctx-thread-${id}`);
  if (!box) return;
  const open = box.hidden;
  box.hidden = !open;
  if (btn) {
    btn.setAttribute('aria-expanded', String(open));
    btn.firstChild.textContent = open ? 'Chiudi il contesto della discussione ' : 'Apri il contesto della discussione ';
  }
  if (!open || box.dataset.loaded) return;
  box.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const d = await api(`/comments/${id}/context`);
    const cur = (queueMap[id] || hiddenMap[id] || approvedMap[id] || bannedMap[id] || currentComment || {});
    box.innerHTML = `
      ${d.summary && !(btn && cur.post_context) ? `<div class="ctx-label">Estratto del post</div><div class="ctx-summary">${esc(d.summary)}</div>` : ''}
      ${d.parent ? ctxGroup('In risposta a', [d.parent]) : ''}
      ${ctxGroup('Commenti precedenti', d.before)}
      ${ctxItem({ state: ctxCurrentState(cur), text: cur.content, received_at: cur.received_at }, 'current')}
      ${ctxGroup('Risposte a questo commento', d.replies)}
      ${ctxGroup('Commenti successivi', d.after)}
      <div class="ctx-foot">Autori mostrati con pseudonimo interno: nomi e profili non vengono mai mostrati. Sul post ci sono ${d.total_on_post} commenti registrati.</div>`;
    box.dataset.loaded = '1';
  } catch (e) {
    box.innerHTML = `<div class="empty">${esc(e.message || 'Errore nel caricamento')}</div>`;
  }
}

function selectComment(id) {
  currentComment = queueMap[id];
  if (!currentComment) return;
  document.querySelectorAll('.q-item').forEach(el => {
    el.classList.toggle('selected', parseInt(el.dataset.id) === id);
  });
  if (currentComment.is_modified) showModifiedDetail(currentComment);
  else renderDetail(currentComment);
}

function renderDetail(c) {
  document.getElementById('detail-empty').style.display = 'none';
  const box = document.getElementById('detail-content');
  box.style.display = 'block';

  // Il nascondimento silenzioso (override delle impostazioni) è riservato a supervisor e admin.
  const canHideSilently = ['admin', 'supervisor'].includes(currentUserRole);
  const cats = (c.ai_categories || []).map(cat => categoryChip(cat)).join(' ');
  const confPct = aiPctText(c.ai_confidence) || '—';
  const confTone = aiTone(c.ai_decision);
  const stageLabel = { haiku:'Claude Haiku', sonnet:'Claude Sonnet', human:'Escalation umana' };

  box.innerHTML = `
    <div class="detail-section">
      <div class="detail-section-title">Commento</div>
      <div class="comment-bubble">${escTags(c.content)}</div>
      ${postLine(c)}
    </div>

    ${(c.post_context || CONTEXT_ON) ? `
    <div class="detail-section">
      <div class="detail-section-title">Contesto del post</div>
      ${c.post_context ? `<div class="post-context" title="Clicca per espandere o ridurre" onclick="this.classList.toggle('open')">${esc(c.post_context)}</div>` : ''}
      ${CONTEXT_ON ? `<button type="button" class="ctx-open" id="ctx-open-${c.id}" aria-expanded="false" onclick="toggleCommentContext(${c.id}, this)">Apri il contesto della discussione <span aria-hidden="true">›</span></button>
      <div class="ctx-thread" id="ctx-thread-${c.id}" hidden></div>` : ''}
    </div>` : ''}

    <div class="detail-section">
      <div class="detail-section-title">Utente</div>
      <div class="user-row">
        <div class="q-avatar">U</div>
        <div class="user-info">
          <div class="user-display">Utente #${c.social_user_id}</div>
          <div class="q-user" style="margin:4px 0 0">${queueUserChips(c)}</div>
        </div>
      </div>
    </div>

    <div class="detail-section">
      <div class="detail-section-title">Valutazione AI</div>
      <div class="ai-verdict">
        <div>
          <div class="verdict-stage">${stageLabel[c.ai_stage] || c.ai_stage || '—'}</div>
          <div class="verdict-label">${escTags(c.ai_reason || 'Nessuna motivazione')}</div>
          ${cats ? `<div style="margin-top:6px">${cats}</div>` : ''}
        </div>
        <div class="verdict-conf"><span class="ai-pct ai-pct--lg ${confTone ? 'chip-ai--' + confTone : ''}" title="Confidenza dell'AI">${confPct}</span></div>
      </div>
    </div>

    <div class="detail-section">
      <div class="detail-section-title">Decisione</div>
      ${c.is_reportable ? `
      <div style="background:var(--danger-bg,#fff0f0);border:1px solid rgba(247,82,82,.3);border-radius:var(--radius);padding:12px 16px;margin-bottom:12px;font-size:13px;line-height:1.6">
        <strong>⚠️ Contenuto potenzialmente illecito</strong><br>
        <span style="color:var(--muted);font-size:12px">Il commento è già stato nascosto automaticamente. Valuta se procedere con una segnalazione all'autorità competente prima di approvare o rimuovere definitivamente.</span>
      </div>` : ''}
      ${c.ai_fact_check_suggested && !c.ai_fact_check_draft ? `
      <div style="background:rgba(247,178,68,.08);border:1px solid rgba(247,178,68,.25);border-radius:var(--radius);padding:10px 14px;margin-bottom:12px;font-size:12.5px;line-height:1.6">
        <div style="font-weight:600;color:var(--warn);margin-bottom:4px;font-size:11px;text-transform:uppercase;letter-spacing:.06em">🔍 Fact-check suggerito dall'AI</div>
        <div style="color:var(--muted)">Il commento contiene una affermazione verificabile. Valuta se rispondere con una correzione editoriale.</div>
      </div>` : ''}
      ${c.ai_fact_check_draft ? `
      <div style="background:rgba(79,142,247,.08);border:1px solid rgba(79,142,247,.2);border-radius:var(--radius);padding:12px 14px;margin-bottom:12px;font-size:12.5px;line-height:1.6">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
          <div style="font-weight:600;color:var(--accent);font-size:11px;text-transform:uppercase;letter-spacing:.06em">💡 Risposta fact-check proposta dall'AI</div>
          ${c.ai_fact_check_confidence ? `<span style="font-size:11px;padding:2px 7px;border-radius:20px;background:rgba(79,142,247,.15);color:var(--accent)">confidenza ${Math.round(c.ai_fact_check_confidence * 100)}%</span>` : ''}
        </div>
        <div style="color:var(--text);margin-bottom:10px;white-space:pre-wrap">${esc(c.ai_fact_check_draft)}</div>
        ${Array.isArray(c.ai_fact_check_sources) && c.ai_fact_check_sources.length ? `
        <div style="margin-bottom:10px;padding-top:8px;border-top:1px solid rgba(79,142,247,.15)">
          <div style="font-size:11px;color:var(--muted);margin-bottom:6px;text-transform:uppercase;letter-spacing:.05em">📎 Fonti (${c.ai_fact_check_sources.length})</div>
          ${c.ai_fact_check_sources.map((s, i) => `
          <div style="margin-bottom:6px;padding:7px 10px;background:rgba(255,255,255,.03);border-radius:6px;border-left:2px solid rgba(79,142,247,.3)">
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:3px">
              <span style="font-size:10px;color:var(--muted);font-weight:600">${i + 1}</span>
              <a href="${esc(s.url)}" target="_blank" rel="noopener noreferrer"
                 style="color:var(--accent);font-size:12px;font-weight:500;text-decoration:none;word-break:break-word">${esc(s.title)}</a>
              ${s.verified ? '' : '<span style="font-size:10px;color:var(--warn)">non verificata</span>'}
            </div>
            <div style="color:var(--muted);font-size:11.5px;padding-left:16px">${esc(s.summary)}</div>
          </div>`).join('')}
        </div>` : `
        <div style="font-size:11px;color:var(--muted);padding-top:8px;border-top:1px solid rgba(79,142,247,.15)">Nessuna fonte allegata da Sonnet.</div>`}
        <div style="font-size:11px;color:var(--muted)">Per modificarla e pubblicarla usa «Approva e rispondi»: si apre una finestra «Fact-check» con la bozza e le fonti in fondo al testo.</div>
      </div>` : ''}
      ${c.ai_whataboutism_suggested && !c.ai_whataboutism_draft ? `
      <div style="background:rgba(168,85,247,.08);border:1px solid rgba(168,85,247,.25);border-radius:var(--radius);padding:10px 14px;margin-bottom:12px;font-size:12.5px;line-height:1.6">
        <div style="font-weight:600;color:#a855f7;margin-bottom:4px;font-size:11px;text-transform:uppercase;letter-spacing:.06em">↩️ Whataboutism rilevato dall'AI</div>
        <div style="color:var(--muted)">Il commento devia il tema. Valuta una breve risposta che riporti la discussione in-topic.</div>
      </div>` : ''}
      ${c.ai_whataboutism_draft ? `
      <div style="background:rgba(168,85,247,.08);border:1px solid rgba(168,85,247,.2);border-radius:var(--radius);padding:12px 14px;margin-bottom:12px;font-size:12.5px;line-height:1.6">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px">
          <div style="font-weight:600;color:#a855f7;font-size:11px;text-transform:uppercase;letter-spacing:.06em">↩️ Risposta whataboutism proposta dall'AI</div>
          ${c.ai_whataboutism_confidence ? `<span style="font-size:11px;padding:2px 7px;border-radius:20px;background:rgba(168,85,247,.15);color:#a855f7">confidenza ${Math.round(c.ai_whataboutism_confidence * 100)}%</span>` : ''}
        </div>
        <div style="color:var(--text);margin-bottom:10px;white-space:pre-wrap">${esc(c.ai_whataboutism_draft)}</div>
        <div style="font-size:11px;color:var(--muted)">Per modificarla e pubblicarla usa «Approva e rispondi»: si apre una finestra «Whataboutism» con la bozza, e la risposta va sotto il commento.</div>
      </div>` : ''}
      <textarea class="note-input" id="mod-note" rows="2" placeholder="Nota interna opzionale (visibile solo ai moderatori)…"></textarea>

      <div class="decision-actions">
        <div class="decision-group-label">Il commento è ok</div>
        <div class="decision-row">
          <button class="btn btn-approve-solid" onclick="decide('allow')">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
            <span class="btn-text"><span class="btn-title">Approva</span><span class="btn-hint">Resta visibile, esce dalla coda</span></span>
          </button>
          <button class="btn btn-approve-reply" onclick="openApproveReply()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
            <span class="btn-text"><span class="btn-title">Approva e rispondi${c.ai_fact_check_draft ? ' · fact-check' : c.ai_whataboutism_draft ? ' · whataboutism' : ''}</span><span class="btn-hint">${(c.ai_fact_check_draft || c.ai_whataboutism_draft) ? 'Apre la finestra con la bozza dell’AI da rivedere' : 'Pubblica una risposta all’utente'}</span></span>
          </button>
        </div>

        <div class="decision-group-label decision-group-hide">Il commento va nascosto</div>
        <div class="decision-row${canHideSilently ? '' : ' decision-row-single'}">
          <button class="btn btn-hide-notify" onclick="openHideReply()">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
            <span class="btn-text"><span class="btn-title">Nascondi e rispondi</span><span class="btn-hint">Rivedi l'avviso prima dell'invio · il link di ricorso è aggiunto in automatico</span></span>
          </button>
          ${canHideSilently ? `
          <button class="btn btn-hide-silent" onclick="decide('hide_silent')" title="Ignora le impostazioni: nessun avviso, nessun link di ricorso">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="23" y1="9" x2="17" y2="15"/><line x1="17" y1="9" x2="23" y2="15"/></svg>
            <span class="btn-text"><span class="btn-title">Nascondi senza avviso</span><span class="btn-hint">Ignora le impostazioni · nessun messaggio</span></span>
          </button>` : ''}
        </div>
      </div>
    </div>`;
}

async function decide(decision) {
  if (!currentComment) return;
  const note = document.getElementById('mod-note')?.value || '';

  // Disable all buttons and show spinner on the clicked one
  const btns = document.querySelectorAll('.decision-actions .btn');
  const clickedBtn = (typeof event !== 'undefined' ? event?.target?.closest('.btn') : null);
  btns.forEach(b => { b.disabled = true; b.style.opacity = '.45'; });
  if (clickedBtn) {
    clickedBtn.style.opacity = '1';
    clickedBtn._origHTML = clickedBtn.innerHTML;
    clickedBtn.innerHTML = `<span style="display:inline-flex;align-items:center;gap:7px">
      <svg style="animation:spin .7s linear infinite;flex-shrink:0" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>
      In corso…
    </span>`;
  }

  try {
    const payload = decision === 'hide_silent'
      ? { decision: 'hide', note, silent: true }
      : { decision, note };
    const res = await decideCall(currentComment.id, payload);

    // Per i nascondimenti: verifica l'esito REALE su Facebook, non assumere successo.
    if ((decision === 'hide' || decision === 'hide_silent') && res && res.fb_hidden === false) {
      btns.forEach(b => { b.disabled = false; b.style.opacity = ''; });
      if (clickedBtn && clickedBtn._origHTML) clickedBtn.innerHTML = clickedBtn._origHTML;
      splash('Facebook ha rifiutato il nascondimento',
             res.fb_error || 'Il commento non è stato nascosto online. Verifica il token della pagina o se il commento esiste ancora.',
             { type: 'err', duration: 5000 });
      return;
    }

    const toastMsg = {
      allow:        'Commento approvato',
      hide:         res && res.fb_reply_sent === false ? 'Commento nascosto · avviso non inviato' : 'Commento nascosto',
      hide_silent:  'Commento nascosto',
    }[decision] ?? 'Fatto';
    toast(toastMsg, 'ok');
    currentComment = null;
    document.getElementById('detail-content').style.display = 'none';
    document.getElementById('detail-empty').style.display   = 'flex';
    loadQueue(); loadStats();
  } catch (e) {
    // Restore buttons on error
    btns.forEach(b => { b.disabled = false; b.style.opacity = ''; });
    if (clickedBtn && clickedBtn._origHTML) clickedBtn.innerHTML = clickedBtn._origHTML;
    toast('Errore: ' + e.message, 'err');
  }
}

// ── Approva + risposta all'utente ─────────────────────────────────
// Stato del modale: se la risposta è già stata pubblicata ma l'approvazione è
// fallita, un secondo click ritenta SOLO l'approvazione (niente doppia risposta).
let approveReplyPosted = false;

const APPROVE_REPLY_TEMPLATES = [
  { label: 'Ringraziamento',   text: 'Grazie per il tuo contributo alla discussione.' },
  { label: 'Chiarimento',      text: 'Grazie per il commento. Ti invitiamo a consultare i dettagli nel post: potrebbero chiarire il punto.' },
  { label: 'Invito al dialogo', text: 'Il tuo punto di vista è benvenuto. Ti chiediamo di mantenere un tono rispettoso verso gli altri utenti.' },
];

function openApproveReply() {
  if (!currentComment) return;
  // Bozza AI (fact-check o whataboutism): stesso pulsante, modale dedicato con bozza precompilata.
  // Il fact-check ha la precedenza (collision policy: se c'è, il whataboutism non ha bozza).
  if (currentComment.ai_fact_check_draft)   { openFactcheckReply();   return; }
  if (currentComment.ai_whataboutism_draft) { openWhataboutismReply(); return; }
  approveReplyPosted = false;
  const ta = document.getElementById('approve-reply-text');
  ta.value = '';
  document.getElementById('approve-reply-err').style.display = 'none';
  document.getElementById('approve-reply-quote').textContent = currentComment.content || '';
  document.getElementById('approve-reply-chips').innerHTML = APPROVE_REPLY_TEMPLATES
    .map((t, i) => `<button type="button" class="chip-btn" onclick="applyApproveReplyTemplate(${i})">${esc(t.label)}</button>`)
    .join('');
  updateApproveReplyCount();
  const btn = document.getElementById('approve-reply-submit');
  btn.disabled = false;
  btn.textContent = 'Approva e pubblica risposta';
  openModal('modal-approve-reply');
  setTimeout(() => ta.focus(), 50);
}

function applyApproveReplyTemplate(i) {
  const ta = document.getElementById('approve-reply-text');
  ta.value = APPROVE_REPLY_TEMPLATES[i].text;
  updateApproveReplyCount();
  ta.focus();
}

function updateApproveReplyCount() {
  const len = document.getElementById('approve-reply-text').value.length;
  const el  = document.getElementById('approve-reply-count');
  el.textContent = len + ' caratteri';
}

async function confirmApproveReply() {
  if (!currentComment) return;
  const text  = document.getElementById('approve-reply-text').value.trim();
  const errEl = document.getElementById('approve-reply-err');
  const btn   = document.getElementById('approve-reply-submit');
  const note  = document.getElementById('mod-note')?.value || '';
  errEl.style.display = 'none';

  if (!approveReplyPosted && !text) {
    errEl.textContent = 'Scrivi la risposta da pubblicare, oppure usa "Approva" per approvare senza rispondere.';
    errEl.style.display = 'block';
    return;
  }

  const originalLabel = btn.textContent;
  btn.disabled = true;
  btn.innerHTML = '<span style="display:inline-block;width:14px;height:14px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;vertical-align:middle;margin-right:6px"></span>Pubblicazione…';

  try {
    // 1. Pubblica la risposta (reply() risponde 502 se Facebook rifiuta → throw).
    if (!approveReplyPosted) {
      const r = await api(`/comments/${currentComment.id}/reply`, 'POST', { text });
      if (r && r.dev_mode) {
        closeModal('modal-approve-reply');
        toast('Dev mode attivo: la risposta NON è stata inviata su Facebook', 'err');
        return;
      }
      approveReplyPosted = true;
    }

    // 2. Approva il commento (esce dalla coda).
    await decideCall(currentComment.id, {
      decision: 'allow',
      note:     note || 'Approvato con risposta all\'utente inviata dal moderatore',
    });

    closeModal('modal-approve-reply');
    splash('Commento approvato', 'Risposta pubblicata su Facebook.', { type: 'ok' });
    currentComment = null;
    document.getElementById('detail-content').style.display = 'none';
    document.getElementById('detail-empty').style.display   = 'flex';
    loadQueue();
    loadStats();
  } catch (e) {
    errEl.textContent = approveReplyPosted
      ? 'La risposta è stata pubblicata, ma l\'approvazione non è riuscita: ' + (e.message || 'errore') + '. Premi di nuovo il pulsante per ritentare solo l\'approvazione.'
      : (e.message || 'Errore durante l\'invio.');
    errEl.style.display = 'block';
    btn.disabled = false;
    btn.textContent = approveReplyPosted ? 'Riprova approvazione' : originalLabel;
  }
}

// ── Nascondi e rispondi: avviso rivedibile prima dell'invio ───────────
// Il server precompila il testo (nome utente + motivo pubblico dell'AI) SENZA link di
// ricorso: il link viene accodato in fondo dal server all'invio.
// target = { id, content, source: 'queue' | 'approved' }. Senza argomenti usa il commento aperto in coda.
let hideReplyTarget = null;

async function openHideReply(target) {
  if (!target) {
    if (!currentComment) return;
    target = { id: currentComment.id, content: currentComment.content, source: 'queue' };
  }
  hideReplyTarget = target;
  const id    = target.id;
  const ta    = document.getElementById('hide-reply-text');
  const errEl = document.getElementById('hide-reply-err');
  const btn   = document.getElementById('hide-reply-submit');
  ta.value = '';
  ta.disabled = true;
  errEl.style.display = 'none';
  document.getElementById('hide-reply-quote').textContent = target.content || '';
  document.getElementById('hide-reply-appeal').textContent = '';
  document.getElementById('hide-reply-approved-warn').style.display = target.source === 'approved' ? 'block' : 'none';
  btn.disabled = true;
  btn.textContent = 'Nascondi e pubblica avviso';
  updateHideReplyCount();
  openModal('modal-hide-reply');

  try {
    const p = await api(`/comments/${id}/hide-reply-preview`);
    if (hideReplyTarget && hideReplyTarget.id === id) {
      ta.value = p.text || '';
      document.getElementById('hide-reply-appeal').textContent = p.appeal_preview || '';
    }
  } catch (e) {
    errEl.textContent = 'Impossibile precompilare l\'avviso (' + (e.message || 'errore') + '). Scrivilo a mano.';
    errEl.style.display = 'block';
  }
  ta.disabled = false;
  btn.disabled = false;
  updateHideReplyCount();
  setTimeout(() => ta.focus(), 50);
}

function updateHideReplyCount() {
  const len = document.getElementById('hide-reply-text').value.length;
  document.getElementById('hide-reply-count').textContent = len + ' caratteri';
}

async function confirmHideReply() {
  if (!hideReplyTarget) return;
  const target = hideReplyTarget;
  const text  = document.getElementById('hide-reply-text').value.trim();
  const errEl = document.getElementById('hide-reply-err');
  const btn   = document.getElementById('hide-reply-submit');
  const note  = target.source === 'queue'
    ? (document.getElementById('mod-note')?.value || '')
    : 'Nascosto dopo l\'approvazione (revisione manuale)';
  errEl.style.display = 'none';

  if (!text) {
    errEl.textContent = ['admin', 'supervisor'].includes(currentUserRole)
      ? 'Scrivi l\'avviso da inviare, oppure usa «Nascondi senza avviso».'
      : 'Scrivi l\'avviso da inviare all\'utente.';
    errEl.style.display = 'block';
    return;
  }

  const originalLabel = btn.textContent;
  btn.disabled = true;
  btn.innerHTML = '<span style="display:inline-block;width:14px;height:14px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;vertical-align:middle;margin-right:6px"></span>Pubblicazione…';

  try {
    const res = await decideCall(target.id, {
      decision: 'hide', note, reply_text: text,
    });

    // Esito REALE su Facebook: l'avviso parte prima del nascondimento, quindi se FB rifiuta
    // il nascondimento l'avviso potrebbe essere già visibile sotto il commento.
    if (res && res.fb_hidden === false) {
      errEl.textContent = (res.fb_error || 'Facebook ha rifiutato il nascondimento.')
        + ' L\'avviso potrebbe essere già stato pubblicato sotto il commento: controlla prima di riprovare.';
      errEl.style.display = 'block';
      btn.disabled = false;
      btn.textContent = originalLabel;
      return;
    }

    closeModal('modal-hide-reply');
    if (res && res.dev_mode) toast('Dev mode attivo: nessuna azione reale su Facebook', 'err');
    else toast(res && res.fb_reply_sent === false ? 'Commento nascosto · avviso non inviato' : 'Commento nascosto · avviso pubblicato', 'ok');
    if (target.source === 'queue') {
      currentComment = null;
      document.getElementById('detail-content').style.display = 'none';
      document.getElementById('detail-empty').style.display   = 'flex';
      loadQueue();
    } else {
      loadApprovedComments();
    }
    loadStats();
  } catch (e) {
    errEl.textContent = e.message || 'Errore durante l\'invio.';
    errEl.style.display = 'block';
    btn.disabled = false;
    btn.textContent = originalLabel;
  }
}

// ── Fact-check reply (punto 6) ────────────────────────────────────
// Stato dei modali di risposta: se la risposta è già stata pubblicata ma l'approvazione
// è fallita, un secondo click ritenta SOLO l'approvazione (niente doppia risposta).
let factcheckReplyPosted   = false;
let whataboutismReplyPosted = false;

function openFactcheckReply() {
  if (!currentComment) return;

  const draft   = currentComment.ai_fact_check_draft || '';
  const sources = Array.isArray(currentComment.ai_fact_check_sources)
    ? currentComment.ai_fact_check_sources.filter(s => s && s.url)
    : [];

  // Il moderatore può editare la bozza prima di pubblicare. Gli URL sono ammessi
  // sia inline nel testo sia tramite il pannello fonti sotto (lasciato come
  // riferimento visivo, utile quando preferisce citarle per nome nel reply).
  // Le fonti vengono accodate in fondo al testo (la bozza AI non contiene URL).
  const sourcesText = sources.length
    ? '\n\nFonti:\n' + sources.map(src => `- ${src.title}: ${src.url}`).join('\n')
    : '';
  document.getElementById('factcheck-reply-text').value = draft + sourcesText;
  document.getElementById('factcheck-reply-err').style.display = 'none';
  factcheckReplyPosted = false;
  const fcBtn = document.querySelector('#modal-factcheck-reply .btn-primary');
  fcBtn.disabled = false;
  fcBtn.textContent = 'Approva e pubblica risposta';

  // Pannello fonti in sola lettura — riferimento visivo per il moderatore
  const sourcesRef  = document.getElementById('factcheck-sources-ref');
  const sourcesList = document.getElementById('factcheck-sources-list');
  if (sources.length && sourcesRef && sourcesList) {
    sourcesList.innerHTML = sources.map((s, i) => `
      <div style="margin-bottom:6px;padding:6px 10px;background:rgba(255,255,255,.03);border-radius:6px">
        <div style="display:flex;gap:6px;align-items:baseline">
          <span style="font-size:10px;color:var(--muted);font-weight:600;flex-shrink:0">${i + 1}</span>
          <div>
            <a href="${esc(s.url)}" target="_blank" rel="noopener noreferrer"
               style="color:var(--accent);font-size:12px;font-weight:500;text-decoration:none">${esc(s.title)}</a>
            <div style="font-size:11px;color:var(--muted);margin-top:2px">${esc(s.summary || '')}</div>
          </div>
        </div>
      </div>`).join('');
    sourcesRef.style.display = 'block';
  } else if (sourcesRef) {
    sourcesRef.style.display = 'none';
  }

  openModal('modal-factcheck-reply');
}

async function confirmFactcheckReply() {
  if (!currentComment) return;
  const text  = document.getElementById('factcheck-reply-text').value.trim();
  const errEl = document.getElementById('factcheck-reply-err');
  const btn   = document.querySelector('#modal-factcheck-reply .btn-primary');
  const note  = document.getElementById('mod-note')?.value || '';
  errEl.style.display = 'none';

  if (!factcheckReplyPosted && !text) {
    errEl.textContent = 'Il testo non può essere vuoto.';
    errEl.style.display = 'block';
    return;
  }

  const originalLabel = btn.textContent;
  btn.disabled = true;
  btn.innerHTML = '<span style="display:inline-block;width:14px;height:14px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;vertical-align:middle;margin-right:6px"></span>Pubblicazione…';

  try {
    // 1. Pubblica la risposta sotto il commento (reply() ritorna 502 se FB rifiuta → throw).
    if (!factcheckReplyPosted) {
      const r = await api(`/comments/${currentComment.id}/reply`, 'POST', { text });

      // Dev mode: nulla è stato inviato davvero → non approvare né dichiarare pubblicato.
      if (r && r.dev_mode) {
        closeModal('modal-factcheck-reply');
        toast('Dev mode attivo: la risposta NON è stata inviata su Facebook', 'err');
        btn.disabled = false;
        btn.textContent = originalLabel;
        return;
      }
      factcheckReplyPosted = true;
    }

    // 2. Approva il commento — esce dalla coda (solo se la risposta è stata pubblicata).
    await decideCall(currentComment.id, {
      decision: 'allow',
      note:     note || 'Approvato dopo risposta fact-check inviata dal moderatore',
    });

    closeModal('modal-factcheck-reply');
    splash('Risposta pubblicata su Facebook', 'Commento approvato e rimosso dalla coda.', { type: 'ok' });

    currentComment = null;
    document.getElementById('detail-content').style.display = 'none';
    document.getElementById('detail-empty').style.display   = 'flex';
    loadQueue();
    loadStats();

  } catch(e) {
    errEl.textContent = factcheckReplyPosted
      ? 'La risposta è stata pubblicata, ma l\'approvazione non è riuscita: ' + (e.message || 'errore') + '. Premi di nuovo il pulsante per ritentare solo l\'approvazione.'
      : (e.message || 'Errore durante l\'invio.');
    errEl.style.display = 'block';
    btn.disabled = false;
    btn.textContent = factcheckReplyPosted ? 'Riprova approvazione' : originalLabel;
  }
}

// ── Whataboutism reply (parallelo al fact-check, senza fonti) ────────
function openWhataboutismReply() {
  if (!currentComment) return;
  const draft = currentComment.ai_whataboutism_draft || '';
  document.getElementById('whataboutism-reply-text').value = draft;
  document.getElementById('whataboutism-reply-err').style.display = 'none';
  whataboutismReplyPosted = false;
  const wbBtn = document.querySelector('#modal-whataboutism-reply .btn-primary');
  wbBtn.disabled = false;
  wbBtn.textContent = 'Approva e pubblica risposta';
  openModal('modal-whataboutism-reply');
}

async function confirmWhataboutismReply() {
  if (!currentComment) return;
  const text  = document.getElementById('whataboutism-reply-text').value.trim();
  const errEl = document.getElementById('whataboutism-reply-err');
  const btn   = document.querySelector('#modal-whataboutism-reply .btn-primary');
  const note  = document.getElementById('mod-note')?.value || '';
  errEl.style.display = 'none';

  if (!whataboutismReplyPosted && !text) {
    errEl.textContent = 'Il testo non può essere vuoto.';
    errEl.style.display = 'block';
    return;
  }

  const originalLabel = btn.textContent;
  btn.disabled = true;
  btn.innerHTML = '<span style="display:inline-block;width:14px;height:14px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;vertical-align:middle;margin-right:6px"></span>Pubblicazione…';

  try {
    // 1. Pubblica la risposta sotto il commento (reply() ritorna 502 se FB rifiuta → throw).
    if (!whataboutismReplyPosted) {
      const r = await api(`/comments/${currentComment.id}/reply`, 'POST', { text });

      // Dev mode: nulla è stato inviato davvero → non approvare né dichiarare pubblicato.
      if (r && r.dev_mode) {
        closeModal('modal-whataboutism-reply');
        toast('Dev mode attivo: la risposta NON è stata inviata su Facebook', 'err');
        btn.disabled = false;
        btn.textContent = originalLabel;
        return;
      }
      whataboutismReplyPosted = true;
    }

    // 2. Approva il commento — esce dalla coda (solo se la risposta è stata pubblicata).
    await decideCall(currentComment.id, {
      decision: 'allow',
      note:     note || 'Approvato dopo risposta whataboutism inviata dal moderatore',
    });

    closeModal('modal-whataboutism-reply');
    splash('Risposta pubblicata su Facebook', 'Commento approvato e rimosso dalla coda.', { type: 'ok' });

    currentComment = null;
    document.getElementById('detail-content').style.display = 'none';
    document.getElementById('detail-empty').style.display   = 'flex';
    loadQueue();
    loadStats();

  } catch(e) {
    errEl.textContent = whataboutismReplyPosted
      ? 'La risposta è stata pubblicata, ma l\'approvazione non è riuscita: ' + (e.message || 'errore') + '. Premi di nuovo il pulsante per ritentare solo l\'approvazione.'
      : (e.message || 'Errore durante l\'invio.');
    errEl.style.display = 'block';
    btn.disabled = false;
    btn.textContent = whataboutismReplyPosted ? 'Riprova approvazione' : originalLabel;
  }
}

// ── Bans ──────────────────────────────────────────────────────────
let currentBanViolations = 'all';
let currentBcFilter      = 'all';

async function loadBanStats() {
  try {
    const d = await api('/bans/stats');
    document.getElementById('bs-temp').textContent = d.active_bans_by_type?.temp_ban ?? 0;
  } catch (e) {}
}

async function loadBans() {
  const tbody   = document.getElementById('ban-table-body');
  const countEl = document.getElementById('ban-count');
  tbody.innerHTML = '<tr><td colspan="8" class="loading">Caricamento…</td></tr>';
  try {
    const url = currentBanViolations === 'all'
      ? '/bans?limit=50'
      : `/bans?limit=50&ban_level=${encodeURIComponent(currentBanViolations)}`;
    const d = await api(url);
    countEl.textContent = `${d.total} utenti`;
    if (!d.items?.length) {
      tbody.innerHTML = '<tr><td colspan="8" class="empty">Nessun ban attivo</td></tr>';
      return;
    }
    tbody.innerHTML = d.items.map(b => `
      <tr>
        <td>
          <div class="ban-user-cell">
            <div class="ban-avatar">${(b.display_name||'?')[0].toUpperCase()}</div>
            <div>
              <div class="ban-name">${esc(b.display_name || 'Anonimo')}</div>
              <div class="ban-meta">${b.violation_count} violaz. · ${b.ban_level || 1}° ban · <a href="#" onclick="openDrawer(${b.social_user_id});return false" style="color:var(--accent);text-decoration:none">storico →</a></div>
            </div>
          </div>
        </td>
        <td style="font-size:12px;color:var(--muted)">${esc(b.page_name || 'Tutte')}</td>
        <td>${b.is_permanent ? '<span class="badge-perm">PERMANENTE</span>' : '<span class="badge-temp">TEMPORANEO</span>'}</td>
        <td>${b.decided_by === 'ai' ? '<span class="badge-ai">AI</span>' : '<span class="badge-human">Umano</span>'}</td>
        <td><div class="ban-reason" title="${esc(b.reason)}">${esc(b.reason || '—')}</div></td>
        <td style="font-size:12px;color:var(--muted);white-space:nowrap">${relTime(b.banned_at)}</td>
        <td style="font-size:12px;color:var(--muted);white-space:nowrap">${b.expires_at ? untilTime(b.expires_at) : '∞'}</td>
        <td><button class="btn-sm" data-name="${esc(b.display_name||'questo utente')}" onclick="doLiftBan(${Number(b.social_user_id)},this.dataset.name)">Revoca</button></td>
      </tr>`).join('');
  } catch (e) {
    tbody.innerHTML = '<tr><td colspan="8" class="empty">Errore nel caricamento</td></tr>';
  }
}

function setBanViolationsFilter(val, el) {
  currentBanViolations = val;
  document.querySelectorAll('[data-ban-violations]').forEach(b => b.classList.remove('active'));
  el.classList.add('active');
  loadBans();
}

async function doLiftBan(userId, name) {
  if (!(await confirmDialog({ title: 'Revocare il ban?', message: `Il ban di ${name} verrà revocato.`, confirmLabel: 'Revoca ban' }))) return;
  try {
    await api(`/users/${userId}/ban`, 'DELETE', { reason: 'Revoca manuale da dashboard' });
    toast('Ban revocato', 'ok');
    loadBans(); loadBanStats(); loadStats();
  } catch (e) { toast('Errore nella revoca', 'err'); }
}

// ── Banned comments ───────────────────────────────────────────────
async function loadBannedComments() {
  const list    = document.getElementById('bc-list');
  const countEl = document.getElementById('bc-count');
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const url = currentBcFilter === 'all'
      ? '/bans/comments?limit=50'
      : `/bans/comments?limit=50&decided_by=${currentBcFilter}`;
    const d = await api(url);
    countEl.textContent = `${d.total} commenti`;
    if (!d.items?.length) { list.innerHTML = '<div class="empty">Nessun commento rimosso</div>'; return; }
    list.innerHTML = d.items.map(c => {
      const cats    = (c.ai_categories||[]).map(cat => categoryChip(cat)).join(' ');
      const decider = decisionChips(c, humanDecided(c, 'hidden') ? humanLabel(c, 'Nascosto') : '', 'danger');

      // Build Facebook permalink: comment link if we have both IDs, otherwise post link
      let fbLink = '';
      if (c.platform_comment_id) {
        // Comment permalink: https://www.facebook.com/{page_id}?comment_id={comment_id}
        // Fallback to post if platform_post_id is available
        const postId    = c.platform_post_id  || '';
        const commentId = c.platform_comment_id;
        const pageId    = c.facebook_page_id  || '';
        if (postId) {
          fbLink = `https://www.facebook.com/permalink.php?story_fbid=${postId.split('_')[1]||postId}&id=${pageId}&comment_id=${commentId}`;
        } else if (pageId) {
          fbLink = `https://www.facebook.com/${pageId}/posts/${commentId}`;
        }
      } else if (c.platform_post_id) {
        const parts  = c.platform_post_id.split('_');
        const pageId = c.facebook_page_id || parts[0] || '';
        const postId = parts[1] || c.platform_post_id;
        fbLink = `https://www.facebook.com/permalink.php?story_fbid=${postId}&id=${pageId}`;
      }

      linkMap[c.id] = fbLink;
      bannedMap[c.id] = c;
      return `
        <div class="bc-item">
          <div class="bc-header has-menu">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px">${(c.display_name||'?')[0].toUpperCase()}</div>
            <span class="bc-user">${esc(c.display_name||'Anonimo')}</span>
            <span class="bc-page">${esc(c.page_name)}</span>${devChip(c)}
            <span class="bc-time">${relTime(c.processed_at||c.received_at)}</span>
            ${fbLink ? rowMenuButton(`openLinkMenu(event, ${c.id})`) : ''}
          </div>
          <div class="bc-content">${escTags(c.content)}</div>
          ${commentNotes(c)}
          <div class="ctx-thread" id="ctx-thread-${c.id}" hidden></div>
          <div class="bc-footer">
            ${decider} ${tagsGroup(c, cats)}
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

function setBcFilter(val, el) {
  currentBcFilter = val;
  document.querySelectorAll('#screen-banned-comments .filter-btn').forEach(b => b.classList.remove('active'));
  el.classList.add('active');
  loadBannedComments();
}

// ── Approved comments ─────────────────────────────────────────────
let currentAcFilter         = 'all'; // decided_by: all|ai|human
let currentAcSignalFilter   = 'all'; // signal: all|any|fact_check|whataboutism|none
let currentAcCategoryFilter = '';    // categoria AI (vuoto = tutte)

async function loadApprovedComments() {
  const list    = document.getElementById('ac-list');
  const countEl = document.getElementById('ac-count');
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const params = new URLSearchParams({ limit: 50 });
    if (currentAcFilter         !== 'all') params.set('decided_by', currentAcFilter);
    if (currentAcSignalFilter   !== 'all') params.set('signal',     currentAcSignalFilter);
    if (currentAcCategoryFilter !== '')    params.set('category',   currentAcCategoryFilter);
    const url = `/comments/approved?${params.toString()}`;
    const d = await api(url);
    countEl.textContent = `${d.total} commenti`;
    if (!d.items?.length) { list.innerHTML = '<div class="empty">Nessun commento approvato</div>'; return; }
    list.innerHTML = d.items.map(c => {
      const cats    = (c.ai_categories||[]).map(cat => categoryChip(cat)).join(' ');
      // Fact-check / whataboutism pubblicati in automatico compaiono già come segnali accanto.
      const decider = decisionChips(c, humanDecided(c, 'visible') ? humanLabel(c, 'Approvato') : '', 'ok');

      let fbLink = '';
      if (c.platform_comment_id) {
        const postId    = c.platform_post_id  || '';
        const commentId = c.platform_comment_id;
        const pageId    = c.facebook_page_id  || '';
        if (postId) {
          fbLink = `https://www.facebook.com/permalink.php?story_fbid=${postId.split('_')[1]||postId}&id=${pageId}&comment_id=${commentId}`;
        } else if (pageId) {
          fbLink = `https://www.facebook.com/${pageId}/posts/${commentId}`;
        }
      } else if (c.platform_post_id) {
        const parts  = c.platform_post_id.split('_');
        const pageId = c.facebook_page_id || parts[0] || '';
        const postId = parts[1] || c.platform_post_id;
        fbLink = `https://www.facebook.com/permalink.php?story_fbid=${postId}&id=${pageId}`;
      }

      approvedMap[c.id] = Object.assign({}, c, { _fbLink: fbLink });
      return `
        <div class="bc-item">
          <div class="bc-header has-menu">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px;background:var(--success)">${(c.display_name||'?')[0].toUpperCase()}</div>
            <span class="bc-user">${esc(c.display_name||'Anonimo')}</span>
            <span class="bc-page">${esc(c.page_name)}</span>${devChip(c)}
            <span class="bc-time">${relTime(c.processed_at||c.received_at)}</span>
            ${rowMenuButton(`openApprovedMenu(event, ${c.id})`)}
          </div>
          <div class="bc-content">${escTags(c.content)}</div>
          ${commentNotes(c)}
          <div class="ctx-thread" id="ctx-thread-${c.id}" hidden></div>
          <div class="bc-footer">
            ${decider} ${tagsGroup(c, cats)}
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

// Commento già approvato → nascondi con avviso (solo admin/supervisor; il server lo impone).
const approvedMap = {};
const bannedMap = {};
function openApprovedMenu(ev, id) {
  const c = approvedMap[id];
  if (!c) return;
  const items = [];
  if (c._fbLink) items.push({ label: 'Vedi su Facebook', icon: MENU_ICONS.link, href: c._fbLink });
  if (CONTEXT_ON) items.push({ label: 'Contesto della discussione', icon: MENU_ICONS.check, onClick: () => toggleListContext(id) });
  if (['admin', 'supervisor'].includes(currentUserRole)) {
    items.push({ label: 'Nascondi con avviso…', icon: MENU_ICONS.hide, tone: 'warn', onClick: () => hideApprovedComment(id) });
  }
  if (REEVALUATE) items.push({ label: 'Rivaluta con AI…', icon: MENU_ICONS.check, onClick: () => reevaluateComment(id) });
  if (TRAINING.active) items.push({ label: 'Inserisci nota addestramento…', icon: MENU_ICONS.check, onClick: () => addTrainingNote(id) });
  openRowMenu(ev.currentTarget, items);
}

function hideApprovedComment(id) {
  const c = approvedMap[id];
  if (!c) return;
  openHideReply({ id: c.id, content: c.content, source: 'approved' });
}

function setAcFilter(val, el) {
  currentAcFilter = val;
  // Active state isolato al gruppo decided_by — non azzera il filtro signal.
  document.querySelectorAll('[data-filter-group="ac-decided"] .filter-btn').forEach(b => b.classList.remove('active'));
  el.classList.add('active');
  loadApprovedComments();
}

function setAcSignalFilter(val, el) {
  currentAcSignalFilter = val;
  document.querySelectorAll('[data-filter-group="ac-signal"] .filter-btn').forEach(b => b.classList.remove('active'));
  el.classList.add('active');
  loadApprovedComments();
}

function setAcCategoryFilter(val) {
  currentAcCategoryFilter = val;
  loadApprovedComments();
}

// ── Menzioni su post di altre pagine (Enterprise, sola lettura) ───
const mentionMap = {};

// Link a Facebook: il post_id di una menzione appartiene a un'ALTRA pagina (prefisso del post_id).
function mentionLinks(m) {
  const [ownerId, storyId] = String(m.platform_post_id || '').split('_');
  if (!storyId) return { post: '', comment: '' };
  const post = `https://www.facebook.com/permalink.php?story_fbid=${encodeURIComponent(storyId)}&id=${encodeURIComponent(ownerId)}`;
  const comment = m.platform_comment_id && m.platform_comment_id !== m.platform_post_id
    ? `${post}&comment_id=${encodeURIComponent(m.platform_comment_id)}` : '';
  return { post, comment };
}

function showMentionsWall(locked) {
  const wall    = document.getElementById('mentions-upgrade-wall');
  const content = document.getElementById('mentions-content');
  if (wall)    wall.style.display    = locked ? 'block' : 'none';
  if (content) content.style.display = locked ? 'none'  : 'block';
}

// Il server decide (403 senza licenza Enterprise): così funziona anche aprendo la schermata
// da una notifica push, prima che initApp() abbia letto la licenza.
async function loadMentions() {
  const list    = document.getElementById('mentions-list');
  const countEl = document.getElementById('mentions-count');
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const d = await api('/mentions?limit=100');
    showMentionsWall(false);
    countEl.textContent = `${d.total} menzioni`;
    if (!d.items?.length) { list.innerHTML = '<div class="empty">Nessuna menzione</div>'; return; }
    list.innerHTML = d.items.map(m => {
      mentionMap[m.id] = Object.assign({}, m, { _links: mentionLinks(m) });
      const name = m.display_name || 'Utente';
      return `
        <div class="bc-item">
          <div class="bc-header has-menu">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px">${esc(name[0].toUpperCase())}</div>
            <span class="bc-user">${esc(name)}</span>
            <span class="bc-page">${esc(m.page_name)}</span>
            <span class="bc-time" title="${esc(m.mentioned_at)}">${relTime(m.mentioned_at)}</span>
            ${rowMenuButton(`openMentionMenu(event, ${m.id})`)}
          </div>
          <div class="bc-content">${m.excerpt ? esc(m.excerpt) : '<span style="color:var(--muted)">Testo non disponibile</span>'}</div>
        </div>`;
    }).join('');
  } catch (e) {
    if (e.data?.feature === 'mentions') { showMentionsWall(true); return; }
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

function openMentionMenu(ev, id) {
  const m = mentionMap[id];
  if (!m) return;
  const items = [];
  if (m._links.comment) items.push({ label: 'Vedi il commento su Facebook', icon: MENU_ICONS.link, href: m._links.comment });
  if (m._links.post)    items.push({ label: 'Vedi il post su Facebook',     icon: MENU_ICONS.link, href: m._links.post });
  openRowMenu(ev.currentTarget, items);
}

// ── User drawer (drill-down) ──────────────────────────────────────
// Stato dei commenti nel drawer "storico" utente.
const DRAWER_STATUS = {
  hidden:            { label: 'Nascosto',               cls: 'badge-perm' },
  hidden_reportable: { label: 'Nascosto · segnalabile', cls: 'badge-perm' },
  appeal_pending:    { label: 'Ricorso in attesa',      cls: 'badge-temp' },
  reported_legal:    { label: 'Segnalato',              cls: 'badge-perm' },
  removed:           { label: 'Rimosso',                cls: 'badge-perm' },
  escalated_human:   { label: 'In coda',                cls: 'badge-temp' },
};

async function openDrawer(userId) {
  document.getElementById('drawer-overlay').classList.add('open');
  document.getElementById('user-drawer').classList.add('open');
  document.getElementById('drawer-body').innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const [user, comments] = await Promise.all([
      api(`/users/${userId}`),
      api(`/bans/${userId}/comments`),
    ]);
    const u  = user.user || {};
    const bs = user.ban_status || {};
    document.getElementById('drawer-title').textContent = u.display_name || 'Dettaglio utente';

    const commentHtml = (comments.comments || []).map(c => {
      const cats = (c.ai_categories||[]).map(cat => categoryChip(cat)).join(' ');
      const decider = c.decided_by_human
        ? ` · <span class="badge-human" title="Decisione di un moderatore">${esc(c.decided_by_name || 'Umano')}</span>`
        : '';
      return `
        <div style="margin-bottom:14px;padding-bottom:14px;border-bottom:1px solid var(--border)">
          <div style="font-size:12px;color:var(--muted);margin-bottom:6px">
            ${esc(c.page_name)} · ${relTime(c.received_at)}
            · <span class="${DRAWER_STATUS[c.status]?.cls || 'badge-temp'}">${DRAWER_STATUS[c.status]?.label || esc(c.status)}</span>${decider}
          </div>
          <div class="bc-content">${escTags(c.content)}</div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px">
            ${cats}
            ${c.ai_reason ? `<span style="font-size:11px;color:var(--muted)">${escTags(c.ai_reason)}</span>` : ''}
          </div>
        </div>`;
    }).join('') || '<div class="empty" style="padding:20px 0">Nessun commento nascosto</div>';

    document.getElementById('drawer-body').innerHTML = `
      <div class="drawer-section">
        <div class="drawer-section-title">Profilo</div>
        <div class="drawer-stat-row">
          <div class="drawer-stat">
            <div class="drawer-stat-val ${u.violation_count>0?'danger':''}">${u.violation_count||0}</div>
            <div class="drawer-stat-lbl">Violazioni totali</div>
          </div>
          <div class="drawer-stat">
            <div class="drawer-stat-val">${u.ban_status||'clean'}</div>
            <div class="drawer-stat-lbl">Stato ban</div>
          </div>
        </div>
        ${bs.banned ? `
          <div style="background:var(--danger-bg);border:1px solid rgba(247,82,82,.2);border-radius:var(--radius);padding:10px 14px;font-size:13px;margin-bottom:14px">
            🚫 Ban ${bs.type==='perm_ban'?'permanente':'temporaneo'}
            ${bs.expires_at ? '· scade '+untilTime(bs.expires_at) : ''}
            <br><span style="font-size:11px;color:var(--muted)">${esc(bs.reason||'')}</span>
          </div>
          <button class="btn btn-approve" style="width:100%;margin-bottom:14px" data-name="${esc(u.display_name||'utente')}" onclick="doLiftBan(${Number(u.id)},this.dataset.name);closeDrawer()">
            ✓ Revoca ban
          </button>` : ''}
      </div>
      <div class="drawer-section">
        <div class="drawer-section-title">Commenti nascosti e in coda (${comments.total||0})</div>
        ${commentHtml}
      </div>`;
  } catch (e) {
    document.getElementById('drawer-body').innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

function closeDrawer() {
  document.getElementById('drawer-overlay').classList.remove('open');
  document.getElementById('user-drawer').classList.remove('open');
}

// ── Appeals queue ─────────────────────────────────────────────────
async function loadAppeals() {
  const list    = document.getElementById('appeals-list');
  const countEl = document.getElementById('appeals-count');
  if (!list) return;
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const d = await api('/appeals?limit=50');
    countEl && (countEl.textContent = `${d.total} ricorsi`);
    if (!d.items?.length) {
      list.innerHTML = '<div class="empty">Nessun ricorso in attesa ✓</div>';
      return;
    }
    d.items.forEach(a => { appealHashes[a.appeal_id] = a.content_hash; });
    list.innerHTML = d.items.map(a => {
      const cats = (a.ai_categories||[]).map(c => categoryChip(c)).join(' ');
      return `
        <div class="bc-item" id="appeal-${a.appeal_id}">
          <div class="bc-header">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px;background:#6366f1">${(a.display_name||'?')[0].toUpperCase()}</div>
            <span class="bc-user">${esc(a.display_name||'Anonimo')}</span>
            <span class="bc-page">${esc(a.page_name)}</span>
            <span class="bc-time">${relTime(a.submitted_at)}</span>
          </div>
          ${postLine(a)}
          <div style="font-size:12px;color:var(--muted);margin:6px 0 4px">Commento nascosto:</div>
          ${editedBlock(a) || `<div class="bc-content" style="background:var(--surface2,#f8fafc)">${escTags(a.content)}</div>`}
          ${a.ai_public_reason ? `<div style="font-size:11.5px;color:var(--muted);margin:6px 0 2px">Motivazione notificata: <em>${esc(a.ai_public_reason)}</em></div>` : ''}
          <div style="font-size:12px;color:var(--muted);margin:8px 0 4px">Motivazione del ricorso:</div>
          <div class="bc-content" style="background:rgba(99,102,241,.06);border-color:rgba(99,102,241,.2)">${esc(a.appeal_text||'—')}</div>
          <div class="bc-footer" style="margin-top:10px">
            ${cats}
            <div style="margin-left:auto;display:flex;gap:8px">
              <button class="btn btn-approve" style="padding:6px 14px;font-size:12px" onclick="decideAppeal(${a.appeal_id}, ${a.comment_id}, 'accept')">✓ Accetta ricorso</button>
              <button class="btn btn-remove"  style="padding:6px 14px;font-size:12px" onclick="decideAppeal(${a.appeal_id}, ${a.comment_id}, 'reject')">✕ Rigetta ricorso</button>
            </div>
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

let _pendingAppeal = null;

const appealHashes = {};   // impronta del testo mostrato in ogni ricorso
function decideAppeal(appealId, commentId, decision) {
  _pendingAppeal = { appealId, commentId, decision };
  const isAccept = decision === 'accept';
  document.getElementById('appeal-modal-title').textContent    = isAccept ? '✓ Accetta ricorso' : '✕ Rigetta ricorso';
  document.getElementById('appeal-modal-subtitle').textContent = isAccept
    ? 'Il commento verrà ripristinato e tornerà visibile al pubblico.'
    : 'Il commento rimarrà nascosto. L\'utente riceverà una notifica privata.';
  document.getElementById('appeal-modal-note').value           = '';
  document.getElementById('appeal-modal-err').style.display    = 'none';
  const confirmBtn = document.getElementById('appeal-modal-confirm');
  confirmBtn.className = isAccept ? 'btn-primary' : 'btn btn-remove';
  confirmBtn.textContent = isAccept ? 'Conferma accettazione' : 'Conferma rigetto';
  openModal('modal-appeal-decision');
  setTimeout(() => document.getElementById('appeal-modal-note').focus(), 80);
}

async function confirmAppealDecision() {
  if (!_pendingAppeal) return;
  const { appealId, commentId, decision } = _pendingAppeal;
  const note    = document.getElementById('appeal-modal-note').value.trim();
  const errEl   = document.getElementById('appeal-modal-err');
  const confirmBtn = document.getElementById('appeal-modal-confirm');
  errEl.style.display = 'none';

  const origHTML = confirmBtn.innerHTML;
  confirmBtn.disabled = true;
  confirmBtn.innerHTML = `<span style="display:inline-flex;align-items:center;gap:7px">
    <svg style="animation:spin .7s linear infinite;flex-shrink:0" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/></svg>
    In corso…
  </span>`;

  try {
    // Training AI: se il server chiede la nota di addestramento, la si raccoglie e si rinvia la decisione.
    const payload = { decision, note, content_hash: appealHashes[appealId] };
    let res;
    try {
      res = await api(`/appeals/${appealId}/decide`, 'POST', payload);
    } catch (err) {
      if (err.code !== 'training_note_required') throw err;
      const tn = await askTrainingNote({ kind: err.data?.kind, min: err.data?.min_chars });
      if (tn === null) throw new Error('Decisione non applicata: nota di addestramento non inserita');
      res = await api(`/appeals/${appealId}/decide`, 'POST', Object.assign({}, payload, { training_note: tn }));
    }
    if (res && res.training) {
      TRAINING.count = res.training.count; TRAINING.target = res.training.target;
      if (res.training.completed) { TRAINING.active = false; toast('Training AI: raccolta completata, analisi in corso', 'ok'); }
    }
    closeModal('modal-appeal-decision');
    toast(decision === 'accept'
      ? 'Ricorso accettato · commento ripristinato'
      : 'Ricorso rigettato · utente notificato', 'ok');
    document.getElementById(`appeal-${appealId}`)?.remove();
    _pendingAppeal = null;
    loadStats();
  } catch (e) {
    errEl.textContent = e.message || 'Errore durante l\'operazione.';
    errEl.style.display = 'block';
    confirmBtn.disabled = false;
    confirmBtn.innerHTML = origHTML;
  }
}

// ── Hidden comments ───────────────────────────────────────────────
let currentHcSignalFilter   = 'all'; // signal: all|any|fact_check|whataboutism|none
let currentHcCategoryFilter = '';    // categoria AI (vuoto = tutte)

async function loadHiddenComments() {
  const list    = document.getElementById('hidden-list');
  const countEl = document.getElementById('hidden-count');
  if (!list) return;
  list.innerHTML = '<div class="loading">Caricamento…</div>';
  try {
    const params = new URLSearchParams({ limit: 50 });
    if (currentHcSignalFilter   !== 'all') params.set('signal',   currentHcSignalFilter);
    if (currentHcCategoryFilter !== '')    params.set('category', currentHcCategoryFilter);
    const d = await api(`/comments/hidden?${params.toString()}`);
    countEl && (countEl.textContent = `${d.total} commenti`);
    if (!d.items?.length) {
      list.innerHTML = '<div class="empty">Nessun commento nascosto</div>';
      return;
    }
    const isAdminOrSupervisor = ['admin','supervisor'].includes(currentUserRole);
    list.innerHTML = d.items.map(c => {
      const cats = (c.ai_categories||[]).map(cat => categoryChip(cat)).join(' ');
      const appealBadge = c.has_appeal
        ? `<span class="chip chip-info">Ricorso ${c.appeal_status === 'pending' ? 'in attesa' : esc(c.appeal_status)}</span>`
        : '';
      // Due livelli di badge "reportable":
      //   pending_legal_review = auto-nascosto dall'AI, ancora da revisionare
      //                          → badge giallo "⏳ in attesa valutazione legale"
      //   is_reportable + !pending = nascosto + revisionato come reportable
      //                              → badge rosso "⚠️ segnalabile"
      const reportBadge = c.pending_legal_review
        ? '<span class="chip" style="background:rgba(247,178,68,.15);color:var(--warn);border:1px solid rgba(247,178,68,.3)">⏳ in attesa valutazione legale</span>'
        : (c.is_reportable ? '<span class="chip chip-danger">⚠️ segnalabile</span>' : '');
      // Chi ha nascosto il commento: o un moderatore (nome valorizzato), o l'AI
      // (auto-hide della pipeline — caso tipico dei reportable e degli "hide" diretti).
      const deciderBadge = decisionChips(c, humanDecided(c, 'hidden') ? humanLabel(c, 'Nascosto') : '', 'danger');
      const fbLink = c.platform_comment_id && c.platform_post_id
        ? `https://www.facebook.com/permalink.php?story_fbid=${(c.platform_post_id.split('_')[1]||c.platform_post_id)}&id=${c.facebook_page_id}&comment_id=${c.platform_comment_id}`
        : '';
      const replyBlock = c.removal_reply_text
        ? `<div style="margin-bottom:8px;background:rgba(99,102,241,.06);border:1px solid rgba(99,102,241,.2);border-radius:6px;padding:10px 12px">
             <div style="font-size:10px;font-weight:600;color:var(--accent);text-transform:uppercase;letter-spacing:.06em;margin-bottom:4px">💬 Risposta inviata automaticamente</div>
             <div style="font-size:12.5px;color:var(--text);line-height:1.5;white-space:pre-wrap">${esc(c.removal_reply_text)}</div>
           </div>`
        : '';
      hiddenMap[c.id] = Object.assign({}, c, {
        _fbLink: fbLink,
        _canRestore: isAdminOrSupervisor && !c.pending_legal_review && !c.is_reportable && c.appeal_status !== 'pending' && !c.modified_at,
      });
      return `
        <div class="bc-item" id="hc-${c.id}">
          <div class="bc-header has-menu">
            <div class="ban-avatar" style="width:26px;height:26px;font-size:10px;background:#f7a244">${(c.display_name||'?')[0].toUpperCase()}</div>
            <span class="bc-user">${esc(c.display_name||'Anonimo')}</span>
            <span class="bc-page">${esc(c.page_name)}</span>${devChip(c)}
            <span class="bc-time">${relTime(c.processed_at||c.received_at)}</span>
            ${rowMenuButton(`openHiddenMenu(event, ${c.id})`)}
          </div>
          ${editedBlock(c) || `<div class="bc-content">${escTags(c.content)}</div>`}
          ${commentNotes(c)}
          ${replyBlock}
          <div class="ctx-thread" id="ctx-thread-${c.id}" hidden></div>
          <div class="bc-footer">
            ${deciderBadge} ${reportBadge} ${appealBadge} ${tagsGroup(c, cats)}
          </div>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = '<div class="empty">Errore nel caricamento</div>';
  }
}

const hiddenMap = {};
function openHiddenMenu(ev, id) {
  const c = hiddenMap[id];
  if (!c) return;
  const items = [];
  if (c._fbLink) items.push({ label: 'Vedi su Facebook', icon: MENU_ICONS.link, href: c._fbLink });
  if (CONTEXT_ON) items.push({ label: 'Contesto della discussione', icon: MENU_ICONS.check, onClick: () => toggleListContext(id) });
  if (c._canRestore) items.push({ label: 'Approva (senza risposta)…', icon: MENU_ICONS.check, tone: 'ok', onClick: () => restoreHiddenComment(id) });
  if (REEVALUATE && !(c.status === 'hidden' && c.previous_content)) items.push({ label: 'Rivaluta con AI…', icon: MENU_ICONS.check, onClick: () => reevaluateComment(id) });
  if (TRAINING.active) items.push({ label: 'Inserisci nota addestramento…', icon: MENU_ICONS.check, onClick: () => addTrainingNote(id) });
  openRowMenu(ev.currentTarget, items);
}

// Commento nascosto → approva senza risposta: torna visibile e scala 1 violazione (solo admin/supervisor).
async function restoreHiddenComment(id) {
  const r = await confirmDialogEx({
    title: 'Approvare il commento nascosto?',
    message: 'Il commento tornerà visibile e all\'utente verrà scalata 1 violazione (l\'eventuale ban innescato da questo commento viene revocato).\n\nNessuna risposta verrà pubblicata.',
    confirmLabel: 'Approva senza risposta',
    // Con l'addestramento attivo la nota interna serve anche a correggere l'AI: la chiediamo qui.
    noteLabel: TRAINING.active ? 'Nota interna — usata per l\'addestramento dell\'AI' : '',
    noteMin: TRAINING.min_note_chars || 15,
  });
  if (!r.ok) return;
  try {
    const payload = { decision: 'restore', note: r.note || 'Approvato senza risposta da supervisore (ripristino)' };
    if (r.note) payload.training_note = r.note;
    const res = await decideCall(id, payload);
    if (res && res.dev_mode) toast('Dev mode attivo: nessuna azione reale su Facebook', 'err');
    else toast('Commento approvato e ripristinato', 'ok');
    document.getElementById(`hc-${id}`)?.remove();
    loadStats();
  } catch (e) {
    toast('Errore: ' + e.message, 'err');
  }
}

function setHcSignalFilter(val, el) {
  currentHcSignalFilter = val;
  document.querySelectorAll('[data-filter-group="hc-signal"] .filter-btn').forEach(b => b.classList.remove('active'));
  el.classList.add('active');
  loadHiddenComments();
}

function setHcCategoryFilter(val) {
  currentHcCategoryFilter = val;
  loadHiddenComments();
}

// Popola i due <select> categoria all'avvio (chiamato da app.js dopo login).
// Usa CAT_LABELS (config.js) come unica fonte di verità per i nomi visualizzati.
function populateCategorySelects() {
  const opts = Object.entries(CAT_LABELS)
    .sort(([, a], [, b]) => a.localeCompare(b))
    .map(([key, lbl]) => `<option value="${key}">${lbl}</option>`)
    .join('');
  for (const id of ['ac-category-select', 'hc-category-select']) {
    const el = document.getElementById(id);
    if (el && el.options.length === 1) el.insertAdjacentHTML('beforeend', opts);
  }
}

