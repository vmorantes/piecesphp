<!-- generada por bin/api-docs desde openapi.json: no se edita -->

# Contacto

Formulario de contacto de la zona pública.

## Enviar el formulario de contacto

`POST /contact/general/`

Ruta interna: `contact-forms-general`.

Autenticación: sin sesión.

Envía el mensaje del formulario de contacto a los destinatarios de contact_form_recipients (falla cerrada: sin una lista válida de direcciones responde success false con un mensaje genérico y no envía nada). No usa sesión. Si el módulo de reCAPTCHA v3 está activo, tokenCaptcha es obligatorio en la práctica: un token que no pasa responde success false con el mensaje CAPTCHA_FAIL. Si el módulo de boletín está activo y el mensaje se envió, quien escribe queda en los contactos: uno nuevo, con lo que diga updates; uno que ya estaba solo cambia si updates es yes y antes no aceptaba (no enviar updates no lo da de baja), y nunca si solo lo puede cambiar el equipo en el panel: lo dio de baja, o no hay registro de quién lo decidió. El mensaje se envía igual. La respuesta es HTTP 200 también cuando falla; el motivo va en message.

Por lectura del código (ContactFormsController.php): `from` es obligatorio (un texto no vacío) y **no se usa para nada más**; el remitente del correo es el de MailConfig::user() y el Reply-To sale de `email` y `name`. El cuerpo se lee con getParsedBody() y el BodyParsingMiddleware (index.php) admite application/json, además de los formularios. Los campos que el formulario envía y la acción no espera (un teléfono, por ejemplo) llegan al cuerpo del correo como «Etiqueta: valor», escapados, con un tope de campos y de longitud; los de protección (captcha, token, contraseña) nunca.

> **Sin verificar:** Lo dicho sobre `from`, el remitente, el Reply-To y el cuerpo JSON se obtuvo leyendo el código (ContactFormsController.php y index.php), no por una petición HTTP: no se midió el envío porque manda un correo real.

### Cuerpo

Obligatorio: sí. (ContactRequest)

`application/x-www-form-urlencoded`

Tipo: object (ContactRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `from` | string · mínimo 1 carácter(es) | sí | Texto no vacío, obligatorio. Se valida y se lee, pero no cambia nada del mensaje (por lectura del código): el remitente del correo es el de la configuración y el Reply-To sale de email y name. |
| `name` | string | sí |  |
| `email` | string | sí |  |
| `subject` | string | no | Opcional: sin él (o vacío), el asunto es «Mensaje desde el sitio web» en el idioma de la petición. |
| `message` | string | sí |  |
| `updates` | string · uno de `"yes"` | no | yes si acepta recibir novedades; si falta, no. |
| `tokenCaptcha` | string | no | El token de reCAPTCHA v3; necesario cuando el módulo está activo. |

`multipart/form-data`

Tipo: object (ContactRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `from` | string · mínimo 1 carácter(es) | sí | Texto no vacío, obligatorio. Se valida y se lee, pero no cambia nada del mensaje (por lectura del código): el remitente del correo es el de la configuración y el Reply-To sale de email y name. |
| `name` | string | sí |  |
| `email` | string | sí |  |
| `subject` | string | no | Opcional: sin él (o vacío), el asunto es «Mensaje desde el sitio web» en el idioma de la petición. |
| `message` | string | sí |  |
| `updates` | string · uno de `"yes"` | no | yes si acepta recibir novedades; si falta, no. |
| `tokenCaptcha` | string | no | El token de reCAPTCHA v3; necesario cuando el módulo está activo. |

`application/json`

Tipo: object (ContactRequest).

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `from` | string · mínimo 1 carácter(es) | sí | Texto no vacío, obligatorio. Se valida y se lee, pero no cambia nada del mensaje (por lectura del código): el remitente del correo es el de la configuración y el Reply-To sale de email y name. |
| `name` | string | sí |  |
| `email` | string | sí |  |
| `subject` | string | no | Opcional: sin él (o vacío), el asunto es «Mensaje desde el sitio web» en el idioma de la petición. |
| `message` | string | sí |  |
| `updates` | string · uno de `"yes"` | no | yes si acepta recibir novedades; si falta, no. |
| `tokenCaptcha` | string | no | El token de reCAPTCHA v3; necesario cuando el módulo está activo. |

### Respuestas

#### 200

Resultado del envío. success sale de la única operación de la respuesta.

`application/json`

Tipo: object (ResultOperations).

La respuesta estándar de las operaciones de escritura (clase ResultOperations, serializada por jsonSerialize()). Un resultado de una sola operación (singleOperation true) toma success de su propio valor; uno con operaciones lo toma de que todas hayan salido bien. Los datos propios de cada ruta (redirect, redirect_to, reload, error, user…) viajan DENTRO de values, no en la raíz. `extras` trae contenidos adicionales que pueden ser útiles en caso de errores.

| Campo | Tipo | Obligatorio | Descripción |
| :-- | :-- | :-- | :-- |
| `name` | string \| integer | sí | Nombre de la operación; si no se dio, la marca de tiempo. |
| `message` | string | sí | Mensaje de resultado, en el idioma activo; con un fallo interno, un texto genérico con un código de referencia. |
| `minimumRequiredSuccess` | boolean | sí | true si las operaciones requeridas salieron bien (si cumple los requisitos mínimos de parámetros esperados). |
| `success` | boolean | sí | true si salió bien todo lo pedido. |
| `successOperations` | object \| array | sí | Las operaciones exitosas, por nombre. |
| `successOperations.*` | object (Operation) | no | Claves libres. |
| `fails` | object \| array | sí | Las operaciones fallidas, por nombre. |
| `fails.*` | object (Operation) | no | Claves libres. |
| `operations` | object \| array | sí | Las operaciones, por nombre: un objeto JSON `{nombre: operación}`. Sin ninguna operación llega como lista vacía `[]` (así serializa PHP un arreglo vacío). |
| `operations.*` | object (Operation) | no | Claves libres. |
| `singleOperation` | boolean | sí |  |
| `extras` | array de cualquiera | sí | Contenidos adicionales útiles en caso de errores. |
| `values` | object \| array | sí | Valores propios de la ruta (por ejemplo redirect, redirect_to, reload). |
| `values.*` | cualquiera | no | Admite más claves que las de esta tabla. |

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
