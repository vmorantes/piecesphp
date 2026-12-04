# Un MCP para desarrollar sobre PiecesPHP

`bin/mcp` es un servidor [MCP](https://modelcontextprotocol.io/) para quien desarrolla sobre un clon: un asistente de IA
compatible con MCP, conectado a él, puede preguntar por las rutas, los permisos, la API, la documentación y **cada
función, clase y llamada del código** sin leerlo. Es PHP, sin dependencias, y viaja con la distribución.

- **Solo en local**: arranca con `bin/cli … --local`, así que usa la base y la configuración de desarrollo.
- **No cambia nada del proyecto**: ninguna herramienta toca la base de datos ni lee secretos. Lo único que escribe es su
  propio índice, en `files/atlas/` (ignorado por git), para contestar rápido.
- **Por la entrada y la salida estándar**: el asistente lo lanza como un proceso; no abre ningún puerto.

## Conectarlo

**Ya viene conectado en el proyecto**, para cualquier cliente: `.agents/mcp_config.json` declara el servidor
`piecesphp` con `bin/mcp`, y `.mcp.json` y `.cursor/mcp.json` son enlaces a ese mismo archivo: cada cliente busca el
suyo en uno de esos tres sitios. Se edita solo el de `.agents/`. Algún cliente pide aprobar el servidor la primera vez
que abres una sesión en el proyecto.

La orden es relativa (`bin/mcp`): funciona cuando el cliente arranca el servidor desde la raíz del proyecto. Si el tuyo
lo arranca desde otra carpeta, o usas otro cliente, ponlo en tu configuración personal con la ruta absoluta:

```json
{
    "mcpServers": {
        "piecesphp": { "command": "/ruta/al/clon/bin/mcp" }
    }
}
```

Para probarlo a mano, escribe una petición por línea:

```bash
printf '%s\n' '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"prueba","version":"1"}}}' '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' | bin/mcp
```

## Las herramientas

| Herramienta | Argumentos | Qué devuelve |
| :-- | :-- | :-- |
| `routes` | `filter` (opcional): un texto del nombre o del patrón | Las rutas registradas: nombre, método, patrón, controlador, si exige sesión y los roles declarados |
| `permissions` | `userType` (número o nombre del rol) **o** `route` (nombre de ruta) | Las rutas que concede ese tipo de usuario, o los tipos que conceden esa ruta |
| `openapi` | `path` y `method` (opcionales) | Una operación de `source-docs/api/openapi.json`, o la lista de sus rutas |
| `docs_search` | `query`: un texto (no una expresión regular) | Hasta 50 líneas de los `.md` de `source-docs/project/docs/` que lo contienen, con su archivo y su línea |
| `route_explain` | `route` (nombre de ruta) y `userType` (opcional: número o nombre del rol) | De dónde sale el permiso de esa ruta: dónde se declara (archivo y línea), con qué roles y desde qué constante; qué tipos entran y por qué vía (la declaración, la lista de `roles.php` de su segmento o las `routes` de `user-types.php`); qué la estrecha (la sesión, el controlador, el módulo); y **cómo lo cambia tu proyecto** para conceder, retirar o estrechar, con el archivo, de quién es y qué pasa al actualizar el framework |
| `symbol_uses` | `symbol`: una constante (`Clase::CONSTANTE`), un método (`Clase::metodo`), una función (`\funcion`) o una clase | Para una constante: dónde se declara, su valor, su comentario y dónde se usa (para qué: declarar una ruta, un menú u otra cosa). Para lo demás: quién lo llama, con archivo, línea y precisión (para una clase, también sus `new`, quién la extiende o la implementa y sus `Clase::`). No enseña el valor de una constante de fuera de `src/app` ni de una con nombre de secreto |
| `symbol` | `id`: `Clase`, `Clase::metodo`, `Clase::$propiedad`, `Clase::CONSTANTE`, `\funcion`, o `app/ruta/archivo.php:línea` para una closure o una clase anónima | La declaración entera (archivo y líneas, modificadores, parámetros, retorno, la primera frase del docblock y los atributos), sus miembros si es un tipo, quién lo llama y a quién llama |
| `search` | `query` y, opcional, `kind` (el tipo de símbolo) | Los símbolos cuyo nombre o resumen contiene ese texto, sin distinguir mayúsculas, con archivo y línea; dice cuántos hay y si recortó la lista |
| `atlas_status` | — | La cobertura del índice (símbolos y llamadas por precisión), cuándo y sobre qué commit se hizo la última pasada, y si está al día |
| `table_uses` | `table`: el nombre de una tabla | Sus mappers (y sus modelos `ActiveRecord`), sus columnas y claves foráneas, la diferencia con `databases/piecesphp_structure.sql`, quién escribe en ella (por operación, con archivo, línea y precisión) y quién la lee por su mapper |
| `writes` | `target`: un método, una función, una closure (`app/ruta/archivo.php:línea`) o el nombre de una ruta | Lo que escribe ese método y lo que llama, hasta cuatro niveles, o todo lo que escribe el árbol de llamadas de la ruta hasta tres niveles, siguiendo también los eventos y la cola (lo que escribe quien escucha un evento sale en quien lo dispara): tabla, operación, archivo, línea, precisión y el camino que llega ahí; y lo que no vio |
| `config_option` | `name`: una opción de configuración (`title_app`, `admin_path`…) | Dónde se declara (dueño y forma), sus valores de fábrica por archivo y bloque, de qué capa puede venir su valor (el archivo de claves, el panel o los archivos de configuración, en el orden en que mandan), quién la lee y quién la escribe. **Nunca enseña un valor**, y de una opción secreta tampoco su valor de fábrica |
| `module_off` | `constant` (`PUBLICATIONS_MODULE`) **o** `module` (`Publications`) | Qué se apaga con ese interruptor: dónde se define, sus rutas, y cada sitio del código que solo corre con el módulo encendido (o apagado), con lo que hay dentro (rutas, menú, tareas programadas, archivos protegidos…) y su archivo y líneas |
| `text_origin` | `text` (en cualquier idioma) **o** `group` y `key`; `lang` opcional | De dónde sale un texto de la interfaz: quién lo pide (PHP y JS, con archivo, línea y precisión), en qué diccionario está cada traducción y de qué fuente (framework, módulo, proyecto o dinámica), cuál gana si dos dan la misma, qué sale en cada idioma permitido (la búsqueda de PHP y la de JS no caen igual), si nadie la pide («huérfana») o si falta en un idioma, y dónde la cambia tu proyecto: `app/lang/project-translations/<idioma>/<grupo>.php` |
| `view` | `file` (la ruta de la vista, como `app/classes/Publications/Views/publications/list.php`), **o** `name` y `class` (como lo escribe quien la pinta: `render('list')` en su controlador), **o** `route` (nombre de ruta) | Quién pinta esa vista (cada sitio con archivo, línea, la forma —`render`, `_render`, `view`, `tabla` o `include`— y su precisión), con qué datos (cada variable con su origen y su línea; su valor solo si es un texto o una constante y no tiene nombre ni forma de secreto), qué variables usa sin que nadie se las dé, sus parciales, el grupo de sus textos y lo que no ve con su motivo. Con `route`, las vistas que pinta el método que atiende la ruta. **Nunca enseña el cuerpo de una vista** |
| `flow` | `route` (nombre de ruta), **o** `symbol` (un método o una función), **o** `event` (`contexto:evento`, o el evento solo, que da sus candidatos), **o** `flujo` (las sentencias anotadas con `@pcsphp-flujo`); `depth` de 1 a 4, 3 por defecto | El recorrido paso a paso, en el orden en que está escrito el código (no el de ejecución: ramas, bucles y excepciones no se distinguen): la entrada (ruta, patrón, método, sesión y manejador), el acceso, el interruptor del módulo y cada paso con su vía (llamada, evento, cola o tarea programada) y lo que hace: qué escribe, qué opciones lee, qué textos pide, qué vistas pinta, qué activos carga y qué eventos emite, con sus escuchadores, que también se recorren. Cada símbolo sale una vez; los eventos sin escuchador se cuentan. **Nunca enseña el valor de un secreto** |

### La precisión de cada llamada

Cada llamada que devuelven `symbol` y `symbol_uses` lleva cómo se sabe a quién llama:

- **exacta**: el destino se resuelve sin dudas (una llamada estática con el nombre de la clase, un `new`, `self::`, `parent::`, una llamada sobre `$this` por la
  herencia y los traits, una variable con tipo conocido por su parámetro, un `@param`, un `@var` o un `new`, o una
  llamada encadenada por el tipo de retorno declarado de la anterior). Un `@var` o un `@return` desfasado da una
  arista exacta equivocada: el docblock se toma como verdad;
- **por nombre**: `$objeto->metodo()` sin tipo conocido; va con la lista de métodos que se llaman así (los candidatos);
- **anotada**: una llamada dinámica cuyo destino dice una marca `@pcsphp-llama` en el código (abajo);
- **dinámica**: el nombre se calcula al ejecutar (`$funcion()`, `$objeto->$metodo()`) y nadie lo ha anotado;
- **nativa**: una función o clase de PHP;
- **externa**: algo de fuera de `src/app` (una librería de `vendor/`).

Antes de cada respuesta, el servidor comprueba si algún archivo cambió y lo vuelve a leer: no contesta con líneas viejas.

### El índice desde la terminal

```bash
bin/cli atlas            # pone el índice al día (solo lo que cambió) e imprime la cobertura
bin/cli atlas --entero   # lo rehace desde cero
bin/cli atlas --check    # dice si está al día, sin escribir; sale con error si no
bin/cli atlas --md       # escribe el mapa para personas en files/atlas/md/
```

### El mapa para personas

`bin/cli atlas --md` escribe en `files/atlas/md/` unas 2.100 páginas Markdown con enlaces relativos estándar (cualquier
visor las abre; Obsidian, como bóveda):

- `README.md`: el índice por módulo, con la cobertura arriba; `rutas.md`, todas las rutas;
- `types/<espacio de nombres>/<Clase>.md`: una página por clase, interfaz, trait o enum, con qué es, dónde está, de
  quién hereda, sus miembros y, por cada método, quién lo llama y a quién llama, con la precisión y un enlace al otro
  lado;
- `files/…`: una página por archivo con funciones globales, closures o código fuera de una clase;
- `routes/<ruta>.md`: una página por ruta, con su método, su patrón, si exige sesión, qué tipos entran y por qué vía, el
  método que la atiende y su **árbol de llamadas hasta tres niveles** (exactas y anotadas; las «por nombre», aparte, con
  sus candidatos).
- la carpeta `tables`: una página por tabla, con lo mismo que devuelve `table_uses` y enlaces a las páginas de quien escribe y
  de quien lee. Las páginas de ruta y de método llevan además una sección «Escribe en», con enlace a cada tabla.
- las carpetas `options` y `modules`: una página por opción de configuración y una por interruptor de módulo, con lo
  mismo que devuelven `config_option` y `module_off`. Las páginas de método llevan «Lee las opciones».
- la carpeta `texts`: una página por grupo de textos, con sus claves, quién las pide, la traducción en cada idioma, las
  huérfanas y las que faltan, con lo mismo que devuelve `text_origin`.
- `vistas.md` y la carpeta `views`: el índice de las vistas y una página por vista, con lo mismo que devuelve `view` y
  enlaces a quien la pinta, a sus parciales y a la página de sus textos.
- `eventos.md` y la carpeta `events`: los eventos (`contexto:evento`), con quién los emite y quién los escucha, la
  cola y las tareas programadas. Las páginas de ruta llevan «Dispara», con los eventos que emite lo que la atiende.
- `activos.md`: cada sitio que carga una hoja de estilo, un script o una librería, con lo que nombra y si el archivo
  existe. Las páginas de ruta llevan «Carga».
- la carpeta `manual`: el manual del código, que enseña en orden. Su primer capítulo, «Un módulo de verdad:
  Publicaciones», recorre un módulo completo (entrar, pintar, cargar, guardar, leer y traducir, apagar) con los datos
  del mapa; donde hay algo que el mapa no puede seguir, la página lo dice en «Lo que el mapa no ve». En un proyecto
  sin Publicaciones, dice que no aplica.

**Las escrituras y su precisión.** Una escritura es **exacta** si sale de un `save()`, `update()` o `delete()` sobre un
mapper de tipo conocido (o de su `getModel()`); **sql** si es una sentencia `INSERT`, `UPDATE`, `DELETE`, `REPLACE` o
`TRUNCATE` con la tabla escrita en el código; **anotada** si la dice una marca `@pcsphp-escribe`; y **dinámica** si la
tabla se calcula al ejecutar. Lo que no puede leer, lo cuenta como «sin ver».

**Los textos y su precisión.** Una petición de texto (`__()`, `lang()`, `Config::i18n()`, una notificación) es **exacta**
si su grupo y su clave se leen en el código; **por vista** si la vista recibe el grupo de quien la pinta y todos los
que la pintan le dan un texto (cuenta como resuelta; si son varios, la petición los lleva todos en `groups`); **envoltorio** si pasa por una función que llama a `__()` con un grupo fijo
(se resuelve en quien la llama); **anotada** si la dice una marca `@pcsphp-texto`; y **grupo dinámico** o **clave
dinámica** si se calculan al ejecutar. Lo que queda de grupo dinámico son, sobre todo, vistas cuyo grupo llega en un
arreglo que el mapa aún no sigue y vistas que nadie pinta desde `src/app`. Los diccionarios se leen sin
ejecutarlos, y cada traducción dice de qué fuente viene y si solo existe con un módulo encendido.

Cada página dice lo que no ve: las llamadas dinámicas sin anotar y la declaración que no localiza. Solo se reescriben
las páginas que cambiaron, y se retiran las que ya no existen. Casi todo es un mapa de consulta; lo que enseña en
orden es la carpeta `manual`, que crece por capítulos.

### Las marcas `@pcsphp`

Lo que la máquina no puede deducir se anota en el código con un comentario de una línea que empieza por
`@pcsphp-<tipo>`. La marca vale para la sentencia siguiente, o para lo último de su línea si va al final:

```php
//@pcsphp-llama \get_config
$value = $getConfig('terminal_color');
```

| Marca | Valor | Qué dice |
| :-- | :-- | :-- |
| `@pcsphp-llama` | `\Clase::metodo`, `\funcion` o `\Clase` (para un `new $x`), separados por comas | A quién llama una llamada dinámica de esa sentencia |
| `@pcsphp-ruta` | un nombre de ruta | Qué ruta usa |
| `@pcsphp-roles` | `\Clase::CONSTANTE` | De qué constante salen unos roles |
| `@pcsphp-flujo` | un nombre en minúsculas con guiones | A qué flujo pertenece la sentencia |
| `@pcsphp-escribe`, `-lee` | una tabla, o `tabla.columna` | Qué tabla escribe o lee la sentencia, cuando el código no lo deja ver; `-escribe` vuelve «anotada» una escritura dinámica |
| `@pcsphp-opcion` | una opción de configuración | Qué opción lee la sentencia, cuando su nombre se calcula al ejecutar |
| `@pcsphp-texto` | `grupo › clave` | Qué texto pide la sentencia, cuando su grupo o su clave se calculan al ejecutar: la vuelve «anotada» |
| `@pcsphp-escucha` | `contexto:evento` (un contexto de clase, como `\Clase:evento`) | A qué evento atiende un `listen()` cuyo nombre o contexto se calcula al ejecutar |

`bin/cli verify-integrity` (la comprobación 78) falla si una marca está mal formada o es de un tipo desconocido, si una
`-llama` o una `-roles` nombra algo que el índice no tiene, si una `-ruta` no está registrada, si una `-escribe` o una `-lee` nombra una tabla que no existe, si una `-opcion` nombra una opción que nadie declara, lee ni escribe, si una `-texto` nombra un grupo o una clave que ningún diccionario tiene, si una `-escucha` no anota ningún `listen()` dinámico de su sentencia o nombra un evento que nadie emite, o si una `-llama` no
anota ninguna llamada dinámica de su sentencia. `@pcsphp-config`, la cabecera de los archivos de configuración, no es
una de estas marcas.

El índice se genera en cada clon, con sus módulos, y no viaja: un mapa del código de un sitio desplegado sería una guía
para quien ataca.

Las rutas salen del registro vivo (el mismo que usa `bin/cli route-inventory`), así que incluyen las de tus módulos.

Un ejemplo: «¿puede mi proyecto quitarle a la administración general los ajustes de Seguridad?». `route_explain` con
`configurations-system-security` y `userType: 1` responde que la ruta concede por
`SettingsController::ROLES_SECURITY_AND_AI` (archivo y línea), que esa constante la usan cinco rutas, que retirarla se
hace editando la constante (la actualización del framework funde el cambio; anótalo en `DIFERENCIAS.md`) y que
`user-types.php` no puede hacerlo. Lo que el mapa no ve lo dice en `notSeen`: hoy, 47 de 407 rutas que se declaran en
bucle o en dos sitios, cuyo origen no localiza.

`bin/cli verify-integrity` comprueba que estas respuestas cuadran con lo que el framework hace de verdad: los permisos,
ruta por ruta y tipo por tipo; y el índice, contra la reflexión de PHP (cada clase con sus métodos, líneas y constantes)
y contra un censo hecho por otro camino; y comprueba también que la constante de roles de una ruta es la que su
declaración nombra de verdad, no otra con el mismo valor; y que la tabla y las columnas de cada mapper son las que PHP
lee en su clase; y que las opciones declaradas son las que el framework declara al arrancar. Las diferencias entre los
mappers y `databases/piecesphp_structure.sql`, y las opciones que se leen sin que nadie las declare, las imprime como
aviso. Si no
cuadran, falla. Si
el clon no trae `openapi.json` o la documentación, esa herramienta responde con el motivo.

## Para quien mantiene el framework

El servidor es `PiecesPHP\Core\Mcp\DevServer`: `handle()` recibe un mensaje JSON-RPC ya decodificado y devuelve la
respuesta (o nada, si es una notificación); la acción `mcp-dev` solo lee líneas, llama a `handle()` y escribe. Una
herramienta nueva se añade ahí, con su `inputSchema`, y su caso en la suite `core/mcp-dev`. El índice del código vive en
`PiecesPHP\Core\Atlas` (`SymbolIndex` lee las declaraciones y las llamadas con `PhpToken`, sin ejecutar nada; `CallGraph`
resuelve cada llamada; `AtlasStore` guarda un JSON por archivo con su sha1; ADR 0091), con su suite `core/atlas-symbols`. **Nada más puede salir por
la salida estándar**: un aviso impreso rompe al cliente (los avisos van a la salida de error). Es la ronda 1 del ADR 0075;
el asistente integrado del panel, con herramientas por permiso, llegará con el centro de mando de la IA.
