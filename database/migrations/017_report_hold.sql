-- Protezione permanente delle segnalazioni: resta anche se il commento cambia stato (modifica
-- dell'autore, rivalutazione AI) e conserva il testo segnalato. La toglie solo un moderatore.
ALTER TABLE `comments`
    ADD COLUMN `reportable_at` DATETIME NULL,
    ADD COLUMN `reportable_content` TEXT NULL;

-- "Avvia iter di segnalazione" salva questi due valori, finora assenti dagli elenchi ammessi.
ALTER TABLE `moderation_log`
    MODIFY `human_decision` ENUM('allow','remove','hide','unhide','report_legal') NULL,
    MODIFY `final_action` ENUM('approved','removed','hidden','pending_human','comment_edited','auto_fact_checked','auto_whataboutism_replied','reported_legal') NOT NULL DEFAULT 'pending_human';

-- Segnalazioni che un ricorso precedente alla 016 aveva riportato tra i semplici nascosti.
UPDATE `comments`
   SET `reportable_at` = COALESCE(`processed_at`, `received_at`), `reportable_content` = `content`
 WHERE `status` IN ('hidden', 'appeal_pending')
   AND `content` <> '[anonymised]'
   AND `id` IN (SELECT `comment_id` FROM `appeal_records`)
   AND `id` IN (SELECT `comment_id` FROM `moderation_log` WHERE `ai_decision` = 'reportable');
