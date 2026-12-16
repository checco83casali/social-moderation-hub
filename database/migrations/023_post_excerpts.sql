-- Inizio del testo del post (massimo 400 caratteri), mostrato ai moderatori accanto ai
-- commenti in coda di revisione. Testo pubblico della pagina, non dati dei commentatori.
-- Indipendente dalla licenza e dal riassunto AI di post_contexts. Una riga per post.
-- Il numero di parole mostrato si regola con l'impostazione queue_post_excerpt_words.
CREATE TABLE IF NOT EXISTS `post_excerpts` (
    `id`               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `page_id`          INT UNSIGNED NOT NULL,
    `platform_post_id` VARCHAR(128) NOT NULL,
    `excerpt`          VARCHAR(500) NULL COMMENT 'Testo del post già ridotto, senza HTML',
    `status`           VARCHAR(10) NOT NULL DEFAULT 'ready' COMMENT 'ready | empty | failed | pending (lettura in corso)',
    `fetched_at`       DATETIME NOT NULL,
    `created_at`       DATETIME NOT NULL,
    `updated_at`       DATETIME NOT NULL,
    UNIQUE KEY `uniq_post_excerpt_post` (`platform_post_id`),
    INDEX `idx_post_excerpt_updated` (`updated_at`),
    FOREIGN KEY (`page_id`) REFERENCES `connected_pages`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
