# Gestión de Permisos y Propiedad

Los permisos deciden dos cosas: que la aplicación pueda escribir sus registros, su caché y las subidas, y que nadie más del
servidor pueda leer lo privado. **Un guion los deja como deben**; esta página dice cómo se lanza y qué deja.

## Primero: ¿con qué usuario corre la web?

Hay dos casos, y los permisos que tocan son distintos:

| Caso | Dónde se da | Cómo quedan las carpetas en las que se escribe |
| :--- | :--- | :--- |
| La web corre **con el dueño de los archivos** | HestiaCP y la mayoría de los paneles | `755`, y los archivos `644` |
| La web corre **con otro usuario** (`www-data`, por ejemplo) | Un equipo de desarrollo, un Apache instalado a mano | `2775`, y los archivos `664`, con el grupo de la web |

El guion lo averigua solo, por una marca que deja la web al abrir el sitio, y lo dice antes de cambiar nada. Si el sitio no se
ha abierto nunca, ábrelo una vez en el navegador o dilo con una opción: `--same-user` en el primer caso,
`--web-group=<grupo>` en el segundo.

El `2` de `2775` es el bit **setgid**: lo que nace dentro hereda el grupo de la carpeta. Así, lo que crea la web lo puede
cambiar también quien desarrolla, y al revés.

## Lanzar el guion

### En un equipo de desarrollo

Con la cuenta dueña del proyecto, **no como root**, desde la raíz del repositorio:

```bash
bash permissions-and-property.sh --check    # solo dice qué cambiaría
bash permissions-and-property.sh            # lo enseña, pide confirmación y lo hace
```

Si hay que cambiar dueños o grupos, usa `sudo` y te pedirá la contraseña. En una instalación recién hecha, que la web no ha
abierto todavía, dile el grupo del servidor web:

```bash
bash permissions-and-property.sh --web-group=www-data
```

### En un servidor

Lo lanza **root**, y siempre **desde el paquete de la versión, descomprimido fuera del sitio**. Nunca el guion que hay dentro
del sitio, ni una copia suya: root solo debe ejecutar lo que ha puesto root.

1. Sube el paquete de la versión (el zip) a `/root` y descomprímelo ahí:

    ```bash
    unzip -q /root/<paquete>.zip -d /root/<carpeta>
    chown -R root:root /root/<carpeta> && chmod -R go-w /root/<carpeta>
    ```

2. Mira qué cambiaría, con la ruta de la carpeta pública del sitio:

    ```bash
    bash /root/<carpeta>/permissions-and-property.sh /home/<usuario>/web/<dominio>/public_html --check
    ```

3. Si es lo que esperas, lánzalo sin `--check`. Enseña lo mismo y pide confirmación.

Si el paquete solo trae `src/`, el guion es `/root/<carpeta>/src/permissions.sh`: es el mismo, byte a byte.

!!! info
    Si el dueño de la carpeta del sitio es root por error, dile de quién tiene que ser: `--user=<usuario>`.

### Cuándo hace falta

- Al instalar, y al actualizar si las notas de la versión lo piden.
- Cuando la pantalla **Salud de la instalación** avisa en «Carpetas».
- Después de restaurar una copia o de mover el sitio de servidor.

En HestiaCP el sitio funciona sin lanzarlo. Lo que añade ahí es cerrar lo privado, y conviene hacerlo.

### Si no termina

El guion nunca dice que terminó si algo no quedó. Lo dice al final y con su código de salida:

| Salida | Qué significa |
| :--- | :--- |
| `0` | Todo está como debe |
| `1` | No se terminó. Dice qué falta y, cuando se arregla con una orden, la da entera para copiarla. Se hace y se vuelve a lanzar |
| `2` | Una opción no vale |
| `3` | Solo con `--check`: hay cosas por cambiar |

Lo que esté montado dentro del sitio (otro disco, una carpeta de red) no lo toca: lo dice y sale con `1`. Ajústalo donde esté.

!!! info
    Al cerrar una carpeta, nginx puede seguir entregando hasta un minuto lo que acababa de servir, por su caché. Recargarlo lo
    corta.

## Qué deja

| | La web con el dueño | La web con otro usuario |
| :--- | :--- | :--- |
| Dueño y grupo | `usuario:usuario` | `usuario:grupo de la web` |
| La carpeta del sitio | `usuario:www-data` | `usuario:grupo de la web` |
| Carpetas y archivos | `755` y `644` | `755` y `644` |
| Donde se escribe (`writable-dirs.txt`) | `755` y `644` | `2775` y `664` |
| Lo privado (`private-paths.txt`) | `700` y `600` | `2770` y `660` (`640` lo que la web solo lee) |
| La carpeta de claves | `700` y `600` | `2770` y `640` |

Además crea las carpetas de `writable-dirs.txt` que falten, y la de claves si no hay ninguna.

Un archivo ejecutable pierde ese permiso, salvo el propio guion y los que git tenga como ejecutables. Como root no se consulta
git.

## Las dos listas

Viven en `src/app/config/`, con una ruta por línea, relativa a `src/`. Las líneas en blanco y las que empiezan por `#` se
ignoran. Las leen el guion y la pantalla **Salud de la instalación**: una carpeta nueva de tu proyecto se añade ahí, nunca en
el guion.

### Donde se escribe: `writable-dirs.txt`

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

### Lo que solo lee la aplicación: `private-paths.txt`

Registros, caché, temporales, volcados, respaldos, las dos carpetas de idiomas que genera la aplicación y la configuración de la
base de datos. Se cierran también al servidor que entrega los estáticos.

Si tu proyecto guarda algo que nadie debe descargar, añade su carpeta:

```text
app/config/mi-carpeta-privada
only-close:app/config/mi-archivo.php
```

Con `only-close:` delante, el guion **solo cierra**: nunca deja una entrada más abierta de lo que estaba. Es lo que conviene
para un archivo con una contraseña. Si la web no lo puede leer, el guion lo dice y da la orden para arreglarlo.

No pongas ahí nada que el navegador tenga que pedir directamente, como una hoja de estilos o una imagen pública: dejaría de
verse.

## Las carpetas que crea la aplicación

El guion decide quién escribe, y la aplicación copia lo que ve: una carpeta nueva nace con los permisos de la que la
contiene, sin escritura para otros. Dentro de una en `2775`, nace en `2775` y con su mismo grupo; dentro de una en `700`, nace en
`700`; dentro de una en `755`, en `755` y con el grupo de quien la crea: el grupo solo se hereda si la de arriba lleva setgid. Una
que ya existe no se toca.

- **Tras actualizar desde una versión en la que nacían en `755`**, y si la web corre con otro usuario, pasa una vez el guion: las
  viejas no cambian solas, y lo nuevo de dentro las copia.
- **Una orden de la terminal lanzada como root crea sus archivos como el dueño de la aplicación** (ver
  [Lanzada como root](terminal.md#lanzada-como-root)). Lo que ya dejó root en una versión anterior no cambia solo: el guion se lo
  devuelve al dueño del sitio.
- **En un módulo propio**, en vez de `mkdir()`:

```php
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;

if (!InheritedDirectory::create(basepath('statics/uploads/mi-modulo/123'))) {
    //No se pudo crear: decide qué hacer.
}
```

!!! info
    Nunca uses `777`. Si algo no se puede escribir, el guion lo arregla sin abrirlo a todo el servidor.

## Para quien mantiene el framework

- Se edita `permissions-and-property.sh`, en la raíz. `src/permissions.sh` es su **copia idéntica**, la que viaja dentro del
  sitio: se rehace con `cp permissions-and-property.sh src/permissions.sh`, y `bin/cli verify-integrity` falla si difieren.
- Un texto que mande a una persona a lanzar el guion usa `Terminal\InstallationCommands::permissions()`, que escribe la orden
  que vale en esa instalación, y `permissionsNeedRoot()`, que dice si la lanza root.
- Su suite es `core/permissions-script`. Nunca usa el `sudo` de verdad; lo que solo se puede probar como root se prueba en una
  máquina virtual.
- Pide `util-linux` 2.33 o posterior. No se ha probado en btrfs, NFS, contenedores LXC ni bash 4.4.
