-- violation_counted: 1 se il commento ha aumentato il contatore violazioni del suo autore.
-- Il ripristino scala il contatore solo in quel caso.
ALTER TABLE `comments`
    ADD COLUMN `violation_counted` TINYINT(1) NOT NULL DEFAULT 0;

-- Storico: erano contati i commenti nascosti, tranne le segnalazioni dell'AI mai nascoste da un
-- moderatore (quelle non aumentavano il contatore, e non vengono aggiunte a posteriori).
UPDATE `comments`
SET `violation_counted` = 1
WHERE `status` IN ('hidden', 'hidden_reportable', 'appeal_pending', 'removed', 'reported_legal')
  AND COALESCE(`is_dev`, 0) = 0
  AND (
    NOT EXISTS (
      SELECT 1 FROM `moderation_log` AS a
      WHERE a.`comment_id` = `comments`.`id` AND a.`ai_decision` = 'reportable'
        AND COALESCE(a.`ai_model`, '') <> 'cache:duplicate'
    )
    OR EXISTS (
      SELECT 1 FROM `moderation_log` AS r
      WHERE r.`comment_id` = `comments`.`id` AND r.`final_action` = 'hidden'
        AND r.`human_note` LIKE 'Rianalisi dopo modifica%'
    )
    OR EXISTS (
      SELECT 1 FROM `moderation_log` AS h
      WHERE h.`comment_id` = `comments`.`id` AND h.`human_decision` = 'hide'
        AND COALESCE(h.`human_note`, '') NOT LIKE 'Appeal rejected:%'
    )
  );
