-- Stato del commento al momento del ricorso: serve a non perdere la classificazione
-- "segnalabile" (conservazione più lunga) mentre il ricorso è aperto o dopo il rigetto.
ALTER TABLE `appeal_records`
    ADD COLUMN `previous_status` VARCHAR(32) NULL;
