---
titulo: Configuración del sistema
rutas: [configurations-system-security, configurations-system-backups, configurations-system-routes, api-keys-admin-list]
---

# Configuración del sistema

Opciones de seguridad, respaldos, permisos y claves de API. Se llega por el botón de engranajes de la barra superior,
**«Configuración del sistema» › «Sistema»**, y la pantalla por su nombre.

## Seguridad
<!-- ve: configurations-system-security -->

Entra por **«Seguridad»**. Reúne las opciones de seguridad de la plataforma. Al final, **«Cancelar»** o
**«Guardar»**.

![Seguridad](img/configurations-system-security.webp)

| Campo | Obligatorio | Para qué |
| --- | --- | --- |
| Usar IP del usuario para encriptar el token de sesión | No | La sesión queda atada a la dirección IP desde la que se inició. Si la IP del usuario cambia (por ejemplo, al pasar del wifi a los datos móviles), tendrá que volver a iniciar sesión. |
| Ocultar en el panel el aviso de app_key de relleno | No | El aviso aparece cuando la llave que cifra los datos (app_key) sigue siendo la de ejemplo que trae la instalación. Ocúltalo solo si sabes por qué se mantiene así. |
| Días sin actividad que cierran la sesión | Sí | Cuántos días sin actividad cierran la sesión. Con 0 no caduca por inactividad. |
| Días desde que se abrió que la cierran (tope) | Sí | Cuántos días, contados desde que se abrió, cierran la sesión. Con 0 no hay tope. |

### Proxies de confianza

Solo la ve root. Hace falta si la plataforma está detrás de un intermediario (un proxy, un balanceador o una red de
distribución como Cloudflare): sin ella, todas las visitas llegan con la IP de ese intermediario, y los frenos del
acceso frenarían a todos a la vez. Con la lista vacía, la plataforma usa la IP de la conexión, como siempre.

La sección enseña qué ve la plataforma ahora: **«IP de la conexión (REMOTE_ADDR)»**, lo que traen las cabeceras
`X-Forwarded-For` y `X-Real-IP` («(no llega)» si no vienen) y la **«IP del visitante que usa la plataforma»**. Si la
conexión llega desde una dirección privada o local con `X-Forwarded-For` y la lista está vacía, un aviso lo dice encima:
hay un intermediario y la plataforma todavía no lo conoce.

Cómo obtener la lista:

- **El intermediario está en la misma máquina** (por ejemplo, un nginx delante de Apache, como suele montar HestiaCP): entra al panel y
  mira la «IP de la conexión»; si es la del servidor o `127.0.0.1`/`::1` y `X-Forwarded-For` trae otra, pulsa
  **«Añadir esta IP a la lista»** y después **«Guardar»**. El botón solo se activa si la petición llega con
  `X-Forwarded-For`; si la IP de la conexión es pública, pide confirmación, porque podría ser la tuya y no la del
  intermediario.
- **Una red de distribución (CDN)**: sus rangos de IP los publica el proveedor (Cloudflare, en `cloudflare.com/ips`).
  Copia cada rango en una línea.
- **Un balanceador o un proxy de tu proveedor**: pídele sus IP o rangos.

Una IP o un rango CIDR por línea. No se admite un rango que abarque todas las direcciones (`0.0.0.0/0`, `::/0`): así
cualquiera podría inventar su IP. Con «Usar IP del usuario para encriptar el token de sesión» activa, cambiar la lista
cierra una vez la sesión de quien entra por los proxies que añadas o quites. Para vaciar la lista, borra todas las líneas
y guarda.

## Respaldos
<!-- ve: configurations-system-backups -->

Entra por **«Respaldos»**. Define cada cuánto se respalda la base de datos, cuántos respaldos se guardan y qué tablas
salen sin sus filas. Al final, **«Cancelar»** o **«Guardar»**.

![Respaldos](img/configurations-system-backups.webp)

La pantalla calcula, con la política guardada, cuántos respaldos se conservarían y cuántos se borrarían. Los archivos
que no escribió el sistema no se tocan nunca.

| Campo | Obligatorio | Para qué |
| --- | --- | --- |
| Respaldar la base de datos automáticamente | No | Apagado, no se hace ningún respaldo nuevo y tampoco se borra ninguno. |
| Cada cuántos minutos | Sí | El respaldo sale cuando el último ya tiene esta edad; 1440 es un día (de 60 a 10080). |
| Guardar los últimos | Sí | Los más recientes, siempre (de 1 a 1000). |
| Borrar los respaldos que sobran | No | Solo se borra tras un respaldo correcto, y solo lo que escribió el sistema. Apagado, se guardan todos. |
| Un respaldo al día, durante | Sí | Días con respaldo que se conservan; 0 apaga este nivel. |
| Uno a la semana, durante | Sí | Semanas con respaldo que se conservan; 0 apaga este nivel. |
| Uno al mes, durante | Sí | Meses con respaldo que se conservan; 0 apaga este nivel. |
| Tablas que salen sin sus filas | No | Una casilla por tabla. |

!!! warning "Tablas sin sus filas"
    La tabla se guarda con su estructura, pero vacía: al restaurar, sus datos NO vuelven. Sirve para no sacar datos
    sensibles del servidor.

## Rutas y permisos
<!-- ve: configurations-system-routes -->

Entra por **«Rutas y permisos»**. Es una tabla de consulta: qué rutas existen y qué tipos de usuario pueden usar cada
una. Tiene las columnas **Nombre**, **Ruta**, **Controlador** y **Roles con acceso**.

![Rutas y permisos](img/configurations-system-routes.webp)

## Claves de API
<!-- ve: api-keys-admin-list -->

Entra por **«Claves de API»**. Una clave de API deja que un programa externo use, en nombre de una persona, las
herramientas de la plataforma que esa persona le haya concedido; nunca puede más de lo que esa persona puede hacer en el
panel. Aquí ves las claves que existen y quién puede crearlas y con qué herramientas, que lo decide root. La pantalla tiene dos
pestañas: **«Claves»** y **«Qué puede cada tipo»**.

![Claves de API](img/api-keys-admin-list.webp)

### Claves

Es la tabla de las claves. Root ve todas; el resto de usuarios ve las suyas (marcadas con **«Tuya»**) y las de los
usuarios de rango inferior al suyo. El buscador (**«Nombre, dueño o herramienta»**) encuentra las herramientas por su nombre interno (por ejemplo,
`publications_search`), no por el título que se ve en la tabla. Las columnas son **N.º y
nombre**, **Dueño**, **Herramientas**, **Estado**, **Caducidad**, **Último uso**, **Creada** y **Acciones**.

El **estado** de una clave es **«Viva»**, **«Caducada»** o **«Revocada»**. Una clave que no caduca se muestra como
**«Sin caducidad»**, y una que nunca se usó, como **«Nunca»** en **«Último uso»**.

En **«Acciones»**:

- **«Actividad»** abre la ventana **«Actividad de la clave»**: arriba, cuántas llamadas lleva en el minuto y en el día
  frente a su tope, y debajo la lista de lo que pasó con la clave, con su **Fecha** y **Qué pasó**. Si no hay nada
  anotado, dice **«Esta clave no tiene actividad anotada.»**. **«Cerrar»** vuelve a la tabla.
- **«Revocar»** (solo en las claves vivas) pide confirmación: el programa que use la clave deja de tener acceso y no se
  puede deshacer.

!!! note "La clave solo se ve entera al crearla"
    Aquí nunca se muestra el secreto de una clave, solo su nombre y su dueño. Quien la creó la vio una sola vez, en el
    momento de crearla.

### Qué puede cada tipo

Es la política: para cada tipo de usuario, un interruptor **«Puede crear claves»** y una casilla por cada herramienta que
ese tipo puede concederle a una clave. Una herramienta que el tipo no puede usar por sus permisos aparece apagada, con la
nota **«su tipo no tiene permiso para esta herramienta»**.

La política la decide root. El administrador general la ve en solo lectura, con un aviso que lo dice, y sigue pudiendo ver la
actividad de las claves y revocarlas.

- Mientras no se guarde nada, la pantalla avisa con **«Sin guardar: rige lo de fábrica.»**: solo root crea claves,
  y cada tipo puede llevar las herramientas que le dan sus permisos. Lo marcado es lo que concede hoy la fábrica.
- **«Guardar»** deja la política como la ves. Antes de guardar, si el cambio hace que alguna clave viva pierda
  herramientas, la pantalla lo enseña (**«Claves que pierden herramientas»**) y hay que confirmarlo con
  **«Guardar igualmente»**. Endurecer la política apaga lo ya emitido sin revocarlo: la clave sigue ahí, pero ya no puede
  usar lo que se quitó.
- **«Volver a lo de fábrica»** borra la política guardada, con confirmación, y cada tipo vuelve a poder lo que le dan sus
  permisos. Solo aparece si hay una política guardada, y solo para root.

Si la política la fija la configuración del servidor de esta instalación, la pestaña solo se puede consultar y lo dice
con un aviso.

Cada persona crea sus propias claves desde **«Seguridad»** de su cuenta; está explicado en el capítulo **Tu perfil**.
