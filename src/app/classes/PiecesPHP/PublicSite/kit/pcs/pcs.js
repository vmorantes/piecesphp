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

	//El archivo abierto, decodificado; con un «%» mal formado, decodeURIComponent lanza y tumbaría la vista previa.
	function openFile() {
		var file = location.pathname.split('/').pop() || ''
		try {
			return decodeURIComponent(file)
		} catch (error) {
			return file
		}
	}

	function pageName() {
		return openFile().replace(/\.html?$/i, '') || 'inicio'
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
			if (value === null || value === '') {
				if (spec.required) {
					return 'A <' + tag + '> le falta el atributo ' + name + '.'
				}
				continue
			}
			if (spec.pattern) {
				var source = all[spec.pattern + 'Pattern'] || spec.pattern
				if (!new RegExp(source).test(value)) {
					return 'El atributo ' + name + '="' + value + '" de <' + tag + '> no vale: ' + (spec.pattern === 'name' ? 'solo minúsculas, números y guiones.' : 'abre CHECK.html para ver qué hacer.')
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
		//Se pinta antes de insertarla: sus propios <script> ya ven sus marcas resueltas.
		var waiting = renderSync(Array.prototype.slice.call(fragment.childNodes), depth + 1)
		element.replaceWith(fragment)
		checkPartFreshness(name, parts[name])
		return { waiting: waiting }
	}

	//La página abierta, como la nombra page=: el archivo sin .html; la carpeta sola es index, como en el servidor.
	function currentPage() {
		return openFile().replace(/\.html?$/i, '') || 'index'
	}

	//La primera meta con ese nombre, sin mayúsculas ni espacios alrededor: como Compiler::namedMetas() y check.js.
	function namedMeta(name) {
		return Array.prototype.filter.call(document.querySelectorAll('meta[name]'), function (one) {
			return one.getAttribute('name').trim().toLowerCase() === name
		})[0] || null
	}

	//La sección de la página abierta: la que nombra su <meta name="pcs-parent">, o ''. Como MarkContext::$parent.
	function currentSection() {
		var meta = namedMeta('pcs-parent')
		return meta ? (meta.getAttribute('content') || '').trim() : ''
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
		var link = document.createElement('a')
		var page = element.getAttribute('page')
		var anchor = element.getAttribute('anchor')
		copyAttributes(element, link, ['page', 'href', 'anchor', 'current-class'])
		link.setAttribute('href', siteUrl(page + '.html') + (anchor ? '#' + anchor : ''))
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
		var rows = withRecordUrls(resource, data.items)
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

	//El campo en el que busca la vista previa: title, como el paginador de publications en el servidor; si el recurso no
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

	function normalized(text) {
		return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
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
		if (!page || !data) {
			return rows
		}
		var items = Array.isArray(data.items) ? data.items : []
		return rows.map(function (row) {
			var copy = {}
			for (var key in row) {
				if (Object.prototype.hasOwnProperty.call(row, key)) {
					copy[key] = row[key]
				}
			}
			copy.url = page + '.html?pcs-item=' + Math.max(0, items.indexOf(row))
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

	function listRows(resource, offset, limit, query, excludeCurrent) {
		var data = (window.PCS_DATA || {})[resource]
		if (!data) {
			return { items: [], isFinal: true, fields: {} }
		}
		var wanted = normalized(query)
		var own = Array.isArray(data.items) ? data.items.length : 1
		var open = excludeCurrent ? openRecord(resource) : null
		//Con búsqueda, sin repetir: el servidor no devuelve dos veces la misma fila.
		var total = wanted ? own : Math.max(PREVIEW_LIST_ROWS, open ? own - 1 : own)
		//Sin la abierta tiene que haber las mismas filas: con dos ejemplos o más, el doble alcanza y lo que sobra se corta.
		var source = exampleItems(resource, open && !wanted ? total * 2 : total)
		var field = searchField(source.fields)
		var matching = source.items.filter(function (item) {
			return !wanted || field === null || normalized(valueOf(item, source.fields, field)).indexOf(wanted) !== -1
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

	function childTemplate(container, empty) {
		var marker = rules() ? rules().lists.empty : 'data-pcs-empty'
		for (var i = 0; i < container.children.length; i++) {
			var child = container.children[i]
			if (child.localName === 'template' && child.hasAttribute(marker) === empty) {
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

	var paintedLists = typeof WeakSet === 'function' ? new WeakSet() : null

	function paintList(container) {
		if (!paintedLists || paintedLists.has(container)) {
			return
		}
		paintedLists.add(container)
		var all = rules()
		var resource = container.getAttribute('data-pcs-list') || ''
		var template = childTemplate(container, false)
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
		//Como MarkRegistry::renderAttributeList(): el salto cuenta sin la abierta.
		var page = listRows(resource, 0, skip + count, '', container.hasAttribute('data-pcs-exclude-current'))
		var shown = page.items.slice(skip)
		var nodes = []
		shown.forEach(function (row) {
			var fragment = listRow(template, row, page.fields, resource)
			nodes = nodes.concat(Array.prototype.slice.call(fragment.childNodes))
			container.insertBefore(fragment, template)
		})
		var empty = childTemplate(container, true)
		if (shown.length === 0 && empty) {
			var copy = document.importNode(empty.content, true)
			Array.prototype.forEach.call(copy.children, function (child) {
				child.setAttribute(all ? all.lists.item : 'data-pcs-item', '')
			})
			container.insertBefore(copy, template)
		}
		template.setAttribute('data-pcs-next', String(page.next))
		template.setAttribute('data-pcs-final', page.isFinal ? '1' : '0')
		renderSync(nodes, 1)
	}

	//Las listas ya leídas enteras (la última etiqueta leída no está dentro), o todas cuando la página terminó de leerse.
	function paintLists() {
		var containers = document.querySelectorAll('[data-pcs-list]')
		for (var i = 0; i < containers.length; i++) {
			if (document.readyState !== 'loading' || !containers[i].contains(lastNode())) {
				paintList(containers[i])
			}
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
		var template = childTemplate(container, false)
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

	//El mismo marcado que el aviso de Fomantic en el sitio servido: de él cuelga toda la hoja de los avisos.
	function showFormNotice(type, title, lines) {
		if (noticeSheetFailed) {
			showToast([title].concat(lines).join(' '))
			return
		}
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
		form.addEventListener('invalid', function (event) {
			var field = event.target
			if (['input', 'select', 'textarea'].indexOf(field.localName) === -1) {
				return
			}
			event.preventDefault()
			showFormNotice('error', [fieldLabel(field), field.validationMessage].filter(Boolean).join(': '), [])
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
			showFormNotice('error', title, [(blank.length === 1 ? 'Falta un campo obligatorio: ' : 'Faltan campos obligatorios: ') + names + '.', PREVIEW_LINE])
			focusFirst(blank)
			return
		}
		if (isContact && !isEmail(String(values.get('email')))) {
			showFormNotice('error', title, [INVALID_EMAIL, PREVIEW_LINE])
			focusFirst(['email'])
			return
		}
		//?pcs-form=error en la dirección enseña el aviso de error; lo escrito se queda.
		if (new URLSearchParams(window.location.search).get('pcs-form') === 'error') {
			showFormNotice('error', title, [SUBMIT_ERROR, PREVIEW_LINE])
			return
		}
		showFormNotice('success', title, [isContact ? 'El mensaje ha sido enviado.' : 'El formulario ha sido enviado.', PREVIEW_LINE])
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
		paintRecords()
		renderNodes([document.documentElement], 0)
		//«Cargar más» y la búsqueda de las listas: el mismo JavaScript que en el sitio, con los ejemplos (listRows).
		if (document.querySelector('[data-pcs-more], [data-pcs-search]')) {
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
				return loadPreviews()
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
	}

	start()
})()
