# Gestor de archivos

El gestor de archivos es [elFinder](https://github.com/Studio-42/elFinder): el cliente va en `src/statics/plugins/elfinder/` y el
conector, por Composer (`studio-42/elfinder`). Los dos tienen que ir en la misma versión. Lo monta
`PiecesPHP\FileManager\Controllers\FileManagerController`.

## Dos capas, dos interruptores

Las dos se declaran en `src/app/config/constants.php`, en «Gestor de archivos»:

| Constante | Apaga |
| :-- | :-- |
| `FILE_MANAGER_MODULE` | La pantalla del gestor: su vista y su conector (las de root) |
| `FILE_MANAGER_RICH_EDITOR_MODULE` | La capa del editor de textos: el explorador y la subida de imágenes del editor |

Son independientes. **Si tu `constants.php` no declara `FILE_MANAGER_RICH_EDITOR_MODULE`, vale lo mismo que
`FILE_MANAGER_MODULE`** (`src/app/core/module-constants-defaults.php`): quien apagó el gestor antes de que existieran las dos
capas no lo encuentra abierto a todos al actualizar. Con la capa del editor apagada, o sin permiso para ella, el editor no
ofrece ni el botón de imagen ni el del explorador. `bin/mcp module_off` dice qué rutas apaga cada una.

## Las dos rutas

| | Gestor general | Gestor del editor |
| :-- | :-- | :-- |
| Vista | `filemanager-admin-filemanager` | `filemanager-admin-filemanager-rich-editor` |
| Conector | `filemanager-admin-filemanager-configuration` | `filemanager-admin-filemanager-configuration-rich-editor` |
| Quién entra | Solo el usuario principal | **Todos los tipos de usuario** |
| Carpetas | `files`, `documents` y `statics/uploads`, con sus papeleras | `documents` y su papelera |
| Tipos que se suben | Todos | Lista cerrada (abajo) |
| Interruptor | `FILE_MANAGER_MODULE` | `FILE_MANAGER_RICH_EDITOR_MODULE` |
| Órdenes que ejecuta | `SCREEN_ALLOWED_COMMANDS` | Root, `EDITOR_ALLOWED_COMMANDS`; los demás, `EDITOR_CONTRIBUTOR_COMMANDS` |
| Nombres que acepta | Todos menos `NOT_ACCEPTED_EXTENSIONS` | Solo `EDITOR_ACCEPTED_EXTENSIONS` |
| Subir por dirección | Sí | No |

El editor de textos tiene dos botones que lo usan: **el de imagen** abre el selector de archivos del sistema y sube con el
conector del editor; **el de la carpeta** abre el explorador (la vista del editor) en una ventana, y lo elegido se inserta en
el texto (detrás de la imagen seleccionada, si hay una). Si cambias su configuración, prueba los dos desde el editor de una
publicación; el recorrido `bin/tools/recorridos/editor-subir-imagen.js` lo hace en la verificación.

## Las listas cerradas

Están en `FileManagerController`, y son la frontera de lo que cada conector acepta:

- **Órdenes**: cada conector ejecuta solo las de su lista (`SCREEN_ALLOWED_COMMANDS`; en el editor, `EDITOR_ALLOWED_COMMANDS` para root y `EDITOR_CONTRIBUTOR_COMMANDS` para los demás, según `SCREEN_ROLES`, una constante del framework); cualquier
  otra se responde como orden desconocida. **Una versión nueva de elFinder que traiga una orden nueva la deja fuera hasta
  que se escriba en la lista**: al actualizar elFinder, compara sus órdenes con las listas.
- **Nombres**: la pantalla rechaza en cualquier posición del nombre las extensiones de `NOT_ACCEPTED_EXTENSIONS` (las que un
  servidor web ejecuta o interpreta); el editor acepta solo las de `EDITOR_ACCEPTED_EXTENSIONS`, una por cada tipo que
  sube. Duplicar un archivo no le cambia la extensión.
- **Subida desde el editor**: el token de elFinder viaja en la cabecera `X-elFinder-CSRF` (el adaptador lo pide antes de la primera subida y lo
  renueva una vez si caduca); sin él, elFinder rechaza la subida. Si añades un cliente propio que suba al conector, haz lo
  mismo.

## Qué se puede subir por el editor

`FileManagerController::EDITOR_UPLOAD_ALLOWED`: JPEG, PNG, GIF, WebP, PDF, texto plano, CSV, los formatos de Office
(`.doc`, `.docx`, `.xls`, `.xlsx`, `.ppt`, `.pptx`), OpenDocument de texto y de hoja de cálculo, vídeo MP4 y WebM, y audio
MP3, Ogg y WAV.

**Decide el tipo detectado en el contenido, no la extensión.** Un `.jpg` con HTML dentro se rechaza. SVG, HTML y XML no
entran por esta ruta. Para ampliar la lista, añade el MIME tal como lo detecta el servidor: un `.wav`, por ejemplo, se
detecta como `audio/x-wav`, y por eso están los dos.

**Sin medir** con archivos reales: `.doc`, `.xls`, `.ppt` y `.mp3`. Si uno legítimo se rechaza, mira qué tipo detecta el
servidor y añádelo.

## Lo activo no se activa

Los archivos con contenido activo (SVG, HTML, XML) se sirven con cabeceras que impiden que se ejecuten al abrirlos. Por eso
`statics/filemanager/` lleva el mismo `.htaccess` que las subidas, escrito por `ProtectedUploads::writeDenyHtaccess()` al arrancar y al abrir el
conector. Lo ignora git.

- `.svg`, `.svgz`, `.html`, `.htm`, `.xhtml`, `.xml`, `.xsl` y `.xslt` salen con `Content-Security-Policy: sandbox`.
- Los mismos, salvo `.svg` y `.svgz`, salen además como descarga.
- Un `.svg` en una etiqueta `<img>` se sigue viendo.

## Limitaciones conocidas

- **Pide Apache con `mod_headers` y `AllowOverride`**. Con nginx ese `.htaccess` no aplica: pide esas cabeceras en tu
  configuración; sin medir en nginx.
- **La carpeta `documents` es común**: un usuario ve lo que subieron los demás en esa carpeta. Por eso, desde el editor, solo
  root crea carpetas, borra, renombra, mueve, duplica, redimensiona, copia o restaura; los demás suben y eligen
  (`EDITOR_CONTRIBUTOR_COMMANDS`; no se configura por tipo). Nadie reemplaza desde el editor, tampoco root: subir, pegar
  o restaurar con un nombre que ya existe lo guarda con otro (`foto-1.jpg` al subir, `foto 1.jpg` al pegar o restaurar), y una carpeta restaurada no se fusiona con
  otra del mismo nombre (sale `carpeta 1`).
- **El usuario principal no tiene lista cerrada de tipos**: su gestor ve las mismas carpetas y sube cualquier tipo, salvo
  los nombres de `NOT_ACCEPTED_EXTENSIONS`.
- **Desde el editor no se manda a la papelera ni se restaura un archivo cuya extensión no esté en su lista** (por ejemplo,
  uno que root subió desde la pantalla): se hace desde la pantalla del gestor.
- **No se puede subir un `.map`** (por ejemplo, `app.js.map`) en ninguna carpeta del gestor.
- **El diálogo de subida del editor sigue enseñando el campo de dirección**, aunque el conector rechaza subir por dirección.
- **`netmount`** (montar carpetas de red) está fuera de las dos listas de órdenes: no se ejecuta.
- **Un archivo de texto plano llamado `.jpg`** entra como texto y se sirve como imagen, sin activar nada.

## La apariencia

elFinder lleva el aspecto del panel, en claro y en oscuro, con una hoja propia del módulo:
`src/app/classes/PiecesPHP/FileManager/Statics/sass/elfinder-theme.scss`, que `gulp sass-modules` compila a la carpeta
`css/` hermana y que el controlador carga en las dos vistas, detrás de `import_elfinder()`. Usa solo las variables del tema
(`--theme-*`, `--accent-*`, `--r-*`, `--shadow-*`, `--font-body`), así que sigue al modo del usuario sin más trabajo, y
sustituye los iconos de elFinder (barra, menú contextual, árbol y tipos de archivo) por la fuente de iconos del panel. Las
miniaturas de las imágenes se quedan.

- **Vive fuera de `src/statics/plugins/elfinder/` a propósito**: esa carpeta se reemplaza entera al actualizar elFinder
  (abajo), y un tema escrito ahí se perdería.
- **elFinder carga además su propio `src/statics/plugins/elfinder/css/theme.css`** (su opción `cssAutoLoad`, activa por omisión) aunque ya no esté en la
  lista de `import_elfinder()`, y lo carga DESPUÉS de nuestra hoja. Por eso todas sus reglas van dentro de `:root`: un punto
  más de especificidad que gana sin tocar el JS de las vistas. Una regla nueva de la hoja, también dentro de `:root`.
- **La vista del gestor es una tarjeta del panel** (`ui segment` en `file-manager.php`) que ocupa el alto de la ventana: el
  alto lo calcula la opción `height` de `file-manager.js` al cargar (elFinder lo escribe en línea), con 420 px de mínimo. No
  se recalcula al redimensionar la ventana.
- **Lo que todavía viene de elFinder**: los avisos flotantes (info, error, éxito) con sus colores fijos, las flechas del
  árbol, el asa de redimensionar y los iconos de la vista rápida.

## Añadir una carpeta

`structureOptions($dirs, $trashes)` arma cada raíz con sus valores seguros: `acceptedName` (rechaza `.php` y compañía en
cualquier posición del nombre), `accessControl` y la protección de lo privado. Añade la carpeta en el arreglo `$dirs` del
método del conector que le toque, con `alias` y `relativePath`. Si la va a usar alguien que no sea el usuario principal, ponle
lista cerrada y comandos apagados como las raíces del editor.

Al actualizar elFinder, copia `js/`, `css/`, `img/` y `sounds/` de `src/vendor/studio-42/elfinder/` a `src/statics/plugins/elfinder/`.
