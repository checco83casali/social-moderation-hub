<?php
// public/registro.php
// Registro delle Attività di Trattamento — art. 30 Reg. UE 2016/679 (GDPR)
// Generato automaticamente dal sistema. Non modificare manualmente.
// Chiamato da ModerationController::registroTrattamenti() con extract($vars).

// $retentionDays = 0 → anonimizzazione generale non configurata (vedi
// RetentionService::purge()). $violationRetentionDays è già risolto dal
// controller (eredita $retentionDays se non impostato esplicitamente).
$retentionEnabled = ((int) $retentionDays) > 0;
$violationRetentionEnabled = ((int) $violationRetentionDays) > 0;
$violationRetentionDiffers = $violationRetentionEnabled && ((int) $violationRetentionDays !== (int) $retentionDays);
?><!DOCTYPE html>
<html lang="it">
<head>
<meta name="robots" content="noindex, nofollow, noarchive">
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Registro dei Trattamenti – <?= htmlspecialchars($orgName, ENT_QUOTES) ?></title>
  <link rel="stylesheet" href="<?= htmlspecialchars($appUrl, ENT_QUOTES) ?>/assets/css/gdpr-registro.css?v=<?= (int) (@filemtime(__DIR__ . '/assets/css/gdpr-registro.css') ?: 0) ?>">
</head>
<body>
<div class="page">

  <!-- ── Intestazione documento ── -->
  <div class="doc-header">
    <div class="doc-title">Registro delle Attività di Trattamento</div>
    <div class="doc-sub">ai sensi dell'art. 30 del Regolamento (UE) 2016/679 (GDPR)</div>
    <div class="doc-meta">
      <span><strong>Titolare:</strong> <?= htmlspecialchars($orgName, ENT_QUOTES) ?></span>
      <span><strong>Data generazione:</strong> <?= $today ?></span>
      <span><strong>Sistema:</strong> Social Moderation Hub</span>
      <span><strong>Policy attiva:</strong> <?= htmlspecialchars($policyName, ENT_QUOTES) ?></span>
    </div>
  </div>

  <!-- ── 1. Titolare del trattamento ── -->
  <h2>1. Titolare del trattamento</h2>
  <div class="titolare">
    <p><strong>Denominazione:</strong> <?= htmlspecialchars($orgName, ENT_QUOTES) ?></p>
    <p><strong>Sede legale:</strong> <?= htmlspecialchars($orgAddress, ENT_QUOTES) ?></p>
    <p><strong>Contatto DPO/Privacy:</strong> <?= htmlspecialchars($orgEmail, ENT_QUOTES) ?></p>
    <p><strong>Installazione:</strong> <?= htmlspecialchars($appUrl, ENT_QUOTES) ?></p>
  </div>

  <!-- ── 2. Contesto quantitativo ── -->
  <h2>2. Contesto quantitativo al <?= $today ?></h2>
  <div class="stats">
    <div class="stat"><div class="stat-n"><?= number_format($totComments) ?></div><div class="stat-l">Commenti</div></div>
    <div class="stat"><div class="stat-n"><?= number_format($totUsers) ?></div><div class="stat-l">Utenti social</div></div>
    <div class="stat"><div class="stat-n"><?= number_format($totBans) ?></div><div class="stat-l">Ban attivi</div></div>
    <div class="stat"><div class="stat-n"><?= number_format($totPages) ?></div><div class="stat-l">Pagine FB</div></div>
    <div class="stat"><div class="stat-n"><?= number_format($totAdmins) ?></div><div class="stat-l">Amministratori</div></div>
  </div>

  <!-- ── 3. Attività di trattamento ── -->
  <h2>3. Attività di trattamento</h2>

  <!-- T1 -->
  <div class="trattamento">
    <div class="t-head">
      <span class="t-num">Trattamento 1</span>
      <span class="t-name">Moderazione automatizzata e ibrida dei commenti Facebook</span>
    </div>
    <div class="t-body">
      <div class="t-cell">
        <div class="t-label">Finalità</div>
        <div class="t-val">Prevenire la pubblicazione di contenuti illeciti, offensivi, spam, scam e truffe finanziarie sulle Pagine Facebook gestite dal titolare.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Base giuridica</div>
        <div class="t-val">Art. 6.1.f GDPR — Legittimo interesse del titolare e degli utenti della Pagina. LIA disponibile su richiesta.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di interessati</div>
        <div class="t-val">Utenti Facebook che pubblicano commenti sulle Pagine gestite.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di dati</div>
        <div class="t-val">
          <ul>
            <li>Testo del commento</li>
            <li>Pseudonimo interno (HMAC-SHA256 dell'ID Facebook)</li>
            <li>Segnali di rischio aggregati (fascia età account, fascia follower, stato verifica)</li>
            <li>Numero di violazioni pregresse, stato ban</li>
          </ul>
        </div>
      </div>
      <div class="t-cell">
        <div class="t-label">Decisioni automatizzate (art. 22)</div>
        <div class="t-val">Sì. Pipeline a 3 livelli: Haiku → Sonnet → Umano. Ogni decisione contestabile via procedura di appello. Revisione umana in modalità <em>blind</em>: il moderatore vede solo uno pseudonimo interno, mai il nome reale Facebook.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Conservazione</div>
        <div class="t-val">Contenuto commenti e log di moderazione: <?php if ($retentionEnabled || $violationRetentionEnabled): ?>commenti approvati <?= $retentionEnabled ? (int) $retentionDays . ' giorni' : 'senza scadenza' ?>; nascosti, rimossi o in revisione <?= $violationRetentionEnabled ? (int) $violationRetentionDays . ' giorni' : 'senza scadenza' ?>; segnalazioni <?= $reportableRetentionDays > 0 ? (int) $reportableRetentionDays . ' giorni' : 'senza scadenza' ?><?php else: ?>anonimizzazione automatica non attualmente configurata<?php endif; ?>, poi anonimizzazione. Dati identificativi dell'utente: vedi Trattamento 2. Segnalazioni di possibili reati: <?php if ($reportableRetentionDays > 0): ?><?= (int) $reportableRetentionDays ?> giorni dall'ultima decisione<?php else: ?>senza scadenza automatica configurata<?php endif; ?>; escluse dalla cancellazione su richiesta (art. 17.3.b ed e).</div>
      </div>
      <div class="t-cell t-full">
        <div class="t-label">Destinatari / Responsabili</div>
        <div class="t-val">Anthropic PBC (AI, DPA + SCC); Meta Platforms Ireland (Graph API, SCC); moderatori umani interni.</div>
      </div>
    </div>
  </div>

  <!-- T2 -->
  <div class="trattamento">
    <div class="t-head">
      <span class="t-num">Trattamento 2</span>
      <span class="t-name">Gestione ban e storico violazioni (prevenzione recidiva)</span>
    </div>
    <div class="t-body">
      <div class="t-cell">
        <div class="t-label">Finalità</div>
        <div class="t-val">Prevenire comportamenti abusivi reiterati da parte dello stesso utente attraverso un sistema progressivo di sanzioni.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Base giuridica</div>
        <div class="t-val">Art. 6.1.f GDPR — Legittimo interesse. Proporzionato; <?php if ($violationRetentionEnabled): ?>i dati identificativi collegati al ban vengono anonimizzati automaticamente <?= $violationRetentionDays ?> giorni dopo l'ultima violazione.<?php else: ?>l'anonimizzazione automatica dei dati identificativi collegati al ban non è attualmente configurata.<?php endif; ?></div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di interessati</div>
        <div class="t-val">Utenti Facebook con violazioni accertate delle linee guida della Pagina.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di dati</div>
        <div class="t-val">
          <ul>
            <li>ID Facebook (piattaforma, non trasmesso a terzi)</li>
            <li>Contatore violazioni</li>
            <li>Tipo e durata del ban</li>
            <li>Categorie di violazione (JSON)</li>
            <li>Riferimento al log di moderazione che ha causato il ban</li>
          </ul>
        </div>
      </div>
      <div class="t-cell">
        <div class="t-label">Decisioni automatizzate</div>
        <div class="t-val">Parziale. Il ban temporaneo automatico scatta al superamento della soglia di recidiva configurata. Non esiste un ban permanente: ogni ban ha una scadenza, può essere revocato dai moderatori e contestato dall'interessato.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Conservazione</div>
        <div class="t-val"><?php if ($violationRetentionEnabled): ?><?= $violationRetentionDays ?> giorni dall'ultima violazione, poi anonimizzazione dei dati identificativi (finestra dedicata<?= $violationRetentionDiffers ? ', indipendente da quella generale' : ', eredita quella generale non essendo stata impostata separatamente' ?>). Il conteggio delle violazioni resta comunque statistico e non identificativo.<?php else: ?>Anonimizzazione automatica non configurata.<?php endif; ?> Il ban può essere revocato anticipatamente da un amministratore su richiesta motivata.</div>
      </div>
      <div class="t-cell t-full">
        <div class="t-label">Destinatari</div>
        <div class="t-val">Solo moderatori e amministratori interni autorizzati. Nessuna comunicazione a terzi.</div>
      </div>
    </div>
  </div>

  <!-- T3 -->
  <div class="trattamento">
    <div class="t-head">
      <span class="t-num">Trattamento 3</span>
      <span class="t-name">Procedura di appello (contestazione della moderazione)</span>
    </div>
    <div class="t-body">
      <div class="t-cell">
        <div class="t-label">Finalità</div>
        <div class="t-val">Garantire all'interessato il diritto di contestare le decisioni automatizzate e richiedere revisione umana, come previsto dall'art. 22.3 GDPR.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Base giuridica</div>
        <div class="t-val">Art. 6.1.b GDPR — Misure precontrattuali su richiesta dell'interessato. Art. 22.3 — Obbligo di garantire la revisione umana.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di interessati</div>
        <div class="t-val">Utenti Facebook che contestano una decisione di moderazione ricevuta.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di dati</div>
        <div class="t-val">
          <ul>
            <li>Token di appello firmato (HMAC, scade 30 giorni)</li>
            <li>Testo dell'appello inviato dall'utente</li>
            <li>Decisione del moderatore umano e note</li>
          </ul>
        </div>
      </div>
      <div class="t-cell">
        <div class="t-label">Decisioni automatizzate</div>
        <div class="t-val">No. Ogni appello è gestito esclusivamente da un moderatore umano.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Conservazione</div>
        <div class="t-val">Token: 30 giorni. Testo appello e note del revisore, come il commento contestato: <?php if ($retentionEnabled || $violationRetentionEnabled): ?>commenti approvati <?= $retentionEnabled ? (int) $retentionDays . ' giorni' : 'senza scadenza' ?>; nascosti, rimossi o in revisione <?= $violationRetentionEnabled ? (int) $violationRetentionDays . ' giorni' : 'senza scadenza' ?>; segnalazioni <?= $reportableRetentionDays > 0 ? (int) $reportableRetentionDays . ' giorni' : 'senza scadenza' ?><?php else: ?>anonimizzazione automatica non attualmente configurata<?php endif; ?>.</div>
      </div>
      <div class="t-cell t-full">
        <div class="t-label">Destinatari</div>
        <div class="t-val">Solo moderatori e amministratori interni. Nessuna comunicazione a terzi.</div>
      </div>
    </div>
  </div>

  <!-- T4 -->
  <div class="trattamento">
    <div class="t-head">
      <span class="t-num">Trattamento 4</span>
      <span class="t-name">Accesso e autenticazione degli amministratori</span>
    </div>
    <div class="t-body">
      <div class="t-cell">
        <div class="t-label">Finalità</div>
        <div class="t-val">Consentire ai moderatori e amministratori autorizzati di accedere alla piattaforma di moderazione in modo sicuro e tracciabile.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Base giuridica</div>
        <div class="t-val">Art. 6.1.b GDPR — Esecuzione del contratto di lavoro/collaborazione con il personale autorizzato.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di interessati</div>
        <div class="t-val">Dipendenti, collaboratori o incaricati del titolare con ruolo di moderatore, supervisore o amministratore.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di dati</div>
        <div class="t-val">
          <ul>
            <li>Email aziendale</li>
            <li>Impronta della password o identificativo del provider di accesso esterno, se attivato</li>
            <li>JWT di sessione</li>
            <li>Data dell'ultimo accesso; IP per il limite ai tentativi e nei log tecnici; user-agent per le notifiche</li>
            <li>Decisioni di moderazione e note</li>
          </ul>
        </div>
      </div>
      <div class="t-cell">
        <div class="t-label">Decisioni automatizzate</div>
        <div class="t-val">No.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Conservazione</div>
        <div class="t-val">Tentativi di accesso: 15 minuti; log applicativi: 14 giorni; log del server web secondo l'hosting. Campi testuali del log di moderazione: <?php if ($retentionEnabled || $violationRetentionEnabled): ?>commenti approvati <?= $retentionEnabled ? (int) $retentionDays . ' giorni' : 'senza scadenza' ?>; nascosti, rimossi o in revisione <?= $violationRetentionEnabled ? (int) $violationRetentionDays . ' giorni' : 'senza scadenza' ?>; segnalazioni <?= $reportableRetentionDays > 0 ? (int) $reportableRetentionDays . ' giorni' : 'senza scadenza' ?><?php else: ?>anonimizzazione automatica non attualmente configurata<?php endif; ?>. Dati account: per la durata del rapporto + 6 mesi.</div>
      </div>
      <div class="t-cell t-full">
        <div class="t-label">Destinatari</div>
        <div class="t-val">Google, Meta o Microsoft come provider di accesso, solo se attivato. Nessun altro destinatario esterno.</div>
      </div>
    </div>
  </div>

  <!-- T5 -->
  <div class="trattamento">
    <div class="t-head">
      <span class="t-num">Trattamento 5</span>
      <span class="t-name">Miglioramento continuo del sistema (feedback umano)</span>
    </div>
    <div class="t-body">
      <div class="t-cell">
        <div class="t-label">Finalità</div>
        <div class="t-val">Migliorare l'accuratezza del sistema di moderazione AI analizzando le decisioni umane che correggono o confermano quelle automatiche.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Base giuridica</div>
        <div class="t-val">Art. 6.1.f GDPR — Legittimo interesse al miglioramento del servizio. I dati sono pseudonimizzati e mai condivisi con terzi per training.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Categorie di dati</div>
        <div class="t-val">Log di moderazione aggregati (decisione AI vs decisione umana, categorie, confidenza). Nessun dato identificativo dell'interessato.</div>
      </div>
      <div class="t-cell">
        <div class="t-label">Conservazione</div>
        <div class="t-val">Coerente con la conservazione del log di moderazione associato (<?php if ($retentionEnabled || $violationRetentionEnabled): ?>commenti approvati <?= $retentionEnabled ? (int) $retentionDays . ' giorni' : 'senza scadenza' ?>; nascosti, rimossi o in revisione <?= $violationRetentionEnabled ? (int) $violationRetentionDays . ' giorni' : 'senza scadenza' ?>; segnalazioni <?= $reportableRetentionDays > 0 ? (int) $reportableRetentionDays . ' giorni' : 'senza scadenza' ?><?php else: ?>anonimizzazione automatica non attualmente configurata<?php endif; ?>).</div>
      </div>
      <div class="t-cell t-full">
        <div class="t-label">Destinatari</div>
        <div class="t-val">Solo uso interno. I dati non vengono trasmessi ad Anthropic o ad altri terzi per finalità di addestramento dei modelli AI.</div>
      </div>
    </div>
  </div>

  <!-- ── 4. Responsabili esterni (sub-processor) ── -->
  <h2>4. Responsabili del trattamento esterni (art. 28 GDPR)</h2>
  <table>
    <thead>
      <tr>
        <th>Soggetto</th>
        <th>Ruolo</th>
        <th>Paese</th>
        <th>Garanzie trasferimento</th>
        <th>Trattamenti coinvolti</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td><strong>Anthropic PBC</strong><br>340 Pine St, Suite 323, San Francisco CA 94104</td>
        <td>Responsabile del trattamento (Data Processor)</td>
        <td>USA</td>
        <td>DPA + Clausole Contrattuali Standard (SCC) — Decisione UE 2021/914. I dati API non sono usati per training.</td>
        <td>T1 (analisi AI commenti)</td>
      </tr>
      <tr>
        <td><strong>Meta Platforms Ireland Ltd.</strong><br>4 Grand Canal Square, Dublino</td>
        <td>Titolare autonomo per la piattaforma Facebook; fornitore API per la Pagina</td>
        <td>UE / USA</td>
        <td>SCC; EU-US Data Privacy Framework; DPA Meta per Business</td>
        <td>T1, T2, T3 (accesso Pagina e commenti)</td>
      </tr>
      <tr>
        <td><strong>Provider di accesso esterno</strong><br>(Google, Meta o Microsoft, solo se attivato)</td>
        <td>Responsabile del trattamento (Identity Provider)</td>
        <td>UE / USA</td>
        <td>SCC e condizioni sul trattamento dei dati del provider</td>
        <td>T4 (autenticazione SSO amministratori)</td>
      </tr>
      <tr>
        <td><strong>Hosting provider</strong><br>(da indicare)</td>
        <td>Responsabile del trattamento (infrastruttura)</td>
        <td>Da verificare</td>
        <td>Contratto di hosting con clausole DPA — verificare con il provider specifico</td>
        <td>Tutti</td>
      </tr>
    </tbody>
  </table>

  <!-- ── 5. Misure di sicurezza ── -->
  <h2>5. Misure di sicurezza (art. 32 GDPR)</h2>
  <div class="sicurezza">
    <div class="sic-item"><strong>Cifratura in transito</strong>TLS 1.2+ su tutte le comunicazioni API (Anthropic, Meta e provider di accesso).</div>
    <div class="sic-item"><strong>Pseudonimizzazione</strong>ID Facebook sostituito con hash HMAC-SHA256 prima di qualsiasi trasmissione all'AI.</div>
    <div class="sic-item"><strong>Autenticazione</strong>Password conservate come impronta o accesso esterno facoltativo; limite ai tentativi; token di sessione firmato. Nessun secondo fattore imposto dall'applicazione.</div>
    <div class="sic-item"><strong>Controllo accessi</strong>Principio del minimo privilegio: ruoli admin / moderator / supervisor con permessi differenziati.</div>
    <div class="sic-item"><strong>Audit log</strong>Ogni decisione di moderazione è registrata con timestamp, utente e modello AI utilizzato.</div>
    <div class="sic-item"><strong>Conservazione limitata</strong>Eliminazione automatica programmata per ogni categoria di dati secondo i periodi definiti.</div>
    <div class="sic-item"><strong>Dev mode</strong>Modalità sviluppo che impedisce azioni reali su Facebook durante i test.</div>
    <div class="sic-item"><strong>Hashing contenuti</strong>SHA-256 sul contenuto dei commenti per riconoscere le ripubblicazioni identiche e riapplicare la decisione di moderazione già adottata.</div>
    <div class="sic-item"><strong>Token firmati</strong>Token di appello HMAC con scadenza 30 giorni — non falsificabili senza la chiave APP_SECRET.</div>
  </div>

  <!-- ── 6. Diritti degli interessati ── -->
  <h2>6. Procedure per l'esercizio dei diritti degli interessati</h2>
  <table>
    <thead>
      <tr><th>Diritto</th><th>Modalità di esercizio</th><th>Termine di risposta</th></tr>
    </thead>
    <tbody>
      <tr>
        <td>Accesso (art. 15)</td>
        <td>Richiesta via email a <?= htmlspecialchars($orgEmail, ENT_QUOTES) ?></td>
        <td>30 giorni (prorogabili a 90)</td>
      </tr>
      <tr>
        <td>Rettifica (art. 16)</td>
        <td>Richiesta via email</td>
        <td>30 giorni</td>
      </tr>
      <tr>
        <td>Cancellazione (art. 17)</td>
        <td>Richiesta via email — valutazione caso per caso rispetto agli obblighi di conservazione</td>
        <td>30 giorni</td>
      </tr>
      <tr>
        <td>Opposizione (art. 21)</td>
        <td>Richiesta via email — il titolare valuta e può rifiutare per motivi legittimi cogenti</td>
        <td>30 giorni</td>
      </tr>
      <tr>
        <td>Non essere soggetto a decisione automatizzata (art. 22)</td>
        <td>Link di appello incluso nella notifica di moderazione (valido 30 giorni) oppure email</td>
        <td>Immediato (appello) / 30 giorni (email)</td>
      </tr>
      <tr>
        <td>Portabilità (art. 20)</td>
        <td>Richiesta via email — dati forniti in formato JSON</td>
        <td>30 giorni</td>
      </tr>
    </tbody>
  </table>

  <!-- ── Footer ── -->
  <div class="doc-footer">
    <span>
      <?= htmlspecialchars($orgName, ENT_QUOTES) ?> —
      Registro generato automaticamente da Social Moderation Hub il <?= $today ?>
    </span>
    <span class="no-print">
      <a href="javascript:window.print()" style="color:#555;text-decoration:none">🖨 Stampa / Salva PDF</a>
    </span>
  </div>

</div>
</body>
</html>