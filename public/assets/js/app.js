// ── Mobile sidebar ────────────────────────────────────────────────
function toggleMobileSidebar() {
  const isOpen = document.getElementById('sidebar').classList.toggle('open');
  document.getElementById('sidebar-overlay').classList.toggle('open', isOpen);
  document.body.classList.toggle('sidebar-open', isOpen);
}
function closeMobileSidebar() {
  document.getElementById('sidebar').classList.remove('open');
  document.getElementById('sidebar-overlay').classList.remove('open');
  document.body.classList.remove('sidebar-open');
}

// ── Navigation ────────────────────────────────────────────────────
document.querySelectorAll('.nav-item[data-screen]').forEach(item => {
  item.addEventListener('click', () => {
    if (window.innerWidth <= 640) closeMobileSidebar();
    document.querySelectorAll('.nav-item').forEach(i => i.classList.remove('active'));
    document.querySelectorAll('.screen').forEach(s => s.classList.remove('active'));
    item.classList.add('active');
    const sc = item.dataset.screen;
    document.getElementById('screen-' + sc).classList.add('active');
    const titles = {
      queue:              'Coda revisione',
      reportable:         '⚠️ Segnalazioni pericolose',
      stats:              'Statistiche',
      pages:              'Pagine Facebook',
      policy:             'Prompt AI',
      bans:               'Utenti bannati',
      'banned-comments':  'Commenti nascosti',
      'hidden-comments':  'Commenti nascosti',
      'approved-comments':'Commenti approvati',
      mentions:           'Menzioni',
      sandbox:            'Test della moderazione',
      settings:           'Impostazioni',
      appeals:            'Ricorsi',
      audit:              'Registro audit',
    };
    document.getElementById('topbar-title').textContent = titles[sc] || sc;
    if (sc === 'queue')             { loadQueue(); loadStats(); }
    if (sc === 'reportable' && canSeeReports()) { loadReportableQueue(); loadReportableArchive(); loadStats(); }
    if (sc === 'stats')             loadStatsScreen();
    if (sc === 'pages')             loadPages();
    if (sc === 'policy')            { loadPolicies(); loadActivePolicyPrompt(); loadPolicyStats(); }
    if (sc === 'bans')              { loadBans(); loadBanStats(); }
    if (sc === 'banned-comments')   loadHiddenComments();
    if (sc === 'hidden-comments')   loadHiddenComments();
    if (sc === 'approved-comments') loadApprovedComments();
    if (sc === 'mentions')          loadMentions();
    if (sc === 'sandbox')           initSandbox();
    if (sc === 'settings')          loadSettings();
    if (sc === 'appeals')           loadAppeals();
    if (sc === 'audit')             loadAudit();
  });
});

// ── Segnalazioni: riservate a supervisor e admin (il server risponde 403 agli altri) ──
function canSeeReports() {
  return ['admin', 'supervisor'].includes(currentUserRole);
}

function applyReportAccess() {
  const allowed = canSeeReports();
  document.getElementById('reportable-denied').hidden = allowed;
  document.getElementById('sc-reportable').hidden = !allowed;
  if (allowed) {
    // Aperta da una notifica prima di conoscere il ruolo: le liste vanno caricate ora.
    if (document.getElementById('screen-reportable').classList.contains('active')) {
      loadReportableQueue(); loadReportableArchive();
    }
    return;
  }
  document.getElementById('reportable-upgrade-wall').style.display = 'none';
  document.getElementById('reportable-content').style.display = 'none';
}

// ── Init ──────────────────────────────────────────────────────────
async function initApp() {
  try {
    const me = await api('/me');
    currentPasswordRequired = !!(me.has_password && !me.must_change_password);
    if (me.password_change_required) {
      document.getElementById('forced-pwd-screen').style.display = 'flex';
      return;
    }
    currentUserRole = me.role || 'moderator';
    currentUserId   = Number(me.id) || 0;
    const initials = (me.name || '?').split(' ').map(w => w[0]).join('').slice(0, 2).toUpperCase();
    document.getElementById('user-avatar').textContent = initials;
    document.getElementById('user-name').textContent   = me.name || me.email;
    document.getElementById('user-role').textContent   = {
      admin:      'Admin',
      supervisor: 'Supervisore',
      moderator:  'Moderatore',
    }[currentUserRole] ?? 'Moderatore';
    const versionEl = document.getElementById('app-version');
    if (versionEl && me.app_version) versionEl.textContent = 'v' + me.app_version;

    if (currentUserRole === 'admin') {
      document.getElementById('nav-settings').style.display = 'flex';
      document.getElementById('nav-audit').style.display    = 'flex';
      document.getElementById('nav-sandbox').style.display  = 'flex';
      const menuUsers = document.getElementById('menu-manage-users');
      if (menuUsers) menuUsers.style.display = 'flex';
      const dp = document.getElementById('dev-mode-panel');
      if (dp) dp.style.display = 'block';
      const rp = document.getElementById('reply-settings-panel');
      if (rp) rp.style.display = 'block';
    }


    if (me.has_password) {
      const el = document.getElementById('pwd-has-password');
      if (el) el.style.display = 'block';
    }

    // Apply dev mode badge + Pro screen gates
    try {
      const s = await api('/settings');
      if (s.dev_mode) applyDevModeBadge(true);

      // Gate Pro screens (Statistiche + Segnalazioni) per feature specifica,
      // valido per TUTTI i ruoli — il backend ora restituisce 403 se l'utente
      // accede via API senza licenza, quindi nascondiamo coerentemente la UI.
      const features      = s.license?.features ?? [];
      const hasReportable = features.includes('reportable_queue');
      const hasStats      = features.includes('advanced_stats');
      const hasAudit      = features.includes('advanced_audit') || hasStats;   // come LicenseService::canViewAudit()
      const statsWall     = document.getElementById('stats-upgrade-wall');
      const statsContent  = document.getElementById('stats-content');
      const repWall       = document.getElementById('reportable-upgrade-wall');
      const repContent    = document.getElementById('reportable-content');
      const statsBadge    = document.getElementById('nav-stats-pro-badge');
      const repBadge      = document.getElementById('nav-reportable-pro-badge');
      if (statsWall)    statsWall.style.display    = hasStats      ? 'none'  : 'block';
      if (statsContent) statsContent.style.display = hasStats      ? 'block' : 'none';
      if (repWall)      repWall.style.display      = hasReportable ? 'none'  : 'block';
      if (repContent)   repContent.style.display   = hasReportable ? 'block' : 'none';
      if (statsBadge)   statsBadge.style.display   = hasStats      ? 'none'  : 'inline-block';
      const auditBadge = document.getElementById('nav-audit-pro-badge');
      if (auditBadge)   auditBadge.style.display   = hasAudit      ? 'none'  : 'inline-block';
      if (repBadge)     repBadge.style.display     = hasReportable ? 'none'  : 'inline-block';
      // Menzioni: Enterprise (come LicenseService::canViewMentions())
      const hasMentions = features.includes('mentions') || features.includes('prompt_stats');
      const menBadge = document.getElementById('nav-mentions-pro-badge');
      if (menBadge) menBadge.style.display = hasMentions ? 'none' : 'inline-block';
      // Test della moderazione: Enterprise (come LicenseService::canUseSandbox())
      const hasSandbox = features.includes('sandbox') || features.includes('prompt_stats');
      const sbBadge = document.getElementById('nav-sandbox-pro-badge');
      if (sbBadge) sbBadge.style.display = hasSandbox ? 'none' : 'inline-block';
      setSandboxLicensed(hasSandbox);
    } catch(e) {}
    applyReportAccess();   // dopo il blocco licenza, che altrimenti riaprirebbe la schermata

  } catch (e) {}

  populateCategorySelects();
  loadQueue();
  loadStats();
  setInterval(() => {
    // I contatori (badge Ricorsi / Segnalazioni) si aggiornano da qualunque schermata.
    loadStats();
    if (document.getElementById('screen-queue').classList.contains('active')) loadQueue();
  }, 30000);
}

// ── Manage users modal ────────────────────────────────────────────
function openManageUsers() {
  document.getElementById('user-dropdown').classList.remove('open');
  loadLocalUsers();
  openModal('modal-manage-users');
}

// ── Boot ──────────────────────────────────────────────────────────
checkToken();