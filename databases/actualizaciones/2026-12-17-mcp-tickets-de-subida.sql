-- Los tickets de subida de la entrada externa del MCP (ADR 0102): una acción con archivos pedida por una clave de API
-- espera aquí, con sus argumentos ya validados, hasta que llegan los archivos (POST mcp/upload). De un solo uso y con
-- caducidad; del secreto solo se guarda su sha256. Va después de `2026-12-09-claves-mcp.sql`, que crea la tabla de las
-- claves.
--
-- Para INSTALACIONES QUE YA EXISTEN: la tabla viene también en `piecesphp_structure.sql` desde el 2026-12-17. Lo de
-- abajo es lo que emite
--
--     bin/cli scheme-create module=PiecesPHP/Mcp
--
-- más lo que el generador no emite y se añade a mano: los índices únicos de `ticketId` (por él pregunta
-- mcp_upload_status) y de `tokenHash` (por él se busca el ticket al subir), el índice de los vivos por clave, y los
-- nombres y el borrado en cascada de las claves foráneas de `apiKey` y `owner` (si se borra la clave o el usuario, sus
-- tickets se van con ellos).
--
-- Es UN paso y no hay tarea que ejecutar después. Sin esta tabla el resto del MCP sigue funcionando; las herramientas que
-- llevan archivos no se ofrecen a los programas externos.

CREATE TABLE IF NOT EXISTS `pcsphp_mcp_upload_tickets`(
	`id` bigint NOT NULL AUTO_INCREMENT,
	`ticketId` varchar(32) COLLATE utf8mb4_bin NOT NULL,
	`tokenHash` varchar(64) COLLATE utf8mb4_bin NOT NULL,
	`apiKey` bigint NOT NULL,
	`owner` bigint NOT NULL,
	`tool` varchar(64) COLLATE utf8mb4_bin NOT NULL,
	`arguments` longtext COLLATE utf8mb4_bin NOT NULL,
	`createdAt` datetime NOT NULL,
	`expiresAt` datetime NOT NULL,
	`consumedAt` datetime,
	PRIMARY KEY (`id`),
	UNIQUE KEY `ticketId` (`ticketId`),
	UNIQUE KEY `tokenHash` (`tokenHash`),
	KEY `liveByKey` (`apiKey`, `consumedAt`, `expiresAt`),
	KEY `owner` (`owner`),
	CONSTRAINT `pcsphp_mcp_upload_tickets_ibfk_1` FOREIGN KEY (`apiKey`) REFERENCES `pcsphp_mcp_api_keys` (`id`) ON DELETE CASCADE,
	CONSTRAINT `pcsphp_mcp_upload_tickets_ibfk_2` FOREIGN KEY (`owner`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
