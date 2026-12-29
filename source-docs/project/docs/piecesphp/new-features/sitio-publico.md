# El sitio público por marcas

Un diseño web cualquiera (HTML, CSS y JavaScript de navegador; un export de Webflow sirve) se **adapta una sola vez** y
después se sirve tal cual. La adaptación separa lo que se repite (menú, cabecera, pie) en **partes** y pone **marcas**
`<pcs-…>` donde van datos del sistema: un menú, un enlace entre páginas, los metadatos, un logo, un texto traducible, una
lista de publicaciones, un formulario. Un cambio visual posterior del diseñador se sube y se sirve sin volver a adaptar
nada.

El formato es **uno** y tiene **dos lectores**:

| Lector | Dónde | Qué hace con las marcas |
| :-- | :-- | :-- |
| **Vista previa** | El ordenador del diseñador, con doble clic en `index.html`, sin servidor | Un JavaScript mínimo (`site/.pcs/`) las pinta con datos de ejemplo |
| **PiecesPHP** | El proyecto | Convierte cada marca en su pieza real **una vez**, guarda el resultado en caché y lo sirve |

!!! note
    **Lo que el diseñador escribe nunca se ejecuta como código del servidor.** El sitio lleva HTML, CSS, JavaScript de
    navegador, imágenes y fuentes; lo dinámico va solo con marcas. Ver «Seguridad».

## Activarlo

1. Importa la carpeta del diseñador (ver «La orden de importar»).
2. En `src/app/config/config.php`:

```php
$config['public_site'] = 'mi-sitio';   // el nombre con el que importaste; vacío (de fábrica): nada cambia
```

El valor tiene que ser un nombre (minúsculas, números y guiones) y existir `app/view/<nombre>/pcs.json`. Si no, el sitio
**no se sirve**, el framework sigue como estaba y queda **una entrada** en el registro de errores (una por proceso, no una
por petición).

Con el sitio activo:

| Dirección | Qué se sirve |
| :-- | :-- |
| La portada (ruta `public-index`) | `index.html` del sitio, si lo trae; si no, la portada del framework |
| El contacto (ruta `public-contact`) | `contact.html` del sitio, si lo trae; si no, el contacto del framework |
| `/<página>/` para cada otra página | La página del sitio (ruta `public-site-<página>`), registrada antes del comodín de vistas genéricas |
| Una página que el sitio no trae | No tiene ruta propia: la atiende el comodín de vistas genéricas del framework, y si tampoco hay una vista con ese nombre, 404 |

`index` y `contact` conservan su nombre de ruta de siempre: los correos y el panel enlazan a ellas. Las demás páginas
**no pueden usar** una dirección que ya sea del sistema: `admin`, `core`, `statics`, `terminal`, `tokens`, `components`,
`unsubscribe`, `general` y `site` están reservadas, y la importación rechaza también cualquier dirección ya registrada
por otra ruta. Si aun así una colisión llegara al servidor, esa página no se sirve y se anota una vez en el registro.

**Qué se carga del framework con el sitio activo** (solo en las páginas del sitio):

- Los **CSS globales del framework no se cargan**: el sitio trae los suyos. Llegan solo el CSS del cargador, las
  fuentes globales (ver «Lo global», abajo) y, en una página con un `<pcs-form>`, las hojas de su acción.
- Los **JS globales del framework** (jQuery, Fomantic, `configurations.min.js`) **no se cargan**, salvo que la página
  lleve un `<pcs-form>` (entonces sí, más el JavaScript propio de esa acción: el del contacto, por ejemplo) o que el
  proyecto los pida para todo el sitio con `PublicSite::useShared('framework-js')` (junto con lo demás que el proyecto
  tenga como JS global de la zona pública, y el adaptador de reCAPTCHA si está activo).
- Los CSS y JS de `assets/` que el diseñador enlaza entran por `set_custom_assets()`, **en su orden**. El primero ocupa el
  lugar del enlace original; si la página no tenía ninguno, los estáticos se añaden al final del `<head>` y del `<body>`.
- Siempre se mantienen, y no se pueden quitar: el atributo `lang` de `<html>` (el idioma de la aplicación) y `dlang`, el
  `<base>`, las etiquetas `<meta>` que lee el JavaScript del framework, `charset` y `viewport` si el diseño no los trae,
  y la regla que alterna las imágenes de marca claras y oscuras (también con el modo `auto`).
- Las referencias a la vista previa (`.pcs/`, `data/`, `parts/parts.js`) se quitan: no existen en el proyecto.

### Lo global, y cómo quitarlo

Lo global del framework llega a todas las páginas del sitio **por defecto**. Cada pieza tiene un nombre, y lo que el
diseñador tuviera de lo mismo se sustituye, para que no se repita:

| Nombre | Qué llega | Qué sustituye del diseñador |
| :-- | :-- | :-- |
| `seo` | El `<title>`, las metas de descripción, palabras clave y autor, robots, `theme-color`, la canónica, los idiomas alternativos (si hay varios), Open Graph y los datos estructurados, de Configuración y de la página | Su `<title>`, esas metas, las `og:*` y `twitter:*`, la canónica, los alternativos con `hreflang` y su JSON-LD. Robots y `theme-color`, solo si el framework tiene los suyos |
| `favicon` | El favicon de Configuración de la apariencia › Imágenes de marca | Sus `<link rel="icon">`. Si no hay favicon configurado, se queda el suyo |
| `theme` | `data-theme` en `<html>`: el modo de tema de Configuración (`light`, `dark` o `auto`; de fábrica, `auto`) | Su `data-theme` |
| `loader` | Las imágenes del cargador de Configuración (`data-loader-*` en `<html>`), su CSS y `statics/core/js/pcsphp-loader.js`, que da `showGenericLoader()` y `removeGenericLoader()` sin jQuery | Sus `data-loader-*` |
| `scripts` | Los scripts extra del panel para la zona pública, en sus tres puntos: `<head>`, principio y final del `<body>` | — |
| `fonts` | Las fuentes globales del proyecto (`load_font()`) | — |

El título y la descripción salen del `<head>` del diseño, pasados por `__()` con el grupo `public-site-<sitio>` (con el
texto literal como clave: se traducen como cualquier otro texto). Al título se le añade el nombre de la aplicación
(« - <nombre>») si es distinto; la descripción del diseño, si la trae, se corta a 150 caracteres (más «...»), y si no
la trae sale la de Configuración. En la portada, el título para redes (Open Graph) es el «Título para compartir» de
Configuración; el `<title>` no cambia. Con `<pcs-meta>` en el `<head>`, el SEO del framework llega siempre, aunque se excluya
`seo`.

Para quitar una pieza (y que vuelva la del diseñador) o pedir lo compartido, el proyecto llama a `PublicSite` antes de
que se pinte, desde el `routes()` de su módulo o desde la sección del clon de `src/app/config/routes.php`:

```php
use PiecesPHP\PublicSite\PublicSite;

PublicSite::excludeGlobals('theme', 'fonts'); // el data-theme del diseñador, y sin las fuentes globales
PublicSite::useShared('framework-js');        // jQuery, Fomantic y configurations.min.js en todas las páginas
```

- Los nombres válidos de `excludeGlobals()` son los de la tabla (`PublicSite::GLOBALS`); el de `useShared()`, hoy solo
  `framework-js` (`PublicSite::SHARED`). Un nombre que no existe lanza `InvalidArgumentException` y no aplica ninguno.
  Como se llama al arrancar, esa excepción tumba todas las peticiones: tras cambiar la lista, abre el sitio.
- Vale para todo el sitio: no hay exclusiones por página.
- Cambiarlas no obliga a recompilar: se aplican al servir.

## La carpeta del diseñador

Lo que recibe y devuelve el diseñador es una carpeta con esta forma:

```text
paquete/
├── site/                 el sitio, como cualquier web
│   ├── index.html        la portada (se abre con doble clic)
│   ├── contact.html      una .html por página, sueltas en la raíz de site/
│   ├── parts/            las piezas repetidas: menu.html, footer.html…
│   ├── assets/           su CSS, JS, imágenes y fuentes, tal cual
│   ├── data/             datos de ejemplo de la vista previa (los genera el proyecto)
│   └── .pcs/             el lector de la vista previa (oculto; no se toca)
├── CHECK.html            el comprobador del diseñador
├── GUIDE.html            la guía del diseñador
├── pcs.json              el manifiesto: nombre, versión del formato y huellas
├── DESIGN.md             las reglas del diseño, del diseñador (si las trae)
├── PROJECT.md            las reglas del proyecto y lo pendiente (solo de ida; no se toca)
└── AGENTS.md, CLAUDE.md, .agents/, .claude/, .cursor/   instrucciones para su asistente
```

Los nombres de sitio, páginas, partes y recursos son **minúsculas, números y guiones** (`sobre-nosotros`, `menu-principal`).

**Lo que entra en el proyecto** al importar:

| Origen en el paquete | Destino en el proyecto |
| :-- | :-- |
| `site/<página>.html` | `app/view/<sitio>/pages/<página>.html` |
| `site/parts/<parte>.html` | `app/view/<sitio>/parts/<parte>.html` |
| `site/assets/…` | `statics/<sitio>/…` (misma estructura) |
| `pcs.json` | Se lee para comprobar; en el proyecto se escribe uno nuevo en `app/view/<sitio>/pcs.json` |
| `DESIGN.md` (raíz del paquete, si existe) | `app/view/<sitio>/DESIGN.md`, copiado byte a byte: son las notas del diseñador |

**Lo que no entra**: `CHECK.html`, `GUIDE.html`, `PROJECT.md` (las reglas del proyecto, que solo viajan hacia el
diseñador), el andamiaje del asistente (`AGENTS.md`, `CLAUDE.md`, `.agents/`,
`.claude/`, `.cursor/`), `site/.pcs/`, `site/data/` (la exportación la regenera de los recursos registrados) y
`site/parts/parts.js` (el paquete de partes y la lista de recursos que lee la vista previa con doble clic). Un archivo suelto en la raíz de `site/` que no sea `.html`, o una carpeta que no sea `parts/`,
`assets/` ni `data/`, no se importa y la orden lo avisa.

Las URLs de `assets/` (`assets/x`, `./assets/x`, `../assets/x`, también dentro de `style` y de `url(…)` de un `<style>`)
pasan a `statics/<sitio>/x`, y un enlace a `otra.html` (o `otra.html#ancla`) pasa a la dirección de esa página, en el idioma
actual.

**Prefijos que sirve el proyecto (`served`)**. Si el diseño enlaza archivos que no viajan en el paquete porque los sirve
una ruta del propio proyecto (por ejemplo, los PDF de `documentos/{ruta}`), el `pcs.json` instalado los declara:
`"served": ["documentos/"]`. Con eso, el lint (en la importación y en `CHECK.html`) no exige esos archivos en el paquete,
y el sitio reescribe el enlace a la raíz del sitio (`documentos/x.pdf` y `/documentos/x.pdf` pasan a
`baseurl('documentos/x.pdf')`, sin prefijo de idioma). Cada prefijo: minúsculas, números y guiones por tramo, sin barra
inicial y con barra final; su primer tramo no puede ser una carpeta o una dirección reservada del framework (`app`,
`vendor`, `tmp`, `dumps`, `statics`, `admin`…), un idioma configurado ni una página del sitio. Una ruta registrada por el
proyecto no se rechaza: servirla es su propósito. Una referencia con `.` o `..` (también codificados) no cuenta como
servida. Desde una hoja de `assets/` un prefijo servido da error: esas hojas se copian tal cual; la `url()` va en un
`style=` o un `<style>` de la página. El diseñador no edita `pcs.json`: `served` lo escribe el proyecto, y exportar,
importar y «Actualizar el paquete» lo conservan; un paquete que lo cambie o lo pierda da «cambia served». En la vista
previa esos enlaces no abren nada (`CHECK.html` lo avisa); en el sitio, sí.

La página lleva el `<base>` del framework, como el resto del sitio: un `href="#x"` del diseñador apunta a esa misma
página (`#x`), no a la portada. Las URL que vienen de los datos de una lista admiten `http(s)://`, `mailto:`, `tel:` y las
relativas; cualquier otra sale vacía.

El recorrido completo, desde que llega el diseño hasta que el equipo de diseño lo devuelve: [Adaptar una plantilla, de
principio a fin](adaptar-plantillas.md).

## Las siete marcas

Las reglas viven en un solo archivo, `src/app/classes/PiecesPHP/PublicSite/kit/pcs/rules.json`, que leen por igual la
importación, el compilador y el comprobador del diseñador. Las que pintan un elemento admiten además los atributos
globales `class`, `id`, `style`, `title`, `role`, `aria-*` y `data-*`, **salvo `<pcs-image>`, que en el proyecto solo
pinta `class`, `alt` y sus atributos propios** (la vista previa copia los demás, pero el sitio real no).

Cada página lleva `<script src=".pcs/pcs.js"></script>` en su `<head>`, **sin `async`, `defer` ni `type` y antes de
cualquier otro `<script>`**: así, en la vista previa, las partes y las marcas ya están pintadas cuando corre el
JavaScript del diseñador (también en `DOMContentLoaded` o en el `ready` de jQuery). El comprobador avisa si no está así.
En el proyecto ese script no se carga.

| Marca | Atributos | Contenido | Qué pinta en el proyecto |
| :-- | :-- | :-- | :-- |
| `<pcs-part name="menu">` | `name` (obligatorio) | vacío | La parte `parts/menu.html`, ya compilada |
| `<pcs-link page="contact">…</pcs-link>` | `page` (obligatorio); `anchor` (un fragmento, sin `#`); `current-class` (una o más clases) | en línea | Un `<a>` a la URL de esa página en el idioma actual (más `#anchor` si lo lleva), con el contenido dentro y el resto de atributos. Si apunta a la página que se pinta, añade `aria-current="page"` y las clases de `current-class`. Si apunta a la sección de esa página (la que nombra su `<meta name="pcs-parent" content="news">`) **y lleva `current-class`**, las mismas clases y `aria-current="true"`; sin `current-class`, un enlace como «Volver a las noticias» queda como está. La meta va en una página, no en una parte, y nombra una página del sitio que no sea ella misma ni la ficha de un recurso: cualquier otra cosa es un error al comprobar |
| `<pcs-meta>` | `structured-data="off"` (opcional) | vacío | El SEO del framework (`MetaTags`: lo de `seo` en «Lo global, y cómo quitarlo»), en ese punto del `<head>` y aunque el proyecto excluya `seo`. Con `structured-data="off"`, sin los datos estructurados, y el JSON-LD del diseñador se queda. Sin la marca, el SEO llega igual por defecto |
| `<pcs-image brand="logo">` | `brand` (obligatorio): `logo`, `partners`, `partners-vertical`, `loader-animation`, `loader-logo`, `loader-screen`, `loader-screen-mobile`; `alt`, `class`; `width` y `height` (enteros de 1 a 10000), `loading` (`lazy`, `eager`), `decoding` (`async`, `sync`, `auto`), `sizes` | vacío | La imagen de marca configurada en el panel, con su versión clara y oscura (`SettingsController::brandImageTag()`) |
| `<pcs-text key="…">texto</pcs-text>` | `key` (obligatorio) | texto | `__()` con el grupo `public-site-<sitio>` y esa clave; si no hay traducción, el texto escrito dentro. Siempre escapado |
| `<pcs-list resource="…" count="n">` | `resource` (obligatorio); `count`, de 1 a 100 (sin él, 10) | una `<template>` con `{{campo}}` | La plantilla repetida con las filas reales del recurso, escapadas |
| `<pcs-form action="contact">…</pcs-form>` | `action` (obligatorio) | cualquiera | Un `<form method="POST">` hacia la acción registrada, con su protección y un campo oculto `from` con la página actual. En `contact`, los campos que el formulario envía y la acción no espera (un teléfono, por ejemplo) llegan al correo como «Etiqueta: valor», con un tope de campos y de longitud |

Ejemplos mínimos. Para verlas en un sitio entero, importa el de ejemplo, `kit/example/site/` del framework: una casa de
cultura inventada, con noticias, ficha, documentos y contacto.

```html
<!-- pcs-part: parts/menu.html entra aquí -->
<pcs-part name="menu"></pcs-part>

<!-- pcs-link: enlace a la página news; class pasa al <a> -->
<pcs-link page="news" class="button">Ver todas las noticias</pcs-link>

<!-- pcs-meta: en el <head>, una vez por página -->
<pcs-meta></pcs-meta>

<!-- pcs-image: el logo de «Identidad» -->
<pcs-image brand="logo" alt="Inicio" class="logo"></pcs-image>

<!-- pcs-text: traducible; el texto de dentro es el de reserva -->
<h1><pcs-text key="home-title">Bienvenido a nuestro sitio</pcs-text></h1>

<!-- pcs-list: tres publicaciones; solo vale {{campo}} de ese recurso -->
<pcs-list resource="publications" count="3">
    <template>
        <article class="card">
            <img src="{{image}}" alt="{{title}}">
            <h3><a href="{{url}}">{{title}}</a></h3>
            <p class="date">{{date}}</p>
            <p>{{excerpt}}</p>
        </article>
    </template>
</pcs-list>

<!-- pcs-form: los name de los campos no cambian -->
<pcs-form action="contact" class="form">
    <label for="contact-name">Tu nombre</label>
    <input type="text" name="name" id="contact-name" required>
    <label for="contact-email">Tu correo</label>
    <input type="email" name="email" id="contact-email" required>
    <label for="contact-message">Mensaje</label>
    <textarea name="message" id="contact-message" rows="4" required></textarea>
    <button type="submit">Enviar</button>
</pcs-form>
```

**Qué hace una marca mal puesta.** En la importación y en `CHECK.html` es un error con la línea y qué hacer. Si de todos
modos llegara al servidor (una marca cuyo registro cambió después), se pinta **vacía**, se anota en el registro de errores
y la página sigue: una marca rota no tumba el sitio.

**Lo que finge funcionar, las direcciones ajenas y los bloques copiados** (ADR 0087). `CHECK.html` avisa, además, de:

- un enlace que no lleva a ninguna parte (`href="#"`, `href=""`, `javascript:` o sin `href`, salvo un ancla con `id` o
  `name`), una imagen sin `alt` y un formulario que no envía (sin `action`, o con `""` o `#`, fuera de `<pcs-form>`);
- un `<div>` o un `<span>` que finge ser un botón (con `role="button"`, si no lleva `tabindex`; sin `role="button"`, si
  tiene una clase `btn`, `button` o `w-button`) o que parece un campo sin serlo (una clase `search`, `field` o `input`, o
  que empiece por `search-`, `field-` o `input-`, sin `<input>`, `<select>` ni `<textarea>` dentro);
- un recurso (imagen, hoja de estilo, script, fuente, vídeo) que se carga desde un dominio que no está en la lista de
  servicios conocidos (`knownHosts` en `src/app/classes/PiecesPHP/PublicSite/kit/pcs/rules.json`: fuentes, vídeo y
  mapas); los enlaces a otras webs no avisan. Se miran los atributos de dirección, los `style` y `<style>`, el JavaScript
  en línea y los `.css` y `.js` de `site/assets/`, sin sus comentarios. **Es un error** si el final de la ruta de la
  dirección coincide con un archivo del paquete, desde `site/` o `site/assets/` (`…/img/logo.png` ↔ `assets/img/logo.png`):
  es una ruta local disfrazada, y en producción el sitio dependería del servidor del diseñador; el aviso dice la ruta
  local que hay que poner. Si solo coincide el nombre del archivo, es un aviso;
- un bloque de 300 caracteres o más (sin contar los espacios) que aparece igual en tres páginas o más fuera de
  `<pcs-part>`: parece una parte.

**La importación da el mismo veredicto que `CHECK.html`, con los mismos textos.** Además de lo anterior:

- **son errores**, y paran la importación: una referencia a un archivo del paquete que no existe o que existe con otras
  mayúsculas (`El archivo «assets/Logo.png» no existe con esas mayúsculas: se llama «assets/logo.png».`), en los `src` y
  `href` de imágenes, guiones, hojas de estilo, vídeo, audio y enlaces, y en los `url()` de los `.css` (relativos a la
  carpeta del `.css`); un archivo que el servidor podría ejecutar (`forbiddenFilesPattern` de `rules.json`); y la ruta
  local disfrazada;
- **son avisos**: lo que finge funcionar, los recursos ajenos, los bloques copiados, una imagen de más de 300 KB
  (`imageWarningBytes`) y un elemento que se pulsa dentro de un enlace;
- lo que lleva un atributo `data-pcs-*` o uno de los prefijos que el proyecto declara con
  `SiteContract::handleAttributes()` no cuenta como algo que finge: el proyecto lo hace funcionar;
- `.DS_Store`, `Thumbs.db` y `__MACOSX/` se ignoran.

El comprobador del diseñador sigue siendo donde se corrigen: el diseñador ve lo mismo que verá la importación.

**Lo que el framework trae registrado de fábrica:**

- Recurso `publications`, con los campos `title`, `excerpt`, `url`, `image`, `mainImage`, `date`, `category`, `author` y
  `content` (este, solo en la ficha): las publicaciones que ve el público, con el mismo filtrado de siempre (estado, fechas, aprobación, idioma). Existe solo si el módulo
  Publications está encendido.
- Acción de formulario `contact`: el formulario de contacto con su reCAPTCHA. Existe solo si la zona pública tiene
  habilitados los formularios de contacto (`PUBLIC_AREA_CONTACT_FORMS`).

Usar un recurso o una acción que no existe es un error de importación que lista los que sí hay.

### Dentro de una `<template>`

Un `{{campo}}` se resuelve contra los campos que declara el recurso (letra inicial y luego letras, números o `_`). En un
atributo de URL (`href`, `src`, `action`, `formaction`, `poster`, `srcset`, `xlink:href`, `data-src`, `data-srcset`) el
valor pasa además por el filtro de direcciones, sea cual sea el tipo del campo.

Un `{{campo}}` va en el **texto** o en el **valor de un atributo**, y en ningún otro sitio. Lo que sigue es un error de
importación con su línea (y lo avisan igual `CHECK.html` y la vista previa), porque ahí el escapado de HTML no basta
para que un dato no cambie lo que hace la página:

| No se admite un `{{campo}}`… | Haz esto |
| :-- | :-- |
| en un atributo `on*`, en `style`, en `srcdoc`, dentro de `<script>` o `<style>` | Ponlo en el texto o en un atributo normal |
| en el **nombre** de una etiqueta o de un atributo (`<input {{campo}}>`) | Ponlo en el valor: `atributo="{{campo}}"` |
| en un comentario | Sácalo del comentario |
| en un atributo de dirección, **si un dato puede decidir el esquema** (un texto fijo con dos puntos que un dato complete, como `{{x}}:…`) | El campo solo (`{{url}}`), detrás de un comienzo fijo (`./{{slug}}`, `/noticias/{{slug}}`, `#{{id}}`, `https://ejemplo.org/{{slug}}`, `mailto:{{email}}`) o delante de un texto sin dos puntos (`{{url}}?w=300`, `{{slug}}.html`) |
| en un atributo de `<script>`, `<link>`, `<base>`, `<meta>`, `<object>` o `<frame>` | Sácalo del molde |
| en el `src` de un `<iframe>` o un `<embed>` sin el dominio escrito, o en otro atributo suyo que no sea `title`, `width`, `height`, `class`, `id` o `aria-*` | Escribe el dominio (`https://www.youtube.com/embed/{{id}}`) o una ruta del sitio con algo fijo tras la `/` (`/videos/{{id}}`, `./{{id}}`) |
| dentro de `<noscript>`, `<xmp>`, `<iframe>`, `<noembed>`, `<noframes>` o `<plaintext>`; y una lista (`<pcs-list>` o `data-pcs-list`), una ficha (`data-pcs-record`) o una parte dentro de `<noscript>`, `<svg>` o `<math>` (también en su `foreignObject`), o un `{{campo}}` en un atributo de `<annotation-xml>` | Sácalo de ahí. Para la carga diferida de imágenes, sin `<noscript>` en el molde |

En `srcset` y `data-srcset` cada campo pasa por el filtro de direcciones, como siempre.

## La orden de importar

```bash
bin/cli public-site-import folder=<ruta del paquete> site=<nombre> [check=yes [contract=no] | remove-pages=yes]
```

| Parámetro | Qué es |
| :-- | :-- |
| `folder=` | La carpeta del paquete: la que tiene `site/` y, normalmente, `pcs.json` (si no lo trae, ver abajo) |
| `site=` | El nombre del sitio: `app/view/<nombre>/` y `statics/<nombre>/`. Con la forma de un nombre y distinto de `backups` |
| `check=yes` | Solo comprueba; no coloca nada |
| `contract=no` | Solo con `check=yes`: comprueba sin el contrato del proyecto (`SiteContract`). Lo usan las pruebas; sin `check=yes`, la orden falla |
| `remove-pages=yes` | Importa aunque el paquete no traiga alguna página del sitio instalado: esa página deja de existir y queda solo en el respaldo. Sin él, la importación se para |

**Un argumento mal escrito para la orden** (`check=si`, `--check`, un nombre que no existe), y no toca nada: si se pasara por alto,
haría lo contrario de lo que pediste. Vale para importar, exportar, recibir y escribir los archivos del proyecto.

**Topes.** Cada página `.html` puede pesar hasta 2 MB: lo mismo dice `CHECK.html`. Mientras comprueba, PHP no pasa de 1 GB de
memoria ni de 120 segundos, y en la terminal el proceso entero no pasa de 2,5 GB; si se pasa, la orden se corta antes de tocar
nada. Un solo archivo muy grande, como un vídeo de más de unos 180 MB, puede agotarlo: ponlo en un servicio de vídeo. La
exportación con `from=` no lleva estos topes.

**Páginas que se perderían.** Si el sitio instalado tiene una página que el paquete nuevo no trae, `check=yes` avisa «se
perdería site/<x>.html», aunque nadie la enlace, y la importación real **se para antes de tocar nada** (sin temporales,
sin mover y sin respaldo) y las lista. Si de verdad sobran, se repite la orden con `remove-pages=yes`: entonces importa y
dice en qué respaldo quedó cada página. Las partes no cuentan: una que falta y se incluye ya era un error, y una que
nadie incluye no se sirve.

**Devolver solo `site/`.** El diseñador puede devolver solo la carpeta `site/` (y su `DESIGN.md`, si lo cambió). Sin
`pcs.json`, la orden toma el del sitio ya instalado con ese `site=` y lo dice en un aviso, y conserva su `DESIGN.md` si no
viene otro; si no hay sitio instalado, falla. Si el paquete trae `pcs.json` y su nombre o su versión de formato no
coinciden con los del instalado, falla con un error de contrato (se admite la versión de formato vigente
del framework, para importar un paquete recién exportado tras actualizar). **Antes era un aviso** importar con otro
nombre sobre un sitio instalado; ahora es un error: cambia el `name` del `pcs.json`.

**Comprueba todo** antes de tocar nada: que `site/` exista y tenga páginas, que haya un `pcs.json` (del paquete o del
instalado) y su versión de formato no sea posterior a la del proyecto, cada marca (atributos, partes, páginas, recursos, acciones), que ninguna página tome una
dirección del sistema, que las partes no se incluyan en círculo ni una página acabe pintando más de 200 partes, que no haya
enlaces simbólicos ni archivos que un servidor ejecutaría, y que el destino (`app/view/<sitio>/`, `statics/<sitio>/`) no
sea una carpeta ajena que ya existía. Cada problema sale con su archivo, su línea y **qué hacer**. Sin portada
(`site/index.html`) es un aviso: la portada del proyecto seguirá siendo la del framework.

**Atomicidad.** Si hay un solo error, **no se toca nada** y la orden termina con error. Si no, todo se prepara en carpetas
temporales hermanas de las de destino y se cambian de nombre al final; si eso falla a medias, se deshace en orden inverso
y el sitio anterior sigue sirviendo. La caché compilada del sitio se borra al terminar.

**Respaldo y vuelta atrás.** Lo que había antes se mueve a
`app/backups/public-site/<sitio>-<AAAAMMDDHHMMSS>-<código>/`, con dos carpetas: `view/` y `statics/`. La carpeta solo la
puede leer el usuario que corre la terminal (modo `0700`) y git la ignora. Los respaldos de versiones anteriores, en
`app/cache/public-site/backups/`, no se mueven ni se borran solos: la orden avisa de que siguen ahí. La orden
imprime esa ruta. **No hay una orden para restaurar**: se vuelve atrás con git o recibiendo el respaldo como si fuera una entrega,
que deja iguales el sitio y `files/design/adaptado/`. Los pasos, en el apartado 5 de `files/design/LEEME.md`. En un servidor, sin
repositorio, se apartan `app/view/<sitio>/` y `statics/<sitio>/` y se mueven allí `view/` y `statics/` del respaldo.

**Se guardan los 3 respaldos más recientes de cada sitio.** Tras una importación que termina bien, la orden borra los
más antiguos de ESE sitio (los de otro sitio, y las carpetas que no tienen la forma `<sitio>-<fecha>-<código>`, no se
tocan). Tampoco se toca un respaldo de otro usuario, ni uno con fecha futura, que avisan. La orden lista cada respaldo que
borra. Antes de borrar uno, lo renombra a `.pcs-borrando-<nombre>`, y lo borra con `rm` (la terminal necesita poder
lanzarlo; si no puede, avisa y no borra nada). Si un borrado falla, la importación sale bien igualmente y la orden avisa
de qué carpeta quedó. Si quieres
conservar un respaldo, cópialo fuera de `app/backups/public-site/` o renómbralo antes de la siguiente importación.

Al terminar, si `$config['public_site']` no es ese sitio, la orden recuerda la línea que falta en `config.php`.

## La orden de exportar

```bash
bin/cli public-site-export (site=<nombre> | from=<carpeta> [site=<nombre>]) [destination=<ruta>] [project-file=<ruta>] [zip=yes] [committed=yes] [force=yes]
```

Arma la carpeta del diseñador, lista para que siga trabajando: sus páginas, partes y `assets/`; los
`data/<recurso>.js` de **todos los recursos registrados** (con los campos y filas de ejemplo de cada contrato); el lector
de la vista previa; `CHECK.html`, `GUIDE.html`, `pcs.json` con las huellas, el andamiaje de su asistente, `DESIGN.md` si
el origen lo trae y `PROJECT.md` (las reglas del proyecto).

**De dónde sale el sitio** (uno de estos tres):

1. `from=<carpeta>`: una carpeta con `site/` y `pcs.json`, relativa a la raíz del repositorio (por ejemplo
   `files/design/adaptado`) o absoluta. Pasa las mismas comprobaciones que una importación, y no hace falta que el sitio
   esté importado. El nombre sale de `site=` o, si falta, del `name` de su `pcs.json`. Si ya hay un sitio importado con ese
   nombre, el `name` del `pcs.json` tiene que ser ese; si la carpeta y el sitio importado no son iguales, la orden lo avisa.
2. `site=<nombre>` de un sitio importado: sale del proyecto.
3. `site=<nombre>` que no está importado y sin `from=`: sale del sitio de ejemplo del kit, con ese nombre (la orden lo
   dice).

**Adónde va:**

- **Sin `destination=`, y con `zip=yes`**: solo el zip, en `files/design/paquetes/<sitio>-diseno-<AAAA-MM-DD>-<commit>.zip`. Git
  ignora esa carpeta, y la orden la crea si falta. Es lo que se le envía al diseñador.
- `destination=` es una carpeta **nueva**: no puede existir y su carpeta padre sí. No se sobrescribe nada. Una ruta
  relativa se resuelve contra la raíz del repositorio.
- **Fuera del repositorio**: el paquete entero para el diseñador. Lleva `PROJECT.md`, que sale de `project-file=<ruta>` (un
  archivo dentro del repositorio; por omisión, `files/design/PROJECT.md`). **La orden falla sin escribir nada** si ese
  archivo no existe, es un enlace, está fuera del repositorio o no tiene una línea `## Pendientes conocidos` (vale
  numerada, `## 3. Pendientes conocidos` o `## 3 Pendientes conocidos`; no vale otro nivel ni otro texto). El paquete deja `PROJECT.md` protegido: los permisos que trae el paquete para la herramienta
  de agentes que los admite le niegan editarlo, y `CHECK.html` da un error si cambia. `DESIGN.md`, en cambio, es del diseñador y se edita.
- **Dentro de `files/design/`**: solo el sitio (`site/` con `.pcs/`, `pcs.json` y `DESIGN.md` si el origen lo trae), sin el kit ni
  `CHECK.html`, `GUIDE.html` o `PROJECT.md`. Con `zip=yes` ahí, da error.
- En cualquier otro sitio del repositorio, la orden no exporta.
- **`committed=yes`**: se para si algo de lo que viaja está sin commitear, o git lo ignora: el diseño, `PROJECT.md`, los
  archivos de la integración y el kit. Dice cuáles. Sin repositorio de git, falla.
- **`PROJECT.md` más viejo que la integración.** Si después de su último commit cambió un archivo que el proyecto entrega al
  diseñador (`requireFile()` o `starterFile()` con origen), la orden se para: revisa `PROJECT.md`, commitéalo y repite, o
  añade `force=yes`. Si lo que cambió es el código que declara el contrato (`SiteContract`), solo avisa, porque ese archivo
  puede haber cambiado por otra cosa. `bin/cli verify-integrity` dice lo mismo.
- `zip=yes` deja además `<sitio>-<AAAA-MM-DD>.zip` junto a la carpeta de destino (necesita la extensión `zip` de PHP; si el
  `.zip` ya existe, falla).
- **Falla, y no deja nada**, si falta el lector de la vista previa del kit (en cualquier destino) o, al exportar fuera del
  repositorio, otra pieza del kit (`src/app/classes/PiecesPHP/PublicSite/kit/`: comprobador, guía, skills, subagentes,
  reglas de Cursor) o el mapa opcional del kit, `package-map.json`, no tiene la forma esperada o apunta fuera de lo
  permitido.
- **Lista blanca del andamiaje.** El kit solo puede dejar en el paquete, fuera de `site/`: `AGENTS.md`, `CLAUDE.md`,
  `.agents/skills/designer/*`, `.agents/skills/adapt-design/*`, `.claude/skills/designer/*`,
  `.claude/skills/adapt-design/*`, los tres subagentes (`design-explorer`, `design-adapter`, `design-reviewer`) en
  `.claude/agents/`, `.claude/settings.json` y las dos reglas de Cursor (`designer.mdc`, `adapt-design.mdc`). Cualquier otro
  destino en el mapa hace fallar la exportación.
- Antes de dejar el paquete pasa por la comprobación de rastro (`PublicSite\TraceScanner`, en PHP, la misma que hace
  `bin/entregar-al-cliente` al entregar un proyecto): si queda algo de la metodología del proyecto, la orden falla y
  enseña lo que encontró. Ya no necesita `bash` ni `python3`. **`DESIGN.md` y `PROJECT.md` van exentos**: lo que escribas en `PROJECT.md` viaja sin revisar, así que no
  nombres en él la metodología ni las herramientas del proyecto.

`PROJECT.md` lleva dos secciones obligatorias, «Censo funcional» y «Pendientes conocidos». Hoy la orden solo comprueba la
segunda; escribe las dos.

**Un recurso o una acción que el ejemplo usa y el proyecto no tiene** (Publicaciones o Contacto apagados) es un aviso al
sacar el paquete de partida, no un error: quien adapte quitará esa parte. Cualquier otro error del origen sí la para.

Importar y exportar sin cambios de por medio no cambia ningún archivo: los archivos generados se escriben con los mismos
bytes en PHP y en el navegador.

## Recibir un diseño y entregarlo: lo de cada día

Importar y exportar son las piezas. Para el trabajo de cada día, con el sitio ya en marcha, hay una orden que recibe, y dos
guiones cortos en cada proyecto. **Las tres cosas son para el equipo de desarrollo, no para un servidor**: necesitan el
repositorio, y sin él se paran y lo dicen.

### `public-site-update`: recibir

```bash
bin/cli public-site-update package=<zip o carpeta> [site=<nombre>] [check=yes] [remove-pages=yes]
```

| Parámetro | Qué es |
| :-- | :-- |
| `package=` | Lo que devolvió el diseñador: un `.zip` o una carpeta. Vale el paquete entero o solo `site/` (con su `DESIGN.md`, si lo cambió) |
| `site=` | El nombre del sitio. Si falta: el del `pcs.json` del paquete, el de `files/design/adaptado/` o el que está activo. Si el paquete y `adaptado/` dicen nombres distintos, la orden se para y pide `site=` |
| `check=yes` | Solo comprueba y dice qué cambiaría. Falla si la orden real fallaría |
| `remove-pages=yes` | Quita del sitio las páginas que el paquete no trae |

Qué hace, en este orden:

1. **Abre el zip** en una carpeta temporal y busca su única `site/`. Rechaza rutas que se salen, enlaces, y un tamaño o un
   número de archivos fuera de lo razonable (5000 entradas, 300 MB descomprimido).
2. **Comprueba** todo lo que comprueba la importación. Con un error, o con páginas que se perderían, **se para sin tocar
   nada**.
3. **Importa**, con su respaldo.
4. **Pone al día `files/design/adaptado/`** con el sitio que acaba de colocar y el lector del kit de ahora. Si esa carpeta
   tenía cambios sin commitear, la orden se paró al principio: su respaldo es git.
5. **Dice qué cambió**: los archivos nuevos, cambiados y quitados, y **las páginas a las que afecta**. Una parte cambiada
   afecta a las que la incluyen; una hoja de estilos, a las que la cargan; si son todas, dice «todas las páginas».

**También se para** si el sitio lleva rastro de la metodología del proyecto (no se podría sacar de él el paquete siguiente) o si tu
usuario no puede escribir donde se coloca. **Y avisa, sin pararse**, si el sitio instalado tiene cambios a mano sin commitear que el
paquete no trae: se reemplazan y quedan en el respaldo.

**Un archivo del proyecto que cambió mientras el diseñador trabajaba** (`requireFile()` con origen) no para la entrega: si el que
llega es una versión anterior del tuyo, según la historia de git, la orden pone el de ahora y lo avisa. Si lo cambió el diseñador,
se para, como siempre.

No commitea: el cambio queda en el árbol para que lo mires. Si falla el paso 4, el sitio ya está bien colocado: la orden lo
dice, y repetirla con el mismo paquete lo termina. Si una orden se cortó a mitad y `files/design/adaptado/` no está en su
sitio, la siguiente la devuelve y lo dice; con `check=yes` solo lo dice.

### Los guiones y la guía de cada proyecto

```bash
bin/cli public-site-project-files [site=<nombre>]
```

Escribe tres archivos, con los datos de ese proyecto. Se lanza una vez, tras la primera importación (que lo recuerda si
faltan), y otra al actualizar el framework si `bin/cli verify-integrity` avisa de que quedaron viejos:

| Archivo | Para qué |
| :-- | :-- |
| `bin/public-site-compile <zip o carpeta>` | Recibe un diseño: es `public-site-update` |
| `bin/public-site-package` | Deja el zip para el diseñador: es `public-site-export` desde `files/design/adaptado/`, con `committed=yes` y `zip=yes` |
| `files/design/LEEME.md` | Cómo se trabaja el diseño de este sitio, para una persona, con asistente o sin él |

Los dos guiones admiten los demás parámetros de su orden, detrás. **Se commitean con el proyecto.** El trabajo lo hace el
framework, así que mejoran al actualizarlo. `LEEME.md` tiene una parte generada, entre dos marcas, que la orden rehace; lo que
el proyecto escriba fuera de ellas no se toca. Un guion que alguien cambió a mano no se pisa, ni la guía si se tocó entre sus
marcas: la orden lo dice y se para sin escribir ninguno de los tres.

### El kit y el asistente del diseñador

El kit incluye instrucciones para el asistente de programación que use el diseñador: un `AGENTS.md` con las normas del
formato y una tabla de a quién delegar qué, dos skills (adaptar un diseño nuevo al formato; trabajar en el sitio ya
adaptado), tres subagentes (explorar, adaptar, revisar), dos reglas de Cursor y un `.claude/settings.json` con permisos que
niegan tocar lo que no se toca. **No lleva guiones ni hooks**: si la herramienta del diseñador no pudiera arrancarlos, lo
bloquearían. Son texto; nada se ejecuta por sí solo.

## Ampliarlo desde un proyecto

Los tres registros están en `PiecesPHP\PublicSite` y se alimentan desde el `routes()` del módulo del proyecto, que se
ejecuta al arrancar y antes de pintar. Cada uno tiene `register()` (falla si ya existe), `replace()` (falla si no existe) y
`remove()`. Añadir o quitar un nombre cambia la huella de la caché y recompila solo.

```php
use PiecesPHP\PublicSite\FormActionRegistry;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRegistry;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;

public static function routes(RouteGroup $group)
{
    // ... tus rutas ...

    // Una marca nueva: <pcs-whatsapp number="573001112233">Escríbenos</pcs-whatsapp>
    MarkRegistry::register('pcs-whatsapp', function (array $attributes, string $content, MarkContext $context): string {
        $digits = preg_replace('/\D/', '', $attributes['number'] ?? '') ?? '';
        return '<a href="https://wa.me/' . escape_html($digits) . '">' . $content . '</a>';
    });

    // Un recurso de lista: <pcs-list resource="team"> … {{name}} {{photo}} {{profile}} …
    ResourceRegistry::register(new ResourceContract('team', [
        'name' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Nombre y apellido'],
        'photo' => ['type' => ResourceContract::TYPE_IMAGE, 'example' => '.pcs/example.svg'],
        'profile' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html'],
    ], function (int $count, MarkContext $context): array {
        // En un proyecto real: consulta tu mapper y devuelve solo lo que el público puede ver.
        return array_slice([
            ['name' => 'Ana Pérez', 'photo' => 'statics/team/ana.jpg', 'profile' => '/equipo/ana'],
            ['name' => 'Luis Gómez', 'photo' => 'statics/team/luis.jpg', 'profile' => '/equipo/luis'],
        ], 0, $count);
    }));

    // Una acción de formulario: <pcs-form action="newsletter">…</pcs-form>
    FormActionRegistry::register('newsletter', fn (): array => [
        'url' => MiControlador::routeName('add', [], true),   // la ruta que recibe el POST
        'attributes' => ['data-newsletter' => ''],             // atributos fijos del <form>
        'js' => ['statics/js/newsletter.js'],                  // se cargan en las páginas que la usan
        'css' => ['statics/css/newsletter.css'],               // opcional: antes de las hojas del diseño
    ]);

    return $group;
}
```

### Una marca

`register(string $name, callable $renderer)`. El nombre es `pcs-` seguido de minúsculas, números y guiones. El pintor
recibe:

- `$attributes`: los atributos de la marca, `nombre => valor`, **sin escapar**;
- `$content`: su contenido ya pintado (HTML del diseñador con sus propias marcas resueltas; en `pcs-text`, su texto; en
  `pcs-list`, su `<template>`);
- `$context`: `->site`, `->page`, `->langGroup()` y `->part($nombre)`.

Devuelve **HTML ya escapado**: el motor lo imprime tal cual. Escapa con `escape_html()` todo lo que venga de atributos o de
datos; `$content` ya es HTML y no se escapa de nuevo. Si el pintor lanza una excepción, la marca sale vacía y queda en el
registro. Con `replace()` se cambia lo que pinta una de las siete de fábrica; con `remove()`, se quita. Conviene cerrarla
siempre (`<pcs-whatsapp …></pcs-whatsapp>`) y no ponerla en el `<head>`.

**Su regla y su vista previa**, para que el diseñador la vea y su `CHECK.html` la compruebe igual que la importación:

```php
MarkRegistry::register(
    'pcs-whatsapp',
    $pintor,
    ['attributes' => ['number' => ['required' => true]], 'content' => 'any'],   // la forma de una entrada de «marks» en rules.json
    __DIR__ . '/Statics/js/pcs-whatsapp.preview.js'                              // define su vista previa con PCSPreview.define()
);
```

Firma completa: `register(string $name, callable $renderer, ?array $rule = null, ?string $previewScript = null)` (y
`replace()`, la misma). Las reglas del kit y las del proyecto se unen en `MarkRules::rules()`, viajan en el paquete
(`site/.pcs/rules.json` y `rules.js`) y entran en la huella de la caché. El script viaja como
`site/.pcs/project/<marca>.js`. **Sin regla**, la marca acepta cualquier atributo y cualquier contenido y el comprobador
del diseñador no la conoce (la señala como desconocida y la vista previa no la pinta). Una marca de fábrica no admite
regla.

### Un recurso de lista

`new ResourceContract($name, $fields, $provider, $examples = [])`:

- `$name`: con forma de nombre (minúsculas, números, guiones).
- `$fields`: `campo => ['type' => …, 'example' => …]`. Los tipos son `text`, `url`, `image`, `date`, `number` y `html`
  (`ResourceContract::TYPE_*`; `html`, solo para la ficha: ver «La ficha de un recurso»). Los de tipo `url` e `image` pasan por el filtro de direcciones; todos se escapan. **Un campo
  que no declaras no existe** para la plantilla.
- `$provider`: `function (int $count, MarkContext $context): array`. Devuelve hasta `$count` filas
  (`campo => valor`). **Filtra ella por permisos y visibilidad**, porque la marca pinta lo que reciba. Se descartan las filas
  que sobran, los campos no declarados y todo valor que no sea escalar; si lanza una excepción, no hay filas y queda en el
  registro.
- `$examples`: las filas de ejemplo para la vista previa; vacío, se hacen tres con los `example` de los campos.

De los campos y los ejemplos sale el `data/<recurso>.js` de la exportación: **un dato nuevo es el único trabajo de
programación que pide un cambio de diseño.** El diseñador recibe los campos al exportar de nuevo.

Los `example` de los datos de ejemplo no fingen: una `url` apunta a una página que existe en la vista previa
(`index.html`) y una `image` a un archivo que viaja con ella (`.pcs/example.svg`, que trae el lector). Los de fábrica de
`publications` son así.

**Un recurso estimado** (adaptar antes de que exista el módulo que da los datos). Si el diseño ya pide una lista y el
módulo todavía no está, se registra el contrato con `ResourceContract::estimated($name, $fields, $examples)`: lleva
sus campos y sus ejemplos, pero su lector **no devuelve filas**. La importación no falla (el recurso existe), la vista
previa se ve con los ejemplos y el sitio servido pinta la lista vacía. Cuando el módulo exista, se sustituye con
`ResourceRegistry::replace()` por un contrato normal. Los tres argumentos son obligatorios; `$examples` son las filas de
ejemplo (con `[]` se hacen tres a partir de los `example` de los campos, como en un contrato normal). Declara **al menos
`count` ejemplos distintos**, para que el «cargar más» del diseño no repita filas.

```php
ResourceRegistry::register(ResourceContract::estimated('team', [
    'name' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Nombre y apellido'],
    'photo' => ['type' => ResourceContract::TYPE_IMAGE, 'example' => '.pcs/example.svg'],
    'profile' => ['type' => ResourceContract::TYPE_URL, 'example' => 'index.html'],
], [
    ['name' => 'Ana Pérez', 'photo' => '.pcs/example.svg', 'profile' => 'index.html'],
    ['name' => 'Luis Gómez', 'photo' => '.pcs/example.svg', 'profile' => 'index.html'],
    ['name' => 'Marta Ruiz', 'photo' => '.pcs/example.svg', 'profile' => 'index.html'],
]));
```

`$contract->isEstimated()` dice si un contrato lo es; un contrato con lector propio, no.

**Avisos del sistema.** Mientras haya un sitio público activo (`$config['public_site']`) y algún recurso registrado sea
estimado, Avisos del sistema muestra (gravedad «atención», como aviso flotante) el texto: «El sitio
público usa datos estimados: `<recursos separados por comas>`. En el sitio servido esas listas salen vacías hasta que el
módulo registre su lector real.» Lo ven los usuarios root y administrador general; ocultarlo es de root, y cerrar el
aviso flotante lo aparta unos días. Un recurso estimado nuevo lo vuelve a enseñar. Sin sitio activo, o sin recursos
estimados, no hay aviso.

### Con «Cargar más» y búsqueda: el paginador

El quinto argumento de `ResourceContract`, opcional, es el paginador:
`function (int $offset, int $limit, string $query, MarkContext $context): array`. Devuelve hasta `$limit` filas desde la
`$offset` (desde 0), **en el mismo orden que el lector** y solo de las que casan con el texto buscado (`''` = todas), y
filtra ella por permisos y visibilidad. Sin paginador, la lista se pinta pero no admite «Cargar más» ni búsqueda.

El recurso de fábrica `publications` lo trae: las mismas filas que `publications/all/` ve el visitante (estado, fechas,
aprobación, idioma), buscando por título.

Las listas por atributo (`data-pcs-list`, ver «Las siete marcas» y `GUIDE.html` del kit) piden las páginas siguientes a dos
rutas públicas de solo lectura, que solo existen con un sitio activo: `<prefijo>-pcs-lists`
(`GET <inicio>/site-lists/<recurso>/?offset=&limit=&q=&exclude=`, `limit` hasta 50) y `<prefijo>-pcs-lists-script`
(`GET <inicio>/site-lists/script.js`, el JavaScript de las listas). Un recurso que no existe o sin paginador da 404.
La primera responde `{items, isFinal, next}`: `next` es el `offset` de la página siguiente, que cuenta también la fila
excluida con `exclude` (la ficha en la que se está), así que no coincide con `offset + items.length`; el JavaScript de las
listas lo usa, y quien pida páginas por su cuenta debe usarlo también.

**Mientras una lista espera una página**, el JavaScript de las listas pone `aria-busy="true"` en su contenedor y emite
dos eventos que burbujean: `pcs:loading` al pedirla (detalle `{reset}`: `true` si es una búsqueda que vuelve a empezar) y
`pcs:loaded` al terminar (detalle `{nodes, count, final, error}`: los elementos nuevos, las filas recibidas, si ya no
quedan y si la petición falló). Salen siempre, también sin resultados y con error, y también en la vista previa; una
búsqueda que sustituye a otra solo cierra la espera de la última. `pcs:items` no cambia: sale antes de `pcs:loaded` y
solo si hay elementos nuevos. Un elemento con `data-pcs-loading="<id de la lista>"`, escrito con `hidden`, es el
indicador de espera del diseño: se ve solo mientras la lista espera, y dentro puede llevar
`<pcs-image brand="loader-animation">`. Se comprueba como `data-pcs-more`: el id tiene que ser una lista de la página, y
en un recurso sin paginador, la comprobación avisa de que no hará nada.

**Si la petición falla**, la lista se queda como estaba: las filas siguen, «Cargar más» también, y la misma búsqueda se
puede repetir. Si lo que se veía era el estado vacío y el diseño tiene `data-pcs-error`, el vacío se oculta mientras se ve
el aviso. El estado vacío (`data-pcs-empty`) solo sale cuando de verdad no hay resultados. Un elemento con
`data-pcs-error="<id de la lista>"`, escrito con `hidden`, es el aviso del diseño: se ve desde que una petición falla hasta
que se pide otra. Lleva `role="alert"` si quieres que un lector de pantalla lo anuncie. Se comprueba como
`data-pcs-loading`. La excepción es un 404 (el recurso no existe o no tiene paginador): no hay nada que reintentar, y
«Cargar más» se retira.

### La ficha de un recurso: la página del detalle

Una lista enlaza cada elemento con su `{{url}}`; la **ficha** es la página a la que llega: una noticia, un servicio, una
resolución. **El diseño pone la página; el módulo pone la dirección y sus reglas.**

**Lo que hace el diseñador.** Una página de la raíz del paquete (no la portada ni la de contacto) se declara ficha de un
recurso con una meta, y marca dónde van los datos con el mismo molde que una lista por atributo:

```html
<head>
  <meta name="pcs-record" content="publications">
  …
</head>
<body>
  <pcs-part name="menu"></pcs-part>
  <article class="noticia" data-pcs-record="publications">
    <template>
      <h1>{{title}}</h1>
      <p class="fecha">{{category}} · {{date}}</p>
      <img src="{{mainImage}}" alt="{{title}}">
      <div class="cuerpo">{{content}}</div>
    </template>
  </article>
</body>
```

- Puede haber varios elementos `data-pcs-record` en la página; todos nombran el recurso de la meta. Sus `{{campos}}`
  siguen las reglas de los moldes de las listas (ver «Dentro de una `<template>`»), y dentro del molde no van ni
  marcas ni listas.
- Un campo de tipo `html` (en `publications`, `content`) solo puede ser **el único contenido de un elemento**
  (`<div class="cuerpo">{{content}}</div>`, o la `<template>` entera); en un atributo o en el molde de una lista es un
  error.
- Esa página **no se sirve suelta** y no se enlaza con `<pcs-link>`: se llega a ella desde una lista, con `{{url}}`.
- Un recurso tiene como mucho una ficha.

**El listado de fábrica con un sitio activo.** Con un sitio por marcas activo, `/publications/list` y
`/publications/list/{cat}` no pintan el tema de fábrica: redirigen (302) a la página del sitio que lista `publications`
(`data-pcs-list="publications"`) si es **exactamente una** (si hay varias, la portada no cuenta); si no queda ninguna o
quedan varias, dan 404. La importación
escribe ese índice en `app/view/<sitio>/lists.json` (como `records.json`), solo con las listas del HTML propio de cada
página (las de las partes no cuentan); un sitio importado antes se lee sin compilar hasta reimportarlo. `sitemap.xml` deja
de anunciar el listado de fábrica y sus categorías (las fichas siguen), y `llms.txt` enlaza «Publicaciones» a la página del
sitio si es una sola.

En la vista previa, el clic en un elemento de una lista abre la ficha con ese ejemplo (`<página>.html?pcs-item=<n>`;
sin parámetro, el primero), y `CHECK.html` comprueba la ficha con los mismos textos que la importación.

**Lo que hace el proyecto.** El módulo conserva su ruta de detalle y todas sus reglas (no encontrado, redirección al slug
verdadero, visibilidad, visitas, título, descripción y datos estructurados) y, justo antes de pintar su vista, pide al
sitio la ficha:

```php
use PiecesPHP\PublicSite\PublicSite;

if (PublicSite::hasRecordPage('mi-recurso')) {
    $site = PublicSite::renderRecord('mi-recurso', $fila, $response);
    if ($site !== null) {
        return $site;
    }
}
// …la vista de siempre del módulo
```

- `$fila` es una fila del recurso (`campo => valor`), construida **igual que las de su lista**: la misma función para
  las dos, sin consultas de más por fila.
- `renderRecord()` devuelve `null` si no hay sitio activo, si el sitio no tiene ficha de ese recurso o si la ficha no
  compila: entonces el módulo pinta su vista de siempre.
- En la ficha, el título, la descripción y los datos estructurados son **los del módulo**, aunque el diseñador escriba
  los suyos.
- Publicaciones lo trae hecho (`PublicationsPublicController::singleView()`); un módulo clonado de Publicaciones lo
  hereda (`.agents/context/15-plantilla-clonar-publications.md`, paso 7).

**La dirección es la del módulo** (`/publications/<slug>/` en Publicaciones, con la palabra de su `$URLDirectory`): el
diseño no la cambia. Un proyecto que la quiera en su idioma cambia el `$URLDirectory` de su módulo.

### Lo que el proyecto exige al diseño: `SiteContract`

Un proyecto puede exigir cosas concretas a su diseño, y se comprueban **como error en la importación y en el
`CHECK.html` del diseñador, con el mismo mensaje** (el texto termina: «Lo pide el proyecto, no el kit»). Se declaran en el
`routes()` del módulo, como los registros:

```php
use PiecesPHP\PublicSite\SiteContract;

SiteContract::requireElement('*', 'pcs-part[name="aviso"]', 1, 1, 'Cada página incluye una vez la parte del aviso.');
SiteContract::requireElement('parts/footer', '[data-mi-proyecto-contacto]', 1, null, 'El pie lleva el enlace de contacto.');
SiteContract::requireText('assets/js/site.js', 'window.MiSitio = {', 'site.js define window.MiSitio.', true);   // true: solo aviso
SiteContract::forbidText('*', 'pruebas.midominio.com', 'Nada apunta al dominio de pruebas.');
SiteContract::requireFile('assets/js/integracion.js', 'Lo trae el proyecto: no se cambia.', __DIR__ . '/site-integration/integracion.js');
SiteContract::starterFile('parts/aviso.html', __DIR__ . '/site-integration/parts/aviso.html');
SiteContract::handleAttributes('data-mi-proyecto-');
```

- El primer argumento es el destino: una página (`index`), una parte (`parts/footer`), un archivo de `site/` o `*` (todas
  las páginas). El selector es simple: etiqueta, `#id`, `.clase` y `[atributo]` o `[atributo="valor"]`.
- `requireFile()` **con origen** es un archivo DEL PROYECTO: viaja en el paquete protegido y `public-site-import` rechaza uno
  distinto (`public-site-update` acepta una versión anterior del tuyo y coloca la de ahora); sin origen, lo tiene que traer el diseñador. `starterFile()` es una pieza de partida: la exportación la pone
  si no viene, y después es del diseñador.
- `handleAttributes()` declara prefijos de atributos que maneja el JavaScript del proyecto, para que el comprobador no los
  tome por algo que finge funcionar.

### La vista previa y las listas vacías

Dos formas de ver una lista sin filas en la vista previa, para comprobar el diseño del estado vacío:

- `?pcs-vacio=<recurso>` en la dirección de la página (varios, separados por coma: `?pcs-vacio=publications,team`)
  pinta esas listas con cero filas. Sin valor (`?pcs-vacio`), pinta **todas**.
- Un `data/<recurso>.js` con `items: []` también da cero filas, pero el proyecto no lo genera así (un contrato sin
  ejemplos fabrica tres filas) y la exportación regenera `site/data/`: para probar, `?pcs-vacio`. Con `items` ausente se
  toma una fila con los `example` de los campos; en los demás casos, la vista previa repite las filas que haya, en
  orden, hasta `count`.

`count` es el **máximo** de filas que pinta una `<pcs-list>`; su paginación la hace el JavaScript del diseño sobre las
filas ya pintadas. Una lista por atributo (`data-pcs-list`) pinta las primeras en el servidor y pide las siguientes y la
búsqueda con el JavaScript del kit, igual en la vista previa (con los ejemplos repetidos hasta 20 filas; al buscar, sin
repetir) y en el sitio servido (con el paginador del recurso).

### Una acción de formulario

`register(string $name, callable $definition)`. La definición se llama al pintar y devuelve
`['url' => string, 'attributes' => array<string,string>, 'js' => string[], 'css' => string[]]`: la dirección del POST (obligatoria; si falta o
está vacía, la acción se trata como no registrada y se anota), los atributos fijos del `<form>` y los JavaScript que esa
acción necesita, que se cargan en las páginas que la usan (junto con los globales del framework, ver «Activarlo»). `css`,
opcional, son sus hojas de estilo: van antes que las del diseño, que así puede cambiar su aspecto. La acción `contact` trae
la de sus avisos.

**El aspecto de los avisos de Contacto** se cambia en el CSS del diseño, en `:root`, con estas variables (todas opcionales):
`--contact-notice-background`, `-color`, `-border`, `-error`, `-success`, `-neutral`, `-width`, `-offset`, `-padding`,
`-radius`, `-shadow`, `-font-size`, `-z-index` y `-duration` (lo que tarda en irse: 6 s, y 12 s el aviso antirrobots, que es más largo; si el diseño la define, manda en todos). Traen valores
para claro y oscuro.

**En la vista previa** el formulario no se envía a nadie: valida los campos y, con la acción `contact`, enseña los mismos
avisos que el sitio servido, con una línea que dice que es una vista previa. Sale el de éxito; con `?pcs-form=error` en la
dirección de la página, el de error. De una acción del proyecto no se conocen los textos: enseña uno general.

## La caché

Cada página y cada parte se compila una vez y se guarda en `app/cache/public-site/<sitio>/` como
`<page|part>-<nombre>-<huella>.php` más un `.json` con sus metadatos (estáticos, partes que incluye, título y
descripción). `app/cache` no se sirve por web y git la ignora.

La **huella** cubre: el HTML de esa vista, la versión del motor, el archivo de reglas, los nombres de las marcas
registradas, los campos de cada recurso, las acciones de formulario, las imágenes de marca disponibles, el sitio y la lista
de páginas y partes. Por eso se invalida **sola**: cambiar el HTML, añadir una página, registrar una marca o cambiar los
campos de un recurso produce una huella nueva; al compilarla se borran las vistas anteriores de esa página o parte. Lo que
la huella **no** cubre es lo que se pinta cada vez: los datos de una lista, el idioma y las traducciones se leen en cada
petición, así que no hay nada que invalidar cuando cambian. La importación borra la caché del sitio al terminar. Cada
archivo se escribe de forma atómica; si no se puede escribir, se anota y se sirve la página del framework.

## Seguridad

Lo que hay que saber, en general:

- **El PHP del diseñador nunca se ejecuta.** Las etiquetas de código de servidor que aparezcan en su HTML salen como
  texto, y la importación las rechaza como error. En la vista compilada solo hay código que escribe el motor.
- **Los datos se escapan y las direcciones se filtran.** Todo valor de una lista, de un atributo o de un texto sale
  escapado; las direcciones solo admiten las formas esperadas (`http(s)://`, `mailto:`, `tel:` y rutas relativas) y, si no, salen vacías. Los
  atributos que pasan al elemento se escapan y no incluyen manejadores de eventos.
- **La importación rechaza lo peligroso**: archivos que un servidor podría ejecutar o interpretar como configuración,
  enlaces simbólicos, nombres de archivo con caracteres que permitirían salirse de su carpeta y direcciones que pisarían las
  del sistema.
- **No toca nada si algo falla**, y el sitio anterior sigue sirviendo.

## Límites conocidos

- **Sin marcas dentro de ninguna `<template>`.** No se resolverían: la importación lo señala con su línea, y `CHECK.html` da
  un error.
- **Una `<pcs-list>` no puede pintar filas de tabla.** Dentro de una `<table>`, el analizador la saca delante de la tabla.
  Para filas, una lista por atributo sobre el `<tbody>` (`<tbody id="filas" data-pcs-list="…"><template><tr>…`).
- **La ficha usa la dirección del módulo** (`/publications/<slug>/`), no una que elija el diseño; y **no hay todavía
  listado filtrado con la página del diseño** (`/<página>/<categoría>/`).
- **Una lista no se filtra por categoría ni por un parámetro de la dirección**: para tres listas de un mismo módulo
  (por ejemplo, tres categorías de Publicaciones), el proyecto registra un recurso por cada una, con su lector y su
  paginador.
- **`pcs-text` dentro de `<title>` no se resuelve.** El título es texto sin elementos; se traduce **entero**, con su texto
  literal como clave, en el grupo `public-site-<sitio>`.
- **Una marca registrada por el proyecto SIN regla no la conoce el comprobador del diseñador**: `CHECK.html` la señala
  como desconocida y la vista previa no la pinta. Con su regla y su vista previa, sí (ver «Una marca»).
- **No hay orden para restaurar un respaldo**: se hace moviendo las carpetas (ver «La orden de importar»).
- Las páginas viven en la raíz del sitio (`/<página>/`): no hay subcarpetas de páginas.

## Pruebas

Las suites: `unit-tests:core/public-site` (importar, compilar, pintar y exportar sobre un paquete sintético en un
temporal), `unit-tests:public-site/kit` (el kit del diseñador), `unit-tests:public-site/contract` (el contrato del
proyecto: el mismo veredicto en el servidor y en `check.js`), `unit-tests:public-site/lists` (las listas por atributo y
sus rutas), `unit-tests:public-site/lint`, `unit-tests:public-site/trace-scanner`, `unit-tests:public-site/record-compile`
(la ficha al importar y compilar), `unit-tests:public-site/record-serve` (la ficha al servir) y
`unit-tests:core/publications-record` (la ficha de Publicaciones).
