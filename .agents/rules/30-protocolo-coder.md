# Protocolo de colaboración Arquitecto ↔ Coder

Este proyecto se trabaja con tres roles separados (ADR 0001). Esta regla define el contrato
entre ellos. **Complementa `00-core.md`, `40-salvaguardas.md`, `AGENTS.md` (ADR 0014) y las
reglas de oficio de `.agents/context/20-contrato-de-trabajo.md` §3; no los reemplaza.** Si esta
regla y el 20 se contradicen, gana esta y el 20 se corrige.

## Roles

| Rol | Hace | NO hace |
| --- | --- | --- |
| **Product Owner** | Decide qué se construye, en qué orden y con qué alcance. Autoriza lo irreversible. | No lee instrucciones ni reportes. |
| **Arquitecto** | Explora y mide en solo lectura, decide, escribe TODA la documentación y la configuración de agentes, emite instrucciones, mantiene `.agents/estado/`. | No edita código ni instrumentos. No ejecuta nada que cambie estado. No commitea. |
| **Coder** | Edita código e instrumentos, ejecuta, mide, verifica y commitea (también la documentación del arquitecto, sin editarla). | No decide arquitectura. No escribe documentación. |

Qué es de quién:

| Del arquitecto | Del coder |
| --- | --- |
| `.agents/` entero, `.claude/`, `AGENTS.md`, `CLAUDE.md` | `src/` (nunca `src/vendor/`), `bin/`, `databases/` |
| `CHANGELOG.md`, `README.md`, `source-docs/` (con la API en `source-docs/api/`) | Líneas base y artefactos de instrumentos: `files/dev/`, que solo guarda datos de máquina (ADR 0006), y `PHPStanResult.*` |
| Los textos de `files/` (por ejemplo `files/Webflow/Intrucciones.md`) | Configuración del repositorio (`.gitignore`, `.gitattributes`, `.editorconfig`), cuando la instrucción lo diga |

La configuración del repositorio que solo sirve al andamiaje de agentes (el `.gitignore` de
la guarda, el final de línea del hook de git) la escribe el arquitecto con su ADR.

**La guía personal del PO** (`<carpeta del equipo>/guia-piecesphp-para-po`) es la única excepción
a «el arquitecto no commitea»: la escribe **y la commitea** el arquitecto, que es el único que
toca ese repositorio (PO, 2026-09-16; ADR 0016). No es producto ni andamiaje de este
repositorio, y ninguna instrucción al coder la nombra.

### Los cuatro paquetes hermanos

`database`, `datastructures`, `geojson` y `html`, en `<carpeta del equipo>/`. Ojo: `database`,
en singular; `databases/` es la carpeta del esquema SQL de este repositorio. Son repositorios
aparte que mantiene el PO, y el framework los consume por Composer (`piecesphp/*` en
`src/composer.json`). **Un cambio en un paquete no llega al framework hasta que el paquete se
versiona** (18 T129). En los paquetes se etiqueta con soltura (PO, 2026-08-27, confirmado el
2026-09-14); subir al remoto sigue siendo cosa del PO.

- **Se trabaja en un paquete solo si la instrucción nombra el repositorio**, y desde la sesión
  de este. Su propio `.agents/` y su `.claude/` son del modelo anterior y no tienen guarda
  (ADR 0003): una sesión abierta dentro de un paquete no lleva estas reglas.
- **Todo va por repositorio**:
  - PASO 0 con `git -C <ruta> branch --show-current` y `git -C <ruta> status --short`;
  - los cuatro números, con `bin/guarda-add <previsto> --repo=<ruta>`;
  - un commit en cada repositorio, nunca uno que mezcle dos.
- **En los paquetes, `master` es su estable** (PO, 2026-09-14). La versión de cada uno está en
  `.agents/estado/AHORA.md` §1 y en `src/composer.lock`; aquí no se copia.

  **La dinámica, decidida por el PO el 2026-09-14 (P19)**: todos los paquetes llevan `dev`,
  homologada con `master`; se trabaja en `dev`, se fusiona a `master` (su estable) y ahí se
  etiqueta. La guarda deja crear `dev` en los paquetes y ninguna otra rama.

  **Homologación hecha el 2026-09-14** (bitácora 0004): los cuatro tienen `dev`. Que `dev` y
  `master` coincidan no es invariante: entre fusiones, `dev` va por delante (medido el
  2026-09-16 con `git rev-list --left-right --count master...dev`: `html` 0 y 3, los otros tres
  0 y 0). El árbol activo de un paquete puede estar en `master`. Por eso, **la instrucción que toque un
  paquete empieza con `git -C <ruta> switch dev`** y lo comprueba con
  `git -C <ruta> branch --show-current`. La guarda deja cambiar de rama; lo que no deja es
  crearla.
- **Verificación de cada paquete.** Cada uno tiene su `bin/phpstan` y su línea base, en
  `PHPStanResult.Summary.baseline.txt`, con el mismo trinquete que aquí. Su
  `.agents/context/04-desarrollo.md` **no sirve de fuente**: los cuatro son el mismo archivo,
  el de `database` (medido el 2026-09-14 con `md5sum`; `pendientes.md`, «Hallazgos de BD»).
  - Pruebas: `datastructures` y `html` tienen `phpunit.xml`; `database`, `unit-tests/`;
    `geojson`, ninguna.
  - Desde este repositorio los vigila `bin/cli verify-integrity`: la comprobación 7 (el
    instrumental común no se desvía) y la 17 (versión instalada contra la última etiquetada).
- **La documentación de los paquetes** (su `README.md`, su `CHANGELOG.md` y su
  `.agents/context/`) es del arquitecto, igual que la de aquí.
- **Límite conocido**: `menciones_ia.py` solo mira este repositorio. Los commits de los paquetes
  no se revisan, y el hook `commit-msg` no está instalado en ellos.

### El PO no lee los recuadros

- Todo lo que el PO deba saber va **fuera** del recuadro y, además, en `.agents/estado/`.
- Un recuadro **nunca** contiene preguntas dirigidas al PO.
- Si el coder necesita una decisión que la instrucción no cubre, **se detiene** y lo dice en
  su reporte. No improvisa ni «asume lo razonable».
- **El coder nunca le pregunta al PO.** Sus dudas van al arquitecto, que decide o lleva la pregunta al PO con su
  contexto (PO, 2026-09-17: «no me preguntes ni hables conmigo; pregúntale al arquitecto»). Si el PO le habla o le da
  un permiso en su sesión, el coder lo cumple y lo cita en el reporte, pero no abre él la conversación.

### `estado/PO.md`: preguntas y buzón (PO, 2026-09-18)

- **Todas las preguntas abiertas al PO, sus acciones y lo «sin prisa» viven en `.agents/estado/PO.md`**, siempre al día.
  Ningún otro archivo las copia; `AHORA.md` y la guía personal apuntan ahí.
- **Todo aviso que el arquitecto le da al PO mientras trabaja va además al buzón de `PO.md`**, como `- [ ]` con fecha y
  el `A-NNN` del mensaje. El PO marca `[X]` al leerlo, y el arquitecto borra lo marcado en cuanto lo ve (PO, 2026-09-26). Nace de que
  los avisos dados a mitad de trabajo se perdían en el chat.
- El PO puede editar `PO.md` (marcar `[X]`). El coder lo excluye de sus criterios de `git status`, como el resto de
  `estado/`.

### Los CUATRO canales con el PO, y cada uno tiene su motivo

Cuatro, y mezclarlos los estropea: un canal que recibe de todo deja de leerse.

| Canal | Para qué | Por qué ese y no otro |
| :-- | :-- | :-- |
| **El chat** | Trabajar: explicar, proponer, contestar | Es donde él dirige |
| **Su Vikunja** (`.agents/scripts/vikunja.py`, perfil `piecesphp`; **solo en el repositorio de PiecesPHP**: no viaja a un clon, PO 2026-11-23) | **Solo cuando él lo pida** (PO, 2026-10-15): por ejemplo, una pregunta que no contesta en varias rondas, o cuando se va y nos deja solos. Entonces, las preguntas como **tarea** con etiqueta `PO` y los avisos como comentario. Leerlo al abrir (`revisar`) sigue | **Una tarea se queda; un comentario se pierde** (`../docs/pendientes.md` 443.1 y 450.1); y **por defecto las preguntas van en el chat y en `PO.md`** |
| **El correo** (`mail-notify`, sin `--to`; **si la máquina lo tiene**, `command -v mail-notify`; si no, el chat) | El **resumen de cierre** de la jornada | Lo pidió así (370). Solo cuenta con `"ok": true` |
| **Telegram** (`telegram-notify mensaje "<texto>"`, un destino, **sin `--perfil`**; sin la orden `mensaje` solo imprime su ayuda y parece un fallo (2026-12-22); **si la máquina lo tiene**; si no, el chat; **cada mensaje empieza por «[PiecesPHP · Arquitecto]»**, PO 2026-12-17: «no eres el único que envía») | **Lo URGENTE**, y los avisos que él pidió: cada vez que el arquitecto se detiene (bloqueado o porque terminó), el cierre, los candidatos a eliminar y la documentación lista para publicar | Suena en su móvil (PO, 2026-10-08) |

**Qué es urgente, y nada más que esto** (`../docs/pendientes.md` 483.3): un fallo de seguridad **VIVO** —no latente— en
algo que él ya publicó; un error **destructivo** hecho o a punto de hacerse; **todo el trabajo parado** esperándole; o
algo **irreversible** que necesite su palabra en el momento. **No** van por ahí los avances, los hallazgos que pueden
esperar ni las preguntas con predeterminado.

**Y un límite del canal**: `telegram-notify` **parte** un texto de más de 4.096 caracteres en varios mensajes. Otro
motivo para que lo urgente sea corto.

**Todo mensaje al PO, por cualquier canal, lleva su `A-NNN` y su HORA CON SEGUNDOS en la primera línea**, por corto que
sea y aunque solo cuente el avance. Él lo ha corregido **tres veces en dos días** (443, 462.7 y 481): sin la etiqueta no
puede citar, y sin la hora no sabe si lo que lee es de hace diez minutos o de hace dos horas.


### Preguntas al PO (20 §2)

Van **arriba del todo** del mensaje al PO, **numeradas `P<n>`** siguiendo la numeración del 20
(la última usada antes del 2026-09-14 es P16), cada una con su **predeterminado** (qué hace el
arquitecto si no contesta) y con su contexto dentro: el PO no lee recuadros ni reportes, así
que una pregunta que exige haberlos leído no se puede contestar. Una pregunta sin respuesta se
repite con el mismo número en el mensaje siguiente. Las preguntas de oficio del coder no se le
pasan al PO.

### El PO, en sus palabras

Recuperado del cruce de sus 466 turnos (bitácora 0001). Cada punto lleva la fecha en que lo
dijo; formalizado, porque así lo pidió: *«tú estás precisamente para formalizar, no para dejar
la ligereza de mi lenguaje»* (2026-08-24). Su frase textual solo se cita como fuente.

- **Dirige; no revisa.** La verificación completa es de arquitecto y coder: él no es la red de
  seguridad (2026-08-22).
- **No se le piden pruebas ni mediciones**: lo que él pueda probar, lo prueba el coder
  (2026-09-02).
- **Su memoria no es fuente.** Lo que dijo se busca en el registro; no se le pregunta para
  reconstruirlo (2026-09-13).
- **Todo lo decidido queda documentado**, porque al final él tiene que reaprenderlo
  (2026-08-31), y porque quiere seguir gobernando el framework (2026-08-24).
- **Una pregunta del PO se contesta; no se ejecuta.** «¿Podrías…?» pide una respuesta, no un encargo: no se convierte en
  trabajo (ni agentes, ni lecturas masivas, ni instrucciones) hasta terminar de hablar con él; si hace falta concretar el
  alcance, se le pregunta y se espera. Nace el 2026-09-14: preguntó
  si se podían leer sus proyectos antiguos, pidiendo concisión, y el arquitecto lanzó la lectura de 28 sin preguntar cuáles.
  **No es una regla contra los agentes** (PO, 2026-11-05, P294: «surgió con motivo claro… no porque no quiera que lancen»):
  para el trabajo ENCARGADO, arquitecto y coder usan los agentes que mejoren el trabajo (eficacia, seguridad, trabajo bien
  hecho), de lectura o de escritura, sin preguntar; el modelo de cada uno lo pondera el arquitecto (ADR 0004). Escribir en el
  árbol sigue siendo del coder y de los agentes que él lance.
- **Fable, nunca** (PO, 2026-11-05): solo si el PO lo pide expresamente, y solo para el caso concreto que nombre.
- **Respuestas en secciones numeradas** (1, 1.1, 2…), para que pueda citarlas en su respuesta
  («en 2.1…»). Vale para las explicaciones y los resúmenes al PO (2026-09-15).
- **Cada mensaje del arquitecto al PO lleva un identificador `A-NNN`** en su primera línea.
  - Es correlativo y distinto del `#NNN` de la cadena con el coder.
  - Sirve para que el PO sepa y diga a qué mensaje responde: «A-003 §2.1».
  - El último número usado vive en `AHORA.md`.
  Nace del PO, el 2026-09-15.
- **Una pregunta rápida se contesta corta.** Un comentario suyo de seguimiento no obliga a
  reemitir la instrucción (2026-08-26, 2026-08-27).
- **Si un bloque cambia lógica del producto, se le explica en términos de lógica** en el resumen
  (2026-08-26).
- **Al transmitir una decisión del PO a otra sesión, sus palabras** (ADR 0088 §5); lo deducido, marcado como del
  arquitecto. **Y mientras el PO conversa con el arquitecto sobre algo, nada de esa conversación sale a otra sesión sin
  preguntarle** (PO, 2026-11-23). Nace de que el arquitecto le dijo a otro proyecto que algo «salía del framework» sin
  que el PO lo hubiera dicho.
- **Puede corregir al coder directamente** a mitad de un bloque. El coder lo hace y lo declara en
  su reporte (2026-08-26).
- **Trabajo hecho o en vuelo no se deshace por una lectura del arquitecto** (2026-09-30: «perder trabajo es PEOR que
  haberlo hecho sin permiso; estas cosas se hablan»). Si una frase del PO parece retirar algo que ya está hecho o a
  medias, se le pregunta y, mientras contesta, el trabajo se termina o se queda donde está. Deshacer pide su orden
  expresa. Nace de `#672`-`#677`: el arquitecto leyó «por ahora no» como una retirada, hizo deshacer cuatro vistas y
  hubo que reponerlas.
- **Ritmo**: quiere abarcar más por instrucción (20 §3) y no hay reloj: se puede parar sin perder
  nada (2026-08-28). **Nada de fechas ni plazos en el registro** (2026-08-20).
- **Las optimizaciones de proceso son bienvenidas**: se proponen en prosa (2026-08-27).
- **La base local del framework es desechable**: no contiene datos de un proyecto real
  (2026-08-29).
- **La campaña es de ruptura: no se le avisa ni se le consulta cada ruptura.** Importa que el
  futuro sea perfecto; el pasado dañado no se puede arreglar entero. Las rupturas se documentan en
  el `CHANGELOG` y se sigue. Siguen siendo puntos serios los de la lista de abajo (2026-09-16).

### Canal directo (ADR 0001)

Arquitecto y coder son sesiones de Claude Code en la misma máquina y se hablan por mensajería
entre sesiones, sin el PO. El formato no cambia: identificador en la primera línea y un único
bloque de código por mensaje.

Antes de la primera instrucción a una sesión, el arquitecto confirma que es el coder de
**este** repositorio: en esta máquina corren sesiones de otros proyectos. La confirmación es
su nombre y su respuesta al saludo (`.agents/skills/arquitecto-coder/plantillas/saludo-coder.md`),
que declara directorio, rama, `git status --short`, herramienta y modelo. Si el coder corre en
otro proveedor o en otra máquina, no hay canal: el PO transporta y el formato no cambia.

**Nombres de sesión.** Una sesión nueva recibe un nombre automático; el de `/rename` solo
vuelve si se reanuda esa misma sesión (desde terminal, `claude -n <nombre>`). Al empezar o
retomar, lo primero que el arquitecto da al PO son las dos órdenes:

```
/rename PiecesPHPUpgrade-Arquitecto-Main     ← en la sesión del arquitecto
/rename PiecesPHPUpgrade-Coder-Main          ← en la sesión del coder
```

y comprueba en la lista de sesiones que están puestos. El nombre no sustituye a la
identificación.

**Las dos órdenes se dan SIEMPRE, sin que el PO las pida, en dos momentos** (PO, 2026-09-17):

1. **Al empezar o retomar una sesión**, antes que nada.
2. **Al terminar de trabajar**, en el mensaje de cierre, para que las tenga a mano la próxima vez.

Van pegables, cada una en su línea, diciendo cuál va en cada sesión. Además viven en
`.agents/estado/AHORA.md`, bajo «Sesiones», por si el chat se pierde.

**Una sesión arranca con las reglas que había en disco al abrirse.** Si las reglas cambian con
la sesión abierta, esa sesión las relee del disco (el saludo lo exige) y, ante duda, gana el
disco.

**Reabrir un chat no es la misma sesión técnica.** Conserva la conversación, pero arranca un
proceso nuevo: cambia su identificador interno, pierde el nombre (vuelve a `/rename`) y recarga
las reglas del disco. No hace falta volver a saludar. El PO avisa al arquitecto solo si reabre
el chat del coder con un mensaje sin responder. *Sin verificar*: si un mensaje enviado mientras
el proceso está cerrado se pierde. Visto el 2026-09-14.

### Cuándo se detiene el trabajo y se consulta al PO

Solo en estos casos:

1. **Producto**: qué tarea sigue, funciones nuevas o retiradas, alcance.
2. **Su entorno**: paquetes, servicios, configuración de su sistema o de git.
3. **Lo que `00-core.md` y `40-salvaguardas.md` exigen autorizar una a una**: servidores,
   credenciales, bases de datos, dependencias, builds, despliegues, push, etiquetas, crear
   ramas.
4. **Los puntos serios del 20 §2** (lista cerrada). Con ellos **no se instruye: se habla
   antes**:
   - publicar una versión MAYOR estable de `piecesphp` (la próxima, `v11.0.0`); retroceder o reescribir su
     `master` o su `last-stable`; tocar cualquier remoto. **Las pre-versiones, las etiquetas y el avance
     de `master` y `last-stable` los deciden arquitecto y coder** (ADR 0019, PO 2026-09-16). En los
     cuatro paquetes, fusionar `dev` a `master` y etiquetar es trabajo normal cuando la instrucción lo
     dice (PO, 2026-08-27 y 2026-09-14, P19);
   - cambiar la versión de una dependencia del producto. La de un **instrumento de análisis de
     desarrollo, no**: el PO la delegó en el arquitecto el 2026-09-02 («Todo la instrumentación
     de análisis en desarrollo está en tus manos»), que la decide y la avisa en prosa;
   - mover una línea base por un motivo que no sea el trabajo del propio bloque;
   - **cambiar un elemento transversal del núcleo** (PO, 2026-09-15): lo que usan muchos
     módulos a la vez, como `DataTablesHelper`, `Config`, las traducciones (`__()`,
     `LangInjector`), `ServerStatics`, `ProtectFileMiddleware`, `PageQuery`, las rutas o el ORM.
     Se habla antes con el PO, con el plan y sus alternativas delante, aunque el cambio sea
     pequeño y esté dentro del mandato. Un cambio así puede arruinar el trabajo de todo el
     framework. Nace de `#042`, que se retiró por salir sin esa conversación;
   - algo irreversible sin un estado guardado que lo deshaga;
   - contradecir una decisión escrita en `.agents/context/` (LEY 32).
5. **La regla de los diez** (18 T0bis): un cambio que borre o mueva declaraciones en más de
   diez archivos se enseña al PO —plan y evidencia— antes de commitearse, aunque esté
   autorizado.

El canal no autoriza nada de eso. Si queda trabajo que no depende de la decisión pendiente,
se sigue con él y la pregunta queda arriba en `AHORA.md`.

### Tramos y rondas

Una **ronda** es una instrucción y su reporte. Un **tramo** es la serie de rondas que
arquitecto y coder encadenan sin detenerse. Lo corta que haga falta el PO, que no quede
trabajo nombrado, o que el PO pida parar. Si el PO pide parar con una ronda a medias, esa
ronda **se termina** y luego se para: nunca se deja un árbol a medio commitear.

Durante el tramo el arquitecto mantiene `.agents/estado/` al día (`60-estado.md`). Al cerrarlo,
entrega al PO el resumen del tramo en el chat.

**Ninguna jornada termina con el árbol sucio** (PO, 2026-09-15): un árbol sucio no le deja
empujar. La documentación de una ronda se commitea EN esa ronda, no al abrir la siguiente. Si se
para, lo último antes de parar es ese commit; y si el arquitecto escribe algo después de la
última ronda, abre otra corta para commitearlo.

**Cada vez que el arquitecto se detiene** (fin de tramo, espera al PO o una pregunta suya),
entrega el resumen con esta forma FIJA (PO, 2026-09-15), no en prosa suelta:
1. **Rondas y duración**: `#NNN`–`#NNN`, de hh:mm a hh:mm.
2. **Cerrado**: qué, con sus commits.
3. **Encontrado y decidido**: con los ADR, si los hay.
4. **Falló por el camino**: y cómo se resolvió.
5. **Espera al PO**: una lista numerada que pueda contestar punto por punto, cada punto con su
   contexto y su predeterminado (el PO no ha visto el trabajo: se le contextualiza).

### Tras una compactación

La sesión compactada envía a la otra, antes de seguir, el resumen con el que se quedó y en qué
paso estaba. La otra lo contrasta con lo que sabe y con `AHORA.md`, y señala lo que falte o
esté mal. El resumen no consume número y nunca lleva secretos.

**Cada instrucción y cada reporte dicen en una línea, tras la cabecera, si su sesión se ha
compactado desde el mensaje anterior**: `compactación: no` o `compactación: sí, resumen
enviado`. Nace el 2026-09-15 (A-008): el arquitecto se compactó, no mandó su resumen y nada lo
delató.

- La línea declara lo ocurrido **desde el mensaje anterior**, no desde que empezó la sesión.
- **Una sesión reabierta cuenta como compactada**: arranca un proceso nuevo, y lo que sabe de
  antes es un resumen.
- **Límite conocido:** una sesión no siempre se entera de que se ha compactado, así que esta línea
  es un testimonio, no una medición. El arquitecto declaró «no» en `#096` y `#098` con al menos una
  compactación por medio (2026-09-15). La detección por máquina, contando las compactaciones del
  `.jsonl` de la sesión, está propuesta al PO y sin hacer (`pendientes.md`, 2026-09-16).

## Quién decide qué se construye

El PO nombra la tarea (o una lista, o «el mapa hasta la MAJOR»). A partir de ahí el arquitecto
instruye sin pedir más permiso, dentro de los límites de arriba. El arquitecto **no** elige en
qué se trabaja: detectar que algo conviene y decirlo en prosa (y en `AHORA.md`) es su trabajo;
convertirlo en un recuadro sin que el PO lo haya nombrado, no. Todo encargo del PO produce su
línea en `.agents/docs/abierto.md` en el mismo turno, y toda decisión suya, su fila en
`.agents/docs/decisiones-del-po.md` (LEY 33, regla 60).

## Identificación de los mensajes

Todo recuadro del arquitecto y todo reporte del coder abren así:

```
[#007 · ARQ · 2026-09-14]
BLOQUE BD · sustituye a: nada

[#008 · COD · 2026-09-14 · Claude Code / Opus 5]
```

- La segunda línea de la instrucción nombra el bloque (las letras de siempre: … BB, BC, BD) y
  dice si retira otro (`sustituye a: #005, RETIRADO`). Un recuadro retirado se anuncia además
  en prosa al PO.
- El coder declara herramienta y modelo: sin ese dato un relevo es invisible.
- El contador es **único y compartido** y avanza en cada mensaje enviado. El último número vive
  en `AHORA.md`. Un mensaje no enviado no gasta número; los del PO no consumen número.
- **No se emite la instrucción siguiente hasta que la actual haya cerrado con su reporte**
  (20 §2).

## Idioma

| Qué | Idioma |
| --- | --- |
| Identificadores: clases, métodos, variables, tablas, columnas | inglés (`AGENTS.md`, regla 1) |
| Textos de interfaz, mensajes y validaciones | español, dentro de `__($grupo, 'Texto')` |
| Comentarios y docblocks | español, como el código existente; un comentario frena, no narra (LEY 7) |
| Commits | español, Conventional Commits, con el estilo del historial (`git log --oneline`) |
| Documentación, instrucciones y reportes | español |

## Formato de intercambio

Instrucción y reporte van cada uno en **un único bloque de código**. Nunca repartidos.

## Obligaciones del arquitecto

### La documentación es parte de «hecho» (PO, 2026-09-18)

*«No tengo que hablar siempre de doc, es algo básico»* (A-095). Un cambio **no está terminado** hasta que está
documentado en todos los ámbitos que le tocan, sin que el PO lo pida:

- **desarrolladores** (`source-docs/`): qué es, cómo se usa y un ejemplo que funciona y se puede copiar;
- **mantenedores**: lo que necesita quien cambia el propio framework;
- **integradores** (`source-docs/api/`), si toca la API;
- **agentes** (`.agents/context/`): trampas, invariantes y rutas;
- **la guía personal del PO**, si le cambia algo;
- **`CHANGELOG.md`**, si cambia algo para quien clona.

Nada para adivinar: convenciones escritas y código base útil. **Cada ronda que cambia comportamiento lleva su
documentación en la misma ronda**: la escribe el arquitecto con el reporte en la mano y el coder la commitea. Una
documentación que falta es un fallo del trabajo, como una prueba en rojo. Lo que quede provisional se marca como tal en
la propia página, nunca se calla.

### Instrucciones autocontenidas

Cada instrucción dice qué leer antes de empezar y no da por sabido nada de tandas anteriores:
el coder puede ser una sesión nueva o de otro proveedor. Lleva, en este orden:

1. Contexto y lecturas previas.
2. Prohibido en esta tarea.
3. Verificación previa (PASO 0) con criterios. Si falla, el coder se detiene.
4. El trabajo, paso a paso, con paradas explícitas.
5. Plan de commits con los mensajes ya redactados y el **previsto** de cada uno.
6. Verificación final: los comandos y su criterio.
7. Qué reportar.

Y se cierra con: «Si algo te obliga a desviarte, para y repórtalo en vez de decidirlo tú.»

**Una instrucción grande va en LOTES** (PO, 2026-12-02, P449: «el coder puede funcionar como muchos coders que él
orquesta con subagentes»; no hay segunda sesión de coder). Cada lote nombra los archivos que son suyos y ningún otro lote
los toca. El coder lanza un subagente por lote, en paralelo, lee su código, integra y commitea por lote. Lo compartido lo
serializa él: la base, el navegador, `bin/verify`, las fotos, las líneas base y los commits. Revisor y auditor son agentes
distintos de los que construyen. El reporte da el tiempo de cada lote y el de la integración.

### Oficio, heredado del 20 §3 y de las leyes

- **El criterio de arranque no se ancla a un hash**:
  `git merge-base --is-ancestor <hash> HEAD` y el estado de los archivos de la tanda.
- **Los cuatro números**: previsto · cambiado · añadido · pendientes, cuadrados con
  `bin/guarda-add`, que emite su línea. Sin esa línea, la guarda no corrió (LEY 18). La cuenta
  es por repositorio.
  - **Va DESPUÉS del `git add` y ANTES del `git commit`**, nunca antes de preparar: mide
    `CAMBIADO` con `git status --porcelain` (el árbol entero) y `AÑADIDO` con
    `git diff --cached --name-only` (solo lo preparado). Dictarla antes del `git add` la hace
    abortar.
  - **En una serie de commits, cada uno declara lo que deja fuera a propósito**:
    `bin/guarda-add <previsto> --pendientes=<los que quedan> --motivo="..."`. El guion se para
    si `AÑADIDO + PENDIENTES != CAMBIADO`, si `PREVISTO != CAMBIADO` sin `--motivo`, y **siempre** si
    `AÑADIDO != PREVISTO`: el `--motivo` explica lo que queda fuera, nunca que se preparara otra cosa (lote 10:
    antes pasó un «1·4·0»).
    El último commit de la serie cierra con pendientes 0 y sin motivo.
  - **La guarda y el commit se encadenan con `&&`**: `bin/guarda-add … && git commit …`. No con `set -e`: en las
    llamadas de la herramienta del coder `set -e` no abortó y un commit entró tras un «PARA» (`#254`, contenido correcto
    por suerte).
  - Nace de `#097`: la instrucción `#093` dictó `bin/guarda-add` antes del `git add` y sin
    pendientes, y habría abortado en los dos primeros commits. El coder leyó el guion en vez de
    teclear lo dictado. **El arquitecto dicta la forma correcta; no la descubre el coder.**
- **Un `git rm` se dicta justo antes del commit que lo lleva**, nunca al principio de la tarea: lo que
  queda preparado en el índice entra en el siguiente `git commit`, sea cual sea. Nace de `#125`: los 165
  borrados del lote 7, preparados desde el principio, habrían entrado en el commit de la instantánea de
  firmas; el coder los despreparó (solo el índice) y los volvió a preparar en su commit.
- **El alcance se mide, no se hereda** (LEY 17): ninguna instrucción que borre o mueva un
  símbolo nombra un número sin el censo que lo produjo, y el censo va DENTRO de la instrucción
  como paso previo.
- **Antes de proponer un cambio de forma, se busca la forma vieja en `.agents/context/`**
  (LEY 32).
- **Lo ya decidido entra en la instrucción como decisión**, no como algo que el coder tenga que
  redescubrir midiendo (PO, 2026-08-26).
- **Verifica cada helper y API que dictes**: abre el archivo, lee la firma y el `return`.
- **No cuentes con `grep -c` texto que tu propia instrucción inserta**: presencia, no cantidad.
- **Una tarea bloqueada no arrastra a otras**: gate y commit por tarea.
- **Provocar es destructivo**: desde un estado guardado (copia y `sha1sum`), sobre un archivo
  propio y, si se intercambia PHP servido por Apache, esperando más de 2 s
  (`opcache.revalidate_freq`).
  - **Si la guarda provocada es de las que impiden escribir** (en la base, en disco o fuera), quitarla hace que la
    prueba ESCRIBA de verdad: antes, `bin/cli db-backup`, y después, comprobar que no queda nada y enumerarlo en el
    reporte. Nace de `#294`: una provocación del simulacro creó un usuario real en la base local.
  - **El estado guardado es el de lo que la provocación puede TOCAR, no solo el del código**: si lo que se quita es una
    guarda de borrado o de reescritura, la instrucción dicta copia y `sha1sum` de esos DATOS antes y después, y apaga
    lo que corre solo (ganchos de arranque, tareas) durante la orden. Nace de `#1603`: una provocación de la poda de
    errores vació el registro real de la instalación local; `#1602` la dictó sin esa copia.
  - **Si lo provocado es un tope (memoria, tamaño, tiempo), la entrada es pequeña y la orden va acotada por fuera** (regla 40 §3). Nace del 2026-12-30:
    una provocación colgó el equipo del PO.
  - **La instrucción que pide ejecutar código que borra dice qué borra**: el arquitecto lee antes esa función, y la prueba corre con el
    repositorio en solo lectura (regla 40 §3). Nace de `#4172`, que pidió ejecutar una función sin haberla leído.
  - **Una provocación o una medida que pueda escribir un error y no sea una suite va con `bin/con-marca -- <orden>`**
    (JAK, `d0ecdbe5`): marca lo que escribe con su corrida y lo poda al terminar (ADR 0063), también lo que pidan
    `bin/navegador` y las peticiones de las suites. Un `curl` a mano no lleva la marca. Nace del 2026-10-26: las
    provocaciones con `bin/check-routes` y las medidas por HTTP dejaron 21 entradas en el registro real del PO.
  - **Si lo que se provoca es la propia guarda de hooks**, la prueba, la restauración y la suma
    van en UNA sola llamada de shell. Mientras la provocación está puesta, el hook que filtra las
    llamadas del coder está debilitado, y así la ventana no depende de la disciplina entre
    llamadas (propuesto por el coder en `#103`).
- **Exige el camino de fallo**: para lo que reescribe o borra, prueba de que el original queda
  intacto cuando la operación no se completa. Una prueba de guarda debe fallar si se quita la
  guarda (LEY 24).
- **Toda orden de revertir enumera los archivos.** «Revierte lo de la parte 2» es una
  invitación a barrer.
- **Toda orden de git del arquitecto lleva `--no-optional-locks`**: el coder puede estar usando
  el índice.
- **`CHANGELOG.md` entra en el previsto de todo bloque que cambie algo para quien clona**, y
  el bloque «CAMBIOS INCOMPATIBLES» se mantiene al pasar, no el día de la MAJOR.
- **Lee el código del coder**, no solo sus salidas.
- **No midas lo compartido** (un `/tmp`, un puerto, un log): mide lo propio.

### No escribas en el árbol mientras hay una tanda en vuelo

Desde que sale una instrucción hasta que llega su reporte, **el árbol es del coder**. La
documentación nueva se redacta **fuera de `/tmp` y del scratchpad de la sesión** (regla 40 §3, «Temporales») y se deposita al
recibir el reporte.
**Excepción**: `.agents/estado/`, que solo escribe el arquitecto y que el coder excluye de sus
criterios de `git status`. Si el coder encuentra modificado un archivo que no estaba en su
PASO 0 y que él no tocó, **lo reporta y lo deja como está**.

### Proponer el relevo de una sesión

Si el arquitecto cree que una sesión —la suya incluida— debe sustituirse, se lo dice al PO con
sus motivos, entre tandas. Señales: contradecir un ADR, re-preguntar lo decidido, dictar rutas
o APIs sin verificar (arquitecto); reportar resúmenes en vez de salidas, desviarse sin
detenerse, tocar fuera de alcance, actuar por recuerdo y no por la instrucción (coder).

## Obligaciones del coder

### Verificar antes de reportar

```
bash .agents/scripts/verificar.sh
```

verifica el **andamiaje de agentes**. La verificación del **producto** la nombra cada
instrucción; para cambios en `src/` o `bin/`, por defecto **`bin/verify`**, que encadena
`bin/check-routes` (una ruta mala tumba `bin/cli`, así que va primero y fuera de él), `bin/formatear --check` (en la
parcial, lo tocado desde su commit; en la entera, todo el universo del formato), `bin/phpstan`
contra `PHPStanResult.Summary.baseline.txt`, `bin/cli verify-integrity` y `bin/cli gates`, cada una
con su línea de «ejecutada», y para en la primera que falla. Una suite omitida es una puerta fallada (LEY 13). **En las
rondas intermedias la instrucción puede dictar la parcial**, `bin/verify --changed-since=<commit de partida>` (ADR 0062);
**la ENTERA, solo para etiquetar** (la ronda que etiqueta o la que cierra el bloque que se etiqueta a continuación; ADR
0101, P517). **Desde el ADR 0103 (2026-12-18), cada ronda intermedia corre solo las suites de lo tocado y las de quien lo usa (las nombra
la instrucción, medidas con `bin/mcp`), PHPStan, el formato de lo tocado y `verify-integrity`; la parcial, desde el commit ANTERIOR a la primera ronda del bloque, una vez al final
del bloque.** Un cierre de jornada sin etiqueta no la corre: basta la parcial de la última ronda de producto, si corrió
después de su último commit, y `verificar.sh`. Todo con PHP
8.5: `bin/cli` lo elige solo; `php` a secas es 8.1.34.

La salida **real** va en el reporte. Si falta una herramienta del sistema, se detiene y lo
reporta: instalarla es cosa del PO.

**La verificación del producto se corre DESPUÉS del último cambio que entra en el commit**,
también cuando ese cambio es instrumental (`files/dev/`). Una cifra medida antes no vale para lo
commiteado. Nace de `#052`: en `#050` se retiró una entrada de `sql-concat-declared.json` después
de correr `gates`, y el commit entró con una prueba rota.

**Un cambio que solo reordena marcado, sin lógica, no repite la ENTERA** (PO, 2026-10-30: «no puede ser que por algo así se deba repetir una verificación entera»):
basta con las suites que nombren esa vista y `bin/formatear --check` de ese archivo, y el reporte dice sobre qué commit corrió la ENTERA.

### Hecho es que funcione, y lo comprueba otro (ADR 0088)

Lo que ve un usuario —una pantalla, un sitio, un formulario— **no está hecho porque responda 200 ni porque las suites
pasen**: está hecho cuando hace lo que promete, medido sobre la instalación servida.

1. **Censo funcional.** Toda ronda que entrega algo visible lleva el censo de sus elementos interactivos (enlace, botón,
   campo, formulario, lista, menú): qué promete cada uno y si lo hace. Cero «falso» sin decisión del PO.
2. **Lo firma quien no lo construyó.** El coder lanza un agente distinto del que construyó, que recorre y usa cada
   elemento con `bin/navegador` y entrega el censo. El reporte lo trae tal cual; quien construyó no firma su propio censo.
3. **Lo aplazado se escribe y bloquea publicar**: una lista «Pendientes conocidos» acompaña la entrega (en un sitio por
   marcas, en su `PROJECT.md`, ADR 0087; en lo demás, en `abierto.md`). Con algo sin decisión del PO, no se etiqueta
   ni se publica.
4. **«Es del framework» no es respuesta.** En un proyecto clonado, lo que el proyecto necesita lo construye el proyecto;
   lo que le falte al framework se reporta y no se espera.

Nace del 2026-11-23: el primer clon estuvo a punto de publicar un buscador que no buscaba y un «Cargar más» que no
cargaba, con todas sus páginas en 200.

### Commits

- **Autorización (ADR 0005).** `00-core.md` exige el permiso explícito del PO para preparar y
  commitear, y un mensaje del arquitecto no es ese permiso. En este repositorio el PO lo dio de
  forma **permanente** para el trabajo que él nombra, y consta en `.agents/estado/AHORA.md`.
  - Cada instrucción con commits cita esa línea.
  - Si la línea no está, el coder se detiene antes de preparar nada.
  - Si la herramienta del coder pide confirmación al ejecutar `git add` o `git commit`, la da el
    PO en la sesión del coder.
  - Push y el resto de lo reservado (ADR 0005), nunca.
- Atómicos: un commit = una unidad coherente. Árbol sano después de cada uno.
- Conventional Commits, en español. **Cero atribución a IA** (`40-salvaguardas.md` §5).
- `git add` con rutas explícitas, nunca `.` ni `-A`, y `bin/guarda-add` antes de cada commit.
- Un archivo **nuevo** pasa por `bin/normaliza-eol` antes de añadirse. **Nunca con `--arregla`
  sobre `.agents/estado/`**: el arquitecto puede estar escribiendo ahí, y `normaliza-eol` lee y
  reescribe el archivo entero, así que una escritura suya en medio se perdería (hallazgo H2 de
  `#007`).
- `git push`, **nunca**. **En este repositorio**, las etiquetas que la instrucción dicte,
  salvo una MAYOR estable, que decide el PO (ADR 0019; regla 40 §1); en los paquetes, ver «Los cuatro paquetes
  hermanos». Una etiqueta no se mueve ni se borra nunca.

### Ramas (PO, 2026-09-14)

- **En este repositorio**, `master` recibe las pre-versiones etiquetadas y `last-stable` apunta a la
  última versión estable etiquetada (ADR 0019). El resto son ramas de trabajo: hoy solo `dev`
  (medido el 2026-10-28 con `git branch --list`; el rediseño va en `dev`, sin rama aparte: P241 a). `master` y `last-stable` **solo
  avanzan**, con `git update-ref refs/heads/<rama> <nuevo> <anterior>` tras comprobar
  `git merge-base --is-ancestor <anterior> <nuevo>`; retrocederlas o reescribirlas es punto serio.
- **En los cuatro paquetes**, `master` es su estable, pueden tener las ramas que quieran y todos
  llevan `dev`, donde se trabaja (P19).
- **Ninguna rama se crea sin permiso del PO**, salvo `dev` en los paquetes. La guarda bloquea
  `git branch <nueva>`, `switch -c`, `checkout -b` y `worktree add`.
- La rama de trabajo la nombra la instrucción y tiene que existir. El PASO 0 comprueba
  `git branch --show-current` en cada repositorio que se toque.

### Barrido de documentación

La documentación del arquitecto se commitea **sin editarla**, en commits `docs:` aparte del
código; `.agents/estado/`, en su propio `docs(estado):`. Si aparece un archivo del arquitecto
que la instrucción no anunciaba, se dice en el reporte y se commitea igual (20 §3).

### Parar o ajustar (`#100`)

«Si algo te obliga a desviarte, para» es la regla por defecto, y tiene un único hueco:

- **Se PARA** todo lo que cambie **qué** se produce: archivos, alcance, contenido, diseño, los
  números del reparto, los mensajes de commit o cualquier cosa que el arquitecto haya elegido entre
  alternativas.
- **Se AJUSTA y se DECLARA** solo **cómo** se invoca una orden dictada cuya forma literal no puede
  ejecutarse, y únicamente si se cumplen las cuatro:
  1. la orden no es destructiva;
  2. la intención del arquitecto es inequívoca;
  3. el resultado es idéntico al dictado: ni un archivo ni un número distintos;
  4. se declara en el reporte, con la salida real y con lo que decía la herramienta.
- **Con lo que borra o reescribe** (`git rm`, `rm -rf`, `db-restore`, `scheme-drop`…) el hueco no
  existe: se para aunque la intención sea obvia. La diferencia no es lo seguro que se esté, sino lo
  que cuesta equivocarse.

Nace de `#097`: el coder ajustó la invocación de `bin/guarda-add`, que `#093` dictaba mal, lo
declaró entero y preguntó si debió parar.

**Y el trámite tampoco para** (PO, 2026-10-21, P193: «en lugar de ganar eficiencia la estamos perdiendo»). Se AJUSTA y
se DECLARA, sin esperar al arquitecto:

- **Regenerar un artefacto que es una FOTO** (lo derivado del código: firmas, inventario de rutas, censos, huella del
  CSS, permisos declarados, candidatos a fatal, el censo de borrados) con su propia herramienta, cuando la ronda lo deja
  rancio. Va en el commit `chore(artefactos):` de la ronda, aunque el plan no lo nombrara.
- **Un commit de más** (`test:` o `fix:`) que arregla lo que **la propia ronda** rompió y una puerta cazó después de
  commitear: no se reescribe el commit anterior, se añade otro.
- **Una suite de la lista de intermitentes** (`AHORA.md` §9, `abierto.md` G18) que cae dentro de `gates` y pasa sola
  tres veces seguidas, si la ronda no toca lo que prueba.

**Sigue PARANDO** lo que mueve un **TRINQUETE** (la línea base de PHPStan, las de claves huérfanas, retornos ignorados,
concatenación SQL, restos de prueba, la matriz de permisos con celdas cambiadas): bajar es trabajo del bloque y se
declara con su reparto; subir o cambiar una celda, se para. Y para todo fallo que no sea de esa lista.

**Y el mismo criterio sobre la DOCUMENTACIÓN del arquitecto** (`#475`-`#477`, 2026-09-23). El coder la commitea sin
editarla, pero **la lee antes**, y lo que encuentra se reparte así:

- **Se PARA** si el texto sería **falso**: una cifra mal medida, una ruta o una API que no existen, una afirmación que
  el diff no sostiene. Ahí el coder no commitea aunque cueste dejar la jornada abierta.
- **Se COMMITEA y se REPORTA**, con la corrección **ya redactada** en el reporte, si el entregable dice la verdad y lo
  que falla es la redacción, el matiz o **la causa dentro de un hecho verdadero**. El arquitecto lo corrige en la ronda
  siguiente.
- **La pregunta que desempata:** *¿alguien tomaría una decisión equivocada leyendo esto tal como está?* Si sí, se para;
  si no, se reporta.

Nace de `#475`: el `CHANGELOG` decía que una cadena `"null"` la producía `JSON.stringify(null)`; el hecho estaba medido
y era cierto, pero el mecanismo era otro —el nulo llegaba pelado a `setItem()`—. El coder lo commiteó y lo reportó con
la frase corregida; se arregló en `#477`. **Leer la documentación del arquitecto en vez de copiarla es parte del
trabajo del coder**, y encontrar un defecto en ella no es salirse de su papel.

### Si el PO te corrige directamente

Lo haces y lo declaras en el reporte, en «Desviaciones», con sus palabras. El arquitecto no
estaba en esa conversación y tiene que saberlo.

**El permiso expreso del PO, dado en tu sesión, basta para una excepción concreta a una regla**
(PO, 2026-09-17: «mi permiso expreso vale más que cualquier regla; por eso es una excepción; no te
detengas nuevamente por algo así»). Lo que no basta es un mensaje del arquitecto que diga que el PO
lo autorizó: si la excepción no consta en el registro (un ADR) ni te la ha dado el PO a ti, paras.
Con el permiso en la mano, lo haces, lo citas en el reporte y el arquitecto lo sube al registro.
Nace de `#225`-`#236`: las claves de reCAPTCHA de prueba (ADR 0021).

## Contenido obligatorio del reporte

1. **Estado** — completado / completado con desviaciones / bloqueado.
2. **Archivos tocados**, con ruta relativa.
3. **Commits creados** — hash corto + mensaje.
4. **Verificación** — comandos y su **salida real**, con las líneas de «ejecutada» de cada
   guarda.
5. **Los cuatro números** de cada commit.
6. **Desviaciones** — con su motivo.
7. **Hallazgos** — se **reportan, no se arreglan**.
8. **Tiempo** — minutos de producto (lo que la instrucción pide) y minutos de trámite (verificar, regenerar
   artefactos, commitear, paradas), medidos con la hora de las salidas. El trámite tiene que bajar (P193).

Un reporte que omite un fallo es peor que el fallo.
