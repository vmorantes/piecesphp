<!-- generada por bin/api-docs desde openapi.json: no se edita -->

# Traducciones

Traducción con un modelo de IA (adaptadores de OpenAI y Mistral, en `src/app/classes/API/Adapters/`) y registro de los textos del diseño (`lang-group`) que faltan. Solo con la bandera `API_TRANSLATION_MODULE`.

- **Las rutas son de root y del administrador general** (su lista de roles, desde la 10.81.0): los demás tipos reciben `403`.
- Las acciones `translate` y `translateGroup` solo existen si la traducción con IA está encendida; si no, responden `404`. Además, solo las puede usar quien esté en Configuración, IA, «Quién puede traducir con IA» (opción `translationAIUserTypes`; root siempre): los demás reciben `403`. Cada traducción gasta créditos de pago del proveedor de IA.
- `registerGroup` existe siempre, con la IA encendida o apagada, y no pasa por esa lista: no gasta créditos.
- **`text` es un objeto JSON `{clave: texto}`**, no un texto suelto: ver la descripción de `translate`.

## Traducir texto (forma corta, por GET)

`GET /core/api/translations/`

Ruta interna: `api-admin-translations-actions` · acción `translate`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

Forma corta de /core/api/translations/translate/: la acción es translate por omisión. Solo con la bandera API_TRANSLATION_MODULE, con translationAIEnable activa en la configuración (si no, 404) y para un tipo de usuario de los elegidos en Configuración, IA, «Quién puede traducir con IA» (opción translationAIUserTypes; por omisión todos, y root siempre), dentro de los tipos que tienen la ruta, root y administrador general: los demás reciben 403. Cada traducción gasta créditos de pago del proveedor de IA. Los parámetros van en la consulta. Ver en /core/api/translations/translate/ cómo se interpreta `text`.

### Parámetros

| Nombre | En | Obligatorio | Tipo | Descripción |
| :-- | :-- | :-- | :-- | :-- |
| `text` | query | sí | string | Un objeto JSON {clave: texto} (o una lista JSON) escrito como cadena, o ese mismo JSON en base64 seguro para URL. Un texto suelto que no es JSON no se traduce (ver translate). |
| `from` | query | sí | string | Código del idioma de origen (es, en, fr…). |
| `to` | query | sí | string | Código del idioma de destino. |
| `asHTMLProperties[]` | query | no | array de string | Claves de text que se tratan como HTML para segmentarlas sin romperlas. |

### Respuestas

#### 200

Resultado de la traducción. También con HTTP 200 llegan success false y error cuando faltan parámetros o el proveedor falla.

`application/json`

Tipo: object (TranslateResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string | sí |  |
| `result` | object | no |  |
| `result.text` | cualquiera | no | El texto recibido, ya decodificado (un objeto, o vacío si lo recibido no era JSON). |
| `result.from` | string \| null | no |  |
| `result.to` | string \| null | no |  |
| `result.translation` | object \| null | no | Las traducciones por clave, con las mismas claves que text; null si no se pudo traducir. Nunca es una cadena suelta. |
| `result.translation.*` | string | no | Claves libres. |
| `error` | string \| null | no | El mensaje del error, solo si falló el servicio o faltó un parámetro. |
| `AI` | object | no | Uso del proveedor de IA (tokensUsed, lastUsage). En local trae además la respuesta original del proveedor. |
| `AI.provider` | cualquiera | no |  |
| `AI.model` | string \| null | no | El modelo que pidió al proveedor de IA que tradujo (el mismo que se anota en el consumo); null si la IA no está disponible. |
| `AI.modelOpenAI` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para OpenAI en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.modelMistral` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para Mistral en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.lastUsage` | array \| object | no |  |
| `AI.tokensUsed` | integer | no |  |
| `AI.lastAskToChatOriginalResponseOnError` | array de cualquiera | no |  |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no está entre los que pueden traducir.

#### 404

translationAIEnable está apagada.

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```

## Traducir texto (forma corta, por POST)

`POST /core/api/translations/`

Ruta interna: `api-admin-translations-actions` · acción `translate`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

Igual que la forma por GET, con los parámetros en el cuerpo. Solo con la bandera API_TRANSLATION_MODULE, con translationAIEnable activa (si no, 404) y para un tipo de usuario autorizado (si no, 403).

### Cuerpo

Obligatorio: sí. (TranslateRequest)

`application/x-www-form-urlencoded`

Tipo: object (TranslateRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `text` | string | sí | Un objeto JSON {clave: texto} (o una lista JSON) escrito como cadena, o ese mismo JSON en base64 seguro para URL. Un texto suelto que no es JSON no se traduce: el servidor lo decodifica como vacío (medido en APIController::translations()). |
| `from` | string | sí | Código del idioma de origen (es, en, fr…). |
| `to` | string | sí | Código del idioma de destino. |
| `asHTMLProperties` | array de string | no | Claves de text que se tratan como HTML para segmentarlas sin romperlas. |

Ejemplo:

```json
{
  "text": "{\"saludo\":\"zz-siembra hola\"}",
  "from": "es",
  "to": "en"
}
```

`multipart/form-data`

Tipo: object (TranslateRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `text` | string | sí | Un objeto JSON {clave: texto} (o una lista JSON) escrito como cadena, o ese mismo JSON en base64 seguro para URL. Un texto suelto que no es JSON no se traduce: el servidor lo decodifica como vacío (medido en APIController::translations()). |
| `from` | string | sí | Código del idioma de origen (es, en, fr…). |
| `to` | string | sí | Código del idioma de destino. |
| `asHTMLProperties` | array de string | no | Claves de text que se tratan como HTML para segmentarlas sin romperlas. |

Ejemplo:

```json
{
  "text": "{\"saludo\":\"zz-siembra hola\"}",
  "from": "es",
  "to": "en"
}
```

### Respuestas

#### 200

Resultado de la traducción. También con HTTP 200 llegan success false y error cuando faltan parámetros o el proveedor falla.

`application/json`

Tipo: object (TranslateResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string | sí |  |
| `result` | object | no |  |
| `result.text` | cualquiera | no | El texto recibido, ya decodificado (un objeto, o vacío si lo recibido no era JSON). |
| `result.from` | string \| null | no |  |
| `result.to` | string \| null | no |  |
| `result.translation` | object \| null | no | Las traducciones por clave, con las mismas claves que text; null si no se pudo traducir. Nunca es una cadena suelta. |
| `result.translation.*` | string | no | Claves libres. |
| `error` | string \| null | no | El mensaje del error, solo si falló el servicio o faltó un parámetro. |
| `AI` | object | no | Uso del proveedor de IA (tokensUsed, lastUsage). En local trae además la respuesta original del proveedor. |
| `AI.provider` | cualquiera | no |  |
| `AI.model` | string \| null | no | El modelo que pidió al proveedor de IA que tradujo (el mismo que se anota en el consumo); null si la IA no está disponible. |
| `AI.modelOpenAI` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para OpenAI en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.modelMistral` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para Mistral en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.lastUsage` | array \| object | no |  |
| `AI.tokensUsed` | integer | no |  |
| `AI.lastAskToChatOriginalResponseOnError` | array de cualquiera | no |  |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no está entre los que pueden traducir.

#### 404

translationAIEnable está apagada.

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```

## Traducir texto (acción translate, por GET)

`GET /core/api/translations/translate/`

Ruta interna: `api-admin-translations-actions-full` · acción `translate`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

Traduce uno o varios textos con el proveedor de IA configurado (OpenAI o Mistral). Misma acción que /core/api/translations/. Solo con API_TRANSLATION_MODULE y translationAIEnable activa (si no, 404); 403 para un tipo de usuario sin la ruta (solo root y administrador general la tienen) o fuera de «Quién puede traducir con IA». El idioma de los mensajes sale de responseExpectedLang si está configurado.

**Cómo se interpreta `text`** (medido en APIController::translations(), líneas 533-561 y 606): se acepta una cadena que contenga un objeto JSON `{clave: texto}` (o una lista JSON), o ese mismo JSON en base64 seguro para URL. **Un texto suelto que no sea JSON no se traduce**: el servidor lo decodifica como `null`, lo trata como un objeto vacío y no traduce nada. Lo mismo pasa si `text` llega como arreglo (`text[]=`): la validación lo deja pasar y el analizador lo descarta. Un JSON escalar (un número, o una cadena entre comillas) no pasa la validación del valor analizado y acaba en error interno (500, deducido por lectura). La respuesta trae en `result.translation` un objeto con las mismas claves (o `null` si no se pudo traducir); **no devuelve nunca una cadena suelta**. Si falta `text`, `from` o `to`, responde con HTTP 200 y `success: false` con el motivo en `error`.

> **Sin verificar:** Qué responde el proveedor de IA ante un text vacío (no se midió: cada llamada gasta créditos de pago), y el 500 con un JSON escalar (se dedujo por lectura de Parameter::parse(), no se provocó).

### Parámetros

| Nombre | En | Obligatorio | Tipo | Descripción |
| :-- | :-- | :-- | :-- | :-- |
| `text` | query | sí | string | Un objeto JSON {clave: texto} (o una lista JSON) escrito como cadena, o ese mismo JSON en base64 seguro para URL. Un texto suelto que no es JSON no se traduce. |
| `from` | query | sí | string | Código del idioma de origen (es, en, fr…). |
| `to` | query | sí | string | Código del idioma de destino. |
| `asHTMLProperties[]` | query | no | array de string | Claves de text que se tratan como HTML para segmentarlas sin romperlas. |

### Respuestas

#### 200

Resultado de la traducción.

`application/json`

Tipo: object (TranslateResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string | sí |  |
| `result` | object | no |  |
| `result.text` | cualquiera | no | El texto recibido, ya decodificado (un objeto, o vacío si lo recibido no era JSON). |
| `result.from` | string \| null | no |  |
| `result.to` | string \| null | no |  |
| `result.translation` | object \| null | no | Las traducciones por clave, con las mismas claves que text; null si no se pudo traducir. Nunca es una cadena suelta. |
| `result.translation.*` | string | no | Claves libres. |
| `error` | string \| null | no | El mensaje del error, solo si falló el servicio o faltó un parámetro. |
| `AI` | object | no | Uso del proveedor de IA (tokensUsed, lastUsage). En local trae además la respuesta original del proveedor. |
| `AI.provider` | cualquiera | no |  |
| `AI.model` | string \| null | no | El modelo que pidió al proveedor de IA que tradujo (el mismo que se anota en el consumo); null si la IA no está disponible. |
| `AI.modelOpenAI` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para OpenAI en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.modelMistral` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para Mistral en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.lastUsage` | array \| object | no |  |
| `AI.tokensUsed` | integer | no |  |
| `AI.lastAskToChatOriginalResponseOnError` | array de cualquiera | no |  |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no está entre los que pueden traducir.

#### 404

translationAIEnable está apagada.

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```

## Traducir texto (acción translate, por POST)

`POST /core/api/translations/translate/`

Ruta interna: `api-admin-translations-actions-full` · acción `translate`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

Igual que la forma por GET, con los parámetros en el cuerpo. `text` se interpreta igual: un objeto JSON {clave: texto} como cadena o su base64 seguro para URL, nunca un texto suelto.

### Cuerpo

Obligatorio: sí. (TranslateRequest)

`application/x-www-form-urlencoded`

Tipo: object (TranslateRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `text` | string | sí | Un objeto JSON {clave: texto} (o una lista JSON) escrito como cadena, o ese mismo JSON en base64 seguro para URL. Un texto suelto que no es JSON no se traduce: el servidor lo decodifica como vacío (medido en APIController::translations()). |
| `from` | string | sí | Código del idioma de origen (es, en, fr…). |
| `to` | string | sí | Código del idioma de destino. |
| `asHTMLProperties` | array de string | no | Claves de text que se tratan como HTML para segmentarlas sin romperlas. |

Ejemplo:

```json
{
  "text": "{\"saludo\":\"zz-siembra hola\"}",
  "from": "es",
  "to": "en"
}
```

`multipart/form-data`

Tipo: object (TranslateRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `text` | string | sí | Un objeto JSON {clave: texto} (o una lista JSON) escrito como cadena, o ese mismo JSON en base64 seguro para URL. Un texto suelto que no es JSON no se traduce: el servidor lo decodifica como vacío (medido en APIController::translations()). |
| `from` | string | sí | Código del idioma de origen (es, en, fr…). |
| `to` | string | sí | Código del idioma de destino. |
| `asHTMLProperties` | array de string | no | Claves de text que se tratan como HTML para segmentarlas sin romperlas. |

Ejemplo:

```json
{
  "text": "{\"saludo\":\"zz-siembra hola\"}",
  "from": "es",
  "to": "en"
}
```

### Respuestas

#### 200

Resultado de la traducción.

`application/json`

Tipo: object (TranslateResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string | sí |  |
| `result` | object | no |  |
| `result.text` | cualquiera | no | El texto recibido, ya decodificado (un objeto, o vacío si lo recibido no era JSON). |
| `result.from` | string \| null | no |  |
| `result.to` | string \| null | no |  |
| `result.translation` | object \| null | no | Las traducciones por clave, con las mismas claves que text; null si no se pudo traducir. Nunca es una cadena suelta. |
| `result.translation.*` | string | no | Claves libres. |
| `error` | string \| null | no | El mensaje del error, solo si falló el servicio o faltó un parámetro. |
| `AI` | object | no | Uso del proveedor de IA (tokensUsed, lastUsage). En local trae además la respuesta original del proveedor. |
| `AI.provider` | cualquiera | no |  |
| `AI.model` | string \| null | no | El modelo que pidió al proveedor de IA que tradujo (el mismo que se anota en el consumo); null si la IA no está disponible. |
| `AI.modelOpenAI` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para OpenAI en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.modelMistral` | cualquiera | no | En desuso hasta la 11.0.0: el modelo configurado para Mistral en la configuración antigua, aunque traduzca otro proveedor. Usa `model`. |
| `AI.lastUsage` | array \| object | no |  |
| `AI.tokensUsed` | integer | no |  |
| `AI.lastAskToChatOriginalResponseOnError` | array de cualquiera | no |  |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no está entre los que pueden traducir.

#### 404

translationAIEnable está apagada.

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```

## Traducir un grupo de claves y guardarlo

`POST /core/api/translations/translateGroup/`

Ruta interna: `api-admin-translations-actions-full` · acción `translateGroup`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

Recibe claves, nunca valores: el servidor traduce las que falten (al idioma por omisión de la instalación hacia el idioma to), filtra la respuesta del modelo y guarda lo aceptado sin sobrescribir nada. Es la acción que usa el navegador del propio sitio para las traducciones dinámicas: solo responde desde el mismo dominio (desde otro origen, 404). Solo POST (con GET, 405). Topes de lo guardado: 500 claves por idioma y grupo, 100 grupos por idioma y 2 MiB para todo; al pasarse, 400 y nada guardado. Solo con API_TRANSLATION_MODULE y la traducción con IA encendida (si no, 404); 403 para un tipo de usuario sin la ruta (solo root y administrador general la tienen) o fuera de «Quién puede traducir con IA».

### Cuerpo

Obligatorio: sí. (TranslateGroupRequest)

`application/x-www-form-urlencoded`

Tipo: object (TranslateGroupRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `to` | string | sí | Idioma de destino, uno de los permitidos por la instalación. translateGroup no admite el idioma por omisión; registerGroup sí. |
| `group` | string | sí | Grupo de traducciones; solo letras, dígitos y los separadores que admite DynamicTranslationsHelper::GROUP_PATTERN. |
| `keys` | array de string | sí | Lista de claves, o su JSON en una cadena. No vacía y dentro del tope de DynamicTranslationsHelper::KEYS_MAX_PER_GROUP; cada clave, un texto no vacío dentro de KEY_MAX_LENGTH. |

`multipart/form-data`

Tipo: object (TranslateGroupRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `to` | string | sí | Idioma de destino, uno de los permitidos por la instalación. translateGroup no admite el idioma por omisión; registerGroup sí. |
| `group` | string | sí | Grupo de traducciones; solo letras, dígitos y los separadores que admite DynamicTranslationsHelper::GROUP_PATTERN. |
| `keys` | array de string | sí | Lista de claves, o su JSON en una cadena. No vacía y dentro del tope de DynamicTranslationsHelper::KEYS_MAX_PER_GROUP; cada clave, un texto no vacío dentro de KEY_MAX_LENGTH. |

### Respuestas

#### 200

Resultado.

`application/json`

Tipo: object (TranslateGroupResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string \| null | no |  |
| `translation` | object \| array | no | {grupo: {clave: traducción}} con lo aceptado. |
| `rejected` | object \| array | no | Lo que el filtro rechazó de la respuesta del modelo. |
| `saved` | integer | no | Cuántas claves se guardaron. |
| `error` | string \| null | no |  |
| `AI` | object | no |  |
| `AI.tokensUsed` | integer | no |  |

#### 400

La entrada no es válida (idioma no permitido o el idioma por omisión, grupo mal formado, claves vacías, fuera de tope o que no son UTF-8 válido), o lo guardado alcanzaría un tope global. Mismo esquema, con success false y message con el motivo.

`application/json`

Tipo: object (TranslateGroupResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string \| null | no |  |
| `translation` | object \| array | no | {grupo: {clave: traducción}} con lo aceptado. |
| `rejected` | object \| array | no | Lo que el filtro rechazó de la respuesta del modelo. |
| `saved` | integer | no | Cuántas claves se guardaron. |
| `error` | string \| null | no |  |
| `AI` | object | no |  |
| `AI.tokensUsed` | integer | no |  |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no tiene la ruta (solo root y administrador general) o no está en «Quién puede traducir con IA».

#### 404

translationAIEnable está apagada, o la petición no viene del mismo dominio.

#### 405

El método no es POST.

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```

## Registrar las claves que faltan de un grupo, sin traducirlas

`POST /core/api/translations/registerGroup/`

Ruta interna: `api-admin-translations-actions-full` · acción `registerGroup`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

Recibe claves, nunca valores: el servidor guarda cada clave que ese idioma aún no tiene (ni estática, ni en el JSON dinámico, ni pendiente, ni en 'default') con la propia clave como valor, para que la traduzcan personas. Nunca sobrescribe, no llama a la IA y existe con la IA encendida o apagada; admite el idioma por omisión. Es la acción que usa el navegador del propio sitio para los textos `lang-group` en el idioma por omisión, en los de autoTranslateFromLangGroupHTMLIgnoreLangs y en cualquiera con la IA apagada: solo responde desde el mismo dominio (desde otro origen, 404). Solo POST (con GET, 405). Topes de lo guardado: 500 claves por idioma y grupo, 100 grupos por idioma y 2 MiB para todo; al pasarse, 400 y nada guardado. Solo con API_TRANSLATION_MODULE.

### Cuerpo

Obligatorio: sí. (TranslateGroupRequest)

`application/x-www-form-urlencoded`

Tipo: object (TranslateGroupRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `to` | string | sí | Idioma de destino, uno de los permitidos por la instalación. translateGroup no admite el idioma por omisión; registerGroup sí. |
| `group` | string | sí | Grupo de traducciones; solo letras, dígitos y los separadores que admite DynamicTranslationsHelper::GROUP_PATTERN. |
| `keys` | array de string | sí | Lista de claves, o su JSON en una cadena. No vacía y dentro del tope de DynamicTranslationsHelper::KEYS_MAX_PER_GROUP; cada clave, un texto no vacío dentro de KEY_MAX_LENGTH. |

`multipart/form-data`

Tipo: object (TranslateGroupRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `to` | string | sí | Idioma de destino, uno de los permitidos por la instalación. translateGroup no admite el idioma por omisión; registerGroup sí. |
| `group` | string | sí | Grupo de traducciones; solo letras, dígitos y los separadores que admite DynamicTranslationsHelper::GROUP_PATTERN. |
| `keys` | array de string | sí | Lista de claves, o su JSON en una cadena. No vacía y dentro del tope de DynamicTranslationsHelper::KEYS_MAX_PER_GROUP; cada clave, un texto no vacío dentro de KEY_MAX_LENGTH. |

### Respuestas

#### 200

Resultado: message es «Los textos se registraron para traducirlos.» o «No hay textos pendientes de registro.».

`application/json`

Tipo: object (RegisterGroupResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string \| null | no |  |
| `saved` | integer | no | Cuántas claves se registraron. |
| `translation` | object \| array | no | {grupo: {clave: clave}} con lo registrado. |

#### 400

La entrada no es válida (idioma no permitido, grupo mal formado, claves vacías, fuera de tope o que no son UTF-8 válido), o lo guardado alcanzaría un tope global. Mismo esquema, con success false y message con el motivo.

`application/json`

Tipo: object (RegisterGroupResponse).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean | sí |  |
| `message` | string \| null | no |  |
| `saved` | integer | no | Cuántas claves se registraron. |
| `translation` | object \| array | no | {grupo: {clave: clave}} con lo registrado. |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no tiene la ruta (solo root y administrador general).

#### 404

La petición no viene del mismo dominio.

#### 405

El método no es POST.

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```

## Guardar un grupo de traducciones (retirada)

`POST /core/api/translations/saveGroup/`

> **Deprecada.**

Ruta interna: `api-admin-translations-actions-full` · acción `saveGroup`.

Autenticación: [sessionHeader](index.md#autenticacion) (cabecera `JWTAuth`) o [sessionCookie](index.md#autenticacion) (cookie `JWTAuth`).

RETIRADA. Responde siempre 410 con success false y saved 0, sin guardar nada, también por GET. Para registrar textos, registerGroup; para traducirlos, translateGroup. 403 para un tipo de usuario sin la ruta (solo root y administrador general).

### Respuestas

#### 410

La acción está retirada.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `error` | null | no |  |
| `saved` | integer · siempre `0` | no |  |
| `rejected` | array de cualquiera | no |  |

#### 401 (Unauthorized)

Sin sesión en una ruta que la exige. Con X-Requested-With: XMLHttpRequest responde 401 con WWW-Authenticate: Bearer y este cuerpo; sin esa cabecera, redirige al acceso.

| Cabecera | Tipo | Descripción |
| :-- | :-- | :-- |
| `WWW-Authenticate` | string | Bearer. |

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `error` | string · siempre `"RESTRICTED_AREA"` | no |  |
| `message` | string | no |  |

#### 403

El tipo de usuario no tiene la ruta (solo root y administrador general).

#### 500 (InternalError)

Error interno. Fuera de local el cuerpo no da más detalle: guarde reference y comuníquelo a quien mantiene la instalación.

`application/json`

Tipo: object.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `success` | boolean · siempre `false` | no |  |
| `message` | string | no |  |
| `reference` | string | no | Código ERR-AAAAMMDD-XXXXXX para buscar el error en los registros. |

Ejemplo:

```json
{
  "success": false,
  "message": "Ocurrió un error interno. Si lo reporta, indique la referencia ERR-20260919-A1B2C3.",
  "reference": "ERR-20260919-A1B2C3"
}
```
