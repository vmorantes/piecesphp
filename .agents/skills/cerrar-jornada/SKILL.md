---
name: cerrar-jornada
description: >
  Ritual obligatorio para CERRAR un día de trabajo como arquitecto de PiecesPHP, o para cerrar un
  tramo antes de parar. Deja el árbol limpio, reescribe `.agents/estado/AHORA.md` con las nueve
  respuestas que `abrir-jornada` va a exigir, poda lo que ya no sirve y entrega al PO el resumen con
  su forma fija. Invócala cuando se diga «cerramos», «cerrar jornada», «paramos por hoy», «cierra el
  tramo», cuando el PO pida parar, y antes de proponer un relevo de sesión.
---

# Cerrar jornada

La pareja de `abrir-jornada`, y la que hace el trabajo de verdad: **abrir solo puede leer lo que
cerrar escribió**. Nace de la misma petición del Product Owner del 2026-10-03, y de su exigencia
anterior: un sistema de herencia *«volátil, pero que nunca falte ni mienta»*.

Las dos palabras importan y son las dos mitades de esta skill. **Volátil**: lo que ya no sirve se
borra, porque documentación muerta la lee un agente como verdad. **Que nunca falte ni mienta**: lo
que queda tiene que bastar para que una sesión recién nacida trabaje, y tiene que ser verdad en el
momento en que se escribió.

## 1. Cuándo se ejecuta

- **Al final de un tramo**, siempre.
- **Cuando el PO pide parar.** La ronda en vuelo **se termina** primero: nunca se deja un árbol a
  medio commitear (regla 30).
- **Antes de proponer un relevo** de cualquiera de las dos sesiones.
- **Cuando la sesión note que va a compactarse** y haya algo sin depositar.

**Ninguna jornada termina con el árbol sucio** (PO, 2026-09-15): un árbol sucio no le deja empujar.
Si el arquitecto escribió documentación después de la última ronda, **abre otra ronda corta** para
que el coder la commitee. Esa ronda es parte del cierre, no del día siguiente.

## 2. El orden del cierre

### 2.0. Antes del árbol: la bandeja del PO y los reportes sin anotar

Dos lecturas que no están en este repositorio y que el cierre no puede saltarse.

**La primera es la bandeja del PO, si el proyecto la tiene** (`.agents/scripts/vikunja.py` solo existe en el repositorio de PiecesPHP; en un clon, este paso se salta). `abrir-jornada` ya obliga a revisarla; el cierre también, y por un motivo medido:
el 2026-10-06 el PO marcó una tarea como hecha y el cierre de esa jornada se escribió sin verlo, así que `AHORA.md`
pasó la noche pidiéndole algo que él ya había hecho.

```bash
python3 -B .agents/scripts/vikunja.py revisar
```

Lo que salga se reparte **antes** de escribir `AHORA.md`: lo que contestó, a `decisiones-del-po.md` y `abierto.md`; lo que
marcó hecho, fuera de `PO.md` §3; lo que preguntó, a `PO.md` §2. **Si `revisar` falla**, el cierre sigue, pero el
resumen al PO lo dice con esas palabras: «no pude leer tu Vikunja». **Y no se espera**: se lanza en segundo plano, porque
Vikunja es una herramienta más y todo lo que importa vive en el repositorio (PO, 2026-10-14).

**La segunda es la cadena con el coder.** Se comprueba que **ningún reporte recibido esté sin anotar** y que ninguna
ronda enviada siga en vuelo. Si una lo está, se termina primero (§1): nunca se cierra con una ronda a medias.

### 2.1. Primero el árbol, que es lo único que no se puede arreglar mañana

```bash
git -C . --no-optional-locks status --short
```

Todo lo del arquitecto que esté sin commitear se reparte en su ronda: el código en commits propios,
la documentación en `docs:` y `.agents/estado/` en su `docs(estado):` aparte. Lo que quede sin
commitear se **nombra** en el resumen al PO, con el motivo.

**Y el scratchpad, vacío de trabajo.** El scratchpad se pierde con la sesión. Toda instrucción, ADR o documentación
redactada ahí y sin depositar se copia ENTERA, antes de este paso, a una sección «Borradores» del archivo del tramo (o
a su sitio del árbol si no hay ronda en vuelo), y entra en el commit de estado. «Si se pierde, sale del ADR» no vale:
el 2026-11-30 se perdió la instrucción JPZ así y hubo que reescribirla (PO: «las cosas no se dejan en ningún temporal»).

### 2.1bis. El reporte se deposita en el tramo, y el cierre se anota al RECIBIRLO

**Una ronda se anota como cerrada cuando llega su reporte, nunca cuando sale su instrucción.** Es el defecto que el PO
señaló el 2026-10-07: el cierre de esa jornada escribió `#1010` como «en vuelo» cuando sus dos commits ya estaban
hechos, y la segunda apertura de ese mismo día tuvo que preguntarle al coder por un reporte que ya existía.

**Y el reporte deja rastro en disco.** Un reporte vive solo en el canal, así que un `/clear` en cualquiera de las dos
sesiones lo borra sin dejar prueba de que se envió. Por eso, **al recibir cada reporte**, el arquitecto pega en el
archivo del tramo (§2.4) una línea con: el número, la hora, el estado, **los hashes de los commits** y los cuatro
números. Con eso, una sesión nueva reconstruye la cadena desde el repositorio y no desde la memoria de nadie.

Lo que NO se pega: salidas enteras de verificación, ni nada que lleve un secreto. **Sí se pega el veredicto de la
verificación en una línea** (suites, PHPStan, LIMPIA o no): es lo único del reporte que git no guarda.

**La ronda de cierre se parte en DOS** (PO, 2026-11-06: perder el reporte del cierre «es porque tu cierre de jornada fue
mediocre»). Si el commit del estado va DENTRO de la última ronda con contenido, su reporte llega por fuerza después del
último commit y ningún disco lo recoge: un `/clear` lo borra, con el veredicto de la verificación entera que avala la
etiqueta. Por eso:

1. **La ronda con contenido** (documentación; si se etiqueta, versión, verificación ENTERA, etiqueta, `master` y
   `last-stable`; si no, la PARCIAL de la última ronda de producto, si no corrió ya después de su último commit, y
   `verificar.sh`: ADR 0101) **NO
   commitea el estado.** Su reporte se anota en el tramo al recibirlo, con el veredicto en una línea.
2. **La ronda del estado** solo commitea `.agents/estado/`. Todo lo que diría su reporte se lee en git (el hash y el
   árbol vacío): perderlo no pierde nada. La siguiente apertura la anota como heredada midiendo, sin pedir nada.

Pasó el 2026-11-06 con `#2492`/`#2493`: la etiqueta `v10.8.0` quedó puesta y la salida de su ENTERA, perdida.

**Cuando el rastro falta** —porque el canal se perdió— se escribe lo que se puede medir y **se marca lo que no**:
«reconstruido desde git; los cuatro números, SIN VERIFICAR». Un hueco dicho es estado; un hueco tapado con una
suposición es una trampa.

### 2.2. Después `AHORA.md`, contra el contrato de las nueve

`AHORA.md` se reescribe **entero**, no se le añade al final. Tiene que contestar, en este orden y
sin que haga falta otro archivo, **las nueve preguntas de `abrir-jornada` §3**:

| Sección obligatoria | Contesta |
| :-- | :-- |
| **Sesiones** (con las dos órdenes de `/rename`) | 1 |
| **En vuelo** | 2 |
| **Los contadores** (`#NNN` y `A-NNN`) | 3 |
| **Espera al PO** (cada punto con su `P<n>` y su predeterminado) | 4 |
| **Mandato vigente**, con quién lo nombró | 5 |
| **Qué falta**: EL ORDEN DEL PO (§6, escalones A urgente, B a medias, C lo que falta de la versión, D la siguiente mayor), con lo cerrado fuera y lo nuevo al final de su escalón; «Al retomar» apunta a su primer punto y no nombra trabajo elegido por el arquitecto | 5 y 6 |
| **Decidido y sin implementar**, con su ADR | 7 |
| **Autorizaciones vigentes**, con su ADR | 8 |
| **Trampas del área en curso**, con su puntero a `.agents/context/` | 9 |

**El tope: 200 líneas.** Más generoso que las 120 de antes, porque el PO pidió expresamente que si
`AHORA.md` es tan importante tenga límites más amplios. Pero sigue siendo un tope, y por un motivo
medible: un archivo que una sesión nueva no lee entero no es estado, es archivo. El tope se comprueba
en el cierre y se vigila por máquina (§4).

**Si no cabe, no se sube el tope: se poda.** Lo que sobra casi siempre es historia, y la historia
tiene su sitio.

### 2.3. La poda, con sus reglas

Tres reglas, y son las que se vigilan por máquina:

1. **Un solo bloque «al retomar»**, con su lista en orden: con dos, uno siempre acaba rancio.
2. **Ninguna decisión vive en `AHORA.md`.** Una decisión va a un ADR y `AHORA.md` la **apunta**. Si
   la decisión solo está aquí, el día que se poda se pierde; y si está en los dos sitios, el día que
   cambia miente uno de los dos.
3. **Lo cerrado sale en la ronda que lo cierra**, no «cuando se limpie». Un plan cumplido se borra;
   lo que valga la pena de él ya está en la bitácora, el ADR o el `CHANGELOG`.

Y lo demás, por su sitio (regla 60):

- **`tramos/`**: se conservan los 10 más recientes; uno más viejo se borra cuando lo que importaba
  está en la bitácora, un ADR o el `CHANGELOG`.
- **`abierto.md`**: lo cerrado sale con su commit; lo nuevo del día entra con su destino. **Toda decisión del PO del día
  tiene su línea aquí y en `decisiones-del-po.md`**: es la comprobación que faltó con la P51 (`pendientes.md` 497).
- **`decisiones-del-po.md`**: lo revocado se tacha con quién lo sustituye; nada se borra.
- **`roadmap.md`**: lo cerrado sale.
- **`context/`**: lo que el código ya no hace se borra; una trampa cubierta por una puerta se queda
  en una línea con el nombre de la puerta.
- **ADR**: nunca se borran; se reemplazan.
- **Las «correcciones al registro»**: una fila que lleva días diciendo «pendiente» **miente sobre sí
  misma**. En el cierre se resuelve o se convierte en línea de `abierto.md`, y la fila se va.

El arquitecto decide y ejecuta; si le sirve, lanza un agente de uso general a medida para la auditoría (ADR 0100).

### 2.4. El archivo del tramo

Se cierra el de `.agents/estado/tramos/` con la duración, las rondas, los hallazgos, lo que falló y
cómo se resolvió. Es lo que `abrir-jornada` lee en tercer lugar para saber **por qué** se cortó donde
se cortó.

### 2.4bis. La guía personal del PO, al día

`<carpeta del equipo>/guia-piecesphp-para-po` (ADR 0016): la escribe **y la commitea** el arquitecto. En cada cierre:

1. **El historial del día** en `docs/historial.md`, con su tabla «Qué se hizo | A qué afecta | Dónde», sacado del
   `CHANGELOG` y del tramo, nombrando las cosas por su nombre en pantalla.
2. **Las páginas que el día dejó falsas**: por cada entrada nueva del `CHANGELOG`, buscar su tema en `docs/` (`grep`)
   y corregir lo que ya no sea verdad.
3. Un commit `docs:` en ese repositorio, y su hash en `AHORA.md` §1.

La comprobación: la fecha de la entrada más nueva del historial es la de hoy, si hoy cambió algo para él. Nace del
2026-10-23: el PO preguntó si la guía seguía al día y no lo estaba. Su historial se había parado el 6 de octubre, y dos
páginas decían algo falso desde la ronda de esa tarde. Este paso no existía, y la regla 30 («la documentación es parte
de hecho») no bastó sin él.

### 2.5. Y la memoria nativa, al final

Se guarda el cierre, y **solo lo que ya vive en el registro, con su puntero** (`AGENTS.md` regla 9).
Si al escribirlo aparece algo que el registro no tiene, **eso es el hallazgo**: se sube al registro
primero y luego se guarda el puntero.

## 3. El resumen al PO, con su forma fija

**No en prosa suelta** (PO, 2026-09-15). Identificador `A-NNN` en la primera línea, **hora con
minuto y segundo** (PO, 2026-10-03), secciones numeradas, y estos cinco puntos:

1. **Rondas y duración**: `#NNN`–`#NNN`, de hh:mm a hh:mm.
2. **Cerrado**: qué, con sus commits.
3. **Encontrado y decidido**: con los ADR, si los hay.
4. **Falló por el camino**: y cómo se resolvió. **Incluidos los fallos propios**, con esas palabras.
5. **Espera al PO**: lista numerada que pueda contestar punto por punto, **cada punto con su
   contexto y su predeterminado**. Él no ha visto el trabajo: se le contextualiza.

**Y todo preparado, y al PO solo el empuje** (PO, 2026-11-25: «se supone que me dejas todo listo y solo me das la
instrucción de empuje»; «tampoco me diste el empuje de la doc pública»). Antes del resumen:

- **Cada versión etiquetada sin distribuir**, en orden y una a una: `bin/make-distribution <versión> <ruta de la
  distribución>` y las órdenes de su `PUBLICAR.txt` **salvo el push** (preparar, comprobar las dos cifras, commit,
  etiqueta, `last-stable`). Lo hace el coder; si su clasificador lo niega, el arquitecto con la orden del PO.
- **La documentación pública de `last-stable`**: `bin/docs desplegar <copia local del sitio>` y su commit, con rutas
  (`git add -- docs`, nunca `-A`), si la copia no tiene ya esa versión.
- **Cada repositorio que va por delante de su remoto**: el framework, la distribución, el sitio de la documentación,
  los cuatro paquetes y el tema. Se mide sin tocar los remotos, contra las copias locales
  (`git rev-list --left-right --count <remoto>/<rama>...<rama>`), y se dice que esa copia puede estar rancia. Un
  repositorio sin nada por subir se nombra igual, con su «nada». **Antes de repetirle un empuje ya pedido se mira el
  `reflog` de `origin/<rama>` de esa copia**: el 2026-12-28 se le pidió toda la tarde algo que había subido por la mañana.
- **En `PO.md` §3 y en el chat, solo las órdenes de empuje**, exactas, pegables y con la ruta literal
  (`bin/push-all …`, `git -C <ruta> push …`). Nunca «sube lo de hoy», y nunca una orden que no sea el empuje.

Y las dos órdenes de renombrado otra vez, al cierre, para que las tenga a mano la próxima vez
(regla 30).

**Y el mismo resumen, corto, al correo del PO, con `mail-notify`, si la máquina lo tiene** (`command -v mail-notify`; si
no, el resumen va solo en el chat y se dice una vez; PO, 2026-11-23) (PO, 2026-10-02 y 2026-10-05: «repórtame al
correo y acá»). Es una herramienta suya de esta máquina (`~/.local/bin/mail-notify`), que envía con el SMTP de su
propio `.env`:

```bash
mail-notify -s "PiecesPHP · <fecha>: <titular>" -f <resumen>.md --json
```

- **Sin `--to`**: el destinatario es el que él configuró. **Nunca se abre su `.env`**: tiene sus credenciales.
- **El resumen va en un `.md` de la carpeta de temporales** (regla 40 §3), que fija el formato. **Mini**: lo hecho, lo que necesita de él y dónde
  está el detalle. El largo vive en el chat y en `.agents/estado/`.
- **Se da por enviado solo si responde `"ok": true` con salida 0.** Si falla, se le dice en el chat.
- **No es un «archivo a su otro dispositivo»**: el 2026-10-05 el arquitecto le mandó el resumen así, en vez de por
  correo, y el PO no sabía de qué le hablaba. El canal es el correo.

## 4. Las puertas, para que esto no dependa de la disciplina

`verificar.sh` ya comprueba el tope, el bloque único, los contadores y los puntos `S` (`cadena.py`).
La bandeja del PO, los reportes sin anotar y la guía se miran a mano, **y se dice que se hizo a mano**:

| Puerta | Qué comprueba | Falla si |
| :-- | :-- | :-- |
| **El tope** | `AHORA.md` ≤ 200 líneas | Lo pasa |
| **Un solo «al retomar»** | Cuenta los bloques de arranque de `AHORA.md` | Hay más de uno |
| **Los contadores** | El `A-NNN` de `AHORA.md` contra el último del buzón de `PO.md`; el `#NNN` contra el último mensaje de la cadena | No cuadran |
| **La bandeja del PO, revisada** | Que este cierre corrió `vikunja.py revisar` (§2.0), si el guion existe | Existe y no se corrió |
| **Ningún reporte sin anotar** | Que cada reporte recibido tiene su línea en el archivo del tramo, y que ninguna ronda enviada sigue en vuelo (§2.0, §2.1bis) | Falta una |
| **La guía, al día** | Que la entrada más nueva de `historial.md` de la guía no es anterior a la última entrada del `CHANGELOG` (§2.4bis) | Es anterior |
| **Los puntos `S` cuadran** | Que las etiquetas `S` que nombra `AHORA.md` existen en `PO.md`, y al revés | Sobra o falta una |

Son del arquitecto —`.agents/` es suyo— y las implementa el coder en una ronda, con su prueba de
rechazo: **una puerta que no se ha visto fallar no se ha visto funcionar**.

Las tres últimas nacen del 2026-10-07: el cierre de la víspera no miró la bandeja del PO y dejó `AHORA.md` pidiéndole
algo ya hecho; un `/clear` borró la prueba de que un reporte se había enviado; y el punto `S7` vivía en `AHORA.md` sin
estar en `PO.md`, que es el único sitio donde deben vivir las cosas del PO (`pendientes.md` 425.4 y 426.1).

## 5. Lo que este cierre NO es

- **No es un volcado de la conversación.** La bitácora es una entrada por tarea cerrada, no una
  transcripción. Lo que no cambie lo que alguien hará mañana, no entra.
- **No da por hecho lo que nadie usó.** Una entrega visible sin su censo funcional (ADR 0088) entra en el resumen como
  «sin verificar su función», no como hecha.
- **No es un sitio para decidir.** Si en el cierre aparece una decisión, se escribe su ADR y
  `AHORA.md` lo apunta.
- **No es opcional cuando el día acabó mal.** Un día que termina con un fallo propio se cierra
  igual, y el fallo entra en el punto 4 del resumen. Un cierre que omite un fallo es peor que el
  fallo.
