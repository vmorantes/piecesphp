-- Las claves de API del MCP sobreviven al borrado de quien las emitió o revocó: esa columna pasa a NULL (ADR 0097).
--
-- Antes, borrar de la base a quien emitió o revocó una clave de otro usuario fallaba por la clave foránea. Las claves
-- del dueño ya se iban con él (ON DELETE CASCADE de `owner`, que no cambia).
--
-- Para INSTALACIONES QUE YA EXISTEN y ya aplicaron `2026-12-09-claves-mcp.sql`: sin esa tabla este archivo falla en el
-- PASO 1. Una instalación nueva no lo necesita: `piecesphp_structure.sql` ya trae las columnas y las claves así.
--
-- Son DOS pasos, y se pueden aplicar con la aplicación en marcha. Van separados porque quitar y volver a poner una
-- clave foránea con el MISMO nombre en una sola sentencia no lo aceptan todas las versiones de MySQL y MariaDB.

-- PASO 1. Fuera las dos claves foráneas sin acción, y `createdBy` admite NULL. Los índices `createdBy` y `revokedBy` se
-- quedan: los usa la clave foránea del paso 2.
ALTER TABLE `pcsphp_mcp_api_keys`
  DROP FOREIGN KEY `pcsphp_mcp_api_keys_ibfk_2`,
  DROP FOREIGN KEY `pcsphp_mcp_api_keys_ibfk_3`,
  MODIFY `createdBy` bigint DEFAULT NULL;

-- PASO 2. Las mismas claves foráneas, con el mismo nombre y ON DELETE SET NULL.
ALTER TABLE `pcsphp_mcp_api_keys`
  ADD CONSTRAINT `pcsphp_mcp_api_keys_ibfk_2` FOREIGN KEY (`createdBy`) REFERENCES `pcsphp_users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `pcsphp_mcp_api_keys_ibfk_3` FOREIGN KEY (`revokedBy`) REFERENCES `pcsphp_users` (`id`) ON DELETE SET NULL;
