# La sesión del panel

Cómo entra un usuario, qué lleva su token, cómo viaja, qué se comprueba en cada petición y cómo se cierra. Lo que se
configura (nombre de la sesión, caducidades, orígenes con credenciales, el freno de intentos) está en
[Los archivos de configuración, «Seguridad»](configuration.md#seguridad); lo que necesita una aplicación propia que
consume el framework sin el panel, en [Despliegue, «Consumir el framework sin el panel»](general.md#consumir-el-framework-sin-el-panel-headless).

## Las cuatro piezas

- **El token** es un JWT firmado con la clave de la aplicación (`Config::app_key()`), con los datos cifrados dentro.
  Lleva **quién** es el usuario y el identificador de su sesión: `['id' => <usuario>, 'sid' => <sesión>]`. **No lleva
  qué es** (tipo, estado, organización): eso se lee de la base en cada petición.
- **La fila de la sesión** vive en `pcsphp_user_sessions` (`UserSessions`). Es la que manda: una sesión vale mientras su
  fila exista, sea del mismo usuario, no esté cerrada y no haya caducado. Un token bien firmado sin su fila no entra.
- **La cookie y la cabecera** llevan el token. Las dos se llaman igual: `JWTAuth`, o lo que diga `session_token_name`
  (`SessionToken::tokenName()`); la cabecera cambia los `_` por `-` (`SessionToken::headerName()`).
- **Las marcas** echan sesiones en bloque sin tocar las filas una a una: la global (`session_minimum_date`) y la de cada
  usuario (`sessionsValidFrom`). Un token nacido antes de una marca no vale.

## Entrar

1. El formulario es `users-form-login` (GET `/users/login`) y envía a `users-login-request` (POST, la misma dirección),
   que atiende `UsersController::login()`. Recibe `username` (vale el nombre de usuario o el correo), `password` y, si
   hace falta, `twoFactor`. El usuario y el correo **no distinguen mayúsculas** (10.77.0): la cuenta la busca
   `UserIdentity::resolveByIdentifier()`, que usan también la recuperación de contraseña, el código de un uso y los
   problemas de acceso.
2. Si ya hay una sesión válida y no llega `overwriteSession`, responde que ya hay sesión (error `ACTIVE_SESSION`).
3. Pasa el **freno de intentos** (`OTPRateLimiter`, configurable en `otp_security`): por dirección y por cuenta. La
   respuesta no dice si el usuario existe.
4. Comprueba la contraseña con `password_verify()`. **El código de un uso va en el mismo campo `password`**: si coincide
   con el código vigente del usuario (`OTPHandler`), entra y el código se invalida. El código lo pide
   `user-system-features-generate-otp` y caduca a los `oneUseCodeMinutes` (20 por omisión).
   Esa ruta no envía más de un código cada 45 s ni más de 5 por hora a la misma cuenta, la pidan por su nombre o por su
   correo (`OTPRateLimiter::SEND_MIN_SECONDS_BETWEEN` y `SEND_MAX_PER_HOUR`, fijos; los 45 s son los del botón
   «Reenviar código» de `login.js`): pasado el límite responde igual que un envío, no envía, y lo anota como un fallo
   que cuenta para el freno.
   **Responde antes de enviar**: el código se crea y el correo sale después de cerrar la conexión
   (`PiecesPHP\UserSystem\Authentication\RespondFirst`, con PHP-FPM), para que el tiempo de respuesta no diga si la cuenta
   existe. Igual la recuperación de la contraseña y el código de usuario olvidado o bloqueado. Una prueba que lea el código o
   el correo justo después tiene que esperarlo unos instantes.
5. Si el usuario tiene el segundo factor activo, exige `twoFactor` (el código de la aplicación o uno de seguridad).
6. Rechaza al usuario cuyo tipo ya no es un rol, al que el modo mantenimiento deja fuera, al de una organización
   inactiva y al bloqueado, pendiente o inactivo.
7. Si todo pasa, `UserSessions::issueToken()` abre la fila y firma el token. **La cookie solo se pone si la petición es
   del propio JavaScript** (`X-Requested-With`); el token va además en el cuerpo de la respuesta, para la API.
8. Pone a cero los intentos y lo anota en el registro de accesos (`login_attempts`, que se ve en Registros › Accesos).

«Recordarme» en el formulario solo guarda el nombre de usuario en el navegador: no cambia la sesión.

## El token

- **Firma**: HS256, con `Config::app_key()` (la del llavero `AppKeyring`; si no hay, la de `config.php`). Cambiar la
  clave invalida todas las sesiones.
- **Contenido**: `iat`, `exp` y, con `check_aud_on_auth` encendido (lo de fábrica), un `aud` que lo ata a la dirección
  del cliente y al nombre de la máquina; `data`, cifrado.
- **Vida del token**: el tope `session_ceiling` (365 días por omisión; con 0, sin tope práctico).
- **Vida de la sesión**: la decide la fila. Caduca tras `session_inactivity` sin actividad (31 días por omisión) y nunca
  pasa del tope. La actividad se anota como mucho cada 5 minutos (`UserSessions::ACTIVITY_WRITE_SECONDS`).

## Cómo viaja

- **Cookie**: la pone y la borra el servidor (`SessionCookie`). Siempre `HttpOnly`; `SameSite` y `Secure` salen de
  [`cookies.php`](configuration.md#cookiesphp) (`None` se convierte en `Lax`; `Secure` también se pone solo si el sitio
  va por https). Caduca con el token.
- **Cabecera**: con el nombre de `SessionToken::headerName()`. Si trae valor, **manda sobre la cookie**; vacía, cuenta
  como ausente.
- **Desde otro origen** (modo API): el CORS permite la cabecera con los dos nombres; las credenciales solo se dan al
  propio origen y a los de `cors_credentials_origins`.
- **En el JavaScript**, el nombre llega en `pcsphpGlobals.frontConfigurationsFromBackend.sessionTokenName` (lo lee
  `PiecesPHPSystemUserHelper.sessionTokenName`). El JavaScript del panel no maneja el token: va por la cookie.

## Cada petición

El middleware global de `src/index.php` decide, **en este orden**, si hay sesión. Cualquier fallo deja la petición sin
sesión, sin distinguir por qué:

1. Lee el token (cabecera o cookie).
2. Firma, vigencia, `aud` y la marca global (`SessionToken::isActiveSession()`).
3. Un token caducado solo se renueva si la ruta lo declara con `->renewExpired(true)` (ninguna del framework lo hace),
   si nació después de las marcas y si su fila sigue abierta.
4. Lee el usuario de la base. Si su tipo ya no es un rol, cierra la fila y borra la cookie.
5. La suplantación, si la hay (abajo).
6. La marca del usuario (`sessionsValidFrom`).
7. La fila (`UserSessions::tokenIsValid()`): existe, es suya, abierta y sin caducar.
8. Su organización, en un estado que admite sesión; el usuario, no inactivo.
9. Solo entonces fija el usuario actual (`set_config('current_user')`) y su rol (`Roles::setCurrentRole()`).

Después vienen el modo mantenimiento y los permisos de la ruta:

- **Sin sesión en una ruta con `require_login`**: al JavaScript, un 401 con `{error: 'RESTRICTED_AREA'}`; al navegador,
  la redirección a `users-form-login` con `?next=` (que se valida antes de usarse); en la terminal, un texto.
- **Con sesión, sin el permiso de la ruta**: 403. El permiso es el nombre de la ruta (ver [Permisos](permissions.md)).
- **Con sesión, en la página de acceso**: redirige a `next` o al panel.

En el código, el usuario actual es `getLoggedFrameworkUser()` (`UserDataPackage` o `null`);
`getLoggedFrameworkUserOrFail()` lanza `SessionRequiredException` si no hay.

## Cerrar

| Qué | Ruta | Qué hace |
| :-- | :-- | :-- |
| Salir | `user-sessions-logout` (POST) | Cierra la fila actual (motivo `logout`) y borra la cookie |
| Cerrar una sesión | `user-sessions-close` (POST, `{id}`) | La propia o una ajena sobre la que se tiene autoridad; si es la actual, borra también la cookie |
| Cerrar las demás | `user-sessions-close-others` (POST) | Todas las del usuario menos la actual |
| Extender | `user-sessions-extend` (POST, `{id}`) | Solo root y administrador general; de 1 a 365 días, sin pasar del tope |
| Cerrar todas las de un usuario | `users-revoke-sessions-request` (POST); las propias, `my-space-admin-revoke-my-sessions` | Mueve `sessionsValidFrom` a ahora y cierra sus filas; con un usuario dado de baja responde como uno inexistente y no mueve nada |
| Cerrar todas las de todos | `bin/cli sessions-revoke-all` | Mueve la marca global y cierra todas las filas |

Las filas guardan quién cerró y por qué (`logout`, `closed-by-user`, `closed-by-admin`, `revoke-all-user`,
`revoke-all-global`, `invalid-type`, `password-changed`), y las cerradas o caducadas se purgan a los 30 días. Pasar un usuario a inactivo, o
que dé de baja su cuenta, **cierra sus sesiones** (`UsersModel::closeSessionsIfInactivated()`, con el motivo `revoke-all-user`), porque los archivos protegidos solo miran la sesión; el bloqueo por intentos no las cierra (lo puede provocar un tercero). Desactivar su organización, o dejarlo pendiente o rechazado, la echa o la restringe en la petición siguiente (paso 8), sin cerrar la fila. **Cambiar la contraseña cierra las demás sesiones** de ese usuario: si la cambia él mismo, conserva la actual; si la cambia otro o llega por la recuperación, se cierran todas (`UserSessions::closeAfterPasswordChange()`, que llaman la edición y la recuperación). Las sesiones se ven en Registros ›
Sesiones abiertas y en la ficha de cada usuario.

En el navegador, la dirección de salida va en `<meta name="logout-url">`, y `PiecesPHPSystemUserHelper.logoutOnServer()`
hace el POST.

## Suplantar

Solo root, con `user-impersonation-start` y `user-impersonation-end`. Es una cookie firmada y atada a la sesión de root,
que dura 60 minutos. Mientras dura, el usuario actual es el suplantado, la marca de ese usuario no lo echa y no se
pueden gestionar sesiones.

## El modo mantenimiento

Con `maintenance_mode`, solo entran root y los tipos de `maintenance_allowed_roles`. El acceso, la verificación, el
código de un uso, el estado del segundo factor, los estáticos, salir y la pantalla del modo pasan siempre
(`MaintenanceMode::ALWAYS_ALLOWED`). Se comprueba después
de saber quién es el usuario y antes de los permisos: responde 503 con `Retry-After`. Ver
[El modo mantenimiento](../new-features/maintenance-mode.md).

## La sesión de una app

Para una app móvil que entra una vez y no quiere volver a pedir la contraseña mientras se use (ADR 0092). La web no
cambia.

- **Entrar**: `POST /users/login/` con la cabecera `isExternalLogin: yes`, un tipo de usuario con el acceso externo
  habilitado y el campo `deviceKey`: la clave pública P-256 que la app generó en el almacén seguro del móvil (no
  exportable), en SPKI y base64. La respuesta trae además `refreshToken`, `accessTokenExpiresAt` y
  `accessTokenExpiresIn`. Hace falta la API de usuarios (`API_USERS`, **apagada de fábrica**: enciéndela en
  `src/app/config/constants.php`) y la migración `2026-11-26-sesiones-de-app.sql`
  aplicada; sin la API, o si el llavero de claves no se puede leer, `deviceKey` se ignora y la sesión es la de siempre.
- **El token de acceso**: no lleva `aud` (no se ata a la red, porque un móvil cambia de wifi a datos) y vive
  `session_app_access_lifetime` (una hora de fábrica). El acceso de una app nunca pone la cookie.
- **La fila**: `kind = 'app'`, con la clave del dispositivo. Caduca por `session_app_inactivity` (365 días sin uso de
  fábrica) y `session_app_ceiling` (sin tope de fábrica). Las tres se ajustan en Configuración › Seguridad, bloque
  «Sesiones de aplicaciones móviles».
- **Renovar**: `POST /core/api/users/renew-session/` con `refreshToken`, `timestamp` y `signature`, la firma del
  dispositivo. Cada llave sirve una vez; cada renovación entrega un token nuevo y deja sin valor el anterior. Si la
  respuesta se pierde, repetir con la misma llave devuelve la que no llegó, con un token de acceso nuevo (el del intento
  perdido deja de valer). Cada intento firma con un `timestamp` nuevo y estrictamente mayor que el anterior: repetir el
  mismo responde `409 RETRY`. Presentar una llave más vieja, con la firma buena, cierra la sesión; una firma mala o una
  llave desconocida responden `401 REAUTH_REQUIRED` sin cerrar nada. Un acceso nuevo con la misma `deviceKey` cierra las
  sesiones de app abiertas de ese usuario con esa clave. El contrato completo, con cada respuesta y el orden de las
  comprobaciones, está en la documentación de la API.
- **Qué la cierra**: lo mismo que a una sesión web (cerrarla desde el panel, revocar las sesiones del usuario o todas,
  cambiar la contraseña desde otro sitio, desactivar el usuario o su organización) y, además, **cambiar la clave de la
  aplicación**. Que el tipo de usuario pierda el acceso externo impide renovar; el token de acceso ya entregado sigue
  valiendo hasta que caduca.
- **Durante el mantenimiento** la renovación espera: responde `503` y la app conserva su llave y vuelve a intentarlo
  después.
- **Un caso que no las cierra**: el PRIMER arranque de una instalación con la clave de relleno genera la clave de verdad
  sin cerrar las sesiones de app (`Config::first_boot_keyring()`); la clave de relleno ya es pública y el panel avisa de
  ella, así que no debería haber ninguna.
- **En el panel**, las listas de sesiones marcan las de app con «App» y la huella corta de su clave.

## Dónde engancharse

- **Configuración**: `session_token_name`, `session_inactivity`, `session_ceiling`, `session_minimum_date`,
  `otp_security`, `check_aud_on_auth`, `cors_credentials_origins`, `control_access_login` y `maintenance_*`.
- **Por ruta**: `->renewExpired(true)`.
- **Una zona con su propio acceso**: `SessionTokenIsolated` (ver [Despliegue](general.md#consumir-el-framework-sin-el-panel-headless)).
- **No hay eventos** de entrada, salida ni sesión: lo que pasa queda en los registros (el Registro de actividad y
  Registros › Accesos), no en un evento al que suscribirse.
