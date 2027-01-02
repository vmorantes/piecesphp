/**
 * recorrer.js — recorre pantallas con un navegador de verdad y mira lo que ninguna otra medida mira.
 *
 * QUÉ COMPRUEBA, por pantalla:
 *   1. imágenes rotas: `naturalWidth === 0` tras cargar, incluido el `src=""` que no da ningún 404. Antes se fuerza la
 *      carga de las `loading="lazy"` (pasan a eager y se espera su `decode()`, 8 s como mucho): una perezosa oculta no se
 *      pide nunca y saldría rota sin estarlo;
 *   2. un mensaje de error con estilo de éxito: texto con «error» o una referencia `ERR-` dentro de
 *      un contenedor que lleva la clase de éxito (`successMessage()` usa `success`, helpers.js:21;
 *      `errorMessage()` usa `error`, helpers.js:237);
 *   3. errores de consola del navegador, que no rompen la página pero la dejan a medias;
 *   4. peticiones fallidas: cualquier recurso de la pantalla con 4xx, 5xx o error de red;
 *   5. con `--mide '<expresión>'`, evalúa esa expresión de JavaScript en cada pantalla e imprime lo que devuelve. Corre
 *      ANTES de la captura: lo que la expresión fije en la página (por ejemplo, `data-text-size` en `<html>`) sale en ella.
 *      Sirve para comparar entre pantallas algo que una captura solo enseña a ojo: un hueco, un relleno, un ancho.
 *      No cuenta como hallazgo: es una medida, y quien la pide la compara.
 *   6. y guarda una captura de la pantalla ENTERA, al ancho de `--ancho` (por omisión 1440). Se hace DESPUÉS de las
 *      comprobaciones y de `--mide`: agrandar la ventana u ocultar algo antes cambiaría lo que se comprueba. El alto sale del mayor
 *      `scrollHeight` entre la página y los contenedores con barra propia y caja visible en la ventana (un panel
 *      cerrado fuera de la ventana no cuenta, ni el menú de la navegación del shell). En el panel desplaza la página
 *      (el shell); los contenedores cuentan por los paneles con barra propia (Configuración, noticias), y `fullPage`
 *      capturaba solo 1000 px. Con `--oculta '<selector>,…'` se quita de la captura lo que se pida;
 *      nada por omisión. Justo antes de disparar, toda dirección de correo visible se sustituye por
 *      correo@ejemplo.com, como en la plana (enmascarado.js), y la línea de la pantalla dice cuántas. Con `--sin-prefijos`,
 *      después y solo en lo que se ve (texto, value, title, alt, placeholder, aria-*), «zz-<palabra>-<resto>» pasa a
 *      «<Resto>», «Zz Nombre» a «Nombre» y una llave «pk.…» queda tapada; si queda algo de eso, o una ruta interna (la
 *      raíz del repositorio, /var/www/, /home/) o una cita «<archivo>.php:<línea>», esa captura NO se escribe y cuenta
 *      como hallazgo. `--rellena '<selector>=<texto>;…'` pone ese value en esos campos antes de capturar. `--formato png|webp` (png por omisión) y `--calidad 1-100` (solo webp; 80 por omisión).
 *
 * QUÉ NO HACE, y hay que decirlo:
 *   - no rellena formularios ni prueba flujos: eso es otra pieza;
 *   - no juzga el diseño: una pantalla fea con todo cargado sale en verde;
 *   - no ve lo que solo aparece tras un clic, salvo el que pida una receta (`--recetas`);
 *   - no comprueba nada al ancho agrandado ni con lo oculto quitado: eso solo afecta a la captura;
 *   - una pantalla más alta que el tope (`--tope-alto`, por omisión 20000 px; en WebP, como mucho 16383) sale RECORTADA a él, y la línea lo dice;
 *   - no tapa un correo recortado ANTES de su @, ni uno pintado en una imagen, un canvas o un `content` de CSS, ni dentro
 *     de un iframe de otro origen;
 *   - y no sustituye a la petición directa: el navegador no puede saltarse lo que el navegador hace.
 *
 * Navegador: el del sistema, por `--ejecutable`. No descarga ninguno.
 * Perfil: propio y desechable, por `--perfil`. NUNCA el del usuario.
 */
'use strict'

const fs = require('fs')
const path = require('path')
const puppeteer = require('puppeteer-core')
const { enmascaraCorreos, quitaPrefijosDePrueba, tapaLlavesEnLaSalida } = require('./enmascarado')
const { CORRIDA, cabecerasDe } = require('./marca')
const { FalloDeReceta, direccionDeReceta, pulsa, motivosDeRechazo } = require('./recetas')

tapaLlavesEnLaSalida()
const { execFileSync } = require('child_process')
const RAIZ = path.join(__dirname, '..', '..', '..')

const opcion = (nombre, porOmision) => {
    const i = process.argv.indexOf('--' + nombre)
    return i !== -1 && process.argv[i + 1] !== undefined ? process.argv[i + 1] : porOmision
}
const hay = (nombre) => process.argv.includes('--' + nombre)

//En un clon el destino de siempre es la instalación del framework de esta máquina, no la suya: ahí se exige.
const ES_CLON = fs.existsSync(path.join(__dirname, '..', '..', '..', '.piecesphp-distribution'))
if (ES_CLON && !hay('base') && !process.env.PCSPHP_WALK_BASE) {
    console.error('En un proyecto clonado, --base es obligatorio: la dirección de esta instalación.')
    process.exit(2)
}
const BASE = opcion('base', ES_CLON ? process.env.PCSPHP_WALK_BASE : 'https://85.localhost/vicsen/piecesphp/src/')
const EJECUTABLE = opcion('ejecutable', '/usr/bin/chromium')
const PERFIL = opcion('perfil', '/tmp/pcsphp-navegador-perfil')
const CAPTURAS = opcion('capturas', '')
const ESPERA = parseInt(opcion('espera', '45000'), 10)
//Tope para que las imágenes perezosas forzadas terminen de cargar: una que no llega en ese tiempo se juzga como esté.
const ESPERA_IMAGENES = 8000
const MIDE = opcion('mide', '')
const OSCURO = hay('oscuro')
const ANCHO_TEXTO = opcion('ancho', '1440')
const ANCHO = /^\d+$/.test(ANCHO_TEXTO) ? parseInt(ANCHO_TEXTO, 10) : 0
const ALTO_TEXTO = opcion('alto', '1000')
const ALTO = /^\d+$/.test(ALTO_TEXTO) ? parseInt(ALTO_TEXTO, 10) : 0
const TOPE_ALTO_TEXTO = opcion('tope-alto', '20000')
const TOPE_ALTO = /^\d+$/.test(TOPE_ALTO_TEXTO) ? parseInt(TOPE_ALTO_TEXTO, 10) : 0
//--formato y --calidad: las del manual van en WebP (ADR 0072); la calidad solo vale para WebP.
const FORMATO = opcion('formato', 'png')
//El máximo de una imagen WebP, en píxeles por lado: una captura más alta no se puede codificar.
const WEBP_MAX_ALTO = 16383
//El tope que se aplica: el pedido y, en WebP, nunca más que su máximo.
const TOPE_EFECTIVO = FORMATO === 'webp' ? Math.min(TOPE_ALTO, WEBP_MAX_ALTO) : TOPE_ALTO
const CALIDAD_DADA = process.argv.includes('--calidad')
const CALIDAD_TEXTO = opcion('calidad', '80')
const CALIDAD = /^\d+$/.test(CALIDAD_TEXTO) ? parseInt(CALIDAD_TEXTO, 10) : 0
//--sin-prefijos: los «zz-» de los datos de prueba fuera de la captura; si queda alguno, la captura no se escribe.
const SIN_PREFIJOS = hay('sin-prefijos')
//--rellena '<selector>=<texto>[;…]': ese value en los campos que casen, solo para la captura (un dato real de la
//configuración, como el servidor de correo, no puede salir en una imagen que viaja).
const RELLENA = opcion('rellena', '').split(';').map((s) => s.trim()).filter(Boolean).map((par) => {
    const i = par.indexOf('=')
    return i <= 0 ? { selector: par, texto: null } : { selector: par.slice(0, i).trim(), texto: par.slice(i + 1) }
})
const OCULTA = opcion('oculta', '').split(',').map((s) => s.trim()).filter(Boolean)
//Las credenciales se leen del archivo que git ignora y NO se imprimen nunca.
const AJUSTES = opcion('ajustes', path.join(__dirname, '..', '..', '..', '.claude', 'settings.local.json'))
const USUARIO_CLAVE = opcion('usuario-var', 'PCSPHP_WALK_USER')
const CLAVE_CLAVE = opcion('clave-var', 'PCSPHP_WALK_PASS')

//La clase con la que `successMessage()` pinta el aviso, y la palabra que delata un error dentro.
const CLASE_EXITO = /(^|\s)(success|positive)(\s|$)/
const TEXTO_DE_ERROR = /\berror\b|ERR-\d{8}/i

//La dirección de una ruta por su NOMBRE, relativa a BASE, resuelta contra el inventario (P51): una escrita aquí se
//quedaba vieja al mover la ruta. Sin inventario o sin esa ruta, se para.
const INVENTARIO = path.join(__dirname, '..', '..', '..', 'files', 'dev', 'route-inventory.json')
let inventarioLeido = null
function rutaPorNombre(nombre, que = 'La ruta') {
    if (inventarioLeido === null) {
        try {
            inventarioLeido = JSON.parse(fs.readFileSync(INVENTARIO, 'utf8'))
        } catch (e) {
            console.error('No se pudo leer ' + INVENTARIO + ': genéralo con bin/cli route-inventory. Se para.')
            process.exit(2)
        }
    }
    const ruta = inventarioLeido.find((r) => r.name === nombre && typeof r.url === 'string')
    if (ruta === undefined) {
        console.error(que + ' «' + nombre + '» no tiene dirección en ' + INVENTARIO + ': regenéralo. Se para.')
        process.exit(2)
    }
    return new URL(ruta.url).pathname.replace(/^\//, '') || './'
}

//--recetas <archivo>: las capturas de bin/capturas-manual, ya resueltas. {panel, login, captures: [{name, …}]}; cada una
//deja <capturas>/<name>.<formato> y su veredicto en <capturas>/resultado.json. Sustituye a --pantallas y al inventario.
const RECETAS = (() => {
    const archivo = opcion('recetas', '')
    if (archivo === '') return null
    if (CAPTURAS === '' || hay('pantallas')) {
        console.error('--recetas necesita --capturas y no va con --pantallas.')
        process.exit(2)
    }
    return JSON.parse(fs.readFileSync(archivo, 'utf8'))
})()

const PANTALLAS = (() => {
    if (RECETAS !== null) return RECETAS.captures.map((c) => c.name)
    const i = process.argv.indexOf('--pantallas')
    if (i !== -1) {
        const rutas = (process.argv[i + 1] ?? '').split(',').map((r) => r.trim())
        //Una entrada vacía («,admin/» o «''») se perdía sin avisar, y la pantalla que se quería no se medía.
        if (rutas.some((r) => r === '')) {
            console.error('--pantallas: hay una entrada vacía; la portada se pide con ./')
            process.exit(2)
        }
        //new URL('/admin/', BASE) va a la raíz del servidor, no a la instalación: costó una tanda de capturas en 404.
        const absoluta = rutas.find((r) => r.startsWith('/'))
        if (absoluta !== undefined) {
            console.error('--pantallas: «' + absoluta + '» empieza por «/» y saldría de la instalación; escríbela relativa (por ejemplo, admin/geo/).')
            process.exit(1)
        }
        return rutas
    }
    //Por NOMBRE, resueltas contra el inventario (P51): una dirección escrita aquí se quedaba vieja al mover la ruta.
    const nombres = [
        'public-index',                                  //la portada pública: la única que se ve SIN sesión, y donde el PO vio las imágenes vacías
        'publications-list',                             //el listado público, que pinta con JavaScript
        'publications-admin-list',                       //el listado del panel
        'system-approval-admin-list',                    //las aprobaciones
        'system-status-site-maintenance',                //el modo mantenimiento
        'configurations-appearance-seo',                 //una pantalla de configuración
        //Las dos que más nombran las columnas de usuarios, y una vista rota ahí NO la ve PHPStan:
        //solo se ve al abrir la pantalla.
        'users-list',                                    //el listado de usuarios
        'users-form-profile',                            //el formulario de un usuario, con sus campos
    ]
    return nombres.map((nombre) => rutaPorNombre(nombre, 'La pantalla'))
})()

function credenciales() {
    try {
        const env = JSON.parse(fs.readFileSync(AJUSTES, 'utf8')).env || {}
        if (!env[USUARIO_CLAVE] || !env[CLAVE_CLAVE]) return null
        return { usuario: env[USUARIO_CLAVE], clave: env[CLAVE_CLAVE] }
    } catch (e) {
        return null
    }
}

//La sesión del panel vive en una cookie HttpOnly (JWTAuth) que pone el servidor y dura lo que el token; el localStorage
//guarda los datos del usuario. El perfil persiste entre recorridos, así que una sesión vieja podía ser de otro usuario o
//una suplantación: se borran las dos cosas antes de entrar (y antes de recorrer sin sesión).
async function borraSesion(pagina) {
    const cdp = await pagina.target().createCDPSession()
    await cdp.send('Storage.clearDataForOrigin', { origin: new URL(BASE).origin, storageTypes: 'cookies,local_storage' })
    await cdp.detach()
    console.log('almacenamiento del origen borrado (cookies y localStorage): no queda ninguna sesión anterior')
}

async function entra(pagina, cred, { panel, acceso }) {
    const enAcceso = () => pagina.url().includes(acceso.replace(/\/$/, ''))
    //Por el formulario, como una persona: no se inyecta ninguna sesión, y la vieja se borra antes.
    await borraSesion(pagina)
    await pagina.goto(new URL(acceso, BASE).href, { waitUntil: 'networkidle2', timeout: ESPERA })
    if ((await pagina.$('input[name="username"]')) === null) {
        console.error('No hay formulario de acceso tras borrar el almacenamiento del origen: se para en vez de medir otra cosa.')
        return false
    }
    await pagina.type('input[name="username"]', cred.usuario)
    await pagina.type('input[name="password"]', cred.clave)
    await Promise.all([
        pagina.click('button[type="submit"], input[type="submit"]'),
        pagina.waitForNavigation({ waitUntil: 'networkidle2', timeout: ESPERA }).catch(() => null),
    ])
    //La sesión se comprueba pidiendo una pantalla del panel, no leyendo la del login.
    const r = await pagina.goto(new URL(panel, BASE).href, { waitUntil: 'networkidle2', timeout: ESPERA })
    return r !== null && r.status() === 200 && !enAcceso()
}

async function mira(pagina, ruta, receta = null) {
    const consola = []
    const fallidas = []
    const enConsola = (m) => { if (m.type() === 'error') consola.push(m.text().slice(0, 200)) }
    const enFallo = (p) => fallidas.push({ url: p.url(), motivo: (p.failure() && p.failure().errorText) || 'desconocido', tipo: p.resourceType() })
    const enRespuesta = (r) => {
        if (r.status() >= 400) fallidas.push({ url: r.url(), motivo: 'HTTP ' + r.status(), tipo: r.request().resourceType() })
        //Un clic de la receta puede abrir otra página: su estado es el que cuenta.
        if (receta !== null && r.request().isNavigationRequest() && r.frame() === pagina.mainFrame() && (r.status() < 300 || r.status() >= 400)) estado = r.status()
    }
    //Una excepción no capturada no pasa por 'console': sin esto, «X is not defined» no salía nunca (H807).
    const enExcepcion = (e) => consola.push('EXCEPCIÓN: ' + String((e && e.message) || e).split('\n')[0].slice(0, 500))
    let estado = 0
    let fallo = ''
    pagina.on('console', enConsola)
    pagina.on('pageerror', enExcepcion)
    pagina.on('requestfailed', enFallo)
    pagina.on('response', enRespuesta)

    try {
        const destino = receta === null ? new URL(ruta, BASE).href : await direccionDeReceta(pagina, receta, BASE, ESPERA)
        //Lo que fallara en la lista de la que se viene no es de esta pantalla.
        consola.length = 0
        fallidas.length = 0
        const r = await pagina.goto(destino, { waitUntil: 'networkidle2', timeout: ESPERA })
        estado = r ? r.status() : 0
        if (receta !== null && estado === 200) await pulsa(pagina, receta, ESPERA)
        //Un margen para lo que pinta el JavaScript despues de que la red se calme.
        await new Promise((res) => setTimeout(res, 1200))
    } catch (e) {
        if (e instanceof FalloDeReceta) fallo = e.message
        else consola.push('NAVEGACIÓN: ' + e.message)
    }
    const url = pagina.url()

    //Una perezosa oculta (la versión móvil a 1440) no se pide nunca y daría naturalWidth 0: se fuerza su carga antes de juzgar.
    await pagina.evaluate(async (tope) => {
        const imgs = Array.from(document.images)
        for (const img of imgs) if (img.loading === 'lazy') img.loading = 'eager'
        await Promise.race([Promise.allSettled(imgs.map((img) => img.decode())), new Promise((res) => setTimeout(res, tope))])
    }, ESPERA_IMAGENES).catch(() => null)

    const imagenes = await pagina.evaluate(() => Array.from(document.images).map((img) => ({
        src: img.getAttribute('src'),
        cargada: img.complete && img.naturalWidth > 0,
        ancho: img.naturalWidth,
        visible: !!(img.offsetWidth || img.offsetHeight || img.getClientRects().length),
    })))

    const enVerde = await pagina.evaluate((claseFuente, textoFuente) => {
        const clase = new RegExp(claseFuente[0], claseFuente[1])
        const texto = new RegExp(textoFuente[0], textoFuente[1])
        const salida = []
        for (const el of Array.from(document.querySelectorAll('*'))) {
            const clases = el.getAttribute('class') || ''
            if (!clase.test(clases)) continue
            //Solo el nodo más interno que lleva la clase: si no, el padre repite el hallazgo.
            if (Array.from(el.children).some((h) => clase.test(h.getAttribute('class') || ''))) continue
            const t = (el.innerText || el.textContent || '').trim()
            if (t && texto.test(t)) salida.push({ clases: clases.slice(0, 80), texto: t.slice(0, 140) })
        }
        return salida
    }, [CLASE_EXITO.source, CLASE_EXITO.flags], [TEXTO_DE_ERROR.source, TEXTO_DE_ERROR.flags])

    //La expresión corre en la página ya pintada. Si revienta, se dice: una medida vacía se leería como un cero.
    let medida = null
    if (MIDE) {
        try {
            medida = await pagina.evaluate((fuente) => (0, eval)(fuente), MIDE)
        } catch (e) {
            medida = 'NO SE PUDO MEDIR: ' + e.message.split('\n')[0]
        }
    }

    //La celda con la que DataTables dice que no hay filas: en el manual, una lista vacía no enseña nada.
    const vacias = receta === null ? 0 : await pagina.evaluate(() => Array.from(document.querySelectorAll('td.dt-empty, td.dataTables_empty'))
        .filter((td) => td.getClientRects().length > 0).length).catch(() => 0)

    pagina.off('console', enConsola)
    pagina.off('pageerror', enExcepcion)
    pagina.off('requestfailed', enFallo)
    pagina.off('response', enRespuesta)

    let captura = null
    let ocultos = []
    let rellenos = []
    if (CAPTURAS && fallo === '') {
        fs.mkdirSync(CAPTURAS, { recursive: true })
        //La portada es './': sin este respaldo el archivo se llamaba «.png» y no se podía nombrar.
        const nombre = receta !== null ? receta.name : ruta.replace(/[^\w]+/g, '_').replace(/^_|_$/g, '') || 'portada'
        const tope = receta !== null && receta.maxHeight ? Math.min(receta.maxHeight, TOPE_EFECTIVO) : TOPE_EFECTIVO
        const archivo = path.join(CAPTURAS, nombre + '.' + FORMATO)
        //Un selector inválido no aborta el recorrido: se dice en su pantalla y se sigue.
        //`opcional`: puede no estar sin que la captura deje de valer. Lo demás de una receta tiene que encontrarse.
        const aOcultar = [...OCULTA, ...((receta && receta.hideIfPresent) || [])].map((selector) => ({ selector, opcional: true }))
            .concat(((receta && receta.hide) || []).map((selector) => ({ selector, opcional: false })))
        ocultos = await pagina.evaluate((selectores) => selectores.map(({ selector, opcional }) => {
            try {
                const nodos = Array.from(document.querySelectorAll(selector))
                nodos.forEach((n) => n.style.setProperty('display', 'none', 'important'))
                return { selector, opcional, cuantos: nodos.length, error: null }
            } catch (e) {
                return { selector, opcional, cuantos: 0, error: e.message.split('\n')[0] }
            }
        }), aOcultar)
        const deReceta = (campos, opcional) => Object.entries(campos || {}).map(([selector, texto]) => ({ selector, texto, opcional }))
        const aRellenar = receta === null ? RELLENA : RELLENA.concat(deReceta(receta.fill, false), deReceta(receta.fillIfPresent, true))
        rellenos = await pagina.evaluate((pares) => pares.map(({ selector, texto, opcional }) => {
            if (texto === null) return { selector, opcional, cuantos: 0, error: 'falta «=<texto>»' }
            try {
                const nodos = Array.from(document.querySelectorAll(selector))
                nodos.forEach((n) => { n.value = texto })
                return { selector, opcional, cuantos: nodos.length, error: null }
            } catch (e) {
                return { selector, opcional, cuantos: 0, error: e.message.split('\n')[0] }
            }
        }), aRellenar)
        //La pantalla reacciona a lo que se oculta un instante después (el hueco de los avisos): medir ya daría un pie vacío.
        if (ocultos.some((o) => o.cuantos > 0)) await new Promise((res) => setTimeout(res, 500))
        const medicion = await mideAlto(pagina)
        let recortada = false
        const acota = (medido) => {
            if (medido > tope) recortada = true
            return Math.min(tope, Math.max(ALTO, medido))
        }
        const ventana = async (alto) => {
            await pagina.setViewport({ width: ANCHO, height: alto })
            await new Promise((res) => setTimeout(res, 500))
        }
        let alto = acota(medicion.alto)
        await ventana(alto)
        //Agrandar la ventana puede cambiar el alto (lo que va en `vh`): se repite hasta que se quede quieto.
        for (let intento = 0; intento < 3; intento++) {
            const otro = acota((await mideAlto(pagina)).alto)
            if (otro === alto) break
            alto = otro
            await ventana(alto)
        }
        const mascara = await enmascaraCorreos(pagina)
        //Después de los correos: un correo de prueba lleva «zz-» y ya quedó tapado entero.
        const prefijos = SIN_PREFIJOS ? await quitaPrefijosDePrueba(pagina) : null
        const escrita = prefijos === null || (prefijos.restantes === 0 && prefijos.llavesRestantes === 0 && prefijos.internos === 0)
        //Sin fullPage: la ventana YA es la pantalla entera.
        if (escrita) await pagina.screenshot(FORMATO === 'webp' ? { path: archivo, type: 'webp', quality: CALIDAD } : { path: archivo, type: 'png' })
        await pagina.setViewport({ width: ANCHO, height: ALTO })
        captura = { archivo, alto, tope, contenedor: medicion.contenedor, recortada, correos: mascara.correos, omitidos: mascara.omitidos, prefijos, escrita }
    }

    const rotas = imagenes.filter((i) => !i.cargada)
    //Sin la captura escrita es un hallazgo: la salida no puede ser 0.
    const zz = captura !== null && !captura.escrita ? captura.prefijos.restantes + captura.prefijos.llavesRestantes + captura.prefijos.internos : 0
    return { ruta, url, fallo, vacias, estado, imagenes: imagenes.length, rotas, enVerde, consola, fallidas, captura, medida, ocultos, rellenos, zz }
}

//El mayor scrollHeight entre la página y lo que tenga barra propia, y quién lo dio.
//Solo cuentan las cajas visibles en la ventana: el panel de opciones cerrado mide 0 px de ancho y está en left=1440,
//y con su contenido (1753 px) estiraba todas las capturas.
async function mideAlto(pagina) {
    return pagina.evaluate(() => {
        //Con el padre: «div.content» solo nombraba igual al menú lateral y al contenido.
        const uno = (el) => el.tagName.toLowerCase() + Array.from(el.classList).map((c) => '.' + c).join('')
        const corto = (el) => {
            const texto = (el.parentElement ? uno(el.parentElement) + ' > ' : '') + uno(el)
            return texto.length <= 80 ? texto : '…' + texto.slice(texto.length - 79)
        }
        const visible = (el, estilo) => {
            const r = el.getBoundingClientRect()
            return r.width > 0 && r.height > 0 && r.right > 0 && r.left < window.innerWidth && estilo.visibility !== 'hidden'
        }
        const raiz = document.scrollingElement || document.documentElement
        let mejor = { alto: raiz.scrollHeight, contenedor: corto(raiz) }
        for (const el of Array.from(document.querySelectorAll('*'))) {
            const estilo = getComputedStyle(el)
            const y = estilo.overflowY
            //La navegación del shell desplaza su menú por dentro y no es la pantalla: no estira la captura.
            if ((y === 'auto' || y === 'scroll') && el.scrollHeight > el.clientHeight && el.scrollHeight > mejor.alto && visible(el, estilo) && !el.closest('.ui.shell > .navigation')) {
                mejor = { alto: el.scrollHeight, contenedor: corto(el) }
            }
        }
        return mejor
    })
}

//Los intentos de inicio de sesión y las sesiones de la pasada se borran al terminar: `mark` antes de entrar y `prune` al
//salir, por la acción walk-login-attempts (solo local, solo los usuarios zz-agente-).
let MARCA_INTENTOS = null
let MARCA_SESIONES = null
const intentos = (argumentos) => {
    try {
        return execFileSync(path.join(RAIZ, 'bin', 'cli'), ['walk-login-attempts', ...argumentos], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
    } catch (e) {
        return 'walk-login-attempts falló: ' + ((e.stdout || '') + (e.stderr || '') + e.message).trim().split('\n').pop()
    }
}
const marcaIntentos = () => {
    const salida = intentos(['mark=yes'])
    const m = /walk-login-attempts mark: (\d+)/.exec(salida)
    const s = /walk-login-attempts sessions-mark: (\d+)/.exec(salida)
    MARCA_INTENTOS = m ? m[1] : null
    MARCA_SESIONES = s ? s[1] : null
}
const podaIntentos = () => {
    if (MARCA_INTENTOS === null) {
        console.log('login_attempts de esta pasada: SIN MARCA, no se borró nada')
        return
    }
    const salida = intentos(['prune=yes', 'after-id=' + MARCA_INTENTOS].concat(MARCA_SESIONES === null ? [] : ['sessions-after-id=' + MARCA_SESIONES]))
    MARCA_INTENTOS = null
    console.log((salida.split('\n').find((l) => l.includes('login_attempts de esta pasada')) || salida.split('\n').filter(Boolean).pop() || '').trim())
    console.log(MARCA_SESIONES === null ? 'sesiones de esta pasada: SIN MARCA, no se borró nada' : (salida.split('\n').find((l) => l.includes('sesiones de esta pasada')) || '').trim())
    MARCA_SESIONES = null
}

//--oscuro: el theme_mode del usuario del recorrido pasa a dark y se devuelve al terminar, también si falla o se corta.
let MODO_PREVIO = null
let NAVEGADOR = null
let PAGINA = null
let SESION = null
//puppeteer-core cambió isConnected() por la propiedad connected: vale cualquiera de las dos.
const conectado = (navegador) => navegador !== null && (typeof navegador.isConnected === 'function' ? navegador.isConnected() : navegador.connected === true)
const opcionesDelNavegador = (perfil) => ({
    executablePath: EJECUTABLE,
    headless: true,
    userDataDir: perfil,
    acceptInsecureCerts: true,          //85.localhost va con certificado autofirmado.
    //swiftshader: sin él, el headless de Chromium 159 no crea WebGL y los mapas no se pintan (H696).
    args: ['--no-sandbox', '--disable-dev-shm-usage', '--enable-unsafe-swiftshader'],
    //Las señales las atiende este guion: si puppeteer cerrara el navegador antes, no habría desde dónde devolver el modo.
    handleSIGINT: false,
    handleSIGTERM: false,
    handleSIGHUP: false,
})
//Por la ruta del panel que usa el selector de modo (topbar-bar.php): se guarda en la meta del usuario.
async function ponModo(pagina, modo) {
    await pagina.goto(new URL(SESION.rutas.panel, BASE).href, { waitUntil: 'networkidle2', timeout: ESPERA })
    return pagina.evaluate((m) => new Promise((ok) => {
        const selector = document.querySelector('[theme-mode-selector]')
        if (selector === null || typeof postRequest !== 'function') return ok(false)
        postRequest(selector.dataset.url, { mode: m }).always((r) => ok(Boolean(r && r.success)))
    }), modo)
}
async function devuelveModo() {
    if (MODO_PREVIO === null) return
    const modo = MODO_PREVIO
    MODO_PREVIO = null
    let devuelto = false
    try {
        if (conectado(NAVEGADOR) && PAGINA !== null && !PAGINA.isClosed()) devuelto = await ponModo(PAGINA, modo)
    } catch (e) {
        console.log('modo oscuro: devolver desde la página falló: ' + e.message.split('\n')[0])
        devuelto = false
    }
    if (!devuelto) {
        //Chromium ya no está (un Ctrl+C de la terminal también le llega): otro con el mismo perfil, que vuelve a entrar.
        try {
            if (conectado(NAVEGADOR)) await NAVEGADOR.close()
            const otro = await puppeteer.launch(opcionesDelNavegador(SESION.perfil))
            const pagina = await otro.newPage()
            if (await entra(pagina, SESION.cred, SESION.rutas)) devuelto = await ponModo(pagina, modo)
            await otro.close()
        } catch (e) {
            devuelto = false
        }
    }
    console.log(devuelto ? 'modo oscuro: theme_mode devuelto a «' + modo + '»' : 'NO SE PUDO DEVOLVER theme_mode a «' + modo + '»: ponlo a mano en el panel (menú de usuario)')
}
let CORTANDO = false
const corta = async (senal) => {
    if (CORTANDO) return
    CORTANDO = true
    console.log('cortado (' + senal + '): se devuelve lo que la pasada cambió')
    await devuelveModo()
    try {
        if (conectado(NAVEGADOR)) await NAVEGADOR.close()
    } catch (e) {
        //Ya cerrado: nada que hacer.
    }
    if (MARCA_INTENTOS !== null) podaIntentos()
    process.exit(130)
}
process.on('SIGINT', () => corta('SIGINT'))
process.on('SIGTERM', () => corta('SIGTERM'))

;(async () => {
    const t0 = Date.now()
    if (OSCURO && hay('sin-sesion')) {
        console.error('--oscuro necesita sesión: el modo de color es del usuario del recorrido.')
        process.exit(2)
    }
    //`--sin-sesion` tiene que RENUNCIAR a la sesión, no solo tolerar que falte: con credenciales en
    //el archivo, antes entraba igual y la opción no medía lo que decía medir.
    const cred = hay('sin-sesion') ? null : credenciales()
    if (!cred && !hay('sin-sesion')) {
        console.error('No hay credenciales en ' + AJUSTES + ' (' + USUARIO_CLAVE + '/' + CLAVE_CLAVE + ').')
        console.error('Se para: recorrer el panel sin sesión mide otra cosa. Con --sin-sesion se hace a propósito.')
        process.exit(2)
    }
    if (ALTO <= 0) {
        console.error('--alto tiene que ser un entero positivo, y llegó ' + JSON.stringify(ALTO_TEXTO) + '.')
        process.exit(2)
    }
    if (FORMATO !== 'png' && FORMATO !== 'webp') {
        console.error('--formato es png o webp, y llegó ' + JSON.stringify(FORMATO) + '.')
        process.exit(2)
    }
    if (CALIDAD_DADA && FORMATO !== 'webp') {
        console.error('--calidad solo vale con --formato webp: el PNG no tiene pérdida.')
        process.exit(2)
    }
    if (CALIDAD < 1 || CALIDAD > 100) {
        console.error('--calidad va de 1 a 100, y llegó ' + JSON.stringify(CALIDAD_TEXTO) + '.')
        process.exit(2)
    }
    if (TOPE_ALTO <= 0) {
        console.error('--tope-alto tiene que ser un entero positivo, y llegó ' + JSON.stringify(TOPE_ALTO_TEXTO) + '.')
        process.exit(2)
    }
    if (ANCHO <= 0) {
        console.error('--ancho tiene que ser un entero positivo, y llegó ' + JSON.stringify(ANCHO_TEXTO) + '.')
        process.exit(2)
    }
    if (!fs.existsSync(EJECUTABLE)) {
        console.error('No existe el navegador ' + EJECUTABLE + '. Se para: instalar uno es del PO.')
        process.exit(2)
    }
    //Con `--sin-sesion` el perfil es OTRO: el de siempre guarda la cookie del recorrido anterior, así
    //que reutilizarlo medía una visita con sesión llamándola sin sesión.
    const perfil = hay('sin-sesion') ? PERFIL + '-sin-sesion' : PERFIL
    //Antes de lanzar el navegador: si falta una de las dos, se para sin dejarlo abierto.
    const rutasDeSesion = !cred ? null : RECETAS !== null ? { panel: RECETAS.panel, acceso: RECETAS.login } : { panel: rutaPorNombre('admin'), acceso: rutaPorNombre('users-form-login') }
    if (OSCURO) {
        //Escribe en la base local (la meta del usuario): con su respaldo antes, como cualquier escritura de una prueba.
        try {
            execFileSync(path.join(RAIZ, 'bin', 'cli'), ['db-backup'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
            console.log('modo oscuro: db-backup hecho')
        } catch (e) {
            console.error('Se para: --oscuro escribe en la base y db-backup falló.')
            process.exit(2)
        }
    }
    if (cred) marcaIntentos()
    const navegador = await puppeteer.launch(opcionesDelNavegador(perfil))
    NAVEGADOR = navegador
    SESION = { cred, rutas: rutasDeSesion, perfil }
    console.log('navegador: ' + (await navegador.version()) + ' · ejecutable: ' + EJECUTABLE)
    console.log('perfil: ' + perfil + (CAPTURAS ? ' · capturas: ' + CAPTURAS : ' · sin capturas'))
    console.log('oculto en las capturas: ' + (OCULTA.length ? OCULTA.join(', ') : 'nada'))
    console.log('rellenado en las capturas: ' + (RELLENA.length ? RELLENA.map((r) => r.selector).join(', ') : 'nada'))
    if (CAPTURAS) console.log('formato: ' + FORMATO + (FORMATO === 'webp' ? ' · calidad ' + CALIDAD : '') + ' · prefijos de prueba: ' + (SIN_PREFIJOS ? 'quitados (sin escribir la captura si queda alguno)' : 'a la vista'))
    const pagina = await navegador.newPage()
    PAGINA = pagina
    //Solo con una corrida de bin/con-marca: sin ella, las peticiones salen como siempre, sin interceptar.
    if (CORRIDA !== null) {
        const origen = new URL(BASE).origin
        await pagina.setRequestInterception(true)
        pagina.on('request', (req) => {
            const cabeceras = cabecerasDe(req, origen)
            return cabeceras === null ? req.continue() : req.continue({ headers: cabeceras })
        })
    }
    await pagina.setViewport({ width: ANCHO, height: ALTO })
    let conSesion = false
    //Sin sesión de verdad: el perfil de --sin-sesion también persiste, y un token que quedara en él la reponía.
    if (!cred) await borraSesion(pagina)
    if (cred) {
        conSesion = await entra(pagina, cred, rutasDeSesion)
        console.log('sesión por el formulario: ' + (conSesion ? 'sí' : 'NO'))
        if (!conSesion) {
            console.error('Se para: sin sesión, las pantallas del panel responden otra cosa.')
            await navegador.close()
            podaIntentos()
            process.exit(2)
        }
    }
    if (OSCURO) {
        const previo = await pagina.evaluate(() => document.documentElement.dataset.theme || '')
        if (!['light', 'dark', 'auto'].includes(previo)) {
            console.error('Se para: no se pudo leer el modo de color del usuario («' + previo + '»).')
            await navegador.close()
            podaIntentos()
            process.exit(2)
        }
        MODO_PREVIO = previo
        const puesto = await ponModo(pagina, 'dark')
        console.log('modo oscuro: theme_mode era «' + previo + '»; ' + (puesto ? 'puesto a «dark»' : 'NO SE PUDO PONER «dark»'))
        if (!puesto) {
            await devuelveModo()
            await navegador.close()
            podaIntentos()
            process.exit(2)
        }
    }
    //Si Chromium se cierra a mitad, lo ya mirado se informa y la salida es 2: perder el informe entero era peor.
    const informes = []
    let cerrando = false
    let cortado = false
    navegador.on('disconnected', () => { if (!cerrando) cortado = true })
    for (const [orden, ruta] of PANTALLAS.entries()) {
        if (cortado) break
        try {
            informes.push(await mira(pagina, ruta, RECETAS === null ? null : RECETAS.captures[orden]))
        } catch (e) {
            informes.push({ ruta, url: '', fallo: 'la captura falló: ' + e.message.split('\n')[0], estado: 0, imagenes: 0, rotas: [], enVerde: [], consola: ['FALLÓ LA PANTALLA: ' + e.message.split('\n')[0]], fallidas: [], captura: null, medida: null, ocultos: [], rellenos: [], zz: 0 })
        }
    }
    cerrando = true
    await devuelveModo()
    if (!cortado && conectado(navegador)) await navegador.close()

    if (RECETAS !== null) {
        //Una que no llegó a mirarse (Chromium se cerró) falta en el resultado, y quien lo lee la da por no hecha.
        fs.writeFileSync(path.join(CAPTURAS, 'resultado.json'), JSON.stringify(informes.map((i, orden) => ({
            name: i.ruta,
            reasons: motivosDeRechazo(i, RECETAS.captures[orden], BASE),
            file: i.captura !== null && i.captura.escrita ? i.captura.archivo : null,
            height: i.captura !== null ? i.captura.alto : 0,
            cropped: i.captura !== null && i.captura.recortada,
            notSeeded: RECETAS.captures[orden].notSeeded === true,
        })), null, 1))
    }

    console.log('')
    let hallazgos = 0
    for (const i of informes) {
        const problemas = (i.fallo ? 1 : 0) + i.rotas.length + i.enVerde.length + i.consola.length + i.fallidas.length + (i.zz > 0 ? 1 : 0)
        hallazgos += problemas
        console.log((problemas === 0 ? 'LIMPIA  ' : 'HALLAZGO') + '  ' + i.ruta +
            '  HTTP ' + i.estado + ' · ' + i.imagenes + ' imagen(es)')
        if (i.fallo) console.log('   RECETA: ' + i.fallo)
        for (const r of i.rotas) {
            console.log('   IMAGEN ROTA: src=' + JSON.stringify(r.src) + (r.src === '' || r.src === null ? '  (vacío: no da ningún 404)' : '') +
                ' · visible=' + r.visible)
        }
        for (const v of i.enVerde) {
            console.log('   ERROR EN VERDE: clases=' + JSON.stringify(v.clases) + ' · texto=' + JSON.stringify(v.texto))
        }
        for (const c of i.consola) console.log('   CONSOLA: ' + c)
        for (const f of i.fallidas) console.log('   PETICIÓN FALLIDA: ' + f.motivo + ' · ' + f.url)
        if (MIDE) console.log('   MEDIDA: ' + JSON.stringify(i.medida))
        for (const o of i.rellenos) {
            console.log('   rellenado: ' + o.selector + ' · ' + (o.error === null ? o.cuantos + ' campo(s)' : 'NO: ' + o.error))
        }
        for (const o of i.ocultos) {
            console.log('   oculto: ' + o.selector + ' · ' + (o.error === null ? o.cuantos + ' elemento(s)' : 'SELECTOR INVÁLIDO: ' + o.error))
        }
        if (i.zz > 0) {
            console.log('   DATOS DE PRUEBA, LLAVES O RUTAS INTERNAS VISIBLES tras la máscara: ' + i.captura.prefijos.restantes + ' «zz», ' +
                i.captura.prefijos.llavesRestantes + ' llave(s) y ' + i.captura.prefijos.internos + ' ruta(s) interna(s) o cita(s) de código' +
                ' · captura NO escrita: ' + i.captura.archivo)
        }
        if (i.captura && i.captura.escrita) {
            console.log('   captura: ' + i.captura.archivo + ' · ' + ANCHO + '×' + i.captura.alto + ' px · contenedor: ' +
                i.captura.contenedor + (i.captura.recortada ? (i.captura.tope < TOPE_EFECTIVO ? ' · cortada a los ' + i.captura.tope + ' px de su receta' : TOPE_EFECTIVO < TOPE_ALTO ? ' · recortada a ' + WEBP_MAX_ALTO + ' px: el máximo de WebP' : ' · RECORTADA al tope de ' + TOPE_ALTO + ' px') : '') +
                ' · correos tapados: ' + i.captura.correos +
                (i.captura.prefijos ? ' · prefijos quitados: ' + i.captura.prefijos.sustituidos + ' (quedan ' + i.captura.prefijos.restantes + ')' +
                    ' · IP cambiadas: ' + i.captura.prefijos.ips + ' · llaves tapadas: ' + i.captura.prefijos.llaves + ' (quedan ' + i.captura.prefijos.llavesRestantes + ')' : '') +
                (i.captura.omitidos ? ' · ' + i.captura.omitidos + ' iframe(s) sin enmascarar (otro origen)' : ''))
        }
    }
    console.log('')
    const tapados = informes.reduce((t, i) => t + (i.captura ? i.captura.correos : 0), 0)
    console.log(informes.length + ' pantalla(s) · ' + hallazgos + ' hallazgo(s) · ' +
        (CAPTURAS ? 'correos tapados: ' + tapados + ' · ' : '') + ((Date.now() - t0) / 1000).toFixed(1) + ' s')
    console.log('lo que este recorrido NO mira: flujos de formulario, diseño, lo que aparece tras un clic.')
    if (cortado) {
        console.log('CHROMIUM SE CERRÓ a mitad del recorrido: informe PARCIAL, ' + informes.length + ' de ' + PANTALLAS.length + ' pantalla(s); sin mirar: '
            + PANTALLAS.filter((r) => !informes.some((i) => i.ruta === r)).join(', '))
    }
    if (MARCA_INTENTOS !== null) podaIntentos()
    process.exit(cortado ? 2 : hallazgos === 0 ? 0 : 1)
})().catch(async (e) => {
    console.error('FALLÓ: ' + e.message)
    await devuelveModo()
    if (MARCA_INTENTOS !== null) podaIntentos()
    process.exit(2)
})
