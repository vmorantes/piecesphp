<!-- generada por bin/api-docs desde openapi.json: no se edita -->

# MCP para programas

La entrada MCP de la plataforma para programas externos (ADR 0097 y 0102): un servidor MCP (JSON-RPC 2.0) que se usa con una clave de API con dueño. Consulta y, con las herramientas que la clave lleva, escribe. El contrato de los mensajes es el del protocolo MCP; aquí se documentan la entrada, la autenticación y los rechazos. Cómo ofrecer herramientas: «Ofrecer herramientas al asistente» en la guía. Con archivos de tamaño real: la herramienta da un ticket de un solo uso y los archivos se suben aparte, a /mcp/upload/.

## Hablar MCP con la plataforma desde un programa

`POST /mcp/`

Ruta interna: `mcp-external-server`.

Autenticación: mcpApiKey.

Un mensaje JSON-RPC 2.0 del protocolo MCP por petición: initialize, ping, tools/list y tools/call (versiones 2025-06-18, 2025-03-26 y 2024-11-05); las notificaciones responden 202 sin cuerpo; los lotes se rechazan. Solo se listan y se ejecutan las herramientas que cumplen todo: declaradas para programas externos, en la lista de la clave, permitidas al tipo del dueño por la política de claves y con permiso del dueño en el panel; cualquier otra responde como desconocida. Una herramienta que escribe se ejecuta sin confirmación si está en la lista de la clave (es el permiso expreso de su dueño), por la misma acción del panel, y queda en el registro de eventos con el número de la clave; su resultado lleva isError si la acción la rechazó. Una herramienta que lleva archivos no se ejecuta en tools/call: responde {status: awaiting_files, ticketId, uploadUrl, uploadPage, fields, expiresAt}, y la acción se completa al subir los archivos a /mcp/upload/ con el ticket (desde un programa) o desde uploadPage, una página que la persona abre en su navegador sin sesión. uploadPage y el ticket son una credencial al portador de un solo uso: quien los tenga completa la acción con la identidad del dueño de la clave. initialize devuelve instructions: cómo usar la plataforma y las herramientas que esa clave ve. No usa sesión y no depende de que la instalación tenga sitio público. Antes del protocolo se rechaza, en este orden: un método distinto de POST (405; OPTIONS lo responde la configuración de CORS de la instalación), parámetros en la dirección (400), la sesión del panel presente por cookie o cabecera (401), la cabecera Origin (403: es para programas, no para navegadores), una cabecera MCP-Protocol-Version no admitida (400) y una clave que no vale (401, el mismo para cualquier motivo). Tras 20 claves malas en una hora desde una dirección, las siguientes claves malas desde ella dan 429; una clave buena sigue sirviéndose. Cada clave tiene un tope de 60 peticiones servidas por minuto y 5.000 por día (también initialize, ping y las notificaciones): pasado, 429 QUOTA_EXCEEDED con Retry-After hasta el siguiente minuto o la medianoche (hora del servidor), sin ejecutar nada; las rechazadas no cuentan. En modo mantenimiento responde como a un visitante (503). Ejemplo: curl -X POST -H 'Authorization: Bearer pcmcp_…' -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' https://example.org/mcp/

### Parámetros

| Nombre | En | Obligatorio | Tipo | Descripción |
| :-- | :-- | :-- | :-- | :-- |
| `MCP-Protocol-Version` | header | no | string | Opcional; si llega, tiene que ser una versión admitida. |

### Cuerpo

Un mensaje JSON-RPC 2.0 de hasta 64 KiB.

Obligatorio: sí.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `jsonrpc` | string · siempre `"2.0"` | sí |  |
| `id` | string \| integer | no | Ausente en una notificación. |
| `method` | string | sí |  |
| `params` | object | no |  |

### Respuestas

#### 200

La respuesta JSON-RPC 2.0 del protocolo MCP (result o error).

`application/json`

Tipo: object.

#### 202

Notificación aceptada, sin cuerpo y sin Content-Type.

#### 400

Parámetros en la dirección (QUERY_NOT_ALLOWED) o MCP-Protocol-Version no admitida (UNSUPPORTED_PROTOCOL_VERSION).

`application/json`

Tipo: object (McpExternalRejection).

El cuerpo de un rechazo de la entrada MCP para programas antes de llegar al protocolo.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | sí |  |
| `error` | string · uno de `"METHOD_NOT_ALLOWED"`, `"QUERY_NOT_ALLOWED"`, `"SESSION_NOT_ALLOWED"`, `"ORIGIN_NOT_ALLOWED"`, `"UNSUPPORTED_PROTOCOL_VERSION"`, `"UNAUTHORIZED"`, `"FORBIDDEN"`, `"PAYLOAD_TOO_LARGE"`, `"UNSUPPORTED_MEDIA_TYPE"`, `"QUOTA_EXCEEDED"` | sí |  |
| `message` | string | sí | Traducido. |

#### 401

Sin clave o clave que no vale (UNAUTHORIZED), o con la sesión del panel presente (SESSION_NOT_ALLOWED).

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer |

`application/json`

Tipo: object (McpExternalRejection).

El cuerpo de un rechazo de la entrada MCP para programas antes de llegar al protocolo.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | sí |  |
| `error` | string · uno de `"METHOD_NOT_ALLOWED"`, `"QUERY_NOT_ALLOWED"`, `"SESSION_NOT_ALLOWED"`, `"ORIGIN_NOT_ALLOWED"`, `"UNSUPPORTED_PROTOCOL_VERSION"`, `"UNAUTHORIZED"`, `"FORBIDDEN"`, `"PAYLOAD_TOO_LARGE"`, `"UNSUPPORTED_MEDIA_TYPE"`, `"QUOTA_EXCEEDED"` | sí |  |
| `message` | string | sí | Traducido. |

#### 403

Con cabecera Origin (ORIGIN_NOT_ALLOWED), o petición rechazada (FORBIDDEN).

`application/json`

Tipo: object (McpExternalRejection).

El cuerpo de un rechazo de la entrada MCP para programas antes de llegar al protocolo.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | sí |  |
| `error` | string · uno de `"METHOD_NOT_ALLOWED"`, `"QUERY_NOT_ALLOWED"`, `"SESSION_NOT_ALLOWED"`, `"ORIGIN_NOT_ALLOWED"`, `"UNSUPPORTED_PROTOCOL_VERSION"`, `"UNAUTHORIZED"`, `"FORBIDDEN"`, `"PAYLOAD_TOO_LARGE"`, `"UNSUPPORTED_MEDIA_TYPE"`, `"QUOTA_EXCEEDED"` | sí |  |
| `message` | string | sí | Traducido. |

#### 405

Método distinto de POST (METHOD_NOT_ALLOWED).

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `Allow` | string | POST |

`application/json`

Tipo: object (McpExternalRejection).

El cuerpo de un rechazo de la entrada MCP para programas antes de llegar al protocolo.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | sí |  |
| `error` | string · uno de `"METHOD_NOT_ALLOWED"`, `"QUERY_NOT_ALLOWED"`, `"SESSION_NOT_ALLOWED"`, `"ORIGIN_NOT_ALLOWED"`, `"UNSUPPORTED_PROTOCOL_VERSION"`, `"UNAUTHORIZED"`, `"FORBIDDEN"`, `"PAYLOAD_TOO_LARGE"`, `"UNSUPPORTED_MEDIA_TYPE"`, `"QUOTA_EXCEEDED"` | sí |  |
| `message` | string | sí | Traducido. |

#### 413

Cuerpo de más de 64 KiB (PAYLOAD_TOO_LARGE).

`application/json`

Tipo: object (McpExternalRejection).

El cuerpo de un rechazo de la entrada MCP para programas antes de llegar al protocolo.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | sí |  |
| `error` | string · uno de `"METHOD_NOT_ALLOWED"`, `"QUERY_NOT_ALLOWED"`, `"SESSION_NOT_ALLOWED"`, `"ORIGIN_NOT_ALLOWED"`, `"UNSUPPORTED_PROTOCOL_VERSION"`, `"UNAUTHORIZED"`, `"FORBIDDEN"`, `"PAYLOAD_TOO_LARGE"`, `"UNSUPPORTED_MEDIA_TYPE"`, `"QUOTA_EXCEEDED"` | sí |  |
| `message` | string | sí | Traducido. |

#### 415

Cuerpo que no es JSON (UNSUPPORTED_MEDIA_TYPE).

`application/json`

Tipo: object (McpExternalRejection).

El cuerpo de un rechazo de la entrada MCP para programas antes de llegar al protocolo.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | sí |  |
| `error` | string · uno de `"METHOD_NOT_ALLOWED"`, `"QUERY_NOT_ALLOWED"`, `"SESSION_NOT_ALLOWED"`, `"ORIGIN_NOT_ALLOWED"`, `"UNSUPPORTED_PROTOCOL_VERSION"`, `"UNAUTHORIZED"`, `"FORBIDDEN"`, `"PAYLOAD_TOO_LARGE"`, `"UNSUPPORTED_MEDIA_TYPE"`, `"QUOTA_EXCEEDED"` | sí |  |
| `message` | string | sí | Traducido. |

#### 429

Demasiadas claves malas desde esta dirección (TOO_MANY_ATTEMPTS), o la clave pasó su tope por minuto o por día (QUOTA_EXCEEDED, con el cuerpo de McpExternalRejection).

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `Retry-After` | integer | Segundos de espera. |

`application/json`

Tipo: object (TooManyAttemptsResponse) o object (McpExternalRejection).

## Subir los archivos de un ticket del MCP y completar su acción

`POST /mcp/upload/`

Ruta interna: `mcp-upload`.

Autenticación: sin sesión.

Completa la acción que una herramienta con archivos dejó pendiente: tools/call de esa herramienta en /mcp/ no la ejecuta, responde {status: awaiting_files, ticketId, uploadUrl, uploadPage, fields, expiresAt}. Aquí se suben esos archivos (multipart/form-data) con el secreto del ticket en el campo «ticket», nunca en la dirección, y se ejecuta la misma acción del panel con ellos. El ticket es de un solo uso y caduca (30 minutos por omisión, configurable por proyecto, y nunca después que su clave); revocar la clave lo borra. No usa sesión: si llega la del panel, 401. Orden de los rechazos: sesión presente (401 SESSION_NOT_ALLOWED); parámetros en la dirección (400; si alguno es el secreto de un ticket vivo, ese ticket queda quemado); cuerpo por encima de post_max_size (413 PAYLOAD_TOO_LARGE, también si PHP vació el formulario); Origin ajeno (403); un campo de texto que no sea ticket (400 BAD_FORM); secreto que no casa o ausente (401 UNAUTHORIZED, el mismo para cualquier motivo, y cuenta para el freno por dirección: tras 20 en una hora, 429); ticket ya usado o caducado (410 TICKET_USED o TICKET_EXPIRED); la clave ya no vale (401); la herramienta ya no está en la clave o en la política (403 FORBIDDEN); archivos que no cumplen los campos (un campo no declarado, uno obligatorio que falta, el tipo o el tamaño: 413 o 422 FILES_REJECTED con ticketSpent false: el ticket sigue sirviendo y el rechazo no cuenta para la cuota); cuota de la clave (429 QUOTA_EXCEEDED con Retry-After). Solo después se gasta el ticket, de forma atómica, y se ejecuta la acción. Ejemplo: curl -F ticket=<secreto> -F document=@informe.pdf https://example.org/mcp/upload/

### Cuerpo

Obligatorio: sí.

`multipart/form-data`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `ticket` | string | sí | El secreto del ticket: lo que va detrás de # en uploadPage (43 caracteres base64url). |
| `*` | string · formato binary | no | Un archivo por cada campo que lista fields del ticket, con su nombre. |

### Respuestas

#### 200

La acción se ejecutó: {success: true, ticketId, ticketSpent: true, status, message, values} (values.id en las altas).

#### 400

QUERY_NOT_ALLOWED o BAD_FORM.

#### 401

SESSION_NOT_ALLOWED o UNAUTHORIZED.

#### 403

Origen ajeno o FORBIDDEN.

#### 410

TICKET_USED o TICKET_EXPIRED.

#### 413

PAYLOAD_TOO_LARGE, o FILES_REJECTED por tamaño con ticketSpent false.

#### 422

FILES_REJECTED con ticketSpent false (el ticket sigue vivo), o la acción la rechazó tras gastar el ticket: success false, ticketSpent true.

#### 429

TOO_MANY_ATTEMPTS (freno por dirección) o QUOTA_EXCEEDED con Retry-After.

#### 500

INTERNAL_ERROR, con ticketSpent.

#### 503

Modo mantenimiento: MAINTENANCE_MODE, en JSON y con Retry-After (segundos). El ticket no se gasta: reintentar después.

## Ver qué pide un ticket de subida del MCP, sin gastarlo

`POST /mcp/upload/info/`

Ruta interna: `mcp-upload-info`.

Autenticación: sin sesión.

Lo que usa la página de subida: con el secreto en el campo ticket (multipart, nunca en la dirección), responde qué herramienta completa, sus campos de archivo con el tope ya recortado a la política del proyecto, un resumen de lo que se va a crear y la caducidad. Aplica los mismos rechazos que /mcp/upload/ hasta la comprobación en vivo de la clave; no gasta el ticket ni cuenta para la cuota; con archivos, 400. No da datos del dueño.

### Cuerpo

Obligatorio: sí.

`multipart/form-data`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `ticket` | string | sí |  |

### Respuestas

#### 200

{success: true, ticketId, tool: {key, title}, fields: [{name, label, required, accept, maxBytes, maxText}], summary: [texto], summaryRows: [{label, value, omitted}], expiresAt, ticketField}. summary y summaryRows dicen lo mismo en el mismo orden (summary[i] es «label: value», o solo value sin etiqueta); value va recortado a sus primeras líneas y omitted cuenta los caracteres que no se muestran (0 si no se recortó). Los argumentos sensibles no salen.

#### 400

QUERY_NOT_ALLOWED, BAD_FORM o archivos presentes.

#### 401

SESSION_NOT_ALLOWED o UNAUTHORIZED.

#### 403

Origen ajeno o FORBIDDEN.

#### 410

TICKET_USED o TICKET_EXPIRED.

#### 429

TOO_MANY_ATTEMPTS.
