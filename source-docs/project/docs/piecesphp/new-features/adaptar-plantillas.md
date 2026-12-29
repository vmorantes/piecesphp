# Adaptar una plantilla, de principio a fin

Este manual cuenta el recorrido completo: llega un diseño web de un cliente o de un equipo de diseño, se adapta **una
sola vez**, PiecesPHP lo sirve como sitio público del proyecto, y el equipo de diseño sigue cambiándolo sin programar.
La referencia técnica (las marcas, las órdenes, cómo ampliarlo) está en [El sitio público por marcas](sitio-publico.md).

## El resultado: un adaptado, dos sitios funcionales

Del diseño sale **un solo adaptado** y de él, **dos sitios web funcionales**:

| | Versión del diseñador | Versión integrada |
| :-- | :-- | :-- |
| Dónde | `files/design/adaptado/`; se abre con doble clic | La sirve el proyecto, tras importar |
| Datos | De ejemplo, que simulan al detalle lo real | Los reales, del proyecto |
| Qué funciona | Todo: enlaces, menús, formularios (sin enviar), listas con «cargar más» y búsqueda | Todo, de verdad |
| Quién lo hace | La adaptación | La integración del proyecto |
| Terminada cuando | Su censo funcional no tiene ningún «falso» | El censo, repetido sobre el sitio servido, tampoco |

**La primera entrega es la del diseñador, y es la que importa primero**: al recibir un diseño, lo primero es dejar
`files/design/adaptado/` funcionando con datos de ejemplo y devolvérselo. Del diseño se toca **solo lo imprescindible**,
y para dos cosas: que sea adaptado (las partes y las marcas) y que funcione (lo que finge). Ni reordenar, ni renombrar,
ni limpiar, ni partir archivos: cuanto menos se cambie, menos pierde el diseñador y antes sigue trabajando sobre lo
adaptado.

**Los tres lugares**, cada uno con un solo dueño:

| Lugar | Qué es | Se edita |
| :-- | :-- | :-- |
| `files/design/base/` | El export del diseñador, tal cual llegó | No: cada entrega nueva es un commit |
| `files/design/adaptado/` | El sitio adaptado: `site/` (con su `.pcs/`), `pcs.json` y, si el diseñador lo trajo, `DESIGN.md` | Sí: es donde se adapta. No lleva el comprobador ni las instrucciones del asistente: los pone la exportación |
| `src/app/view/<sitio>/` y `src/statics/<sitio>/` | Lo que genera la importación | Nunca a mano |

**Los dos pasos:**

- **a) Adaptar y devolver.** Corto y prioritario: se adapta, se comprueba y se devuelve el adaptado al diseñador, con el
  aviso de que siga trabajando desde él.
- **b) Integrar.** Después: los contratos reales de las listas, importar, activar el sitio y repetir el censo funcional
  sobre lo servido.

## 1. Qué entra y qué sale

- **Entra** cualquier sitio que funcione en un navegador: páginas `.html`, su CSS, su JavaScript, imágenes y fuentes.
  Un export de Webflow, una plantilla comprada o un prototipo hecho a mano valen igual. Si la herramienta del diseñador
  compila (React, Vue, un generador estático), se adapta su **salida estática**, no su código fuente.
- **Sale** una carpeta con el formato de PiecesPHP: el sitio tal cual en `site/`, con unas pocas marcas `<pcs-…>` donde
  van datos del sistema, más un comprobador, una guía y las instrucciones para el asistente de IA del diseñador.
- **Lo que no entra nunca**: código de servidor del diseñador. Un `.php` (o cualquier guion de servidor) se rechaza al
  importar. Si el diseño traía un formulario con su propio PHP, ese formulario pasa a `<pcs-form>` y lo recibe el
  framework. Revisa además que ese PHP no lleve credenciales escritas: si las lleva, avisa a quien corresponda para que
  se cambien.

## 2. El recorrido, en ocho pasos

Los pasos 1 a 4 son el paso **a)** (adaptar y devolver); el 5 es del diseñador; del 6 al 8, el **b)** (integrar).

| Paso | Quién | Qué |
| :-- | :-- | :-- |
| 1 | Desarrollo | Prepara las reglas del proyecto y la carpeta de partida |
| 2 | Desarrollo (con su asistente) | Adapta el diseño una vez, con lo que finge corregido |
| 3 | Desarrollo | Comprueba con `CHECK.html` y hace el censo funcional |
| 4 | Desarrollo | Exporta el adaptado y se lo entrega al equipo de diseño |
| 5 | Diseño | Cambia lo que quiera, comprueba y devuelve la carpeta |
| 6 | Desarrollo | Importa al proyecto y activa el sitio |
| 7 | Desarrollo | Revisa el sitio servido contra la versión del diseñador |
| 8 | Desarrollo | Importa lo que el diseño devuelva después (y vuelve atrás si hiciera falta) |

### 2.1 La carpeta de partida

Antes de exportar, el proyecto necesita `files/design/PROJECT.md`: las reglas del proyecto que viajan con el paquete.
Sin él, la orden de exportar el paquete falla sin escribir nada. Créalo una vez, desde la raíz del proyecto, con estas
dos secciones (la orden exige la línea `## Pendientes conocidos`, que puede ir numerada; «Censo funcional» lo lee una
persona):

```bash
mkdir -p files/design
cat > files/design/PROJECT.md <<'EOF'
# Reglas del proyecto

## Censo funcional

Cada elemento interactivo de cada página (enlace, botón, campo, formulario, lista, menú, vídeo) y cada recurso externo,
con su estado (funciona, falso o pendiente) y su plan.

## Pendientes conocidos

Ninguno
EOF
```

El export del diseñador, tal cual llegó, se guarda en `files/design/base/`. La carpeta de partida del adaptado sale de
la exportación hacia `files/design/adaptado/`:

```bash
bin/cli public-site-export site=<nombre> destination=files/design/adaptado
```

El nombre del sitio, en minúsculas y sin espacios (por ejemplo `clinica`). Si el sitio no está importado, la carpeta sale
del sitio de ejemplo del kit con ese nombre, y se sustituye por el diseño. Dentro de `files/design/` la orden deja solo
el sitio: `site/` (con `.pcs/`), `pcs.json` y `DESIGN.md` si el origen lo trae; sin comprobador, guía ni `PROJECT.md`.
`files/design/adaptado` no puede existir antes (su carpeta padre, `files/design`, sí).

**Con Publicaciones o Contacto apagados**, el sitio de ejemplo sigue trayendo sus listas y su formulario: la exportación lo avisa
y sale igual. Al adaptar, quita esas piezas (o enciende el módulo): mientras estén, la importación falla y dice cuáles son. Sin Publicaciones
también sobran `news.html`, `news-item.html` y «Noticias» en el menú.

### 2.2 Adaptar

La adaptación es **una refactorización, no un rediseño**: el sitio adaptado se ve y se lee exactamente igual que el
original. Las reglas, en corto:

1. **Todo el sitio**: cada página del original tiene la suya en `site/`, con el mismo nombre; la portada es
   `site/index.html`.
2. **Mover, no reescribir**: el marcado se copia tal cual. El CSS, el JS, las imágenes y las fuentes van a
   `site/assets/` intactos; solo se corrigen las rutas.
3. **Lo repetido** (cabecera, menú, pie) pasa a `site/parts/<nombre>.html`, y en cada página queda
   `<pcs-part name="<nombre>">`.
4. **Marcas solo donde hay dato del sistema**:

   | Si en el diseño hay… | Va |
   | :-- | :-- |
   | un enlace a otra página del sitio (o a una sección suya) | `<pcs-link page="contact">texto</pcs-link>` (`anchor="seccion"` para la sección; `current-class="activo"` para marcar la página actual en el menú) |
   | título, descripción y vista previa para redes | nada: el SEO del framework llega por defecto y sustituye el del diseño. `<pcs-meta></pcs-meta>` en el `<head>` solo si debe llegar aunque el proyecto lo excluya, o con `structured-data="off"` si el diseño trae su propio JSON-LD |
   | el logo u otra imagen de la marca | `<pcs-image brand="logo" width="…" height="…"></pcs-image>` (las dimensiones del original) |
   | un texto que se traduce | `<pcs-text key="Texto">Texto</pcs-text>` |
   | una lista (tres o más elementos con la misma estructura: noticias, testimonios…) | `<pcs-list resource="publications" count="3"><template>…{{title}}…</template></pcs-list>` |
   | un formulario que recibe el sistema | `<pcs-form action="contact">…</pcs-form>` |

5. **Lo que finge se corrige; lo demás, no se mejora.** Un campo que es un dibujo, un botón que es un `<div>`, un
   `href="#"`, una imagen sin `alt` o un formulario que no envía se sustituyen por el elemento verdadero con la misma
   apariencia (el CSS que haga falta, en `site/assets/css/adaptation-fixes.css`, aparte del del diseñador) y la
   corrección se anota para el diseñador. **Un destino de enlace que no se sabe no se inventa**: se deja y se anota en
   «Pendientes conocidos». Ni textos, ni clases, ni páginas que no estaban; las mejoras de gusto se anotan para después.
6. **El lector de la vista previa**: cada página lleva `<script src=".pcs/pcs.js"></script>` en su `<head>`, sin
   `async` ni `defer` y **antes de cualquier otro `<script>`**, para que las partes estén pintadas cuando corra el
   JavaScript del diseño. El comprobador avisa si no está así.
7. **Las listas, en la versión del diseñador**: simulan al detalle cómo serán, no solo su aspecto.
   - `count` es el **máximo** de filas que pinta la lista. Si el diseño trae «cargar más», paginación o búsqueda, el
     JavaScript del diseño los hace sobre las filas ya pintadas, igual en la vista previa y servido. Más allá de
     `count`, lo resuelve el proyecto en su integración.
   - Para ver la lista vacía, abre la página con `?pcs-vacio=<recurso>` (varios, separados por coma; `?pcs-vacio` sin
     valor, todas). `site/data/` lo genera el proyecto: no se edita.
   - Si el módulo que da los datos aún no existe, el proyecto registra un contrato **estimado** (lector vacío, con al
     menos `count` ejemplos distintos para que «cargar más» no repita). Servido, esa lista sale vacía y Avisos del
     sistema lo dice. Ver [El sitio público por marcas](sitio-publico.md), «Un recurso estimado».

**Con un asistente de IA**, la carpeta trae lo necesario: la skill `adapt-design` con el procedimiento completo (primero
un mapa de páginas, partes y datos; después la ejecución; y cuándo está terminado) y, en las herramientas que admiten
subagentes, el adaptador `design-adapter` y el revisor `design-reviewer`. Abre el asistente en la carpeta de trabajo, no
dentro de `site/`.

### 2.3 Comprobar y hacer el censo funcional

**El comprobador.** `CHECK.html` viaja solo en el paquete del diseñador (la carpeta de `files/design/adaptado/` no lo
lleva): para abrirlo, exporta el paquete como en 2.4 a una carpeta temporal fuera del repositorio y ábrelo desde allí.
Con doble clic, elige la carpeta y corrige hasta que no quede ningún aviso. Cada aviso dice el archivo, la línea y qué
hacer; además de las marcas, avisa de lo que finge, de los recursos que se cargan de dominios desconocidos (y es un
error una ruta local disfrazada) y de los bloques copiados. Si cambiaste una parte, pulsa «Actualizar el paquete»: la
vista previa de doble clic lee las partes de un paquete (`site/parts/parts.js`, que también lleva la lista de recursos),
porque el navegador no deja leer archivos sueltos.

Abre `site/index.html` y compara página a página con el original, en escritorio y en móvil.

**El censo funcional, por quien no adaptó.** Una adaptación no está terminada sin él: cada elemento interactivo de cada
página (enlace, botón, campo, formulario, lista, menú, vídeo) y cada recurso externo, con su estado (funciona, falso o
pendiente) y su plan. Lo hace **un agente distinto del que adaptó** (ADR 0088): quien construyó no firma su propio
censo. Lo recorre y lo usa elemento por elemento (con `bin/navegador`) y lo escribe en la sección `## Censo funcional`
de `files/design/PROJECT.md`. Lo que quede sin resolver va en `## Pendientes conocidos`, con su página y su motivo.
Mientras esa lista tenga algo sin decisión del Product Owner, **no se publica**.

### 2.4 Entregar al equipo de diseño

```bash
bin/cli public-site-export from=files/design/adaptado committed=yes zip=yes
```

Cuando el proyecto ya tiene sus guiones (2.6), es `bin/public-site-package`. Antes, commitea `files/design/`: `committed=yes`
se para si algo de lo que viaja no está en la historia.

Deja `<nombre>-diseno-<fecha>-<commit>.zip` en `files/design/paquetes/`, que git ignora: es lo que se envía. Para dejarlo en
otro sitio, `destination=<carpeta nueva, fuera del repositorio>`. Lleva su sitio, el comprobador, la guía
(`GUIDE.html`), los datos de ejemplo de cada recurso del proyecto, `PROJECT.md` (las reglas del proyecto, con el censo y
los pendientes; los permisos que trae el paquete para la herramienta de agentes que los admite le niegan editarlo), el
`DESIGN.md` del sitio si lo tiene, y las instrucciones para su asistente, también para Cursor: un `AGENTS.md`, dos
skills, tres subagentes, los permisos que impiden tocar lo que no se toca y dos reglas de Cursor. **No lleva ningún otro
archivo de agente**: la orden lo comprueba con una lista exacta y falla si encuentra uno.

Diles que abran la carpeta (la de arriba, no `site/`) en su herramienta, que empiecen por `GUIDE.html` y que **sigan
trabajando desde esa versión**.

### 2.5 El equipo de diseño trabaja

Cambian con libertad el diseño de `site/`: maquetación, CSS, JavaScript visual, imágenes, fuentes, páginas nuevas. Lo
único que respetan son las marcas, `site/.pcs/` y `site/data/`. Antes de devolverlo, `CHECK.html` sin errores. **Basta con
devolver `site/`**, y su `DESIGN.md` si lo cambiaron; la carpeta entera también vale.

### 2.6 Importar y activar (paso b)

```bash
bin/cli public-site-import folder=/ruta/de/trabajo site=<nombre> check=yes   # solo comprueba
bin/cli public-site-import folder=/ruta/de/trabajo site=<nombre>             # comprueba y coloca
```

`folder=` es la carpeta con `site/` y `pcs.json`: la que el diseñador devolvió o `files/design/adaptado`, dada como ruta
absoluta o relativa a la raíz del proyecto, como en la exportación.

La importación da el mismo veredicto que `CHECK.html`. Si algo falla, **no toca nada** y dice qué y dónde. Si va bien, coloca las páginas y las partes en `app/view/<nombre>/` y los
estáticos en `statics/<nombre>/`, y guarda lo anterior en `app/backups/public-site/`.

Antes de importar, **los recursos de las listas tienen que estar registrados**: uno sin registrar hace fallar la
importación. Si el módulo todavía no existe, regístralo estimado; si existe, con su lector real (sección 3).

Para que el sitio se sirva, en `src/app/config/config.php`:

```php
$config['public_site'] = '<nombre>';
```

Desde ese momento, su `index.html` es la portada del proyecto y su `contact.html`, la página de contacto; las demás
páginas se sirven en `/<página>/`. Una página que el sitio no trae sigue siendo la del framework.

**Commitea el sitio colocado**: `src/app/view/<nombre>/`, `src/statics/<nombre>/` y la línea de `src/app/config/config.php`,
junto con `files/design/`. Las órdenes de
cada día comparan con lo commiteado, y sin eso no hay a qué volver.

**Y deja listas las órdenes de cada día**, una sola vez: escribe los dos guiones y la guía de este proyecto, y commitéalos.

```bash
bin/cli public-site-project-files
```

### 2.7 Revisar lo servido

Recorre cada página servida por el proyecto contra la versión del diseñador: las listas con datos reales (o vacías, si
el recurso es estimado), los enlaces, los formularios (que llegan a su destino) y las páginas interiores (que cargan su
CSS y su JavaScript). La primera vez que se pide una página, PiecesPHP la compila y la guarda en caché; un cambio en la
carpeta se nota al volver a importar. Repite aquí el censo funcional (2.3), ahora sobre el sitio servido y también por
quien no lo construyó: «todas las páginas responden» no es una verificación.

### 2.8 Recibir lo devuelto

```bash
bin/public-site-compile /ruta/a/lo-devuelto.zip
```

Admite el zip o la carpeta, enteros o solo con `site/`. Comprueba, coloca el sitio, pone al día `files/design/adaptado/` y dice
qué páginas cambiaron. No commitea: revisa el cambio en tu editor, míralo en el sitio local y commitéalo tú.

Si algo está mal, no cambia nada y el sitio sigue sirviendo la versión anterior. Si el paquete no trae una página que el sitio
tenía, también se para: si de verdad sobra, repite con `remove-pages=yes`. Con `check=yes` solo dice qué cambiaría. **Para volver atrás** tras una
importación buena que no gusta, sigue el apartado 5 de `files/design/LEEME.md`: devuelve a la vez el sitio y la copia de
`files/design/adaptado/`. No muevas a mano las carpetas del respaldo: la copia quedaría distinta del sitio.

## 3. Cuando el diseño pide un dato que el sistema no tiene

Es el único caso que pide programar. Un recurso nuevo para `<pcs-list>` se declara con su contrato (nombre, campos con
tipo y ejemplo, y de dónde salen los datos reales) en el `routes()` de un módulo del proyecto; una acción nueva para
`<pcs-form>`, igual. Si el módulo aún no existe, el contrato se registra **estimado**, para poder adaptar y devolver sin
esperarlo. Después, una exportación nueva lleva sus datos de ejemplo al equipo de diseño. Cómo se registran:
[El sitio público por marcas](sitio-publico.md), «Ampliarlo desde un proyecto».

## 4. Problemas frecuentes

- **`CHECK.html` dice que se cambió una pieza que no se toca**: se editó `site/.pcs/`, `pcs.json` o el andamiaje del
  asistente. Vuelve a pedir la carpeta o restaura ese archivo desde el original.
- **Una parte cambiada no se ve en la vista previa**: falta «Actualizar el paquete» en `CHECK.html`.
- **La importación rechaza un archivo**: es un guion de servidor (`.php`, `.phtml`, `.sh`…), un `.htaccess` o un enlace
  simbólico. Se quita de la carpeta: nada de eso es diseño.
- **Una página pasa de 2 MB**: lleva escritos dentro imágenes, estilos o scripts. Van en `site/assets/`.
- **Una página choca con una dirección del sistema** (`admin`, `core`, `statics`…): renómbrala.
- **Dentro de una lista no se resuelven otras marcas**: lo que va dentro de su `<template>` es HTML y `{{campo}}`.
- **La exportación avisa de que la carpeta y el sitio importado no son iguales**: alguien cambió `files/design/adaptado/` y no
  lo importó. Pásalo primero: `bin/public-site-compile files/design/adaptado`.
- **La exportación falla por `PROJECT.md`**: falta `files/design/PROJECT.md` o su línea `## Pendientes conocidos`; o la
  integración cambió después de su último commit: revísalo, commitéalo y repite.
- **La orden de recibir dice que hay cambios sin commitear**: `files/design/adaptado/` tiene trabajo que se perdería.
  Commitéalo o descártalo antes.
- **Una lista sale vacía en el sitio servido y avisa Avisos del sistema**: su recurso es estimado; falta registrar el
  lector real del módulo.
