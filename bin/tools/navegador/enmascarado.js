/**
 * enmascarado.js — tapa las direcciones de correo de la pantalla antes de capturarla.
 *
 * Lo usan la plana (recorrido-por-secciones.js) y recorrer.js, para que las dos capturas salgan igual de tapadas: las
 * capturas se comparten con terceros. Sustituye el texto, el value de los campos (menos las contraseñas) y todos los
 * atributos (data-*, title, placeholder, aria-label, alt, href de mailto:…; menos src y srcset, que recargarían la
 * imagen), también en los iframes del mismo origen; y el correo que la vista recorta tras la @ («ana@ejem…»). No tapa un
 * correo recortado ANTES de su @, ni uno pintado en una imagen, un canvas o un `content` de CSS, ni dentro de un iframe
 * de otro origen: esos marcos se cuentan como omitidos.
 *
 * quitaPrefijosDePrueba() (--sin-prefijos de recorrer.js) quita de lo que se ve el prefijo «zz» de los datos de prueba
 * y las llaves de MapBox, cambia las direcciones IP por las de documentación, y cuenta lo que quede: con algo visible, la captura no se escribe.
 */
'use strict'

const path = require('path')
//La raíz del repositorio en esta máquina, calculada: una ruta absoluta en una captura delata el servidor.
const RAIZ = path.resolve(__dirname, '..', '..', '..')

const SUSTITUTO = 'correo@ejemplo.com'

//La llave de MapBox (pk. pública, sk. secreta) viaja en la consulta de sus peticiones y en sus errores de consola;
//quitaPrefijosDePrueba() la tapa también en la página.
const LLAVE = /\b([ps]k)\.[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*/g

//Sustituye las direcciones de correo visibles en todos los marcos que se dejan evaluar. Devuelve cuántas.
async function enmascaraCorreos(pagina) {
    let total = 0
    let omitidos = 0
    for (const marco of pagina.frames()) {
        try {
            total += await marco.evaluate((sustituto) => {
                let n = 0
                //La segunda tapa lo que la vista recortó tras la @; lo ya sustituido no se cuenta dos veces.
                const cambia = (t) => t
                    .replace(/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/g, (m) => { if (m === sustituto) return m; n++; return sustituto })
                    .replace(/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]*(?:\.\.\.|…)/g, (m) => { if (m.startsWith(sustituto)) return m; n++; return sustituto })
                if (!document.body) return 0
                const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
                for (let t = w.nextNode(); t; t = w.nextNode()) {
                    const v = cambia(t.nodeValue)
                    if (v !== t.nodeValue) t.nodeValue = v
                }
                for (const el of Array.from(document.querySelectorAll('input, textarea'))) {
                    if (typeof el.value === 'string' && el.type !== 'password') { const v = cambia(el.value); if (v !== el.value) el.value = v }
                }
                for (const el of Array.from(document.body.querySelectorAll('*'))) {
                    for (const a of Array.from(el.attributes)) {
                        if (a.name === 'src' || a.name === 'srcset' || (a.name === 'value' && el.type === 'password')) continue
                        const v = cambia(a.value)
                        if (v !== a.value) el.setAttribute(a.name, v)
                    }
                }
                return n
            }, SUSTITUTO)
        } catch (e) {
            omitidos++ //otro origen o marco desprendido
        }
    }
    return { correos: total, omitidos }
}

/**
 * Cambia las direcciones IP por las de documentación. Corre también DENTRO de la página, así que no puede usar nada de
 * fuera. No toca las locales (127.x, ::1, 0.0.0.0), que no dicen nada de nadie, ni las de documentación, ni «120.0.0.0»
 * (la versión de un navegador, o una red entera). Una versión de tres cifras, una hora o una fecha no casan.
 */
function tapaIPs(texto) {
    const v6 = texto.replace(/(?<![\p{L}\p{N}_:.])(?:[0-9a-f]{0,4}:){2,7}(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f]{0,4})(?![\p{L}\p{N}_:])/giu, (m) => {
        const grupos = m.split(':').length + (m.includes('.') ? 1 : 0)
        //Sin «::» tiene que estar entera: «10:20:30» es una hora. Sin una cifra, «::» es código.
        if (!/\d/.test(m) || m.split('::').length > 2 || (!m.includes('::') && grupos !== 8)) return m
        return m === '::1' || /^2001:0?db8:/i.test(m) ? m : '2001:db8::10'
    })
    return v6.replace(/(?<![\p{L}\p{N}_.])(?:\d{1,3}\.){3}\d{1,3}(?![\p{L}\p{N}_]|\.\d)/gu, (m) => {
        if (m.split('.').some((n) => Number(n) > 255)) return m
        return /^(?:127\.|\d+\.0\.0\.0$|192\.0\.2\.|198\.51\.100\.|203\.0\.113\.)/.test(m) ? m : '203.0.113.10'
    })
}

//Lo que se ve, y solo eso: los nodos de texto que se pintan, el value de los campos (menos contraseñas) y los atributos
//que el navegador enseña (title, alt, placeholder, aria-*). Un data-* no se ve: ni se toca ni se cuenta.
//
//Los datos de prueba llevan «zz» delante (ADR 0010): «zz-<palabra>-<resto>» pasa a «<Resto>», con los guiones como
//espacios; cualquier otro «zz» con guion o espacio al principio de palabra se quita («Zz Agente Principal», el nombre
//de los usuarios de prueba, pasa a «Agente Principal»), y «Zz» como palabra entera pasa a «Ana». Las llaves de MapBox
//(«pk.»/«sk.») quedan «pk.…», y las direcciones IP, las de documentación. Después se cuenta lo que quede de las dos cosas: quien captura NO dispara si queda algo.
//
//Y lo que no se tapa, porque no hay con qué sustituirlo: rutas internas (la raíz del repositorio, «/var/www/», «/home/»)
//y citas de código («<archivo>.php:<línea>»). Se cuentan en «internos»; con alguna, quien captura NO dispara.
//Devuelve { sustituidos, restantes, llaves, llavesRestantes, ips, internos, omitidos }.
async function quitaPrefijosDePrueba(pagina) {
    let sustituidos = 0
    let restantes = 0
    let llaves = 0
    let llavesRestantes = 0
    let ips = 0
    let internos = 0
    let omitidos = 0
    for (const marco of pagina.frames()) {
        try {
            //Como texto: así corre aunque la página prohíba eval.
            await marco.evaluate('window.pcsTapaIPs = ' + tapaIPs.toString() + '; true')
            const r = await marco.evaluate((llaveFuente, raiz) => {
                let n = 0
                let direcciones = 0
                const sinIPs = (t) => { const v = window.pcsTapaIPs(t); if (v !== t) direcciones++; return v }
                let rutas = 0
                const CITA = /[\w.\/-]+\.php:\d+/g
                const veces = (t, aguja) => (aguja === '' ? 0 : t.split(aguja).length - 1)
                let k = 0
                let quedan = 0
                let quedanLlaves = 0
                //Sin letra ni cifra delante: «buzz-» no es un prefijo.
                const GUION = /(?<![\p{L}\p{N}])zz-[\p{L}\p{N}]+-([\p{L}\p{N}_-]+)/giu
                //Lo demás con «zz» y guion o espacio: «Zz Agente» → «Agente», «Zz-Modificado» → «Modificado», y un «Zz » que
                //el nombre deja solo en su nodo desaparece.
                const SUELTO = /(?<![\p{L}\p{N}])zz[-\s]+(\p{L}?)/giu
                //«Zz» como palabra entera es el nombre de pila de los usuarios de prueba («Hola, Zz.»): pasa a «Ana».
                const PALABRA = /(?<![\p{L}\p{N}])zz(?![\p{L}\p{N}])/giu
                const RESTO = /(?<![\p{L}\p{N}])zz(?:[-\s]|(?![\p{L}\p{N}]))/giu
                const LLAVE = new RegExp(llaveFuente, 'g')
                const mayuscula = (t) => t.charAt(0).toUpperCase() + t.slice(1)
                const cambia = (t) => sinIPs(t)
                    .replace(LLAVE, (m, tipo) => { k++; return tipo + '.…' })
                    .replace(GUION, (m, resto) => { n++; return mayuscula(resto.replace(/[-_]+/g, ' ').trim()) })
                    .replace(SUELTO, (m, letra) => { n++; return letra.toUpperCase() })
                    .replace(PALABRA, () => { n++; return 'Ana' })
                const cuenta = (t) => {
                    quedan += (t.match(RESTO) || []).length
                    quedanLlaves += (t.match(LLAVE) || []).length
                    rutas += veces(t, raiz) + veces(t, '/var/www/') + veces(t, '/home/') + (t.match(CITA) || []).length
                }
                if (!document.body) return { n: 0, k: 0, direcciones: 0, quedan: 0, quedanLlaves: 0, rutas: 0 }
                const mudo = (el) => el.closest('script, style, noscript, template') !== null
                const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
                for (let t = w.nextNode(); t; t = w.nextNode()) {
                    if (t.parentElement === null || mudo(t.parentElement)) continue
                    const v = cambia(t.nodeValue)
                    if (v !== t.nodeValue) t.nodeValue = v
                    cuenta(t.nodeValue)
                }
                for (const el of Array.from(document.querySelectorAll('input, textarea'))) {
                    if (typeof el.value !== 'string' || el.type === 'password' || el.type === 'hidden') continue
                    const v = cambia(el.value)
                    if (v !== el.value) el.value = v
                    cuenta(el.value)
                }
                const visible = (nombre) => nombre === 'title' || nombre === 'alt' || nombre === 'placeholder' || nombre.startsWith('aria-')
                for (const el of Array.from(document.body.querySelectorAll('*'))) {
                    if (mudo(el)) continue
                    for (const a of Array.from(el.attributes)) {
                        if (!visible(a.name)) continue
                        const v = cambia(a.value)
                        if (v !== a.value) el.setAttribute(a.name, v)
                        cuenta(v)
                    }
                }
                return { n, k, direcciones, quedan, quedanLlaves, rutas }
            }, LLAVE.source, RAIZ)
            sustituidos += r.n
            llaves += r.k
            ips += r.direcciones
            restantes += r.quedan
            llavesRestantes += r.quedanLlaves
            internos += r.rutas
        } catch (e) {
            omitidos++ //otro origen o marco desprendido
        }
    }
    return { sustituidos, restantes, llaves, llavesRestantes, ips, internos, omitidos }
}

const tapaLlaves = (texto) => (typeof texto === 'string' ? texto.replace(LLAVE, '$1.…') : texto)

//Toda la salida del recorrido pasa por tapaLlaves(): un mensaje nuevo que imprima una dirección no puede saltárselo.
function tapaLlavesEnLaSalida() {
    for (const metodo of ['log', 'error', 'warn', 'info']) {
        const original = console[metodo].bind(console)
        console[metodo] = (...partes) => original(...partes.map(tapaLlaves))
    }
}

module.exports = { SUSTITUTO, tapaIPs, enmascaraCorreos, quitaPrefijosDePrueba, tapaLlaves, tapaLlavesEnLaSalida }
