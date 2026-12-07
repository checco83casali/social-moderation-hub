-- Commenti nascosti poi modificati dall'autore: restano nascosti e vanno rivisti da un moderatore.
-- previous_content è il testo che era stato moderato; modified_ai il parere (solo indicativo) sul nuovo.
ALTER TABLE `comments`
    ADD COLUMN `modified_at` DATETIME NULL,
    ADD COLUMN `previous_content` TEXT NULL,
    ADD COLUMN `modified_ai` TEXT NULL,
    ADD COLUMN `modified_ai_at` DATETIME NULL;
