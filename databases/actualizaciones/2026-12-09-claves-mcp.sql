-- Las claves de API con las que un programa externo consulta el MCP de la plataforma (ADR 0097, entrada externa).
--
-- Para INSTALACIONES QUE YA EXISTEN: la tabla viene también en `piecesphp_structure.sql` desde el 2026-12-09. Lo de
-- abajo es lo que emite
--
--     bin/cli scheme-create module=PiecesPHP/Mcp
--
-- más lo que el generador no emite y se añade a mano: el índice único de `selector` (por él se busca la clave), los
-- índices y los nombres de las claves foráneas, y el borrado en cascada de la de `owner` (si se borra un usuario, sus
-- claves se van con él).
--
-- Es UN paso y no hay tarea que ejecutar después. Sin esta tabla el resto del framework sigue funcionando; la entrada
-- externa del MCP no acepta ninguna clave y root ve un aviso en el panel.

CREATE TABLE IF NOT EXISTS `pcsphp_mcp_api_keys`(
	`id` bigint NOT NULL AUTO_INCREMENT,
	`owner` bigint NOT NULL,
	`label` varchar(100) COLLATE utf8mb4_bin NOT NULL,
	`selector` varchar(16) COLLATE utf8mb4_bin NOT NULL,
	`verifierHash` varchar(64) COLLATE utf8mb4_bin NOT NULL,
	`tools` longtext COLLATE utf8mb4_bin NOT NULL,
	`createdAt` datetime NOT NULL,
	`createdBy` bigint NOT NULL,
	`expiresAt` datetime,
	`revokedAt` datetime,
	`revokedBy` bigint,
	`lastUsedAt` datetime,
	`lastUsedIp` varchar(45) COLLATE utf8mb4_bin,
	`meta` longtext COLLATE utf8mb4_bin,
	PRIMARY KEY (`id`),
	UNIQUE KEY `selector` (`selector`),
	KEY `owner` (`owner`),
	KEY `createdBy` (`createdBy`),
	KEY `revokedBy` (`revokedBy`),
	CONSTRAINT `pcsphp_mcp_api_keys_ibfk_1` FOREIGN KEY (`owner`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE,
	CONSTRAINT `pcsphp_mcp_api_keys_ibfk_2` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`),
	CONSTRAINT `pcsphp_mcp_api_keys_ibfk_3` FOREIGN KEY (`revokedBy`) REFERENCES `pcsphp_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
