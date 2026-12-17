-- Lo que un usuario tenía al cambiar de tipo (H184, fase 2, decisión 3a): root cambia el tipo desde el panel y lo del
-- tipo viejo queda archivado aquí, una fila por cambio.
--
-- Para INSTALACIONES QUE YA EXISTEN: la tabla viene también en `piecesphp_structure.sql` desde el 2026-12-14. Lo de
-- abajo es lo que emite
--
--     bin/cli scheme-create module=PiecesPHP/UserSystem
--
-- (solo su bloque de `user_type_archive`), más lo que el generador no emite y se añade a mano: los índices y los nombres
-- de las claves foráneas, el borrado en cascada de la de `user` (si se borra un usuario, su archivo se va con él) y el
-- SET NULL de la de `archivedBy`.
--
-- Es UN paso y no hay tarea que ejecutar después. Sin esta tabla, el cambio de tipo falla sin cambiar nada (va en una
-- transacción) y el resto del framework sigue funcionando.

CREATE TABLE IF NOT EXISTS `user_type_archive`(
	`id` bigint NOT NULL AUTO_INCREMENT,
	`user` bigint NOT NULL,
	`fromType` int NOT NULL,
	`toType` int NOT NULL,
	`archivedAt` datetime NOT NULL,
	`archivedBy` bigint,
	`payload` longtext COLLATE utf8mb4_bin NOT NULL,
	`restoredAt` datetime,
	PRIMARY KEY (`id`),
	KEY `user` (`user`),
	KEY `archivedBy` (`archivedBy`),
	CONSTRAINT `user_type_archive_ibfk_1` FOREIGN KEY (`user`) REFERENCES `pcsphp_users` (`id`) ON DELETE CASCADE,
	CONSTRAINT `user_type_archive_ibfk_2` FOREIGN KEY (`archivedBy`) REFERENCES `pcsphp_users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
