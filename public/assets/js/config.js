// ── Config & shared state ─────────────────────────────────────────
const HUB_URL = window.MH_URL || '';
let TOKEN = localStorage.getItem('mh_token') || '';
let currentUserRole = '';   // set after login — drives admin-only UI
let currentUserId   = 0;    // id dell'utente connesso (serve a non proporre il reset della propria password)
let currentComment  = null; // comment currently selected in queue
const queueMap = {};        // id → comment object

// Human-readable labels for AI moderation categories
const CAT_LABELS = {
  pig_butchering:        'Truffa sentimentale',
  wallet_theft:          'Furto wallet crypto',
  fake_giveaway:         'Falso giveaway',
  phishing:              'Phishing',
  scam:                  'Truffa generica',
  spam:                  'Spam',
  grooming:              'Adescamento',
  hate_speech:           "Incitamento all'odio",
  harassment:            'Molestia',
  violence:              'Violenza',
  sexual:                'Contenuto sessuale',
  misinformation:        'Disinformazione',
  coordinated_behaviour: 'Comportamento coordinato',
  impersonation:         'Impersonificazione',
  investment_fraud:      'Truffa investimenti',
  fake_testimonial:      'Testimonianza falsa',
  doxxing:               'Doxxing',
  journalist_criticism:  'Critica giornalista',
  outlet_criticism:      'Critica testata',
  illegal_content:       'Contenuto illegale',
};

// Per-category color palette: ogni categoria ha la sua identità visiva nei chip.
// Gruppi cromatici: truffe in rosso, spam in arancione, odio/molestia in magenta,
// disinformazione in viola, sexual/illegal in tonalità più cupe.
const CAT_COLORS = {
  // Truffe e frodi (rossi)
  pig_butchering:        '#d63a3a',
  wallet_theft:          '#b91c1c',
  fake_giveaway:         '#dc2626',
  phishing:              '#ef4444',
  scam:                  '#f75252',
  investment_fraud:      '#c1272d',
  impersonation:         '#e11d48',
  fake_testimonial:      '#9f1239',
  // Spam e coordinati (arancioni / blu chiaro)
  spam:                  '#f7b244',
  coordinated_behaviour: '#4fa8f7',
  // Predatori (rosso scuro / cremisi)
  grooming:              '#a31515',
  // Odio e molestie (magenta / ambra)
  hate_speech:           '#e055a3',
  harassment:            '#e08c44',
  // Violenza
  violence:              '#e05050',
  // Sesso / illegali (cupi)
  sexual:                '#7c3aed',
  illegal_content:       '#991b1b',
  doxxing:               '#831843',
  // Disinformazione (viola)
  misinformation:        '#7c6ef7',
  // Editoriali (azzurri)
  journalist_criticism:  '#4f8ef7',
  outlet_criticism:      '#0ea5e9',
};

// Restituisce un chip colorato per una categoria. Tono: pieno ma non sgargiante
// (background 14% opaco + border 28% + testo solido) così resta leggibile sia
// in tema scuro che chiaro. Fallback a grigio per categorie sconosciute.
function categoryChip(cat) {
  // hasOwn: una categoria come "constructor" non deve pescare proprietà ereditate e rompere la lista.
  const label = Object.hasOwn(CAT_LABELS, cat) ? CAT_LABELS[cat] : String(cat).replace(/_/g, ' ');
  const color = Object.hasOwn(CAT_COLORS, cat) ? CAT_COLORS[cat] : '#9ca3af';
  // Costruisce rgba dal hex per background e border.
  const r = parseInt(color.slice(1, 3), 16);
  const g = parseInt(color.slice(3, 5), 16);
  const b = parseInt(color.slice(5, 7), 16);
  return `<span class="chip" style="background:rgba(${r},${g},${b},.14);color:${color};border:1px solid rgba(${r},${g},${b},.30)">${esc(label)}</span>`;
}

// ── API helper ────────────────────────────────────────────────────
async function api(path, method = 'GET', body = null) {
  const opts = {
    method,
    headers: { 'Authorization': 'Bearer ' + TOKEN, 'Content-Type': 'application/json' },
  };
  if (body) opts.body = JSON.stringify(body);
  const r = await fetch(HUB_URL + '/api' + path, opts);
  if (r.status === 401) { logout(); throw new Error('Non autorizzato'); }
  const data = await r.json();
  if (!r.ok) {
    const err = new Error(data?.error || `Errore HTTP ${r.status}`);
    err.code = data?.code;
    err.data = data;
    throw err;
  }
  return data;
}

// ── Utils ─────────────────────────────────────────────────────────
function esc(s) {
  return String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// Come esc(), ma evidenzia gli utenti taggati nei commenti: il segnaposto («[UTENTE_TAGGATO_1]»)
// per chi non può vedere il nome, il nome stesso (racchiuso dal server tra due U+2063) per gli altri.
function escTags(s) {
  return esc(s)
    .replace(/\[UTENTE_TAGGATO_\d+\]/g, m => `<span class="tag-ph" title="Utente taggato nel commento (nome nascosto)">${m}</span>`)
    .replace(/\u2063([^\u2063]+)\u2063/g, (m, n) => `<span class="tag-ph" title="Utente taggato nel commento">${n}</span>`);
}

function relTime(ts) {
  if (!ts) return '';
  // MySQL datetimes have no timezone suffix. We treat them as local server time
  // by replacing the space with 'T' but NOT appending 'Z' (which would force UTC).
  // If the server is in Europe/Rome the browser would show wrong times with 'Z'.
  const d = new Date(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(ts) ? ts.replace(' ', 'T') : ts);
  if (isNaN(d)) return '';
  const diff = Math.floor((Date.now() - d.getTime()) / 1000);
  if (diff < 0)     return 'adesso';
  if (diff < 60)    return diff + 's fa';
  if (diff < 3600)  return Math.floor(diff / 60) + 'm fa';
  if (diff < 86400) return Math.floor(diff / 3600) + 'h fa';
  return Math.floor(diff / 86400) + 'g fa';
}

// Like relTime but for FUTURE timestamps (e.g. ban expiry): "tra 5g", "tra 3h".
function untilTime(ts) {
  if (!ts) return '';
  const d = new Date(/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(ts) ? ts.replace(' ', 'T') : ts);
  if (isNaN(d)) return '';
  const diff = Math.floor((d.getTime() - Date.now()) / 1000);
  if (diff <= 0)    return 'scaduto';
  if (diff < 60)    return 'tra <1m';
  if (diff < 3600)  return 'tra ' + Math.floor(diff / 60) + 'm';
  if (diff < 86400) return 'tra ' + Math.floor(diff / 3600) + 'h';
  return 'tra ' + Math.floor(diff / 86400) + 'g';
}

let toastTimer;
function toast(msg, type = 'ok') {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = 'show ' + type;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => el.className = '', 3000);
}

// ── Splash di conferma (centrato, si chiude da solo) ───────────────
const SPLASH_ICONS = {
  ok:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>',
  err: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18M6 6l12 12"/></svg>',
};
let splashTimer;
/**
 * Mostra un riquadro di conferma centrato che si chiude in automatico.
 * @param {string} title  riga principale
 * @param {string} sub    sottotitolo (opzionale)
 * @param {{type?:'ok'|'err', duration?:number}} opts
 */
function splash(title, sub = '', opts = {}) {
  const type     = opts.type || 'ok';
  const duration = opts.duration || 2500;
  const el  = document.getElementById('splash');
  const bar = document.getElementById('splash-bar');
  document.getElementById('splash-icon').innerHTML  = SPLASH_ICONS[type] || SPLASH_ICONS.ok;
  document.getElementById('splash-title').textContent = title;
  document.getElementById('splash-sub').textContent   = sub;
  el.className = 'show ' + type;
  // (ri)avvia l'animazione della barra di avanzamento
  bar.style.animation = 'none';
  // eslint-disable-next-line no-unused-expressions
  bar.offsetHeight; // reflow
  bar.style.animation = `splashDeplete ${duration}ms linear forwards`;
  clearTimeout(splashTimer);
  splashTimer = setTimeout(closeSplash, duration);
}
function closeSplash() {
  clearTimeout(splashTimer);
  const el = document.getElementById('splash');
  if (el) el.className = '';
}

function renderBarChart(elId, data, colors, labels, sortDesc = false, normaliseToMax = false, keepZero = false) {
  const el = document.getElementById(elId);
  if (!el) return;
  const allEntries = Object.entries(data);
  const entries    = keepZero ? allEntries : allEntries.filter(([, v]) => Number(v) > 0);
  // Se keepZero=true ma TUTTI i valori sono 0, mostra comunque l'avviso vuoto.
  const totalSum = allEntries.reduce((a, [, v]) => a + Number(v), 0);
  if (!entries.length || (keepZero && totalSum === 0)) {
    el.innerHTML = '<div style="padding:20px;text-align:center;font-size:12px;color:var(--muted)">Nessun dato disponibile</div>';
    return;
  }
  if (sortDesc) entries.sort(([, a], [, b]) => Number(b) - Number(a));
  const max   = normaliseToMax ? Math.max(...entries.map(([, v]) => Number(v))) : null;
  const total = normaliseToMax ? null : (entries.reduce((a, [, v]) => a + Number(v), 0) || 1);
  const rows = entries.map(([k, v]) => {
    const label = labels[k] || CAT_LABELS[k] || k.replace(/_/g, ' ');
    const pct   = normaliseToMax
      ? Math.round(Number(v) / max * 100)
      : Math.round(Number(v) / total * 100);
    return `
    <div class="chart-row">
      <div class="chart-label" title="${esc(label)}">${esc(label)}</div>
      <div class="chart-bar-track"><div class="chart-bar-fill" style="width:${pct}%;background:${colors[k]||'#4f8ef7'}"></div></div>
      <div class="chart-count">${v}</div>
    </div>`;
  }).join('');
  el.innerHTML = `<div class="chart-bar-wrap">${rows}</div>`;
}

// Curva liscia che passa per tutti i punti senza mai uscire dall'intervallo dei dati (niente valori
// sotto lo zero tra due giorni a zero): spline cubica monotona (Fritsch–Carlson).
function smoothLinePath(pts) {
  const n = pts.length;
  if (n < 2) return n ? `M${pts[0][0].toFixed(1)} ${pts[0][1].toFixed(1)}` : '';
  const dx = [], sl = [];
  for (let i = 0; i < n - 1; i++) {
    dx[i] = pts[i + 1][0] - pts[i][0];
    sl[i] = (pts[i + 1][1] - pts[i][1]) / (dx[i] || 1);
  }
  const m = [sl[0]];
  for (let i = 1; i < n - 1; i++) m[i] = sl[i - 1] * sl[i] <= 0 ? 0 : (sl[i - 1] + sl[i]) / 2;
  m[n - 1] = sl[n - 2];
  for (let i = 0; i < n - 1; i++) {
    if (sl[i] === 0) { m[i] = 0; m[i + 1] = 0; continue; }
    const a = m[i] / sl[i], b = m[i + 1] / sl[i], h = Math.hypot(a, b);
    if (h > 3) { m[i] = 3 * a / h * sl[i]; m[i + 1] = 3 * b / h * sl[i]; }
  }
  let d = `M${pts[0][0].toFixed(1)} ${pts[0][1].toFixed(1)}`;
  for (let i = 0; i < n - 1; i++) {
    const c1x = pts[i][0] + dx[i] / 3, c1y = pts[i][1] + m[i] * dx[i] / 3;
    const c2x = pts[i + 1][0] - dx[i] / 3, c2y = pts[i + 1][1] - m[i + 1] * dx[i] / 3;
    d += ` C${c1x.toFixed(1)} ${c1y.toFixed(1)} ${c2x.toFixed(1)} ${c2y.toFixed(1)} ${pts[i + 1][0].toFixed(1)} ${pts[i + 1][1].toFixed(1)}`;
  }
  return d;
}

// ── Grafico a linee: andamento giornaliero ───────────────────────
// model = { days:[{date:'YYYY-MM-DD', <chiave>:n, …}], series:[{key,label,color}], base:'received' }
// Una scala sola (numeri oppure % dei commenti ricevuti), legenda che accende/spegne le linee,
// crosshair con una lettura per giorno (anche con le frecce da tastiera) e vista a tabella.
function renderLineChart(elId, model) {
  const root = document.getElementById(elId);
  if (!root) return;
  let days = model.days || [];
  // L'asse parte dal primo giorno con dati (almeno 10 giorni di contesto): un hub nuovo non mostra settimane vuote.
  const first = days.findIndex(d => model.series.some(s => (d[s.key] || 0) > 0));
  if (first > 0) days = days.slice(Math.min(first, Math.max(0, days.length - 10)));
  if (!days.length || first === -1) {
    root.innerHTML = '<div style="padding:20px;text-align:center;font-size:12px;color:var(--muted)">Nessun dato disponibile</div>';
    return;
  }
  const st = root._lc || (root._lc = { mode: 'count', off: new Set(), table: false });
  // Si disegna alla larghezza reale del contenitore (1 unità = 1 pixel): tratti, punti e testi restano
  // sottili e piccoli anche a tutto schermo, invece di ingrandirsi con la tela.
  const cs = getComputedStyle(root);
  const avail = root.clientWidth - parseFloat(cs.paddingLeft || '0') - parseFloat(cs.paddingRight || '0');
  const W = Math.max(320, Math.round(avail > 0 ? avail : 760));
  const H = Math.max(220, Math.min(400, Math.round(W * 0.28)));
  const L = 38, R = 18, T = 14, B = 26, PW = W - L - R, PH = H - T - B;
  root._lcModel = model; root._lcW = W;
  if (!root._lcRO && typeof ResizeObserver !== 'undefined') {
    let timer = null;
    root._lcRO = new ResizeObserver(() => {
      clearTimeout(timer);
      timer = setTimeout(() => {
        const c = getComputedStyle(root);
        const w = root.clientWidth - parseFloat(c.paddingLeft || '0') - parseFloat(c.paddingRight || '0');
        if (w > 0 && Math.abs(Math.round(w) - root._lcW) > 8 && root._lcModel) renderLineChart(elId, root._lcModel);
      }, 120);
    });
    root._lcRO.observe(root);
  }
  const n = days.length;
  const pct = st.mode === 'pct';
  const shown = model.series.filter(s => !(pct && s.key === model.base));
  const visible = shown.filter(s => !st.off.has(s.key));
  const val = (d, k) => pct ? (d[model.base] > 0 ? d[k] / d[model.base] * 100 : 0) : (d[k] || 0);
  const fmt = v => pct ? (Math.round(v * 10) / 10).toLocaleString('it-IT') + '%' : String(Math.round(v));
  const dm = d => d.date.slice(8, 10) + '/' + d.date.slice(5, 7);

  let max = 0;
  visible.forEach(s => days.forEach(d => { max = Math.max(max, val(d, s.key)); }));
  let step = 1;
  if (max > 0) {
    const rough = max / 4, mag = Math.pow(10, Math.floor(Math.log10(rough))), norm = rough / mag;
    step = (norm <= 1 ? 1 : norm <= 2 ? 2 : norm <= 5 ? 5 : 10) * mag;
    if (step < 1) step = 1;
  }
  const top = max > 0 ? step * Math.ceil(max / step) : step * 4;
  const x = i => L + (n > 1 ? i / (n - 1) * PW : PW / 2);
  const y = v => T + PH - v / top * PH;

  let grid = '';
  for (let v = 0; v <= top + 1e-9; v += step) {
    grid += `<line class="lc-grid" x1="${L}" x2="${W - R}" y1="${y(v).toFixed(1)}" y2="${y(v).toFixed(1)}"/>`
          + `<text class="lc-tick" x="${L - 6}" y="${(y(v) + 3.5).toFixed(1)}" text-anchor="end">${esc(fmt(v))}</text>`;
  }
  // una data ogni ~70 px, su multipli comodi di giorni
  const lblEvery = [1, 2, 5, 7, 10].find(k => (PW / n) * k >= 70) || 10;
  let xl = '';
  for (let i = 0; i < n; i++) {
    if ((n - 1 - i) % lblEvery === 0) xl += `<text class="lc-tick" x="${x(i).toFixed(1)}" y="${H - 8}" text-anchor="middle">${esc(dm(days[i]))}</text>`;
  }
  const lines = visible.map(s => {
    const d = smoothLinePath(days.map((dd, i) => [x(i), y(val(dd, s.key))]));
    const last = n - 1;
    return `<path class="lc-line" d="${d}" style="stroke:${s.color}"/>`
         + `<circle class="lc-end" cx="${x(last).toFixed(1)}" cy="${y(val(days[last], s.key)).toFixed(1)}" r="4" style="fill:${s.color}"/>`;
  }).join('');
  const hoverDots = visible.map(s => `<circle class="lc-dot" data-k="${esc(s.key)}" r="3" style="fill:${s.color}" visibility="hidden"/>`).join('');

  const legend = shown.map(s => `<button type="button" class="lc-key" data-k="${esc(s.key)}" aria-pressed="${st.off.has(s.key) ? 'false' : 'true'}">`
    + `<span class="lc-sw" style="background:${s.color}"></span>${esc(s.label)}</button>`).join('');
  const modes = `<div class="lc-modes" role="group" aria-label="Unità">`
    + `<button type="button" class="lc-mode" data-mode="count" aria-pressed="${pct ? 'false' : 'true'}">Numeri</button>`
    + `<button type="button" class="lc-mode" data-mode="pct" aria-pressed="${pct ? 'true' : 'false'}">% dei ricevuti</button>`
    + `<button type="button" class="lc-mode" data-table="1" aria-pressed="${st.table ? 'true' : 'false'}">Tabella</button></div>`;

  root.innerHTML = `<div class="lc"><div class="lc-bar"><div class="lc-legend">${legend}</div>${modes}</div>`
    + `<div class="lc-wrap"${st.table ? ' hidden' : ''}><svg class="lc-svg" viewBox="0 0 ${W} ${H}" tabindex="0" role="img" aria-label="Andamento giornaliero degli ultimi 30 giorni">`
    + `${grid}${xl}<line class="lc-axis" x1="${L}" x2="${W - R}" y1="${y(0).toFixed(1)}" y2="${y(0).toFixed(1)}"/>${lines}`
    + `<line class="lc-cross" y1="${T}" y2="${y(0).toFixed(1)}" visibility="hidden"/>${hoverDots}</svg><div class="lc-tip" hidden></div></div>`
    + `<div class="lc-table-wrap"${st.table ? '' : ' hidden'}></div></div>`;

  // Vista a tabella (tutti i valori raggiungibili senza passare dal mouse)
  const tw = root.querySelector('.lc-table-wrap');
  if (st.table) {
    const tbl = document.createElement('table');
    tbl.className = 'lc-table';
    const hr = tbl.createTHead().insertRow();
    ['Giorno'].concat(model.series.map(s => s.label)).forEach(t => { const th = document.createElement('th'); th.textContent = t; hr.appendChild(th); });
    const tb = tbl.createTBody();
    days.slice().reverse().forEach(d => {
      const r = tb.insertRow();
      r.insertCell().textContent = dm(d);
      model.series.forEach(s => { r.insertCell().textContent = String(d[s.key] || 0); });
    });
    tw.appendChild(tbl);
  }

  // Lettura per giorno: crosshair + una tooltip con tutte le serie visibili
  const svg = root.querySelector('.lc-svg'), cross = root.querySelector('.lc-cross'), tip = root.querySelector('.lc-tip');
  const wrap = root.querySelector('.lc-wrap');
  const dots = {};
  root.querySelectorAll('.lc-dot').forEach(c => { dots[c.dataset.k] = c; });
  const showAt = i => {
    i = Math.max(0, Math.min(n - 1, i));
    const d = days[i];
    cross.setAttribute('x1', x(i).toFixed(1)); cross.setAttribute('x2', x(i).toFixed(1)); cross.setAttribute('visibility', 'visible');
    visible.forEach(s => {
      const c = dots[s.key]; if (!c) return;
      c.setAttribute('cx', x(i).toFixed(1)); c.setAttribute('cy', y(val(d, s.key)).toFixed(1)); c.setAttribute('visibility', 'visible');
    });
    tip.textContent = '';
    const head = document.createElement('div'); head.className = 'lc-tip-day'; head.textContent = dm(d);
    tip.appendChild(head);
    visible.forEach(s => {
      const row = document.createElement('div'); row.className = 'lc-tip-row';
      const key = document.createElement('span'); key.className = 'lc-tip-key'; key.style.background = s.color;
      const v = document.createElement('strong'); v.textContent = pct ? fmt(val(d, s.key)) : String(d[s.key] || 0);
      const name = document.createElement('span'); name.className = 'lc-tip-name'; name.textContent = s.label;
      row.appendChild(key); row.appendChild(v); row.appendChild(name); tip.appendChild(row);
    });
    tip.hidden = false;
    const frac = (x(i) / W);
    tip.style.left = frac > 0.6 ? 'auto' : (frac * 100) + '%';
    tip.style.right = frac > 0.6 ? ((1 - frac) * 100) + '%' : 'auto';
    tip.style.marginLeft = frac > 0.6 ? '0' : '12px';
    tip.style.marginRight = frac > 0.6 ? '12px' : '0';
  };
  const hide = () => {
    cross.setAttribute('visibility', 'hidden'); tip.hidden = true;
    Object.values(dots).forEach(c => c.setAttribute('visibility', 'hidden'));
  };
  const atPointer = e => {
    const r = svg.getBoundingClientRect();
    const px = (e.clientX - r.left) / r.width * W;
    showAt(Math.round((px - L) / PW * (n - 1)));
  };
  svg.addEventListener('pointermove', atPointer);
  svg.addEventListener('pointerleave', hide);
  svg.addEventListener('blur', hide);
  let kb = n - 1;
  svg.addEventListener('focus', () => showAt(kb));
  svg.addEventListener('keydown', e => {
    if (e.key === 'ArrowLeft')  { kb = Math.max(0, kb - 1); showAt(kb); e.preventDefault(); }
    if (e.key === 'ArrowRight') { kb = Math.min(n - 1, kb + 1); showAt(kb); e.preventDefault(); }
  });

  // Legenda e unità
  root.querySelectorAll('.lc-key').forEach(b => b.addEventListener('click', () => {
    const k = b.dataset.k;
    if (st.off.has(k)) st.off.delete(k);
    else if (visible.length > 1) st.off.add(k);   // almeno una linea resta accesa
    renderLineChart(elId, model);
  }));
  root.querySelectorAll('.lc-mode').forEach(b => b.addEventListener('click', () => {
    if (b.dataset.table) st.table = !st.table; else st.mode = b.dataset.mode;
    renderLineChart(elId, model);
  }));
}

// ── AI signal chips ───────────────────────────────────────────────
// Rendering compatto dei flag AI (fact-check / whataboutism) come chip
// indipendenti dalla decisione finale: utile per vedere COSA aveva segnalato
// l'AI anche dopo una decisione umana che ha sovrascritto la pipeline.
function aiSignalChips(c) {
  const out = [];
  if (c.ai_fact_check_suggested) {
    const pct = c.ai_fact_check_confidence ? ' ' + Math.round(c.ai_fact_check_confidence * 100) + '%' : '';
    out.push(`<span class="chip" style="background:rgba(79,142,247,.14);color:var(--accent);border:1px solid rgba(79,142,247,.25)" title="L'AI ha segnalato un'affermazione fattuale da verificare">🔍 Fact-check${pct}</span>`);
  }
  if (c.ai_whataboutism_suggested) {
    const pct = c.ai_whataboutism_confidence ? ' ' + Math.round(c.ai_whataboutism_confidence * 100) + '%' : '';
    out.push(`<span class="chip" style="background:rgba(168,85,247,.14);color:#a855f7;border:1px solid rgba(168,85,247,.25)" title="L'AI ha rilevato una deflessione retorica">↩️ Whataboutism${pct}</span>`);
  }
  return out.join(' ');
}

// ── Modals ────────────────────────────────────────────────────────
function openModal(id) { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }

// ── Menù "⋯" per riga ──────────────────────────────────────────────
// openRowMenu(bottone, [{ label, icon?, href?, onClick?, tone?: 'warn'|'ok' }]).
// Disegnato in <body> con position:fixed (non viene tagliato dai pannelli); su schermi stretti
// diventa una scheda dal basso. Esc / clic fuori / scroll lo chiudono; frecce per muoversi.
const MENU_ICONS = {
  dots:  '<svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="19" cy="12" r="1.7"/></svg>',
  link:  '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>',
  hide:  '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>',
  check: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>',
};
let rowMenu = null;

function closeRowMenu(returnFocus = true) {
  if (!rowMenu) return;
  const { el, backdrop, anchor, cleanup } = rowMenu;
  rowMenu = null;
  cleanup();
  el.remove();
  if (backdrop) backdrop.remove();
  anchor.setAttribute('aria-expanded', 'false');
  if (returnFocus) anchor.focus();
}

function rowMenuButton(onclick) {
  return `<button type="button" class="row-menu-btn" aria-haspopup="menu" aria-expanded="false" aria-label="Altre azioni" title="Altre azioni" onclick="${onclick}">${MENU_ICONS.dots}</button>`;
}

function openRowMenu(anchor, items) {
  const wasOpenOnThis = rowMenu && rowMenu.anchor === anchor;
  closeRowMenu(false);
  if (wasOpenOnThis || !items.length) return;      // secondo clic sul ⋯ = chiude

  const sheet = window.matchMedia('(max-width: 640px)').matches;
  const el = document.createElement('div');
  el.className = 'row-menu' + (sheet ? ' sheet' : '');
  el.setAttribute('role', 'menu');

  const nodes = items.map(it => {
    const n = document.createElement(it.href ? 'a' : 'button');
    if (it.href) { n.href = it.href; n.target = '_blank'; n.rel = 'noopener'; } else { n.type = 'button'; }
    n.className = 'row-menu-item' + (it.tone ? ' ' + it.tone : '');
    n.setAttribute('role', 'menuitem');
    n.tabIndex = -1;
    n.innerHTML = (it.icon || '') + '<span></span>';
    n.lastChild.textContent = it.label;
    n.addEventListener('click', () => {
      closeRowMenu(false);
      if (it.onClick) it.onClick();
    });
    el.appendChild(n);
    return n;
  });

  let backdrop = null;
  if (sheet) {
    backdrop = document.createElement('div');
    backdrop.className = 'row-menu-backdrop';
    backdrop.addEventListener('mousedown', () => closeRowMenu());
    backdrop.addEventListener('touchstart', () => closeRowMenu(), { passive: true });
    document.body.appendChild(backdrop);
  }
  document.body.appendChild(el);

  if (!sheet) {                                    // sotto il pulsante, allineato a destra; se non c'è spazio, sopra
    const r = anchor.getBoundingClientRect();
    const w = el.offsetWidth, h = el.offsetHeight;
    let top = r.bottom + 6;
    if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 6);
    el.style.top  = top + 'px';
    el.style.left = Math.min(Math.max(8, r.right - w), window.innerWidth - w - 8) + 'px';
  }

  const onKey = (e) => {
    const i = nodes.indexOf(document.activeElement);
    if (e.key === 'Escape') { e.preventDefault(); closeRowMenu(); }
    else if (e.key === 'Tab') { closeRowMenu(false); }
    else if (e.key === 'ArrowDown') { e.preventDefault(); nodes[(i + 1) % nodes.length].focus(); }
    else if (e.key === 'ArrowUp')   { e.preventDefault(); nodes[(i - 1 + nodes.length) % nodes.length].focus(); }
    else if (e.key === 'Home')      { e.preventDefault(); nodes[0].focus(); }
    else if (e.key === 'End')       { e.preventDefault(); nodes[nodes.length - 1].focus(); }
  };
  const onDown   = (e) => { if (!el.contains(e.target) && !anchor.contains(e.target)) closeRowMenu(false); };
  const onScroll = (e) => { if (!el.contains(e.target)) closeRowMenu(false); };
  const onResize = () => closeRowMenu(false);
  document.addEventListener('keydown', onKey, true);
  document.addEventListener('mousedown', onDown, true);
  window.addEventListener('scroll', onScroll, true);
  window.addEventListener('resize', onResize);

  anchor.setAttribute('aria-expanded', 'true');
  rowMenu = { el, backdrop, anchor, cleanup: () => {
    document.removeEventListener('keydown', onKey, true);
    document.removeEventListener('mousedown', onDown, true);
    window.removeEventListener('scroll', onScroll, true);
    window.removeEventListener('resize', onResize);
  } };
  nodes[0].focus();
}

// Modale di conferma: sostituisce window.confirm. Uso: if (!(await confirmDialog({...}))) return;
// Esc / clic fuori / Annulla → false. Per le azioni "danger" il focus parte su Annulla.
// Conferma semplice: true/false.
async function confirmDialog(opts = {}) {
  return (await confirmDialogEx(opts)).ok;
}

// Conferma con campo nota opzionale (`noteLabel`): restituisce { ok, note }.
// Se la nota è scritta deve avere almeno `noteMin` caratteri, altrimenti il dialogo resta aperto.
function confirmDialogEx({ title = 'Confermi?', message = '', confirmLabel = 'Conferma', cancelLabel = 'Annulla', danger = false, noteLabel = '', noteMin = 15 } = {}) {
  return new Promise(resolve => {
    const overlay = document.createElement('div');
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:700;display:flex;align-items:center;justify-content:center;padding:16px';

    const box = document.createElement('div');
    box.style.cssText = 'background:var(--bg-card);border-radius:var(--radius-lg);padding:26px 30px;width:440px;max-width:100%;box-shadow:0 8px 32px rgba(0,0,0,.25)';

    const h = document.createElement('div');
    h.style.cssText = 'font-size:15px;font-weight:600;margin-bottom:8px';
    h.textContent = title;

    const p = document.createElement('div');
    p.style.cssText = 'font-size:13px;color:var(--muted);line-height:1.6;white-space:pre-line';
    p.textContent = message;

    let noteEl = null, noteErr = null;
    const noteWrap = document.createElement('div');
    if (noteLabel) {
      noteWrap.style.cssText = 'margin-top:14px';
      const lbl = document.createElement('div');
      lbl.style.cssText = 'font-size:11px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.06em;margin-bottom:6px';
      lbl.textContent = noteLabel;
      noteEl = document.createElement('textarea');
      noteEl.className = 'form-textarea';
      noteEl.rows = 3;
      noteEl.style.cssText = 'width:100%;box-sizing:border-box;min-height:72px';
      noteEl.placeholder = `Almeno ${noteMin} caratteri…`;
      noteErr = document.createElement('div');
      noteErr.style.cssText = 'display:none;font-size:11.5px;color:var(--danger);margin-top:4px';
      noteErr.textContent = `La nota deve avere almeno ${noteMin} caratteri (oppure lasciala vuota).`;
      noteWrap.append(lbl, noteEl, noteErr);
    }

    const row = document.createElement('div');
    row.style.cssText = 'display:flex;gap:10px;justify-content:flex-end;margin-top:22px';

    const cancel = document.createElement('button');
    cancel.type = 'button'; cancel.className = 'btn-secondary'; cancel.textContent = cancelLabel;

    const ok = document.createElement('button');
    ok.type = 'button'; ok.className = 'btn-primary'; ok.textContent = confirmLabel;
    if (danger) ok.style.cssText = 'background:var(--danger);border-color:var(--danger);color:#fff';

    row.append(cancel, ok);
    box.append(h, p, noteWrap, row);
    overlay.append(box);

    const done = (value) => {
      document.removeEventListener('keydown', onKey, true);
      const note = noteEl ? noteEl.value.trim() : '';
      overlay.remove();
      resolve({ ok: value, note: value ? note : '' });
    };
    const onKey = (e) => {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); done(false); }
      else if (e.key === 'Tab' && !noteEl) {            // focus intrappolato tra i due pulsanti
        e.preventDefault();
        (document.activeElement === ok ? cancel : ok).focus();
      }
    };
    cancel.addEventListener('click', () => done(false));
    ok.addEventListener('click', () => {
      if (noteEl) {
        const n = noteEl.value.trim();
        if (n !== '' && n.length < noteMin) { noteErr.style.display = 'block'; noteEl.focus(); return; }
      }
      done(true);
    });
    overlay.addEventListener('mousedown', (e) => { if (e.target === overlay && !(noteEl && noteEl.value.trim())) done(false); });
    document.addEventListener('keydown', onKey, true);

    document.body.appendChild(overlay);
    (noteEl ? noteEl : (danger ? cancel : ok)).focus();
  });
}