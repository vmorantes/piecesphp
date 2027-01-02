# Pruebas Unitarias (CLI)

> **Para correr todas las suites de una vez:** `bin/cli gates`. Enumera las acciones declaradas bajo `local-tests/`,
> las corre y **falla si alguna no terminó** (sin su línea de balance, la suite no cuenta como pasada). `only=<trozo>`
> filtra por nombre; `with=external` incluye las que salen a la red o envían correo, que por defecto no corren. Lo de
> abajo explica cómo correr y escribir una suite suelta.
>
> **Solo las del área tocada:** `bin/cli gates changed-since=<commit>` corre las suites sin área, la suite cuyo archivo
> cambió y las que declaran un área tocada desde ese commit; si el cambio cae fuera de una carpeta de módulo
> (`GatesTask::AREA_MODULES`), las corre todas. Una suite declara su área en su cabecera, antes de `CliActions::make`,
> con una línea por carpeta de módulo que prueba:
>
> ```php
> //El libro de tareas programadas y el cerrojo de las tareas sin franja.
> //@areas src/app/classes/PiecesPHP/SystemStatus/
> ```
>
> `bin/cli verify-integrity` comprueba que cada área exista y sea de un módulo de la lista. Sin área, la suite corre
> siempre. `bin/verify --changed-since=<commit>` hace lo mismo con la verificación entera, y lo dice en su última
> línea: esa verificación parcial no sirve para dar algo por terminado.

> **Las pantallas se prueban con recorridos reales**, no solo con suites: ver «Recorridos reales», al final.

PiecesPHP integra un sistema de pruebas unitarias personalizadas que se ejecutan directamente desde la línea de comandos, permitiendo validar componentes del core y clases del negocio de forma rápida y desacoplada del servidor web.

---

## 🚀 Ejecución de Pruebas

Desde la raíz de la aplicación, utiliza el CLI de PiecesPHP:

```bash
bin/cli unit-tests:<componente>
```
*(Nota: `bin/cli` añade `--local` y elige PHP 8.5; ver «Terminal».)*

### El tope de memoria

`bin/cli unit-tests:<componente>` y `bin/cli gates` arrancan PHP con 2 GB como máximo: una prueba que se desboca muere sola, con su mensaje, en vez
de bloquear el equipo. Se cambia para una orden con `PCSPHP_CLI_MEMORY=4G bin/cli unit-tests:<componente>`. No cuenta la memoria que las bibliotecas
reservan por su cuenta (el analizador de HTML, por ejemplo), ni llega a otro PHP que la suite lance por su cuenta: a ese, dale el
suyo con `-d memory_limit=`.

### Suites de Pruebas Core

A continuación, se listan los comandos para ejecutar las suites de pruebas integradas:

| Componente | Comando CLI | Validaciones |
| :--- | :--- | :--- |
| **Helpers de Directorio** | `bin/cli unit-tests:core/helpers-directories` | Rutas, Symlinks, Trust Path, Borrado Seguro. |
| **HttpClient** | `bin/cli unit-tests:core/http-client` | GET/POST, JSON, Timeouts, Header Overrides. |
| **Funciones Globales** | `bin/cli unit-tests:functions/systemOutFormatted` | Formateo de salida en terminal. |
| **Integración Mautic** | `bin/cli tests:mautic-batch-send` | Segmentación y envío masivo vía API. |

---

## `verify-integrity` en un proyecto

`bin/cli verify-integrity` revisa el código del proyecto con las mismas reglas que el del framework. Dos cosas lo adaptan
a un proyecto:

- **Los módulos apagados**: un módulo con `const ENABLE = false` en su clase `*Routes` no cuenta. Si el manual cita
  rutas suyas, sale como «no aplica, módulo apagado», y el mínimo de rutas que espera la comprobación de permisos baja
  con las de los módulos apagados. No hay nada que configurar. Al apagar un módulo, regenera los permisos declarados con
  `bin/cli verify-integrity update-permissions=yes`.
- **La línea base del proyecto**, en `files/clone/verify-integrity.json`. La crea el proyecto, fuera de `src/` (ni se
  despliega ni se sirve). Sirve para dos cosas:
  - **Congelar los fallos de ESTILO de su propio código**: COMENTARIO, COLOR SUELTO, STYLE EN VISTA, ORDEN y DOCBLOCK
    HUÉRFANO. Lo
    escribe `bin/cli verify-integrity update-clone-baseline=yes`. Es un trinquete por regla y por archivo: lo que ya
    estaba no cae, lo nuevo o lo que crece cae, y lo que baja avisa para regenerar. Las reglas de funcionamiento y de
    seguridad (por ejemplo INSTANTÁNEA, RUTA o NÚMERO DE REGISTRO) nunca se congelan: un archivo que lo intente es un
    error.
  - **Declarar sus sobreescrituras de `routeName`, `allowedRoute` o `_allowedRoute`**, cada una con su motivo, en
    `route_overrides`, a mano:

```json
{
    "route_overrides": {
        "MiModulo\\Controllers\\MiController::_allowedRoute": "Borrar: solo quien lo creó."
    }
}
```

    Pasan por el mismo clasificador que las del framework: una sobreescritura declarada que no decide nada sigue cayendo.
    `update-clone-baseline=yes` conserva esta sección.
  - **Declarar sus usos de ofuscación** (`BaseHashEncryption::obfuscate()`/`deobfuscate()`), en `obfuscation`, cada uno
    como `Clase::método` con su motivo. Ofuscar sirve para que un id no se lea en una URL; **no protege un secreto**: para
    guardar un dato que no se debe leer se usa `Sealed` con su propósito registrado, y eso no se declara aquí.

El repositorio del framework no tiene ese archivo, y `verify-integrity` falla si aparece en él.

## `gates` en un proyecto: lo que no aplica a su configuración

`bin/cli gates` corre las suites del framework también en un proyecto. Una suite que comprueba algo que el proyecto ha
apagado o cambiado (la zona pública, la traducción con IA, un segundo idioma, los tipos de usuario de fábrica, el inicio
de fábrica, un módulo) **no se da por fallida: se mide y se dice**. El resumen lleva tres cuentas aparte, y ninguna
cuenta como pasada:

- «N omitidas por un módulo apagado»: la cabecera `//@requires-module <Clase>Routes` y su `ENABLE`;
- «N que no aplican a la configuración de esta instalación»: la cabecera `//@requires-config <condición> […]`, con una
  línea `[NO APLICA A LA CONFIGURACIÓN] <suite> <condición>: <motivo>`;
- «N omisión(es) dentro de suites que pasaron»: casos sueltos que una suite salta con `[OMITIDA] <casos>: <motivo>`.

Las condiciones se miden en el momento (`Terminal\ConfigConditions::unmet()`), nunca se leen de una lista:
si el proyecto vuelve a encender algo, la suite vuelve a correr sola. Son `public-pages`, `public-data`,
`ai:<capacidad>`, `lang:<código>`, `general-organization`, `general-profile`, `type:<n>`, `creatable:<n>`,
`factory-home:<n>`, `factory-label:<n>` y `constant:<NOMBRE>`. Una condición mal escrita es un fallo («[SIN
DECLARAR]»).

En una suite propia, la regla es la misma: **una omisión solo cubre lo que depende de la condición**, y lo demás se
sigue probando.

**En un proyecto clonado** (desde la `10.86.2`), las suites del framework no suponen la configuración de fábrica: las que
crean usuarios de un tipo de fábrica lo declaran (`//@requires-config type:2`) y se omiten si el proyecto lo retira; las
que leen la política de claves, los destinatarios o el contacto leen los del proyecto; y lo que solo existe en el
repositorio del framework (sus etiquetas de git, guiones que no viajan, datos de su base de desarrollo) sale como «NO
APLICA EN LA DISTRIBUCIÓN» u omitido con su motivo, con `Distribution::isDistribution()` (la marca
`.piecesphp-distribution`). Si una suite del framework cae en tu clon por una decisión legítima de tu proyecto, es un
fallo del framework: repórtalo.

```php
//@requires-config public-pages
//(la suite entera solo tiene sentido si el proyecto sirve sus páginas públicas)

$motivo = \Terminal\ConfigConditions::unmet('lang:en');
if ($motivo !== null) {
    echo "[OMITIDA] t4-t10: {$motivo}\n";   // solo los casos que necesitan el inglés
} else {
    // … los casos en inglés
}
```

**Lo que sigue en rojo a propósito**: una suite que no puede escribir en una carpeta de `app/config/writable-dirs.txt`.
Es una instalación mal montada, y el mensaje dice qué hacer (correr las suites con el usuario del servidor web, o dejar
esas carpetas escribibles por los dos con el guion de permisos, `permissions-and-property.sh`), con la orden que vale en esa instalación.

## 🛠️ Creación de Nuevas Suite de Pruebas

Las pruebas unitarias se definen como **Acciones CLI** y se encuentran típicamente en `src/app/core/system-controllers/local-tests/`.

Esa carpeta solo se carga al usar la terminal (`bin/cli`) o en una instalación local: en una petición web de producción
no se incluye ningún archivo de ella. Por eso una suite no puede definir nada que el sitio necesite al servir una página;
lo que haga falta fuera de las pruebas va en su módulo.

### Estructura de un Test Sugerida:

```php
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:mi-componente', function ($args) {

    echoTerminal('[TEST] Iniciando MiComponente...');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name) use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   [PASÓ] {$name}");
        } else {
            $failed++;
            echoTerminal("   [FALLÓ] {$name}");
        }
        return $condition;
    };

    // Caso de prueba
    $result = MiComponente::ejecutar();
    $check($result === true, 'Validación esperada');

    // La línea de balance es OBLIGATORIA y va al final, por todos los caminos de salida
    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? " BALANCE FINAL: {$passed}/{$total} PASADAS "
        : " BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS ");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Suite MiComponente')
    ->setEffects([CliActions::EFFECT_NONE])
    ->register();
```

`bin/cli gates lanes=yes` corre a la vez las suites que no se estorban. Es provisional: por omisión todas corren en serie. El
reparto sale de los efectos que declara cada una; si la tuya no puede coincidir con ninguna otra, dilo en su cabecera, antes de
`CliActions::make`:

```php
//@lane alone mide tiempos de respuesta
```

Dos cosas que `bin/cli gates` exige y que la plantilla de antes no cumplía:

- **Una línea de balance**: `BALANCE FINAL: <pasadas>/<total> PASADAS` (la de la plantilla) o
  `Total: <n> | Pasaron: <n> | Fallaron: <n>`. Con la primera, `gates` calcula los fallos como total menos pasadas;
  con la segunda, lee el número de `Fallaron`. Es la prueba de que
  la suite llegó al final: sin ninguna de las dos, `gates` la cuenta como no terminada y por tanto fallada, aunque todos
  sus casos hayan pasado. Si la suite tiene varias salidas tempranas (por ejemplo, sin conexión a la base), todas deben pasar por
  el mismo cierre que imprime el balance.
- **`setEffects([...])`**: declara qué toca la suite fuera de sí misma (`EFFECT_NONE`, `EFFECT_DATABASE`,
  `EFFECT_FILES`, `EFFECT_NETWORK`, `EFFECT_EMAIL`). Sin él `gates` la marca «SIN DECLARAR» y las que salen a la red o
  envían correo (`EFFECT_NETWORK`, `EFFECT_EMAIL`) solo corren con `with=external`.

Un ejemplo completo y real, con limpieza de sus datos de prueba, es
`src/app/core/system-controllers/local-tests/UnitTest-QueueAbandoned.php`.

### Configuración de Mautic
Para las pruebas de integración con Mautic, debes configurar tus credenciales en `secure-keys/mautic` con este formato:
`[API_URL]::[CLIENT_ID]::[CLIENT_SECRET]::[EMAIL_FROM]`

---

## Recorridos reales

Una suite que llama al servidor con un cuerpo escrito por ella misma no ve si la pantalla manda otra cosa. Un
**recorrido real** abre la pantalla en un navegador, rellena y pulsa como lo haría una persona, y comprueba **lo que se
ve**: el aviso, el paso siguiente, el dato guardado. Recorre también los errores: un código malo, demasiados intentos
(429), una petición rechazada (400) y el servidor sin respuesta.

### Correrlos

```bash
bin/recorridos                           # todas las piezas
bin/recorridos --pieza problemas-para-ingresar
bin/recorridos --lista                   # piezas, sus archivos y sus casos, sin abrir el navegador
bin/recorridos --base https://mi-sitio.local/src/   # otra instalación local
```

Con `--carriles=2` o `3`, los casos de las piezas que declaran `paralela: true` en su `module.exports` se reparten entre varios
navegadores. Es provisional: por omisión todo corre en fila. Una pieza solo puede declararse paralela si sus casos no dependen
unos de otros, no escriben en el servidor y no tiene `preparar()` ni `limpiar()`.

Necesita Chromium (`--ejecutable` si no está en `/usr/bin/chromium`), una instalación **local** servida y, para los
casos que leen un correo, Mailpit (ver «Correo»). Cada línea de salida es `bien …`, `MAL …` u `omitido …` con su
motivo. Tras cada caso sale lo que tardó (`tiempo <pieza> · <caso> · S s`) y, al final, el total de cada pieza, de la más
lenta a la más rápida; no cuenta la espera obligada entre dos códigos. La última línea es siempre
`recorridos ejecutada: N casos, M mal, en S s`. Sale con 0 si todo está bien, con 1 si
algo salió MAL y con 2 si no pudo correr.

`bin/verify` los corre: **todos** en la verificación entera (a la vez que PHPStan, o en serie si hay poca memoria
libre) y, en la parcial (`--changed-since`), solo las piezas que declaran algún archivo tocado.

### Escribir uno

Un recorrido es un módulo de `bin/tools/recorridos/` que exporta su pieza, los archivos que la forman y sus casos:

```js
'use strict'

const archivos = [
    'src/app/classes/MiModulo/Statics/js/mi-pantalla.js',
    'src/app/classes/MiModulo/Controllers/MiController.php',
]

const casos = []
const caso = (nombre, correr, extra = {}) => casos.push({ nombre, correr, ...extra })

caso('el formulario vacío no se envía', async (ctx) => {
    await ctx.abre('mi-modulo/forms/add/')
    await ctx.pagina.click('form [type=submit]')
    const enviado = await ctx.pagina.evaluate(() => document.querySelector('.ui.form').classList.contains('error'))
    ctx.anota(enviado, 'el formulario marca sus campos obligatorios')
})

caso('el servidor caído enseña un aviso', async (ctx) => {
    ctx.simula('mi-modulo/action/add/', { estado: 500, cuerpo: '' }) // la respuesta la da el navegador
    await ctx.abre('mi-modulo/forms/add/')
    // … rellenar y enviar …
    ctx.anota(true /* lo que mida tu caso */, 'sale «ERROR DESCONOCIDO»')
})

module.exports = { pieza: 'mi-pantalla', archivos, acciones: ['mi-modulo-actions-add'], casos }
```

- **`archivos`** dice qué cambios hacen correr la pieza en la verificación parcial. Además, la parcial la elige si un
  archivo cambiado alcanza alguna de sus `acciones` por el mapa del código (`bin/recorridos --toca` dice por qué eligió
  cada pieza).
- **`acciones`** lista los nombres de las rutas que la pieza recorre de verdad (las que piden sus casos). Con ellas,
  `bin/cli verify-integrity` (la comprobación 79) cuenta las acciones de las pantallas que no tienen recorrido, contra
  `files/dev/walkthrough-missing-actions.json`: una acción nueva sin recorrido, o una ruta declarada que no existe, la
  hacen caer. `bin/cli verify-integrity list-walkthrough-actions=yes` las lista con su origen; cuando un recorrido nuevo
  cubre acciones de la lista, `update-walkthrough-actions=yes` la regenera (la cifra solo baja).
- **`ctx`** da la página del navegador (`ctx.pagina`), `ctx.abre(ruta)`, `ctx.anota(bien, texto)` y las reglas que
  cambian lo que el navegador recibe sin tocar el servidor: `ctx.simula(ruta, { estado, json | cuerpo })`, `ctx.aborta`, `ctx.altera` (un cuerpo
  alterado, para el 400), `ctx.retiene` y `ctx.cuenta`. El modelo completo, con todos los casos de la recuperación de
  la contraseña, está en `bin/tools/recorridos/problemas-para-ingresar.js`; su cabecera explica por qué el orden de
  los casos importa cuando el servidor tiene frenos.
- **`necesita`**: `'servidor'` si alguna petición del caso llega de verdad al servidor (con `--sin-servidor` esos casos
  salen «omitido»), `'usuario'` si necesita un usuario efímero y `'bloqueo'` si además lo necesita bloqueado.
- **Un caso con sesión** declara `necesita: ['sesion-admin']` (un administrador general efímero) o `['sesion-general']`
  (un usuario general) y entra con `await ctx.entra('admin')`: el corredor rellena el formulario de acceso como una
  persona y falla con su motivo si no consigue entrar. Los casos siguientes del mismo tipo reutilizan esa sesión, cada uno
  en su propio navegador limpio. Si tu caso cierra la sesión o la invalida, pide una propia:
  `await ctx.entra('admin', { nueva: true })`. Un caso sin `ctx.entra` es un visitante.
- **`preparar()` y `limpiar()`**: un módulo puede exportarlos junto a `casos`. `preparar()` corre justo antes del primer caso de la
  pieza y devuelve las líneas que quiere enseñar; `limpiar()` corre justo después del último, **siempre**, también si un caso falló, y antes de
  la poda de los usuarios efímeros. Sirve para lo que la pieza escribe fuera de los usuarios: la pieza «traducciones
  dinámicas» (`bin/tools/recorridos/traducciones-dinamicas.js`) copia las traducciones dinámicas al empezar con
  `bin/cli recorridos-datos translations-save=yes file=<copia>` y las repone al terminar con `translations-restore`,
  que comprueba la huella contra la copia (`translations-check` solo compara).
- **Los datos son efímeros.** Un caso que necesita un usuario (`necesita: ['usuario']`) recibe uno que el corredor
  crea al empezar y borra al terminar con `bin/cli recorridos-datos`: solo en una instalación local, solo usuarios
  `zz-agente-recorrido-…`, y solo las filas posteriores a la marca que tomó al empezar. Esa acción no viaja en la
  distribución.

Cada fila que un censo funcional comprueba a mano se queda como caso de su recorrido: el censo deja de ser de un solo
uso.
