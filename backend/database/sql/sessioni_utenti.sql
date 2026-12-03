-- ============================================================================
-- Sessioni degli utenti (pagina "La giornata") — schema database
--
-- Equivalente SQL della migration create_user_sessions_table.php.
-- Da eseguire UNA sola volta (es. phpMyAdmin di Plesk). L'ordine rispetto al
-- caricamento del backend non conta: senza tabella l'app funziona e scrive
-- l'errore nel log. Fare prima un backup (Esporta) del database.
--
-- Rollback (le sessioni registrate vanno perse):
--   DROP TABLE `user_sessions`;
--
-- @created 2026-12-03
-- ============================================================================

-- Una riga per token di accesso. token_hash = SHA-256 del token (il token non
-- viene salvato). remember: 1 "Ricordami", 0 senza, NULL campo assente o sessione
-- ripresa. resumed = 1: token già in uso prima del tracciamento. Nessuna FK:
-- nome e ruolo sono copiati e la riga resta anche se l'utente viene eliminato.
CREATE TABLE `user_sessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `token_hash` char(64) NOT NULL,
  `user_id` bigint unsigned NOT NULL,
  `user_name` varchar(255) NULL,
  `user_role` varchar(20) NULL,
  `started_at` datetime NOT NULL,
  `last_activity_at` datetime NOT NULL,
  `ended_at` datetime NULL,
  `expires_at` datetime NULL,
  `remember` tinyint(1) NULL,
  `resumed` tinyint(1) NOT NULL DEFAULT 0,
  `ip` varchar(45) NULL,
  `user_agent` varchar(250) NULL,
  UNIQUE KEY `user_sessions_token_hash_unique` (`token_hash`),
  KEY `user_sessions_user_id_index` (`user_id`),
  KEY `user_sessions_started_at_index` (`started_at`),
  KEY `user_sessions_last_activity_at_index` (`last_activity_at`)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
