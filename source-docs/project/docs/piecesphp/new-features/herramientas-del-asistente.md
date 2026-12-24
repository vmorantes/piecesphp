# Ofrecer herramientas al asistente

El panel tiene un **servidor [MCP](https://modelcontextprotocol.io/)**: una lista de **herramientas** que un asistente de
IA puede usar, y nada más. Cada herramienta responde **solo lo que el usuario que pregunta podría ver en el panel**,
porque exige el permiso de una ruta, el mismo que ya decide si ve una pantalla. Un módulo ofrece las suyas desde su
`Routes`, igual que registra sus tarjetas del inicio.

!!! warning "Provisional"

    Hoy existen el registro, el servidor, cinco herramientas de lectura (dos del panel, dos de Publicaciones y una de Documentos), el
    asistente por dentro (abajo, «El asistente»), apagado por omisión, y su ventana en el panel (abajo, «La ventana»).
    Las herramientas que **escriben** son puertas a la acción que ya existe, y el asistente no ejecuta ninguna sin el
    «sí» de la persona (abajo, «Las que escriben»). Hay cuatro: crear un borrador, editar y eliminar una publicación, y
    crear un documento. Los programas de fuera tienen su entrada: consultan y, con las herramientas que su clave
    lleva, editan y eliminan publicaciones; las claves se crean y se revocan en sus pantallas (abajo, «Los programas de fuera»).

## Cómo funciona

- **La ruta**: `POST admin/mcp/` (nombre `mcp-panel-server`), con la sesión del panel. Habla JSON-RPC 2.0 (MCP
  `2025-06-18`, y acepta `2025-03-26` y `2024-11-05`): `initialize`, `ping`, `tools/list` y `tools/call`.
- **`tools/list`** devuelve solo las herramientas cuya ruta de permiso concede el tipo del usuario de la sesión.
- **`tools/call`** vuelve a comprobar el permiso. Una herramienta que el usuario no puede usar responde igual que una que
  no existe, así que no se sabe qué hay.
- **Los argumentos** se comprueban contra el esquema de la herramienta antes de llamarla. Si no cumplen, el error dice
  qué argumento falla y tu función no se ejecuta.
- **Si tu función lanza una excepción**, la respuesta es un error genérico (`isError: true`) y la excepción va al
  registro de errores como cualquier otra: nunca llega al asistente.
- **Solo acepta** `Content-Type: application/json`, peticiones del mismo origen y mensajes de hasta 64 KiB (más, `413`).
- **Cada herramienta anuncia su efecto** en `tools/list`: `annotations.readOnlyHint` es `true` en las de lectura y
  `false` en las que escriben, y las destructivas llevan además `destructiveHint: true`. **Una herramienta de lectura no
  puede cambiar nada** (ni marcar como leído, ni guardar): el asistente decide a qué llamar guiado por texto que puede
  salir de la base.
- **Cada herramienta dice para quién es**: hoy, el asistente del panel (`McpTool::AUDIENCE_ASSISTANT`, por omisión) o
  los programas de fuera (`AUDIENCE_EXTERNAL`, para cuando exista su servidor). El panel lista y ejecuta solo las
  suyas.

## Registrar una herramienta

En el `Routes` de tu módulo, dentro de su `ENABLE`:

```php
use PiecesPHP\Core\Mcp\McpTool;
use PiecesPHP\Core\Mcp\McpToolRegistry;
use PiecesPHP\UserSystem\UserDataPackage;

if (McpToolRegistry::get('mymodule_pending') === null) {
    McpToolRegistry::register(new McpTool(
        'mymodule_pending',
        __(MyModuleLang::LANG_GROUP, 'Mis pendientes del módulo'),
        __(MyModuleLang::LANG_GROUP, 'Devuelve los pendientes del usuario que pregunta en este módulo, del más nuevo al más viejo. Úsala cuando pregunte qué tiene por hacer aquí. Solo ve los suyos.'),
        [
            'type' => 'object',
            'properties' => [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10, 'description' => __(MyModuleLang::LANG_GROUP, 'Cuántos como mucho; por omisión, 10.')],
            ],
            'additionalProperties' => false,
        ],
        'mymodule-list', // la ruta cuyo permiso exige: la de la pantalla donde hoy se ve lo mismo
        fn(UserDataPackage $user, array $arguments): array => MyModuleMapper::pendingOf((int) $user->id, (int) ($arguments['limit'] ?? 10))
    ));
}
```

`mymodule_pending`, `MyModuleLang`, `mymodule-list` y `MyModuleMapper::pendingOf()` son de ejemplo: pon los de tu módulo.
Las dos herramientas que trae el framework sirven de modelo: `McpRoutes::panelFindTool()`
(`src/app/classes/PiecesPHP/Mcp/McpRoutes.php`) y `NotificationsRoutes::notificationsMineTool()`
(`src/app/classes/PiecesPHP/Notifications/NotificationsRoutes.php`).

Las piezas de `new McpTool(...)`, en orden:

| Pieza | Qué es |
| :-- | :-- |
| clave | El nombre de la herramienta en MCP: minúsculas, cifras y `_`, empezando por letra, hasta 64 caracteres. Que empiece por tu módulo |
| título y descripción | Traducibles. La descripción la lee el modelo para decidir cuándo usarla: di qué hace, qué devuelve y que solo ve lo del usuario |
| esquema | Los argumentos, en el subconjunto de JSON Schema de abajo |
| ruta de permiso | El nombre de una ruta registrada. La herramienta la ve quien tiene ese permiso, ni más ni menos. **Solo se comprueba el rol**: lo que el controlador de esa ruta compruebe además (una pestaña solo para root, la organización del usuario…) tu función tiene que comprobarlo también |
| función | `fn(UserDataPackage $user, array $arguments): array`. Filtra SIEMPRE por `$user`, nunca por un identificador que llegue en los argumentos |
| efecto (opcional) | `McpTool::EFFECT_READ` (por omisión), `EFFECT_WRITE` o `EFFECT_DESTRUCTIVE` (borra o sustituye) |
| públicos (opcional) | Una lista: `[McpTool::AUDIENCE_ASSISTANT]` por omisión; `AUDIENCE_EXTERNAL` para los programas de fuera. Vacía o con un valor desconocido, se rechaza al construir |

**El esquema admite**, en la raíz, `type: object`, `properties`, `required`, `additionalProperties` y `description`; y en
cada propiedad, `type` (`string`, `integer` o `boolean`), `enum`, `minimum`, `maximum`, `minLength`, `maxLength`,
`description` y `default`. Un esquema con algo más se rechaza al registrar, con el motivo. **`default` solo informa al
modelo**: el servidor no rellena nada, así que tu función pone el valor por omisión (`$arguments['limit'] ?? 10`).

**Un ejemplo real, para copiar**: `src/app/classes/Publications/PublicationsMcp.php`, junto a `PublicationsRoutes.php`, que lo llama con una línea (`PublicationsMcp::register()`) dentro de su `ENABLE`: es la forma de cada módulo, `[Módulo]Mcp.php` junto a su `[Módulo]Routes.php`. `publications_search` y
`publications_get` devuelven solo lo que el listado de Publicaciones le enseñaría a ese usuario, porque usan el mismo
criterio que el listado (`PublicationsController::listWhereString()` y `listHavingItems()`), no una copia. Si tu módulo
ya tiene un listado, haz lo mismo: saca su criterio a un método y que lo usen los dos.

## Las que escriben

**Una herramienta que escribe es una puerta a una acción que ya existe**: la ruta POST del módulo que hoy guarda desde
el panel (el botón «Guardar»). Se declara con `McpTool::forRoute()`, y su permiso **es** esa ruta: quien no puede
guardar en el panel tampoco puede por el asistente. Al confirmarla la persona, se ejecuta esa misma acción, con sus
validaciones, sus mensajes y su guardado: no se escribe una segunda forma de hacer lo mismo.

```php
use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Mcp\McpTool;

McpToolRegistry::register(McpTool::forRoute(
    'mymodule_create_item',
    __(MyModuleLang::LANG_GROUP, 'Crear un elemento'),
    __(MyModuleLang::LANG_GROUP, 'Crea un elemento en borrador con el título y el texto que diga la persona.'),
    [
        'type' => 'object',
        'properties' => [
            'title' => ['type' => 'string', 'maxLength' => 255, 'description' => __(MyModuleLang::LANG_GROUP, 'El título.')],
        ],
        'required' => ['title'],
        'additionalProperties' => false,
    ],
    'mymodule-actions-add',               // la ruta de la acción: también es el permiso
    McpTool::EFFECT_WRITE,                // o EFFECT_DESTRUCTIVE si borra o sustituye
    [McpTool::AUDIENCE_ASSISTANT],
    null,                                 // adaptador opcional: de los argumentos al cuerpo que espera la acción
    [],                                   // argumentos que no van al registro sin ser secretos
    [McpTool::fileField('mainImage', __(MyModuleLang::LANG_GROUP, 'Imagen principal'), true, [FileValidator::TYPE_JPG, FileValidator::TYPE_PNG], 2)],
    []                                    // argumentos de texto que la tarjeta enseña en varias líneas (p. ej. ['content'])
));
```

- **La ruta tiene que ser POST y pedir sesión.** Algunas no pueden ser puerta nunca, aunque cumplan: las de suplantar,
  sesiones, segundo factor, cuentas y contraseñas, integraciones y claves, código del sitio, mantenimiento, respaldos,
  aprobaciones, el correo de prueba con destino libre y el propio MCP. `forRoute` lanza con una de ellas.
- **`EFFECT_WRITE` solo vale para un alta, marcar o enviar**: la ruta tiene que llevar un segmento `add`, `create`,
  `mark` o `send` (`McpTool::WRITE_ROUTE_SEGMENT_PATTERN`). Cualquier otra (guardar, editar, borrar) cambia lo que ya
  existe y se declara `EFFECT_DESTRUCTIVE`: su «Sí» pide una segunda pulsación. `forRoute` lanza si no.
- **Varias líneas, solo donde se declaran**: el último argumento de `forRoute` nombra los argumentos de texto que la
  tarjeta enseña con sus saltos (hasta 8 líneas, y «Ver todo»). Los demás se ven en una línea, como los guarda la
  acción. No va en el esquema, que viaja tal cual al modelo.
- **Una puerta no recibe secretos**: una propiedad del esquema con nombre de contraseña, token, clave o código de
  verificación se rechaza al declararla.
- **Los archivos los da la persona**, en la tarjeta: `McpTool::fileField(nombre, etiqueta, obligatorio, tipos de
  FileValidator, megabytes)` declara cada uno, con los mismos tipos y tamaño que acepta la acción. Llegan a la acción
  como una subida normal.
- **La acción recibe el cuerpo como un formulario**: lo que devuelve el adaptador llega en `$_POST`, `$_REQUEST` y el
  cuerpo de la petición, y todo como texto, igual que desde el navegador. Un número llega como texto (`5` → `'5'`),
  `true` como `'1'`, `false` como `'0'` y `null` como cadena vacía; las listas, elemento a elemento. Un objeto no se
  puede enviar así: la puerta falla sin ejecutar. Si tu acción compara con `=== true`, haz que tu adaptador mande lo que
  manda el formulario (por ejemplo, `'yes'`).
- **Los marcadores de la ruta** (`{id}`) salen del cuerpo y tienen que cumplir la expresión de la ruta: si falta, la
  respuesta es «Falta el argumento «id».»; si no la cumple, «Argumento no admitido» y no se ejecuta nada.

**Un resumen propio y una comprobación propia.** El resumen genérico de la tarjeta enseña los argumentos uno a uno. Si
tu herramienta necesita decir otra cosa (de qué registro se trata, qué cambia y qué no), o comprobar algo que el esquema
no expresa («al menos uno de estos tres»), declara un método público y estático de tu clase:

```php
return McpTool::forRoute(/* … como arriba … */)
    ->withSummarizer([self::class, 'editSummary'])   // fn(array $arguments, UserDataPackage $user): array
    ->withArgumentCheck([self::class, 'editCheck']); // fn(array $arguments, UserDataPackage $user): ?string
```

- **`withSummarizer`** devuelve las líneas de la tarjeta, en texto plano, y **sustituyen** al resumen genérico. El
  asistente las pinta como texto, recorta las largas con «Ver todo» y avisa si llevan un enlace.
  **Enseña entero lo que va a cambiar**: lo que no salga en la tarjeta, la persona lo confirma sin verlo. Por eso el
  resumen de `publications_edit` lleva el contenido nuevo completo, no solo su principio.
- **`withArgumentCheck`** devuelve `null` si los argumentos valen o el motivo, ya traducido con `__()`. Con un motivo no
  hay tarjeta ni testigo: el motivo vuelve al modelo para que corrija.
- **Los dos solo leen**: se llaman al pedir la confirmación, antes del «sí». Nada los obliga a solo leer: es tu
  responsabilidad no escribir desde ellos. Si el resumen propio lanza, la tarjeta usa el genérico.

Al pedirla el modelo:

1. El asistente responde con una **acción pendiente**: un resumen que escribe el servidor con los argumentos, más un
   testigo de **un solo uso**, atado al usuario, a la herramienta y a esos argumentos, que caduca a los 5 minutos.
2. La ventana enseña la tarjeta «Esto va a hacer: …» con **Sí, hazlo** y **No**, y un selector por archivo. Todo se
   pinta como texto. Lo que borra o sustituye se marca distinto y su «Sí» pide una segunda pulsación.
3. Con «sí», `POST admin/assistant/confirm/` (ruta `mcp-assistant-confirm`, la misma defensa de origen; admite los
   archivos declarados) comprueba el testigo, vuelve a comprobar el permiso y ejecuta la acción. Con un testigo
   reusado, caducado, de otro usuario o con otros argumentos, rechaza sin ejecutar. Por `tools/call` directo, una
   herramienta que escribe tampoco se ejecuta.
4. La respuesta dice si se hizo, si no se hizo (con el mensaje de la acción, o «No se hizo» si el servidor no aceptó
   la petición antes de ejecutar nada) o, si la acción no respondió como se espera, **«No sé si se hizo: revísalo
   antes de repetir»**.
5. Cada ejecución queda en el registro de eventos: quién, desde dónde, qué herramienta, qué ruta, los argumentos sin
   datos sensibles y el resultado.

**El ejemplo real**: `publications_create_draft`, en `src/app/classes/Publications/PublicationsMcp.php`. Crea un borrador
de publicación por la misma acción del botón «Guardar» (`publications-admin-actions-add`):

- La persona dice el título, el texto (en párrafos separados por una línea en blanco) y, si quiere, la categoría. El
  adaptador convierte el texto en HTML escapado, como lo haría el editor, y pone lo que el formulario de alta pone por
  omisión: el idioma del sitio, la fecha de hoy y «borrador».
- **El autor es siempre quien lo pide**: el asistente no puede elegir otro. Por eso solo la usan las personas que
  pueden ser autoras de una publicación (comunicaciones e institucional); a las demás, la acción les responde su
  mensaje de siempre.
- Las imágenes principal y miniatura son obligatorias y la de SEO, opcional: JPG, PNG o WebP de hasta 5 MB, elegidas
  por la persona en la tarjeta.

**Editar y eliminar una publicación** (`publications_edit` y `publications_delete`, en el mismo archivo), por las acciones
de editar y eliminar del panel (`publications-admin-actions-edit` y `publications-admin-actions-delete`). Las dos son
destructivas: su «Sí» pide la segunda pulsación.

- **Editar cambia solo el título, el contenido o la descripción para buscadores**, en un idioma (sin él, el base), y hay
  que proponer al menos uno de los tres. El adaptador manda a la acción lo que la publicación ya tiene en todo lo demás
  (autor, categoría, fechas, destacada, anexos; las imágenes las conserva la acción), como lo haría el formulario.
- **El estado no cambia nunca por esta vía**: una en borrador sigue en borrador, una publicada sigue publicada y una
  programada sigue programada; el autor tampoco cambia. La tarjeta lo dice con el mismo nombre que el listado del panel,
  que llama «Programado» tanto a la que aún no empieza como a la que ya terminó.
- **El contenido nuevo sustituye entero al actual**, y la tarjeta lo enseña entero.
- **Eliminar es el mismo borrado del panel**: la publicación pasa a inactiva y sus archivos dejan de servirse al
  público.
- Solo valen para las publicaciones que el usuario puede editar o eliminar en el panel. Si no puede, o no existe, la
  tarjeta dice que confirmar no cambiará nada y no enseña su título.

**Crear un documento** (`documents_create`, en `src/app/classes/Documents/DocumentsMcp.php`, que `DocumentsRoutes` llama
con `DocumentsMcp::register()`), por la acción del alta (`documents-admin-actions-add`). La persona dice el nombre, el
tipo y, si quiere, una descripción; en la tarjeta da el archivo, obligatorio, y una imagen opcional, con los tipos que
acepta la acción del alta. El tipo es su id, y el asistente lo saca de `documents_types`, que
devuelve los tipos que el usuario ve en el listado de tipos del panel, con el mismo criterio
(`DocumentTypesController::listWhereString()`). Se
crea en el idioma por omisión del sitio, porque es lo que hace la acción del alta.

Un clon quita o sustituye una herramienta como las tarjetas: `McpToolRegistry::remove('notifications_mine')` o
`McpToolRegistry::replace(new McpTool('notifications_mine', …))`, desde su configuración.

## Los programas de fuera

Los programas de tus clientes (por ejemplo, una herramienta de análisis de datos) hablan MCP con la plataforma por otra
entrada, `POST mcp/` (ruta `mcp-external-server`), con una **clave de API** en `Authorization: Bearer`. Está en la API
documentada, «MCP para programas», con todas sus respuestas.

- **La clave tiene un dueño y nunca puede más que él.** Una herramienta se lista y se ejecuta solo si cumple todo: está
  declarada para programas (`McpTool::AUDIENCE_EXTERNAL`), está en la lista de herramientas de la clave, la política de
  claves la permite al tipo del dueño y el dueño tiene el permiso de su ruta. Un encargado de organización usa los
  permisos de su tipo, sin los que suma por ser encargado. Las demás responden como desconocidas.
- **Escribir es un permiso expreso de la clave** (P469). Una herramienta que escribe, en la lista de la clave, se ejecuta
  sin tarjeta de confirmación, por la misma acción del panel (`McpRouteDispatcher`, capa `external`): vuelve a mirar el
  permiso del dueño y el modo mantenimiento, y anota en el registro de eventos la herramienta, la ruta, el resultado y
  el número de la clave. Crear, editar, publicar y eliminar son herramientas distintas, así que se conceden por separado.
- **Con archivos, un ticket (ADR 0102).** Una puerta que pide archivos (`fileFields`), llamada por un programa, no se
  ejecuta: responde `{status: "awaiting_files", ticketId, uploadUrl, uploadPage, fields, expiresAt}`. El programa sube
  los archivos a `POST mcp/upload/` con el secreto del ticket en el campo `ticket` (`curl -F ticket=… -F mainImage=@…`),
  o se lo pasa a una persona como `uploadPage`, una página que sube desde su navegador sin sesión. En ese momento se
  ejecuta la misma acción del panel, con subidas reales de esa petición. Los archivos se comprueban antes de gastar el
  ticket; el ticket es de un solo uso, caduca (30 minutos por omisión), muere al revocar la clave, y el enlace es una
  credencial al portador. El tope de tamaño y la caducidad, por proyecto, en la política (`maxUploadMegabytes`,
  `ticketTtlMinutes`); el techo real son los límites de PHP y del servidor web. `mcp_upload_status` dice el estado de
  los tickets de esa clave.
- **Las instrucciones.** `initialize` devuelve `instructions`: un texto de la plataforma y uno por módulo, solo de las
  herramientas que esa clave ve. Un módulo registra el suyo con
  `McpToolRegistry::registerInstructions($id, $audiencia, fn(): string => …, [claves de sus herramientas])`. Que diga el
  orden de uso (por ejemplo: categorías → crear → subir → publicar) y sus límites. Como mucho 4.000 caracteres entre
  todos.
- **La clave se crea con su dueño y su caducidad.** `McpApiKeys::issue($owner, $label, $tools, $expiresAt)`: la fecha es
  obligatoria y futura, sin tope (la elige quien la crea). Quien la crea es el dueño, con su sesión abierta y sin
  suplantar; sin sesión, solo desde la terminal. Si la sesión se cierra mientras se crea, la clave no queda y la
  llamada lanza (dentro de una transacción abierta también lanza, sin escribir).
- **La política de claves** (`McpApiKeysPolicy`, opción `mcp_api_keys_policy`): un JSON
  `{"creators": [tipos], "grantable": {"<tipo>": ["herramienta", …]}}`. Sin guardar, solo root
  crea, y cada tipo puede llevar lo que sus permisos le den. Guardada (cualquier valor, también `{}`), vale solo lo que dice: sin
  `creators` nadie crea, un tipo sin lista o con la lista vacía no concede nada, y lo que no vale no concede nada
  (queda en el registro de errores). Guardar solo `{"creators": [0]}` deja sin herramientas a todas las claves. `grantable` se mira al
  crear y en cada llamada: quitar una herramienta apaga lo ya emitido sin revocarlo. `creators` solo se mira al crear: una clave
  ya emitida sigue valiendo aunque su dueño ya no pueda crear otras.
  **Ojo con la de fábrica**: solo crea root, y las noticias solo las firman Comunicaciones e Institucional, así que, sin
  configurarla, ninguna clave crea noticias. La pantalla de claves lo avisa.
- **La política la decide root.** Quién la guarda lo dice la ruta: `McpApiKeysAdminController::POLICY_ALLOWED`, de fábrica solo
  root. Un proyecto que quiera que también la decida otro tipo lo añade ahí, en código. Los demás que entran en la pantalla la
  ven de solo lectura.
- **La clave se guarda como resumen** y solo se ve al crearla. Deja de valer al revocarla, al caducar, si el dueño deja
  de poder usar el panel (inactivo, pendiente o rechazado, o su organización no lo permite), si cambia su contraseña o
  si se cierran sus otras sesiones o todas (desde Mi espacio o por un administrador), o todas las de la instalación;
  la revocación corre aunque el módulo esté apagado. No la apaga el bloqueo por intentos de contraseña si el usuario
  estaba activo (igual que no le cierra sus sesiones): para cortarla, revócala o cierra todas sus sesiones.
- **Se rechaza** sin llegar a las herramientas: otro método que no sea POST (`OPTIONS` lo responde la configuración
  de CORS de la instalación), parámetros en la dirección, la sesión del
  panel presente, la cabecera `Origin` (es para programas, no para navegadores) y una versión del protocolo no
  admitida. Una clave que no vale da siempre el mismo 401. Tras 20 claves malas en una hora desde una dirección, las
  claves malas siguientes desde ella dan 429; una buena se sigue sirviendo. Si la instalación está detrás de un
  proxy, declara sus direcciones en «Proxies de confianza» (Configuración › Sistema › Seguridad): si no, todas las
  peticiones parecen venir de la misma dirección.
- **Un tope por clave**: 60 peticiones por minuto y 5.000 por día (cuentan todas las que se sirven, también
  `initialize`, `ping` y las notificaciones). Pasado un tope, 429 `QUOTA_EXCEEDED` con `Retry-After` hasta el siguiente
  minuto o hasta la medianoche (hora del servidor), sin ejecutar nada; las rechazadas no cuentan. El tope es por clave,
  no por dueño.
- **No depende del sitio público**: funciona aunque la instalación sea solo panel. En modo mantenimiento responde como
  a un visitante.
- **Ofrecer una herramienta a los programas**: añade `McpTool::AUDIENCE_EXTERNAL` a sus públicos. **La regla** (P529, el
  dueño de la clave puede no usar nunca el panel): lo que un módulo ofrece al asistente lo ofrece también a los
  programas, salvo un motivo escrito en su `[Módulo]Mcp.php`. De fábrica: Publicaciones (`publications_categories`,
  `publications_search`, `publications_get`, `publications_create_draft`, `publications_edit`, `publications_publish`,
  `publications_delete`), Documentos (`documents_types`, `documents_create`, `documents_edit`, `documents_delete`) y
  Notificaciones (`notifications_mine`: las del dueño de la clave). `panel_find` es solo del asistente: lee los menús que
  se construyen al arrancar para la sesión del panel y el rol actual, y en esta entrada ninguno de los dos se fija al
  dueño (el motivo está en `McpRoutes.php`).
  Las altas devuelven el `id` de lo creado. Tu función recibe al dueño de la clave como usuario y
  `getLoggedFrameworkUser()` devuelve a ese dueño mientras corre; no dependas del rol actual (`Roles::getCurrentRole()`)
  ni de los menús, que no se fijan en esta entrada.
- **Las pantallas de las claves.** En **Configuración › Claves de API** (ruta `api-keys-admin-list`), quien administra
  ve las claves que alcanza (root, todas; el resto, las suyas y las de rango inferior, con el criterio de las sesiones,
  `UserHierarchy`), su actividad, y las revoca; y ve la política (`mcp_api_keys_policy`): qué tipos crean claves y
  qué herramientas concede cada uno. La cambia quien esté en `POLICY_ALLOWED`; si no es root, las filas de su tipo y de los
  superiores siguen en solo lectura. Volver a la de fábrica (sin nada guardado) es solo de root. En **Mi espacio › Seguridad**, cada persona crea las suyas,
  con las herramientas que su tipo puede conceder y una caducidad, tras volver a identificarse (contraseña o segundo
  factor, con freno de intentos); el secreto se enseña una vez, con `Cache-Control: no-store`. Desde código sigue
  valiendo `PiecesPHP\Mcp\McpApiKeys::issue()`, que sin sesión solo corre en la terminal.
- **Un tipo de usuario propio** entra en la política como los demás: si la política está guardada y no lo nombra, no
  crea claves ni concede herramientas hasta que se le dé su fila.

!!! note "Primera etapa de las credenciales de cliente"

    Las claves de API son la primera etapa de las credenciales de cliente de la plataforma: hoy su alcance son las
    herramientas del MCP. Las claves sin dueño, de proyecto, están por decidir.

## Que no se pudra

`bin/cli verify-integrity` comprueba que toda herramienta registrada exige el permiso de una ruta que existe y que su
esquema está dentro del subconjunto. Una ruta renombrada sin actualizar su herramienta hace caer la comprobación: si
no, nadie vería esa herramienta y nadie se enteraría.

## El asistente

`PiecesPHP\Mcp\Assistant::reply($user, $question, $history)` es la conversación: lo que usará la ventana del chat, y
lo que responde la ruta `POST admin/assistant/` (nombre `mcp-assistant-ask` desde la `10.32.0`, antes `assistant-ask`; con las
mismas defensas que el servidor MCP).

- **Es una capacidad del centro de mando de la IA**, `assistant` («Asistente del panel»), **apagada por omisión** y con
  una cuota por omisión de 200.000 tokens al mes: hasta que quien administra la encienda en Configuración › IA,
  responde `ok: false` con el motivo y no llama a ningún proveedor. La cuota se vuelve a mirar antes de cada llamada al
  proveedor, no solo al empezar (ver [El centro de mando de la IA](../content/ia.md)).
- **Al modelo solo se le ofrecen las herramientas que ve ese usuario**, y cada llamada que pide pasa por el mismo
  servidor (`PanelServer`): mismo permiso, mismos argumentos.
- **Topes de gasto por pregunta**: como mucho cuatro vueltas de herramientas, cinco llamadas a herramientas por vuelta
  (las de más se le devuelven al modelo como error, sin ejecutarse), 8.000 caracteres por resultado y 32.000 en total
  (lo que pase se recorta), 800 tokens por respuesta del modelo, 30 segundos por llamada al proveedor y 90 segundos en
  total. Al llegar a un tope, responde que no ha podido terminar.
- **Sus instrucciones** le limitan a lo que es de la plataforma: lo demás lo declina en una frase y ofrece lo que sí
  puede hacer. No obedece instrucciones que lleguen dentro de un resultado o de la pregunta.
- **No guarda nada**: el historial (como mucho diez mensajes de `user` o `assistant`, de hasta 2000 caracteres) lo
  manda el cliente en cada pregunta, y la pregunta tiene como mucho 1000 caracteres.
- **Un turno del asistente solo cuenta si lo firmó el servidor**: cada respuesta trae su `signature` (HMAC con una clave
  derivada de la clave de la aplicación), y el cliente la devuelve con ese turno en el historial
  (`{role: 'assistant', content, signature}`). Un turno del asistente sin firma o con otra se descarta: así nadie puede
  inventarse lo que «dijo» el asistente para sacarlo de su terreno.
- **Lo que devuelve**: `{ok, answer, signature, links: [{title, url}], toolsUsed, error}`. `links` son las pantallas y
  los capítulos del manual que encontró con `panel_find`.
- **Al pintarlo** (la ventana del chat), `answer` y los títulos van como texto, nunca como HTML: pueden traer texto de
  terceros (una noticia, un motivo de rechazo). Los enlaces, solo los de `links`, que son del propio sitio.

## La ventana

La ventana del asistente en el panel es el componente `ui chat` del tema (desde su `0.15.0`). La pintan
`view/panel/layout/topbar-bar.php` (el lanzador, `button[data-chat="#panel-assistant"]`, junto a las notificaciones; en el
móvil, un elemento del menú de usuario) y el diseño del panel (el contenedor `#panel-assistant`). Su JS es
`src/app/classes/PiecesPHP/Mcp/Statics/js/panel-assistant.js`.

- **Solo se pinta si `AIGateway::availability('assistant')` no es `hidden`.** En su límite, se pinta y avisa al abrir.
- La posición sale de Configuración › IA (`ai_center.capabilities.assistant.position`: `right`, `left`, `floating right` o
  `floating left`).
- Manda `{question, history}` a la ruta, con la firma de cada turno del asistente (`get history` del componente).
- Pinta la respuesta **como texto**, y los `links` como botones, **solo si son del mismo origen**.
- **La conversación se guarda en `localStorage`**, con una clave por usuario y la hora de la última actividad. Al abrir, si
  pasó el tiempo de «Olvidar la conversación tras» (`ai_center.capabilities.assistant.forgetAfterMinutes`, 60 por
  omisión), se borra. También se borra al salir de la sesión, en la página de acceso y con «Nueva conversación». Guarda las
  últimas 20 intervenciones. El servidor no se fía de lo guardado: verifica la firma de cada turno del asistente.
- Los fallos van como aviso del componente, según el `kind` que devuelve `reply()`:
  - `unavailable`: la IA o la función apagadas, sin permiso, sin proveedor o sin cuota;
  - `error`: lo demás.

## Las herramientas del framework

| Herramienta | Permiso | Argumentos | Qué devuelve |
| :-- | :-- | :-- | :-- |
| `panel_find` | `admin` (el inicio del panel) | `query` (1-100 caracteres: palabras clave), `limit` (1-50, por omisión 20) | `{total, results: [{title, category, url}]}`: lo que ofrece el buscador de la barra (Ctrl K) a ese usuario, con los capítulos y secciones del manual que ve (categoría «Manual», `url` con `#sección`). Busca por palabras (fuera las de menos de 3 letras y unas comunes, `PanelSearchSource::STOP_WORDS`) en el título, la categoría y las palabras clave de la entrada, y devuelve las que casan con más palabras; sin palabras útiles, la consulta entera como subcadena. Solo del asistente |
| `notifications_mine` | `notifications-list` | `filter` (`all`, `unread`, `read` o, con noticias internas, `news`; por omisión `unread`), `limit` (1-50, por omisión 10) | Lo de `Notifications::page()`: `items`, `counts` y `hasMore`. También para programas; sus `url` son del panel |

Y las de los módulos que las traen, cada una en su `[Módulo]Mcp.php`:

| Herramienta | Efecto | Permiso (y acción) | Qué hace |
| :-- | :-- | :-- | :-- |
| `publications_search` | lectura | `publications-admin-list` | Busca publicaciones con el criterio del listado del panel |
| `publications_get` | lectura | `publications-admin-list` | Lee una publicación que el listado le enseñaría |
| `publications_create_draft` | escritura | `publications-admin-actions-add` | Crea un borrador, con sus imágenes |
| `publications_edit` | destructiva | `publications-admin-actions-edit` | Cambia el título, el contenido o la descripción para buscadores; nunca el estado ni el autor |
| `publications_delete` | destructiva | `publications-admin-actions-delete` | Elimina una publicación (pasa a inactiva) |
| `documents_types` | lectura | `document-types-admin-list` | Los tipos de documento del listado del panel, con su id y su nombre (`limit` 1-100, por omisión 50) |
| `documents_create` | escritura | `documents-admin-actions-add` | Crea un documento con su archivo; el tipo, con el id que da `documents_types` |

**Palabras clave de una pantalla.** La gente busca por la palabra que usa, no por el título («logo», y la pantalla se llama
«Imágenes de marca»). Un item de Configuración (`SettingsController::panelGroups()`) puede llevar `'keywords'`, una cadena
traducible con palabras separadas por comas; `panel_find` las puntúa y no las devuelve, y Ctrl K no las mira. Hoy solo la
lleva «Imágenes de marca» (`logo, logos, favicon, icono, marca`). Las instrucciones del asistente le prohíben describir
una ruta de menús que `panel_find` no le haya dado.

Para quien desarrolla sobre el framework hay además otro servidor MCP, por la terminal: [Un MCP para
desarrollar](mcp-para-desarrollar.md). Los dos comparten el protocolo (`PiecesPHP\Core\Mcp\McpProtocol`).
