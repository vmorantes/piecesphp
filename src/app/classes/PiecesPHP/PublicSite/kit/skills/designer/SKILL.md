---
name: designer
description: Ayuda a un diseñador (o a su agente) a cambiar el sitio público de un proyecto PiecesPHP sobre su carpeta de diseño, sin programar y sin romper nada: qué puede tocar libremente, qué son las marcas `<pcs-…>` y las listas `data-pcs-…`, qué exige el proyecto y cómo comprobar antes de entregar. Úsala cuando se trabaje dentro de una carpeta con `site/`, `CHECK.html` y `pcs.json`, o cuando se diga «cambiar el diseño del sitio», «tocar la página», «preparar la entrega al programador».
---

# Trabajar en la carpeta de diseño de un sitio PiecesPHP

Esta carpeta es tu sitio. Lo que cambies aquí se ve igual en el proyecto real: se sube y se sirve, sin que nadie lo
vuelva a adaptar. Dos reglas: **las marcas `<pcs-…>` y los atributos `data-pcs-…` se respetan**, y **lo que exige el
proyecto se cumple** (`CHECK.html` lo da como error).

## 1. Lo que puedes tocar con total libertad

- **Todo el diseño**: el CSS, el JavaScript visual, las imágenes, las fuentes (en `site/assets/`), la maquetación de
  cada página (cada `.html` de `site/` y, las que cuelgan de un tema, de `site/pages/<tema>/`; la portada es
  `site/index.html`) y de cada pieza repetida (en `site/parts/`).
- **Páginas nuevas**: crea `site/<nombre>.html` copiando una existente. Enlázala con
  `<a href="<nombre>.html" data-pcs-link="<nombre>">texto</a>`. Si cuelga de otra, créala en `site/pages/<tema>/`, con el
  nombre `<tema>/<nombre>` en los enlaces y sus rutas desde ahí (`../../assets/…`).
- **Mover las marcas** de sitio dentro del diseño, y cambiar el HTML que hay alrededor y dentro de una `<template>`.

## 2. Las marcas, en una frase cada una

| Marca | Qué es |
| :-- | :-- |
| `<pcs-part name="menu">` | Aquí va la pieza `site/parts/menu.html`. Cámbiala una vez y cambia en todas las páginas. |
| `<pcs-link page="contact">` | Un enlace a otra página del sitio. El proyecto pone la dirección correcta y el idioma. Con `anchor="seccion"` va a una sección; con `current-class="…"` marca la página actual en el menú, y también la sección de una página que lleve `<meta name="pcs-parent" content="news">` o que esté en la carpeta de esa sección (`site/pages/news/…`); sin `current-class`, la sección no se marca. |
| `<pcs-meta>` | El título y la descripción para buscadores y redes. Va en el `<head>`. |
| `<pcs-image brand="logo">` | El logo (u otra imagen de la marca). El proyecto pone el real, también en modo oscuro. Admite `width`, `height`, `loading`, `decoding` y `sizes`; en el sitio real, el resto de atributos (salvo `class` y `alt`) no llega. |
| `<pcs-text key="…">` | Un texto que se traduce. Cambia el texto de dentro y el de `key` a la vez. |
| `<pcs-form action="…">` | Un formulario que recibe el sistema. Diséñalo como quieras; no cambies los `name` de sus campos. |

Cuatro de ellas pueden ir también **como atributo**, y dan lo mismo: úsalo cuando el elemento ya existe en tu diseño (se ve
y se edita en cualquier herramienta, y el enlace funciona también sin el lector); la etiqueta `<pcs-…>`, donde no hay
elemento.

```html
<a href="about.html" data-pcs-link="about">Nosotros</a>
<a href="about.html" data-pcs-link="about" data-pcs-anchor="equipo" data-pcs-text="about-team">El equipo</a>
<form class="form" data-pcs-form="contact">…</form>
<img src="assets/logo.svg" alt="" data-pcs-image="logo">
<h1 data-pcs-text="home-title">Bienvenido</h1>
```

- Los demás atributos de la marca van con `data-pcs-` delante (`data-pcs-anchor`, `data-pcs-current-class`); en la imagen,
  `alt`, `class`, `width` y los que ya son suyos se quedan tal cual.
- Tu `href`, tu `src` y tu `action` solo valen sin el lector: en el sitio los pone el proyecto.
- `data-pcs-text` va en un elemento que solo lleva texto. Con una etiqueta dentro (`<strong>`, `<br>`), usa `<pcs-text>`
  en cada trozo.
- Un `data-pcs-…` mal escrito no hace nada: `CHECK.html` avisa de los que no conoce.

En la vista previa ves datos de ejemplo (los de `site/data/`). En el proyecto real salen los de verdad. Para ver cómo
queda una lista vacía, abre la página con `?pcs-vacio=<recurso>` al final de la dirección (varios, separados por coma;
`?pcs-vacio` sola, todas).

Para ver el tema oscuro, pon `data-theme="dark"` en el `<html>` de la página y recarga (con `data-theme="auto"` sigue el
modo del equipo): la vista previa no lo pone sola. En el proyecto real lo pone el sistema, de fábrica `auto`, así que el
CSS tiene que responder a `html[data-theme="dark"]` y, con `html[data-theme="auto"]`, al modo del equipo del visitante.

El proyecto puede tener marcas propias (`PROJECT.md` las nombra): se usan igual que las de la tabla y se ven en la vista
previa, porque su script viene en `site/.pcs/project/`. Sus atributos los comprueba `CHECK.html` como los de las demás.

## 3. Las listas (noticias, publicaciones…)

Una lista es un elemento de tu diseño con el atributo `data-pcs-list`. Tu contenedor se queda como está (sus clases, su
rejilla); el sistema pone las filas dentro:

```html
<div class="grid-noticias" id="noticias" data-pcs-list="publications" data-pcs-count="8" data-pcs-url>
  <template><a href="{{url}}" class="card"><h3>{{title}}</h3><p>{{date}}</p></a></template>
  <template data-pcs-empty><p>No hay noticias</p></template>
</div>
<button type="button" class="boton" data-pcs-more="noticias">Cargar más</button>
<form role="search" data-pcs-search="noticias">
  <label for="buscar">Buscar</label> <input id="buscar" type="search" name="q">
  <label for="categoria">Categoría</label>
  <select id="categoria" name="category" data-pcs-filter="noticias" data-pcs-options><option value="">Todas</option></select>
</form>
```

- Dentro de la primera `<template>` diseñas UN elemento; `{{campo}}` es el dato (solo los campos de `site/data/`).
- `data-pcs-count`: cuántas filas se ven de entrada (1-50). `data-pcs-skip`: cuántas se salta (por ejemplo, para una
  destacada con `data-pcs-count="1"` y el resto en otra lista, junto a ella, con `data-pcs-skip="1"`).
- `<template data-pcs-empty>`: lo que se ve si no hay filas.
- `data-pcs-more="<id de la lista>"` en tu botón: «Cargar más». Se oculta solo cuando no quedan.
- `data-pcs-search="<id de la lista>"` en tu formulario, con un campo `name="q"`: la búsqueda, por el título (en la
  vista previa, sobre los datos de ejemplo; sin título, sobre su primer campo de texto).
- `data-pcs-filter="<id de la lista>"` en un `<select>`, un `<input>` o un `<button type="button">`: un filtro. Su `name` dice
  cuál, de los que trae `filters` en `site/data/`; el valor vacío no filtra. Se suma a la búsqueda. Con botones
  (`<button type="button" name="year" value="2026" data-pcs-filter="noticias">`), el elegido lleva
  `aria-pressed="true"`: dale su aspecto con `[aria-pressed="true"]`.
- `data-pcs-options` en ese `<select>`: el sistema añade sus opciones detrás de las tuyas, y una categoría nueva aparece
  sola. Un valor que escribas tú también filtra, igual en los ejemplos y en el sitio: el de una categoría es su nombre, en
  el idioma de la página (`<button type="button" name="category" value="Eventos" data-pcs-filter="noticias">`).
- `data-pcs-url` en la lista: la búsqueda y los filtros quedan en la dirección de la página, para compartirla o volver
  atrás. Ponlo en una sola lista por página.
- Funcionan igual en la vista previa (con los datos de ejemplo) y en el sitio real: no los programes. Tras cada tanda, la
  lista recibe el evento `pcs:items`: ahí tu JavaScript puede animar lo nuevo.
- `data-pcs-loading="<id de la lista>"` en un elemento con `hidden`: tu indicador de espera. Se ve solo mientras la
  lista pide más filas o busca; dentro puede ir `<pcs-image brand="loader-animation">`. Mientras espera, la lista
  lleva `aria-busy="true"` y recibe `pcs:loading` al empezar y `pcs:loaded` al terminar (también sin resultados o con error).
- `data-pcs-error="<id de la lista>"` en un elemento con `hidden` y `role="alert"`: tu aviso de fallo. Se ve si la lista no
  pudo cargar, hasta que se vuelve a intentar; las filas que había se quedan.

### La ficha de un registro

La página que se ve al pulsar una noticia de la lista. Es una página tuya de la raíz de `site/` (no la portada, ni la
de contacto, ni una parte), con una meta en su `<head>` y el molde de sus datos donde quieras:

```html
<head>
  <meta name="pcs-record" content="publications">
  …
</head>
…
<article class="noticia" data-pcs-record="publications">
  <template><h1>{{title}}</h1><img src="{{image}}" alt="{{title}}"><div class="texto">{{content}}</div></template>
</article>
```

- Una ficha por recurso. El molde es como el de una lista: `{{campo}}` de `site/data/`, sin marcas ni listas dentro, y
  la ficha no va dentro del molde de una lista. Un elemento no es lista y ficha a la vez.
- La meta va mejor en el `<head>`; en el `<body>` también vale. En una parte, no.
- No se enlaza con `<pcs-link>` ni con `<a href="ficha.html">`: se llega desde una lista, con `href="{{url}}"`. Su
  dirección, su título y sus metadatos los pone el sistema.
- Un campo que lleva HTML (el texto con formato) va solo dentro de un elemento, `<div>{{content}}</div>`, o solo en la
  `<template>` de la ficha, `<template>{{content}}</template>`, y entonces llena su elemento; nunca en una lista ni en
  un atributo.
- En la vista previa se ve el primer ejemplo; `?pcs-item=1` al final de la dirección pinta el segundo (se cuenta desde
  0), y al pulsar en una lista llegas al que pulsaste.
- Si la lista es de un recurso que no se puede paginar, `CHECK.html` avisa de que «Cargar más», la búsqueda y los
  filtros no harán nada.
- `<pcs-list resource="…">` es la forma anterior: sigue valiendo, pero sin «Cargar más», búsqueda ni filtros.

### El buscador de todo el sitio

Una lista más, la del recurso `search`: busca a la vez en tus páginas y en lo que publica el sistema. Va en una página de
resultados y, en la cabecera, un formulario normal lleva a ella:

```html
<!-- site/parts/menu.html -->
<form role="search" action="search.html" method="get">
  <label for="site-search">Buscar en el sitio</label> <input id="site-search" type="search" name="q">
  <button type="submit">Buscar</button>
</form>

<!-- site/search.html, con <meta name="robots" content="noindex"> en su <head> -->
<form role="search" data-pcs-search="results">
  <label for="query">Qué buscas</label> <input id="query" type="search" name="q"> <button type="submit">Buscar</button>
  <label for="kind">Tipo</label>
  <select id="kind" name="kind" data-pcs-filter="results" data-pcs-options><option value="">Todos</option></select>
</form>
<ul id="results" data-pcs-list="search" data-pcs-url>
  <template><li><p>{{kind}} <span class="date">{{date}}</span></p><h2><a href="{{url}}">{{title}}</a></h2><p>{{excerpt}}</p></li></template>
  <template data-pcs-initial><li>Escribe qué buscas.</li></template>
  <template data-pcs-empty><li>No hemos encontrado nada.</li></template>
</ul>
<button type="button" data-pcs-more="results">Cargar más</button>
```

- `<template data-pcs-initial>`: lo que se ve antes de escribir. Solo para una lista que no da nada sin un texto, como esta.
- `data-pcs-url` hace falta: es como llega lo escrito en la cabecera.
- `{{date}}` viene vacía en las páginas: que tu CSS no deje un hueco ni un separador suelto (`.date:empty`).
- La página de resultados lleva `noindex`: así no se encuentra a sí misma, aunque su lista esté en una parte. Ponlo en
  cualquier otra página que no deba salir.
- El valor del filtro `kind` es la clave, no el texto que se ve: `pages`, `publications` y las demás que haya en
  `site/data/search.js`. Con `<select data-pcs-options>` sale sola; en pestañas o botones se escribe:
  `<button type="button" name="kind" value="publications" data-pcs-filter="results">Noticias</button>`.
- En el sitio real se busca en el texto de tus páginas y también por el nombre que les dan los enlaces que llevan a
  ellas, incluidos los de una parte; en la vista previa, en el título y el resumen de los ejemplos. No se busca en el texto
  de las piezas de `site/parts/`, ni en los rótulos, las opciones y los botones de los formularios y las listas, ni dentro
  de una marca del proyecto.
- No tiene ficha: cada resultado lleva a su propia página.
- Si ninguna página ni parte lleva `data-pcs-list="search"`, el sitio no tiene buscador.
- Tras crear la página, `site/data/search.js` no la conoce hasta que el proyecto vuelve a exportar: en la vista previa no
  sale, en el sitio real sí.

## 4. Lo que no se hace

- Cambiar el nombre de una marca, de sus atributos o de los `data-pcs-…`, o inventar marcas nuevas.
- Usar en una lista un `{{campo}}` que no está en `site/data/`, o editar `site/data/` (lo genera el proyecto).
- Poner otras marcas, u otra lista, dentro de la `<template>` de una lista: en el sitio real no se resuelven. Dos
  listas van una junto a otra.
- Escribir PHP, o meter el contenido del sistema (noticias, textos traducibles) escrito a mano en el HTML.
- Mover el `<script src=".pcs/pcs.js">` del `<head>` de una página: va antes de cualquier otro script, sin `async` ni
  `defer`; en una página de `site/pages/`, con los `../` que le tocan.
- Tocar `site/.pcs/`, `pcs.json`, `PROJECT.md` (las reglas del proyecto: se leen, no se cambian), `tools/` ni el andamiaje de agente (`AGENTS.md`, `CLAUDE.md`, `.agents/`, `.claude/`, `.cursor/`).
- Cambiar los archivos de la integración del proyecto (sus scripts, estilos o documentos de `site/`, los que nombra
  `PROJECT.md`): vienen en el paquete y `CHECK.html` da error si cambian. Si hace falta otro, pide el paquete nuevo.

## 5. Antes de entregar

1. Abre `CHECK.html` (doble clic), elige esta carpeta y corrige hasta **0 errores** y sin avisos. Cada problema dice el
   archivo, la línea y qué hacer. También son errores lo que el proyecto exige a tus páginas (un elemento, un texto o un
   archivo que su sistema necesita): terminan con «Lo pide el proyecto, no el kit»; si crees que sobra, habla con su
   equipo. Y lo que el servidor no aceptaría: un archivo que no existe (también en el `url()` de tu CSS), un nombre
   escrito con otras mayúsculas que el archivo (en el servidor, `Logo.png` y `logo.png` son dos archivos), un archivo de
   tu paquete pedido con la dirección de otro dominio (tu dominio de pruebas) y un guion de sistema (`.sh`, `.bat`,
   `.ps1`). Son **avisos** (se entrega igual, pero conviene atenderlos) las imágenes de más de 300 KB, lo que finge
   funcionar, los `alt` que faltan y un servicio ajeno que el proyecto no conoce. `.DS_Store`, `Thumbs.db` y `__MACOSX/` no
   cuentan. Si cambiaste algo de `site/parts/`, pulsa «Actualizar el paquete»: la vista previa lee las partes de un paquete
   (`site/parts/parts.js`, que también lleva la lista de recursos), porque con doble clic el navegador no deja leer
   archivos sueltos.
2. Abre `site/index.html` y repasa cada página en escritorio y en móvil. Con Node 22, dos órdenes ayudan a medir (se
   lanzan desde la raíz de la carpeta y no se tocan): `node tools/site-census.mjs`, cada elemento que se pulsa o se rellena
   y si hace algo; y `node tools/site-compare.mjs --a=site --b=https://…`, qué se puede tocar solo en una de dos versiones
   del sitio (tu carpeta y la publicada, por ejemplo).
3. Si tu herramienta tiene subagentes, lanza `design-reviewer` antes de dar el trabajo por terminado.
4. Entrega `site/` comprimida, con tu `DESIGN.md` si lo cambiaste (la carpeta entera también vale). No quites páginas sin
   decirlo: el proyecto se para si falta una que ya tenía. El programador la recibe con una orden y, si algo no estuviera bien, el proyecto no se rompe: sigue sirviendo la versión anterior.

## 6. Si necesitas un dato que no existe

Un dato nuevo (un campo más en una lista, un tipo de contenido que el sistema no tiene) es lo único que pide trabajo de
programación. Pídeselo al equipo del proyecto con la página y el campo; mientras, diseña con un dato de ejemplo parecido.
