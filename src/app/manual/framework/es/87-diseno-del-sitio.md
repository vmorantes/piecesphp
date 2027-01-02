---
titulo: Diseño del sitio
rutas: [site-design-view]
---

# Diseño del sitio

Aquí se publica el diseño del sitio público que entrega el diseñador. Se comprueba entero antes de publicarlo: si algo falla, el sitio
sigue como está y la pantalla dice qué falló y cómo se arregla. Se llega por el botón de engranajes de la barra superior,
**«Configuración del sistema» › «Sistema» › «Diseño del sitio»**. Solo la ve el usuario principal.

![Diseño del sitio](img/site-design-view.webp)

## Publicar un diseño

1. En **«Publicar un diseño»**, pulsa **«Elegir zip»** y elige el archivo del diseñador. Debajo está lo máximo que puede pesar.
2. Si el diseño nuevo ya no trae alguna página del sitio y eso es lo que quieres, enciende **«Quitar también las páginas que ya no vienen»**.
   Apagado, un zip al que le falte una página se rechaza.
3. Pulsa **«Publicar»**. El zip queda **«En cola»** y se publica en un minuto, más o menos. La pantalla se actualiza sola.

Quien mantiene el servidor puede encender además una entrada por SFTP: una carpeta para el diseñador, fuera de la web, donde deja el zip o
los archivos de su carpeta `site/` tal cual. Si la hay, la pantalla la nombra. Se recoge cuando lleva un minuto sin cambios, y el resultado
aparece en esta pantalla y en un archivo de texto dentro de la misma carpeta. Si solo
sube otra cosa, como la carpeta `site/` entera, no se recoge, y al minuto lo dicen esta pantalla y un archivo `_AVISO.txt` en su carpeta. Lo
que deje al lado de un zip o de sus páginas no se avisa. Por ahí no se pueden quitar páginas: eso se hace desde el panel.

!!! warning "Lleva lo publicado al repositorio del proyecto"
    El próximo despliegue pondrá el diseño que haya en el repositorio. Pulsa **«Descargar»** en ese aviso y entrega el zip a quien
    mantiene el proyecto: baja el diseño que hay puesto ahora. Si ese no es ninguna versión del historial, el aviso lo dice y no ofrece descarga.

## El historial

En **«Historial»** está cada diseño que llegó, con su fecha, de dónde vino y quién lo subió:

| Estado | Qué significa |
| --- | --- |
| Publicado | El sitio cambió. **«Qué cambió»** enumera los archivos. |
| Rechazado | El sitio sigue como estaba. **«Qué falló y cómo se arregla»** lo explica; corrígelo y vuelve a subirlo. |
| Sin cambios | Lo que llegó era igual a lo publicado. |
| Publicada ahora | Es el diseño que tiene el sitio en este momento. Si no lo lleva ninguna, el sitio cambió por otra vía: un despliegue o una importación. |

- **«Descargar»** baja el zip de esa entrada.
- **«Volver a esta versión»** publica otra vez aquel diseño, con las mismas comprobaciones. Las páginas que no estaban en él se quitan, y
  el historial dice a qué versión se volvió, con su fecha. Se guardan los cinco últimos y el sitio que había antes de la primera
  publicación. Lo que pone el proyecto y no el diseñador se queda como está hoy.

Cuando se publica o se rechaza un diseño, el usuario principal ve un aviso en el panel hasta que abre esta pantalla.

## Si no se publica

| Lo que dice la pantalla | Qué hacer |
| --- | --- |
| La tarea del servidor no está corriendo | Copia la línea que aparece y pide a quien mantiene el servidor que la añada al programador de tareas. Si ya está, dale la orden de debajo: dice por qué no publica. Es normal verlo recién encendido. |
| La carpeta del diseñador no vale | Pasa el texto a quien mantiene el servidor. Lo que subas desde el panel se publica igual. |
| Lo que avisó la tarea en su última pasada | Pasa el texto a quien mantiene el servidor: hay algo que la tarea no pudo hacer. Desaparece solo cuando se arregla. |
| El panel no puede recibir diseños | Pasa el texto que aparece debajo a quien mantiene el servidor: dice qué falta. |
| Este paquete es de otro sitio | Se subió el zip de otro proyecto. Si de verdad es el diseño de este, pide al diseñador que devuelva solo la carpeta `site/` (y `DESIGN.md`). |
| Aún no hay un sitio público activo | El primer sitio lo monta quien mantiene el proyecto, desde la terminal. |
