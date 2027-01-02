// Compara dos versiones de un sitio en un navegador sin ventana: el diseño original y el adaptado, o tu carpeta site/ y el
// sitio publicado. Una ayuda para medir, no una puerta: la que cuenta para entregar es CHECK.html.
//
// Necesita Node 22 y Chrome, Chromium o Edge, sin nada que instalar. Abre un solo navegador, con un perfil temporal suyo, y
// una página cada vez; al terminar (también si falla o si se corta con Ctrl+C) lo cierra y borra el perfil.
// No envía ningún formulario: ni se pulsan, ni se deja que el JavaScript de la página los envíe durante la prueba.
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import http from 'node:http'
import https from 'node:https'
import os from 'node:os'
import path from 'node:path'

const USAGE = `Uso: node tools/site-compare.mjs --a=<carpeta site/ o dirección> --b=<carpeta site/ o dirección> [opciones]

Compara dos versiones del mismo sitio, página a página y a cada ancho.

  --a=, --b=        cada lado: una carpeta site/ (se sirve sola, en este equipo) o una dirección web
  --pages=          las páginas, separadas por comas: index,news,tema/pagina (por omisión, las de la carpeta)
  --widths=         los anchos en píxeles (por omisión 1440,390)
  --measure=        elements (por omisión), layout o all
                      elements  los elementos que se pueden tocar y se ven en un solo lado; y, en los dos, si «Cargar más»,
                                la búsqueda y los filtros de las listas hacen lo suyo y si los enlaces propios responden
                      layout    la caja de cada elemento visible: lo que se mueve más de 2 px, con las capturas
  --out=            la carpeta de los resultados (con layout, por omisión, una temporal)
  --routes-a=, --routes-b=
                    la ruta de una página que en ese lado se llama distinto: contact:contacto/,news:noticias/
  --block=          corta las peticiones que lleven ese trozo en su dirección (varios, separados por comas)
  --help            esta ayuda

En una carpeta, la página «x» es x.html, y «tema/x», pages/tema/x.html; en una dirección, index es la raíz y las demás, «x/».
Con elements pide por GET todos los enlaces propios de cada página, en los dos lados: no la lances contra un sitio donde
abrir un enlace haga algo (cerrar la sesión, borrar, confirmar).
Busca el navegador en los sitios de siempre, o donde diga la variable CHROME.

Sale con 0 si no hay diferencias, con 1 si las hay (o algo de las listas o de los enlaces falla) y con 2 si NO SE PUDO MEDIR
algo.`

const NAME = 'site-compare'
const OPTIONS = ['a', 'b', 'pages', 'widths', 'measure', 'out', 'routes-a', 'routes-b', 'block']
const TOLERANCE = 2
const LOAD_TIMEOUT = 30000
const LIST_TIMEOUT = 15000
const LINK_TIMEOUT = 15000
const COMMAND_TIMEOUT = 60000
const TYPES = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.mjs': 'text/javascript', '.json': 'application/json', '.svg': 'image/svg+xml', '.webp': 'image/webp', '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif', '.avif': 'image/avif', '.mp4': 'video/mp4', '.webm': 'video/webm', '.pdf': 'application/pdf', '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf' }

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))
//Los nombres y los textos vienen del diseño: un carácter de control movería el cursor o cambiaría el título de la terminal.
const printable = (text) => String(text).replace(/[\x00-\x08\x0B-\x1F\x7F-\x9F]/g, '')
const say = (text) => console.log(printable(text))
//En una sola línea: un salto dentro de un atributo escribiría líneas que no son de la comparación.
const inLine = (text) => printable(String(text).replace(/\s+/g, ' '))
const reasonOf = (error) => (error && error.message ? error.message : String(error))

//Lo que hay que cerrar pase lo que pase.
const opened = { browser: null, profile: null, servers: [], closing: null, interrupted: false }

function closeAll() {
	opened.closing ??= (async () => {
		opened.servers.forEach((server) => {
			server.close()
			server.closeAllConnections()
		})
		const { browser, profile } = opened
		if (browser && browser.pid && browser.exitCode === null && browser.signalCode === null) {
			//Solo el proceso que se abrió aquí (con sus hijos: tiene grupo propio), por su número.
			const exited = new Promise((resolve) => browser.once('exit', resolve))
			const stop = (signal) => {
				try {
					if (process.platform === 'win32') browser.kill(signal)
					else process.kill(-browser.pid, signal)
				} catch {
					browser.kill(signal)
				}
			}
			stop('SIGTERM')
			const stopped = await Promise.race([exited.then(() => true), sleep(5000)])
			if (!stopped) {
				stop('SIGKILL')
				await Promise.race([exited, sleep(5000)])
			}
			//Sus hijos escriben en el perfil hasta el último momento.
			await sleep(300)
		}
		if (profile) {
			try {
				fs.rmSync(profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 })
			} catch (error) {
				say(`${NAME}: no se pudo borrar el perfil temporal ${profile}: ${reasonOf(error)}`)
			}
		}
	})()
	return opened.closing
}

//Con 2 sale todo lo que impide medir, también lo inesperado: Node saldría con 1, que aquí significa «hay diferencias».
async function finish(code) {
	await closeAll()
	process.stdout.write('', () => process.exit(code))
}

const notMeasured = (reason) => say(`${NAME}: NO SE PUDO MEDIR: ${reason}`)

for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
	process.on(signal, () => {
		if (opened.interrupted) return
		opened.interrupted = true
		notMeasured(`se cortó a mitad (${signal}).`)
		finish(2)
	})
}
for (const event of ['uncaughtException', 'unhandledRejection']) {
	process.on(event, (error) => {
		if (opened.interrupted) return
		opened.interrupted = true
		notMeasured(reasonOf(error))
		finish(2)
	})
}

//──── Los argumentos ────

function readArguments(argv) {
	const args = {}
	for (const raw of argv) {
		const match = /^--([a-z-]+)=([\s\S]*)$/.exec(raw)
		if (!match || !OPTIONS.includes(match[1])) {
			throw new Error(`no entiendo «${raw}».\n\n${USAGE}`)
		}
		args[match[1]] = match[2]
	}
	if (!args.a || !args.b) {
		throw new Error(`faltan --a= y --b=.\n\n${USAGE}`)
	}
	const list = (value) => String(value || '').split(',').map((v) => v.trim()).filter(Boolean)
	const widths = list(args.widths ?? '1440,390').map(Number)
	if (!widths.length || widths.some((w) => !Number.isInteger(w) || w < 100 || w > 10000)) {
		throw new Error('--widths= son anchos en píxeles separados por comas, por ejemplo 1440,390.')
	}
	const measure = args.measure ?? 'elements'
	if (!['elements', 'layout', 'all'].includes(measure)) {
		throw new Error('--measure= es elements, layout o all.')
	}
	const routes = (value) => Object.fromEntries(list(value).map((entry) => {
		const at = entry.indexOf(':')
		if (at < 1) throw new Error(`«${entry}» no es una ruta: se escribe página:ruta, por ejemplo contact:contacto/.`)
		return [entry.slice(0, at), entry.slice(at + 1).replace(/^\/+/, '')]
	}))
	return { a: args.a, b: args.b, pages: list(args.pages), widths, elements: measure !== 'layout', layout: measure !== 'elements', out: args.out || null, routesA: routes(args['routes-a']), routesB: routes(args['routes-b']), blocked: list(args.block) }
}

const isUrl = (side) => /^https?:\/\//i.test(side)

//Solo este equipo: en cualquier otro sitio un certificado que no vale es un aviso de verdad.
function isLocalHost(hostname) {
	const host = String(hostname).toLowerCase()
	return host === 'localhost' || host.endsWith('.localhost') || host === '127.0.0.1'
}

function readJson(file) {
	try {
		const data = JSON.parse(fs.readFileSync(file, 'utf8'))
		return data && typeof data === 'object' ? data : {}
	} catch {
		return {}
	}
}

//──── Los dos lados ────

//Una carpeta se sirve en este equipo, en un puerto libre de 127.0.0.1; nada de fuera de la carpeta.
async function openSide(name, value, routes) {
	if (isUrl(value)) {
		let base
		try {
			base = new URL(value.endsWith('/') ? value : `${value}/`)
		} catch {
			throw new Error(`--${name}=${value} no es una dirección.`)
		}
		return { name, folder: null, origin: base.origin, isLocal: isLocalHost(base.hostname), served: [], rules: null, routes, url: (page) => base.href + (routes[page] ?? (page === 'index' ? '' : `${page}/`)) }
	}
	const root = path.resolve(value)
	if (!fs.existsSync(root) || !fs.statSync(root).isDirectory()) {
		throw new Error(`no encuentro la carpeta ${root} (--${name}=).`)
	}
	//Un enlace simbólico del diseño puede apuntar a cualquier archivo del equipo, y el script de la página lo leería.
	const realRoot = fs.realpathSync(root)
	const server = http.createServer((req, res) => {
		let file = null
		try {
			file = path.resolve(root, '.' + decodeURIComponent(new URL(req.url, 'http://x').pathname))
			if (fs.existsSync(file) && fs.statSync(file).isDirectory()) file = path.join(file, 'index.html')
		} catch {
			file = null
		}
		if (file === null || !file.startsWith(root + path.sep) || !fs.existsSync(file) || !fs.realpathSync(file).startsWith(realRoot + path.sep)) {
			res.writeHead(404)
			res.end()
			return
		}
		res.writeHead(200, { 'Content-Type': TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream' })
		fs.createReadStream(file).on('error', () => res.destroy()).pipe(res)
	})
	await new Promise((resolve, reject) => {
		server.once('error', reject)
		server.listen(0, '127.0.0.1', resolve)
	})
	opened.servers.push(server)
	const origin = `http://127.0.0.1:${server.address().port}`
	const { served } = readJson(path.join(root, '..', 'pcs.json'))
	const { lists } = readJson(path.join(root, '.pcs', 'rules.json'))
	return { name, folder: root, origin, isLocal: true, served: Array.isArray(served) ? served.filter((p) => typeof p === 'string' && p !== '') : [], rules: lists && typeof lists === 'object' ? lists : null, routes, url: (page) => `${origin}/${routes[page] ?? pageFile(page)}` }
}

//El archivo de una página dentro de site/.
const pageFile = (page) => page.includes('/') ? `pages/${page}.html` : `${page}.html`

//Las páginas de las dos carpetas o, si solo una lo es, las suyas: la que falte en un lado no se puede medir, y se dice. La ficha de un registro no tiene dirección propia en un
//sitio publicado: ahí es la de cada registro, y pedirla sin más daría siempre un 404.
function pagesOf(sideA, sideB) {
	const [side, other] = sideA.folder ? [sideA, sideB] : [sideB, sideA]
	if (!side.folder) return []
	const pagesIn = (folder) => {
		const names = (dir, above = '') => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
			if (entry.name.startsWith('.')) return []
			//Un .html suelto en site/pages/ no es una página: lo dice CHECK.html.
			if (entry.isDirectory()) return names(path.join(dir, entry.name), `${above}${entry.name}/`)
			return above !== '' && entry.isFile() && entry.name.toLowerCase().endsWith('.html') ? [above + entry.name.slice(0, -5)] : []
		})
		//Un enlace simbólico no es una página ni una carpeta de páginas: puede apuntar a cualquier sitio del equipo.
		const themes = path.join(folder, 'pages')
		const isFolder = fs.lstatSync(themes, { throwIfNoEntry: false })?.isDirectory() === true
		return [...fs.readdirSync(folder, { withFileTypes: true }).filter((entry) => entry.isFile() && entry.name.toLowerCase().endsWith('.html')).map((entry) => entry.name.slice(0, -5)), ...(isFolder ? names(themes) : [])]
	}
	if (other.folder) return [...new Set([...pagesIn(side.folder), ...pagesIn(other.folder)])].sort()
	return pagesIn(side.folder).sort().filter((name) => {
		const isRecord = /<meta\s[^>]*name\s*=\s*["']?pcs-record\b/i.test(fs.readFileSync(path.join(side.folder, pageFile(name)), 'utf8'))
		if (!isRecord || other.routes[name] !== undefined) return true
		say(`${NAME}: «${inLine(name)}» es la ficha de un registro y no se mira: di la de uno con --routes-${other.name}=${name}:<ruta>.`)
		return false
	})
}

//──── El navegador ────

function findBrowser() {
	const isFile = (file) => {
		try {
			return fs.statSync(file).isFile()
		} catch {
			return false
		}
	}
	if (process.env.CHROME) {
		if (!isFile(process.env.CHROME)) throw new Error(`la variable CHROME dice ${process.env.CHROME}, y ahí no hay ningún navegador.`)
		return process.env.CHROME
	}
	const local = process.env.LOCALAPPDATA || ''
	const programs = [process.env.PROGRAMFILES, process.env['PROGRAMFILES(X86)']].filter(Boolean)
	const candidates = {
		win32: [
			...programs.map((p) => path.join(p, 'Google', 'Chrome', 'Application', 'chrome.exe')),
			local && path.join(local, 'Google', 'Chrome', 'Application', 'chrome.exe'),
			...programs.map((p) => path.join(p, 'Microsoft', 'Edge', 'Application', 'msedge.exe')),
		],
		darwin: [
			'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
			'/Applications/Chromium.app/Contents/MacOS/Chromium',
			'/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
		],
	}[process.platform] || []
	for (const dir of (process.env.PATH || '').split(path.delimiter).filter(Boolean)) {
		for (const name of ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge', 'microsoft-edge-stable']) {
			candidates.push(path.join(dir, name))
		}
	}
	const found = candidates.filter(Boolean).find(isFile)
	if (!found) throw new Error('no encontré Chrome, Chromium ni Edge en este equipo (puedes decir dónde está con la variable CHROME).')
	return found
}

async function openBrowser(file) {
	//Chrome deja carpetas sueltas en el temporal: con el suyo dentro de la que se borra, se van con ella. El nombre va corto
	//porque ahí pone un socket, y una ruta de más de 103 caracteres no le deja abrirse.
	opened.profile = fs.mkdtempSync(path.join(os.tmpdir(), 'pcs-'))
	const temporary = opened.profile.length < 60 ? { TMPDIR: opened.profile, TMP: opened.profile, TEMP: opened.profile } : {}
	const browser = spawn(file, ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${path.join(opened.profile, 'profile')}`, '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-component-update', '--disable-sync', '--mute-audio', '--hide-scrollbars', 'about:blank'], {
		stdio: ['ignore', 'ignore', 'pipe'],
		detached: process.platform !== 'win32',
		env: { ...process.env, ...temporary },
	})
	opened.browser = browser
	let output = ''
	let timer
	try {
		return await new Promise((resolve, reject) => {
			browser.stderr.on('data', (data) => {
				if (output === null) return
				output += data
				const match = output.match(/DevTools listening on (ws:\/\/[^\s]+)/)
				if (match) {
					output = null
					resolve(new URL(match[1]).port)
				}
			})
			browser.once('error', reject)
			browser.once('exit', () => reject(new Error(`se cerró nada más abrirlo. ${String(output || '').trim().split('\n').slice(-2).join(' ')}`.trim())))
			timer = setTimeout(() => reject(new Error('no abrió su puerto de depuración en 20 s.')), 20000)
		})
	} catch (error) {
		throw new Error(`no se pudo abrir ${file}: ${reasonOf(error)}`)
	} finally {
		clearTimeout(timer)
	}
}

function connect(url) {
	const ws = new WebSocket(url)
	const pending = new Map()
	const listeners = []
	let id = 0
	let closed = false
	ws.onmessage = (event) => {
		const message = JSON.parse(event.data)
		if (message.id && pending.has(message.id)) {
			const { resolve, reject } = pending.get(message.id)
			pending.delete(message.id)
			if (message.error) reject(new Error(message.error.message || JSON.stringify(message.error)))
			else resolve(message.result)
		} else if (message.method) {
			listeners.forEach((listener) => listener(message.method, message.params))
		}
	}
	//Sin esto, un navegador que se cierra a mitad deja la orden esperando para siempre.
	ws.onclose = () => {
		closed = true
		pending.forEach(({ reject }) => reject(new Error('el navegador se cerró a mitad.')))
		pending.clear()
	}
	const send = (method, params = {}) => new Promise((resolve, reject) => {
		if (closed) {
			reject(new Error('el navegador se cerró a mitad.'))
			return
		}
		const number = ++id
		const timer = setTimeout(() => {
			pending.delete(number)
			reject(new Error(`el navegador no contestó a ${method}.`))
		}, COMMAND_TIMEOUT)
		const settle = (done) => (value) => {
			clearTimeout(timer)
			done(value)
		}
		pending.set(number, { resolve: settle(resolve), reject: settle(reject) })
		ws.send(JSON.stringify({ id: number, method, params }))
	})
	return new Promise((resolve, reject) => {
		ws.onopen = () => resolve({ send, on: (listener) => listeners.push(listener), close: () => ws.close() })
		ws.onerror = () => reject(new Error('no se pudo hablar con el navegador.'))
	})
}

//──── Lo que corre dentro de la página ────

//Antes que cualquier script de la página: ningún formulario se envía ni se abre otra ventana, tampoco desde su JavaScript.
function guardPage() {
	window.addEventListener('submit', (event) => {
		event.preventDefault()
		event.stopImmediatePropagation()
	}, true)
	window.addEventListener('click', (event) => {
		if (window.PCS_COMPARE_TESTING) event.preventDefault()
	})
	HTMLFormElement.prototype.submit = function () { }
	HTMLFormElement.prototype.requestSubmit = function () { }
	window.open = () => null
}

function isVisible(element) {
	const box = element.getBoundingClientRect()
	return box.width > 0 && box.height > 0 && getComputedStyle(element).visibility === 'visible' && element.checkVisibility()
}

//Sin las clases de estado de las animaciones (is-…): dependen del momento.
function classesOf(element) {
	return (element.getAttribute('class') || '').trim().split(/\s+/).filter((name) => name && !/^is-/.test(name)).sort().map((name) => `.${name}`).join('')
}

function rowsOf(container, names) {
	return Array.from(container.children).filter((child) => child.hasAttribute(names.item))
}

function measureBoxes() {
	const boxes = []
	const walk = (element, above) => {
		for (const child of element.children) {
			if (['SCRIPT', 'STYLE', 'LINK', 'META', 'TEMPLATE', 'NOSCRIPT'].includes(child.tagName)) continue
			const key = `${above}>${child.tagName.toLowerCase()}${classesOf(child)}`
			const box = child.getBoundingClientRect()
			const style = getComputedStyle(child)
			if (style.display !== 'none' && style.visibility !== 'hidden' && box.width > 0 && box.height > 0) {
				boxes.push({ p: key, x: Math.round(box.x), y: Math.round(box.y + scrollY), w: Math.round(box.width), h: Math.round(box.height) })
			}
			walk(child, key)
		}
	}
	walk(document.body, 'body')
	return { height: document.documentElement.scrollHeight, boxes }
}

function listInteractive(names) {
	const listName = (container) => {
		const resource = container.getAttribute('data-pcs-list')
		const same = Array.from(document.querySelectorAll('[data-pcs-list]')).filter((other) => other.getAttribute('data-pcs-list') === resource)
		return container.id ? `#${container.id}` : `${resource}${same.length > 1 ? ` (${same.indexOf(container) + 1})` : ''}`
	}
	const loose = []
	const inRows = {}
	for (const element of document.querySelectorAll('a, button, input, select, textarea, summary, video, iframe, [role="button"]')) {
		//El aviso de la vista previa no es del diseño.
		if (element.closest('#pcs-preview-notice') || !isVisible(element)) continue
		const kind = element.localName + classesOf(element)
		const row = element.closest(`[${names.item}]`)
		const list = row ? row.closest('[data-pcs-list]') : null
		if (list) {
			const kinds = inRows[listName(list)] ??= []
			if (!kinds.includes(kind)) kinds.push(kind)
			continue
		}
		const isField = ['input', 'select', 'textarea'].includes(element.localName)
		const text = (isField ? '' : element.textContent) || element.getAttribute('aria-label') || element.getAttribute('title') || element.getAttribute('placeholder') || element.getAttribute('name') || (isField ? element.value : '') || ''
		loose.push({ kind, text: text.replace(/\s+/g, ' ').trim().slice(0, 80) })
	}
	return { loose, inRows, links: Array.from(document.querySelectorAll('a[href]'), (link) => link.href).filter((href) => /^https?:/i.test(href)) }
}

//Hace algo con una lista y espera a que diga que terminó; null si no lo dice.
function whenLoaded(container, act, timeout) {
	return new Promise((resolve) => {
		const timer = setTimeout(() => done(null), timeout)
		const listen = (event) => done({ error: event.detail.error === true, count: event.detail.count, nodes: event.detail.nodes })
		const done = (result) => {
			clearTimeout(timer)
			container.removeEventListener('pcs:loaded', listen)
			resolve(result)
		}
		container.addEventListener('pcs:loaded', listen)
		act()
	})
}

//«Cargar más», una búsqueda imposible y un valor de cada filtro. Solo se pulsa «Cargar más» y los filtros que son botones; lo
//demás se cambia con el mismo evento que manda el navegador.
async function tryLists(names, timeout) {
	const failures = []
	const notes = []
	let tried = 0
	const targets = (attribute, tag = '') => attribute ? Array.from(document.querySelectorAll(`${tag}[${attribute}]`)) : []
	const listOf = (control, attribute, what) => {
		const id = control.getAttribute(attribute)
		const container = id ? document.getElementById(id) : null
		if (container && container.hasAttribute('data-pcs-list')) return container
		failures.push(`${what} apunta a la lista «${id}», que no está en la página`)
		return null
	}
	const late = `no respondió en ${timeout / 1000} s`
	window.PCS_COMPARE_TESTING = true

	for (const control of targets(names.more)) {
		const container = listOf(control, names.more, '«Cargar más»')
		if (!container) continue
		if (!isVisible(control)) {
			if (!control.hasAttribute('data-pcs-done') && control.style.display !== 'none') notes.push(`«Cargar más» de #${container.id} no se ve a este ancho: no se prueba`)
			continue
		}
		tried++
		const before = rowsOf(container, names).length
		const result = await whenLoaded(container, () => control.click(), timeout)
		if (!result) failures.push(`«Cargar más» de #${container.id} ${late}`)
		else if (result.error) failures.push(`«Cargar más» de #${container.id} terminó en error`)
		else if (rowsOf(container, names).length <= before && isVisible(control)) failures.push(`«Cargar más» de #${container.id} no añade filas y sigue a la vista`)
	}

	for (const form of targets(names.search, 'form')) {
		const container = listOf(form, names.search, 'la búsqueda')
		if (!container) continue
		tried++
		const input = form.querySelector(`input[name="${names.searchInput}"]`)
		if (!input) {
			failures.push(`la búsqueda de #${container.id} no tiene su campo «${names.searchInput}»`)
			continue
		}
		const previous = input.value
		const type = (text) => () => {
			input.value = text
			input.dispatchEvent(new Event('input', { bubbles: true }))
		}
		const result = await whenLoaded(container, type(`zzqx${Math.random().toString(36).slice(2, 10)}`), timeout)
		if (!result) {
			failures.push(`la búsqueda de #${container.id} ${late}`)
			continue
		}
		if (result.error) failures.push(`la búsqueda de #${container.id} terminó en error`)
		else if (result.count > 0) failures.push(`una búsqueda imposible en #${container.id} da ${result.count} fila(s)`)
		else if (!rowsOf(container, names).some(isVisible)) failures.push(`una búsqueda imposible en #${container.id} no enseña el vacío`)
		const restored = await whenLoaded(container, type(previous), timeout)
		if (!restored || restored.error) failures.push(`al quitar la búsqueda de #${container.id}, la lista ${restored ? 'terminó en error' : late}`)
	}

	const filters = new Map()
	for (const control of targets(names.filter)) {
		const container = listOf(control, names.filter, `el filtro «${control.name || ''}»`)
		if (!container) continue
		const key = `${container.id}\n${control.name}`
		if (!filters.has(key)) filters.set(key, { container, controls: [] })
		filters.get(key).controls.push(control)
	}
	for (const { container, controls } of filters.values()) {
		const what = `el filtro «${controls[0].name}» de #${container.id}`
		const change = (control) => control.dispatchEvent(new Event('change', { bubbles: true }))
		let apply = null
		let restore = null
		for (const control of controls) {
			if (control.localName === 'select') {
				const previous = control.value
				const option = Array.from(control.options).find((o) => !o.disabled && o.value !== '' && o.value !== previous)
				if (!option) continue
				apply = () => {
					control.value = option.value
					change(control)
				}
				restore = () => {
					control.value = previous
					change(control)
				}
			} else if (control.localName === 'input' && ['radio', 'checkbox'].includes(control.type)) {
				if (control.checked || control.value === '') continue
				const previous = controls.find((other) => other.checked)
				apply = () => {
					control.checked = true
					change(control)
				}
				restore = () => {
					control.checked = false
					if (previous) previous.checked = true
					change(previous || control)
				}
			} else if (control.localName === 'button') {
				if (control.value === '' || control.getAttribute('aria-pressed') === 'true') continue
				const previous = controls.find((other) => other.getAttribute('aria-pressed') === 'true') || controls.find((other) => other.value === '')
				apply = () => control.click()
				restore = previous ? () => previous.click() : null
			}
			if (apply) break
		}
		if (!apply) {
			notes.push(`${what} no tiene opciones que elegir: no se prueba`)
			continue
		}
		tried++
		const result = await whenLoaded(container, apply, timeout)
		if (!result) failures.push(`${what} ${late}`)
		else if (result.error) failures.push(`${what} terminó en error`)
		if (result && restore) {
			const restored = await whenLoaded(container, restore, timeout)
			if (!restored || restored.error) failures.push(`al quitar ${what}, la lista ${restored ? 'terminó en error' : late}`)
		}
	}
	return { failures, notes, tried }
}

const IN_PAGE = [isVisible, classesOf, rowsOf, whenLoaded].map(String).join('\n')

async function run(tab, fn, ...args) {
	const response = await tab.send('Runtime.evaluate', { expression: `(() => {\n${IN_PAGE}\nreturn (${fn})(...${JSON.stringify(args)})\n})()`, awaitPromise: true, returnByValue: true })
	if (response.exceptionDetails) {
		throw new Error(`la página no se dejó medir: ${response.exceptionDetails.exception?.description?.split('\n')[0] || response.exceptionDetails.text}`)
	}
	return response.result.value
}

//──── Una página de un lado ────

async function withPage(port, side, page, width, options, use) {
	const url = side.url(page)
	const target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json()
	const tab = await connect(target.webSocketDebuggerUrl)
	try {
		const quietly = (method, params) => tab.send(method, params).catch(() => { })
		const state = { cut: 0, testing: false, navigating: false, status: null }
		let loaded
		const load = new Promise((resolve) => { loaded = resolve })
		tab.on((method, params) => {
			//La de about:blank puede llegar tarde: no es la de la página.
			if (method === 'Page.loadEventFired') {
				if (state.navigating) loaded(true)
			}
			//Un alert() del diseño pararía la página, y con ella la medida.
			else if (method === 'Page.javascriptDialogOpening') quietly('Page.handleJavaScriptDialog', { accept: params.type === 'beforeunload' })
			else if (method === 'Network.responseReceived' && params.type === 'Document' && params.frameId === target.id) state.status = params.response.status
			else if (method === 'Fetch.requestPaused') {
				const { request, requestId, resourceType, frameId } = params
				const isCut = options.blocked.some((part) => request.url.includes(part))
				//Durante la prueba de las listas la página no se va a otra ni manda nada que no sea una lectura.
				const isLeaving = state.testing && (!['GET', 'HEAD', 'OPTIONS'].includes(request.method) || (resourceType === 'Document' && frameId === target.id))
				if (isCut) state.cut++
				if (isCut || isLeaving) quietly('Fetch.failRequest', { requestId, errorReason: isCut ? 'BlockedByClient' : 'Aborted' })
				else quietly('Fetch.continueRequest', { requestId })
			}
		})
		await tab.send('Page.enable')
		await tab.send('Network.enable')
		//Por página y no con --ignore-certificate-errors: ese vale para el navegador entero, y el otro lado puede ser remoto.
		if (side.isLocal) await tab.send('Security.setIgnoreCertificateErrors', { ignore: true })
		const resize = (height) => tab.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 600 })
		await resize(900)
		if (options.elements) await tab.send('Page.addScriptToEvaluateOnNewDocument', { source: `(${guardPage})()` })
		if (options.blocked.length) await tab.send('Fetch.enable', { patterns: [{ urlPattern: '*' }] })
		state.navigating = true
		const navigation = await tab.send('Page.navigate', { url })
		if (navigation.errorText) throw new Error(state.status !== null && state.status >= 400 ? `${url} responde ${state.status}.` : `${url} no carga: ${navigation.errorText}`)
		let timer
		const inTime = await Promise.race([load, new Promise((resolve) => { timer = setTimeout(() => resolve(false), LOAD_TIMEOUT) })])
		clearTimeout(timer)
		if (!inTime) throw new Error(`${url} no terminó de cargar en ${LOAD_TIMEOUT / 1000} s (si espera a algo de fuera, córtalo con --block=).`)
		if (state.status !== null && state.status >= 400) throw new Error(`${url} responde ${state.status}.`)
		const pause = options.layout ? 1500 : 500
		await sleep(pause * 2)
		//Las imágenes diferidas (loading="lazy") se piden ya y se espera a que terminen: una sin cargar mide otra cosa.
		await run(tab, async () => {
			const images = Array.from(document.images)
			images.forEach((image) => { image.loading = 'eager' })
			await Promise.race([Promise.all(images.map((image) => image.complete ? null : new Promise((resolve) => {
				image.addEventListener('load', resolve, { once: true })
				image.addEventListener('error', resolve, { once: true })
			}))), new Promise((resolve) => setTimeout(resolve, 15000))])
		})
		//Lo que se anima al entrar en pantalla aparece al desplazarse: se recorre la página y se vuelve arriba.
		await run(tab, () => window.scrollTo(0, document.documentElement.scrollHeight))
		await sleep(pause)
		await run(tab, () => window.scrollTo(0, 0))
		await sleep(pause)
		const startTesting = async () => {
			state.testing = true
			await tab.send('Fetch.enable', { patterns: [{ urlPattern: '*' }] })
		}
		return await use({ tab, resize, state, startTesting })
	} finally {
		tab.close()
		await fetch(`http://127.0.0.1:${port}/json/close/${target.id}`).then((response) => response.text()).catch(() => { })
	}
}

async function measurePage(port, side, page, width, options) {
	return withPage(port, side, page, width, options, async ({ tab, resize, state, startTesting }) => {
		const result = { layout: null, elements: null, lists: null }
		if (options.layout) {
			const layout = await run(tab, `${measureBoxes}`)
			await resize(Math.min(layout.height, 16000))
			await sleep(800)
			const shot = await tab.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
			fs.writeFileSync(path.join(options.out, `${page.replace(/\//g, '_')}-${width}-${side.name}.png`), Buffer.from(shot.data, 'base64'))
			result.layout = { ...layout, cut: state.cut }
			await resize(900)
			await sleep(300)
		}
		if (options.elements) {
			const names = options.names
			result.elements = await run(tab, `${listInteractive}`, names)
			await startTesting()
			result.lists = await tryListsIn(tab, names)
		}
		return result
	})
}

//Una lista rota gasta su espera entera en cada paso: más que el plazo de una orden del navegador.
async function tryListsIn(tab, names) {
	await run(tab, `(names, timeout) => { window.PCS_COMPARE_RESULT = null; (${tryLists})(names, timeout).then((value) => { window.PCS_COMPARE_RESULT = { value } }, (error) => { window.PCS_COMPARE_RESULT = { error: String(error) } }) }`, names, LIST_TIMEOUT)
	for (; ;) {
		const result = await run(tab, () => window.PCS_COMPARE_RESULT)
		if (result && result.error) throw new Error(`la página no se dejó medir: ${result.error}`)
		if (result) return result.value
		if (result === undefined) throw new Error('la página se fue a otra dirección mientras se probaban sus listas.')
		await sleep(200)
	}
}

//──── Los enlaces propios ────

//Desde aquí y no desde la página: su política de seguridad podría no dejar pedirlos. Solo la cabecera de la respuesta.
function requestStatus(url) {
	return new Promise((resolve, reject) => {
		const isLocal = isLocalHost(url.hostname)
		const options = { method: 'GET', agent: false, timeout: LINK_TIMEOUT, headers: { 'User-Agent': `Mozilla/5.0 (${NAME})`, Accept: '*/*' } }
		if (isLocal) {
			options.rejectUnauthorized = false
			//No todos los sistemas resuelven *.localhost; el navegador sí.
			options.lookup = (hostname, settings, callback) => settings.all ? callback(null, [{ address: '127.0.0.1', family: 4 }]) : callback(null, '127.0.0.1', 4)
		}
		const request = (url.protocol === 'https:' ? https : http).request(url, options, (response) => {
			resolve({ status: response.statusCode, location: response.headers.location })
			response.destroy()
		})
		request.on('timeout', () => request.destroy(new Error(`no respondió en ${LINK_TIMEOUT / 1000} s`)))
		request.on('error', reject)
		request.end()
	})
}

//null si responde menos de 400; si no, lo que pasó. Una redirección se sigue mientras no salga del sitio.
async function linkProblem(href, origin) {
	let url = new URL(href)
	for (let hop = 0; hop < 10; hop++) {
		let answer
		try {
			answer = await requestStatus(url)
		} catch (error) {
			return `no responde (${error.code || reasonOf(error)})`
		}
		if (answer.status >= 400) return `responde ${answer.status}`
		if (answer.status < 300 || !answer.location) return null
		url = new URL(answer.location, url)
		if (url.origin !== origin) return null
	}
	return 'redirige sin parar'
}

async function checkLinks(side, links, known) {
	const own = new Set()
	const skipped = new Set()
	for (const href of links) {
		const url = new URL(href)
		url.hash = ''
		if (url.origin !== side.origin) continue
		//Lo que sirve el proyecto (`served` de pcs.json) no está en la carpeta.
		if (side.folder && side.served.some((prefix) => url.pathname.slice(1).startsWith(prefix))) skipped.add(url.href)
		else own.add(url.href)
	}
	const failures = []
	for (const href of own) {
		if (!known.has(href)) known.set(href, await linkProblem(href, side.origin))
		if (known.get(href)) failures.push(`${href} ${known.get(href)}`)
	}
	return { total: own.size, failures, skipped: skipped.size }
}

//──── Las diferencias ────

function compareElements(a, b) {
	const count = (list, keyOf) => {
		const map = new Map()
		list.forEach((item) => {
			const key = keyOf(item)
			if (!map.has(key)) map.set(key, [])
			map.get(key).push(item)
		})
		return map
	}
	//Lo que queda en cada lado tras emparejar uno a uno los que tienen la misma clave.
	const leftovers = (listA, listB, keyOf) => {
		const [groupsA, groupsB] = [count(listA, keyOf), count(listB, keyOf)]
		const pairs = []
		const rest = { a: [], b: [] }
		for (const key of new Set([...groupsA.keys(), ...groupsB.keys()])) {
			const [x, y] = [groupsA.get(key) || [], groupsB.get(key) || []]
			const shared = Math.min(x.length, y.length)
			for (let i = 0; i < shared; i++) pairs.push([x[i], y[i]])
			rest.a.push(...x.slice(shared))
			rest.b.push(...y.slice(shared))
		}
		return { pairs, rest }
	}
	const exact = leftovers(a.loose, b.loose, (e) => `${e.kind}\n${e.text}`)
	const byKind = leftovers(exact.rest.a, exact.rest.b, (e) => e.kind)
	const describe = (e) => `${e.kind} «${e.text}»`
	const only = { a: byKind.rest.a.map(describe), b: byKind.rest.b.map(describe) }
	for (const list of new Set([...Object.keys(a.inRows), ...Object.keys(b.inRows)])) {
		const [x, y] = [a.inRows[list] || [], b.inRows[list] || []]
		only.a.push(...x.filter((kind) => !y.includes(kind)).map((kind) => `${kind}, en las filas de ${list}`))
		only.b.push(...y.filter((kind) => !x.includes(kind)).map((kind) => `${kind}, en las filas de ${list}`))
	}
	return { only, texts: byKind.pairs.map(([x, y]) => `${x.kind}: «${x.text}» / «${y.text}»`) }
}

function compareBoxes(boxesA, boxesB) {
	const keyed = (boxes) => {
		const seen = {}
		return new Map(boxes.map((box) => {
			seen[box.p] = (seen[box.p] || 0) + 1
			return [`${box.p}#${seen[box.p]}`, box]
		}))
	}
	const [a, b] = [keyed(boxesA), keyed(boxesB)]
	const differences = []
	for (const [k, x] of a) {
		const y = b.get(k)
		if (!y) differences.push({ k, solo: 'a', a: x })
		else if (['x', 'y', 'w', 'h'].some((side) => Math.abs(x[side] - y[side]) > TOLERANCE)) differences.push({ k, a: x, b: y })
	}
	for (const [k, y] of b) if (!a.has(k)) differences.push({ k, solo: 'b', b: y })
	return differences
}

function reportLayout(page, width, a, b, options, entry) {
	const differences = compareBoxes(a.boxes, b.boxes)
	fs.writeFileSync(path.join(options.out, `${page.replace(/\//g, '_')}-${width}-diferencias.json`), JSON.stringify(differences, null, 1))
	Object.assign(entry, { alto: [a.height, b.height], cajas: [a.boxes.length, b.boxes.length], diferencias: differences.length })
	say(`${inLine(page)} ${width}px · alto ${a.height} / ${b.height} · cajas ${a.boxes.length} / ${b.boxes.length} · diferencias ${differences.length}` + (options.blocked.length ? ` · peticiones cortadas ${a.cut} / ${b.cut}` : ''))
	return differences.length > 0 || a.height !== b.height
}

function reportElements(page, width, a, b, entry) {
	const { only, texts } = compareElements(a.elements, b.elements)
	const failures = { a: [...a.lists.failures, ...a.links.failures.map((f) => `enlace ${f}`)], b: [...b.lists.failures, ...b.links.failures.map((f) => `enlace ${f}`)] }
	const notes = { a: a.lists.notes, b: b.lists.notes }
	for (const [key, side] of [['a', a], ['b', b]]) {
		if (side.links.skipped) notes[key].push(`${side.links.skipped} enlace(s) a lo que sirve el proyecto: no están en la carpeta y no se piden`)
	}
	const total = (side) => side.elements.loose.length + Object.values(side.elements.inRows).flat().length
	Object.assign(entry, { elementos: [total(a), total(b)], soloEnA: only.a, soloEnB: only.b, textosDistintos: texts, pruebasDeListas: [a.lists.tried, b.lists.tried], enlacesPropios: [a.links.total, b.links.total], fallosEnA: failures.a, fallosEnB: failures.b, notasDeA: notes.a, notasDeB: notes.b })
	say(`${inLine(page)} ${width}px · elementos ${total(a)} / ${total(b)} · solo en a ${only.a.length} · solo en b ${only.b.length} · solo cambia el texto ${texts.length} · pruebas de listas ${a.lists.tried} / ${b.lists.tried} · enlaces propios ${a.links.total} / ${b.links.total} · fallos ${failures.a.length} / ${failures.b.length}`)
	for (const key of ['a', 'b']) {
		only[key].forEach((text) => say(`    solo en ${key}: ${inLine(text)}`))
		failures[key].forEach((text) => say(`    FALLA en ${key}: ${inLine(text)}`))
		notes[key].forEach((text) => say(`    nota de ${key}: ${inLine(text)}`))
	}
	texts.forEach((text) => say(`    cambia el texto (no cuenta): ${inLine(text)}`))
	return only.a.length + only.b.length + failures.a.length + failures.b.length > 0
}

//──── Todo ────

//Los nombres de los atributos, de las reglas del paquete. Los filtros solo si esas reglas los traen: un kit que no los conoce no
//hace nada con ellos, y probarlos daría un fallo que no es del sitio.
function attributeNames(sideA, sideB) {
	const rules = sideA.rules || sideB.rules
	const names = { item: 'data-pcs-item', more: 'data-pcs-more', search: 'data-pcs-search', searchInput: 'q', filter: null }
	for (const key of Object.keys(names)) {
		if (rules && typeof rules[key] === 'string' && /^[a-z][a-z0-9-]*$/.test(rules[key])) names[key] = rules[key]
	}
	if (!names.filter) {
		say(`${NAME}: ${rules ? 'las reglas del paquete (.pcs/rules.json) no traen filtros' : 'ningún lado es una carpeta con .pcs/rules.json'}: los filtros de las listas no se prueban.`)
	}
	return names
}

async function main() {
	const argv = process.argv.slice(2)
	if (argv.includes('--help')) {
		say(USAGE)
		return 0
	}
	if (Number(process.versions.node.split('.')[0]) < 22 || typeof WebSocket === 'undefined') {
		throw new Error(`necesita Node 22 o más reciente, y este es ${process.version}.`)
	}
	const options = readArguments(argv)
	const sideA = await openSide('a', options.a, options.routesA)
	const sideB = await openSide('b', options.b, options.routesB)
	const pages = options.pages.length ? options.pages : pagesOf(sideA, sideB)
	if (!pages.length) {
		throw new Error('no hay páginas que comparar: dilas con --pages=.')
	}
	const browserFile = findBrowser()
	if (options.elements) options.names = attributeNames(sideA, sideB)
	if (options.out || options.layout) {
		options.out = options.out ? path.resolve(options.out) : fs.mkdtempSync(path.join(os.tmpdir(), `${NAME}-`))
		fs.mkdirSync(options.out, { recursive: true })
	}
	const port = await openBrowser(browserFile)
	const summary = []
	const known = new Map()
	let different = 0
	let unmeasured = 0
	for (const width of options.widths) {
		for (const page of pages) {
			const entry = { pagina: page, ancho: width }
			summary.push(entry)
			try {
				const measured = []
				for (const side of [sideA, sideB]) {
					const result = await measurePage(port, side, page, width, options)
					if (options.elements) result.links = await checkLinks(side, result.elements.links, known)
					measured.push(result)
				}
				const [a, b] = measured
				const moved = options.layout && reportLayout(page, width, a.layout, b.layout, options, entry)
				const changed = options.elements && reportElements(page, width, a, b, entry)
				if (moved || changed) different++
			} catch (error) {
				if (opened.interrupted) return 2
				unmeasured++
				entry.sinMedir = reasonOf(error)
				say(`${inLine(page)} ${width}px · NO SE PUDO MEDIR: ${inLine(reasonOf(error))}`)
				if (opened.browser.exitCode !== null || opened.browser.signalCode !== null) throw new Error('el navegador se cerró a mitad.')
			}
		}
	}
	if (options.out) fs.writeFileSync(path.join(options.out, 'resumen.json'), JSON.stringify(summary, null, 1))
	say(`${NAME}: ${summary.length} comparación(es) · con diferencias o fallos ${different} · sin medir ${unmeasured}` + (options.out ? ` · resultados en ${options.out}` : ''))
	if (unmeasured) {
		notMeasured(`${unmeasured} de ${summary.length} comparación(es).`)
		return 2
	}
	return different ? 1 : 0
}

main().then(finish, (error) => {
	if (opened.interrupted) return
	notMeasured(reasonOf(error))
	return finish(2)
})
