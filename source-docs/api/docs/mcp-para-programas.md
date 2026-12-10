<!-- generada por bin/api-docs desde openapi.json: no se edita -->

# MCP para programas

La entrada MCP de la plataforma para programas externos (ADR 0097): un servidor MCP (JSON-RPC 2.0) que se usa con una clave de API con dueño. Consulta y, con las herramientas que la clave lleva, escribe. El contrato de los mensajes es el del protocolo MCP; aquí se documentan la entrada, la autenticación y los rechazos. Cómo ofrecer herramientas: «Ofrecer herramientas al asistente» en la guía.

## Hablar MCP con la plataforma desde un programa

`POST /mcp/`

Ruta interna: `mcp-external-server`.

Autenticación: mcpApiKey.

Un mensaje JSON-RPC 2.0 del protocolo MCP por petición: initialize, ping, tools/list y tools/call (versiones 2025-06-18, 2025-03-26 y 2024-11-05); las notificaciones responden 202 sin cuerpo; los lotes se rechazan. Solo se listan y se ejecutan las herramientas que cumplen todo: declaradas para programas externos, en la lista de la clave, permitidas al tipo del dueño por la política de claves y con permiso del dueño en el panel; cualquier otra responde como desconocida. Una herramienta que escribe se ejecuta sin confirmación si está en la lista de la clave (es el permiso expreso de su dueño), por la misma acción del panel, y queda en el registro de eventos con el número de la clave; su resultado lleva isError si la acción la rechazó. No usa sesión y no depende de que la instalación tenga sitio público. Antes del protocolo se rechaza, en este orden: un método distinto de POST (405; OPTIONS lo responde la configuración de CORS de la instalación), parámetros en la dirección (400), la sesión del panel presente por cookie o cabecera (401), la cabecera Origin (403: es para programas, no para navegadores), una cabecera MCP-Protocol-Version no admitida (400) y una clave que no vale (401, el mismo para cualquier motivo). Tras 20 claves malas en una hora desde una dirección, las siguientes claves malas desde ella dan 429; una clave buena sigue sirviéndose. Cada clave tiene un tope de 60 peticiones servidas por minuto y 5.000 por día (también initialize, ping y las notificaciones): pasado, 429 QUOTA_EXCEEDED con Retry-After hasta el siguiente minuto o la medianoche (hora del servidor), sin ejecutar nada; las rechazadas no cuentan. En modo mantenimiento responde como a un visitante (503). Ejemplo: curl -X POST -H 'Authorization: Bearer pcmcp_…' -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' https://example.org/mcp/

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
