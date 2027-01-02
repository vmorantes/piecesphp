// El censo funcional de un sitio: cada enlace, botón, campo, formulario, lista, ficha, vídeo e imagen de cada página, con su
// estado y el motivo. Una ayuda para medir, no una puerta: la que cuenta para entregar es CHECK.html.
//
// Lee los archivos, no abre un navegador ni usa la red. Solo necesita Node 22, sin nada que instalar.
// - Las partes (<pcs-part name="…">) se ponen en su sitio antes de contar.
// - Que el JavaScript del diseño nombre un id, una clase o un data- del elemento es una pista, no una prueba.
// - Los atributos de las listas y los de las marcas (data-pcs-link…) salen de site/.pcs/rules.json: uno que ese kit no conoce
//   no hace nada, y así se cuenta. Los filtros de cada recurso, de site/data/<recurso>.js.
// - Las páginas de site/pages/ se llaman por su carpeta (tema/pagina), y sus rutas se leen desde ella; las de una parte, desde site/.
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const USAGE = `Uso: node tools/site-census.mjs [carpeta] [--json]

Lista lo que se puede tocar en cada página del sitio y dice si funciona.

  carpeta   la carpeta site/ del diseño (por omisión, la que está junto a tools/)
  --json    el resultado en JSON
  --help    esta ayuda

Estados: FUNCIONA, FALSO (parece que hace algo y no hace nada), PENDIENTE (leyendo no se sabe) y A REVISAR (míralo a mano).

Sale con 0 si no hay ningún FALSO, con 1 si hay alguno y con 2 si NO SE PUDO MEDIR.`

const WORKS = 'FUNCIONA'
const FAKE = 'FALSO'
const PENDING = 'PENDIENTE'
const REVIEW = 'A REVISAR'
const ORDER = { [FAKE]: 0, [PENDING]: 1, [REVIEW]: 2, [WORKS]: 3 }
const FAKE_FIELD = /^\s*(buscar|search|escrib\w*|introduce)\b.*?(\.{2,}|…)\s*$/i
const VOID = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'])
const CENSUS = new Set(['a', 'pcs-link', 'button', 'input', 'select', 'textarea', 'form', 'pcs-form', 'pcs-list', 'video', 'iframe', 'img', 'source'])
const FIELDS = ['input', 'select', 'textarea']
//Los <input> en los que no se elige nada: ahí un filtro no filtra.
const NOT_CHOOSABLE = ['button', 'submit', 'reset', 'image', 'file', 'hidden']
const IN_TEMPLATE = 'dentro de una <template>: ahí no se resuelve'
const LIST = 'data-pcs-list'
const RECORD = 'data-pcs-record'
//Dónde empieza y acaba una parte ya puesta en su sitio: sus rutas no se leen desde la carpeta de la página.
const PART_START = 'pcs-part-start'
const PART_END = 'pcs-part-end'

const has = (object, key) => typeof key === 'string' && Object.prototype.hasOwnProperty.call(object, key)

//Los nombres y los textos vienen del diseño: un carácter de control movería el cursor o cambiaría el título de la terminal.
const printable = (text) => String(text).replace(/[\x00-\x08\x0B-\x1F\x7F-\x9F]/g, '')
const say = (text) => console.log(printable(text))
//En una sola línea: un salto dentro de un atributo escribiría líneas que no son del censo.
const inLine = (text) => printable(String(text).replace(/\s+/g, ' '))

//Todo lo que impide medir sale con 2, nunca con 0 ni con 1: un 0 diría que el sitio está bien sin haberlo mirado.
function notMeasured(reason) {
	say(`site-census: NO SE PUDO MEDIR: ${reason}`)
	process.exitCode = 2
}

process.on('uncaughtException', (error) => {
	notMeasured(error && error.message ? error.message : String(error))
})

function read(file) {
	return fs.readFileSync(file, 'utf8')
}

//Si está dentro de root sin pasar por ningún enlace simbólico: un diseño ajeno podría apuntar a cualquier archivo del equipo.
function isOwn(root, file) {
	const steps = path.relative(root, file).split(path.sep)
	let current = root
	for (const step of steps) {
		if (step === '..' || path.isAbsolute(step)) return false
		current = path.join(current, step)
		const stat = fs.lstatSync(current, { throwIfNoEntry: false })
		if (!stat || stat.isSymbolicLink()) return false
	}
	return true
}

function walkFiles(root, folder, out = []) {
	const dir = path.join(root, folder)
	for (const entry of isOwn(root, dir) ? fs.readdirSync(dir, { withFileTypes: true }) : []) {
		if (entry.name.startsWith('.')) continue
		const full = path.join(dir, entry.name)
		if (entry.isDirectory()) walkFiles(root, path.join(folder, entry.name), out)
		else if (entry.isFile()) out.push(full)
	}
	return out
}

function readJson(root, name) {
	const file = path.join(root, name)
	if (!isOwn(root, file)) return {}
	try {
		const data = JSON.parse(read(file))
		return data && typeof data === 'object' ? data : {}
	} catch {
		throw new Error(`${file} está dañado.`)
	}
}

//Los filtros que declara un recurso, de su data/<recurso>.js, o el motivo por el que no se sabe.
function filtersOf(site, resource, namePattern) {
	if (!namePattern.test(resource)) return { names: null, reason: 'el nombre del recurso no vale' }
	const file = path.join(site, 'data', `${resource}.js`)
	if (!isOwn(site, file)) return { names: null, reason: `falta site/data/${resource}.js` }
	//Se lee, no se ejecuta: viene con el diseño. El sistema lo escribe como una asignación con JSON.
	const match = /\bPCS_DATA\[\s*["']([^"']*)["']\s*\]\s*=\s*([\s\S]*)$/.exec(read(file))
	if (match && match[1] === resource) {
		try {
			//Sin los comentarios de línea; las cadenas se saltan enteras, porque una dirección también lleva «//».
			const set = JSON.parse(match[2].replace(/"(?:[^"\\]|\\.)*"|\/\/[^\n]*/g, (found) => found.startsWith('"') ? found : '').replace(/;?\s*$/, ''))
			if (set && typeof set === 'object' && !Array.isArray(set)) return { names: Object.keys(set.filters && typeof set.filters === 'object' ? set.filters : {}), reason: null }
		} catch {
			//El motivo, abajo.
		}
	}
	return { names: null, reason: `no entiendo site/data/${resource}.js` }
}

function census(site) {
	const rules = readJson(site, path.join('.pcs', 'rules.json'))
	const namePattern = new RegExp(typeof rules.namePattern === 'string' ? rules.namePattern : '^[a-z0-9]+(-[a-z0-9]+)*$')
	const handled = Array.isArray(rules.handledAttributes) ? rules.handledAttributes.filter((p) => typeof p === 'string' && p !== '') : []
	//Sin rules.json (un site/ suelto), los nombres que las listas tuvieron siempre; los filtros, solo si las reglas los traen.
	const lists = Object.assign({ more: 'data-pcs-more', search: 'data-pcs-search', searchInput: 'q' }, rules.lists || {})
	const isObject = (value) => value !== null && typeof value === 'object'
	const marks = isObject(rules.marks) ? rules.marks : {}
	//El atributo obligatorio que le falta a una marca, o que lleva vacío.
	const emptyRequired = (mark, a) => Object.entries(has(marks, mark) && isObject(marks[mark].attributes) ? marks[mark].attributes : {}).filter(([name, rule]) => isObject(rule) && rule.required === true && (a[name] ?? '') === '').map(([name]) => name)[0]
	//Las marcas que pueden ir como atributo de un elemento; unas reglas que no las traen no hacen nada con él.
	const attributeMarks = Object.entries(marks).filter(([, rule]) => isObject(rule) && isObject(rule.attribute) && typeof rule.attribute.value === 'string').map(([mark, rule]) => ({
		mark,
		name: `data-${mark}`,
		on: Array.isArray(rule.attribute.on) ? rule.attribute.on : null,
		value: rule.attribute.value,
		keep: rule.attribute.keep === true,
		values: isObject(rule.attributes) && isObject(rule.attributes[rule.attribute.value]) && Array.isArray(rule.attributes[rule.attribute.value].values) ? rule.attributes[rule.attribute.value].values : null,
	}))
	const notOn = isObject(rules.attributeMarks) && Array.isArray(rules.attributeMarks.notOn) ? rules.attributeMarks.notOn : []
	const manifest = readJson(path.dirname(site), 'pcs.json')
	const served = Array.isArray(manifest.served) ? manifest.served.filter((p) => typeof p === 'string' && p !== '') : []
	const designJs = walkFiles(site, 'assets').filter((f) => /\.m?js$/i.test(f)).map(read).join('\n')

	//Las partes, en su sitio (hasta 5 niveles): la que no existe se deja como está, y lo dice CHECK.html.
	function withParts(html, depth = 0) {
		if (depth > 5) return html
		return html.replace(/<pcs-part\s+name="([a-z0-9-]+)"\s*>\s*<\/pcs-part>/gi, (whole, name) => {
			const file = path.join(site, 'parts', `${name}.html`)
			return isOwn(site, file) ? `<${PART_START}>${withParts(read(file), depth + 1)}<${PART_END}>` : whole
		})
	}

	//Un lector mínimo: etiquetas de inicio y fin, texto, comentarios fuera, y el texto de <script> aparte.
	function parse(html) {
		const items = []
		const ids = new Set()
		//El id de cada lista y su recurso.
		const listIds = new Map()
		const stack = []
		let scripts = ''
		const tag = /<!--[\s\S]*?-->|<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^\s"'>\/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>`]+))?)*)\s*\/?>/g
		const attr = /([^\s"'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g
		let last = 0
		let partDepth = 0
		let match
		const addText = (text) => {
			for (const open of stack) {
				if (open.entry.collect) open.entry.text += text
			}
		}
		while ((match = tag.exec(html)) !== null) {
			addText(html.slice(last, match.index).replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&'))
			last = tag.lastIndex
			if (match[0].startsWith('<!--')) continue
			const name = match[2].toLowerCase()
			if (name === PART_START || name === PART_END) {
				partDepth += name === PART_START ? 1 : -1
				if (name === PART_START && stack.some((s) => s.name === 'template')) items.push({ tag: 'pcs-part', a: {}, text: '', form: null, broken: `<pcs-part> ${IN_TEMPLATE}` })
				continue
			}
			if (match[1]) {
				for (let i = stack.length - 1; i >= 0; i--) {
					if (stack[i].name === name) {
						stack.splice(i)
						break
					}
				}
				continue
			}
			const a = {}
			let am
			attr.lastIndex = 0
			while ((am = attr.exec(match[3] || '')) !== null) {
				a[am[1].toLowerCase()] = am[2] ?? am[3] ?? am[4] ?? ''
			}
			if (a.id) ids.add(a.id)
			if (a.id && has(a, LIST)) listIds.set(a.id, a[LIST])
			if (name === 'script' || name === 'style') {
				const end = html.toLowerCase().indexOf(`</${name}>`, last)
				const body = end === -1 ? '' : html.slice(last, end)
				if (name === 'script' && !a.src) scripts += body + '\n'
				tag.lastIndex = last = end === -1 ? html.length : end + name.length + 3
				continue
			}
			const inTemplate = stack.some((s) => s.name === 'template')
			const form = stack.filter((s) => s.name === 'form' || s.name === 'pcs-form').pop()
			const entry = {
				tag: name, a, text: '', collect: false, filters: false, mark: null, broken: null, inPart: partDepth > 0,
				form: form ? form.entry : null,
				inList: stack.some((s) => s.name === 'template' || s.name === 'pcs-list'),
			}
			//El elemento es la marca que lleva, con el atributo de ella; con keep se queda como está, y la marca es su contenido.
			for (const mark of attributeMarks.filter((m) => has(a, m.name))) {
				if (inTemplate) entry.broken ??= `${mark.name} ${IN_TEMPLATE}`
				else if (mark.on ? !mark.on.includes(name) : name.startsWith('pcs-') || notOn.includes(name)) entry.broken ??= `${mark.name} no hace nada en un <${name}>${mark.on ? `: va en <${mark.on.join('> o <')}>` : ''}`
				else if (a[mark.name] === '' && emptyRequired(mark.mark, { [mark.value]: '' }) === mark.value) entry.broken ??= `${mark.name} está vacío: no dice nada`
				else if (!mark.keep) entry.mark ??= mark
			}
			if (name.startsWith('pcs-') || has(marks, name)) {
				const empty = emptyRequired(name, a)
				if (inTemplate) entry.broken = `<${name}> ${IN_TEMPLATE}`
				else if (empty) entry.broken ??= `<${name}> sin ${empty}, o vacío: no dice nada`
			}
			if (entry.mark && !entry.broken) {
				entry.tag = entry.mark.mark
				entry.a = { ...a, [entry.mark.value]: a[entry.mark.name] }
			}
			if (has(a, lists.filter) && entry.form) entry.form.filters = true
			if (CENSUS.has(name) || entry.mark || entry.broken || [LIST, RECORD, lists.more, lists.loading, lists.error, lists.filter].some((key) => has(a, key))) {
				entry.collect = ['a', 'pcs-link', 'button'].includes(name) || has(a, lists.more)
				items.push(entry)
			} else if (name === 'div') {
				entry.tag = 'div-candidato'
				entry.collect = true
				items.push(entry)
			}
			if (!VOID.has(name)) stack.push({ name, entry })
		}
		return { items, ids, listIds, scripts }
	}

	const label = (e) => {
		const text = e.text.replace(/\s+/g, ' ').trim() || e.a['aria-label'] || e.a.title || e.a.alt || e.a.placeholder || e.a.name || (e.a.id ? `#${e.a.id}` : '')
		return (text || '(sin texto)').slice(0, 50)
	}
	const hooksIn = (a, js) => [...(a.class || '').split(/\s+/), a.id || '', ...Object.keys(a).filter((k) => k.startsWith('data-'))].filter((n) => n && n.length > 2 && js.includes(n))
	//Un id o un atributo data- que el JS nombra es un manejador probable; solo una clase puede ser una animación o un estilo.
	const strongHooks = (a, js) => [a.id || '', ...Object.keys(a).filter((k) => k.startsWith('data-'))].filter((n) => n && n.length > 2 && js.includes(n))
	const byHooks = (a, js, what) => {
		const strong = strongHooks(a, js)
		if (strong.length) return [WORKS, `${what}, con manejador en el JS (${strong.slice(0, 2).join(', ')})`]
		const weak = hooksIn(a, js)
		return weak.length ? [REVIEW, `${what}; solo su clase aparece en el JS (${weak.slice(0, 2).join(', ')}): puede ser una animación`] : null
	}
	const handledBy = (a) => handled.find((prefix) => Object.keys(a).some((k) => k.startsWith(prefix))) || null
	const projectHandles = (e) => handledBy(e.a) || (e.form ? handledBy(e.form.a) : null)
	//Una ruta del diseño, desde site/: la de una página de site/pages/ sale de su carpeta, y la de una parte, de site/. null si se sale.
	const fromSite = (e, ref) => {
		const base = e.inPart || ref.startsWith('/') ? '' : e.folder
		const joined = path.posix.normalize(path.posix.join(base, ref.replace(/^\/+/, '')))
		return joined === '..' || joined.startsWith('../') ? null : joined
	}
	const localFile = (e, src) => {
		let clean = String(src).split('#')[0].split('?')[0]
		try {
			clean = decodeURIComponent(clean)
		} catch {
			//Un «%» suelto: el nombre, tal cual.
		}
		const inSite = clean ? fromSite(e, clean) : null
		return inSite === null ? null : path.join(site, inSite)
	}
	//«pages/tema/pagina.html» es la página «tema/pagina».
	const pageName = (inSite) => inSite.replace(/\/$/, '').replace(/\.html$/i, '').replace(/^pages\/(?=[^/]+\/)/, '')
	const hostOf = (href) => {
		try {
			return new URL(href, 'https://x').host
		} catch {
			return null
		}
	}

	//Lo que hacen los atributos de lista del kit; null si el elemento no lleva ninguno.
	function classifyList(e, listIds) {
		const { tag, a } = e
		const target = (key) => `la lista #${a[key]}`
		const missing = (key, what) => listIds.has(a[key]) ? null : [FAKE, `${what} de ${target(key)}, que no está en la página`]
		if (has(a, LIST)) return [WORKS, `lista «${a[LIST]}»` + (a['data-pcs-count'] ? `, ${a['data-pcs-count']} de entrada` : '') + (has(a, lists.url) ? ', con sus filtros en la dirección' : '')]
		if (has(a, RECORD)) return [WORKS, `ficha de «${a[RECORD]}»`]
		if (has(a, lists.more)) return missing(lists.more, '«Cargar más»') || [WORKS, `«Cargar más» de ${target(lists.more)} (lo hace el kit)`]
		if (has(a, lists.search)) return missing(lists.search, 'búsqueda') || [WORKS, `búsqueda de ${target(lists.search)} (lo hace el kit)`]
		if (has(a, lists.filter)) {
			if (!['select', 'input', 'button'].includes(tag)) return [FAKE, `filtro de ${target(lists.filter)} en un <${tag}>: solo vale en <select>, <input> o <button>`]
			if (!a.name) return [FAKE, `filtro de ${target(lists.filter)} sin name: no dice qué filtra`]
			if (tag === 'button' && (a.type || '').trim().toLowerCase() !== 'button') return [FAKE, `filtro «${a.name}» de ${target(lists.filter)} en un <button> sin type="button": al pulsarlo enviaría su formulario`]
			const type = (a.type || '').trim().toLowerCase()
			if (tag === 'input' && NOT_CHOOSABLE.includes(type)) return [FAKE, `filtro «${a.name}» de ${target(lists.filter)} en un <input type="${type}">: no se elige nada en él`]
			const lost = missing(lists.filter, `filtro «${a.name}»`)
			if (lost) return lost
			const resource = listIds.get(a[lists.filter])
			const { names, reason } = filtersOf(site, resource, namePattern)
			if (names === null) return [PENDING, `filtro «${a.name}» de ${target(lists.filter)}: no se sabe si el recurso «${resource}» lo tiene: ${reason}`]
			if (!names.includes(a.name)) return [FAKE, `filtro «${a.name}» de ${target(lists.filter)}: el recurso «${resource}» no lo tiene (${names.length ? `tiene ${names.join(', ')}` : 'no tiene ninguno'})`]
			return [WORKS, `filtro «${a.name}» de ${target(lists.filter)}${has(a, lists.options) ? ', con las opciones del recurso' : ''} (lo hace el kit)`]
		}
		for (const [key, what] of [[lists.loading, 'aviso de espera'], [lists.error, 'aviso de fallo']]) {
			if (has(a, key)) return listIds.has(a[key]) ? [WORKS, `${what} de ${target(key)} (lo hace el kit)`] : [REVIEW, `${what} de ${target(key)}, que no está en la página`]
		}
		return null
	}

	//Un formulario que manejan las listas: el de la búsqueda, o uno con filtros y sin action (su envío solo los aplica).
	const isListForm = (form) => form !== null && form.tag === 'form' && (has(form.a, lists.search) || (form.filters && !form.a.action))

	//Un formulario que abre una página del sitio, como un enlace, y si existe; null si no lo es, o si va a otro archivo del paquete. Compiler::formOpensPage().
	function pageOfForm(form, pages) {
		const action = (form.a.action ?? '').replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '')
		const page = action.split(/[?#]/)[0]
		if (form.tag !== 'form' || /^(?:post|dialog)$/i.test(form.a.method || '') || /^(?:[a-z][a-z0-9+.-]*:|[/\\#?]|\{\{)/i.test(action) || action.includes('{{') || !page.endsWith('.html')) return null
		const inSite = fromSite(form, page)
		if (inSite !== null && !pages.has(pageName(inSite)) && served.some((p) => inSite.startsWith(p))) return null
		if (inSite !== null && pages.has(pageName(inSite))) return [WORKS, `va a la página «${pageName(inSite)}»`]
		const file = localFile(form, page)
		return file && fs.existsSync(file) ? null : [FAKE, `va a la página «${page}», que no existe`]
	}
	const byForm = (form, pages, what) => {
		const verdict = form ? pageOfForm(form, pages) : null
		return verdict && [verdict[0], `${what} que ${verdict[1]}`]
	}

	function classify(e, pages, ids, listIds, js) {
		if (e.broken) return [FAKE, e.broken]
		const { tag, a } = e
		const project = projectHandles(e)
		const list = classifyList(e, listIds)
		if (list) return list
		if (e.mark && e.mark.values && !e.mark.values.includes(a[e.mark.value])) return [FAKE, `${e.mark.name}="${a[e.mark.value]}", que no existe: vale ${e.mark.values.join(', ')}`]
		if (tag === 'pcs-link') {
			const target = a.page || ''
			return pages.has(target) ? [WORKS, `página «${target}»`] : [FAKE, `página «${target}», que no existe`]
		}
		if (tag === 'a') {
			const href = (a.href ?? '').trim()
			if (e.inList && href.includes('{{')) return [WORKS, 'enlace de la lista (dato)']
			if (project) return [WORKS, `lo maneja el proyecto (${project}…)`]
			if (href === '' || href === '#') {
				return byHooks(a, js, 'sin destino') || [FAKE, `href «${href}» sin manejador: finge (si su destino no se sabe, anótalo como pendiente)`]
			}
			if (href.startsWith('#')) {
				if (ids.has(href.slice(1))) return [WORKS, `ancla ${href}`]
				return byHooks(a, js, `ancla ${href}`) || [FAKE, `ancla ${href}, que no existe en la página`]
			}
			if (/^(mailto|tel):/i.test(href)) return [WORKS, href.split(':')[0].toLowerCase()]
			if (/^https?:\/\//i.test(href) || href.startsWith('//')) {
				const host = hostOf(href)
				return host ? [WORKS, `externo (${host})`] : [FAKE, `enlace a «${href}», que no es una dirección`]
			}
			const page = href.split('#')[0].split('?')[0]
			if (page === '') return [WORKS, 'esta misma página, con otra búsqueda o filtro']
			const inSite = fromSite(e, page)
			const name = inSite === null ? null : pageName(inSite)
			if (pages.has(name)) return [WORKS, `página «${name}»`]
			const file = localFile(e, href)
			if (file && fs.existsSync(file)) return [WORKS, `archivo «${path.basename(file)}»`]
			const prefix = served.find((p) => inSite !== null && inSite.startsWith(p))
			if (prefix) return [PENDING, `lo sirve el proyecto (${prefix}): no está en el paquete`]
			return [FAKE, `enlace a «${href}», que no existe`]
		}
		if (tag === 'button') {
			if (project) return [WORKS, `lo maneja el proyecto (${project}…)`]
			const panel = a.popovertarget || a.commandfor
			if (panel) return ids.has(panel) ? [WORKS, `abre o cierra #${panel} (lo hace el navegador)`] : [FAKE, `abre #${panel}, que no está en la página`]
			const type = (a.type || 'submit').toLowerCase()
			if (e.form && type === 'reset') return [WORKS, 'vacía el formulario']
			if (e.form && type === 'submit') {
				if (isListForm(e.form)) return [WORKS, 'aplica la búsqueda o los filtros de la lista (lo hace el kit)']
				const byPage = has(a, 'formaction') ? null : byForm(e.form, pages, 'envía un formulario')
				if (byPage) return byPage
				return hooksIn(e.form.a, js).length ? [WORKS, 'envía un formulario manejado por el JS'] : [PENDING, 'envía un formulario: ver el formulario']
			}
			return byHooks(a, js, 'botón') || [FAKE, 'botón sin manejador conocido']
		}
		if (FIELDS.includes(tag)) {
			if (a.type === 'hidden') return [WORKS, 'campo oculto']
			if (project) return [WORKS, `campo que maneja el proyecto (${project}…)`]
			if (e.form && has(e.form.a, lists.search) && a.name === lists.searchInput && tag === 'input') return [WORKS, 'texto de la búsqueda de la lista (lo hace el kit)']
			const byPage = byForm(e.form, pages, 'campo de un formulario')
			if (byPage) return byPage
			if (e.form && hooksIn(e.form.a, js).length) return [WORKS, 'campo de un formulario manejado por el JS']
			if (isListForm(e.form)) return byHooks(a, js, 'campo') || [REVIEW, 'campo del formulario de una lista que el kit no lee']
			return e.form ? [PENDING, 'campo de un formulario'] : byHooks(a, js, 'campo fuera de un formulario') || [FAKE, 'campo fuera de un formulario: no se envía']
		}
		if (tag === 'div-campo') return [FAKE, 'parece un campo y es un <div>']
		if (tag === 'form') {
			if (project) return [WORKS, `formulario que maneja el proyecto (${project}…)`]
			if (isListForm(e)) return [WORKS, 'filtros de una lista (lo hace el kit)']
			return byForm(e, pages, 'formulario') || byHooks(a, js, 'formulario') || (a.action ? [PENDING, `formulario con action «${a.action}»: comprobar quién lo recibe`] : [FAKE, 'formulario sin action ni manejador'])
		}
		if (tag === 'pcs-form') return [WORKS, `formulario del sistema «${a.action || ''}»`]
		if (tag === 'pcs-list') return [WORKS, `lista «${a.resource || ''}» (forma antigua)`]
		if (tag === 'video' || tag === 'iframe' || tag === 'source') {
			const src = a.src || ''
			if (!src) return tag === 'iframe' ? [FAKE, 'iframe sin src'] : [WORKS, tag === 'video' ? 'contenedor (las fuentes van dentro)' : 'fuente de una imagen']
			if (/^https?:\/\//i.test(src) || src.startsWith('//')) return [WORKS, `${tag} externo (${hostOf(src) || src})`]
			const file = localFile(e, src)
			return e.inList && src.includes('{{') || file && fs.existsSync(file) ? [WORKS, `${tag} «${path.basename(src)}»`] : [FAKE, `${tag} «${src}», que no existe`]
		}
		if (tag === 'img') {
			if (!has(a, 'alt')) return [REVIEW, 'imagen sin alt']
			return a.alt === '' ? [WORKS, 'decorativa (alt="")'] : [WORKS, 'con alt']
		}
		if (e.mark) return [WORKS, `marca «${tag}»`]
		return [REVIEW, '']
	}

	const isPage = (f) => f.toLowerCase().endsWith('.html')
	//Un .html suelto en site/pages/ no es una página: lo dice CHECK.html.
	const nested = walkFiles(site, 'pages').map((f) => path.relative(site, f).split(path.sep).join('/')).filter((f) => isPage(f) && f.split('/').length > 2)
	const pageFiles = [...fs.readdirSync(site, { withFileTypes: true }).filter((entry) => entry.isFile() && isPage(entry.name)).map((entry) => entry.name).sort(), ...nested.sort()]
	if (!pageFiles.length) {
		throw new Error(`en ${site} no hay ninguna página .html (¿es la carpeta site/?).`)
	}
	const pages = new Set(pageFiles.map(pageName))
	const report = []
	const totals = { [WORKS]: 0, [FAKE]: 0, [PENDING]: 0, [REVIEW]: 0 }
	for (const file of pageFiles) {
		const parsed = parse(withParts(read(path.join(site, file))))
		const js = designJs + '\n' + parsed.scripts
		const rows = new Map()
		let linksOk = 0
		let decorative = 0
		for (const e of parsed.items) {
			e.folder = path.posix.dirname(file) === '.' ? '' : path.posix.dirname(file)
			if (e.tag === 'div-candidato') {
				if (!(e.a.placeholder || FAKE_FIELD.test(e.text.replace(/\s+/g, ' ')))) continue
				e.tag = 'div-campo'
			}
			const [state, why] = classify(e, pages, parsed.ids, parsed.listIds, js)
			totals[state]++
			if ((e.tag === 'img' || e.tag === 'pcs-image') && state === WORKS) {
				decorative += why.startsWith('decorativa') ? 1 : 0
				continue
			}
			if ((e.tag === 'a' || e.tag === 'pcs-link') && state === WORKS && /^(página|externo|mailto|tel)/.test(why)) {
				linksOk++
				continue
			}
			const row = { state, tag: e.tag, text: label(e), why }
			rows.set(JSON.stringify(row), row)
		}
		const sorted = [...rows.values()].sort((x, y) => ORDER[x.state] - ORDER[y.state] || x.text.localeCompare(y.text))
		report.push({ page: file, linksOk, decorative, rows: sorted })
	}
	return { site, totals, pages: report }
}

function print(result) {
	const { totals, pages } = result
	for (const p of pages) {
		say(`\n## ${inLine(p.page)}  (enlaces que funcionan: ${p.linksOk}; imágenes decorativas con alt="": ${p.decorative})`)
		if (!p.rows.length) console.log('  nada más que revisar')
		for (const r of p.rows) say(`  ${r.state.padEnd(9)} | ${r.tag.padEnd(10)} | ${inLine(r.text).padEnd(50)} | ${inLine(r.why)}`)
	}
	console.log(`\nsite-census: ${pages.length} página(s) · FUNCIONA ${totals[WORKS]} · FALSO ${totals[FAKE]} · PENDIENTE ${totals[PENDING]} · A REVISAR ${totals[REVIEW]}`)
}

function main() {
	const argv = process.argv.slice(2)
	if (argv.includes('--help')) {
		console.log(USAGE)
		return
	}
	if (Number(process.versions.node.split('.')[0]) < 22) {
		notMeasured(`necesita Node 22 o más reciente, y este es ${process.version}.`)
		return
	}
	const unknown = argv.find((a) => a.startsWith('-') && a !== '--json')
	const folders = argv.filter((a) => !a.startsWith('-'))
	if (unknown || folders.length > 1) {
		notMeasured(`${unknown ? `no conozco ${unknown}` : 'solo se mira una carpeta cada vez'}.\n\n${USAGE}`)
		return
	}
	const site = path.resolve(folders[0] || path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'site'))
	if (!fs.existsSync(site) || !fs.statSync(site).isDirectory()) {
		notMeasured(`no encuentro la carpeta ${site}.`)
		return
	}
	const result = census(site)
	//JSON escapa los controles hasta 0x1F; de 0x7F a 0x9F, no.
	if (argv.includes('--json')) console.log(JSON.stringify(result, null, 1).replace(/[\x7F-\x9F]/g, (found) => `\\u00${found.charCodeAt(0).toString(16)}`))
	else print(result)
	process.exitCode = result.totals[FAKE] > 0 ? 1 : 0
}

main()
