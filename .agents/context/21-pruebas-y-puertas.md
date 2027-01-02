# Pruebas útiles en desarrollo

> Para fines de ejecución local se usa ```$ bin/cli ``` para declarar explícitamente que es loca, que es lo mismo que usar ```$ php index.php cli --local ```.

## Verificación de integridad

```bash
bin/cli verify-integrity                      # comprueba
bin/cli verify-integrity update-snapshot=yes  # regenera la instantánea
```

Devuelve **código de salida 1** si algo falla, así que sirve tal cual en CI.

Comprueba **treinta y una** cosas (la 30, `GET_ROUTE`, desde P36: ver `05-routing-y-permisos.md`; la 31, la carga del arranque), numeradas en el propio `VerifyIntegrityTask::run()`: **esa numeración es la fuente, no esta lista.** Las dos primeras, sobre los archivos PHP de `src/app` e `index.php`:

1. **Docblocks sin cerrar.** Un comentario de bloque que no cierra, y —lo importante— un
   docblock que se ha tragado una declaración de función.
2. **Firmas desaparecidas.** Compara el inventario de funciones y métodos contra
   `files/dev/integrity-signatures.json`, que se versiona. Solo reporta desapariciones:
   una firma nueva es trabajo normal, que algo deje de existir no lo es.

**Por qué existe.** Una sesión que solo tocaba docblocks dejó uno sin cerrar; el
comentario se tragó la declaración siguiente y ese método dejó de existir.
**`php -l` no lo detecta** —un docblock sin cerrar no es un error de sintaxis— y PHPStan
tampoco lo señaló. Se reprodujo el fallo para validar la tarea: `php -l` responde «No
syntax errors» y `verify-integrity` lo caza por las dos vías.

Usa el analizador léxico de PHP, no expresiones regulares sobre el texto: `/*` aparece
dentro de cadenas —`'image/*'` es el caso típico— y contarlo a pelo daba 32 falsos
positivos en las vistas.

Las otras veintisiete, en el orden en que corren:

| # | Qué comprueba |
| --: | :-- |
| 3 | Toda clase declarada **se puede cargar** por su ruta PSR-4 |
| 4 | El núcleo **no eclipsa** ninguna clase de los paquetes `piecesphp/*` |
| 5 | Las sobreescrituras de ruta **siguen decidiendo algo** |
| 6 | No hay llamadas a **funciones deprecadas** |
| 7 | Los cuatro paquetes **no se han desviado** del instrumental común |
| 8 | No crecen los **comentarios narrativos** |
| 9 | Los guiones de `bin/` están **marcados como ejecutables en el índice de git** (T51) |
| 10 | Todo tipo declarado en un `$fields` **existe en el vocabulario** de `EntityMapper` |
| 11 | La lista de tablas con acuñado de slug de `volatile-state.json` **coincide con la que el código descubre** |
| 12 | La lista de **rutas prohibidas vive en un solo sitio**, y sus **excepciones solo liberan rutas GET**, con su razón escrita (T100) |
| 13 | Todo el PHP versionado **se analiza o está declarado fuera** del universo de PHPStan |
| 14 | Todo `objectToMapper()` **siembra la instantánea** de la fila |
| 15 | Ninguna propiedad se declara **después del primer método** (T89) |
| 16 | Ningún docblock quedó **separado de lo que documenta** (T91) |
| 17 | La versión **instalada** de cada paquete contra la **última etiquetada** en su repositorio hermano. **AVISA, no falla** (T107) |
| 18 | Ningún `if/else` tiene **las dos ramas iguales**. Por ÁRBOL DE SINTAXIS (nikic/php-parser), no por expresiones regulares (bloque S) |
| 19 | Los **retornos ignorados** sin declarar no han crecido |
| 20 | Ningún **enlace** del árbol servido apunta al vacío |
| 21 | Las **claves de traducción** que nadie pide no han crecido |
| 22 | Las **etiquetas de cada vista** cuadran |
| 23 | Ninguna **ruta** de un módulo con control de acceso queda **sin declarar** |
| 24 | Las **concatenaciones de SQL** con valor de petición no han crecido |
| 25 | Ninguna forma **«para leer»** acaba ejecutándose sin declararlo |
| 26 | Las cifras de la **línea base de PHPStan** dicen lo mismo |
| 27 | Ningún **identificador de SQL** viene de la petición |
| 28 | La **interpolación de SQL** con valor de petición no ha crecido |
| 29 | Toda **carpeta de subidas** está protegida o declarada |

> **La 60, lo público no enseña a atacar** (regla 40 §6bis): el código en línea de las secciones de seguridad del `CHANGELOG` se contrasta con `files/dev/public-security-doc-allowed.json`, y ningún documento público lleva una carga de ataque. Solo ve secciones con «seguridad» en el título, un método sin paréntesis ni `::` pasa, y lo permitido vale en cualquier sección: no sustituye a leer. No aplica en la distribución.

> La de los tipos existe porque `'type' => 'test'` —«text» mal escrito— sobrevivió años en
> `SystemApprovalsMapper`: con un tipo desconocido, `validateType()` devuelve **`true` para
> todo**, o sea que el campo **deja de validarse**. Ver T54. Comprueba 370 tipos declarados.

> La de los volátiles existe porque esa lista está **copiada**: sale de
> `PreferSlugsFiller::mappersWithSlug()`, y una vez escrita nada detectaba que divergiera. Añadir
> un módulo con `preferSlug` la dejaba corta en silencio y el recorredor reportaría un hallazgo
> falso.

> Esa última existe porque el repositorio tiene `core.fileMode = false`: `chmod +x` funciona en
> el disco y **git no lo registra**, así que el guion corre aquí y llega sin permisos a quien
> clone. **Mira también el final de la primera línea**: un guion con CRLF no arranca, porque
> `env` busca un intérprete llamado «php\r» — pasó con tres. En su primera corrida encontró cuatro, y uno era **`bin/rector`**, que está documentado
> en `CLAUDE.md` y devolvía «Permiso denegado» (salida 126).

Cuando un cambio de firmas sea intencionado, regenera la instantánea y **commitéala con
el mismo cambio**.

> **`ReflectionProperty::setAccessible()` está DEPRECADO en PHP 8.5** y aquí una deprecación **aborta**: una prueba
> con reflexión que lo llame muere con «deprecated since 8.5, as it has no effect since PHP 8.1». Desde 8.1 la
> reflexión lee lo protegido sin él: no se llama (medido en `#763`).

> **Trampa de la 19, medida el 2026-10-02 (`#759` y `#769`):** la marca `//RETORNO-IGNORADO:` exime **su línea y las
> DOS siguientes, contando desde la PRIMERA línea de la marca**. Así que con tres llamadas seguidas la tercera se
> queda fuera, y **si la propia marca ocupa dos líneas, solo cubre UNA llamada**. Lo seguro: la marca en una línea,
> delante de cada llamada.

> **`gates` NO corre las suites que declaran `network`** (10 el 2026-10-02, entre ellas `core/injected-scripts` y
> `core/backups-screen`): lo dice con su motivo y la forma de incluirlas, `bin/cli gates with=external`. Ojo: eso
> arrastra `tests:mautic-batch-send`, que declara `email` y envía correo de verdad (ADR 0011). Una suite de pantalla
> que se mezcle con una de funciones puras le pega su `network` y **saca a las dos de `bin/verify`**: por eso la
> pantalla de respaldos tiene suite propia.

> **Trampa de la 19, la otra cara:** el trinquete falla si las **sin declarar** crecen, pero **no si las
> «declaradas» que dice el artefacto son MENOS de las que mide el campo** (ver la memoria
> `trinquete-declaradas-count-mayor`). El 2026-10-02 el artefacto decía 79 y el campo medía 89 sin que nada fallara.

## La verificación por área (ADR 0062, bloque GD, 2026-10-16)

```bash
bin/verify --changed-since=<commit>          # check-routes, phpstan y verify-integrity enteras; formato y gates, solo lo tocado
bin/cli gates changed-since=<commit>         # solo gates, por área
```

- **Qué corre** (`GatesTask::selectByArea()`): las suites sin `//@areas` (siempre), la suite cuyo archivo cambió, y las
  que tienen un área que casa con un cambio. **Todas** si algún cambio no es documentación (`.agents/`, `.claude/`,
  `source-docs/`, `.md` de la raíz) ni cae en `GatesTask::AREA_MODULES` ni es el archivo de una suite. La línea
  «SELECCIÓN POR ÁREA» dice cuántas y por qué, y si las fuerza todas, el primer archivo que lo hizo.
- **Los errores de las pruebas se marcan y se podan** (ADR 0063) en los tres registros: `gates` y una suite sola lo hacen
  solos; **cualquier otra orden** (una provocación, `bin/check-routes`, `bin/navegador`, una medida) va con
  `bin/con-marca -- <orden>`, que abre una corrida, la exporta en `PCSPHP_TEST_RUN`, poda al salir
  (`bin/cli test-run-prune run=<corrida>`) y sale con el código de la orden. Dentro de otra corrida, la usa y no poda.
- **`App/Locations/` NO está en `AREA_MODULES` a propósito** (decidido en JAH, `#1963`): un censo por nombre ve 13
  suites que la nombran, pero no lo indirecto (organizaciones y perfiles guardan sus ciudades, el geovisor pinta sus
  puntos, los formularios piden sus selectores por AJAX). Tocarla fuerza todas las suites, y es lo seguro. Añadirla
  pide antes medir esas dependencias.
- **Cambiados** = `git diff --name-only <commit>` más lo nuevo sin seguimiento. Un commit que no existe: error y salida 1.
- **La parcial no cierra nada**: su última línea es «VERIFICACIÓN PARCIAL … NO vale para cerrar un bloque ni para avalar
  una etiqueta». Al cerrar un bloque, al etiquetar y al cerrar la jornada, `bin/verify` sin argumento.
- **Declarar un área**: una línea `//@areas src/app/classes/<Módulo>/` por carpeta en la cabecera de la suite, antes de
  `CliActions::make`. **Regla mecánica** (la de GD3): las carpetas de `AREA_MODULES` que contienen una clase que la suite
  importa con `use`. Si no importa ninguna, no lleva área. La **53** exige que cada área exista y caiga en la lista; la
  **8** no cuenta `@areas` como prosa, y solo en `local-tests/`.
- **Medido el 2026-10-16** (`#1489`): 12 de 155 suites con área (las más lentas; `input-guards`, 39,6 s, sin área por la
  regla). Con solo `.agents/estado/` cambiado corrieron 142 de 154 en 118 s, frente a 184 s la entera: **hoy ahorra
  poco**; crece a medida que las suites declaren su área. Cada línea de suite lleva su tiempo: «(12,3 s)».
- **Trampa de la demostración**: `changed-since=HEAD~1` depende de qué commit es `HEAD~1`. Si es un artefacto de
  `files/`, fuerza todas (`files/` es núcleo). Para demostrar, un hash literal.

### La 52: nadie llama desde el código a un método que decide la operación por la ruta (P167)

Los diez `action()` que llaman a `BaseController::isEditRoute()` sacan alta o edición del **nombre de la ruta**. Llamados
desde otro código, con otra ruta, fallan en silencio: así estuvo «Mi organización» sin guardar desde la `v8.0.0`
(`#1447`). La 52 busca esos métodos en `src/app/classes` y `src/app/core` y falla si el código los llama con un
receptor que sabe resolver (`new Clase`, `Clase::`, `$this`/`self`/`static`/`parent` en la clase o una hija, una
variable con `new Clase` en la misma función). Las llamadas de `local-tests/` no cuentan: `core/operation-from-route`
llama a propósito, y una suite que llame mal falla en su balance. Cuesta 0,18-0,24 s. **Lo que hay que hacer en su
lugar**: extraer el cuerpo a un método que reciba la operación (`saveOrganization(…, bool $isEdit)`; receta 4 de
`13-recetas.md`).

## La línea base de PHPStan

`PHPStanResult.Summary.baseline.txt` **no es una corrida viva**: es el punto de
comparación congelado. `bin/phpstan` reescribe `PHPStanResult.txt` y
`PHPStanResult.Summary.txt` en cada ejecución, pero el `.baseline.txt` solo cambia
cuando **decidimos aceptar** un recuento nuevo.

Se versiona a propósito, por lo mismo que la instantánea de integridad: un clon limpio o
CI no tienen contra qué comparar sin él. Y `PHPStanResult.txt` también, porque
`bin/tools/refactorization/Rector.php` lee de ahí la lista de archivos que analiza.

```bash
bin/phpstan        # corrida viva: sale con 1 si el total sube, o si la base no declara su reparto
```

**También sale con 1** (`#324`):

- si PHPStan no pudo analizar algún archivo (error de sintaxis, `phpstan.parse`, un archivo ilegible): con uno roto,
  PHPStan informa **1 error en vez de 669** y antes eso pasaba en verde;
- si el total queda **por debajo** de la base sin haberla actualizado con su `[REPARTO]`: bajar es bueno, pero hasta que
  se declara no es una cifra de confianza. Se anota el reparto, se vuelve a correr y da «igual que el baseline».

**La base no se acepta copiando el archivo** (la forma con `cp` quedó vieja). Se edita a mano:

- la cifra, en un solo sitio: el campo `[TOTAL DE ERRORES VISIBLES]` del `[RESUMEN]` del final;
- una línea `[REPARTO] <nueva> <- <anterior> = <n> arreglos + <n> supresiones`, con `+ <n> destapados` o
  `+ <n> murieron` cuando los haya (`bin/phpstan-process-result.php:190-258` rechaza un reparto que no cuadra).

La comprobación 26 de `verify-integrity` falla si las cifras de la base se separan. Mover la base es una
decisión, no un paso rutinario: solo con el cambio que la justifica, y **en el mismo commit**.

### Las supresiones van en dos listas (lote 9.2)

`ignoreErrors` de `bin/phpstan.neon` está partido en dos:

- **PERMANENTES**: el motivo es el diseño del framework (variables que inyecta el renderizador en las vistas,
  interruptores de módulo por despliegue, suites de caracterización, la política de tipos que no se exige). No
  llevan condición de retirada.
- **TEMPORALES**: deuda. Cada una lleva `# SE RETIRA CUANDO: <condición>`. Se retira quitándola, corriendo
  `bin/phpstan` y arreglando o acotando por ruta lo destapado, con la línea `[REPARTO]`.

Entre las dos queda el bloque **«Condiciones redundantes y código muerto»**, que es mixto y no se parte:
`bin/phpstan-deadcode` lo localiza por dos delimitadores literales (el título del bloque y `# ── PHPDoc ──────────`).
Dentro, cada MOTIVO dice la clase: permanentes el 1, 2, 3 y 5; temporales el 4 y `if.alwaysFalse` por ruta.

**EL ORDEN IMPORTA.** Un error que casa con dos entradas lo consume la PRIMERA; la otra sale en `PHPStanResult.txt`
como «Ignored error pattern … was not matched». El total visible **no se entera**. Medido en `#184`: un primer
reordenamiento dejó el total en 715 y pasó de 6 a 9 patrones sin casar. Por eso las específicas van antes que las
generales que las cubren. La de `DataImportExportUtilityRoutes.php` no casaba (la consumía el `if.alwaysFalse` por
ruta) y se retiró en el lote 10, con su sección «fuera de lista por orden».

**Una supresión nueva entra en una de las dos listas**, y si es temporal, con la condición. Un reordenamiento se da
por bueno solo si `PHPStanResult.txt` sale idéntico salvo el ancho de la tabla, no por el total.

**Un patrón que no casa es una puerta roja** (lote 10, ronda C): `bin/phpstan-process-result.php` lee los errores
sin archivo de la pasada (`PHPStanResult.8.5.json`; desde el ADR 0020 solo se mide PHP 8.5) y sale con 1 si alguno es «Ignored error
pattern … was not matched». Una supresión muerta miente sobre lo que se calla, y al reordenar puede empezar a tapar
otra cosa. Los seis que había se retiraron en esa ronda.

## Unitarias

### Quién juzga cada suite

**Una prueba vale más cuando quien juzga no es quien produjo el resultado** (T21). Esta tabla
está para saber, de un vistazo, cuáles se apoyan en un juez externo y cuáles se creen a sí
mismas — las segundas son las que hay que mirar con más cuidado.

| Suite | Quién juzga |
| :-- | :-- |
| `core/scheme-sql-round-trip` | **MariaDB** — aplica los dos scripts de verdad |
| `core/prefer-slug` | **MariaDB** — crea filas reales y comprueba lo que queda escrito |
| `core/generic-content` | **MariaDB** — cuenta filas antes y después |
| `core/db-restore` | **MariaDB** + **`db-backup`** — restaura un volcado real producido por la tarea de respaldo, no uno de juguete. Ver T96 |
| `core/database/type-vocabulary` (paquete) | **Se juzga sola**, pero compara seis fuentes entre sí: la deriva de una la delatan las otras cinco |
| `core/db-backup-round-trip` | **MariaDB** + `password_verify()` |
| `core/mapper-finders` | **MariaDB** |
| `core/otp-fresh-user` | **MariaDB** |
| `core/helpers-directories` | **El sistema de archivos** |
| `core/http-client` | **La red** — sale a `example.com` y comprueba el tiempo de espera contra `10.255.255.1`. Declara `network`: solo corre con `gates with=external` (T130) |
| `core/http-client-request-build` | **Se juzga sola** — mira la URI, el cuerpo y las cabeceras que construye el cliente, sin red. Entra en la pasada por defecto |
| `core/database-exporter` | Base de datos y archivo |
| `core/otp-write-separation` | **Mixta** — tres comprobaciones leen el cuerpo del método |
| `core/meta-property-hybrid` | **Se juzga sola** (reflexión) |
| `core/session-user` | **Se juzga sola** (valores devueltos) |
| `functions/systemOutFormatted` | **Se juzga sola** |
| `core/read-paths-survive` | **MariaDB** — y exige que el caso exista en los datos antes de medirlo |
| `core/symlink-no-window` | **El sistema de archivos** — un banco en `sys_get_temp_dir()`, más tres comprobaciones que leen el cuerpo del método (T108) |
| `functions/systemOutFormatted` | **Se juzga sola** — ejerce los DOS modos pasando la condición de terminal: **17/17, cero omitidas y sin pty** (T124) |
| `core/operation-from-route` | **MariaDB** — invoca el controlador de verdad; el caso coherente usa un id inexistente, así que **no escribe** (T120) |
| `core/cache-criteries-round-trip` | **Se juzga sola** — la IDA la produce `jsonSerialize()` de producción, no la prueba (T123) |
| `core/mautic-batch-logic` | **Se juzga sola** — el recorrido de envío masivo contra un transporte FALSO: sin red, sin claves, sin correo (T125) |
| `tests:mautic-batch-send` | **RED y CORREO** — la otra mitad, con el adaptador real. Fuera de la pasada por defecto, y VISIBLE con su motivo (T125, T126) |
| `verify-integrity` | **Se juzga sola**, salvo el analizador léxico de PHP |

#### `core/http-client`: dos suites desde T130

El 2026-08-25 salió de la pasada por defecto, porque escribía a un buzón de `webhook.site` con un identificador
fijo, y nunca había impreso balance. Se reconstruyó en dos: `core/http-client-request-build` prueba sin red lo
que el cliente construye, y entra en `gates`; `core/http-client` sale a la red contra destinos reservados
(`example.com`, por la RFC 2606, y `10.255.255.1` para el tiempo de espera), y solo corre con `with=external`.



- PiecesPHP\Core\Helpers\Directories
    - Se probaron las siguientes funcionalidades:
        - Normalización de rutas
        - FileObject y Enlaces Simbólicos
        - DirectoryObject Scan y No-Recursión en Symlinks
        - FilesIgnore (Exclusión e Inclusión)
        - Borrado Seguro (Trust the Path)
    - src/app/core/system-controllers/local-tests/UnitTest-Helpers_Directories.php
```bash
bin/cli unit-tests:core/helpers-directories
```
- PiecesPHP\Core\Http\HttpClient
    - Se probaron las siguientes funcionalidades:
        - GET con parámetros de consulta
        - POST con cuerpo JSON
        - Fusión con override_defaults = true
        - Fusión con override_defaults = false
        - Timeout configurado
    - src/app/core/system-controllers/local-tests/UnitTest-HttpClient.php
```bash
bin/cli unit-tests:core/http-client
```
- Buscadores de mapper (`getBy`, `lastModifiedElement`, `getByMultipleCriteries`)
    - Congela el contrato de los buscadores estáticos antes de tocar la nulabilidad.
    - Se probaron:
        - `getBy()` con id inexistente devuelve `null`
        - `getBy()` sin el flag devuelve `\stdClass`
        - `getBy()` con el flag devuelve una instancia del propio mapper
        - `lastModifiedElement()` respeta el mismo contrato, y sus dos ramas coinciden
          en si hay resultado
        - `getByMultipleCriteries()` sin coincidencia devuelve `null`
    - **Es de solo lectura**: no inserta, no actualiza y no borra. Descubre un id
      existente en ejecución y omite el caso «encontrado» si la tabla está vacía.
    - **Recorre mappers reales a propósito.** `getBy` no se hereda: está copiado en 26
      mappers concretos, así que una prueba contra un mapper de juguete sería una copia
      más y no protegería ninguno.
    - src/app/core/system-controllers/local-tests/UnitTest-MapperFinders.php
```bash
bin/cli unit-tests:core/mapper-finders
```
- Sesión y usuario (`getLoggedFrameworkUser`, `SessionToken`)
    - **Pruebas de caracterización, no de aspiración**: describen el comportamiento
      ACTUAL, incluido el defectuoso, para poder cambiarlo con red.
    - Se probaron:
        - `getLoggedFrameworkUser()` sin sesión devuelve `null`, y es estable
        - Encadenar sobre ese resultado sin comprobar **falla** — la forma exacta de los
          123 errores de nulabilidad
        - `SessionToken::getJWTReceived()` devuelve **cadena vacía**, nunca `null`
        - `isActiveSession()` con entradas inválidas devuelve `false` sin lanzar
        - Sin sesión activa no hay usuario: las dos vías coinciden
    - Cuando la ventana de nulabilidad cambie el contrato, varias fallarán. **Ese fallo
      es la señal**, no un problema: cada prueba dice qué se espera que pase entonces.
    - src/app/core/system-controllers/local-tests/UnitTest-SessionUser.php
```bash
bin/cli unit-tests:core/session-user
```
- Separación de lectura y escritura en OTP
    - **Dos comprobaciones son ESTRUCTURALES a propósito**: la versión de comportamiento
      exigiría crear un usuario sin registros —escribir en una base ajena— y además no
      fallaría, porque el relleno masivo que había en `routes()` tapaba el defecto.
    - Se probaron:
        - `getOTPData()` y `getTOTPData()` no contienen ninguna escritura
        - `UserSystemFeaturesRoutes::routes()` no consulta ni escribe
        - Un intento de credenciales fallido no cambia el conteo de filas (solo lectura)
    - src/app/core/system-controllers/local-tests/UnitTest-OTPWriteSeparation.php
```bash
bin/cli unit-tests:core/otp-write-separation
```
- `MetaProperty` tal como se ejecuta AQUÍ (el híbrido)
    - **Existe porque nadie prueba esta combinación.** `MetaProperty` está declarada dos
      veces —núcleo y `piecesphp/database`— y PSR-4 hace ganar siempre a la del núcleo por
      prefijo más largo. Lo que corre es `MetaProperty` del núcleo llamando a
      `EntityMapper::validateType()` del paquete, y **ninguno de los dos repositorios prueba
      eso**: la suite del paquete llama a `MetaProperty::validateType()`, un estático que en
      la copia que corre aquí no existe.
    - Se probaron:
        - `MetaProperty` resuelve al archivo del núcleo y `EntityMapper` al del paquete
        - Existen los métodos que `EntityMapperExtensible::addMetaProperty()` consume, y el
          mensaje de error nombra el campo
        - La ruta de fecha —por donde llegó **de rebote** el arreglo de PHP 8.5— acepta
          `null` y guarda la cadena TAL CUAL, sin convertirla en `DateTime`
        - `null` en un campo mapper anulable no instancia nada
        - Nada de lo anterior emite una deprecación
    - **Es de solo lectura**: el caso de tipo mapper usa `null` justamente porque es el
      camino que no llega a tocar la base de datos.
    - **Contraste comprobado**, no supuesto: cargando la copia del paquete en aislamiento,
      `getInternalName()` no existe, `validateType()` sí, y una fecha vuelve como `DateTime`
      en vez de como cadena. Cuatro de las doce comprobaciones cambian de resultado según
      qué copia se cargue, que es exactamente lo que se quería fijar.
    - src/app/core/system-controllers/local-tests/UnitTest-MetaPropertyHybrid.php
```bash
bin/cli unit-tests:core/meta-property-hybrid
```
- `db-restore`, el viaje de ida y vuelta
    - Respaldar, cambiar, restaurar y comprobar que volvió. Más el rastro que la LEY 12 necesita.
    - src/app/core/system-controllers/local-tests/UnitTest-DbRestore.php
```bash
bin/cli unit-tests:core/db-restore
```
- Contenido genérico: leer no crea, guardar sí
    - Construir el pseudo-mapper —abrir el formulario— y leerlo **no** deja fila; guardarlo sí, y
      guardar de nuevo no duplica.
    - src/app/core/system-controllers/local-tests/UnitTest-GenericContent.php
```bash
bin/cli unit-tests:core/generic-content
```
- El acuñado del `preferSlug`
    - Que dos peticiones simultáneas **no** acuñen dos slugs distintos, que una fila sin nombre
      no reciba URL permanente, y que la tarea de relleno masivo rellene lo nulo **sin tocar** lo
      que ya tiene valor.
    - src/app/core/system-controllers/local-tests/UnitTest-PreferSlug.php
```bash
bin/cli unit-tests:core/prefer-slug
```
- El SQL del esquema, de ida y de vuelta
    - Descubre TODOS los mappers, emite el `CREATE` y el `DROP`, y **se los da a MariaDB** en
      una base de usar y tirar.
    - **En verde.** Salió en rojo mientras había tablas que no se podían crear desde sus propios mappers
      (T52); si vuelve a rojo, un mapper dejó de describir su tabla.
    - src/app/core/system-controllers/local-tests/UnitTest-SchemeSqlRoundTrip.php
```bash
bin/cli unit-tests:core/scheme-sql-round-trip
```
- Pruebas variadas sobre funciones
    - src/app/core/system-controllers/local-tests/UnitTest-Functions.php
```bash
bin/cli unit-tests:functions/systemOutFormatted
```

## Otras

- Prueba de uso de Mautic
    - Se probaron las siguientes funcionalidades:
        - Segmentación automática
        - Envío de emails
    - src/app/core/system-controllers/local-tests/test-mautic-cronjob.php
    - Se deben configurar las credenciales de Mautic en secure-keys/mautic en el siguiente formato:
```txt
[API_URL]::[CLIENT_ID]::[CLIENT_SECRET]::[EMAIL_FROM]
```
```bash
bin/cli tests:mautic-batch-send
```

## Las suites en un clon (JUQ, H798, 2026-12-18)

Una suite del framework no supone la configuración de fábrica: `//@requires-config type:2` (o `type:3`) si crea
usuarios de ese tipo; lo que depende de la distribución, con `Distribution::isDistribution()` /
`Distribution::notApplicableLine()`; un guion que no viaja, en `GatesTask::SUITE_DISTRIBUTION_REQUIREMENTS`. La prueba:
simular la configuración de un clon (por ejemplo: `retire [2,3]`, contacto apagado, su política de claves, sus
destinatarios y las marcas `.piecesphp-distribution`/`.piecesphp-proyecto`) con copia, sha1 y trap en UNA llamada, y
correr las suites con `gates only=…` en serie, sin nada más en marcha. **Límites**: `only=` busca por trozo (arrastra
homónimas largas); `gates` cuenta `[OMITIDA]` y `[OMITIDO]` (JUR `c3f732251`); las ramas «no aplica en la
distribución» de las suites que miran etiquetas o guiones no se ejercitan aquí (existen en este repositorio).

## Recorrer las rutas

```bash
bin/cli route-inventory                                   # primero, el inventario
bin/walk-routes    --base=https://85.localhost/…/src       # ¿revienta algo?
bin/walk-attribute --base=https://85.localhost/…/src       # ¿qué ruta de lectura ESCRIBE?
```

Las dos **invalidan la caché de código al arrancar** y abortan si no pueden.

`walk-attribute` toma una foto de la base y del árbol **después de cada petición** y le atribuye
la diferencia a la ruta que la provocó. Separa lo declarado en `files/dev/volatile-state.json` de
lo que no, y **sale con código 1** si aparece algo no declarado.

Con sesión, que es donde está lo interesante:

```bash
PCSPHP_WALK_USER=… PCSPHP_WALK_PASS=… bin/walk-attribute --base=… --json=salida.json
```

**Ojo con lo que NO puede ver**: 22 de las 36 tablas están vacías, así que un camino que solo
escribe cuando encuentra una fila incompleta no se dispara. El recorrido **subestima**.

## Una suite o una tarea que no carga (`#318`)

**Cuándo se cargan las suites** (H538, P432 a): `Test::registerRoutes()` incluye `local-tests/` solo si la petición es de
terminal o la instalación es local. Por HTTP en producción no se incluye nada; `CliActions::register()` ya solo guardaba la
acción en terminal (`CliActions.php:197-205`). Una suite no define nada que el sitio necesite al servir.

Cada suite de `local-tests/` y cada tarea de `Terminal/Tasks/` se carga con `PiecesPHP\Terminal\LoadFailures::includeFile()`,
dentro de un `try/catch`. Una que no carga (un error de sintaxis, una excepción al incluirla) **no tumba `bin/cli`**:

- cada comando escribe en STDERR `AVISO: no se cargó <archivo>: <clase>: <mensaje>` y sigue, sin cambiar su código de
  salida;
- `gates` la pinta `[NO CARGÓ]` y la cuenta como **fallo** (nunca como omitida), y sale en rojo;
- `verify-integrity`, comprobación 31, falla con «ARRANQUE: suite|task: no se cargó …» y, sin fallos, informa cuántos
  archivos cargó de cada tipo.

**Límite:** un error de compilación que PHP no convierte en excepción (redeclarar una clase) sigue siendo mortal:
`bin/cli` sale con 255. Una ruta con un patrón inválido también tumba todo, web incluida (P57): la detecta
**`bin/check-routes`**, que arranca el framework por la rama `_list-actions` de `src/index.php` (vuelve antes de
`$app->run()`), analiza cada patrón con `FastRoute\RouteParser\Std` y nombra la ruta mala aunque `bin/cli` no arranque.
Sale 0 (todas analizables), 1 (alguna inválida) o 2 (el framework no llegó a registrar las rutas: no aprueba). **No
puede ir dentro de `gates`**: con una ruta mala, `bin/cli` cae antes de llamarlo. Va en `bin/verify` (grupo L).

## Pintar una vista del panel desde la terminal

Una prueba que quiera el HTML de `panel/layout/header`, `topbar` o el menú lateral con un usuario concreto tiene que
preparar lo que `src/index.php` §9 hace en cada petición web (`#310`, H1):

- `set_config('alternatives_url', [])` (sin eso, `topbar.php` falla en su bucle de idiomas);
- `Roles::setCurrentRole($tipo)` del usuario fijado;
- incluir `src/app/config/menu.php` en modo silencioso (sin eso, `get_sidebar_menu()` falla).

Y **fijar un usuario**: sin usuario, `routeName()` y `allowedRoute()` conceden todo y la prueba da un verde falso.
Comprobación útil: el HTML no contiene `href=""`.

## La caché de la aplicación viva

Cualquier medición A/B contra la web **tiene que invalidar la caché de código antes de medir**,
y desde T51 eso no depende de acordarse: vive en el arnés y aborta si no puede hacerlo.

```bash
bin/live-cache --base=https://85.localhost/vicsen/piecesphp/src --report      # qué SAPI, qué ventana
bin/live-cache --base=… --invalidate --file=<archivo editado>                 # invalida y explica la espera
bin/live-cache --base=… --self-test                                           # provoca la trampa y la desactiva
```

`bin/walk-routes` la llama al arrancar. **Nadie puede recorrer sin invalidar.**

**La ventana medida en esta máquina son 3 segundos** —`max(revalidate_freq,
file_update_protection) + 1`, con los dos en 2— y sale de `php-fpm8.5 -i`, no de los `.ini`:
OPcache viene compilado en el binario y los archivos de configuración no lo mencionan.

## Las seis identidades de prueba y cómo se reconstruyen

**Por qué está aquí y no solo en el ADR 0023:** el ADR decide *que* las contraseñas viven en `.claude/settings.local.json`
y propuso los nombres `PCSPHP_TEST_<TIPO>_USER|PASS`. **Los nombres que existen de verdad son otros**, y esta sección es
la verdad de hoy. El ADR no se reescribe: es inmutable.

**Permiso:** el PO lo dio en la sesión del coder el 2026-09-23 («T3 escribe lo que necesites»), como amplía el ADR 0023.

En el bloque `env` de `.claude/settings.local.json` (ignorado por git, modo `0600`) viven **seis identidades**:

| Clave | Quién |
| :-- | :-- |
| `PCSPHP_WALK_USER` / `PCSPHP_WALK_PASS` | el root |
| `PCSPHP_AGENTE_<TIPO>_USER` / `_PASS` | uno por tipo: `ADMIN_GENERAL`, `ADMIN_ORGANIZACION`, `GENERAL`, `INSTITUCIONAL`, `COMUNICACIONES` |
| `PCSPHP_AGENTE_TYPES` | mapa `usuario:tipo` de los seis, separado por comas, **para no adivinar el tipo** |

**Los dos recorredores leen la sesión del ENTORNO**, y ninguno pide armar un archivo con contraseñas:

- **`bin/walk-matrix`** (desde JD, `a4c12a39`, P209 a): sin `--credentials`, parte `PCSPHP_AGENTE_TYPES` en pares
  `usuario:tipo` y toma la contraseña de la pareja `*_USER`/`*_PASS` cuyo `_USER` es ese usuario
  (`bin/walk-matrix:67-119`). Dice «credenciales del entorno: 6 identidades; tipos [0, 1, 2, 3, 4, 12]» y, si falta una
  variable, sale con 2 nombrando la VARIABLE, nunca un valor. `--credentials=<archivo>` sigue valiendo y manda.
  **Por qué cambió**: armar ese archivo desde el entorno lo deniega el clasificador de permisos de Claude Code
  («Credential Exploration», `#1829`); que lo lea la herramienta no expone nada a nadie.
- **`bin/walk-routes`** lee `PCSPHP_WALK_USER` y `PCSPHP_WALK_PASS` (`bin/walk-routes:77-78`).
- El bloque `env` de `.claude/settings.local.json` **sí llega al entorno de las órdenes**, comprobado el 2026-09-23 por
  presencia —nunca por valor—.
- **`bin/walk-matrix` solo pide rutas GET** (`:169-175`): las POST (la suplantación, la traducción por POST) no tienen
  celda; tampoco las que llevan parámetros en la URL.

**Trampa:** los usuarios existen en la base LOCAL con el prefijo `zz-agente-`. Si las claves se pierden, los usuarios
siguen ahí pero **no se puede entrar con ellos**: hay que restablecer sus contraseñas o crear otros con el mismo
prefijo. Nada de esto viaja a un clon, y la medición de la matriz depende de ello.

**Y una frontera que el coder sostuvo bien** (2026-09-23): se negó a escribir en `.claude/settings.local.json` cuando se
lo pidió el arquitecto y lo hizo cuando se lo pidió el PO en su propia sesión. La diferencia no es el contenido, es
quién lo pide: **una sesión hermana no toca la configuración de otra**. Ver `.agents/rules/30-protocolo-coder.md`, «Si
el PO te corrige directamente».

## Leer la base local desde una orden (ADR 0024, abierto el 2026-09-24)

**Qué se puede.** `mysql` y `mariadb` contra la base LOCAL, en dos moldes:

- **LECTURA:** `SELECT`, `SHOW`, `DESCRIBE`, `DESC`, `EXPLAIN` y `USE`. Nada más, y ninguna con `INTO`.
- **REVERSIBLE:** `BEGIN` … `ROLLBACK`, con lecturas más `INSERT`, `UPDATE`, `DELETE`, `REPLACE`,
  `SAVEPOINT` y `RELEASE`. Sin `COMMIT`.

**La forma de invocarlo, que no es opcional:**

```bash
mysql --defaults-file=<archivo fuera del repositorio> -e '<una sola consulta>'
```

- **`--defaults-file` es obligatorio** y solo puede haber uno. Sin él, el cliente leería además
  `/etc/mysql/my.cnf`, `~/.my.cnf` y el que señale `MYSQL_HOME`, y de cualquiera de ellos puede
  salir SQL o un host que la guarda no ha visto. `--defaults-extra-file` **no vale**: se SUMA en vez
  de sustituir.
- **El archivo solo admite** host, user, password, port, socket, database, protocol, juego de
  caracteres y las tres de TLS. Cualquier otra clave bloquea con su nombre, porque ahí dentro cabe
  `execute=` y el cliente lo concatena con el `-e` de la orden.
- **Un solo `-e`**: el cliente concatena varios y los ejecuta todos.
- **Sin contraseña en la orden** (`-p…`, `--password=`, ni sus abreviaturas): va en el archivo.
- **Sin comentarios SQL** (`--`, `#`, `/*`) dentro de la consulta.
- Vetadas: `--init-command`, `--tee`, `--pager`, `--login-path`, `--defaults-group-suffix`.

**Trampas medidas, que no son de la guarda sino del terreno:**

- **Un prefijo único del nombre largo vale como el nombre**: el cliente acepta `--hos=` y `--pas=`.
  La guarda los trata como el nombre entero; si alguna vez se añade una opción vigilada, hay que
  recordar que sus abreviaturas entran solas.
- **«Reversible» depende del motor.** El `ROLLBACK` solo deshace en tablas transaccionales. Medido
  el 2026-09-24: las 29 tablas de la base son InnoDB y las 3 entradas restantes son vistas. Un clon
  con una tabla MyISAM o Aria dejaría la fila escrita y **la guarda no puede saberlo**: el SQL sería
  el declarado.
- **Un texto que nombre a estos clientes no se escribe en la línea de órdenes.** La guarda mira el
  comando entero, y además convierte cada acento grave en un salto de línea, así que un mensaje de
  commit que cite `mysql` entre acentos graves se lee como una invocación y bloquea. Se escribe en
  un archivo y se pasa con `git commit -F`. Es el mismo caso que la batería de la guarda, que
  tampoco puede escribirse en una orden.

**Lo que NO se abrió.** La escritura que persiste sigue yendo por la aplicación o por `bin/cli`
(ADR 0025, «Estado de la implementación»).

**Cómo se auditó, por si hay que ampliarla** (LEY 35): ocho pasadas, doce formas de saltársela.
Ninguna la encontró la batería: salieron de **cargar `guardia.py` como módulo y sondearla con
casos**, y de ejecutar contra el cliente real solo lo que no se podía decidir leyendo. La batería
—`probar_guardia.py`, 350 casos— sirve para que no vuelvan. Cada bloqueo lleva al lado su pareja
legítima, porque una guarda que lo bloquea todo también «pasa» la mitad de las pruebas.

## El banco de correos (JEU, 2026-11-05)

- **Comprobación 63**, «todo envío de correo está catalogado»: estática (mira el código, no lo registrado), por varias formas (`new Mailer`,
  PHPMailer, `mail()`, `\mail(`, `mb_send_mail()`, `->Body =`/`.=`, `->msgHTML(`), con 8 canarios; una excepción con motivo en
  `files/dev/mail-senders-exceptions.json` (`MailDemoTask`), que no viaja (H202).
- **`core/mail-catalog`**: permisos, cada muestra sin enlaces vacíos ni marcadores sin sustituir (b1), el real igual que la vista
  previa (c1), la prueba solo con el correo retenido (d8; 409 si no), clave no registrada 404 (d5). Sin probar: un módulo apagado (H202).

## Lo que envía cada formulario contra lo que lee su acción (H423, JMZ, 2026-11-20)

- **Comprobación 70 de `verify-integrity`** (etiqueta de fallo «FORMULARIO:»): estática. Cruza los `name` de cada
  `<form>` de `src/app` (sin suites ni el manual generado) con lo que lee la acción a la que apunta, resuelta por nombre
  de ruta con `get_routes()`, siguiendo hasta dos niveles de llamadas. La lógica vive en
  `src/app/classes/Terminal/FormActionFields.php`; sus límites (los campos que añade el JS, las ramas `if` de la vista,
  las llamadas por variable, los `name` dinámicos) están en su docblock.
- **Excepciones con motivo en `files/dev/form-action-fields.json`**, en secciones `fuera`, `accion-declarada`,
  `enviados-sin-lector` y `leidos-sin-envio`. La clave de un par es «`<vista>#n → <ruta>`», y cada campo lleva su motivo.
  Cae con un campo sin declarar y con una declaración que ya no casa (el count mayor también cae). En la distribución,
  «NO APLICA».
- **Para declarar una excepción**: `bin/cli verify-integrity list-form-fields=yes` vuelca el censo en JSON; se copia la
  clave del par y se añade `{"campo": "motivo corto"}` en la sección que toque.
- **Canarios**: uno interno sintético, y la suite `core/form-action-fields`, con el `edit.php` de Publicaciones de antes
  de H421 (cae por sus dos mitades, `status` enviado y `draft` leído, y solo por ellas).
- **Trampa**: `fuera` admite también un formulario que SÍ se puede cruzar («excluido por declaración»; hoy solo
  `Locations/_form.php`, una plantilla). Debilita la puerta: úsese solo con un motivo que diga por qué el cruce no
  significa nada en ese formulario.

## El cargador en toda cabecera propia (H654 c, JSN, 2026-12-11)

- **Comprobación 88 de `verify-integrity`** (etiqueta de fallo «NOMBRE INTERNO»): ningún nombre interno nuevo en los comentarios
  de `src/` y `bin/` que viajan: el dueño por sus siglas, números de pregunta, de hallazgo o de mensaje, nombres de ronda, fechas
  de trabajo y menciones al registro interno. Los ADR no cuentan. Lo que había está congelado por archivo y categoría en
  `files/dev/internal-names-baseline.json` y solo baja; un archivo nuevo empieza en cero. Listarlo:
  `bin/cli verify-integrity list-internal-names=yes`; rehacer la línea base al bajar: `update-internal-names=yes`. No mira cadenas,
  tampoco los nombres de los casos de las suites, ni el tema, que se genera en su repositorio. En un clon no aplica.
- **Comprobaciones 89 y 90 de `verify-integrity`** (JWD, `6cc315499`): solo AVISAN, nunca suman un fallo. La 89, que
  `files/design/PROJECT.md` es más viejo que la integración (lo que el proyecto entrega al diseñador o el código que declara su
  contrato); la 90, que los dos guiones y la guía de `public-site-project-files` faltan, quedaron viejos o se cambiaron a mano.
  Miran solo un proyecto con `files/design/` y repositorio; en el del framework dicen que no hay nada que mirar. Suite:
  `core/verify-integrity-public-site`.
- **Comprobación 80 de `verify-integrity`** (`9c1e45388`): todo `<html>` de las plantillas de `src/app/view/` (sin
  `mailing/`) y de los `Views/` lleva `loaderHtmlAttributes(`, `htmlPreferenceAttributes(` o
  `SiteRenderer::htmlAttributes`. Por tokens (solo `T_INLINE_HTML` fuera de `<!-- -->`); exención `@sin-cargador
  <motivo>` en la línea o en la anterior. **Viaja al clon** (recorre el disco, sin git ni `files/dev`). Universo medido:
  311 plantillas, 12 con `<html>` propio. Suite `UnitTest-HtmlLoaderAttributes`.
- **Lo que no ve** (revisor de JSN 3.1): un `<html>` dentro de `<script>` o `<textarea>`, los atributos calculados en
  una variable, y acepta `loaderHtmlAttributes(` de cualquier clase. Las vistas compiladas del sitio por marcas
  (`app/cache/public-site/`) quedan fuera del universo: son JSON (ADR 0108), y su `<html>` lo escribe `CompiledView`.

## Restaurar con trap: rutas absolutas (incidente de JND, 2026-11-20)

Una provocación o una medida que cambia un archivo de configuración y lo restaura con `trap` usa **rutas absolutas** en
la copia y en la restauración, y comprueba el sha1 o `git diff --quiet` después. En JND el guion hizo `cd` a un temporal,
el `trap` con ruta relativa no restauró y `public_site` quedó puesto unos minutos en la instalación local.

## Probar un módulo apagado sin sus tablas (H381, JPV, 2026-11-27)

Un módulo apagable se prueba en proceso con `<Módulo>Routes::swapEnabledForTesting(false)` (patrón de
`OrganizationsRoutes`, copiado en `SystemApprovalsRoutes`) y **tapando su tabla** con
`CREATE TEMPORARY TABLE \`<tabla>\` (zz_sin_columnas INT)` en la conexión de la prueba: MySQL resuelve antes la temporal,
así que toda lectura o escritura de esa sesión falla, y la real no se toca. Se quita en `finally`. El ORM escribe el
nombre desde la constante `TABLE` del mapper, así que la reflexión no sirve para apuntarlo a otra tabla.
- Los canarios obligatorios (`UnitTest-SystemApprovalsOff.php` c2-c4): misma `CONNECTION_ID()` en el gestor, el mapper
  y la prueba; con la tapa, leer falla; con el módulo ENCENDIDO, el camino vigilado sí toca la tabla y falla.
- Límite: con PDO persistente bajo FPM, una muerte entre `CREATE` y `DROP` dejaría la tapa en la conexión. Las suites
  corren por terminal, cada una en su proceso: hoy no aplica.
- Lo que depende de una CONSTANTE (`NewsRoutes::ENABLE`) no se puede cambiar en proceso: se vigila estático, por tokens
  (`UnitTest-NewsOffBoot.php`, `PublicationsOffBoot`).

## «Eliminado» en el panel suele ser un borrado lógico (JPU y JPY, 2026-11-27)

Publicaciones y tipos de documento, entre otros, «eliminan» poniendo un estado (`INACTIVE`, `status = 0`): el listado
lo oculta y la fila se queda. Un registro de prueba creado por la aplicación **no está borrado porque el aviso diga
«eliminado» ni porque el listado quede vacío**: se comprueba en la base. Si queda, `gates` lo cuenta como resto y la
ENTERA «parte SUCIA» y no avala una etiqueta. Pasó dos veces el 27 (la publicación 37043 de JPU y el tipo de documento
11220 del censo funcional de JPY), y hubo que borrarlos por una acción temporal con `bin/cli db-backup` antes. Quien
firma un censo funcional enumera lo creado **con su comprobación en la base**.

## Suites y recorridos a la vez (JWH, 2026-12-29; opción, SIN COMPARAR con la serie)

`bin/cli gates lanes=yes` y `bin/recorridos --carriles=<n>`. Sin esas opciones todo corre en serie, y así lo hace `bin/verify`.
**Provisional**: las dos pasadas enteras del mismo commit, en serie y en carriles, no se han comparado (P472).

- **El carril lo deciden los efectos declarados** (`GatesTask::laneFor()`): con base de datos, en un solo carril y en serie (así
  los restos se siguen atribuyendo a quien los dejó); solo `NONE` o `FILES`, dos a la vez; `//@lane alone <motivo>`, al final y
  sin nadie más. `//@shares <nombre>`: dos con el mismo nombre nunca coinciden (hoy, `atlas`). Una marca mal escrita es fallo.
- **Una suite nueva va `alone`** si mira el árbol entero, si mide tiempos, si planta o borra carpetas en `src/app` (borrar una
  que otra recorre lanza `UnexpectedValueException`) o si deja filas sin su aprobación: cada arranque y cada petición inserta
  la que falte (`SystemApprovalManager::init()`, H684).
- **`//@lane base <motivo>`**: para una suite sin base que escribe en el registro de errores o exige que no crezca. Con menos
  de 4 GiB disponibles, `lanes=yes` corre en serie y lo dice.
- **Cortar una suite que toca la base deja sus filas**: con la primera señal, los carriles esperan hasta 90 s; con la segunda,
  cortan y nombran las cortadas. No pruebes una señal con suites que escriben: así quedó un usuario root de prueba.
- **Recorridos**: solo va a otro proceso una pieza con `paralela: true`: sin `preparar()` ni `limpiar()`, sin escribir en el
  servidor y con casos independientes. SOSPECHA abierta: que la pieza de traducciones se cruce con ellos al reponer su copia.

## Provocar un tope (incidente del 2026-12-30)

Comprobar que una prueba cae al quitar un límite de memoria consiste en gastar esa memoria. Una suite con un título de 200.000
separadores y el límite quitado llegó a 12,5 GB más 8,9 de intercambio, y el sistema cerró todos los programas del PO.

- **Con una entrada pequeña**: basta con que el resultado deje de respetar el límite (diez separadores y contar cuatro finales).
- **Con tope por fuera**: `systemd-run --user --scope -p MemoryMax=2G -p MemorySwapMax=0` cubre a los hijos, al navegador y a libxml. El
  `memory_limit` de `bin/cli` (2 GB, `PCSPHP_CLI_MEMORY`) no ve lo que reserva libxml ni llega a un PHP lanzado con `PHP_BINARY`.
- **El tiempo, dentro**: un límite puesto al guion que lanza mata al guion y no a su PHP. `bwrap --die-with-parent` tampoco basta: el
  nieto sobrevive (medido). `RuntimeMaxSec` en ese mismo `systemd-run`, sí.
- **De una en una.** Pico normal de las suites: 0,66 GB (`core/atlas-markdown`, medido sobre 62).

## Una cadena de una suite puede cegar el censo de SCSS (2026-12-30)

`"no-{$x}"` en una prueba se lee como prefijo de clase, y el censo da por usadas todas las que empiezan así (de 323 a 305, en
falso). Se escribe de otra forma.

## Un PHP lanzado aparte no lleva la zona horaria de la aplicación (2026-12-28)

Una prueba que lanza su propio PHP (`proc_open` con `PHP_BINARY`) lo arranca con la zona del `php.ini`, no con la de la
aplicación. Si compara fechas o carpetas del día, falla solo a ciertas horas: `core/inherited-directory` caía de 19:00 a
24:00. Se le pasa `-d date.timezone=` con `date_default_timezone_get()` (`07a145c85`).

## Recorridos reales (ADR 0098; desde la 10.80.3)

`bin/recorridos` (`bin/tools/recorridos/`) recorre pantallas con Chromium como una persona y comprueba lo que se ve. Cómo
se escribe uno: `source-docs/project/docs/piecesphp/new-features/unit-testing.md`, «Recorridos reales». `bin/verify` los
corre en la entera (a la vez que PHPStan; en serie con menos de 3 GiB libres) y, en la parcial, las piezas cuyos
`archivos` cortan lo cambiado (`bin/recorridos --toca`). Lo que muerde:

- **El servidor no se reinicia entre casos**: los frenos por usuario y por IP (`otp_security`, común a todas las vías
  OTP y al inicio de sesión) y la regla del minuto entre códigos pasan de un caso a otro. El ORDEN de los casos es parte
  del diseño (cabecera de `problemas-para-ingresar.js`); el 429 real, el último.
- **Los datos son efímeros**: `bin/cli recorridos-datos` (solo local; no viaja) crea `zz-agente-recorrido-<pieza>-<k>`
  y poda SOLO las filas posteriores a la marca tomada al empezar; la marca se valida contra `AUTO_INCREMENT-1`, no
  contra `MAX(id)` (que baja al borrar). Se niega sin marcas válidas. Varios usuarios (`--usuarios`, 3 por omisión)
  solapan la espera del minuto: con 1, la batería tardaba 358 s; con 3, 224 s.
- **Fallos que no llevan el usuario**: el corredor cuenta los que manda y la poda borra como mucho esos, con su IP y su
  vía; si encuentra más, no borra ninguno.
- **El bloqueo de una cuenta por intentos no se alcanza desde una sola máquina**: `recorridos-datos block=yes` la
  bloquea con `UsersModel::changeStatus()`, como la aplicación; el desbloqueo real pide además los fallos que exige el
  controlador (léelos en `UserProblemsController`, no los copies aquí).
- **El correo se lee de Mailpit filtrando por el destinatario efímero** (la bandeja es compartida).
- **Acciones sin recorrido** (ADR 0098 R2, JRY, `245ff24f5`): la comprobación 79 (`WalkthroughActions.php`) toma el
  universo de los motores de la 70 (formularios) y de `JsRequestFields` (JS de `src/app`), filtrado a lo que no es GET o
  que el mapa ve escribir; la línea base salió con 80 de 87. **No ve** el JS de `src/statics` (19 peticiones, cero URL
  literales: `configurations.js` pide por la URL que manda el servidor) ni los formularios o peticiones sin resolver; dos
  `acciones` declaradas (`api-admin-translations-actions-full`, `users-login-request`) no salen como acción por eso. Lee
  las piezas por texto: la forma `module.exports = { pieza: …, acciones: [...] }` literal (abierto, H630).
- **Controles nativos** (JUM, `363b98d94`): la comprobación 83 (`VerifyIntegrityTask::checkNativeInputs()`) falla con un
  `<input type="date|datetime-local|time|month|week">` en una vista de `src/app/` y con un `type="file"` fuera de una pieza
  (`app/view/panel/built-in/content/`), de un antepasado con `attach-placeholder` o `data-dynamic-attachment`, o de
  `NATIVE_INPUTS_FILE_EXCEPTIONS` (en código, con su motivo). **Viaja a un clon**: recorre el disco, no `files/dev/`.
  Universo: `.php` y `.html` de `src/app/` sin suites, kit ni sitios por marcas. Límite: un `<input>` que PHP imprime desde
  una cadena no se ve. Suite: `core/native-inputs`.
- **Envíos fuera de la barra** (JUP, `fcddf5b46`): la 84 (`checkLooseSubmits()`) falla con un `type="submit"` en
  `classes/**/Views/**` o `view/panel/**` fuera de `form-action-bar`, `form-modal` y `filter-actions`, o un `<button>` sin
  `type` dentro de un `<form>`. Exentos: un atributo `form="…"`, `hidden`, las zonas `pages/`, `layout/`,
  `system-views/`, login, `problems/` y `design-sheet/examples`, y la etiqueta con `<?php //@envio-propio <motivo> ?>` en la línea anterior
  (en la misma línea, falla). Viaja.
  Suite: `core/loose-submits`.
- **Formularios de alta y edición** (JUP, `fcddf5b46`, `ff24cf8da`): la 85 (estática) comprueba que el `Controller:method`
  de cada ruta `-forms-add|-forms-edit` existe y pinta una plantilla que lleva `form-action-bar` o `form-modal` (sin
  contar `layout/`); lo que pinta con plantilla dinámica (Locations, `localRender`) sale «sin resolver». La suite
  `core/forms-respond` las pide de verdad (alta: 200 con `<form` y la barra; edición: el id del listado hermano, y un id
  inexistente 404); sin base HTTP dice NO CORRE. Suite de la 85: `core/form-routes-render`.
- **Clases sin estilo** (JUC, `f79629334`): la comprobación 82 (`VerifyIntegrityTask.php`) cuenta las clases de las vistas
  de `src/app` (`class="…"`, `'class' => …`, `addClass`/`classList.add` del JS propio) que ninguna hoja define
  (el SCSS del repositorio que git no ignora, el CSS del índice —el tema y el propio— y los `<style>` de las vistas) y que no son gancho de JS ni de una
  suite. Trinquete: lo de hoy, congelado en `files/dev/unstyled-classes.json` (66 clases en 108 pares clase-archivo); una
  NUEVA falla; quitar una baja. Regenerar: `bin/cli verify-integrity update-unstyled-classes=yes` (conserva `declared`, para
  las raíces de zona del ADR 0069). Los CSS compilados sin versionar no cuentan: hay huérfanos en disco que darían estilo
  falso. **Límites** (`#4009` H7): los `<style>` de las vistas dan estilo; los ganchos son laxos (un nombre que aparece en
  cualquier cadena de JS); `$var` en SCSS no se resuelve con `!default` ni en un `@each` con el mismo nombre. **En un clon NO
  aplica**: su lista vive en `files/dev/`, que no viaja (`bin/distribution-exclude.txt:5`), y la 82 exige ese archivo y `.git`
  (`VerifyIntegrityTask.php:294`, `Distribution::applies()`): sale «no aplica en la distribución» (leído en el código; sin
  probar en un clon real).
- **`--toca` por el mapa** (`46a5b92bd`, `bin/cli recorridos-alcance`, no viaja): ~1,5 s con un PHP cambiado; si no puede
  calcular el alcance, falla cerrado. No ve vistas ni la `url-declarada` (abierto, H630).
- **Con sesión** (`necesita: ['sesion-admin'|'sesion-general']`, `ctx.entra(tipo)`; desde JRV, `ad298bf38`): el usuario
  efímero lo crea `recorridos-datos` con la contraseña por el entorno, nunca por argumentos; solo hay esos dos tipos.
  Lo que la pieza escribe fuera de los usuarios lo copia `preparar()`, justo antes de su primer caso, y lo repone
  `limpiar()`, justo después del último, siempre. Hasta el 2026-12-29 las dos corrían en los extremos de la corrida
  ENTERA: al pasar esta de 30 minutos, `translations-restore` rechazó su propia copia por vieja y dejó el texto de prueba
  en `current-translations.json`, que está versionado.
- **La sesión se comparte entre casos**: `ctx.entra(tipo)` usa el formulario la primera vez y guarda cookies y
  almacenamiento; los demás casos de ese tipo la reutilizan en su propio contexto. Un caso que la cierra o la invalida
  entra con `{ nueva: true }`, o tumba la de los demás.
- **Trampa abierta**: `translations-restore` repone desde una copia y trata como «nuevo» todo lo que no estaba en ella;
  con una copia vieja o con uso real en paralelo, pisa lo registrado después (abierto, restos de H642). No dejes una
  copia de `pcsphp-recorridos-trad-*` y la restaures horas después.
- **Lo que podría salir de la máquina se simula** (`ctx.simula`): el envío real de «Otro problema» puede ir a osTicket o a
  destinatarios reales. Un censo que lo envíe de verdad deja entradas SIN MARCA en el registro real (pasó en JRU,
  V2: `ERR-20261207-5C951F`, `-4837A1`, `-A03637`); no se podan.
- **Un fallo del instrumento no es un fallo del producto**: las transiciones de Fomantic y las animaciones de jQuery dan
  falsos «MAL» si el caso no espera; un caso nuevo se ve fallar por su motivo antes de darlo por bueno (en JRU, el
  provocado con `--js-de v10.80.1`).
