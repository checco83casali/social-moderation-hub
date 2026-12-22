# Changelog

[🇬🇧 English](CHANGELOG.md) · 🇮🇹 Italiano

Tutte le modifiche rilevanti del progetto sono documentate in questo file.  
Formato basato su [Keep a Changelog](https://keepachangelog.com/it-IT/1.0.0/).  
Il progetto segue il [Semantic Versioning](https://semver.org/lang/it/).

---

## [2.7.5] — 2026-12-22

### Modificato
- Statistiche, grafico dell'andamento giornaliero: aspetto molto più leggero. Linee curve (spline monotona, mai sotto lo zero), tratti e punti più sottili, griglia appena visibile, legenda e pulsanti senza bordi. Il grafico viene ora disegnato alla larghezza reale del pannello e ridisegnato quando la finestra cambia dimensione, così linee e testi restano sottili e piccoli anche a tutto schermo (prima si ingrandivano con la tela). Le date sull'asse seguono lo spazio disponibile. Nessuna migrazione.

## [2.7.4] — 2026-12-22

### Aggiunto
- Statistiche: grafico a linee «Andamento giornaliero (30gg)» con commenti ricevuti, nascosti, passati alla revisione umana, approvati da un umano e nascosti da un umano, un punto per giorno. Si passa da numeri a % dei commenti ricevuti (per vedere i tassi scendere nel tempo), la legenda accende e spegne ogni linea, passando il mouse (o con le frecce) si leggono tutte le linee di un giorno, e la vista «Tabella» elenca tutti i valori. L'asse parte dal primo giorno con dati. Nessuna migrazione.

## [2.7.3] — 2026-12-22

### Corretto
- Statistiche della revisione umana: le escalation dell'AI («incerto») non sono più contate come decisioni umane. Il grafico «Per stadio» mostra «Decisione umana» solo per le righe su cui ha deciso una persona e «In attesa di un umano» per le escalation ancora aperte. «Decisioni AI → Incerto» conta ora anche le escalation (prima mostrava 0, perché hanno lo stage `human`).
- Le rivalutazioni AI («Rivalutazione richiesta da un admin») lasciavano la riga di escalation precedente `pending_human` per sempre. Quando una persona decide o una rivalutazione risolve il commento, le righe aperte precedenti si chiudono con lo stesso esito. La migrazione 025 chiude quelle già rimaste (solo per commenti già approvati o nascosti).

### Aggiunto
- Statistiche: nuovo pannello «Revisione umana (30gg)» con i commenti passati a una persona, quanti sono stati approvati o nascosti da un umano e quanti sono in attesa ora.

## [2.7.2] — 2026-12-22

### Modificato
- Gli utenti taggati sono evidenziati anche dove admin e supervisor vedono il nome vero, non solo dove c'è il segnaposto. L'evidenziazione è più leggera e discreta (sfondo tenue, senza grassetto).
- Contrasto leggermente più alto per il testo dei commenti e delle motivazioni AI in coda e negli elenchi (nuovo colore `--text-soft`). Nessuna migrazione.

## [2.7.1] — 2026-12-22

### Modificato
- Nomi dei taggati (v2.7.0): negli elenchi di nascosti, approvati, segnalati e bannati admin e supervisor vedono ora il nome vero dell'utente taggato; i moderatori restano col segnaposto. In coda di revisione, contesto della discussione e ricorsi il segnaposto resta per tutti. Nessuna migrazione.

## [2.7.0] — 2026-12-22

### Aggiunto
- Privacy: i nomi degli utenti taggati in un commento (solo profili personali; le pagine restano col nome) vengono sostituiti da un segnaposto («[UTENTE_TAGGATO_1]», stessa persona = stesso numero) prima che il testo arrivi all'AI: moderazione, rianalisi dopo una modifica, ricerca del fact-check e addestramento AI. All'AI viene detto che il segnaposto è una persona reale e identificabile, quindi le regole su insinuazioni e diffamazione valgono ancora. Il commento salvato nel database non cambia.
- I tag si leggono da Facebook (`message_tags`, che il webhook non porta) con una breve chiamata in più per ogni nuovo commento; se fallisce, parte il testo originale e si scrive un avviso nel log. Si salvano nella nuova colonna `comments.message_tags` (migrazione 024).
- Dashboard: i nomi taggati compaiono come segnaposto evidenziato in coda di revisione, storico e contesto della discussione. I documenti per le segnalazioni legali mantengono il testo completo.
- Informativa privacy e DPIA citano la sostituzione. I commenti arrivati prima di questa versione non hanno tag salvati e mostrano i nomi come prima. Un nome scritto senza tag resta nel testo.

## [2.6.2] — 2026-12-21

### Corretto
- Coda di revisione: aprendo il contesto della discussione da un commento che mostra già il "Contesto del post", il blocco "Estratto del post" non viene più ripetuto. Nessuna migrazione.

## [2.6.1] — 2026-12-17

### Modificato
- L'interruttore "Filtri prima dell'AI" ora copre anche i commenti vuoti: un testo vuoto o fatto solo di spazi e caratteri invisibili (ad esempio una foto o uno sticker senza testo) viene approvato senza chiamare l'AI. Nel registro compare la nota «Commento senza testo» con modello `rule:empty`. Nessuna migrazione.

## [2.6.0] — 2026-12-17

**Dopo l'aggiornamento:** nessuna migrazione.

### Aggiunto
- **Filtro emoji** — un commento nuovo fatto solo di emoji (con eventuali spazi o punteggiatura), come ❤️ o 👏👏, viene approvato subito senza chiamare l'AI e senza passare dalla coda. Nel registro resta una riga (stadio `system`, modello `rule:emoji-only`, nota «Solo emoji»). I commenti con anche una sola parola, una cifra o un'emoji dell'elenco integrato di quelle possibilmente offensive (🖕 💩 🐷 🤡 🔫 🔪 💀 e simili) vanno comunque all'AI. I commenti modificati e le rivalutazioni manuali non sono toccati. Nuovo interruttore **Approva senza AI i commenti fatti solo di emoji** in Impostazioni → Moderazione → «Filtri prima dell'AI» (gratuito, acceso di default), che mostra anche l'elenco delle emoji che vanno sempre all'AI.

### Modificato
- **I commenti nascosti e poi modificati stanno ora nella lista della coda di revisione**, insieme agli altri e in ordine di data, con il badge «✏️ modificato» e il parere dell'AI se già arrivato; il clic apre il testo prima e dopo con «Accetta il testo nuovo» e «Lascia nascosto» nel pannello di revisione. Il pannello separato sopra la coda non c'è più (le Segnalazioni mantengono il loro). Il contatore «In coda» non cambia.

---

## [2.5.0] — 2026-12-16

**Dopo l'aggiornamento:** migrazione 023 (parte col deploy).

### Aggiunto
- **Inizio del post nella coda di revisione** — ogni commento in attesa di un umano (coda, segnalazioni per supervisor e admin, nascosti e poi modificati, ricorsi) mostra ora le prime parole del post su cui è stato scritto, così il moderatore capisce il contesto senza aprire Facebook. Gratuito per ogni licenza; indipendente dal riassunto AI del post (Pro). Il testo del post si legge da Facebook una sola volta per post (una chiamata Graph, 400 caratteri conservati, senza HTML né token) e si salva nella nuova tabella `post_excerpts` (migrazione 023). I commenti già in coda si riempiono in modo pigro: al massimo 5 post mancanti per caricamento e 4 secondi in tutto (il resto al caricamento dopo); su un commento nuovo si legge al massimo un post per richiesta del webhook, con timeout di 2 secondi. Richieste simultanee non leggono mai due volte lo stesso post. Mai bloccante: se Facebook non risponde la moderazione prosegue come prima. Nessuna chiamata in dev mode.
- Nuova impostazione **Inizio del post nella coda di revisione (parole)** in Impostazioni → Moderazione (predefinito 25, 0–100; 0 = non mostrare e nessuna chiamata a Facebook per questo scopo).

### Modificato
- La conservazione dei dati elimina anche gli inizi di post salvati (finestra generale) quando nessun commento di quel post è ancora in attesa di revisione.

---

## [2.4.0] — 2026-12-16

**Dopo l'aggiornamento:** migrazioni 021 e 022 (partono col deploy).

### Aggiunto
- **Interruttori per tre funzioni dell'AI** — fact-check, whataboutism e critica editoriale (commenti che criticano giornalisti o testata, sempre mandati a una persona) ora si possono spegnere. Interruttori globali nelle Impostazioni (il fact-check nel pannello "Fact-check — Pubblicazione automatica", gli altri in "Funzioni dell'AI") e, per pagina, nelle impostazioni AI della pagina (nuovo interruttore "Revisione critica editoriale attiva su questa pagina", migrazione 021). Una funzione agisce solo se sono accesi la licenza (dove serve), l'interruttore globale e quello della pagina; di default è tutto acceso.
- Con una funzione spenta l'AI si comporta come se non esistesse: nessuna segnalazione, bozza, fonte, ricerca web o chiamata dedicata, nessuna pubblicazione, e nessun commento va in revisione umana solo per quel motivo. I commenti già classificati e le statistiche non cambiano.

### Modificato
- Il pannello della soglia di pubblicazione automatica del fact-check appare attenuato (valore conservato) quando il fact-check è spento.
- Impostazioni: i pannelli sono ordinati per livello di licenza — prima quelli gratuiti, poi Pro, poi Enterprise.

### Corretto
- Lo spegnimento del fact-check era incompleto: il primo passaggio dell'AI chiedeva comunque la segnalazione e poteva classificare un'affermazione dubbia come "incerto", quindi il commento finiva lo stesso a una persona. Ora non succede più.

### Rimosso
- L'impostazione inutilizzata `whataboutism_auto_publish_threshold` (migrazione 022): il whataboutism non si pubblica mai da solo.

---

## [2.3.2] — 2026-12-08

Correzioni di sicurezza. **Dopo l'aggiornamento:** nessuna migrazione. Se `public/install.php` è ancora sul server, eliminarlo (un aggiornamento che lo modifica lo fa ricomparire).

### Cambiato
- **Export CSV** (log di moderazione e audit) — ora tutti i campi sono tra virgolette, intestazione compresa. Davanti a ciò che un foglio di calcolo potrebbe eseguire come formula viene aggiunto un `'`, anche dentro un testo dopo `;` o `,`, tabulazioni e a capo: i programmi che importano questi file possono trovarlo nei valori (es. commenti che iniziano con `@` o `-`).
- **Installer web** — non reinstalla più sopra un database che ha già utenti.

### Corretto
- L'installer web poteva partire su un'installazione senza il file `.installed` (es. fatta con `php install.php`): ora è bloccato anche se `.env` o database sono già configurati, non pre-compila mai segreti, e l'installer da riga di comando crea il lock.
- Iniezione di formule nell'export CSV del log di moderazione.
- L'URL dell'installazione accetta solo indirizzi `http`/`https` validi, ricontrollati anche sui valori già salvati.
- Il debug webhook non va più in errore con corpi malformati.
- La risposta di verifica del webhook è inviata come `text/plain`; i testi delle fonti del fact-check non vengono più troncati a metà di un carattere.

---

## [2.3.1] — 2026-12-08

**Dopo l'aggiornamento:** migrazione 020 (parte con il deploy via webhook).

### Cambiato
- **Attesa della rianalisi** — ogni modifica la fa ripartire, così si valuta il testo definitivo; parte comunque entro tre volte l'attesa dalla prima modifica. Resta immediata per chi ha precedenti.

### Corretto
- Il cron `bin/recheck-edits.php` non si sovrappone più a un giro ancora in corso.

---

## [2.3.0] — 2026-12-08

Regole più chiare su chi può ripristinare, segnalazioni riservate, contatore violazioni corretto. **Dopo l'aggiornamento:** la migrazione 019 parte con il deploy via webhook (altrimenti `php bin/migrate.php`).

### Cambiato
- **Ripristino** — senza ricorso rende visibile un commento nascosto solo un supervisor o un admin.
- **Segnalazioni riservate** — ai moderatori la schermata mostra "Accesso non consentito"; schermata, API, decisioni, risposte, modificati e ricorsi sulle segnalazioni sono solo per supervisor e admin; ai moderatori non compaiono nemmeno in elenchi, storico utente e contesto.
- **Attesa della rianalisi** — parte dalla prima modifica; nessuna attesa per chi ha violazioni o ban pregressi.
- **Segnalazioni** — quelle nascoste dall'AI ora contano come violazione e possono far scattare il ban. Quelle precedenti non vengono contate a posteriori.
- **Commenti approvati e poi modificati** — il testo nuovo è trattato come un commento nuovo, anche se sul precedente aveva deciso una persona. Se diventa potenzialmente illecito va nelle Segnalazioni.
- **Commenti nascosti e poi modificati** — con `edit_recheck` attivo, se l'AI è sicura che il testo nuovo va bene il commento torna visibile e violazione e ban collegato vengono tolti. Succede una sola volta per commento (poi decide una persona) e solo se è attivo il controllo dei commenti approvati. Informativa privacy 1.5.
- Un commento già nascosto una volta viene rianalizzato senza attesa.
- Anche le segnalazioni ancora da valutare accettano il ricorso dell'autore.

### Corretto
- Un moderatore poteva ricavare il link di ricorso di un commento e presentarlo a nome dell'autore.
- "Mantieni nascosto" accettava qualsiasi commento, e si poteva decidere un commento con ricorso aperto o accettare un ricorso superato.
- Un commento in coda modificato in contenuto illecito restava pubblico; un testo non più leggibile veniva rianalizzato all'infinito.
- Una modifica arrivata mentre l'AI analizzava il commento non veniva più rivista.
- Un moderatore poteva rendere visibile un commento nascosto chiamando direttamente l'API.
- Il ripristino toglie la violazione solo se quel commento era stato contato.
- Dopo un ricorso accolto, se il commento viene nascosto di nuovo si può presentare un nuovo ricorso.

---

## [2.2.0] — 2026-12-07

I commenti nascosti modificati dall'autore ora aspettano una persona. **Dopo l'aggiornamento:** la migrazione 018 parte con il deploy via webhook (altrimenti `php bin/migrate.php`).

### Aggiunto
- **Revisione dei "modificati"** — un commento nascosto che l'autore modifica resta nascosto e compare in coda di revisione (le segnalazioni in *Segnalazioni*, i ricorsi aperti in *Ricorsi*) con il testo prima e dopo. Supervisor o admin possono accettare il testo nuovo (torna visibile, violazione tolta, eventuale ban collegato revocato); chi revisiona può lasciarlo nascosto (nessuna nuova violazione né avviso). Con `edit_recheck` attivo l'AI aggiunge un parere che non esegue nulla.
- Accettando un'ex segnalazione il testo originale resta protetto.

### Cambiato
- La modifica di un commento nascosto non avvia più una rianalisi automatica.
- Su questi commenti "Rivaluta con AI" non è disponibile, non viene chiesta la nota di addestramento, e chi revisiona deve ricaricare se il testo è cambiato dopo la lettura.
- Chi ripubblica il testo modificato viene rivalutato; il testo originale nascosto resta riconosciuto.

### Corretto
- Quella rianalisi automatica andava in errore nel database.
- La decisione di un moderatore presa dopo una modifica viene registrata sulla valutazione, non sulla riga "commento modificato" del registro.

### Privacy (GDPR)
- Testo precedente e parere AI seguono conservazione, cancellazione ed esportazione come il commento. Informativa 1.4.

## [2.1.1] — 2026-12-07

Segnalazioni davvero protette; documenti allineati al software. **Dopo l'aggiornamento:** la migrazione 017 parte con il deploy via webhook (altrimenti `php bin/migrate.php`).

### Corretto
- **Le segnalazioni restano protette** se l'autore modifica il commento o se una nuova valutazione o un'azione successiva ne cambia lo stato; il testo originale segnalato resta per il dossier. La protezione la toglie solo un moderatore che giudica lecito il contenuto (migrazione 017).
- **"Avvia iter di segnalazione" andava in errore** (due valori mancanti nel database).
- La retention non costruisce più elenchi enormi di id (limite di parametri di MySQL); restano audit ed eventi webhook delle segnalazioni; il registro dei trattamenti indica le tre finestre.

### Privacy (GDPR)
- **I documenti non dichiarano più ciò che il software non fa** — niente autenticazione a più fattori imposta né accesso Azure AD, nessun registro degli accessi di 12 mesi; dati di accesso e durata dei log descritti per come sono. Informativa 1.3. **Per i Titolari:** se usate MFA o i log di accesso del server web, indicatelo nei vostri documenti.

## [2.1.0] — 2026-12-07

GDPR: segnalazioni protette, tre finestre di conservazione, cancellazione ed esportazione complete.

**Dopo l'aggiornamento:** la migrazione 016 parte con il deploy via webhook (altrimenti `php bin/migrate.php`). I log passano a `logs/app-AAAA-MM-GG.log`.

### Privacy (GDPR)
- **Segnalazioni protette** — i commenti che possono costituire reato (segnalabili, in escalation, inoltrati) non vengono più cancellati su richiesta dell'interessato e hanno una conservazione propria (predefinita 180 giorni dall'ultima decisione). Un ricorso respinto non li declassa più (migrazione 016).
- **Finestre di conservazione** — i commenti in revisione seguono ora la finestra delle violazioni. Le nuove installazioni partono da 15 / 60 / 180 giorni; le impostazioni esistenti non cambiano. Informativa 1.2.
- **La cancellazione elimina tutte le copie** — l'anonimizzazione di un utente svuota anche gli eventi webhook grezzi che lo citano, elimina le note di training AI sui suoi commenti, i motivi dei ban, le impronte del testo e i termini di ricerca nel registro GDPR, in un'unica transazione. Anche la conservazione automatica rimuove impronte e vecchi motivi di ban.
- **Esportazione per accesso e portabilità** — include note di training AI, voci di audit, richieste GDPR e la sola parte degli eventi webhook scritta dall'utente (mai dati di altri).
- **Log** — le risposte grezze dell'AI non vengono più scritte; un file al giorno (`logs/app-AAAA-MM-GG.log`), conservato 14 giorni, livello INFO. Il vecchio `logs/app.log` si può eliminare.

## [2.0.2] — 2026-12-07

Informativa privacy 1.1 e accesso più sicuro.

### Privacy (GDPR)
- **Informativa 1.1** — nuovo paragrafo su opinioni politiche, convinzioni religiose e altre categorie particolari (art. 9.2.e) e sull'unica profilazione svolta (numero di violazioni e stato del ban). Versione e data ora arrivano con il codice: ogni installazione aggiornata le mostra senza toccare le Impostazioni (una data successiva impostata dall'operatore resta valida).
- **Documenti allineati al codice** — tolta dall'informativa la revisione a campione; DPIA, registro dei trattamenti e README non parlano più di ban permanenti (non esistono); la DPIA descrive i dati dell'art. 9 presenti nei commenti.

### Security
- **Le sessioni seguono l'account** — ogni richiesta alle API controlla l'account nel database: disattivazione, cambio di ruolo e di password valgono subito e non più alla scadenza del token. Le sessioni già aperte restano valide.
- **Limite ai tentativi di accesso** — 5 tentativi falliti per IP ed email (20 per IP) in 15 minuti, poi HTTP 429. I contatori stanno in `storage/ratelimit/`.
- **Password temporanee** — il cambio obbligatorio è ora imposto dal server, non solo dalla dashboard.
- **Cambio password** — chiede quella attuale, richiede almeno 12 caratteri (le password esistenti continuano a funzionare) e chiude le altre sessioni (i token emessi prima di questo aggiornamento restano validi fino alla scadenza).
- **IP del client dietro un proxy** — con `TRUSTED_PROXIES`, `X-Forwarded-For` si legge ora da destra, così il client non può falsificare il proprio indirizzo (vale anche per la lista degli IP ammessi: elencare tutti i proxy della catena).
- **Altre rifiniture** — stessi tempi di risposta che l'email esista o no, nessun dettaglio di errori interni al client, cookie di sessione `HttpOnly`/`SameSite`, controlli più severi sul ritorno da OAuth.

## [2.0.1] — 2026-12-07

Versione di correzioni di sicurezza.

### Security
- **XSS dal nome Facebook** — un nome costruito ad arte poteva eseguire codice nel browser del moderatore al clic su "Revoca" di un utente bannato, esponendo il token di accesso.
- **XSS dalle categorie dell'AI** — le categorie restituite dal modello (che legge testo scritto da estranei) venivano mostrate senza escape; ora sono escapate nella dashboard e ridotte a semplici etichette sul server.
- **Collegamento account OAuth** — un account viene collegato tramite email solo se il provider garantisce l'indirizzo: Google con `email_verified`, Meta, Microsoft solo con un `OAUTH_MICROSOFT_TENANT_ID` specifico (con `common` chiunque poteva dichiarare l'email di un amministratore). **Azione richiesta** se usi l'accesso Microsoft con `common`: imposta l'ID del tuo tenant prima che nuovi account entrino per la prima volta.
- **Collegare pagine Facebook è riservato agli admin** — i moderatori potevano collegare pagine o sostituirne i token tramite le API.
- **Token di accesso** — dopo l'accesso OAuth il token viaggia nel fragment dell'URL invece che nella query (niente log del server) ed è accettato solo dal browser che ha avviato il login.
- **Intestazioni di sicurezza** — `nosniff`, protezione dal framing, `Referrer-Policy`, `Permissions-Policy` e HSTS su HTTPS impostate dall'applicazione, più `.htaccess` per i file statici (`mod_headers`, ora attivo nell'immagine Docker).

### Fixed
- **Apache con `.htaccess`** — `public/.htaccess` conteneva `LimitRequestLine`, che Apache non ammette lì: le installazioni che leggono il file (Docker compreso) rispondevano con errore 500. Se serve, va impostato nel VirtualHost.
- **Versione nella dashboard** — il sottotitolo sotto il logo era fisso a "v1.6"; ora mostra la versione installata da `/api/me`, al posto della riga aggiunta sotto il menu utente nella 2.0.0.

## [2.0.0] — 2026-12-06

### Added
- **Versione nella dashboard** — la barra laterale mostra la versione installata sotto il menu utente (da `/api/me`); la versione sta ora in un solo punto, `src/Version.php`, usato anche dai documenti DPIA e LIA.

### Changed
- **Analisi statica a livello 8** — PHPStan ora gira a livello 8 (valori che possono essere `null`) senza baseline.

### Fixed
- **Modulo di ricorso** — se il link di ricorso scadeva tra l'apertura della pagina e l'invio, il ricorso veniva salvato senza commento e l'utente vedeva un errore del database; ora la pagina dice che il link è scaduto.
- **Robustezza** — la rimozione del recinto ```` ```json ```` dalle risposte di Claude e dei commenti dal prompt non passa più `null` se l'espressione regolare fallisce; una decisione umana su un commento senza registro di moderazione si ferma con un errore chiaro se il registro non può essere creato.

## [1.6.0] — 2026-12-05

### Security
- **OAuth solo per account esistenti** — l'accesso con Google, Meta e Microsoft non crea più account (prima un utente sconosciuto entrava come moderatore, salvo `OAUTH_ALLOWED_EMAIL_DOMAINS`): l'account va creato prima da un amministratore e viene collegato tramite l'email al primo accesso OAuth. Gli account disattivati non possono più entrare tramite OAuth.
- **Font ospitati in locale (GDPR)** — dashboard, pagine pubbliche e pagina di presentazione non caricano più i font da Google Fonts (che riceveva l'IP dei visitatori): DM Sans/DM Mono e Inter/Syne sono serviti dal server stesso (`public/assets/fonts/`, `docs/assets/fonts/`, con licenza OFL). Nessun altro JS o CSS veniva caricato da CDN esterni. Il service worker non mette più in cache le richieste dei font Google.
- **Dipendenze aggiornate** — `composer audit` segnalava 21 avvisi in 5 pacchetti (Guzzle, guzzlehttp/psr7, Dompdf, Slim, php-jwt); ora sono tutti risolti: Guzzle 7.17, psr7 2.13, Dompdf 3.1.6, Slim 4.16, **php-jwt 7** più aggiornamenti minori. php-jwt 7 rifiuta le chiavi HMAC più corte di 32 byte: `APP_SECRET` deve avere almeno 32 caratteri (gli installer ne generano 64). L'auto-deploy esegue `composer install` da solo; senza auto-deploy, eseguire `composer install --no-dev` dopo l'aggiornamento.

### Fixed
- **Scrittura del `.env`** (ad esempio al salvare la chiave di licenza) — se il file non fosse stato leggibile, sarebbe stato sovrascritto con una sola riga; ora l'operazione si ferma con un errore. I valori con `$1` o backslash vengono scritti alla lettera e una scrittura fallita non lascia più un file a metà.
- **Attivazione della licenza** — un `app_url` malformato non passa più `false` come dominio.
- **Notifiche push** — un'iscrizione con endpoint malformato non interrompe più l'invio agli altri iscritti: conta come fallita. Gestione più robusta delle chiavi non leggibili.

### Changed
- **Pagina pubblica: screenshot e anteprime dei link** — nuova sezione "Cosa vedono i tuoi moderatori" con tre screenshot della dashboard (coda di revisione, statistiche, risposta fact-check con fonti) realizzati con dati di prova inventati; meta Open Graph e Twitter con un'immagine di anteprima 1200×630, così i link condivisi mostrano titolo, descrizione e immagine; favicon su tutte le pagine (le pagine legali puntavano a un `/favicon.svg` che su GitHub Pages non esiste). Testi corretti: la scheda sul rilevamento delle minacce non parla più di "policy addestrata" (è un prompt di moderazione leggibile e modificabile), la scheda sul registro delle decisioni dice che il registro audit completo è Enterprise, e la corsia fact-check cita la pubblicazione automatica quando fonti verificate smentiscono l'affermazione.
- **Pagina pubblica: prezzi aggiornati** — i piani ora coincidono con il server di licenze: Pro (fact-check, contesto del post, rianalisi dei commenti modificati, impostazioni per pagina, template, export del log, conservazione dati) ed **Enterprise** (prima "Advanced": tutte le funzioni Pro più multi-pagina, whataboutism, coda segnalazioni, statistiche avanzate, registro audit, training AI, statistiche del prompt, menzioni, test della moderazione, cache del prompt). Pro ed Enterprise sono acquistabili da subito; le funzioni in progettazione sono indicate come in arrivo. Tradotti anche i prezzi annuali. README allineato.
- **Il primo accesso è locale** — la procedura guidata di installazione (web e riga di comando) crea il primo amministratore con email e password (nel database solo l'hash bcrypt, tabella `admin_users`); `php bin/create-admin.php` serve solo a recuperare l'accesso. OAuth (Google, Meta, Microsoft) ora è facoltativo: l'installer non richiede più Google, `.env.example` ha le chiavi OAuth vuote e un login OAuth non può più creare il primo amministratore.
- **Ora serve PHP 8.3 o successivo** (prima 8.1, che non riceve più correzioni di sicurezza): aggiornati `composer.json`, installer, immagine Docker (`php:8.3-apache`) e CI.
- **Analisi statica** — PHPStan ora gira a livello 7 senza baseline (467 problemi noti all'inizio), analizzato come PHP 8.3 così i risultati locali e della CI coincidono: docblock con i tipi di array e righe del database in controller e service, controlli ridondanti rimossi.
- **Il whataboutism non si pubblica più in automatico** — la bozza va sempre in coda umana (impostazione `whataboutism_auto_publish_threshold`, relativo pannello nelle Impostazioni e chiamata di verifica fredda rimossi; i valori già salvati vengono ignorati).
- **Ragionamento alto per fact-check e whataboutism** — valutazione, ricerca web e bozza whataboutism usano sempre il ragionamento `high`, indipendentemente dalle impostazioni AI.
- **Etichetta “non verificata”** — nella coda di revisione le fonti del fact-check che non sono passate dalla ricerca web e dal controllo di pertinenza (es. quelle suggerite dal modello a memoria) sono contrassegnate “non verificata”.
- **Test della moderazione** — nei risultati fact-check e whataboutism compaiono come badge accanto alle categorie di moderazione; i testi lunghi sono ridotti con «Mostra tutto»; «Modifica e riprova» rimette post e commento nel modulo.

### Added
- **L'auto-deploy installa le dipendenze PHP** — dopo il `git pull` il webhook di GitHub esegue `composer install --no-dev` se `composer.lock` è cambiato dall'ultima installazione riuscita (impronta in `storage/deploy/`). Un Composer assente o in errore non blocca mai il deploy: `vendor/` resta com'era, l'esito va in `logs/deploy.log` e nella risposta al webhook (`composer.status`, visibile nelle Recent Deliveries di GitHub). `COMPOSER_BIN` facoltativo nel `.env`.
- **Cache del prompt (Enterprise, `prompt_cache`)** — nuova opzione in Impostazioni → AI (solo admin, spenta di default): il prompt di sistema della moderazione (prompt dell'operatore + parte tecnica, identico per ogni commento) viene messo in cache, così le letture costano circa il 5–10% dell'ingresso normale. Si sceglie la cache da 5 minuti (predefinita, scrittura +25%) o da 1 ora (scrittura doppia, per traffico irregolare). La qualità delle risposte non cambia; la stima dei costi tiene conto di scritture (anche da 1 ora) e letture. La ottengono anche le licenze con `prompt_stats`.
- **Test della moderazione (Enterprise, solo admin)** — nuova schermata “Test” prima delle Impostazioni: si inseriscono un post e un commento fittizi e attraversano la vera moderazione con le impostazioni globali (modelli, soglie, prompt attivo, fact-check, whataboutism, contesto del post). Il risultato mostra decisione, bozze, fonti verificate, le azioni su Facebook che *verrebbero* eseguite (nascondi, rispondi, elimina) e il costo. Non viene salvato né pubblicato nulla: le scritture sul database avvengono in una transazione sempre annullata, Facebook è simulato e le notifiche push sono spente; si conservano solo i consumi dell'API (il costo è reale). Funzione `sandbox`; la ottengono anche le licenze con `prompt_stats`.
- **Modelli AI e ragionamento in Impostazioni → AI** (tutte le licenze) — si possono scegliere il modello veloce e quello
  approfondito (vuoto = predefinito, oppure `CLAUDE_MODEL_FAST` / `CLAUDE_MODEL_DEEP` nel `.env`) e il livello di
  ragionamento (basso / medio / alto) per i modelli 5.x (con “alto” il margine di token cresce, per non troncare le risposte). I modelli predefiniti non cambiano; “medio” è il valore
  consigliato dopo una prova a confronto tra Haiku 5.5 / Sonnet 5.5 e Haiku 4.5 / Sonnet 4.6. Il listino per la stima dei
  costi ora comprende i modelli 5.5.
- **Costi AI stimati** — ogni risposta dell'API Anthropic registra token, ricerche web e costo stimato (tabella
  `api_usage`, migrazione 015; nessun testo né dato personale). Riepilogo degli ultimi 30 giorni per funzione in
  Impostazioni → AI (solo admin, `GET /api/usage/costs`). Opzione, spenta di default, per mostrare sulla pagina
  pubblica del prompt il solo costo medio di moderazione per commento. È una stima dal listino (sconti, crediti e
  imposte esclusi) e parte dall'installazione dell'aggiornamento. Senza auto-deploy eseguire `php bin/migrate.php`.
- **Server di licenza predefinito** — `.env.example` contiene `LICENSE_SERVER_URL`, quindi le nuove installazioni
  lo trovano già impostato; i file `.env` esistenti non vengono modificati. La modalità offline lo ignora.
- **Menzioni su altre pagine (Enterprise, `mentions`)** — gli eventi webhook `mention` (commenti che taggano
  una pagina collegata sotto post di *altre* pagine: il prefisso del `post_id` è diverso da `entry.id`) restano
  fuori dalla coda di moderazione, perché il token della pagina non può nasconderli né eliminarli, ma non
  vengono più scartati senza traccia: fanno partire una notifica push ("Menzione: …") e, con licenza
  Enterprise (`mentions`, o qualsiasi licenza con `prompt_stats`), compaiono nella lista in sola lettura
  **Menzioni** con estratto, link al commento e al post su Facebook e data. Autori pseudonimizzati come nelle
  altre liste; le righe seguono la finestra di conservazione generale, sono incluse nell'export GDPR ed
  eliminate dal diritto all'oblio. `GET /api/mentions`, tabella `mentions` (migrazione 014).
- **Contesto della discussione nel dettaglio** — "Apri il contesto della discussione" mostra il riassunto del post,
  il commento padre, fino a 3 commenti precedenti e 3 successivi sul post e le risposte, con il loro stato
  (visibile / nascosto / in coda); gli autori sono solo pseudonimi interni (`Utente #ID`). L'id del padre viene
  salvato dal webhook (migrazione 013) e chiesto a Facebook per i commenti più vecchi. `GET /api/comments/{id}/context`.
- **Contesto del post per l'AI (Pro, `post_context`)** — al primo commento su un post Haiku lo riassume
  (testo, link condiviso, immagine) in due righe brevi (max 1000 caratteri); il riassunto accompagna ogni
  commento di quel post e compare, troncato, nel dettaglio del commento. Non bloccante: un errore non
  ritarda mai la moderazione. Interruttore in Impostazioni → AI. Tabella `post_contexts` (migrazione 009).
- **Training AI (Advanced / Enterprise, `ai_training`)** — con la raccolta attiva i moderatori scrivono una
  nota ogni volta che una decisione rinforza o corregge il verdetto dell'AI (decisioni in coda, nascondere un
  commento approvato, ripristinarne uno nascosto, decidere un ricorso); le note si possono aggiungere anche
  dopo dal menù ⋯. Dopo N note la raccolta si ferma e Sonnet propone una nuova versione del prompt, inattiva,
  da rivedere. Funziona anche in modalità sviluppo. Tabelle `ai_training_sessions`, `ai_training_notes`
  (migrazione 010).
- **Rianalisi dei commenti modificati (Pro, `edit_recheck`)** — un commento approvato o in coda modificato
  dall'autore viene rivalutato dopo un'attesa configurabile (ogni modifica fa ripartire il conto), solo se le
  parole sono davvero cambiate (maiuscole, punteggiatura, spazi e accenti non contano). Le impostazioni
  scelgono quali stati controllare e se un problema nasconde il commento o lo manda in coda; una decisione
  di un moderatore non viene mai ribaltata in automatico. Richiede il cron `bin/recheck-edits.php` ogni
  minuto (migrazioni 011, 012).
- **Rivalutazione manuale (admin)** — "Rivaluta con AI" nel menù ⋯ della coda di revisione e delle liste
  Approvati e Nascosti; rilegge il testo attuale da Facebook e rifà tutta la pipeline.
- **Utilizzo ed efficacia del prompt (Enterprise, `prompt_stats`)** — per ogni versione del prompt:
  valutazioni, decisioni autonome poi ribaltate da un moderatore (troppo permissive / troppo severe),
  escalation e come sono state risolte, confidenza media e tasso di errore per fascia di confidenza; filtro
  per dati di produzione / sviluppo. Quattro card di riepilogo nella pagina pubblica della policy (e
  `statistics` nel suo JSON).
- **Notifiche push e PWA installabile** — Web Push per revisione, segnalazione, ricorso e prova, con prefisso
  breve "Revisione: / Segnalazione: / Ricorso:"; service worker con pagina offline; barra a tab in basso.
- **Reset password da admin** — gli admin possono reimpostare la password di un altro utente locale con una
  password temporanea monouso (cambio obbligatorio al primo accesso); tracciato in audit, mai sul proprio account.
- **Marchio personalizzato** — l'icona caricata diventa logo del menù, favicon e icona della PWA (con fallback).
- **Soglie AI per pagina** — slider e percentuali intere, interruttori per fact-check / whataboutism.
- **Debug webhook (`advanced_audit`)** — vista diagnostica degli eventi Meta; ora salva subito lo stato
  "in elaborazione" e registra le esecuzioni interrotte (timeout, errori fatali) invece di lasciare il
  risultato vuoto.
- **Diritti dell'interessato — accesso/export/anonimizzazione (artt. 15/17/20 GDPR)** —
  nuovo pannello admin in Impostazioni → Privacy: ricerca utente per ID Facebook, ID
  interno o token di appello; export JSON completo dei dati collegati; anonimizzazione
  irreversibile con doppia conferma e motivazione obbligatoria (mai una DELETE fisica,
  stesso schema di anonimizzazione di `RetentionService`). Ogni azione è tracciata in
  `gdpr_audit_log` (accountability art. 5.2). Endpoint `GET/POST /api/gdpr/*`,
  `GdprService`/`GdprController`, admin-only.
- **LIA — Legitimate Interest Assessment (art. 6.1.f GDPR)** — documento di
  bilanciamento degli interessi generato dinamicamente come la DPIA, con i tre test
  standard EDPB/WP29 (purpose/necessity/balancing) e le statistiche reali
  dell'installazione (soglia recidiva, durate ban, tasso di accoglimento appelli).
  Include il bilanciamento sui minori ex Recital 38. Endpoint `GET /api/lia`,
  `ModerationController::exportLia()`, template `public/lia.php`, admin-only.
- **Migrazioni SQL automatiche al deploy** — il webhook di auto-deploy
  (`/webhook/github`) applica ora da solo le `.sql` pendenti in
  `database/migrations/` dopo ogni `git pull`, tracciandole in una nuova tabella
  `schema_migrations`. Le migrazioni storiche non idempotenti (002, 003) vengono
  riconosciute via controllo diretto della colonna che introducono, invece di essere
  ri-eseguite su installazioni che le hanno già. Uso manuale: `php bin/migrate.php`.
- **Canali di release `beta` (test) / `main` (clienti)** — `beta` è il canale di
  sviluppo/test con auto-deploy verso l'installazione di staging; `main` (branch di
  default) è il canale per le installazioni clienti, promosso con un merge
  fast-forward quando `beta` è verificato. Documentato in
  `docs/deployment-security.md` §9.
- **Coda di revisione anonimizzata** — i moderatori umani vedono solo uno pseudonimo interno
  (`Utente #ID`) nella coda di revisione, mai il nome reale Facebook. Il `display_name` è escluso
  dal SELECT delle API `/api/queue` e `/api/queue/reportable` (mai trasmesso al client in contesto
  di revisione). Elimina il pregiudizio basato sull'identità dell'autore e minimizza ulteriormente
  l'impatto GDPR del trattamento.
- **DPIA export (art. 35 GDPR)** — documento di Valutazione d'Impatto sulla Protezione dei Dati
  scaricabile dalle Impostazioni → Privacy Policy. Il documento si genera dinamicamente con i dati
  reali dell'installazione (titolare, retention configurata, statistiche live) e copre: descrizione
  del trattamento, base giuridica, fattori di rischio WP248 (8 criteri), identificazione 8 rischi
  con livello iniziale/residuo, misure di mitigazione tecniche e organizzative, spazio parere DPO,
  consultazione preventiva art. 36, piano di riesame e blocco firme. Endpoint `GET /api/dpia`,
  metodo `ModerationController::exportDpia()`, template `public/dpia.php`.
- **DPIA — sezione data breach (artt. 33–34 GDPR)** — R3 espansa con: tabella 6 scenari
  di breach (credenziali compromesse, SQL injection, server compromise, insider threat,
  backup in chiaro, esposizione accidentale dashboard) ciascuno con probabilità, impatto
  e obbligo di notifica; misure di rilevamento; procedura di risposta a 6 fasi con
  tempistiche obbligatorie (h0 contenimento → 24h valutazione → 72h notifica Garante
  art. 33 → notifica interessati art. 34 → recovery → registro interno incidenti).

### Changed
- **Debug webhook: menzioni** — un evento di menzione ora riporta "menzione su post di un'altra pagina, non
  moderabile" con `comment_id`, `post_id` e un estratto del messaggio al posto del generico "nessun commento da
  moderare"; il pannello di debug lo mostra con etichetta e filtro "Menzioni".
- **Coda di revisione e liste dei commenti con lo stesso layout** — stesso ordine dei badge (chi ha deciso ·
  verdetto AI · segnali/categorie · stati), note sotto il testo, menù ⋯ nell'angolo (anche su mobile), tag
  allineati a destra; verdetto AI in un solo badge colorato per esito ("AI: Approvato · 97%"), decisioni
  manuali con lo stesso stile ("Nascosto manualmente"); i nomi dei moderatori li vedono solo supervisori e admin.
- "Policy AI" rinominata **Prompt AI**; interruttori al posto delle caselle di controllo nelle Impostazioni.
- I badge della barra laterale scompaiono quando il conteggio è 0.

### Fixed
- **Fact-check: la ricerca web è il giudizio decisivo** — prima dell'auto-pubblicazione la ricerca deve confermare che il claim è falso (esito `refuted`); la prima valutazione usa solo la memoria del modello e può sbagliare sui fatti recenti. Se la ricerca trova il claim corretto o inconcludente, la bozza va in coda umana. Le fonti possono correggere la bozza.
- **Fact-check: whitelist delle fonti** — i risultati di ricerca di tutti i turni del ciclo alimentano la whitelist degli URL e, senza risultati, nessuna fonte viene accettata (prima il filtro veniva saltato). Le pagine delle fonti si scaricano solo da indirizzi pubblici (bloccati gli intervalli privati e i redirect verso di essi).
- **Whataboutism: la verifica a freddo riceve il riassunto del post** — la deviazione si giudica rispetto all'argomento del post.
- **Modelli che ragionano prima di rispondere** — la risposta veniva letta dal solo primo blocco: un blocco `thinking`
  iniziale dava una risposta vuota e il commento finiva in coda umana. Ora i blocchi di testo sono raccolti per tipo,
  una risposta senza testo o troncata da `max_tokens` finisce nel log e `ClaudeService` riceve finalmente il logger.
- **Rumore nel log di Apache** — le chiavi OAuth facoltative assenti dal `.env` (Google, Microsoft) non generano più
  un avviso "Undefined array key" a ogni richiesta; un provider senza chiavi resta disattivato, come prima.
- **Conservazione: commenti nascosti e rimossi** — il loro contenuto (e il testo libero del log di moderazione
  e dei ricorsi) veniva anonimizzato con la finestra generale, mentre i loro autori seguivano quella delle
  violazioni. I commenti in stato di violazione (nascosto, nascosto segnalabile, in attesa di revisione legale,
  rimosso, segnalato, ricorso in attesa) ora seguono `violation_retention_days`, e l'autore di un commento così
  conta come utente con violazioni anche se il contatore non è salito (es. auto-hide AI in attesa di revisione
  legale).
- Dopo una modifica, nel dettaglio la valutazione AI veniva sostituita dalla riga di sistema "modificato".
- Le note di addestramento venivano saltate del tutto con la modalità sviluppo attiva.
- Mobile: l'overflow del documento faceva scorrere la barra a tab; le tab delle impostazioni scorrevano in
  verticale; l'intestazione del dettaglio era trasparente sopra l'area del notch.
- **Privacy policy — §5.4 ban automatico** — non parlava più di "ban definitivo con
  revisione umana preventiva" (concetto inesistente nel codice: `BanService` non
  applica mai ban permanenti, e il ban alla soglia di recidiva è completamente
  automatico). Riformulato: ban sempre temporaneo, contestabile ex-post via appello.
- **Privacy policy — §11 minori** — non negava più una presenza prevedibile
  ("non destinata a raccogliere dati di minori... cancellazione immediata se
  scoperti") su una pagina Facebook pubblica dove l'età non è verificabile.
  Riformulato per riconoscere la prevedibilità e motivare le tutele già esistenti
  (blind review, nessun ban alla prima violazione, appello sempre disponibile) come
  risposta proporzionata, ex Recital 38 GDPR.
- **Privacy policy pubblica e registro trattamenti** — rimossi tutti i riferimenti a
  "rimozione/removal" dei commenti; la terminologia corretta è "nascondimento temporaneo".
  Aggiornati: `public/privacy.php` (sezioni IT ed EN §5, §7), `public/registro.php` (T1
  conservazione), `public/dpia.php` (fail-safe). In linea con la policy editoriale del sistema:
  l'azione preferita è il nascondimento con possibilità di appello, non la cancellazione.

### Security
- **Accesso diretto ai documenti di compliance** — `public/.htaccess` instradava a
  `index.php` solo se il file richiesto non esisteva già su disco. `dpia.php`,
  `registro.php` e `lia.php` esistono come file reali, quindi una richiesta diretta
  li serviva bypassando del tutto l'autenticazione JWT applicata alle route
  `/api/dpia`, `/api/registro-trattamenti`, `/api/lia`. Forzati anch'essi attraverso
  `index.php`, come già avveniva per `dashboard.html`.

### Pianificato (edizione Community)
- Notifiche Slack / email quando la coda umana supera una soglia
- Supporto a Instagram (stessa pipeline via Meta Graph API)

### Pianificato (livello Pro attuale)
- Rilevamento flame e blocco del post
- Rilevamento di bot e campagne coordinate
- Integrazione dei metadati dell'account Meta (età account, follower)
- Export programmato dei report (PDF/CSV)
- Modalità test del prompt

### In progettazione — livello Advanced (in arrivo, licenza separata)
Un livello superiore per pagine ad alto volume, centrato su predizione proattiva del rischio e intelligence
editoriale. Queste funzioni richiederanno una chiave di licenza separata al rilascio.
- **Dual confidence scoring** — accanto alla "probabilità di violazione" l'AI darà un punteggio di
  "probabilità di valore genuino" a ogni commento, così la dashboard potrà ordinare per entrambi gli assi e
  far emergere i commenti di qualità da amplificare.
- **Analisi per argomento e alert proattivi per post** — post etichettati automaticamente per argomento;
  tassi di engagement e di incidenti per argomento; punteggio di rischio previsto dai pattern storici quando
  viene pubblicato un nuovo post.

---

## [1.5.0] — 2026-05-29
### Added
- **Whataboutism detection (PRO)** — rilevamento della fallacia retorica di
  deflessione ("e allora le foibe?", "ma X ha fatto peggio?") con bozza di
  risposta editoriale che riporta in-topic, parallelo al fact-check ma senza
  ricerca web. Auto-pubblicazione sopra soglia (default `0.95`) con verifica
  fredda di una seconda call Sonnet; sotto soglia → coda umana con draft
  pronto. Nuovi campi su `moderation_log`: `ai_whataboutism_suggested`,
  `ai_whataboutism_draft`, `ai_whataboutism_confidence`,
  `ai_whataboutism_latency_ms`. Nuovo `final_action` value
  `auto_whataboutism_replied`. Toggle per-pagina `whataboutism_enabled`.
  Setting globale `whataboutism_auto_publish_threshold`. Collision policy:
  se anche fact-check è attivo, fact-check ha priorità e whataboutism va a
  revisione umana senza auto-publish.
- **AI signal badges nei commenti approvati e nascosti** — chip dedicati
  ("🔍 Fact-check", "↩️ Whataboutism") indipendenti dalla decisione finale,
  per vedere COSA aveva segnalato l'AI anche dopo override umano.
- **Filtro per signals AI** — query param `signal` su `/api/comments/approved`,
  `/api/comments/hidden`, `/api/bans/comments`. Filter bar nelle 2 schermate
  combinabile con il filtro `decided_by`.
- **Filtro per categoria AI** — query param `category` (con
  `JSON_CONTAINS` sanitized) e dropdown UI popolato da `CAT_LABELS`.
- **Chip colorati per-categoria** — palette tematica (truffe rossi, spam
  arancio, odio magenta, disinformazione viola) via nuovo helper
  `categoryChip(cat)` in `config.js`. Refactor di 9 chiamate.
- **Contatore Sonnet sub-calls** — nuova metrica `sonnet_subcalls`
  (fact_check + whataboutism) in `/api/stats`. Cattura le call Sonnet che
  NON aggiornano lo stage del log perché parte di flussi sub-pipeline.
- **Pro wall counter** — la schermata Segnalazioni lockata mostra il numero
  di segnalazioni accumulate via `loadStats()`. Indica "safety preservata
  → Pro per gestirle".
- **Hidden queue include reportable in attesa** — i commenti
  `escalated_reportable` appaiono ora anche nella schermata Commenti
  nascosti, marcati con badge "⏳ in attesa valutazione legale" distinto
  dal generico "⚠️ segnalabile".
- **Badge decider esplicito** — quando manca human_user_id, il chip mostra
  "Nascosto dall'AI" (era vuoto).

### Changed
- **Pro/Free alignment** — `reportable_queue` e `advanced_stats` ora sono
  feature Pro effettivamente gated dal license server (prima erano dichiarate
  Pro nella landing ma libere nel codice). UI nasconde via Pro wall.
- **Stats split** — `/api/stats` ora restituisce counters base sempre, e
  i campi chart (`by_stage`, `by_ai_decision`, `sonnet_subcalls`, 30d trends)
  solo con feature `advanced_stats`.
- **Landing pricing card unificate** — 3 card (Free / Pro / Advanced) con
  stessa anatomia: label → price → period → desc → divider → features
  → soon → divider → CTA. Padding ridotto, separator gradient per piano.
- **Pricing Advanced** — €29.90/mese o €299/anno (sconto annuale 17%).
  Risponde al toggle billing insieme a Pro.
- **Slack/email + Instagram** spostate da "Pro Coming soon" a "Community
  Coming soon". Razionale: utility base, non gating editoriale.
- **README + landing** — Pro/Free distinct sections; Newsroom rinominato
  Advanced ovunque; license feature keys NON pubblicate in docs pubblici
  (rimangono solo in `LicenseService::KNOWN_FEATURES`).
- **URL nei reply** — rimossi gli avvisi "no link" dai prompt fact-check e
  whataboutism + dalla UI dei modal: Facebook accetta link nei reply Pagina.
- **Tracking commit identity** — git config locale corretto a
  `checco83casali <checco83@gmail.com>` (era misto con global config aziendale).

### Fixed
- **Stats `by_stage` rotto** — il cast `(array)` su Illuminate Collection
  esponeva proprietà interne (`*items`, `*escapeWhenCastingToString`) come
  chiavi nel JSON, mascherando i dati reali. Sostituito con `->all()` +
  `array_map('intval')`. Stesso fix preventivo su `by_ai_decision`.
- **Prezzi invisibili nella landing** — selettore CSS `.plan-price span`
  schiacciava anche `<span id="price-display">` e `<span id="adv-price-display">`
  che contengono il prezzo intero su Pro/Advanced. Ristretto a `.price-suffix`.

### Migration required
- **`002_whataboutism.sql`** — ALTER su `moderation_log` (+4 colonne whataboutism),
  `page_settings` (+toggle), `app_settings` (+threshold). Da eseguire una
  sola volta su installazioni esistenti.

---

## [1.0.0] — 2025-01-01

### Added
- **Pipeline di moderazione AI**: Claude Haiku → Sonnet → escalation umana
- **Integrazione Meta Graph API**: webhook delle pagine Facebook, acquisizione ed eliminazione dei commenti
- **Autenticazione OAuth2**: Google, Meta (Facebook), Microsoft
- **Sistema di ban**: ban a livello di commento e di utente con tracciamento della recidiva (temporaneo → permanente)
- **Gestione delle policy**: system prompt versionati, una sola policy attiva alla volta
- **Coda di revisione umana**: dashboard con priorità e contesto AI per ogni commento
- **Dashboard admin**: SPA a tema scuro (HTML/JS, senza framework)
- **Widget incorporabile**: `connect.js` per collegare la pagina Facebook
- **Installer da riga di comando**: `install.php` con configurazione guidata
- **Audit trail completo**: ogni decisione AI e umana registrata con modello, confidenza, latenza
- **Export dei dati per l'apprendimento**: decisioni di ban umane disponibili come dati strutturati per affinare la policy
- **Licenza MIT**

[Unreleased]: https://github.com/checco83casali/social-moderation-hub/compare/v2.0.1...HEAD
[2.0.1]: https://github.com/checco83casali/social-moderation-hub/compare/v2.0.0...v2.0.1
[2.0.0]: https://github.com/checco83casali/social-moderation-hub/compare/v1.6.0...v2.0.0
[1.6.0]: https://github.com/checco83casali/social-moderation-hub/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/checco83casali/social-moderation-hub/compare/v1.0.0...v1.5.0
[1.0.0]: https://github.com/checco83casali/social-moderation-hub/releases/tag/v1.0.0
