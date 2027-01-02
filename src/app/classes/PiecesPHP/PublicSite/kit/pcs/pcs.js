//Vista previa de las marcas <pcs-*> (ADR 0084): desde <head> carga rules.js, parts/parts.js y data/ con <script>, nunca fetch
//(file:// no deja leer), y pinta cada marca al leerla, antes que los scripts del diseñador; los datos, como texto.
(function () {
	'use strict'

	if (window.PCS_PREVIEW_LOADED) {
		return
	}
	window.PCS_PREVIEW_LOADED = true

	var script = document.currentScript
	var pcsBase = script && script.src ? new URL('./', script.src) : new URL('.pcs/', document.baseURI)
	var siteRoot = new URL('../', pcsBase)
	var MAX_DEPTH = 10
	//Dónde está la página abierta dentro de site/ y cómo se vuelve a site/ desde ella: '' en la raíz, «../../» en una anidada.
	var folders = openFolders()
	var toSite = new Array(folders.length + 1).join('../')

	var notices = []
	var loadedScripts = {}
	var settled = {}
	var writing = false
	var booted = false
	var painting = 0
	var pending = []
	var later = []

	//Los comportamientos de vista previa, uno por marca. Las reglas (qué marcas existen y sus atributos) vienen de rules.js.
	var behaviors = {
		'pcs-part': renderPart,
		'pcs-link': renderLink,
		'pcs-meta': renderMeta,
		'pcs-image': renderImage,
		'pcs-text': renderText,
		'pcs-list': renderList,
		'pcs-form': renderForm,
	}

	function siteUrl(path) {
		return new URL(path, siteRoot).href
	}

	//Mientras el lector corre como <script> normal durante la lectura de la página, escribe <script src> que la detienen
	//hasta cargarse: así las partes y los datos están antes que el HTML y los scripts del diseñador. Si no, los añade.
	function writeScript(url) {
		var tag = url ? '<script src="' + url.replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '"><\/script>' : '<script>window.PCSPreview.resume()<\/script>'
		document.write(tag)
	}

	function loadScript(path) {
		var url = siteUrl(path)
		if (loadedScripts[url]) {
			return loadedScripts[url]
		}
		if (writing) {
			writeScript(url)
			settled[url] = true
			loadedScripts[url] = Promise.resolve(true)
			return loadedScripts[url]
		}
		loadedScripts[url] = new Promise(function (resolve) {
			var tag = document.createElement('script')
			tag.src = url
			tag.onload = function () {
				settled[url] = true
				resolve(true)
			}
			tag.onerror = function () {
				settled[url] = true
				resolve(false)
			}
			document.head.appendChild(tag)
		})
		return loadedScripts[url]
	}

	function notice(text) {
		if (notices.indexOf(text) === -1) {
			notices.push(text)
		}
	}

	function rules() {
		return window.PCS_RULES && window.PCS_RULES.marks ? window.PCS_RULES : null
	}

	//El archivo abierto, decodificado y, si es de una carpeta de pages/, con ella delante: como nombra la página page=.
	function openFile() {
		var file = decoded(location.pathname.split('/').pop() || '')
		return file && folders.length > 1 && folders[0] === 'pages' ? folders.slice(1).concat(file).join('/') : file
	}

	//Con un «%» mal formado, decodeURIComponent lanza y tumbaría la vista previa.
	function decoded(text) {
		try {
			return decodeURIComponent(text)
		} catch (error) {
			return text
		}
	}

	function pageName() {
		return openFile().replace(/\.html?$/i, '') || 'inicio'
	}

	//Las carpetas entre site/ y la página abierta: ['pages', 'servicios'] en una anidada, ninguna en la raíz.
	function openFolders() {
		var opened = location.href.split(/[?#]/)[0]
		return opened.indexOf(siteRoot.href) === 0 ? opened.slice(siteRoot.href.length).split('/').slice(0, -1).map(decoded) : []
	}

	//Una ruta escrita como desde site/ (la de una parte o la de un dato), desde la página abierta. Relativa y no absoluta: así
	//vale igual con doble clic, por http y con un {{campo}} dentro.
	function siteRelative(value) {
		var text = String(value)
		var clean = text.replace(/^[\x00-\x20]+/, '')
		return clean !== '' && !/^(?:[a-z][a-z0-9+.-]*:|[/\\#?]|\{\{)/i.test(clean) ? toSite + clean : text
	}

	//Las candidatas de un srcset, con los espacios de por medio: una «data:» lleva comas y no se parte por ellas.
	function siteRelativeSet(value) {
		return value.replace(/([\s,]*)([^\s,](?:\S*[^\s,])?)([^,]*)/g, function (all, before, url, rest) {
			return before + siteRelative(url) + rest
		})
	}

	function siteRelativeCss(css) {
		return css.replace(/(url\(\s*['"]?)([^'")]+)/gi, function (all, open, url) {
			return open + siteRelative(url)
		})
	}

	//Las rutas de una parte se escriben como desde site/: en una página anidada se les pone delante lo que falta, también
	//dentro de sus <template>. Los atributos de una marca <pcs-…> no son rutas.
	function rebasePart(content) {
		if (!content || toSite === '') {
			return
		}
		Array.prototype.forEach.call(content.querySelectorAll('*'), function (element) {
			if (element.localName === 'template') {
				rebasePart(element.content)
			}
			if (element.localName.indexOf('pcs-') === 0) {
				return
			}
			URL_ATTRIBUTES.forEach(function (name) {
				if (element.hasAttribute(name)) {
					element.setAttribute(name, (name.indexOf('srcset') !== -1 ? siteRelativeSet : siteRelative)(element.getAttribute(name)))
				}
			})
			if (element.hasAttribute('style')) {
				element.setAttribute('style', siteRelativeCss(element.getAttribute('style')))
			}
			if (element.localName === 'style') {
				element.textContent = siteRelativeCss(element.textContent)
			}
		})
	}

	//Un recuadro visible en lugar de una marca que no se puede pintar: el diseñador lo ve sin abrir la consola.
	function problemBox(element, text) {
		var box = document.createElement('span')
		box.className = 'pcs-preview-problem'
		box.setAttribute(
			'style',
			'display:inline-block;margin:2px;padding:4px 8px;border:2px dashed #c0392b;background:#fdecea;color:#7b1d12;' +
			'font:13px/1.4 system-ui,sans-serif;border-radius:4px'
		)
		box.textContent = text
		element.replaceWith(box)
		notice(text)
	}

	function copyAttributes(from, to, skip) {
		for (var i = 0; i < from.attributes.length; i++) {
			var attribute = from.attributes[i]
			if (skip.indexOf(attribute.name) === -1) {
				to.setAttribute(attribute.name, attribute.value)
			}
		}
	}

	function moveChildren(from, to) {
		while (from.firstChild) {
			to.appendChild(from.firstChild)
		}
	}

	//Comprueba los atributos obligatorios y sus patrones con las reglas compartidas; devuelve el problema o ''.
	function attributeProblem(element) {
		var all = rules()
		if (!all) {
			return ''
		}
		var tag = element.localName
		var rule = all.marks[tag]
		if (!rule) {
			return 'Marca desconocida <' + tag + '>: abre CHECK.html para ver qué hacer.'
		}
		var attributes = rule.attributes || {}
		for (var name in attributes) {
			var spec = attributes[name]
			var value = element.getAttribute(name)
			if (value === null || value === '' || element.pcsIsAttribute && isBlank(value)) {
				if (spec.required) {
					return 'A <' + tag + '> le falta el atributo ' + name + '.'
				}
				continue
			}
			if (spec.pattern) {
				var source = all[spec.pattern + 'Pattern'] || spec.pattern
				if (!new RegExp(source).test(value)) {
					return 'El atributo ' + name + '="' + value + '" de <' + tag + '> no vale: ' + (spec.pattern === 'name' || spec.pattern === 'page' ? 'solo minúsculas, números y guiones.' : 'abre CHECK.html para ver qué hacer.')
				}
			}
			if (spec.integer) {
				var number = Number(value)
				if (!/^\d+$/.test(value) || number < spec.integer.min || number > spec.integer.max) {
					return 'El atributo ' + name + '="' + value + '" de <' + tag + '> debe ser un número entre ' + spec.integer.min + ' y ' + spec.integer.max + '.'
				}
			}
			if (Array.isArray(spec.values) && spec.values.indexOf(value) === -1) {
				return 'El atributo ' + name + '="' + value + '" de <' + tag + '> no existe: usa uno de estos: ' + spec.values.join(', ') + '.'
			}
		}
		return ''
	}

	//──── Las marcas por atributo (data-pcs-link, data-pcs-text…): el elemento pasa a la marca de siempre, y se pinta esa ────

	//Lo que no lleva contenido está entero en cuanto aparece; lo demás, cuando el navegador ya leyó lo que sigue.
	var VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr']
	var knownMarks = null

	//Como MarkRules::attributeMarks(), en el orden de las reglas. Con unas reglas viejas, ninguna.
	function attributeMarks() {
		var all = rules()
		if (!all) {
			return []
		}
		//Los de las listas y el motor no son de ninguna marca: data-pcs-loading es la espera de una lista.
		var lists = all.lists || {}
		var reserved = Object.keys(lists.attributes || {}).concat([lists.item, lists.empty, lists.initial || 'data-pcs-initial', lists.more, lists.loading, lists.error, lists.search, lists.filter, lists.options, lists.url, 'data-pcs-record'], (all.attributeMarks || {}).engine || [])
		knownMarks = knownMarks || Object.keys(all.marks).filter(function (mark) {
			return all.attributeMarks && all.marks[mark].attribute
		}).map(function (mark) {
			var form = all.marks[mark].attribute
			var others = {}
			Object.keys(all.marks[mark].attributes || {}).forEach(function (name) {
				if (name !== form.value && reserved.indexOf('data-pcs-' + name) === -1) {
					others['data-pcs-' + name] = name
				}
			})
			return { attribute: 'data-' + mark, mark: mark, on: Array.isArray(form.on) ? form.on : null, value: form.value, keep: form.keep === true, others: others }
		})
		return knownMarks
	}

	//MarkRules::attributeMarkProblem(), con su mismo texto; '' si la marca puede ir en esa etiqueta.
	function attributeMarkProblem(mark, tag) {
		if (mark.on ? mark.on.indexOf(tag) !== -1 : tag.indexOf('pcs-') !== 0 && (rules().attributeMarks.notOn || []).indexOf(tag) === -1) {
			return ''
		}
		return mark.attribute + ' no puede ir en <' + tag + '>. ' + (mark.on ? 'Va en ' + mark.on.map(function (on) { return '<' + on + '>' }).join(' o ') : 'Va en un elemento con contenido propio') + '; donde no lo hay, usa <' + mark.mark + '>.'
	}

	//Los blancos que quita trim() en PHP: un espacio duro no es un blanco.
	function isBlank(value) {
		return /^[ \t\n\r\0\x0B]*$/.test(value)
	}

	//El elemento de la marca, con esos atributos y los hijos de from. En el espacio de nombres de from: también en un <svg>.
	function markFrom(from, name, attributes) {
		var mark = document.createElementNS(from.namespaceURI, name)
		Object.keys(attributes).forEach(function (attribute) {
			mark.setAttribute(attribute, attributes[attribute])
		})
		mark.pcsIsAttribute = true
		moveChildren(from, mark)
		return mark
	}

	//Lo mismo que Compiler::translateAttributeMarks(). Devuelve la marca que lo sustituye o, si solo lleva la que lo deja
	//(data-pcs-text), la que ahora envuelve su contenido; null si ninguna vale ahí.
	function translateElement(element) {
		var tag = element.localName.toLowerCase()
		var replacing = null
		var found = []
		attributeMarks().forEach(function (mark) {
			if (!element.hasAttribute(mark.attribute)) {
				return
			}
			var problem = attributeMarkProblem(mark, tag)
			if (problem || !mark.keep && replacing) {
				notice(problem || 'Un elemento no puede llevar ' + replacing.mark.attribute + ' y ' + mark.attribute + ' a la vez. Deja uno de los dos: cada uno pone su propio elemento.')
				return
			}
			var one = { mark: mark, attributes: {} }
			one.attributes[mark.value] = element.getAttribute(mark.attribute)
			Object.keys(mark.others).forEach(function (written) {
				if (element.hasAttribute(written) && !isBlank(element.getAttribute(written))) {
					one.attributes[mark.others[written]] = element.getAttribute(written)
				}
			})
			found.push(one)
			replacing = mark.keep ? replacing : one
		})
		var clash = ['data-pcs-list', 'data-pcs-record'].filter(function (name) { return element.hasAttribute(name) })[0]
		if (replacing && clash) {
			//Como el compilador: se queda en lista o ficha.
			notice('Un elemento no puede llevar ' + replacing.mark.attribute + ' y ' + clash + ' a la vez. Pon ' + (clash === 'data-pcs-list' ? 'la lista' : 'la ficha') + ' en un elemento de dentro o de fuera.')
			found.splice(found.indexOf(replacing), 1)
			element.removeAttribute(replacing.mark.attribute)
			replacing = null
		}
		var written = []
		var inner = null
		found.forEach(function (one) {
			written = written.concat([one.mark.attribute], Object.keys(one.mark.others))
			if (one.mark.keep) {
				inner = markFrom(element, one.mark.mark, one.attributes)
				element.appendChild(inner)
			}
		})
		if (!replacing) {
			written.forEach(function (name) {
				element.removeAttribute(name)
			})
			return inner
		}
		var own = Object.keys(replacing.mark.others).map(function (name) { return replacing.mark.others[name] })
		var skip = written.concat(((rules().attributeMarks.replaces || {})[tag] || []).filter(function (name) { return own.indexOf(name) === -1 }))
		var attributes = {}
		Array.prototype.forEach.call(element.attributes, function (attribute) {
			if (skip.indexOf(attribute.name) === -1) {
				attributes[attribute.name] = attribute.value
			}
		})
		Object.keys(replacing.attributes).forEach(function (name) {
			attributes[name] = replacing.attributes[name]
		})
		var mark = markFrom(element, replacing.mark.mark, attributes)
		element.replaceWith(mark)
		return mark
	}

	//Las marcas por atributo de root que el navegador ya leyó enteras, traducidas y en orden: una a medias perdería lo que
	//falta por leer. painting, para que un elemento propio que se conecta aquí no se pinte antes de tiempo.
	function translateMarks(root) {
		var selector = attributeMarks().map(function (mark) { return '[' + mark.attribute + ']' }).join(', ')
		if (!selector) {
			return []
		}
		var translated = []
		painting++
		try {
			Array.prototype.forEach.call(root.querySelectorAll(selector), function (element) {
				if (root === document && document.readyState === 'loading' && VOID.indexOf(element.localName) === -1 && element.contains(lastNode())) {
					return
				}
				var mark = translateElement(element)
				if (mark) {
					translated.push(mark)
				}
			})
		} finally {
			painting--
		}
		return translated
	}

	function renderPart(element, depth) {
		var name = element.getAttribute('name')
		var parts = window.PCS_PARTS || {}
		if (element.closest && element.closest('svg, math')) {
			problemBox(element, 'La parte «' + name + '» está dentro de <svg> o de <math>: una parte no puede ir ahí; sácala.')
			return
		}
		if (!Object.prototype.hasOwnProperty.call(parts, name)) {
			problemBox(element, 'Falta la parte «' + name + '» en el paquete: crea parts/' + name + '.html y abre CHECK.html.')
			return
		}
		var holder = document.createElement('template')
		holder.innerHTML = parts[name]
		var fragment = holder.content
		rebasePart(fragment)
		//Los <script> de una parte no corren al insertarse con innerHTML: se recrean para que corran como en el servidor.
		var scripts = fragment.querySelectorAll('script')
		for (var i = 0; i < scripts.length; i++) {
			var fresh = document.createElement('script')
			copyAttributes(scripts[i], fresh, [])
			fresh.text = scripts[i].text
			scripts[i].replaceWith(fresh)
		}
		//Con pcs.js async, defer o tarde, la parte llega después de marksInTemplates(document): sus <template>, aquí.
		marksInTemplates(fragment)
		translateMarks(fragment)
		//Se pinta antes de insertarla: sus propios <script> ya ven sus marcas resueltas.
		var waiting = renderSync(Array.prototype.slice.call(fragment.childNodes), depth + 1)
		element.replaceWith(fragment)
		checkPartFreshness(name, parts[name])
		return { waiting: waiting }
	}

	//La página abierta, como la nombra page=: el archivo sin .html, con su carpeta de pages/; la carpeta sola es index, como en
	//el servidor.
	function currentPage() {
		return openFile().replace(/\.html?$/i, '') || 'index'
	}

	//La primera meta con ese nombre, sin mayúsculas ni espacios alrededor: como Compiler::namedMetas() y check.js.
	function namedMeta(name) {
		return Array.prototype.filter.call(document.querySelectorAll('meta[name]'), function (one) {
			return one.getAttribute('name').trim().toLowerCase() === name
		})[0] || null
	}

	//La sección de la página abierta: la que nombra su <meta name="pcs-parent">; sin ella, la más cercana de sus carpetas que
	//exista como página; o ''. Como MarkContext::$parent.
	function currentSection() {
		var meta = namedMeta('pcs-parent')
		if (meta) {
			return (meta.getAttribute('content') || '').trim()
		}
		var parent = currentPage()
		while (parent.indexOf('/') !== -1) {
			parent = parent.slice(0, parent.lastIndexOf('/'))
			if ((window.PCS_PAGES || []).indexOf(parent) !== -1) {
				return parent
			}
		}
		return ''
	}

	function markCurrent(link, currentClass, value) {
		if (currentClass) {
			currentClass.split(/ +/).forEach(function (name) {
				link.classList.add(name)
			})
		}
		link.setAttribute('aria-current', value)
	}

	//Los enlaces con current-class a otras páginas ya pintados: la meta puede ir en el <body>, y leerse después que el menú.
	var otherLinks = []

	function markSectionLinks() {
		var section = currentSection()
		otherLinks.splice(0).forEach(function (other) {
			if (other.page === section) {
				markCurrent(other.link, other.currentClass, 'true')
			}
		})
	}

	function renderLink(element) {
		//En su espacio de nombres: un <a> de HTML dentro de un <svg> no se ve.
		var link = document.createElementNS(element.namespaceURI, 'a')
		var page = element.getAttribute('page')
		var anchor = element.getAttribute('anchor')
		copyAttributes(element, link, ['page', 'href', 'anchor', 'current-class'])
		link.setAttribute('href', siteUrl((page.indexOf('/') !== -1 ? 'pages/' : '') + page + '.html') + (anchor ? '#' + anchor : ''))
		var currentClass = element.getAttribute('current-class')
		if (page === currentPage()) {
			markCurrent(link, currentClass, 'page')
		} else if (currentClass && page === currentSection()) {
			markCurrent(link, currentClass, 'true')
		} else if (currentClass) {
			otherLinks.push({ link: link, page: page, currentClass: currentClass })
		}
		moveChildren(element, link)
		element.replaceWith(link)
		return { nodes: [link] }
	}

	//El <title> y la descripción del diseñador se respetan (el servidor también los usa); si faltan, unos de ejemplo.
	function renderMeta(element) {
		var page = pageName()
		if (!document.querySelector('head > title') || document.title.trim() === '') {
			document.title = 'Título de ejemplo · ' + page
		}
		var description = document.querySelector('meta[name="description"]')
		if (!description) {
			description = document.createElement('meta')
			description.setAttribute('name', 'description')
			description.setAttribute('content', 'Descripción de ejemplo de la página «' + page + '». En el sitio real la pone el sistema.')
			document.head.appendChild(description)
		}
		element.remove()
	}

	//La imagen de ejemplo de una imagen de marca: un dibujo con su nombre, para cualquier marca, sin archivos aparte.
	function brandPlaceholder(brand) {
		var svg =
			'<svg xmlns="http://www.w3.org/2000/svg" width="160" height="48" viewBox="0 0 160 48">' +
			'<rect width="160" height="48" rx="6" fill="#e8eef7" stroke="#7a8fb3" stroke-dasharray="4 3"/>' +
			'<text x="80" y="30" font-family="system-ui,sans-serif" font-size="16" text-anchor="middle" fill="#2c3e66"></text></svg>'
		var doc = new DOMParser().parseFromString(svg, 'image/svg+xml')
		doc.querySelector('text').textContent = brand
		return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(doc))
	}

	function renderImage(element) {
		var brand = element.getAttribute('brand')
		var image = document.createElement('img')
		//Solo lo que pinta el servidor: los atributos que rules.json declara para pcs-image, sin brand.
		var declared = rules() ? Object.keys(rules().marks['pcs-image'].attributes || {}) : ['alt', 'class']
		declared.forEach(function (name) {
			if (name !== 'brand' && name !== 'src' && element.hasAttribute(name)) {
				image.setAttribute(name, element.getAttribute(name))
			}
		})
		if (!image.hasAttribute('alt')) {
			image.setAttribute('alt', brand)
		}
		image.setAttribute('src', brandPlaceholder(brand))
		element.replaceWith(image)
	}

	function renderText(element) {
		element.replaceWith(document.createTextNode(element.textContent))
	}

	//?pcs-vacio=<recurso>[,<recurso>] en la dirección pinta esas listas sin filas; sin valor, todas.
	function emptyRequested(resource, search) {
		var pairs = String(search || '').replace(/^\?/, '').split('&')
		for (var i = 0; i < pairs.length; i++) {
			var equals = pairs[i].indexOf('=')
			if ((equals === -1 ? pairs[i] : pairs[i].slice(0, equals)) !== 'pcs-vacio') {
				continue
			}
			var value = equals === -1 ? '' : pairs[i].slice(equals + 1).replace(/\+/g, ' ')
			try {
				value = decodeURIComponent(value)
			} catch (error) { }
			if (value.trim() === '') {
				return true
			}
			var names = value.split(',')
			for (var j = 0; j < names.length; j++) {
				if (names[j].trim() === resource) {
					return true
				}
			}
		}
		return false
	}

	function exampleItems(resource, count) {
		var data = (window.PCS_DATA || {})[resource]
		if (!data) {
			return null
		}
		var fields = data.fields || {}
		//items: [] declarado es el estado vacío, como ?pcs-vacio: cero filas, no una fabricada con los example.
		if ((Array.isArray(data.items) && data.items.length === 0) || emptyRequested(resource, window.location ? window.location.search : '')) {
			return {
				fields: fields,
				items: [],
			}
		}
		var items = Array.isArray(data.items) ? data.items : null
		if (!items) {
			var example = {}
			for (var field in fields) {
				example[field] = fields[field] && 'example' in fields[field] ? fields[field].example : ''
			}
			items = [example]
		}
		//Siempre count elementos (el servidor pide count filas): si hay menos ejemplos, se repiten en orden.
		var repeated = []
		for (var i = 0; i < count; i++) {
			repeated.push(items[i % items.length])
		}
		return {
			fields: fields,
			items: repeated,
		}
	}

	function valueOf(item, fields, field) {
		if (item && Object.prototype.hasOwnProperty.call(item, field) && item[field] !== null && item[field] !== undefined) {
			return String(item[field])
		}
		if (fields[field] && 'example' in fields[field]) {
			return String(fields[field].example)
		}
		return ''
	}

	//Los blancos y el nombre del campo, los del servidor (MarkRegistry, rules.json): sin NBSP.
	var PLACEHOLDER = /\{\{[\t\n\v\f\r ]*([a-zA-Z][a-zA-Z0-9_]*)[\t\n\v\f\r ]*\}\}/g

	//Los atributos de URL y la lista blanca de safeUrl() son los del servidor (MarkRegistry::safeUrl): misma salida.
	var URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'poster', 'srcset', 'xlink:href', 'data-src', 'data-srcset']

	function safeUrl(value) {
		var clean = String(value).replace(/^[\x00-\x20]+/, '').replace(/[\t\r\n]/g, '')
		if (/^(https?:\/\/|mailto:|tel:|\/|\.\/|\.\.\/|#|\?)/i.test(clean)) {
			return clean
		}
		var colon = clean.indexOf(':')
		var slash = clean.indexOf('/')
		return colon === -1 || (slash !== -1 && slash < colon) ? clean : ''
	}

	//Compiler::urlStartIsFixed(): el esquema de una dirección con {{campo}} no lo elige un dato.
	function urlStartIsFixed(value) {
		var clean = String(value).replace(/^[\x00-\x20]+/, '').replace(/[\t\r\n]/g, '')
		var field = /\{\{[\t\n\v\f\r ]*@?[a-zA-Z][a-zA-Z0-9_]*[\t\n\v\f\r ]*\}\}/
		var first = field.exec(clean)
		if (!first) {
			return true
		}
		if (/^(https?|mailto|tel):/i.test(clean.slice(0, first.index))) {
			return true
		}
		var delimiter = clean.replace(new RegExp(field.source, 'g'), '').match(/[:\/?#]/)
		return !delimiter || delimiter[0] !== ':'
	}

	//Compiler::LOADING_ELEMENTS, EMBED_ELEMENTS, EMBED_FIELD_ATTRIBUTES y RAW_CONTEXT_ELEMENTS, los mismos en pcs.js y check.js.
	var LOADING_ELEMENTS = ['script', 'link', 'base', 'meta', 'object', 'frame']
	var EMBED_ELEMENTS = ['iframe', 'embed']
	var EMBED_FIELD_ATTRIBUTES = ['title', 'width', 'height', 'class', 'id']
	var RAW_CONTEXT_ELEMENTS = ['noscript', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext']

	//Compiler::originIsFixed(): https?://<host entero escrito> y «/», «?» o «#»; «/» y texto fijo que no es «/» ni «\»; «./» o «../».
	function originIsFixed(value) {
		var clean = String(value).replace(/^[\x00-\x20]+/, '').replace(/[\t\r\n]/g, '')
		return /^(?:https?:\/\/(?:(?!\{\{)[^\/?#\\])+[\/?#]|\/(?![\/\\]|\{\{)|\.\.?\/)/i.test(clean)
	}

	//Compiler::loadingFieldProblem(): '' si vale; si no, 'carga', 'origen' o 'atributo'.
	function loadingFieldProblem(tag, name, value) {
		if (String(value).indexOf('{{') === -1) {
			return ''
		}
		if (LOADING_ELEMENTS.indexOf(tag) !== -1) {
			return 'carga'
		}
		if (EMBED_ELEMENTS.indexOf(tag) === -1 || EMBED_FIELD_ATTRIBUTES.indexOf(name) !== -1 || name.indexOf('aria-') === 0) {
			return ''
		}
		if (name === 'src') {
			return originIsFixed(value) ? '' : 'origen'
		}
		return 'atributo'
	}

	function fill(text, item, fields, resource, asUrl) {
		return text.replace(PLACEHOLDER, function (all, field) {
			if (!Object.prototype.hasOwnProperty.call(fields, field)) {
				notice('El campo {{' + field + '}} no existe en el recurso «' + resource + '»: abre CHECK.html.')
			}
			var value = valueOf(item, fields, field)
			var type = fields[field] && fields[field].type
			return asUrl || type === 'url' || type === 'image' ? safeUrl(value) : value
		})
	}

	//Un {{campo}} en on*, style, <script> o <style> no se sustituye: ahí el escapado no protege, y el servidor tampoco.
	//Lo mismo que Compiler::isUnsafeFieldAttribute(): el href de MathML, <meta http-equiv=refresh> y las animaciones SVG.
	var ANIMATION_ELEMENTS = ['set', 'animate', 'animatetransform', 'animatemotion']
	var ANIMATION_VALUE_ATTRIBUTES = ['to', 'from', 'values', 'by']

	function unsafeElsewhere(element, name) {
		var tag = element.localName.toLowerCase()
		if (tag === 'annotation-xml') {
			return true
		}
		if (name === 'content' && tag === 'meta' && (element.getAttribute('http-equiv') || '').trim().toLowerCase() === 'refresh') {
			return true
		}
		if (ANIMATION_VALUE_ATTRIBUTES.indexOf(name) !== -1 && ANIMATION_ELEMENTS.indexOf(tag) !== -1) {
			return true
		}
		return (name === 'href' || name === 'xlink:href') && !!element.closest('math')
	}

	//Dónde está el dato que no se admite («nombre», «dirección:<atributo>» u otro); baja a las <template>, como el servidor.
	function unsafePlaceholder(content) {
		var elements = content.querySelectorAll('*')
		for (var i = 0; i < elements.length; i++) {
			var element = elements[i]
			if (/\{\{|\}\}/.test(element.localName)) {
				return 'nombre'
			}
			if ((element.localName === 'script' || element.localName === 'style') && element.textContent.indexOf('{{') !== -1) {
				return '<' + element.localName + '>'
			}
			var tag = element.localName.toLowerCase()
			if (tag === 'noscript') {
				return 'noscript'
			}
			if (RAW_CONTEXT_ELEMENTS.indexOf(tag) !== -1 && contextField(element)) {
				return 'contexto:' + tag
			}
			for (var k = 0; k < element.attributes.length; k++) {
				var name = element.attributes[k].name.toLowerCase()
				if (/\{\{|\}\}/.test(name)) {
					return 'nombre'
				}
				var dangerous = name.indexOf('on') === 0 || name === 'style' || name === 'srcdoc' || (name === 'data' && element.localName === 'object') || unsafeElsewhere(element, name)
				if (dangerous && element.attributes[k].value.indexOf('{{') !== -1) {
					return name
				}
				if (URL_ATTRIBUTES.indexOf(name) !== -1 && name !== 'srcset' && name !== 'data-srcset' && !urlStartIsFixed(element.attributes[k].value)) {
					return 'dirección:' + name
				}
				var loading = loadingFieldProblem(tag, name, element.attributes[k].value)
				if (loading) {
					return loading + ':' + tag + ':' + name
				}
			}
			if (element.localName === 'template' && element.content) {
				var inner = unsafePlaceholder(element.content)
				if (inner) {
					return inner
				}
			}
		}
		return commentField(content) ? 'comentario' : ''
	}

	//Si dentro de element (su texto o un atributo de lo de dentro) hay un {{campo}}: con scripting, el navegador lo lee crudo.
	function contextField(element) {
		if (element.textContent.indexOf('{{') !== -1) {
			return true
		}
		var inside = element.querySelectorAll('*')
		for (var i = 0; i < inside.length; i++) {
			for (var k = 0; k < inside[i].attributes.length; k++) {
				if (inside[i].attributes[k].value.indexOf('{{') !== -1) {
					return true
				}
			}
		}
		return false
	}

	//Si un comentario de node (sin entrar en sus <template>, que mira unsafePlaceholder) lleva un {{campo}}.
	function commentField(node) {
		for (var i = 0; i < node.childNodes.length; i++) {
			var child = node.childNodes[i]
			if ((child.nodeType === 8 && child.data.indexOf('{{') !== -1) || (child.nodeType === 1 && child.localName !== 'template' && commentField(child))) {
				return true
			}
		}
		return false
	}

	//El texto del recuadro según lo que devolvió unsafePlaceholder(); el mismo sentido que los errores del servidor. En una
	//ficha (record), «La lista «R»» pasa a «La ficha «R»» y el resto queda igual.
	function unsafeMessage(resource, unsafe, record) {
		var owner = (record ? 'La ficha «' : 'La lista «') + resource + '»'
		if (unsafe === 'nombre') {
			return owner + ' pone un dato en el nombre de una etiqueta o de un atributo: un dato no puede ir ahí; ponlo en el valor, atributo="{{campo}}".'
		}
		if (unsafe.indexOf('dirección:') === 0) {
			return owner + ' deja que un dato pueda decidir el esquema de la dirección en ' + unsafe.slice(10) + ': pon el campo solo (href="{{campo}}"), detrás de un comienzo fijo (./, /, #, ?, https://…) o delante de un texto sin dos puntos ({{campo}}.html).'
		}
		var part = unsafe.split(':')
		if (part[0] === 'carga') {
			return owner + ' pone un dato en <' + part[1] + '>: lo que carga o redirige la página lo escribe el diseñador; sácalo del molde.'
		}
		if (part[0] === 'origen') {
			return owner + ' deja que un dato decida de dónde se carga <' + part[1] + '>: escribe el dominio (https://www.youtube.com/embed/{{id}}) o una ruta del sitio.'
		}
		if (part[0] === 'atributo') {
			return owner + ' pone un dato en ' + part[2] + ' de <' + part[1] + '>: ahí solo va en src (con el dominio escrito), title, width, height, class, id o aria-*.'
		}
		if (part[0] === 'contexto') {
			return owner + ' pone un dato dentro de <' + part[1] + '>: ahí el navegador lo lee distinto que la importación; sácalo de ahí.'
		}
		if (unsafe === 'noscript') {
			return owner + ' lleva un <noscript> en su molde: el navegador lo lee distinto que la importación; sácalo.'
		}
		if (unsafe === 'comentario') {
			return owner + ' pone un dato en un comentario: sácalo del comentario.'
		}
		return owner + ' pone un dato en ' + unsafe + ': un dato no puede ir dentro de un evento, un estilo o un script; ponlo en el texto o en un atributo normal.'
	}

	//Sustituye {{campo}} SIEMPRE como texto: nodeValue y setAttribute, nunca innerHTML. Un dato con <script> sale escrito.
	function fillNode(root, item, fields, resource) {
		var walker = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT)
		var node = walker.currentNode
		while (node) {
			if (node.nodeType === 3) {
				if (node.nodeValue.indexOf('{{') !== -1) {
					node.textContent = fill(node.nodeValue, item, fields, resource)
				}
			} else if (node.nodeType === 1) {
				for (var i = 0; i < node.attributes.length; i++) {
					var attribute = node.attributes[i]
					if (attribute.value.indexOf('{{') === -1) {
						continue
					}
					var value = fill(attribute.value, item, fields, resource, URL_ATTRIBUTES.indexOf(attribute.name.toLowerCase()) !== -1)
					node.setAttribute(attribute.name, value)
				}
			}
			node = walker.nextNode()
		}
	}

	//Una marca dentro de una <template> (el molde de una lista o cualquier otra) no se pinta, como en el servidor y en
	//CHECK: se queda su recuadro rojo. Baja también a las <template> de dentro, que querySelectorAll no ve.
	function markInTemplate(content) {
		//Una <template> dentro de <svg> o <math> no es de HTML y no tiene content: su lista ya da su recuadro.
		if (!content) {
			return
		}
		var inner = content.querySelectorAll('*')
		for (var i = 0; i < inner.length; i++) {
			if (!content.contains(inner[i])) {
				continue
			}
			if (inner[i].localName === 'template') {
				markInTemplate(inner[i].content)
			} else if (inner[i].localName.indexOf('pcs-') === 0) {
				problemBox(inner[i], 'Dentro de una <template> no van marcas: <' + inner[i].localName + '> no se resolvería en el sitio real.')
			} else {
				attributeMarks().some(function (mark) {
					var isHere = inner[i].hasAttribute(mark.attribute)
					if (isHere) {
						problemBox(inner[i], 'Dentro de una <template> no van marcas: ' + mark.attribute + ' no se resolvería en el sitio real.')
					}
					return isHere
				})
			}
		}
	}

	function marksInTemplates(root) {
		var templates = root.querySelectorAll('template')
		for (var i = 0; i < templates.length; i++) {
			markInTemplate(templates[i].content)
		}
	}

	function renderList(element, depth) {
		var resource = element.getAttribute('resource')
		var template = null
		for (var i = 0; i < element.children.length; i++) {
			if (element.children[i].localName === 'template') {
				template = element.children[i]
				break
			}
		}
		if (!template) {
			problemBox(element, 'La lista «' + resource + '» no tiene <template> dentro: es el molde que se repite.')
			return
		}
		if ((element.namespaceURI && element.namespaceURI !== 'http://www.w3.org/1999/xhtml') || element.closest('svg, math')) {
			problemBox(element, 'La lista «' + resource + '» está dentro de <svg> o de <math>: una lista no puede ir ahí; sácala.')
			return
		}
		var unsafe = unsafePlaceholder(template.content)
		if (unsafe) {
			problemBox(element, unsafeMessage(resource, unsafe))
			return
		}
		var all = rules()
		var count = parseInt(element.getAttribute('count') || '0', 10) || (all ? all.marks['pcs-list'].attributes.count.default : 0)
		var data = exampleItems(resource, count)
		if (!data) {
			problemBox(element, 'No hay datos de ejemplo para «' + resource + '»: falta data/' + resource + '.js.')
			return
		}
		var rows = needsText(resource) ? [] : withRecordUrls(resource, data.items)
		var fragment = document.createDocumentFragment()
		for (var k = 0; k < rows.length; k++) {
			var copy = document.importNode(template.content, true)
			markInTemplate(copy)
			fillNode(copy, rows[k], data.fields, resource)
			fragment.appendChild(copy)
		}
		var nodes = Array.prototype.slice.call(fragment.childNodes)
		element.replaceWith(fragment)
		return { nodes: nodes, depth: depth + 1 }
	}

	//──── Listas por atributo (data-pcs-list): el contenedor del diseñador se queda; las filas van antes de su molde ────

	//Las filas de ejemplo de una lista y de su «Cargar más»: los ejemplos repetidos hasta PREVIEW_LIST_ROWS, para que haya
	//páginas que añadir; con búsqueda, sin repetir, las que tienen el texto en su campo (sin tildes ni mayúsculas).
	var PREVIEW_LIST_ROWS = 20

	//Si el recurso no da filas sin un texto (search.required de su data/): ResourceContract::requiresText().
	function needsText(resource) {
		var search = ((window.PCS_DATA || {})[resource] || {}).search
		return !!search && search.required === true
	}

	//Las palabras de una búsqueda: SiteSearchIndex::words(), con los blancos de \s en PCRE.
	function searchWords(text) {
		return normalized(text).split(/[\t-\r \x85\xa0\u1680\u180e\u2000-\u200a\u2028\u2029\u202f\u205f\u3000]+/).filter(function (word, index, all) {
			return word !== '' && all.indexOf(word) === index
		}).slice(0, 8)
	}

	//Si una fila casa con el texto: con search.fields en su data/, si todas las palabras están en esos campos; sin él, como siempre,
	//el texto entero en searchField().
	function searchTest(search, fields, query) {
		if (search && Array.isArray(search.fields)) {
			var words = searchWords(query)
			return function (item) {
				var text = normalized(search.fields.map(function (field) { return valueOf(item, fields, field) }).join('\n'))
				return words.length > 0 && words.every(function (word) { return text.indexOf(word) !== -1 })
			}
		}
		var wanted = normalized(query)
		var field = searchField(fields)
		return function (item) {
			return field === null || normalized(valueOf(item, fields, field)).indexOf(wanted) !== -1
		}
	}

	//El campo en el que busca la vista previa sin search.fields: title, como el paginador de publications en el servidor; si el recurso no
	//lo tiene, su primer campo de texto; sin ninguno, null (no filtra). El de un recurso del proyecto lo decide su paginador.
	function searchField(fields) {
		var names = Object.keys(fields || {})
		if (names.indexOf('title') !== -1) {
			return 'title'
		}
		for (var i = 0; i < names.length; i++) {
			var spec = fields[names[i]]
			if (!spec || !spec.type || spec.type === 'text') {
				return names[i]
			}
		}
		return null
	}

	//Sin mayúsculas, tildes ni caracteres invisibles, como SiteSearchIndex::fold().
	function normalized(text) {
		return String(text || '').replace(/[\u00ad\u200b-\u200d\u2060\ufeff]/g, '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
	}

	//La página de la ficha de un recurso (PCS_RECORDS de parts.js), o ''.
	function recordPageOf(resource) {
		var records = window.PCS_RECORDS && typeof window.PCS_RECORDS === 'object' ? window.PCS_RECORDS : {}
		var page = Object.prototype.hasOwnProperty.call(records, resource) ? String(records[resource]) : ''
		return /^[a-z0-9]+(-[a-z0-9]+)*$/.test(page) ? page : ''
	}

	//Con ficha, el {{url}} de cada fila lleva a <página>.html?pcs-item=<i>, con i su índice en data/<recurso>.js: las filas
	//repetidas son los mismos objetos, así que el índice sobrevive al «Cargar más» y a la búsqueda de pcs-lists.js.
	function withRecordUrls(resource, rows) {
		var page = recordPageOf(resource)
		var data = (window.PCS_DATA || {})[resource]
		var isNested = !!(window.PCSPreview && window.PCSPreview.toSite)
		if (!data || !page && !isNested) {
			return rows
		}
		var items = Array.isArray(data.items) ? data.items : []
		var fields = data.fields || {}
		return rows.map(function (row) {
			var copy = {}
			for (var key in row) {
				if (Object.prototype.hasOwnProperty.call(row, key)) {
					copy[key] = row[key]
				}
			}
			if (page) {
				copy.url = (isNested ? window.PCSPreview.toSite : '') + page + '.html?pcs-item=' + Math.max(0, items.indexOf(row))
			}
			//Las direcciones y las imágenes de los datos se escriben como desde site/: a una anidada le falta lo de delante.
			Object.keys(isNested ? fields : {}).forEach(function (name) {
				if (!(page && name === 'url') && fields[name] && (fields[name].type === 'url' || fields[name].type === 'image')) {
					copy[name] = siteRelative(valueOf(row, fields, name))
				}
			})
			return copy
		})
	}

	//El registro que se ve en la ficha abierta, si esta página es la ficha de ese recurso; si no, null.
	function openRecord(resource) {
		var meta = namedMeta('pcs-record')
		var data = (window.PCS_DATA || {})[resource]
		if (!meta || (meta.getAttribute('content') || '').trim() !== resource || !data || !Array.isArray(data.items) || data.items.length === 0) {
			return null
		}
		return data.items[recordIndex(window.location ? window.location.search : '', data.items.length)]
	}

	//Los filtros que el recurso declara y traen valor, como funciones que dicen si una fila vale. Lo no declarado no filtra.
	function activeFilters(data, filters) {
		var declared = data.filters && typeof data.filters === 'object' ? data.filters : {}
		var tests = []
		Object.keys(filters || {}).forEach(function (name) {
			var value = String(filters[name]).trim()
			if (value === '' || !Object.prototype.hasOwnProperty.call(declared, name)) {
				return
			}
			var filter = declared[name]
			tests.push(function (item) {
				var own = valueOf(item, data.fields || {}, filter.field)
				return filter.match === 'contains' ? normalized(own).indexOf(normalized(value)) !== -1 : own.trim() === value
			})
		})
		return tests
	}

	function listRows(resource, offset, limit, query, excludeCurrent, filters) {
		var data = (window.PCS_DATA || {})[resource]
		if (!data) {
			return { items: [], isFinal: true, fields: {} }
		}
		//?pcs-vacio enseña el estado vacío también aquí.
		var searching = String(query || '').trim() !== ''
		if (needsText(resource) && !searching && !emptyRequested(resource, window.location ? window.location.search : '')) {
			return { items: [], isFinal: true, initial: true, next: offset, fields: data.fields || {} }
		}
		var tests = activeFilters(data, filters)
		var narrowed = searching || tests.length > 0
		var own = Array.isArray(data.items) ? data.items.length : 1
		var open = excludeCurrent ? openRecord(resource) : null
		//Con búsqueda o filtros, sin repetir: el servidor no devuelve dos veces la misma fila.
		var total = narrowed ? own : Math.max(PREVIEW_LIST_ROWS, open ? own - 1 : own)
		//Sin la abierta tiene que haber las mismas filas: con dos ejemplos o más, el doble alcanza y lo que sobra se corta.
		var source = exampleItems(resource, open && !narrowed ? total * 2 : total)
		if (searching) {
			tests.push(searchTest(data.search, source.fields, query))
		}
		var matching = source.items.filter(function (item) {
			return tests.every(function (test) { return test(item) })
		})
		var isOther = function (item) {
			return !open || item !== open
		}
		var kept = 0
		matching = matching.filter(function (item) {
			return kept < total && (!isOther(item) || ++kept > 0)
		})
		//Como el servidor: la abierta se salta al recorrer, y next la cuenta.
		var items = []
		var next = offset
		for (; next < matching.length && items.length < limit; next++) {
			if (isOther(matching[next])) {
				items.push(matching[next])
			}
		}
		return { items: withRecordUrls(resource, items), isFinal: !matching.slice(next).some(isOther), next: next, fields: source.fields }
	}

	//La <template> de una lista: su molde (sin state), la del vacío ('empty') o la de antes de buscar ('initial').
	function childTemplate(container, state) {
		var lists = rules() ? rules().lists : {}
		var names = { empty: lists.empty || 'data-pcs-empty', initial: lists.initial || 'data-pcs-initial' }
		for (var i = 0; i < container.children.length; i++) {
			var child = container.children[i]
			var own = child.localName !== 'template' ? null : child.hasAttribute(names.empty) ? 'empty' : child.hasAttribute(names.initial) ? 'initial' : ''
			if (own === (state || '')) {
				return child
			}
		}
		return null
	}

	function listNumber(container, name, fallback) {
		var value = container.getAttribute(name)
		return value !== null && /^\d+$/.test(value) ? Number(value) : fallback
	}

	//Una fila del molde: el mismo relleno que una <pcs-list>, cada elemento de primer nivel con data-pcs-item.
	function listRow(template, item, fields, resource) {
		var row = document.importNode(template.content, true)
		markInTemplate(row)
		fillNode(row, item, fields, resource)
		var marker = rules() ? rules().lists.item : 'data-pcs-item'
		Array.prototype.forEach.call(row.children, function (child) {
			child.setAttribute(marker, '')
		})
		return row
	}

	//Lo que pide la dirección de la página a una lista con data-pcs-url, como SiteLists::criteria(): q y los filtros del recurso;
	//null si no se puede paginar. De un parámetro repetido vale el último, como en el servidor.
	function addressCriteria(resource) {
		var data = (window.PCS_DATA || {})[resource]
		if (!data || data.paginated !== true) {
			return null
		}
		var search = new URLSearchParams(window.location ? window.location.search : '')
		var read = function (name) {
			var value = search.getAll(name).pop() || ''
			return Array.from(value.replace(/[\x00-\x1F\x7F]/g, '').trim()).slice(0, 100).join('')
		}
		var criteria = { params: ['q'], query: read('q'), filters: {} }
		Object.keys(data.filters && typeof data.filters === 'object' ? data.filters : {}).forEach(function (name) {
			criteria.params.push(name)
			if (read(name) !== '') {
				criteria.filters[name] = read(name)
			}
		})
		return criteria
	}

	var paintedLists = typeof WeakSet === 'function' ? new WeakSet() : null

	function paintList(container) {
		if (!paintedLists || paintedLists.has(container)) {
			return
		}
		paintedLists.add(container)
		var all = rules()
		var resource = container.getAttribute('data-pcs-list') || ''
		var template = childTemplate(container)
		var place = function (text) {
			var box = document.createElement('span')
			container.insertBefore(box, container.firstChild)
			problemBox(box, text)
		}
		if (!template) {
			place('La lista «' + resource + '» no tiene <template> dentro: es el molde que se repite.')
			return
		}
		var unsafe = unsafePlaceholder(template.content)
		if (unsafe) {
			place('La lista «' + resource + '» pone un dato en ' + unsafe + ': un dato no puede ir dentro de un evento, un estilo o un script; ponlo en el texto o en un atributo normal.')
			return
		}
		if (!(window.PCS_DATA || {})[resource]) {
			place('No hay datos de ejemplo para «' + resource + '»: falta data/' + resource + '.js.')
			return
		}
		var max = all ? all.lists.maxLimit : 50
		var count = Math.min(max, Math.max(1, listNumber(container, 'data-pcs-count', all ? all.marks['pcs-list'].attributes.count.default : 10)))
		var skip = Math.min(max, listNumber(container, 'data-pcs-skip', 0))
		var address = container.hasAttribute('data-pcs-url') ? addressCriteria(resource) : null
		var query = address ? address.query : ''
		var filters = address ? address.filters : {}
		if (address) {
			template.setAttribute('data-pcs-params', address.params.join(' '))
		}
		//Como MarkRegistry::renderAttributeList(): el salto cuenta sin la abierta, y con texto o filtros no se salta.
		if (query || Object.keys(filters).length > 0) {
			skip = 0
		}
		var page = listRows(resource, 0, skip + count, query, container.hasAttribute('data-pcs-exclude-current'), filters)
		var shown = page.items.slice(skip)
		var nodes = []
		shown.forEach(function (row) {
			var fragment = listRow(template, row, page.fields, resource)
			nodes = nodes.concat(Array.prototype.slice.call(fragment.childNodes))
			container.insertBefore(fragment, template)
		})
		var state = shown.length === 0 ? childTemplate(container, page.initial ? 'initial' : 'empty') : null
		if (state) {
			var copy = document.importNode(state.content, true)
			Array.prototype.forEach.call(copy.children, function (child) {
				child.setAttribute(all ? all.lists.item : 'data-pcs-item', '')
			})
			container.insertBefore(copy, template)
		}
		template.setAttribute('data-pcs-next', String(page.next))
		template.setAttribute('data-pcs-final', page.isFinal ? '1' : '0')
		renderSync(nodes, 1)
	}

	//Si «Cargar más» nace oculto: no, si es un enlace con destino o si el diseño ya lo ocultó. Como Compiler::isHiddenMore().
	function hidesMore(control) {
		if (control.hasAttribute('hidden') || control.localName === 'pcs-link' || control.hasAttribute('data-pcs-link')) {
			return false
		}
		return control.localName !== 'a' || /^(?:$|#|javascript:)/i.test((control.getAttribute('href') || '').replace(/[\x00-\x20]+/g, ''))
	}

	//Las listas ya leídas enteras (la última etiqueta leída no está dentro), o todas cuando la página terminó de leerse.
	function paintLists() {
		//Como los sirve el sitio: «Cargar más» nace oculto y lo enseña pcs-lists.js si hay más.
		if (!window.PCS_LISTS_LOADED) {
			Array.prototype.filter.call(document.querySelectorAll('[data-pcs-more]'), hidesMore).forEach(function (control) {
				control.setAttribute('hidden', '')
				control.setAttribute('data-pcs-hidden', '')
				control.setAttribute('style', (control.getAttribute('style') || '') + ';display:none!important')
			})
		}
		var containers = document.querySelectorAll('[data-pcs-list]')
		for (var i = 0; i < containers.length; i++) {
			if (document.readyState !== 'loading' || !containers[i].contains(lastNode())) {
				paintList(containers[i])
			}
		}
	}

	var paintedOptions = typeof WeakSet === 'function' ? new WeakSet() : null

	//Las opciones de cada <select data-pcs-options>, detrás de las del diseñador. Si su lista va después, espera a que se lea.
	function paintOptions() {
		var selects = document.querySelectorAll('select[data-pcs-options][data-pcs-filter]')
		for (var i = 0; i < selects.length; i++) {
			var select = selects[i]
			var list = document.getElementById((select.getAttribute('data-pcs-filter') || '').trim())
			var data = list ? (window.PCS_DATA || {})[list.getAttribute('data-pcs-list') || ''] : null
			var name = (select.getAttribute('name') || '').trim()
			if (!paintedOptions || paintedOptions.has(select) || !data || !data.filters || !Object.prototype.hasOwnProperty.call(data.filters, name) || (document.readyState === 'loading' && select.contains(lastNode()))) {
				continue
			}
			paintedOptions.add(select)
				; (Array.isArray(data.filters[name].options) ? data.filters[name].options : []).forEach(function (one) {
					var option = document.createElement('option')
					option.value = String(one.value)
					option.textContent = String(one.label)
					select.appendChild(option)
				})
		}
	}

	//──── La ficha (data-pcs-record): la página con <meta name="pcs-record"> pinta un registro de ejemplo ────

	//?pcs-item=<n> elige el registro de data/<recurso>.js; 0 si falta o no vale.
	function recordIndex(search, length) {
		var pairs = String(search || '').replace(/^\?/, '').split('&')
		for (var i = 0; i < pairs.length; i++) {
			var equals = pairs[i].indexOf('=')
			if (equals !== -1 && pairs[i].slice(0, equals) === 'pcs-item') {
				var value = pairs[i].slice(equals + 1)
				return /^\d+$/.test(value) && Number(value) < length ? Number(value) : 0
			}
		}
		return 0
	}

	//Un campo html, por DOMParser (inerte), sin lo que carga o redirige, sin on*, srcdoc, data-pcs-*, marcas, <template> ni
	//animaciones de SVG y sin las URL que safeUrl() rechaza; un <iframe>, solo con un src que safeUrl() admite.
	var HTML_REMOVED_ELEMENTS = ['script', 'object', 'embed', 'base', 'meta', 'link']
	var HTML_REMOVED_NAMES = ['template', 'set', 'animate', 'animatemotion', 'animatetransform']

	function cleanHtml(text) {
		var parsed = new DOMParser().parseFromString('<body>' + String(text), 'text/html')
		var removed = parsed.querySelectorAll(HTML_REMOVED_ELEMENTS.join(', '))
		for (var i = 0; i < removed.length; i++) {
			removed[i].remove()
		}
		var frames = parsed.querySelectorAll('iframe')
		for (var f = 0; f < frames.length; f++) {
			var source = frames[f].getAttribute('src')
			if (source === null || source.trim() === '' || safeUrl(source) === '') {
				frames[f].remove()
			}
		}
		var all = parsed.body.querySelectorAll('*')
		for (var a = 0; a < all.length; a++) {
			var tag = all[a].localName.toLowerCase()
			if (HTML_REMOVED_NAMES.indexOf(tag) !== -1 || tag.indexOf('pcs-') === 0) {
				all[a].remove()
			}
		}
		var elements = parsed.body.querySelectorAll('*')
		for (var k = 0; k < elements.length; k++) {
			var names = Array.prototype.map.call(elements[k].attributes, function (attribute) {
				return attribute.name
			})
			for (var n = 0; n < names.length; n++) {
				var name = names[n].toLowerCase()
				if (name.indexOf('on') === 0 || name === 'srcdoc' || name.indexOf('data-pcs') === 0 || (URL_ATTRIBUTES.indexOf(name) !== -1 && safeUrl(elements[k].getAttribute(names[n])) === '')) {
					elements[k].removeAttribute(names[n])
				}
			}
		}
		var fragment = document.createDocumentFragment()
		Array.prototype.slice.call(parsed.body.childNodes).forEach(function (child) {
			fragment.appendChild(document.importNode(child, true))
		})
		return fragment
	}

	//Los {{campo}} html únicos en un elemento o en la <template> entera (S6): se vacían antes de fillNode(), que no los
	//sustituya, y se llenan después con su HTML limpio. Cualquier otro sale como texto, como en el servidor.
	function fillRecord(root, item, fields, resource) {
		var targets = []
		var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT)
		for (var node = walker.nextNode(); node; node = walker.nextNode()) {
			var match = /^[\t\n\v\f\r ]*\{\{[\t\n\v\f\r ]*([a-zA-Z][a-zA-Z0-9_]*)[\t\n\v\f\r ]*\}\}[\t\n\v\f\r ]*$/.exec(node.nodeValue)
			var parent = node.parentNode
			if (match && fields[match[1]] && fields[match[1]].type === 'html' && parent && (parent.nodeType === 1 || parent === root) && parent.childNodes.length === 1) {
				targets.push({ node: node, field: match[1] })
				node.nodeValue = ''
			}
		}
		fillNode(root, item, fields, resource)
		targets.forEach(function (target) {
			target.node.replaceWith(cleanHtml(valueOf(item, fields, target.field)))
		})
	}

	var paintedRecords = typeof WeakSet === 'function' ? new WeakSet() : null

	function paintRecord(container) {
		if (!paintedRecords || paintedRecords.has(container)) {
			return
		}
		paintedRecords.add(container)
		var resource = container.getAttribute('data-pcs-record') || ''
		var meta = namedMeta('pcs-record')
		var place = function (text) {
			var box = document.createElement('span')
			container.insertBefore(box, container.firstChild)
			problemBox(box, text)
		}
		if (!meta || (meta.getAttribute('content') || '').trim() !== resource) {
			place('data-pcs-record="' + resource + '" solo puede ir en la página que es la ficha de «' + resource + '».')
			return
		}
		var template = childTemplate(container)
		if (!template) {
			place('El elemento data-pcs-record="' + resource + '" no tiene una <template> dentro: es el molde con el que se pinta la ficha. Pon dentro una <template> con los {{campos}}.')
			return
		}
		var unsafe = unsafePlaceholder(template.content)
		if (unsafe) {
			place(unsafeMessage(resource, unsafe, true))
			return
		}
		var data = (window.PCS_DATA || {})[resource]
		if (!data) {
			place('No hay datos de ejemplo para «' + resource + '»: falta data/' + resource + '.js.')
			return
		}
		var items = Array.isArray(data.items) ? data.items : []
		var item = items.length ? items[recordIndex(window.location ? window.location.search : '', items.length)] : {}
		var record = document.importNode(template.content, true)
		markInTemplate(record)
		fillRecord(record, item, data.fields || {}, resource)
		var nodes = Array.prototype.slice.call(record.childNodes)
		template.replaceWith(record)
		renderSync(nodes, 1)
	}

	function paintRecords() {
		var containers = document.querySelectorAll('[data-pcs-record]')
		for (var i = 0; i < containers.length; i++) {
			if (document.readyState !== 'loading' || !containers[i].contains(lastNode())) {
				paintRecord(containers[i])
			}
		}
	}

	//──── El envío simulado de <pcs-form>: valida y avisa como el sitio servido, sin ninguna petición ────

	//Copia de la hoja que el sitio carga con la acción contact (UnitTest-PublicSiteFormPreview vigila que no se separen).
	var NOTICE_SHEET = '.pcs/contact-notices.css'
	var PREVIEW_LINE = 'Vista previa: no se envió a nadie.'
	var SUBMIT_ERROR = 'Ha ocurrido un error desconocido, intente más tarde.'
	var INVALID_EMAIL = 'El correo electrónico no es válido.'
	//Los campos que ContactFormsController rechaza en blanco, aunque el navegador los dé por buenos, y cómo los nombra.
	var CONTACT_REQUIRED = { name: 'Nombre', email: 'Correo electrónico', message: 'Mensaje' }

	var noticeSheet = null
	var noticeSheetFailed = false
	var noticeCount = 0

	//La primera del <head>, como en el sitio: a igual especificidad gana la última, y tiene que ser la del diseño.
	function addNoticeSheet() {
		if (noticeSheet) {
			return
		}
		noticeSheet = document.createElement('link')
		noticeSheet.rel = 'stylesheet'
		noticeSheet.href = siteUrl(NOTICE_SHEET)
		noticeSheet.addEventListener('error', function () {
			noticeSheetFailed = true
		})
		document.head.insertBefore(noticeSheet, document.head.firstChild)
	}

	function noticePiece(tag, className, parent) {
		var piece = document.createElement(tag)
		piece.className = className
		if (parent) {
			parent.appendChild(piece)
		}
		return piece
	}

	//Los de error del intento en curso de un formulario: al empezar otro se quitan, como en contact-form.js.
	function formNotices(form) {
		if (!form.pcsNotices) {
			form.pcsNotices = []
		}
		return form.pcsNotices
	}

	function removeFormNotices(form) {
		formNotices(form).splice(0).forEach(function (remove) {
			remove()
		})
	}

	//El mismo marcado que el aviso de Fomantic en el sitio servido: de él cuelga toda la hoja de los avisos.
	function showFormNotice(form, type, title, lines) {
		if (noticeSheetFailed) {
			showToast([title].concat(lines).join(' '))
			return
		}
		var notices = formNotices(form)
		var container = document.querySelector('body > .top.right.ui.toast-container') || noticePiece('div', 'top right ui toast-container', document.body)
		var id = 'pcs-notice-' + ++noticeCount
		var box = noticePiece('div', 'floating toast-box compact transition visible animating scale in')
		box.style.setProperty('display', 'block', 'important')
		box.style.animationDuration = '500ms'
		var toast = noticePiece('div', type + ' ui toast compact visible', box)
		toast.setAttribute('role', 'alert')
		toast.setAttribute('aria-labelledby', id + '-title')
		toast.setAttribute('aria-describedby', id + '-text')
		noticePiece('i', (type === 'success' ? 'checkmark' : 'times') + ' centered icon', toast)
		var content = noticePiece('div', 'content', toast)
		var header = noticePiece('div', 'ui header', content)
		header.id = id + '-title'
		header.textContent = title
		var message = noticePiece('div', 'message', content)
		message.id = id + '-text'
		lines.forEach(function (line, index) {
			if (index > 0) {
				message.appendChild(document.createElement('br'))
			}
			message.appendChild(document.createTextNode(line))
		})
		var wait = noticePiece('span', 'wait progressing pausable', toast)
		var closing = false
		var close = function () {
			if (closing) {
				return
			}
			closing = true
			toast.classList.remove('visible')
			box.classList.remove('in')
			box.classList.add('animating', 'scale', 'out')
			//Si la animación de salida no llega a terminar, el aviso se quita igual.
			setTimeout(function () {
				box.remove()
			}, 1000)
		}
		box.addEventListener('animationend', function (event) {
			if (event.target === wait) {
				close()
			} else if (event.target === box && closing) {
				box.remove()
			} else if (event.target === box) {
				box.classList.remove('animating', 'scale', 'in')
			}
		})
		toast.addEventListener('click', close)
		notices.push(function () {
			box.remove()
		})
		container.appendChild(box)
		//Lo que dura lo pone la animación de la espera (--contact-notice-duration); sin ella, el aviso no se iría nunca.
		if (window.getComputedStyle(wait).animationName === 'none') {
			setTimeout(close, 6000)
		}
	}

	//Como labelName() de contact-form.js: el campo puede ir dentro de su etiqueta, y se quita de la copia. Sin etiqueta, vacío.
	function fieldLabel(field) {
		var label = (field.labels && field.labels[0]) || field.parentElement.querySelector('label')
		if (!label) {
			return ''
		}
		var copy = label.cloneNode(true)
		Array.prototype.forEach.call(copy.querySelectorAll('input, select, textarea, button'), function (control) {
			control.remove()
		})
		return copy.textContent.trim()
	}

	//Un aviso por campo inválido y el foco al primero que lo acepte; el navegador manda un `invalid` por campo, en orden.
	function warnInvalidFields(form) {
		var focused = false
		var sameAttempt = false
		form.addEventListener('invalid', function (event) {
			var field = event.target
			if (['input', 'select', 'textarea'].indexOf(field.localName) === -1) {
				return
			}
			event.preventDefault()
			if (!sameAttempt) {
				removeFormNotices(form)
				sameAttempt = true
				setTimeout(function () {
					sameAttempt = false
				}, 0)
			}
			showFormNotice(form, 'error', [fieldLabel(field), field.validationMessage].filter(Boolean).join(': '), [])
			if (focused) {
				return
			}
			field.focus()
			focused = document.activeElement === field
			if (focused) {
				setTimeout(function () {
					focused = false
				}, 0)
			}
		}, true)
	}

	//La misma isEmail() de contact-form.js: con un campo propio, porque el del diseño puede ser de texto, y con lo que pide el
	//servidor y el navegador no. Un dominio con eñe o tildes vale: puesto desde aquí, el navegador lo daría por malo.
	function isEmail(value) {
		var probe = document.createElement('input')
		probe.type = 'email'
		probe.pattern = '[^.@]+([.][^.@]+)*@.+[.].+'
		probe.value = value.trim().replace(/[^\x00-\x7F](?!.*@)/g, 'x')
		return probe.validity.valid
	}

	//Lo que contestaría el servidor. De una acción que no es contact no se conocen sus campos ni sus textos.
	function answerSubmit(form, action) {
		var isContact = action === 'contact'
		var title = isContact ? 'Mensaje' : 'Formulario'
		var values = new FormData(form)
		var focusFirst = function (names) {
			var first = Array.prototype.filter.call(form.elements, function (field) {
				return names.indexOf(field.name) !== -1
			})[0]
			if (first) {
				first.focus()
			}
		}
		var blank = Object.keys(isContact ? CONTACT_REQUIRED : {}).filter(function (name) {
			return String(values.get(name) || '').trim() === ''
		})
		if (blank.length > 0) {
			var names = blank.map(function (name) {
				return CONTACT_REQUIRED[name]
			}).join(', ')
			showFormNotice(form, 'error', title, [(blank.length === 1 ? 'Falta un campo obligatorio: ' : 'Faltan campos obligatorios: ') + names + '.', PREVIEW_LINE])
			focusFirst(blank)
			return
		}
		if (isContact && !isEmail(String(values.get('email')))) {
			showFormNotice(form, 'error', title, [INVALID_EMAIL, PREVIEW_LINE])
			focusFirst(['email'])
			return
		}
		//?pcs-form=error en la dirección enseña el aviso de error; lo escrito se queda.
		if (new URLSearchParams(window.location.search).get('pcs-form') === 'error') {
			showFormNotice(form, 'error', title, [SUBMIT_ERROR, PREVIEW_LINE])
			return
		}
		showFormNotice(form, 'success', title, [isContact ? 'El mensaje ha sido enviado.' : 'El formulario ha sido enviado.', PREVIEW_LINE])
		form.reset()
	}

	function renderForm(element) {
		var action = element.getAttribute('action')
		var form = document.createElement('form')
		copyAttributes(element, form, ['action'])
		form.setAttribute('data-pcs-action', action)
		form.setAttribute('action', '#')
		moveChildren(element, form)
		addNoticeSheet()
		warnInvalidFields(form)
		form.addEventListener('submit', function (event) {
			event.preventDefault()
			removeFormNotices(form)
			answerSubmit(form, action)
		})
		element.replaceWith(form)
		return { nodes: [form] }
	}

	//Las marcas que quedan dentro de unos nodos, en orden de documento; las de dentro de un <template> esperan a la copia.
	function marksIn(nodes) {
		var found = []
		nodes.forEach(function (node) {
			if (node.nodeType !== 1) {
				return
			}
			if (node.localName.indexOf('pcs-') === 0) {
				found.push(node)
			}
			var inner = node.getElementsByTagName('*')
			for (var i = 0; i < inner.length; i++) {
				if (inner[i].localName.indexOf('pcs-') === 0) {
					found.push(inner[i])
				}
			}
		})
		return found
	}

	//El archivo que falta para pintar una marca (su parte o los datos de su lista), si aún no se intentó cargar; si no, ''.
	function missingScript(mark) {
		var path = ''
		if (mark.localName === 'pcs-part' && !window.PCS_PARTS) {
			path = 'parts/parts.js'
		}
		if (mark.localName === 'pcs-list') {
			var resource = mark.getAttribute('resource') || ''
			if (/^[a-z0-9]+(-[a-z0-9]+)*$/.test(resource) && !(window.PCS_DATA && window.PCS_DATA[resource])) {
				path = 'data/' + resource + '.js'
			}
		}
		return path && !settled[siteUrl(path)] ? path : ''
	}

	function paint(mark, depth) {
		if (depth > MAX_DEPTH) {
			problemBox(mark, 'Demasiadas partes una dentro de otra (¿una parte se incluye a sí misma?).')
			return null
		}
		var problem = attributeProblem(mark)
		if (problem) {
			problemBox(mark, problem)
			return null
		}
		var behavior = behaviors[mark.localName]
		if (!behavior) {
			problemBox(mark, 'La marca <' + mark.localName + '> todavía no tiene vista previa.')
			return null
		}
		return behavior(mark, depth)
	}

	//Pinta ya, sin esperar, lo que tiene todo cargado; devuelve las marcas que esperan un archivo, con su profundidad.
	function renderSync(nodes, depth) {
		var waiting = []
		painting++
		try {
			marksIn(nodes).forEach(function (mark) {
				if (!mark.parentNode) {
					return
				}
				if (missingScript(mark)) {
					waiting.push({ mark: mark, depth: depth })
					return
				}
				var result = paint(mark, depth)
				if (result && result.waiting) {
					waiting = waiting.concat(result.waiting)
				}
				if (result && result.nodes) {
					waiting = waiting.concat(renderSync(result.nodes, result.depth || depth))
				}
			})
		} finally {
			painting--
		}
		return waiting
	}

	//Lo que espera se carga con <script> añadido y se pinta al llegar; si el archivo no llega, sale su recuadro.
	function renderLater(waiting) {
		if (waiting.length === 0) {
			return Promise.resolve()
		}
		var job = Promise.all(waiting.map(function (item) {
			return missingScript(item.mark) ? loadScript(missingScript(item.mark)) : true
		})).then(function () {
			return Promise.all(waiting.map(function (item) {
				return renderLater(renderSync([item.mark], item.depth))
			}))
		})
		later.push(job)
		return job
	}

	function renderNodes(nodes, depth) {
		return renderLater(renderSync(nodes, depth))
	}

	function lastNode() {
		var node = document.documentElement
		while (node.lastChild) {
			node = node.lastChild
		}
		return node
	}

	function emptyMark(mark) {
		var rule = rules() && rules().marks[mark.localName]
		return rule ? rule.content === 'empty' : ['pcs-part', 'pcs-meta', 'pcs-image'].indexOf(mark.localName) !== -1
	}

	//Las marcas que va leyendo el navegador: una vacía se pinta al aparecer; una con contenido, cuando ya se cerró
	//(no contiene lo último leído). Corre antes de cada <script> del diseñador, porque el navegador vacía ahí sus avisos.
	function flush() {
		if (!booted || painting) {
			return
		}
		var open = []
		pending = pending.concat(translateMarks(document))
		pending.splice(0).forEach(function (mark) {
			if (!mark.parentNode) {
				return
			}
			if (document.readyState === 'loading' && !emptyMark(mark) && mark.contains(lastNode())) {
				open.push(mark)
				return
			}
			renderLater(renderSync([mark], 0))
		})
		pending = open.concat(pending)
		paintLists()
		paintOptions()
		paintRecords()
	}

	//Hasta que no quede nada por cargar, también lo que se pidió mientras se esperaba.
	function settle() {
		var count = later.length
		return Promise.all(later).then(function () {
			return later.length > count ? settle() : null
		})
	}

	//Solo servido por http(s): con doble clic ningún navegador por defecto deja leer la parte, y lo dice CHECK.html.
	//Ni se intenta con file://: Chrome y Firefox llenarían su consola de errores.
	function checkPartFreshness(name, packaged) {
		if (!window.fetch || !/^https?:$/.test(location.protocol)) {
			return
		}
		fetch(siteUrl('parts/' + name + '.html'), { cache: 'no-store' })
			.then(function (response) {
				return response.ok ? response.text() : null
			})
			.then(function (current) {
				if (current !== null && current !== packaged) {
					notice('La parte «' + name + '» cambió y el paquete no: abre CHECK.html y pulsa «Actualizar el paquete».')
					showNotices()
				}
			})
			.catch(function () { })
	}

	//parts.js dice con qué versión del formato se generó; si no es la de las reglas, el paquete es viejo.
	function packageNotices() {
		var info = window.PCS_PARTS_INFO
		if (info && info.formatVersion && rules() && info.formatVersion !== rules().formatVersion) {
			notice('El paquete se hizo con otra versión del formato: abre CHECK.html y pulsa «Actualizar el paquete».')
		}
	}

	//Solo si falta la hoja de los avisos: sin ella, el marcado de showFormNotice() saldría suelto al final de la página.
	function showToast(text) {
		var toast = document.createElement('div')
		toast.setAttribute('role', 'alert')
		toast.setAttribute(
			'style',
			'position:fixed;left:50%;top:16px;transform:translateX(-50%);z-index:2147483647;padding:10px 16px;' +
			'background:#1f2d3d;color:#fff;font:14px/1.4 system-ui,sans-serif;border-radius:6px;box-shadow:0 4px 16px rgba(0,0,0,.3)'
		)
		toast.textContent = text
		document.body.appendChild(toast)
		setTimeout(function () {
			toast.remove()
		}, 3500)
	}

	function showNotices() {
		if (notices.length === 0) {
			return
		}
		var bar = document.getElementById('pcs-preview-notice')
		if (!bar) {
			bar = document.createElement('div')
			bar.id = 'pcs-preview-notice'
			bar.setAttribute('role', 'status')
			bar.setAttribute(
				'style',
				'position:fixed;left:0;right:0;bottom:0;z-index:2147483647;max-height:40vh;overflow:auto;padding:10px 44px 10px 16px;' +
				'background:#fff4d6;color:#4a3800;border-top:3px solid #e0a800;font:14px/1.45 system-ui,sans-serif'
			)
			document.body.appendChild(bar)
		}
		bar.textContent = ''
		var title = document.createElement('strong')
		title.textContent = 'Aviso de la vista previa:'
		bar.appendChild(title)
		var list = document.createElement('ul')
		list.setAttribute('style', 'margin:4px 0 0;padding-left:20px')
		notices.forEach(function (text) {
			var item = document.createElement('li')
			item.textContent = text
			list.appendChild(item)
		})
		bar.appendChild(list)
		var close = document.createElement('button')
		close.type = 'button'
		close.textContent = '×'
		close.setAttribute('aria-label', 'Cerrar el aviso')
		close.setAttribute('style', 'position:absolute;right:10px;top:6px;border:0;background:none;font-size:22px;cursor:pointer;color:inherit')
		close.addEventListener('click', function () {
			bar.remove()
		})
		bar.appendChild(close)
	}

	//Las marcas quedan registradas como elementos propios, sin Shadow DOM: el navegador avisa en cuanto lee cada una.
	function defineMarks(names) {
		if (!window.customElements) {
			return
		}
		names.forEach(function (name) {
			if (!customElements.get(name)) {
				customElements.define(name, class extends HTMLElement {
					connectedCallback() {
						if (!painting) {
							pending.push(this)
							flush()
						}
					}
				})
			}
		})
	}

	//Las vistas previas de las marcas del proyecto (rules.js, `previews`): cada script llama a PCSPreview.define(). Van en
	//la misma parada que los datos, antes del HTML del diseñador. Solo rutas de site/.pcs/project/.
	function loadPreviews() {
		var previews = rules() && rules().previews ? rules().previews : {}
		return Promise.all(Object.keys(previews).map(function (name) {
			var path = previews[name]
			if (typeof path !== 'string' || !/^project\/pcs-[a-z0-9]+(-[a-z0-9]+)*\.js$/.test(path)) {
				notice('La vista previa de <' + name + '> no tiene una ruta válida en .pcs/rules.js: pide el paquete de nuevo.')
				return true
			}
			return loadScript('.pcs/' + path)
		}))
	}

	//Un comportamiento de vista previa del proyecto, con la misma firma que los de fábrica: (elemento, profundidad). Solo
	//para las marcas que rules.js anuncia en `previews`: las de fábrica no se sustituyen.
	function define(name, behavior) {
		if (typeof behavior !== 'function' || !(rules() && rules().previews && Object.prototype.hasOwnProperty.call(rules().previews, name))) {
			return
		}
		behaviors[name] = behavior
		defineMarks([name])
	}

	function afterRules() {
		if (!rules()) {
			notice('No se pudo cargar .pcs/rules.js: la carpeta oculta .pcs/ de site/ no se mueve ni se borra.')
		}
		defineMarks(Object.keys(rules() ? rules().marks : behaviors))
		packageNotices()
	}

	//Ya hay reglas, partes y datos: se pinta lo leído hasta aquí y, desde ahora, cada marca según llega.
	function boot() {
		booted = true
		pending = marksIn([document.documentElement])
		flush()
	}

	var observer = null

	//Un «</noscript» dentro de un atributo o un comentario: el navegador ya cerró ahí el <noscript>, y su texto acaba en
	//una etiqueta o un comentario sin cerrar. La importación lo rechaza; aquí se avisa.
	function brokenNoscripts(root) {
		var noscripts = root.querySelectorAll('noscript')
		for (var i = 0; i < noscripts.length; i++) {
			if (/<(?:[a-zA-Z][^>]*|!--(?:(?!-->)[\s\S])*)$/.test(noscripts[i].textContent || '')) {
				notice('Un <noscript> lleva «</noscript» dentro (en un atributo o un comentario): el navegador lo cierra ahí y lee lo demás distinto que la importación. Quítalo de dentro del <noscript>; CHECK.html te dice la línea.')
			}
		}
	}

	function finish() {
		if (observer) {
			observer.disconnect()
		}
		marksInTemplates(document)
		brokenNoscripts(document)
		flush()
		paintLists()
		paintOptions()
		paintRecords()
		renderNodes([document.documentElement], 0)
		//«Cargar más», la búsqueda y los filtros de las listas: el mismo JavaScript que en el sitio, con los ejemplos (listRows).
		if (document.querySelector('[data-pcs-more], [data-pcs-search], [data-pcs-filter]')) {
			loadScript('.pcs/pcs-lists.js')
		}
		settle().then(function () {
			markSectionLinks()
			document.documentElement.setAttribute('data-pcs-preview', 'ready')
			showNotices()
		})
	}

	//Las dos paradas de la lectura de la página: tras rules.js y parts.js se piden los datos; tras los datos, se pinta.
	var step = 0
	function resume() {
		step++
		if (step === 1) {
			writing = true
			afterRules()
			loadPreviews()
			if (window.PCS_PARTS && !Array.isArray(window.PCS_RESOURCES)) {
				notice('El paquete es de una versión anterior: abre CHECK.html y pulsa «Actualizar el paquete» para que las listas se pinten antes que tus scripts.')
			}
			; (Array.isArray(window.PCS_RESOURCES) ? window.PCS_RESOURCES : []).forEach(function (resource) {
				if (/^[a-z0-9]+(-[a-z0-9]+)*$/.test(resource) && !(window.PCS_DATA && window.PCS_DATA[resource])) {
					loadScript('data/' + resource + '.js')
				}
			})
			writeScript(null)
			writing = false
		} else if (step === 2) {
			boot()
		}
	}

	function start() {
		var style = document.createElement('style')
		style.textContent = 'pcs-part,pcs-list,pcs-meta{display:none}'
		document.head.appendChild(style)
		//Un <script src=".pcs/pcs.js"> normal (sin async, defer ni module) mientras se lee la página: todo antes del HTML.
		if (document.readyState === 'loading' && script && script.src && !script.async && !script.defer) {
			defineMarks(Object.keys(behaviors))
			if (window.MutationObserver) {
				observer = new MutationObserver(flush)
				observer.observe(document.documentElement, { childList: true, subtree: true })
			}
			document.addEventListener('DOMContentLoaded', finish)
			writing = true
			loadScript('.pcs/rules.js')
			loadScript('parts/parts.js')
			writeScript(null)
			writing = false
			return
		}
		var go = function () {
			loadScript('.pcs/rules.js').then(function () {
				afterRules()
				//La lista de páginas dice cuál es la sección de una anidada, aunque no lleve ninguna parte.
				return Promise.all([loadPreviews(), toSite !== '' && !window.PCS_PAGES ? loadScript('parts/parts.js') : true])
			}).then(function () {
				booted = true
				finish()
			})
		}
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', go)
		} else {
			go()
		}
	}

	window.PCSPreview = {
		behaviors: Object.keys(behaviors),
		define: define,
		listRows: listRows,
		notices: notices,
		resume: resume,
		toSite: toSite,
	}

	start()
})()
