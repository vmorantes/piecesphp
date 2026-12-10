-- Las peticiones servidas por cada clave de API del MCP, por minuto y por día: con ellas la entrada externa aplica sus
-- topes (ADR 0097, entrada externa). Va después de `2026-12-09-claves-mcp.sql`, que crea la tabla de las claves.
--
-- Para INSTALACIONES QUE YA EXISTEN: la tabla viene también en `piecesphp_structure.sql` desde el 2026-12-09. Lo de
-- abajo es lo que emite
--
--     bin/cli scheme-create module=PiecesPHP/Mcp
--
-- más lo que el generador no emite y se añade a mano: el índice único de (`keyId`, `period`, `periodStart`), una fila
-- por clave y franja, que es la que se suma; el índice de (`period`, `periodStart`), con el que se borran las franjas
-- viejas; y el nombre y el borrado en cascada de la clave foránea de `keyId` (si se borra una clave, su cuenta se va
-- con ella).
--
-- Es UN paso y no hay tarea que ejecutar después. Sin esta tabla la entrada externa del MCP no sirve ninguna petición
-- (no puede contar los topes) y root ve un aviso en el panel.

CREATE TABLE IF NOT EXISTS `pcsphp_mcp_api_key_usage`(
	`id` bigint NOT NULL AUTO_INCREMENT,
	`keyId` bigint NOT NULL,
	`period` varchar(8) COLLATE utf8mb4_bin NOT NULL,
	`periodStart` datetime NOT NULL,
	`calls` int NOT NULL,
	PRIMARY KEY (`id`),
	UNIQUE KEY `keyPeriod` (`keyId`, `period`, `periodStart`),
	KEY `periodStart` (`period`, `periodStart`),
	CONSTRAINT `pcsphp_mcp_api_key_usage_ibfk_1` FOREIGN KEY (`keyId`) REFERENCES `pcsphp_mcp_api_keys` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
