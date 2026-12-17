// Commenti nascosti poi modificati dall'autore: restano nascosti finché un moderatore decide.
// Il markup sta nei <template id="er-tpl-*"> di dashboard.html.
// Nella coda di revisione stanno nella stessa lista degli altri, con il badge "modificato"
// (loadQueue li unisce); nelle Segnalazioni hanno ancora un pannello a parte.

const ER_VERDICT = { allow: 'accettabile', hide: 'da nascondere', remove: 'da nascondere', reportable: 'possibile reato', uncertain: 'incerto' };

function erClone(id) {
  return document.getElementById(id).content.firstElementChild.cloneNode(true);
}

function erField(el, name) {
  return el.querySelector(`[data-f="${name}"]`);
}

// Testo prima/dopo e parere AI (solo indicativo).
function erDiffElement(c) {
  const el = erClone('er-tpl-diff');
  erField(el, 'before').textContent = c.previous_content || '—';
  erField(el, 'after').textContent  = c.content || '';

  let advice = null;
  try { advice = JSON.parse(c.modified_ai || 'null'); } catch (_) {}
  const box = erField(el, 'advice');
  if (advice) {
    const pct = aiPctText(advice.confidence);
    erField(el, 'verdict').textContent = (ER_VERDICT[advice.decision] || advice.decision || '—') + (pct ? ` · ${pct}` : '');
    erField(el, 'reason').textContent  = advice.reason || '';
    box.dataset.tone = aiTone(advice.decision);
  } else if (c.modified_ai_at) {
    erField(el, 'verdict').textContent = 'in arrivo';
  } else {
    box.hidden = true;
  }
  return el;
}

// Per le liste che compongono il markup a stringa (ricorsi, segnalazioni, nascosti).
// Con il commento già riesaminato e ancora nascosto resta visibile il testo originale.
function editedBlock(c) {
  if (!c.previous_content) return '';
  const el = erDiffElement(c);
  erField(el, 'label').hidden = !c.modified_at;
  return el.outerHTML;
}

function erCard(c) {
  const el = erClone('er-tpl-card');
  el.id = `er-${c.id}`;
  erField(el, 'user').textContent = `Utente #${c.social_user_id}`;
  erField(el, 'page').textContent = c.page_name || '';
  erField(el, 'time').textContent = relTime(c.modified_at);
  erField(el, 'dev').innerHTML = devChip(c);
  const post = erField(el, 'post');
  post.textContent = c.post_excerpt ? `📝 Post: ${c.post_excerpt}` : '';
  post.hidden = !c.post_excerpt;
  erField(el, 'diff').appendChild(erDiffElement(c));
  const why = erField(el, 'why');
  why.textContent = c.ai_reason ? `Motivo del nascondimento: ${c.ai_reason}` : '';
  why.hidden = !c.ai_reason;
  erField(el, 'cats').innerHTML = (c.ai_categories || []).map(cat => categoryChip(cat)).join(' ');

  const accept = erField(el, 'accept');
  accept.hidden = !['admin', 'supervisor'].includes(currentUserRole);
  accept.addEventListener('click', () => decideModified(c, 'accept'));
  erField(el, 'keep').addEventListener('click', () => decideModified(c, 'keep'));
  return el;
}

async function loadModified(area) {
  const panel = document.getElementById(`er-panel-${area}`);
  if (!panel) return;
  try {
    const d = await api(`/queue/modified?area=${area}`);
    erField(panel, 'count').textContent = d.total;
    erField(panel, 'list').replaceChildren(...(d.items || []).map(erCard));
    panel.hidden = !d.items?.length;
  } catch (_) {
    panel.hidden = true;
  }
}

// Commenti modificati per la coda di revisione, da unire alla lista. Mai bloccante: se la
// chiamata fallisce la coda mostra solo i commenti normali.
async function fetchQueueModified() {
  try {
    const d = await api('/queue/modified?area=queue');
    return (d.items || []).map(c => Object.assign(c, { is_modified: true }));
  } catch (_) {
    return [];
  }
}

// Dettaglio di un commento modificato (pannello "Revisione" accanto alla lista).
function showModifiedDetail(c) {
  document.getElementById('detail-empty').style.display = 'none';
  const box = document.getElementById('detail-content');
  box.style.display = 'block';
  box.replaceChildren(erCard(c));
}

async function decideModified(c, decision) {
  const accept = decision === 'accept';
  const ok = await confirmDialog({
    title: accept ? 'Accettare il testo modificato?' : 'Lasciare il commento nascosto?',
    message: accept
      ? 'Il commento tornerà visibile con il testo nuovo e la violazione verrà tolta (con l\'eventuale ban innescato da questo commento).'
      : 'Il commento resta nascosto e la violazione resta. Non viene inviato alcun avviso.',
    confirmLabel: accept ? 'Accetta' : 'Lascia nascosto',
    danger: false,
  });
  if (!ok) return;
  try {
    await api(`/comments/${c.id}/modified`, 'POST', { decision, content_hash: c.content_hash });
    toast(accept ? 'Testo accettato: commento di nuovo visibile' : 'Commento lasciato nascosto', 'ok');
    loadStats();
  } catch (e) {
    toast('Errore: ' + e.message, 'err');
  }
  currentComment = null;
  document.getElementById('detail-content').style.display = 'none';
  document.getElementById('detail-empty').style.display   = 'flex';
  loadQueue();
  if (document.getElementById('screen-reportable').classList.contains('active')) loadModified('reportable');
}
