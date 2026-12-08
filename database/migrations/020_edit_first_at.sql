-- Prima modifica in attesa di rianalisi: limita quanto le modifiche successive possono rimandarla.
ALTER TABLE `comments`
    ADD COLUMN `edit_first_at` DATETIME NULL;
