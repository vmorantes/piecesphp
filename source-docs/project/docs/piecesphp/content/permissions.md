# Gestión de Permisos y Propiedad

Una correcta configuración de permisos es fundamental tanto para la seguridad como para el funcionamiento operativo del framework (logs, caché, subidas de archivos).

## Conceptos Generales

En sistemas Linux, PiecesPHP suele operar en dos contextos:
1. **Usuario de Ejecución (PHP):** El usuario bajo el cual corre el proceso PHP (ej. `www-data` en instalaciones estándar o el nombre del usuario en paneles como HestiaCP).
2. **Grupo del Servidor Web:** Generalmente `www-data`, necesario para que Apache/Nginx pueda leer archivos estáticos.

### El bit SetGID (2)

Utilizamos el bit **SetGID** en los directorios de escritura. Esto asegura que cualquier archivo creado por PHP herede automáticamente el grupo del directorio padre, evitando problemas de permisos cuando un desarrollador intenta manipular archivos creados por el sistema (o viceversa).

---

## Estructura Recomendada

### Permisos Base
- **Directorios:** `755` (rwxr-xr-x)
- **Archivos:** `644` (rw-r--r--)

### Directorios de Escritura (Recomendado: `2775` / `664`)
Las siguientes rutas requieren permisos de escritura para el funcionamiento del framework:

| Ruta | Descripción |
| :--- | :--- |
| `app/logs` | Registros de errores y depuración. |
| `app/cache` | Archivos temporales de caché de rutas, vistas, etc. |
| `app/lang/dynamic-translations` | Las traducciones automáticas, como datos (JSON). Ningún `.php` se carga desde aquí. |
| `app/lang/missing-lang-messages` | Registro de etiquetas de idioma faltantes. |
| `tmp` | Archivos temporales generales. |
| `dumps` | Volcados de base de datos o exportaciones. |
| `statics/uploads` | Archivos subidos por los usuarios. |
| `statics/css` | Solo si se compila SASS en el servidor. |
| `statics/server-delegated` | Archivos gestionados por lógica interna. |
| `statics/images` | Imágenes que la aplicación escribe (por ejemplo, el logo de los correos, `mailing-logo.png`). |
| `statics/filemanager` | Archivos del gestor de archivos. |
| `statics/login-and-recovery/images` | Imágenes de la pantalla de acceso y recuperación. |

Es la misma lista que aplica `permissions-and-property.sh`, en la raíz del repositorio (sobre `src/`).

Los dos guiones de permisos (`permissions-and-property.sh` y `src/permissions.sh`) se lanzan con bash, por su ruta:
`./permissions-and-property.sh` o `bash <ruta>/src/permissions.sh`. Antes de preguntar nada comprueban que su carpeta es
la de un proyecto PiecesPHP, y si no lo es, o si se lanzan de otra forma (con `sh`, por ejemplo), se detienen sin
cambiar nada.

### Las carpetas que crea la aplicación

El guion decide quién escribe, y la aplicación copia lo que ve: una carpeta nueva nace con los permisos de la que la
contiene, sin escritura para otros. Dentro de una en `2775`, nace en `2775` y con su mismo grupo; dentro de una en `755`, en
`755` y con el grupo de quien la crea: el grupo solo se hereda si la de arriba lleva setgid (el `2` de `2775`). Una que ya
existe no se toca.

- **Tras actualizar desde una versión en la que nacían en `755`**, pasa una vez el guion de permisos: las viejas no cambian
  solas, y lo nuevo de dentro las copia.
- **Una orden de la terminal lanzada como root crea sus archivos como el dueño de la aplicación** (ver
  [Lanzada como root](terminal.md#lanzada-como-root)). Lo que ya dejó root en una versión anterior no cambia solo: devuélvelo al
  usuario del sitio.
- **En un módulo propio**, en vez de `mkdir()`:

```php
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

if (!InheritedDirectory::create(basepath('statics/uploads/mi-modulo/123'))) {
    //No se pudo crear: decide qué hacer.
}
```

---

## Script de Ajuste Automatizado (Ejemplo para HestiaCP)

Si te encuentras en un entorno con **HestiaCP**, puedes usar este script para realizar un ajuste inicial completo:

```bash
# Establecer variables utilitarias
export HESTIA_CP_USER=[USER]
export HESTIA_CP_DOMAIN=[WEB]
export APACHE_USER=www-data
```

```bash
# Moverse a carpeta pública
cd /home/"$HESTIA_CP_USER"/web/"$HESTIA_CP_DOMAIN"/public_html

# Ajustes de propiedad (en public_html, HestiaCP)
echo -e "\n[+] Estableciendo propiedad..."
sudo chown -R "$HESTIA_CP_USER":"$APACHE_USER" .

# Permisos restrictivos generales
echo -e "\n[+] Estableciendo permisos generales..."
find . -type d -exec chmod 755 {} \; # 755: Propietario (lectura, escritura, ejecución), Grupo (lectura, ejecución), Otros (lectura, ejecución)
find . -type f -exec chmod 644 {} \; # 644: Propietario (lectura, escritura), Grupo (lectura), Otros (lectura)

# Directorios de aplicación que requieren permisos de escritura
echo -e "\n[+] Estableciendo permisos para directorios de aplicación que requieren permisos de escritura..."

#La lista vive en app/config/writable-dirs.txt (relativa a src/): la leen los dos guiones y la Salud de la instalación.
mapfile -t WRITABLE_DIRS < <(grep -v -e '^#' -e '^[[:space:]]*$' "app/config/writable-dirs.txt")

for dir in "${WRITABLE_DIRS[@]}"; do
    if [ -d "$dir" ]; then
        # Directorios
        find "$dir" -type d -exec chmod 2775 {} \;
        # Archivos
        find "$dir" -type f -exec chmod 664 {} \;
    fi
done
```

**Las carpetas escribibles se declaran en un solo sitio**: `src/app/config/writable-dirs.txt`, una ruta por línea,
relativa a `src/` (las líneas en blanco y las que empiezan por `#` se ignoran). La leen `permissions-and-property.sh`,
`src/permissions.sh` y la pantalla **Salud de la instalación**, que dice si cada una se puede escribir. Una carpeta
nueva que deba escribirse se añade ahí, no en los guiones.

!!! info
    Nunca utilices `777` en entornos de producción. El uso de SetGID y una correcta gestión de grupos (`www-data`) es la forma profesional y segura de manejar la escritura.
