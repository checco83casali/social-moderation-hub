-- Rimuove l'impostazione inutilizzata `whataboutism_auto_publish_threshold`:
-- il whataboutism non si pubblica mai da solo (la bozza va sempre a una persona).
-- Idempotente: se la riga non c'è non fa nulla.
DELETE FROM `app_settings` WHERE `key` = 'whataboutism_auto_publish_threshold';
