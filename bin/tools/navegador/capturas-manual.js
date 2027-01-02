/**
 * capturas-manual.js — hace las capturas del manual del panel que se le piden, cada una con su receta.
 *
 * La receta (src/app/manual/framework/captures.json y, en un proyecto, src/app/manual/proyecto/captures.json) dice la ruta
 * por su nombre, el usuario y qué pulsar, ocultar o rellenar. Las direcciones las da esta instalación con
 * «bin/cli manual-captures». La captura la hace bin/navegador en un temporal, y solo una buena pasa a su sitio.
 */
'use strict'

const fs = require('fs')
const os = require('os')
const path = require('path')
const { spawnSync } = require('child_process')

const RAIZ = path.resolve(__dirname, '..', '..', '..')
const ES_CLON = fs.existsSync(path.join(RAIZ, '.piecesphp-distribution'))
const ANCHO = 1440
//En un proyecto van a lo suyo: una actualización del framework sobrescribe framework/.
const DESTINO = path.join(RAIZ, 'src', 'app', 'manual', ES_CLON ? 'proyecto' : 'framework', 'es', 'img')
const DEL_FRAMEWORK = path.join(RAIZ, 'src', 'app', 'manual', 'framework', 'es', 'img')
//Los avisos del panel los ve quien entra, no son de la pantalla.
const SIEMPRE_OCULTO = '.system-alert-nags'
const CON_VALOR = ['base', 'usuario-var', 'clave-var', 'ajustes', 'ejecutable', 'perfil', 'espera', 'motivo']
const SIN_VALOR = ['todas', 'con-datos-reales', 'pendientes', 'sin-cambio', 'help']

const AYUDA = `Uso: bin/capturas-manual [opciones] <nombre>…
     bin/capturas-manual                                  lista las capturas y no hace nada
     bin/capturas-manual --todas                          hace las que tienen receta
     bin/capturas-manual --pendientes                     qué pantallas cambiaron después de su captura o su capítulo
     bin/capturas-manual --sin-cambio <ruta>… --motivo "<por qué>"   las da por buenas como están

Cada captura sale de su receta: src/app/manual/framework/captures.json y, para añadir las tuyas o cambiar una,
src/app/manual/proyecto/captures.json (la del mismo nombre sustituye entera a la del framework):

  "<nombre>": {
    "route": "<nombre de la ruta>",            la pantalla
    "user": "root",                            o «anonymous» (sin entrar), o un tipo: «admin-general», «general»…
    "from": {"route": "…", "link": "<sel>"},   si pide un registro: la lista y su enlace; se abre el primero
    "redirectsTo": "<ruta>",                   si la pantalla redirige a otra a propósito
    "click": ["<sel>"],                        lo que se pulsa antes, como una pestaña
    "hide": ["<sel>"],                         lo que no sale; si no está, la captura no vale
    "fill": {"<sel>": "<texto>"},              lo que se escribe encima de un dato real; igual
    "hideIfPresent": […], "fillIfPresent": {…}  lo mismo, para lo que puede no estar
    "maxHeight": 2400,                         dónde se corta una pantalla muy larga
    "needs": "<qué tiene que haber>"           se recuerda antes de hacerla
  }

Se guarda en WebP, a ${ANCHO} de ancho, en ${path.relative(RAIZ, DESTINO)}/<nombre>.webp. Si sale mal, la que había no se toca.
Después, bin/manual la publica.

Opciones (las de bin/navegador):
  --base <url>            la instalación; en un proyecto es obligatoria, aquí o en PCSPHP_WALK_BASE
  --usuario-var <VAR> --clave-var <VAR>   entra siempre con este usuario, sea cual sea el de la receta
  --ajustes <archivo>     de dónde salen las credenciales (por omisión .claude/settings.local.json, en «env»)
  --con-datos-reales      abre un registro aunque no haya datos de prueba sembrados: mira la imagen antes de publicarla
  --ejecutable <ruta>     el navegador (por omisión /usr/bin/chromium)
  --perfil <dir>, --espera <ms>

Credenciales: PCSPHP_WALK_USER y PCSPHP_WALK_PASS para «root»; para un tipo, PCSPHP_AGENTE_<TIPO>_USER y
PCSPHP_AGENTE_<TIPO>_PASS, con el tipo en mayúsculas y guiones bajos (admin-general: PCSPHP_AGENTE_ADMIN_GENERAL_USER).`

function para(mensajes) {
    for (const mensaje of [].concat(mensajes)) console.error(mensaje)
    process.exit(2)
}

function argumentos() {
    const opciones = {}
    const nombres = []
    const lista = process.argv.slice(2)
    while (lista.length) {
        const uno = lista.shift()
        if (uno === '-h') { opciones.help = true; continue }
        if (!uno.startsWith('--')) { nombres.push(uno.replace(/\.webp$/, '')); continue }
        const nombre = uno.slice(2)
        if (SIN_VALOR.includes(nombre)) { opciones[nombre] = true; continue }
        if (!CON_VALOR.includes(nombre)) para('Opción desconocida: ' + uno + '. Mira bin/capturas-manual --help.')
        if (lista.length === 0 || lista[0] === '' || lista[0].startsWith('--')) para(uno + ' necesita un valor.')
        opciones[nombre] = lista.shift()
    }
    return { opciones, nombres }
}

function cli(accion) {
    const r = spawnSync(path.join(RAIZ, 'bin', 'cli'), accion, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
    return { codigo: r.status, salida: ((r.stdout || '') + (r.stderr || '')).trim() }
}

const noExiste = (salida) => /acci[óo]n no reconocida/i.test(salida)

//Un fallo de la terminal es un JSON con toda su traza: de él solo interesa el mensaje.
function resume(salida) {
    const mensaje = /"message":"((?:[^"\\]|\\.)*)"/.exec(salida)
    return (mensaje !== null ? JSON.parse('"' + mensaje[1] + '"') : salida.split('\n').filter(Boolean).pop() || 'nada').slice(0, 300)
}

//La terminal parte cada argumento por «=» y se queda con el primer trozo: el motivo se guardaría cortado.
const motivoValido = (motivo) => !motivo.includes('=')

//Lo que mira si una pantalla cambió: otra acción de la terminal. Sin ella no se calla, se dice.
function pantallas(accion) {
    const r = cli(['manual-screens', ...accion])
    if (noExiste(r.salida)) para('Esta copia no tiene la acción «manual-screens» de bin/cli: no se puede saber qué pantallas cambiaron.')
    console.log(r.salida)
    process.exit(r.codigo === 0 ? 0 : 1)
}

function recetas(nombres) {
    const r = cli(['manual-captures', 'json=yes', ...(nombres.length ? ['captures=' + nombres.join(',')] : [])])
    const linea = r.salida.split('\n').map((l) => l.replace(/\x1b\[\d+m/g, '').trim()).find((l) => l.startsWith('manual-captures: {'))
    if (linea === undefined) {
        if (resume(r.salida).includes('captures.json')) para('Ninguna receta se puede leer: ' + resume(r.salida))
        para(['bin/cli manual-captures no dio las recetas. De esta instalación salen las direcciones de las rutas: tiene que estar configurada y con su base de datos en marcha (prueba bin/cli help). Dijo:',
            resume(r.salida)])
    }
    return JSON.parse(linea.slice('manual-captures: '.length))
}

const variablesDe = (usuario, opciones) => opciones['usuario-var']
    ? [opciones['usuario-var'], opciones['clave-var']]
    : ['USER', 'PASS'].map((v) => (usuario === 'root' ? 'PCSPHP_WALK_' : 'PCSPHP_AGENTE_' + usuario.toUpperCase().replace(/-/g, '_') + '_') + v)

//Las dimensiones salen del propio archivo: un WebP a medias o de otro tamaño no sustituye a nada.
function anchoWebp(archivo) {
    const b = Buffer.alloc(30)
    const f = fs.openSync(archivo, 'r')
    try { fs.readSync(f, b, 0, 30, 0) } finally { fs.closeSync(f) }
    if (b.toString('latin1', 0, 4) !== 'RIFF' || b.toString('latin1', 8, 12) !== 'WEBP') return 0
    const tipo = b.toString('latin1', 12, 16)
    if (tipo === 'VP8X') return 1 + b.readUIntLE(24, 3)
    if (tipo === 'VP8 ') return b.readUInt16LE(26) & 0x3fff
    return tipo === 'VP8L' ? 1 + (b.readUInt16LE(21) & 0x3fff) : 0
}

//Copia al lado y renombra: si se corta a mitad, la que había sigue entera.
function pone(origen, nombre) {
    fs.mkdirSync(DESTINO, { recursive: true })
    const destino = path.join(DESTINO, nombre + '.webp')
    const provisional = path.join(DESTINO, '.' + nombre + '.webp.nueva')
    try {
        fs.copyFileSync(origen, provisional)
        fs.renameSync(provisional, destino)
    } finally {
        fs.rmSync(provisional, { force: true })
    }
    return path.relative(RAIZ, destino)
}

function lista(datos) {
    for (const c of datos.captures) {
        const propia = ES_CLON && fs.existsSync(path.join(DESTINO, c.name + '.webp'))
        const hay = propia ? 'la del proyecto' : fs.existsSync(path.join(DEL_FRAMEWORK, c.name + '.webp')) ? (ES_CLON ? 'la del framework' : 'hecha') : 'sin hacer'
        console.log(c.name + ' · ' + (c.problem !== null ? 'NO SE PUEDE: ' + c.problem : c.route + ' · ' + c.user + (c.origin === 'proyecto' ? ' · receta del proyecto' : '')) + ' · ' + hay)
    }
    console.log('\n' + datos.captures.length + ' captura(s). Nada hecho: di cuáles (bin/capturas-manual <nombre>…) o --todas. Ayuda: --help.')
}

//Todo lo que falta, de una vez y antes de abrir el navegador.
function falta(datos, opciones) {
    const mal = []
    for (const c of datos.captures) if (c.problem !== null && !opciones.todas) mal.push(c.name + ': ' + c.problem + '.')
    if (!fs.existsSync(path.join(RAIZ, 'node_modules', 'puppeteer-core'))) mal.push('Falta node_modules/puppeteer-core: se pone con «npm install» en ' + RAIZ + '.')
    if (!fs.existsSync(opciones.ejecutable || '/usr/bin/chromium')) mal.push('No existe el navegador ' + (opciones.ejecutable || '/usr/bin/chromium') + ': instala Chromium o di dónde está con --ejecutable.')
    if (ES_CLON && !opciones.base && !process.env.PCSPHP_WALK_BASE) mal.push('Falta la dirección de esta instalación: --base https://tu-proyecto.localhost/, o la variable PCSPHP_WALK_BASE.')
    if (Boolean(opciones['usuario-var']) !== Boolean(opciones['clave-var'])) mal.push('--usuario-var y --clave-var van juntas.')
    const usuarios = [...new Set(datos.captures.filter((c) => c.problem === null && c.user !== 'anonymous').map((c) => c.user))]
    const ajustes = opciones.ajustes || path.join(RAIZ, '.claude', 'settings.local.json')
    let entorno = {}
    try { entorno = JSON.parse(fs.readFileSync(ajustes, 'utf8')).env || {} } catch (e) { entorno = {} }
    for (const usuario of usuarios) {
        const sin = variablesDe(usuario, opciones).filter((v) => v && !entorno[v])
        if (sin.length) mal.push('Falta el usuario «' + usuario + '»: escribe ' + sin.join(' y ') + ' en «env» de ' + ajustes + ', o entra con otro con --usuario-var y --clave-var.')
    }
    return mal
}

function grupo(datos, capturas, opciones, temporal) {
    const anonimo = capturas[0].user === 'anonymous'
    const carpeta = path.join(temporal, capturas[0].user)
    fs.mkdirSync(carpeta)
    const archivo = path.join(temporal, capturas[0].user + '.json')
    fs.writeFileSync(archivo, JSON.stringify({ panel: datos.panel, login: datos.login, captures: capturas.map((c) => ({ ...c, login: datos.loginPattern })) }))
    const orden = ['--recetas', archivo, '--capturas', carpeta, '--ancho', String(ANCHO), '--formato', 'webp', '--calidad', '80', '--sin-prefijos', '--oculta', SIEMPRE_OCULTO]
    for (const o of ['base', 'ajustes', 'ejecutable', 'perfil', 'espera']) if (opciones[o]) orden.push('--' + o, opciones[o])
    if (anonimo) orden.push('--sin-sesion')
    else {
        const [usuario, clave] = variablesDe(capturas[0].user, opciones)
        orden.push('--usuario-var', usuario, '--clave-var', clave)
    }
    const r = spawnSync(path.join(RAIZ, 'bin', 'navegador'), orden, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
    let resultado = []
    try { resultado = JSON.parse(fs.readFileSync(path.join(carpeta, 'resultado.json'), 'utf8')) } catch (e) { resultado = [] }
    const ultima = ((r.stderr || '').trim() || (r.stdout || '').trim()).split('\n').pop()
    return capturas.map((c) => resultado.find((i) => i.name === c.name) || { name: c.name, reasons: ['el navegador no llegó a hacerla: ' + ultima], file: null })
}

function apunta(hechas) {
    const r = cli(['manual-screens', 'captured=' + hechas.join(',')])
    if (r.codigo === 0 && !noExiste(r.salida)) {
        //Lo que queda al día lo dice la acción, no este guion: una pantalla puede pedir más capturas, o no vigilarse.
        console.log('\nEn el control de pantallas: ' + r.salida.replace(/\x1b\[\d+m/g, ''))
        return true
    }
    console.log('AVISO: las capturas están hechas, pero NO quedaron apuntadas como al día: ' +
        (noExiste(r.salida) ? 'esta copia no tiene la acción «manual-screens» de bin/cli.' : resume(r.salida)))
    return false
}

function principal() {
    const { opciones, nombres } = argumentos()
    if (opciones.help) { console.log(AYUDA); return 0 }
    if (opciones.pendientes) return pantallas([])
    if (opciones['sin-cambio']) {
        if (nombres.length === 0 || !opciones.motivo) para('--sin-cambio pide las rutas y un --motivo "<por qué>".')
        if (!motivoValido(opciones.motivo)) para('El --motivo no puede llevar «=»: la terminal lo cortaría ahí. Escríbelo sin él.')
        return pantallas(['no-change=' + nombres.join(','), 'reason=' + opciones.motivo])
    }
    if (opciones.motivo) para('--motivo va con --sin-cambio.')
    if (opciones.todas && nombres.length) para('--todas no lleva nombres.')
    const datos = recetas(nombres)
    if (!opciones.todas && nombres.length === 0) { lista(datos); return 0 }

    const mal = falta(datos, opciones)
    if (mal.length) para(mal.concat('No se abrió el navegador.'))
    const saltadas = datos.captures.filter((c) => c.problem !== null)
    const sinSembrar = (c) => c.problem === null && c.from && !datos.seeded && !opciones['con-datos-reales']
    const capturas = datos.captures.filter((c) => c.problem === null && !sinSembrar(c))
    for (const c of saltadas) console.log('SE SALTA  ' + c.name + ': ' + c.problem + '.')
    for (const c of capturas) if (c.needs) console.log('NECESITA  ' + c.name + ': ' + c.needs + '.')

    const hechas = []
    let fallos = saltadas.filter((c) => c.broken).length
    for (const c of datos.captures.filter(sinSembrar)) {
        fallos++
        console.log('NO SE HACE  ' + c.name + ': abriría un registro real, porque no hay datos de prueba. Siémbralos con bin/cli seed module=all escribir=yes, o pide --con-datos-reales a sabiendas.')
    }
    const temporal = fs.mkdtempSync(path.join(os.tmpdir(), 'pcsphp-capturas-'))
    try {
        for (const usuario of new Set(capturas.map((c) => c.user))) {
            for (const r of grupo(datos, capturas.filter((c) => c.user === usuario), opciones, temporal)) {
                const motivos = r.reasons.slice()
                if (motivos.length === 0 && (r.file === null || anchoWebp(r.file) !== ANCHO)) motivos.push('el archivo no es un WebP de ' + ANCHO + ' de ancho')
                if (motivos.length) {
                    fallos++
                    console.log('NO SALIÓ  ' + r.name + ' (' + usuario + '): ' + motivos.join(' · ') + '. La que había no se toca.')
                    continue
                }
                console.log('HECHA     ' + pone(r.file, r.name) + ' · ' + usuario + ' · ' + ANCHO + '×' + r.height + (r.cropped ? ' · cortada por abajo' : ''))
                if (r.notSeeded) console.log('          AVISO: el registro que enseña no lleva la marca de los sembrados; mírala antes de publicarla.')
                hechas.push(r.name)
            }
        }
    } finally {
        fs.rmSync(temporal, { recursive: true, force: true })
    }
    const apuntadas = hechas.length === 0 || apunta(hechas)
    console.log('\n' + hechas.length + ' hecha(s), ' + fallos + ' sin hacer' + (saltadas.length ? ', ' + saltadas.length + ' saltada(s)' : '') + '.' +
        (hechas.length ? ' Para verlas en el manual: bin/manual.' : ''))
    return fallos === 0 && apuntadas ? 0 : 1
}

process.exitCode = principal()
