# El diseño del sitio público «{{site}}»

Para quien recibe los diseños y se los devuelve al diseñador. No hace falta programar.

- **La primera vez** (de un diseño cualquiera a este sitio) no está aquí: está en la documentación del framework, «Adaptar una
  plantilla, de principio a fin» (`source-docs/project/docs/piecesphp/new-features/adaptar-plantillas.md`).
- **Todas las órdenes se escriben en la carpeta principal del proyecto**, la que tiene `bin/`, `files/` y `src/`. En Visual
  Studio Code: menú Terminal, «Nuevo terminal».
- **Son para el ordenador donde se desarrolla**, no para el servidor.
- **Commitear** es guardar un cambio en la historia del proyecto. Ninguna orden de esta guía sube nada a internet.

## 1. La idea, en tres frases

1. **La carpeta `site/` del diseñador es el sitio.** Los mismos archivos funcionan en su ordenador, con datos de ejemplo, y
   aquí, con los datos reales.
2. **Una orden recibe su diseño y otra le prepara el paquete siguiente.** Entre las dos, tú miras el cambio y lo commiteas.
3. **Si algo está mal, la orden se para, no cambia nada y dice qué falla.** El sitio sigue como estaba.

## 2. Qué hay y dónde

| Qué | Dónde | Quién lo toca |
| :-- | :-- | :-- |
| El diseño original, tal como llegó | `files/design/base/` | Nadie |
| La copia del diseño, igual que el sitio | `files/design/adaptado/` | La orden de recibir |
| Las reglas del proyecto y lo pendiente; viajan con el paquete | `files/design/PROJECT.md` | El equipo del proyecto |
| Los paquetes para el diseñador (git no los guarda) | `files/design/paquetes/` | La orden de empaquetar |
| El sitio que se sirve | `src/app/view/{{site}}/` y `src/statics/{{site}}/` | La orden de recibir. **Nunca a mano** |
| Los tres últimos respaldos (solo en este ordenador) | `src/app/backups/public-site/` | La orden de recibir |

## 3. Recibir una entrega

El diseñador te manda un `.zip`. Déjalo **fuera del proyecto**, por ejemplo en Descargas, y no hace falta descomprimirlo.

**Paso 1. Pregunta qué cambiaría.** No toca nada:

```bash
bin/public-site-compile "/ruta/a/la-entrega.zip" check=yes
```

Cambia lo que va entre comillas por la ruta de tu archivo. Truco: escribe `bin/public-site-compile` y un espacio, y arrastra el
archivo a la terminal; la ruta se escribe sola.

**Va bien si** dice «Comprobado: se puede recibir». Encima salen los archivos y las páginas que cambiarían.

**Paso 2. Recíbelo:**

```bash
bin/public-site-compile "/ruta/a/la-entrega.zip"
```

**Va bien si** dice «Colocado», «Al día» y qué páginas cambiaron. **Si sale ERROR**, se ha parado: busca su mensaje en el
apartado 7.

**Un AVISO no para nada:**

- «El paquete no trae `pcs.json`» y «no trae `DESIGN.md`: se conserva el del sitio» son lo normal, porque al diseñador le pedimos
  solo `site/`. No le pidas el paquete entero, aunque el aviso lo diga, ni le reenvíes esos dos.
- Los demás, léelos y pásaselos al diseñador.

También vale una carpeta en lugar del `.zip`, y basta con que traiga `site/`.

## 4. Mirar qué cambió y commitear

**Paso 1. Mira las páginas que dijo la orden** en el sitio de tu ordenador, en grande y en pequeño (como en un móvil).

**Paso 2. Mira los archivos.** Esta orden solo los enseña:

```bash
git status --short -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
```

`M` es cambiado, `D` es quitado y `??` es nuevo. En Visual Studio Code, «Control de código fuente» enseña lo mismo, línea a línea.

**Salen más archivos de los que dijo la orden, y es normal:** cada uno está dos veces, en la copia y en el sitio, y además salen
`pcs.json` y `parts.js`, que los rehace la orden. Se commitean con los demás.

**Paso 3. Commitea solo el diseño:**

```bash
git add -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
git commit -m "feat(design): entrega del diseñador" -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
```

Vale tal cual, pero ayuda mucho decir qué cambió: cambia `entrega del diseñador` por algo como `el menú y las fotos de la portada`,
sin comillas dentro. Es lo que leerás el día que quieras volver atrás.

**Va bien si** la orden del paso 2 ya no enseña nada. Si no te gusta lo que ves, no commitees: ve al apartado 5.

## 5. Volver atrás

### 5.1 Lo acabo de recibir y no lo he commiteado

```bash
git stash push --include-untracked -m "diseño apartado" -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
```

El diseño vuelve a estar como en el último commit. Lo demás del proyecto no se toca. **Nada se pierde**: el cambio queda
apartado. Si te arrepientes, y no has apartado otra cosa después, vuelve con:

```bash
git stash pop
```

### 5.2 Ya lo commiteé

**Paso 1. Busca la versión buena.** Salen las diez últimas, la más nueva arriba, con su código, su fecha y su mensaje:

```bash
git log -10 --date=short --format="%h  %ad  %s" -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
```

**Paso 2. Aparta lo que tengas sin commitear en el diseño** con la orden de 5.1. Si no hay nada, lo dice y no pasa nada.

**Paso 3. Trae esa versión.** Cambia `CODIGO` por el suyo, las letras y números del principio de su línea:

```bash
git restore --source=CODIGO -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
```

**Paso 4. Míralo y commitéalo** como en el apartado 4, con este mensaje: `fix(design): vuelve al diseño anterior`. La versión
que no gustó sigue en la historia.

### 5.3 Lo que había antes no estaba en git

Es raro: solo pasa si alguien cambió el sitio y no lo commiteó. Cada vez que recibes una entrega se guarda un respaldo, y quedan
los tres últimos:

```bash
ls -1 src/app/backups/public-site/
```

**Cuál es el tuyo.** El nombre lleva el año, el mes, el día, la hora, el minuto y el segundo, todo seguido. Cada respaldo guarda lo
que había **antes** de recibir a esa hora. Elige el de la hora en que recibiste la entrega que lo estropeó.

Primero, aparta lo que haya sin commitear con la orden de 5.1. Después, cambia `NOMBRE` por el del respaldo y pega todo junto:

```bash
RESPALDO="src/app/backups/public-site/NOMBRE"
VUELTA=$(mktemp -d)
mkdir "$VUELTA/site"
cp -r "$RESPALDO/view/pages" "$VUELTA/site/pages"
mv "$VUELTA"/site/pages/*.html "$VUELTA/site/"
cp -r "$RESPALDO/view/parts" "$VUELTA/site/parts"
cp -r "$RESPALDO/statics" "$VUELTA/site/assets"
bin/public-site-compile "$VUELTA"
```

Recibe el respaldo como si fuera una entrega. Como cualquier entrega, guarda un respaldo nuevo, y sale el más viejo. Míralo y
commitéalo (apartado 4).

## 6. Darle su paquete al diseñador

Hazlo después de commitear (apartado 4):

```bash
bin/public-site-package
```

**Va bien si** dice qué archivo dejó: `{{site}}-diseno-<fecha>-<código>.zip`, en `files/design/paquetes/`. Envíaselo con este
mensaje:

> Descomprime la carpeta y empieza por `GUIDE.html`. Trabaja siempre sobre este paquete, el último. Antes de devolverlo, abre
> `CHECK.html` y corrige hasta que dé 0 errores. Devuélveme la carpeta `site/` en un `.zip`, y tu `DESIGN.md` si lo cambiaste.

Para dejarlo en otro sitio, di una carpeta nueva, fuera del proyecto. Ella no puede existir, y la que la contiene sí:

```bash
bin/public-site-package destination="/ruta/a/una/carpeta-nueva"
```

Deja dos cosas: esa carpeta, con el paquete abierto, y a su lado el `.zip` que se envía, `{{site}}-<fecha>.zip`.

## 7. Si se para

Cuando una orden se para, dice el motivo y, casi siempre, «Qué hacer». Hazle caso primero. Esto es lo que significan:

### Al recibir

| Qué dice | Qué haces |
| :-- | :-- |
| Hay errores, con su archivo y su línea | Nada ha cambiado. Copia el texto y envíaselo al diseñador: su `CHECK.html` le dice lo mismo. Cuando lo corrija, repite |
| Falta una página: «el paquete no trae … página(s) del sitio», «se perdería `site/X.html`», o un enlace que «apunta a `pages/X.html`, que no existe» | Pregúntale si la quitó a propósito. Si no, que la devuelva. Si sobra de verdad, lee «Si sobra una página», aquí debajo |
| `files/design/adaptado/` tiene cambios sin commitear | Commitéalos (apartado 4) o apártalos (5.1), y repite |
| No encuentra `site/`, o hay más de una | El `.zip` no es el que toca, o trae dos copias. Pídele un `.zip` con una sola carpeta `site/` |
| Hay un archivo que no se admite (`.php`, `.sh`, un enlace, una ruta que se sale) | No es diseño. Que lo quite y te lo devuelva |
| El nombre o la versión de formato de `pcs.json` no coinciden, o «El paquete dice que es el sitio «X»», y la copia es el sitio «Y» | Es el paquete de otro sitio, o se tocó ese archivo. Si es de este, que te devuelva solo `site/` |
| «Este archivo es del proyecto y llegó cambiado» | Lo tocó el diseñador. Que lo deje como venía en su paquete y te lo devuelva. Si necesita ese cambio, que lo pida: lo hace quien programa |
| Aviso: un archivo del proyecto llegó en una versión anterior y se ha puesto el de ahora | No se para, y no es culpa del diseñador: el proyecto cambió después de darle su paquete. Al terminar, dale uno nuevo (apartado 6) |
| «Lo pide el proyecto, no el kit» | O el diseñador quitó algo que venía en su paquete, o el proyecto pide algo nuevo. Pregúntale si lo quitó: que lo devuelva. Si no, pásale el texto a quien programa |
| «Falta el sitio instalado» | Una orden anterior se cortó, o alguien quitó el sitio. Sigue lo que dice «Qué hacer», en su orden, y repite la tuya. Si no lo ves claro, pásale el texto a quien programa |
| Aviso: el sitio no estaba instalado y hay un respaldo suyo | No se para: se coloca como la primera vez. Es lo normal si volviste atrás (5.1) sin haber commiteado nunca el diseño |
| Una página pasa de 2 MB | Lleva dentro imágenes, estilos o scripts. Que el diseñador los saque a `assets/` |
| Falta una lista o un formulario que el sistema no conoce | Necesita programación. Pásale el texto a quien programa |
| El sitio quedó colocado, pero no la copia de `files/design/adaptado/` | Repite la misma orden con el mismo archivo: termina lo que faltaba |
| Aviso: el sitio tiene cambios a mano sin commitear, que se reemplazan y quedan en el respaldo | No se para. Alguien tocó el sitio a mano. Si sale con `check=yes`, pregúntale antes de recibir. Si ya recibiste y hacían falta, están en el respaldo de esa hora (5.3) |
| Aviso: el paquete es de una versión anterior del kit | No se para. Al terminar, dale un paquete nuevo (apartado 6) |
| El sitio lleva rastro de la metodología | El diseño usa una palabra reservada del equipo de desarrollo. Pásale el texto a quien programa: se cambia, o se permite en `PROJECT.md` |
| Ya hay otra orden en marcha | Espera a que termine y repite |
| Falta la ruta, o hay más de una | Pon la ruta entre comillas |

**Si sobra una página**, primero ningún enlace puede llevar a ella. Si el menú, el pie u otra página la enlazan, la orden se para por
esos enlaces, también con `remove-pages=yes`: que el diseñador los quite y te lo devuelva. Después, recíbelo así:

```bash
bin/public-site-compile "/ruta/a/la-entrega.zip" remove-pages=yes
```

### Al empaquetar

| Qué dice | Qué haces |
| :-- | :-- |
| Hay algo sin commitear, y lo nombra | Si es el diseño, apartado 4. Si es `PROJECT.md`, con la orden de aquí debajo. Si es otro archivo, pregunta a quien programa |
| Un archivo que viaja lo ignora git | Pregunta a quien programa: ese archivo tiene que estar en la historia |
| Falta `PROJECT.md`, o su línea `## Pendientes conocidos` | Créalo o añade la línea; si no hay nada pendiente, debajo escribe `Ninguno` |
| `PROJECT.md` es más viejo que la integración | Alguien cambió lo que el proyecto le da al diseñador. Lee `PROJECT.md`, corrige lo que ya no sea verdad y commitéalo. Si no hay nada que corregir, repite con `force=yes` detrás |
| Aviso: la carpeta y el sitio no son iguales | El `.zip` ya se ha hecho, con lo de la copia: no lo envíes hasta resolverlo. Alguien cambió uno de los dos a mano. Lee «Si la copia y el sitio no son iguales», aquí debajo |
| El `.zip` ya existe, en `files/design/paquetes/` | Ya hiciste el paquete hoy, y nada ha cambiado desde entonces: envía ese |
| El `.zip` ya existe, en otra carpeta (con `destination=`) | **No envíes ese**: su nombre solo lleva la fecha y puede ser uno viejo. Muévelo o bórralo, y repite |
| La carpeta de destino ya existe | Di otra que no exista |
| La carpeta de origen no tiene `site/` y `pcs.json` | Todavía no hay un diseño adaptado: empieza por la guía de la primera vez, la del principio |

Para commitear `PROJECT.md`:

```bash
git add -- files/design/PROJECT.md
git commit -m "docs(design): PROJECT.md al día" -- files/design/PROJECT.md
```

**Si la copia y el sitio no son iguales**, alguien cambió uno de los dos a mano. Pregunta cuál es el bueno:

- **El de la copia** (`files/design/adaptado/`): aparta lo que haya sin commitear (5.1), pásala al sitio con la orden de aquí debajo
  y commitea (apartado 4). Si el cambio bueno está sin commitear, commitéalo antes: si no, lo apartarías.
- **El del sitio, o no lo sabes**: para, y pregunta a quien programa. Esa orden lo borraría del sitio.

```bash
bin/public-site-compile files/design/adaptado
```

### En cualquiera de las dos

- **«No hay repositorio» o «es una orden del equipo de desarrollo»**: estás en un servidor, o en una copia sin historia. Hazlo en
  el ordenador donde se desarrolla.
- **Un dato que no vale o que no conoce**, como `check=si`: está mal escrito. Son `check=yes`, `remove-pages=yes` y `force=yes`, tal
  cual, sin espacios. Corrígelo y repite.
- **«No existe el archivo o el directorio»** al escribir `bin/…`: no estás en la carpeta principal del proyecto.
- **«Allowed memory size» o «Maximum execution time»**: el paquete pesa demasiado o tiene una página mal cerrada, y no se ha tocado
  nada. Pásale el texto y el `.zip` a quien programa.
- **Otra cosa**: copia todo el texto y pásaselo a quien programa. No borres nada.

## 8. Con un asistente

Ábrelo en la carpeta principal del proyecto y pégale uno de estos dos textos.

Para recibir (cambia la ruta):

> El diseñador me ha devuelto `/ruta/a/la-entrega.zip`. Recíbelo siguiendo los apartados 3 y 4 de `files/design/LEEME.md`: primero
> con `check=yes`. Si se para, no arregles el diseño ni repitas con otras opciones: dame el texto exacto y dime qué hacer según
> el apartado 7. Si pasa, recíbelo de verdad y dime, página por página, qué cambió. No commitees ni subas nada hasta que yo lo diga.

Para empaquetar:

> Prepara el paquete del diseñador siguiendo el apartado 6 de `files/design/LEEME.md`. Si se para, dame el texto exacto y dime qué
> hacer según el apartado 7; no uses `force=yes` sin preguntarme. Si sale, dime la ruta del `.zip` y qué hay en «Pendientes
> conocidos» de `files/design/PROJECT.md`. No commitees ni subas nada.

## 9. Comprobar en diez minutos que todo funciona

Al terminar, el sitio queda como estaba. Si un paso no hace lo que dice, avisa a quien programa. Quedan tres restos:

- **Un cambio apartado en git**, el de tu prueba. No estorba: déjalo ahí.
- **Un `.zip`** en `files/design/paquetes/`. Puedes borrarlo: git no lo guarda.
- **Un respaldo más** del sitio, y con él sale el más viejo de los tres. Si necesitas alguno (5.3), no hagas esta prueba todavía.

1. **Empieza limpio.** Esta orden no tiene que enseñar nada:

   ```bash
   git status --short -- files/design/adaptado src/app/view/{{site}} src/statics/{{site}}
   ```

2. **El paquete.** Escribe `bin/public-site-package` y descomprime el `.zip` en tu escritorio. Si dice que ya existe, usa ese.
3. **La vista previa.** Abre `site/index.html` con doble clic: se ve el sitio, con datos de ejemplo.
4. **El comprobador.** Abre `CHECK.html` y elige esa carpeta: 0 errores.
5. **Un cambio.** Abre `site/index.html` con un editor de texto, cambia una palabra que se vea y guarda.
6. **El ensayo.** Recibe esa carpeta con `check=yes` (apartado 3): dice que cambiaría `index`. La orden del punto 1 sigue sin
   enseñar nada.
7. **De verdad.** Repite sin `check=yes`: la palabra nueva se ve en el sitio de tu ordenador.
8. **Volver atrás.** Usa la orden de 5.1: vuelve la palabra de antes, y la orden del punto 1 no enseña nada.
9. **Un error a propósito.** En la carpeta del escritorio, borra una página que no sea `index.html` y recíbela otra vez. Se para
   y nombra la página; si el menú u otra página la enlazan, lo que salen son esos enlaces rotos. La orden del punto 1 sigue sin enseñar nada.
