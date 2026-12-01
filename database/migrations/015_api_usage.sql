-- Consumi dell'API Anthropic: una riga per risposta, con i token restituiti dall'API e il
-- costo stimato al momento della chiamata. Nessun testo, commento o dato personale.
CREATE TABLE IF NOT EXISTS `api_usage` (
    `id`                 BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `call_type`          VARCHAR(32) NOT NULL COMMENT 'moderation_fast, moderation_deep, fact_check, ...',
    `model`              VARCHAR(64) NOT NULL,
    `input_tokens`       INT UNSIGNED NOT NULL DEFAULT 0,
    `output_tokens`      INT UNSIGNED NOT NULL DEFAULT 0,
    `cache_write_tokens` INT UNSIGNED NOT NULL DEFAULT 0,
    `cache_read_tokens`  INT UNSIGNED NOT NULL DEFAULT 0,
    `web_searches`       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `cost_usd`           DECIMAL(12,6) NULL COMMENT 'Stima; NULL se il modello non è nel listino',
    `created_at`         DATETIME NOT NULL,
    INDEX `idx_api_usage_created` (`created_at`, `call_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
