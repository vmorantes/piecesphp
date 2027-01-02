# AGENTS.md — carpeta de diseño de un sitio PiecesPHP

Esta carpeta es el sitio público de un proyecto, en el formato que PiecesPHP sirve tal cual: lo que cambies se ve igual
en el sitio real. Antes de trabajar, lee `DESIGN.md` (las reglas del diseño, si existe) y `PROJECT.md` (las reglas del
proyecto), y después la skill `designer` (`.agents/skills/designer/SKILL.md`, también copiada
en `.claude/skills/designer/`) y la guía (`GUIDE.html`). En Cursor, las reglas de `.cursor/rules/` resumen lo mismo.

## Dónde está cada cosa

- `site/`: el sitio. `site/index.html` es la portada; cada página, un `.html` en la raíz de `site/`.
- `site/pages/<tema>/<página>.html`: las páginas que cuelgan de un tema, hasta cuatro niveles contando la página. Se nombran
  con su carpeta (`data-pcs-link="about/workshop"`) y se sirven en `/about/workshop/`. La portada del tema es la página de la
  raíz, `site/about.html`, nunca un `index.html` en su carpeta. Sus rutas se escriben desde donde está
  (`../../assets/site.css`, `../../.pcs/pcs.js`); las de una parte, siempre como desde `site/`. Marcan solas en el menú la
  sección de su tema: el enlace a `about` que lleva `current-class`.
- `site/parts/`: lo que se repite (menú, cabecera, pie). `site/assets/`: CSS, JS, imágenes y fuentes.
- `site/data/`: los datos de ejemplo de la vista previa (los genera el proyecto: no se tocan). `site/.pcs/`: el motor de
  la vista previa (no se toca). `site/parts/parts.js`: el paquete de partes (y la lista de recursos) que lee la vista previa con
  doble clic; lo rehace `CHECK.html` («Actualizar el paquete») al cambiar una parte.
- `CHECK.html`: el comprobador. `GUIDE.html`: la guía. `pcs.json`: el manifiesto (no se toca).
- `tools/`: dos órdenes para medir, con Node 22 y desde la raíz de esta carpeta. No se tocan. `node tools/site-census.mjs`
  lista cada elemento que se pulsa o se rellena y dice cuáles no hacen nada; `node tools/site-compare.mjs --a=site
  --b=https://…` abre las dos versiones y dice qué se puede tocar solo en una. Ayudan: la puerta es `CHECK.html`.
- `DESIGN.md`: las reglas del diseño, del diseñador (se cambian como el resto del diseño). `PROJECT.md`: las reglas del
  proyecto, con lo que queda pendiente (no se toca).

## Las normas

- El diseño es libre: maquetación, CSS, JS visual, imágenes, fuentes, páginas nuevas.
- Las marcas `<pcs-…>` y los atributos `data-pcs-…` de las listas se respetan: no se renombran, no se inventan, y una
  lista solo usa los `{{campo}}` de `site/data/`. En un `<pcs-form>`, los `name` de los campos no cambian.
- `pcs-link`, `pcs-form`, `pcs-image` y `pcs-text` tienen dos formas que dan lo mismo. Por atributo (`<a href="about.html"
  data-pcs-link="about">`, `<form data-pcs-form="contact">`, `<img data-pcs-image="logo">`, `<h1 data-pcs-text="clave">`)
  cuando el elemento ya existe en el diseño: se ve y se edita en cualquier herramienta, y el enlace funciona también sin
  el lector. `<pcs-…>`, donde no hay elemento. Los demás atributos de la marca, como `data-pcs-<atributo>`
  (`data-pcs-anchor`, `data-pcs-current-class`). `data-pcs-text`, solo en un elemento sin etiquetas dentro.
- Las listas van por atributo sobre el contenedor del diseño (`data-pcs-list`, `<template>`, `<template data-pcs-empty>`,
  `data-pcs-more`, `data-pcs-search`, `data-pcs-filter` con `data-pcs-options`, `data-pcs-url`): «Cargar más», la búsqueda
  y los filtros no se programan. Un filtro lleva en `name` uno de los de `site/data/`; su valor vale lo mismo en los
  ejemplos y en el sitio, y `data-pcs-options` hace que un valor nuevo aparezca solo. `<pcs-list>` es la forma anterior.
  Volver atrás con las filas cargadas y el aviso a un lector de pantalla los pone el kit: no los programes.
- Un formulario que lleva a una página se escribe como un enlace (`action="search.html"`), sin `/` delante.
- El buscador de todo el sitio es una lista más, `data-pcs-list="search"`, en una página de resultados con
  `<meta name="robots" content="noindex">` (así no se encuentra a sí misma, aunque la lista esté en una parte), con
  `data-pcs-url`, su formulario `data-pcs-search` y `<template data-pcs-initial>` para antes de buscar. En la cabecera,
  `<form action="search.html" method="get">` con un campo `name="q"`. No lleva ficha (`pcs-record`). El
  valor de su filtro `kind` es la clave (`pages`, `publications` y las demás de `site/data/search.js`), no el texto que se
  ve: con `data-pcs-options` sale sola; en un botón se escribe. No se busca en el texto de las partes (el nombre que un
  enlace suyo da a una página sí cuenta), ni en los rótulos, las opciones y los botones de los formularios y las listas, ni
  dentro de una marca del proyecto; y si ninguna página ni parte lista `search`, el sitio no tiene buscador.
- La ficha de un registro es una página de la raíz de `site/` (ni la portada, ni la de contacto, ni una de `site/pages/`, ni una parte) con
  `<meta name="pcs-record" content="<recurso>">` en su `<head>` (en el `<body>` también vale; en una parte, no) y,
  donde van los datos, un elemento con `data-pcs-record="<recurso>"` y su `<template>` con `{{campo}}`, el mismo molde
  que una lista, sin listas dentro y nunca dentro del molde de una lista. Una por recurso. No se enlaza con
  `<pcs-link>` ni con `<a href>`: se llega desde una lista, con `{{url}}`. Un campo de tipo html va solo dentro de un
  elemento (`<div>{{content}}</div>`) o solo en la `<template>` de la ficha (`<template>{{content}}</template>`), nunca
  en una lista ni en un atributo. En la vista previa, `?pcs-item=<n>` elige el ejemplo.
- Las marcas del proyecto (las que nombra `PROJECT.md`) traen su vista previa en `site/.pcs/project/`: se usan como las
  del kit y no se tocan.
- El contenido del sistema (listas, textos traducibles, metadatos) va siempre por marca, nunca escrito a mano.
- Nunca: PHP, Shadow DOM, dependencias nuevas para la vista previa, ni cambios en `site/.pcs/`, `pcs.json`,
  `PROJECT.md`, `AGENTS.md`, `CLAUDE.md`, `tools/`, `.agents/`, `.claude/` o `.cursor/`.
- Dentro de la `<template>` de una lista no van otras marcas ni otras listas: en el sitio real no se resuelven.
- La integración del proyecto (sus scripts, estilos y documentos de `site/` que nombra `PROJECT.md`) viene en el paquete
  y no se cambia: `CHECK.html` da error si cambia.
- Cada página lleva `<script src=".pcs/pcs.js"></script>` en su `<head>` (con sus `../` si está en `site/pages/`), antes de
  cualquier otro script y sin `async` ni `defer`: no se mueve.
- Los nombres de archivo se escriben tal cual, con sus mayúsculas: en el servidor `Logo.png` y `logo.png` son dos
  archivos. Nada del paquete se pide por la dirección de otro dominio, y no van guiones de sistema (`.sh`, `.bat`,
  `.ps1`): `CHECK.html` lo da como error. Las imágenes, de menos de 300 KB.
- Nada se da por terminado sin `CHECK.html` con 0 errores (también los que exige el proyecto: terminan con «Lo pide el
  proyecto, no el kit») y sin avisos (salvo los que `PROJECT.md` anota como pendientes), y cada página revisada en
  escritorio y en móvil.

## Delegación

Trabaja con subagentes cuando la herramienta lo permita (están en `.claude/agents/`):

| Para | Lanza | Cuándo |
| :-- | :-- | :-- |
| Saber dónde está algo (qué página usa una parte, qué CSS afecta a un elemento, qué campos tiene una lista) | `design-explorer` | Cuando haya que buscar en muchos archivos; si ya sabes cuáles son, léelos tú |
| Adaptar un diseño NUEVO que aún no está en el formato | `design-adapter` | Una sola vez por diseño |
| Revisar antes de dar algo por terminado | `design-reviewer` | Siempre, antes de entregar |

Sin subagentes (por ejemplo en Cursor), sigue los mismos pasos tú: localiza, cambia, revisa con la lista de
`design-reviewer` y pasa `CHECK.html`.
