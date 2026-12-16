-- Interruttore per pagina della revisione umana per critica editoriale
-- (commenti che criticano giornalisti o testata). 1 = attivo (come prima), 0 = spento su questa pagina.
-- Va applicata una sola volta (la applica da solo il runner delle migrazioni al deploy,
-- che la registra in schema_migrations); l'impostazione globale sta in app_settings
-- (`editorial_review_enabled`, assente = acceso) e non richiede migrazione.
ALTER TABLE `page_settings`
    ADD COLUMN `editorial_review_enabled` TINYINT(1) NOT NULL DEFAULT 1;
