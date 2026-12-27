# PiecesPHP Framework

## Configuración de entorno

- Requerimientos
    - PiecesPHP
    - **PHP 8.5** (`>=8.5 <8.6`) — **el que sirve la web Y el que ejecuta `composer`**
    - Composer
    - NodeJS 22.x LTS con FNM
    - NPM
    - Gulp CLI

### Actualizar repositorios
```bash
sudo apt update && sudo apt upgrade -y
```

### Instalación de dependencias de desarrollo

#### Composer

- Mediante apt:
```bash
#Instalar
sudo apt install -y composer
#Verificar versión
composer --version
```
- Mediante descarga:
```bash
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
php composer-setup.php
php -r "unlink('composer-setup.php');"
sudo mv composer.phar /usr/local/bin/composer
```

#### NodeJS (v22.12.0) y NPM
```bash
#Instalar FNM
cd ~
curl -fsSL https://fnm.vercel.app/install | bash
source ~/.bashrc
#Instalar Node
fnm install 22.12.0
fnm use 22.12.0
#Verificar versiones
node --version
npm --version
## Aplicar medidas de seguridad a entorno Node
npm config set ignore-scripts true --global
npm config get ignore-scripts
```

#### Gulp CLI y Typescript
```bash
sudo npm install -g gulp-cli typescript
gulp --version
tsc --version
```

### El entorno: local o producción

Cada instalación dice si es de desarrollo o de producción en un archivo que **no se versiona**:

```bash
cp src/app/config/environment.example.php src/app/config/environment.php
```

y dentro, `return 'local';` en tu máquina de desarrollo o `return 'production';` en un servidor.

- **Sin ese archivo, la instalación funciona como producción.** Es lo seguro: un servidor nunca enseña trazas completas
  por olvido. Pero en tu máquina de desarrollo significa que `src/app/config/database.php` elige las credenciales de
  producción y seguramente no conecta.
- «Local» no depende del nombre con que se visita el sitio (`localhost`, `*.localhost`): lo decide solo este archivo.
- Qué cambia en local: se enseñan los errores completos, las deprecaciones abortan y se puede depurar el SQL de los
  listados.
- En la terminal, `bin/cli` sigue siendo local con `--local`.
- Si falta el archivo, root lo ve en «Avisos del sistema».

### El alta pública de usuarios por API

`POST /core/api/users/register/` es el alta que usa una aplicación externa (móvil, sitio propio) para registrar a
alguien. No pide autenticación. Quién aprueba cada cuenta está en la tabla.

Admite dos formas:

| Caso | Qué se manda | Qué pasa |
| :-- | :-- | :-- |
| Un usuario general se une a una organización existente | `organizationID` (cifrado) | Queda en esa organización. Si ya está aprobada, él también; si no, se aprueba con ella |
| Un administrador de organización se une a una existente | `organizationID` y `userType` (cifrados) | Queda pendiente hasta que lo apruebe un administrador o el encargado de esa organización, en Aprobaciones (desde la 10.86.6) |
| Crea su organización | `organizationID=NONE` y `organizationName` | Se crea la organización, el usuario queda como **su administrador**, y las dos cosas nacen pendientes de aprobación |

**Al actualizar a la 10.86.6**, las cuentas que ya existen no cambian. Esta consulta, que solo lee, enseña los
administradores de organización activos que no son su encargado. También salen los que creó un administrador desde el panel:

```sql
SELECT u.id, u.username, o.name FROM pcsphp_users u JOIN organizations_elements o ON o.id = u.organization
WHERE u.type = 12 AND u.status = 1
  AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(o.meta, '$.administrator')), '') <> CAST(u.id AS CHAR);
```

Cómo está montado, por si lo tocas:

- el alta de la organización **no se hace fabricando una petición HTTP**: `OrganizationsController::createOrganization(array $valores)`
  es el único camino, y la pantalla del panel llama exactamente al mismo método. Si mañana cambia el alta, cambia para
  los dos;
- si la organización no se puede crear, **el usuario tampoco**, y si el usuario falla después, la organización recién
  creada se retira. Nunca queda una mitad;
- el NIT de una organización creada así es un marcador `SIN_INFORMACION_…`, por constante
  (`OrganizationMapper::NIT_WITHOUT_INFORMATION_PREFIX`). No puede ir vacío: el mapper trata el NIT como único y la
  segunda organización sin NIT sería rechazada como duplicada;
- la organización global (`OrganizationMapper::INITIAL_ID_GLOBAL`, `-10`) **no es el comodín de «no hay organización»**:
  solo es el valor por defecto de los tipos de usuario que no requieren organización.

La documentación para quien consume la API, con los parámetros exactos y el ejemplo, está en la documentación de la API, que se publica aparte: su fuente es `source-docs/api/openapi.json` (OpenAPI 3.1, que también se puede importar en Postman o Insomnia) y la página de usuarios, `source-docs/api/docs/usuarios.md`, se genera desde ella con `bin/api-docs`.

### Consumir el framework sin el panel (headless)

Una aplicación propia —móvil, un sitio aparte, otro backend— puede usar el framework sin su panel. Esto es lo que tiene
que saber quien la escriba:

**1. Entrar.** `POST /users/login/` devuelve un **token** y, hoy, un paquete `userData` con los datos del usuario.

**2. Mandar el token en cada petición**, en la cabecera `JWTAuth` (también vale una cookie con ese mismo nombre; si
llegan las dos, manda la cabecera). **Ese nombre es configurable por instalación**, así que no lo escribas fijo en tu
aplicación: pídelo o hazlo ajustable.

**3. Qué lleva el token y qué NO.** Lleva el identificador del usuario, las fechas y, si está activo, un candado que lo
ata a su cliente. **No lleva el tipo de usuario**: lo que alguien ES —tipo, estado, organización— se lee en el servidor
en cada petición. No decidas permisos en tu aplicación con el contenido del token.

**4. Caducidad.** La manda la fila de la sesión en el servidor, no el token. Por omisión, la sesión se cierra tras
**31 días sin actividad** (cada uso corre la caducidad) y, pase lo que pase, a los **365 días** de abrirse. Las dos
cosas se configuran en Configuración › Seguridad, en días (0 a 365); en la configuración son `session_inactivity` y
`session_ceiling`, en segundos. **Con 0 no caducan**: sirve para aplicaciones que trabajan sin conexión y sincronizan al volver. Una app móvil que entra con la clave de su dispositivo tiene su propia sesión, con su vida aparte (bloque «Sesiones de aplicaciones móviles» de la misma pantalla) y renovación sin volver a pedir la contraseña: ver «La sesión del panel», «La sesión de una app». Toda sesión se puede
cerrar desde «Mis sesiones» o por un administrador. Un token caducado deja de valer; el candado por cliente, si está activo, se
calcula con la dirección del visitante y el nombre de la máquina, así que **un cambio de nombre del servidor invalida
las sesiones**.

**5. Peticiones desde otro dominio.** El servidor permite la cabecera de la sesión con el nombre configurado. Si
cambias ese nombre, cámbialo también donde corresponda en tu cliente.

**6. Zonas con su propia capa de acceso.** Si tu aplicación necesita una sesión que no es la de los usuarios del panel
—una zona pública con su propio acceso—, existe `PiecesPHP\Core\SessionTokenIsolated` y su pareja en el navegador. Lee
antes lo que garantiza y lo que no: su aislamiento es **del canal**, no criptográfico, salvo que le pases una clave
propia.

**7. Lo que NO debes dar por estable:** el contenido del paquete `userData` del login. Hoy lleva nueve campos
(`UsersController::LOGIN_USER_DATA_FIELDS`: `id`, `username`, `email`, `firstname`, `secondname`, `firstLastname`,
`secondLastname`, `type` y `organization`) más `misc` (el avatar y las meta-propiedades del usuario); el panel no lee
ninguno salvo el identificador, y está previsto adelgazarlo. Si necesitas datos del usuario, pídelos al
servidor. Un campo no viaja si lo deja fuera cualquiera de las dos capas: esa lista, que dice
qué entra, y `UsersModel::HIDDEN_FIELDS`, que dice qué no sale nunca del modelo (`password`, `meta`, `failedAttempts`,
`sessionsValidFrom`).

### Correo en desarrollo

**Lo que decide si un correo sale es «Entrega del correo»**: Configuración › Sistema › Servidor de correo, apartado «Entrega
del correo y sumidero de pruebas» (la opción `mail_delivery`, que resuelve `PiecesPHP\Core\Email\MailDelivery`). Tres
valores:

| Valor | Qué hace |
| :-- | :-- |
| **Según el entorno** — de fábrica | Retiene si la instalación es `local` y envía si es `production`. **Sin `src/app/config/environment.php`, retiene** |
| **Retenido** | Ningún correo sale de la máquina, sea cual sea el entorno |
| **Real** | El correo sale por el SMTP configurado en la misma pantalla |

**Retenido** significa: el correo va al **servidor de pruebas** de la misma pantalla (`127.0.0.1:1025` de fábrica, sin
autenticación ni cifrado); si no escucha, se guarda como archivo `.eml` en `src/app/logs/mail-outbox/` y el envío no
cuenta como fallo; y nunca cae al correo del sistema (`mail()` o `sendmail`). Cada correo lleva la cabecera `X-Tags` con
el nombre de la instalación, para distinguir varios clones en el mismo servidor de pruebas. Root ve en «Avisos del
sistema» `mail-sin-declarar` (no hay `environment.php`), `mail-retenido-en-produccion` y `mail-real-en-local`.

Para comprobar el correo sin salir del panel, root tiene **Probar conexión** y **Enviar correo de prueba** en
Configuración › Sistema › Servidor de correo. Desde la terminal, `bin/cli mail-doctor` diagnostica sin conectar (el entorno,
la entrega declarada y la que se aplica, si el servidor de pruebas responde, el buzón en disco), y
`bin/cli mail-doctor smtp=yes` comprueba además que el SMTP configurado contesta, sin enviar nada.

**El servidor de pruebas** que usamos es [Mailpit](https://mailpit.axllent.org/): acepta todo por SMTP y lo enseña en una
web, sin entregarlo. Se instala como dice su documentación, y se arranca así:

```bash
mailpit --listen 127.0.0.1:8025 --smtp 127.0.0.1:1025 --disable-version-check
```

La web queda en <http://127.0.0.1:8025>. **`--disable-version-check` no es opcional**: las suites de correo del framework
paran sin él, porque un entorno de pruebas no debe salir a la red. Para comprobar que un correo llega de verdad a un
buzón externo (entregabilidad, SPF, DKIM) hace falta un envío real, con «Real» y un destinatario de pruebas.

### El nombre de la sesión

La sesión viaja en una cabecera y una cookie que se llaman, por omisión, `JWTAuth`. **Dos instalaciones del framework en
el mismo dominio se pisan la sesión** si las dos usan ese nombre: entrar en una saca de la otra. Para darle a la tuya
un nombre propio:

```bash
bin/cli session-name                 # propone uno derivado de la carpeta (p. ej. Pcs_miproyecto); no escribe
bin/cli session-name escribir=yes    # lo fija en src/app/config/config.php
bin/cli session-name nombre=MiAuth escribir=yes
```

La orden escribe `$config['session_token_name'] = '…';` en lugar de la línea comentada de la sección «Seguridad» de
`config.php`, que también puedes editar a mano. Solo letras, dígitos y guion bajo, hasta 64 caracteres: **un guion no
vale**, porque PHP lo convierte al leer la cabecera. **Cambiarlo cierra todas las sesiones abiertas**: todo el mundo
vuelve a entrar. **Y cambia la cabecera que tiene que mandar cada cliente externo de la API** (una aplicación aparte,
otro origen): si manda `JWTAuth` y la instalación se llama de otro modo, se queda sin sesión. Avísales antes.

### Rutas mal escritas

El patrón de cada ruta se comprueba **al registrarla**:

- en tu máquina de desarrollo, el arranque falla en el acto y te dice la ruta, el patrón, lo que FastRoute no entendió y
  el archivo y la línea donde la declaraste;
- en producción, la aplicación no se cae: esa ruta se descarta (responde 404), el error va al log y root ve el aviso en
  «Avisos del sistema» y en `bin/cli system-alerts`.

Antes de subir nada, `bin/check-routes`: analiza los patrones ya montados con el prefijo de su grupo, que es lo que la
comprobación anterior no puede ver, y funciona aunque la aplicación no arranque.

### Errores internos: el código de referencia

Cada error que se registra en el log recibe un **código de referencia**, por ejemplo `ERR-20260919-A1B2C3` (la fecha y
seis caracteres al azar).

- **En producción**, una excepción que nadie captura responde con estado 500 y **solo** un mensaje genérico con el
  código: «Ocurrió un error interno. Si lo reporta, indique la referencia ERR-…». Ni el mensaje de la excepción, ni el
  archivo, ni la línea, ni la traza. En JSON: `{"success": false, "message": "…", "reference": "ERR-…"}`.
- **En local** se ve todo, como siempre, y además la referencia.
- **Para encontrar el error:** en el panel, **Registros › Errores**, escribe la referencia en el buscador (o abre
  `?tab=errors&ref=ERR-…`); solo root. O búscalo a mano en `src/app/logs/error.log.jsonl` (y en el `error.log.json` de antes de la 9; campo `reference`) o en
  `src/app/logs/error.plain.log` (`[ref ERR-…]`):

  ```bash
  grep -n "ERR-20260919-A1B2C3" src/app/logs/error.plain.log
  ```

- **En tu código:** `log_exception($e)` devuelve el código. Úsalo cuando captures una excepción interna y tengas que
  responder algo al usuario:

  ```php
  try {
      $mapper->save();
  } catch (\Throwable $e) {
      $reference = log_exception($e);
      $result->setMessage(\PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler::genericMessage($reference));
  }
  ```

  Nunca `setMessage($e->getMessage())` con una excepción interna: enseña detalles de la base o del servidor.

### Desplegar PiecesPHP

#### Paso 1: Definir variables útiles

```bash
#Variable con la carpeta del proyecto, si no existe debe crearse antes
export FOLDER="/var/www/html/pcsphp_project"
mkdir -p $FOLDER
```

O, en caso de que se quiera hacer en el directorio actual (donde está abierta la terminal):

```bash
export FOLDER=$(pwd)
```

#### Paso 2: Descargar y descomprimir

```bash
cd $FOLDER
wget https://github.com/vmorantes/piecesphp/archive/refs/heads/last-stable.zip
unzip last-stable.zip -d . && rm last-stable.zip
```

#### Paso 3: Mover a la raíz, eliminar archivos innecesarios y ajustar permisos

Nota: En la eliminación se obtendrá una advertencia por los meta archivos . y .., no es importante.

##### Mover

```bash
find . -depth -type d -name * -execdir mv {} tmp \;
sudo mv ./tmp/{*,.*} ./;
```
##### Eliminar y Ajustar Permisos

```bash
sudo rm -Rf tmp CHANGELOG.md README.md TODO TODO.md guides source-docs LICENSE;
# Ejecuta la utilidad de ajuste de permisos y propiedad
# (www-data: el grupo de tu servidor web. Con --check, antes, solo dice qué cambiaría; en un servidor lo lanza root desde fuera del sitio: ver la guía)
bash permissions-and-property.sh --web-group=www-data;
```

!!! info
    **Permisos:** Para información sobre permisos ver la [Guía de Permisos y Propiedad](./permissions.md).

#### Paso 4: Composer y Gulp

```bash
#Instalar gulp para desarrollo
cd $FOLDER
rm -Rf node_modules package-lock* ##Si hay algún proyecto NPM desplegado ya
npm cache clean --force ##Para actualizar los repositorios
npm install ##NO USAR sudo

#Instalar paquetes de composer
cd $FOLDER/src
composer install ##NO USAR sudo
```

!!! danger "Composer usa el PHP del PATH, no el de la web"
    `composer` es un guion PHP: corre con **el `php` que encuentre en el PATH**, que no tiene
    por qué ser el que sirve Apache. Y **no te va a avisar**: `src/composer.json` fija
    `config.platform.php` en `8.5.0`, así que Composer resuelve las dependencias como si el PHP
    fuera 8.5.0 aunque lo ejecute uno más viejo.

    El fallo aparece después: `vendor/composer/platform_check.php` detiene la aplicación si el
    PHP que la ejecuta está por debajo de 8.5. Ejecuta Composer con el binario correcto y
    comprueba los dos:

    ```bash
    php8.5 /usr/bin/composer install     # o la ruta donde esté el composer.phar
    php -v && php8.5 -v                  # el del PATH y el que quieres
    ```

    **Son dos versiones distintas que comprobar**: la que ejecuta `composer` y la que sirve
    la web (`php-fpm<version> -v`). Que una esté bien no dice nada de la otra.

##### Actualización de NPM (solo en caso de errores)
```bash
#Para actualizar dependencias
npm install -g npm-check-updates
ncu -u
npm install
```

#### Paso 5: La base de datos y el primer acceso

Ningún script crea la base: la creas tú en MySQL o MariaDB, con un usuario propio, y le cargas los scripts de
`databases/` **en este orden**. Usa el cliente de la terminal: `piecesphp_functions.sql` cambia el delimitador
(`DELIMITER`), y no todos los programas gráficos lo entienden.

```bash
# La base y su usuario (cambia el nombre, el usuario y la contraseña)
sudo mysql -e "CREATE DATABASE pcsphp_project CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;"
sudo mysql -e "CREATE USER 'pcsphp_user'@'localhost' IDENTIFIED BY 'una-contraseña-larga';"
sudo mysql -e "GRANT ALL PRIVILEGES ON pcsphp_project.* TO 'pcsphp_user'@'localhost';"

# Los scripts, en este orden
cd $FOLDER/databases
mysql -u pcsphp_user -p pcsphp_project < piecesphp_structure.sql   # las tablas
mysql -u pcsphp_user -p pcsphp_project < piecesphp_data.sql        # los datos de fábrica
mysql -u pcsphp_user -p pcsphp_project < piecesphp_views.sql       # las vistas (necesitan las tablas)
mysql -u pcsphp_user -p pcsphp_project < piecesphp_functions.sql   # la función que usa el registro de eventos
```

- **Los cuatro hacen falta.** La función de `piecesphp_functions.sql` la usa el registro de eventos del panel. Si el
  servidor la rechaza porque tiene activo el registro binario (el error 1418 de MySQL), pídele a quien administra el
  servidor que la cargue, o que active `log_bin_trust_function_creators`.
- **`locations/locations.sql` es opcional**: sustituye las ubicaciones de fábrica (vacía esas tablas antes de
  insertar), así que se carga después de `piecesphp_data.sql`, nunca antes.
- **`actualizaciones/` no se carga en una instalación nueva**: son los cambios para instalaciones que ya existían. Los
  scripts de la raíz ya traen la estructura al día.

Después, la conexión. En `src/app/config/database.php` hay dos bloques: el de `is_local()` (la instalación declarada
`local` en el paso 7) y el de producción. Pon tus datos en el que corresponda:

```php
$config['database']['default']['driver'] = 'mysql';
$config['database']['default']['db'] = 'pcsphp_project';     // el nombre de la base
$config['database']['default']['user'] = 'pcsphp_user';
$config['database']['default']['password'] = 'una-contraseña-larga';
$config['database']['default']['host'] = 'localhost';
$config['database']['default']['charset'] = 'utf8mb4';
```

!!! danger "Los usuarios de fábrica tienen contraseñas públicas"
    `piecesphp_data.sql` crea `root` (súper administrador), `admin-general` y `org-admin`, y sus contraseñas cifradas
    están en un archivo público. **Antes de que la instalación sea accesible desde fuera, pon una contraseña propia a
    los tres.** Para la primera, la de `root`, que es con la que entras al panel por primera vez, genera su cifrado
    con PHP y guárdalo en la base:

    ```bash
    php8.5 -r 'echo password_hash($argv[1], PASSWORD_DEFAULT), PHP_EOL;' 'tu-contraseña-de-root'
    mysql -u pcsphp_user -p pcsphp_project -e "UPDATE pcsphp_users SET password = '<el resultado anterior>' WHERE username = 'root';"
    ```

    Entra al panel (la dirección `admin/` de tu sitio) con el usuario `root` y esa contraseña. Desde la `10.86.2`,
    `admin-general`, `org-admin` y los demás usuarios de ejemplo nacen **desactivados**: si vas a usar alguno, ponle
    contraseña propia desde **Usuarios** en el panel antes de activarlo. Una instalación anterior los conserva activos:
    cámbiales la contraseña o desactívalos. El
    usuario `system` no inicia sesión: no hace falta tocarlo.

#### Paso 6: Activación de módulos apache necesarios
```bash
sudo a2enmod rewrite headers ssl
sudo systemctl restart apache2
```

#### Paso 7: Declarar el entorno y comprobar la instalación

`src/vendor/` y `src/app/config/environment.php` no vienen con el framework: el primero lo crea `composer install`
(paso 4) y el segundo lo creas tú a partir del ejemplo. Sin `environment.php`, la instalación no está declarada y el
correo se retiene (ver [Correo en desarrollo](#correo-en-desarrollo)).

```bash
cd $FOLDER/src/app/config
cp environment.example.php environment.php   # y edítalo: local o producción

cd $FOLDER
bin/check-routes              # las rutas: funciona aunque la aplicación no arranque
bin/cli verify-integrity      # la integridad estructural
bin/cli gates                 # las suites de prueba, solo en una instalación declarada `local`
```

En un clon, `verify-integrity` y `gates` dicen **«[NO APLICA EN LA DISTRIBUCIÓN]»** en las comprobaciones que dependen
de herramientas del repositorio de desarrollo del framework, que no viajan; el resultado final dice cuántas no se
hicieron. Es lo esperado: lo que sí se comprueba es tu código.

Si trabajas con agentes, activa además el control de los commits que trae `.agents/`:

```bash
git config core.hooksPath .agents/scripts/git-hooks
```

#### Más información
- Durante el desarrollo se recomiendo el uso de las siguientes tareas de gulp (para más información, [clic aquí](./gulp.md)):
    - init-project
    - init-project:watch
- Base de datos: el paso 5, [La base de datos y el primer acceso](#paso-5-la-base-de-datos-y-el-primer-acceso).
- Otras cosas:
    - En el archivo `src/app/config/constants.php` se pueden activar/desactivar algunas características integradas.

## Despliegue de PiecesPHP (Ubuntu 26.04 LTS)

!!! note "PHP: Ubuntu 26.04 trae la versión que hace falta"
    El piso es **PHP 8.5** y el techo, **8.6**, y Ubuntu 26.04 LTS trae **8.5** en sus
    repositorios oficiales: no hace falta ningún repositorio adicional. Las extensiones que
    declara `src/composer.json`:

    ```bash
    sudo apt update
    sudo apt install -y php8.5-cli php8.5-{xml,mbstring,gd,curl,zip,mysql,sqlite3}
    ```

    En Ubuntu, `ctype`, `fileinfo` y `pdo` vienen con `php8.5-common`; `xml`, `dom` y `simplexml`, con
    `php8.5-xml`; `mysqli` y `pdo_mysql`, con `php8.5-mysql`; `sqlite3` y `pdo_sqlite`, con `php8.5-sqlite3`; y
    `date`, `json`, `openssl`, `session`, `zlib` y OPcache están compiladas en el propio PHP. Para Apache,
    `libapache2-mod-php8.5` (`mod_php`) o `php8.5-fpm` con `proxy_fcgi` y `mpm_event`, que rinde más. Compruébalo
    con `php8.5 -m` y, desde `src/`, con `composer check-platform-reqs`.

    **El rango lo declara `require.php` de `src/composer.json` — `">=8.5 <8.6"` — y ésa es la
    única fuente.** `vendor/composer/platform_check.php` comprueba en cada arranque **solo el
    piso** (`PHP_VERSION_ID >= 80500`): un despliegue con 8.4 no arranca.

    **El techo no se comprueba al arrancar**: una instalación que pase a 8.6 arrancaría sin
    aviso. 8.6 no está probado: no lo uses mientras no se pruebe. (Además, `src/composer.json`
    fija `config.platform.php` en `8.5.0`: Composer resuelve como si el PHP fuera 8.5.0 sea cual
    sea el que lo ejecuta.)

## Notas adicionales
- La base de datos, su orden de carga y el primer acceso: el paso 5 de [Desplegar PiecesPHP](#desplegar-piecesphp).
- Puedes activar/desactivar características en `src/app/config/constants.php`.
