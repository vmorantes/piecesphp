/**
 * recetas.js — llegar a la pantalla de una receta de captura y decidir si lo que se ve vale.
 *
 * Lo usa recorrer.js con --recetas, que es como bin/capturas-manual hace las del manual. La receta ya llega resuelta:
 * direcciones relativas a la instalación y, para saber dónde se ha acabado, expresiones regulares de la ruta.
 */
'use strict'

//Lo que se pinta con su propia dirección pero lo carga el sitio: un fallo aquí deja la pantalla a medias.
const TIPOS_QUE_IMPORTAN = ['document', 'xhr', 'fetch', 'script', 'stylesheet']

//El de las filas de bin/cli seed (ModuleSeeder::PREFIX).
const PREFIJO_SEMBRADO = 'zz-siembra-'

//Un fallo de la receta: lo que no encontró o dónde acabó. Con su mensaje basta, no hace falta la traza.
class FalloDeReceta extends Error {}

//La dirección sin la base de la instalación ni la barra final: es lo que casa con la expresión de una ruta.
function caminoDe(url, base) {
    const raiz = new URL(base).pathname
    const camino = decodeURIComponent(new URL(url, base).pathname)
    return (camino.startsWith(raiz) ? camino.slice(raiz.length) : camino.replace(/^\//, '')).replace(/\/$/, '')
}

const esDeRuta = (url, patron, base) => new URL(url, base).origin === new URL(base).origin && new RegExp(patron).test(caminoDe(url, base))

//Solo lee el href: pulsar un enlace de una tabla podría abrir otra pestaña, o no estar a la vista dentro de «…».
async function enlaceDelRegistro(pagina, receta, base) {
    let candidatos
    try {
        candidatos = await pagina.$$(receta.from.link)
    } catch (e) {
        throw new FalloDeReceta('el selector «' + receta.from.link + '» de la receta no vale: ' + e.message.split('\n')[0])
    }
    //Uno sembrado, si lo hay: tiene todos sus datos y no es de nadie. Si no, el primero.
    let primero = ''
    for (const candidato of candidatos) {
        const { href, sembrado } = await candidato.evaluate((el, prefijo) => {
            const a = el.closest('a[href]')
            const fila = el.closest('tr, .card')
            return { href: a === null ? '' : a.href, sembrado: fila !== null && fila.textContent.includes(prefijo) }
        }, PREFIJO_SEMBRADO)
        if (href === '' || !esDeRuta(href, receta.pattern, base)) continue
        if (sembrado) return href
        if (primero === '') primero = href
    }
    if (primero !== '') {
        //No lleva la marca de un dato de prueba: quien pide la captura tiene que saberlo.
        receta.notSeeded = true
        return primero
    }
    throw new FalloDeReceta('en la lista de «' + receta.from.route + '» no hay ningún enlace «' + receta.from.link + '» a esta pantalla (' +
        candidatos.length + ' candidato(s)): ¿la lista está vacía? Siembra datos de prueba con bin/cli seed module=all escribir=yes')
}

async function asienta(pagina, espera) {
    await pagina.waitForFunction(() => document.readyState === 'complete', { timeout: espera })
    await pagina.waitForNetworkIdle({ idleTime: 500, timeout: 15000 }).catch(() => null)
    await new Promise((res) => setTimeout(res, 800))
}

//La dirección de la pantalla: la suya, o la del primer registro de su lista.
async function direccionDeReceta(pagina, receta, base, espera) {
    if (!receta.from) return new URL(receta.path, base).href
    const r = await pagina.goto(new URL(receta.from.path, base).href, { waitUntil: 'networkidle2', timeout: espera })
    await asienta(pagina, espera)
    if (r === null || r.status() !== 200 || !esDeRuta(pagina.url(), receta.from.pattern, base)) {
        throw new FalloDeReceta('la lista «' + receta.from.route + '» no se abrió (HTTP ' + (r === null ? 0 : r.status()) + ', se acabó en «' + caminoDe(pagina.url(), base) + '»)')
    }
    return enlaceDelRegistro(pagina, receta, base)
}

async function pulsa(pagina, receta, espera) {
    for (const selector of receta.click || []) {
        let pulsado
        try {
            pulsado = await pagina.$eval(selector, (el) => { el.click(); return true }).catch((e) => {
                if (/failed to find element/i.test(e.message)) return false
                throw e
            })
        } catch (e) {
            throw new FalloDeReceta('no se pudo pulsar «' + selector + '»: ' + e.message.split('\n')[0])
        }
        if (!pulsado) throw new FalloDeReceta('no hay nada que pulsar en «' + selector + '»')
        //Un enlace tarda un instante en empezar a navegar: sin esto se mediría la página que se deja.
        await new Promise((res) => setTimeout(res, 300))
        await asienta(pagina, espera)
    }
}

/**
 * Por qué esta captura NO vale. Lista vacía: vale. Una mala no puede sustituir a la que hay, así que ante la duda, no.
 * No cuenta un recurso de otro sitio (un mapa, una fuente) ni un aviso de la consola.
 */
function motivosDeRechazo(informe, receta, base) {
    const motivos = []
    if (informe.fallo) motivos.push(informe.fallo)
    if (informe.estado !== 200) motivos.push('la pantalla respondió HTTP ' + informe.estado + (informe.estado === 403 ? ': el usuario de la receta no la puede ver' : ''))
    if (!informe.fallo && informe.url !== '' && !esDeRuta(informe.url, receta.arrival || receta.pattern, base)) {
        motivos.push(receta.login && esDeRuta(informe.url, receta.login, base) ? 'redirigió al inicio de sesión' : 'acabó en otra pantalla: «' + caminoDe(informe.url, base) + '»')
    }
    for (const c of informe.consola) if (/^(EXCEPCIÓN|NAVEGACIÓN): /.test(c)) motivos.push(c)
    for (const v of informe.enVerde) motivos.push('un error con aspecto de éxito: ' + v.texto)
    for (const r of informe.rotas) if (r.visible) motivos.push('una imagen rota a la vista: ' + JSON.stringify(r.src))
    for (const f of informe.fallidas) {
        //Lo que se aborta al cambiar de página no es un fallo de la pantalla.
        if (f.motivo === 'net::ERR_ABORTED' || !TIPOS_QUE_IMPORTAN.includes(f.tipo)) continue
        if (new URL(f.url, base).origin === new URL(base).origin && f.tipo !== 'document') motivos.push('petición fallida: ' + f.motivo + ' · ' + caminoDe(f.url, base))
    }
    if (!informe.fallo && informe.vacias > 0) motivos.push('la lista está vacía' + (receta.needs ? ', y la receta necesita ' + receta.needs : '; siembra datos de prueba con bin/cli seed module=all escribir=yes'))
    //Lo que se oculta o se rellena tapa algo: si el selector ya no lo encuentra, saldría en la imagen.
    for (const [que, campo, lista] of [['oculta', 'hideIfPresent', informe.ocultos], ['rellena', 'fillIfPresent', informe.rellenos]]) {
        for (const o of lista) {
            if (o.error !== null) motivos.push('el selector de lo que se ' + que + ' no vale: «' + o.selector + '»')
            else if (o.cuantos === 0 && !o.opcional) motivos.push('no está lo que se ' + que + ': «' + o.selector + '» (si puede faltar, va en `' + campo + '`)')
        }
    }
    if (informe.captura !== null && !informe.captura.escrita) motivos.push('quedaban a la vista datos de prueba, llaves o rutas internas')
    if (informe.captura === null && motivos.length === 0) motivos.push('no se llegó a hacer la captura')
    return motivos
}

module.exports = { FalloDeReceta, caminoDe, esDeRuta, direccionDeReceta, pulsa, motivosDeRechazo }
