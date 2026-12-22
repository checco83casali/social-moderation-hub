-- Utenti taggati nel testo di un commento (solo profili personali), letti da Facebook con
-- `message_tags`: nome, id e posizione. Servono a sostituire i nomi con «[UTENTE_TAGGATO_N]»
-- nel testo inviato all'AI e mostrato in dashboard. Il testo originale resta in `content`.
-- NULL = nessun tag utente (o commento precedente a questa migrazione).
ALTER TABLE `comments`
    ADD COLUMN `message_tags` TEXT NULL AFTER `content`;
