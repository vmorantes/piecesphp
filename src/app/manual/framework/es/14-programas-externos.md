---
titulo: Programas externos y claves de API
rutas: [my-space-admin-user-security, api-keys-admin-list]
---

# Programas externos y claves de API

Un programa externo, como un asistente de IA o una automatización, puede usar la plataforma en tu nombre si le das una **clave de API**.

## Qué es una clave

Una clave es como una contraseña hecha para un solo programa:

- **Actúa en tu nombre.** Nunca puede más de lo que tú puedes hacer en el panel. Si pierdes un permiso, la clave también.
- **Solo usa las herramientas que le marques** al crearla: buscar publicaciones, consultar un listado, crear un registro…
- **Caduca** el día que elijas, y puedes anularla antes.
- Lo que el programa haga con ella queda hecho a tu nombre.

Haz una clave para cada programa. Así, si una se pierde, anulas esa y los demás siguen funcionando.

## Crear una clave
<!-- ve: my-space-admin-user-security -->

En el menú de tu nombre, arriba a la derecha, elige **«Seguridad»** y abre la pestaña **«Claves de API»**. Si no te sale, tu tipo
de usuario no puede crear claves: qué tipos pueden lo decide quien administra la plataforma. A quien administra las claves, o ya tiene
alguna, le sale aunque no pueda crear, y se lo dice. Tampoco aparece mientras alguien te suplanta.

![Tus claves de API](img/my-space-admin-user-security-claves.webp)

1. **«Nombre»**: para qué es, por ejemplo «Informe semanal».
2. **«Herramientas»**: marca las que el programa necesita, y ninguna más. Solo salen las que tu tipo de usuario puede dar. Las que
   cambian datos llevan la etiqueta **«Escribe»**: el programa crea, edita o elimina **en el acto, sin pedirte confirmación**.
3. **«Caduca el»**: es obligatoria. Los botones **«30 días»**, **«1 año»** y **«50 años»** la rellenan por ti.
4. **«Tu contraseña»** o, si tienes la verificación en dos pasos activa, el **«Código de tu app de doble factor o código de seguridad»**:
   confirma que eres tú. Si te equivocas, el sistema lo dice y no crea nada.
5. Pulsa **«Crear clave»**.

## Copiar la clave y conectar el programa
<!-- ve: my-space-admin-user-security -->

Al crearla se abre la ventana **«Tu clave de API»**, con tres datos:

| Dato | Para qué |
| --- | --- |
| Clave | Es el secreto. Pulsa **«Copiar»** y guárdalo en un lugar seguro. |
| Dirección (POST) | La dirección de la plataforma que el programa tiene que llamar. |
| Cabecera | Cómo tiene que enviar la clave: `Authorization: Bearer` y, detrás, la clave. |

!!! warning "La clave se muestra una sola vez"
    Al pulsar **«Ya la he guardado»** no se puede volver a ver. Si la pierdes, anúlala y crea otra.

Para conectar el programa:

1. Comprueba que admite servidores **MCP** por una dirección web, con una cabecera propia. Es lo que habla la plataforma; lo dice la
   documentación del programa, a menudo como «servidor MCP remoto».
2. En su configuración, añade un servidor nuevo y pega la **Dirección (POST)**.
3. Donde pida la autorización, pon la **Cabecera** con tu clave. Si solo pide un «token», pega la clave sola.
4. Pídele que enseñe las herramientas disponibles: salen las que marcaste. Después, en tu pestaña, la clave deja de decir **«Nunca»** en
   **«Último uso»**.

Una página web abierta en un navegador no puede usar la clave: la plataforma solo la acepta de un programa.

**Si una herramienta necesita archivos**, el programa recibe un enlace de un solo uso para subirlos. Te lo puede pasar a ti: se abre en el
navegador, eliges los archivos y la acción se hace en tu nombre. El enlace caduca: a los 30 minutos, si quien
administra no puso otro plazo.

## Ver tus claves y anularlas
<!-- ve: my-space-admin-user-security -->

La pestaña lista tus claves con sus herramientas, su **estado** (**«Viva»**, **«Caducada»** o **«Revocada»**), cuándo **caduca**, su **último
uso** y cuántas peticiones lleva hoy.

**«Revocar»**, en una clave viva, la anula para siempre, después de confirmarlo: el programa que la use deja de tener acceso. Hazlo en cuanto
dejes de usar un programa o sospeches que alguien más tiene la clave.

!!! warning "Cuándo se anulan solas"
    Cambiar tu contraseña o usar **«Cerrar las demás sesiones»** revoca todas tus claves vivas, y los programas dejan de funcionar hasta que
    crees otras. Pasa lo mismo si quien administra te cambia la contraseña o cierra todas tus sesiones. Cerrar una sola sesión, o salir, no las
    revoca.

## Si el programa no se conecta
<!-- ve: my-space-admin-user-security -->

| Lo que pasa | Qué mirar |
| --- | --- |
| Dice que la clave no es válida (401) | Que esté copiada entera y sin espacios, que siga **«Viva»** y que tu cuenta esté activa. |
| Dice que hay demasiadas peticiones (429) | Cada clave admite 60 llamadas por minuto y 5.000 por día. También ocurre tras muchos intentos con una clave equivocada: espera una hora. |
| No encuentra una herramienta | No se la marcaste a la clave, o tu tipo de usuario ya no puede darla. Las herramientas de una clave no se cambian: crea otra. |
| Dice que no tienes permiso | Tú tampoco puedes hacerlo en el panel. |

## Administrar las claves de la plataforma
<!-- ve: api-keys-admin-list -->

Se llega por el botón de engranajes de la barra superior, **«Configuración del sistema» › «Sistema» › «Claves de API»**. La pantalla tiene
dos pestañas: **«Claves»** y **«Qué puede cada tipo»**. Si hay herramientas que ninguno de los que crean claves puede usar, un aviso arriba
dice cuáles y a qué tipo habría que dárselas.

![Claves de API](img/api-keys-admin-list.webp)

### Claves

Es la tabla de las claves. Root ve todas; el resto ve las suyas (marcadas con **«Tuya»**) y las de los usuarios de rango inferior al suyo.
El buscador (**«Nombre, dueño o herramienta»**) encuentra las herramientas por su nombre interno (por ejemplo, `publications_search`), no por
el título que se ve en la tabla.

Una clave que no caduca se muestra como **«Sin caducidad»**, y una que nunca se usó, como **«Nunca»** en **«Último uso»**. En
**«Acciones»**:

- **«Actividad»** abre la ventana **«Actividad de la clave»**: arriba, cuántas llamadas lleva en el minuto y en el día frente a su tope, y
  debajo lo que pasó con la clave, con su **Fecha** y **Qué pasó**.
- **«Revocar»**, solo en las claves vivas, pide confirmación: el programa que use la clave deja de tener acceso y no se puede deshacer.

Aquí nunca se ve el secreto de una clave: lo vio una sola vez quien la creó.

### Qué puede cada tipo

Es la política: para cada tipo de usuario, un interruptor **«Puede crear claves»** y una casilla por cada herramienta que ese tipo puede dar a
una clave. Una que el tipo no puede usar por sus permisos aparece apagada, con la nota **«su tipo no tiene permiso para esta herramienta»**.

La política la decide root. El administrador general la ve en solo lectura, con un aviso que lo dice, y sigue pudiendo ver la actividad de las
claves y revocarlas.

- Mientras no se guarde nada, la pantalla avisa con **«Sin guardar: rige lo de fábrica.»**: solo root crea claves, y cada tipo puede
  llevar las herramientas que le dan sus permisos.
- En **«Subidas de archivos»** se elige el **«Tamaño máximo de cada archivo (MB)»** y la **«Vida del enlace de subida (minutos)»**: lo que
  pueden pesar los archivos que pide una herramienta y cuánto dura el enlace para subirlos.
- **«Guardar»** deja la política como la ves. Si el cambio hace que alguna clave viva pierda herramientas, la pantalla lo enseña
  (**«Claves que pierden herramientas»**) y hay que confirmarlo con **«Guardar igualmente»**. La clave sigue viva, pero ya no puede usar lo que
  se quitó.
- **«Volver a lo de fábrica»** borra la política guardada, con confirmación. Solo aparece si hay una guardada, y solo para root.

Si la política la fija la configuración del servidor de esta instalación, la pestaña solo se puede consultar y lo dice con un aviso.
