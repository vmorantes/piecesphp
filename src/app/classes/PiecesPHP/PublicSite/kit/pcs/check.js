//El comprobador de CHECK.html (ADR 0084): PCSCheck.run(files, rules) → { problems, generated, changed }, sin DOM ni
//disco, para probarlo también con node; las marcas salen solo de site/.pcs/rules.json.
; (function (global) {
	'use strict'

	var VOID = 'area base br col embed hr img input link meta param source track wbr'.split(' ')
	var RAW = ['script', 'style', 'textarea', 'title']
	var PLACEHOLDER = /\{\{([^{}]*)\}\}/g
	//Rutas relativas a la raíz del paquete: el sitio en site/, su lector oculto en site/.pcs/ y el agente fuera.
	var SITE = 'site/'
	var READER = 'site/.pcs/'
	var RULES_FILE = READER + 'rules.json'
	var PARTS_FILE = SITE + 'parts/parts.js'
	//La ficha de un recurso (D2/D3): la meta en el <head> de una página de la raíz y el elemento que lleva sus datos.
	var RECORD_META = 'pcs-record'
	var RECORD_ATTRIBUTE = 'data-pcs-record'
	//La sección de una página: la que marca el menú cuando se abre ella (MarkRules::PARENT_META).
	var PARENT_META = 'pcs-parent'
	//Las páginas que no pueden ser una ficha: PublicSite::FRAMEWORK_PAGES (la portada y el contacto).
	var FRAMEWORK_PAGES = ['index', 'contact']
	//Las marcas del kit (rules.json); las demás son del proyecto.
	var KIT_MARKS = ['pcs-part', 'pcs-link', 'pcs-meta', 'pcs-image', 'pcs-text', 'pcs-list', 'pcs-form']
	//Lo que se añade a cada problema del contrato del proyecto: el mismo texto que SiteContract::FIX_SUFFIX.
	var CONTRACT_FIX = 'Lo pide el proyecto, no el kit: si crees que sobra, habla con su equipo.'
	var UNSAFE_FIX = 'Un dato no puede ir dentro de un evento, un estilo o un script; ponlo en el texto o en un atributo normal (class, href, src, alt…).'
	//Lo mismo que Compiler::FIELD_IN_NAME_PROBLEM y Compiler::URL_START_PROBLEM.
	var NAME_FIX = 'Un dato no puede ir en el nombre de una etiqueta ni de un atributo: ponlo en el valor, atributo="{{campo}}".'
	var URL_START_FIX = 'Un dato no puede decidir el esquema de una dirección: pon el campo solo (href="{{campo}}"), detrás de un comienzo fijo (./, /, #, ?, https://…) o delante de un texto sin dos puntos ({{campo}}.html).'
	var LOADING_FIX = {
		carga: 'Lo que carga o redirige la página (<script>, <link>, <base>, <meta>, <object>, <frame>) lo escribe el diseñador: sácalo del molde.',
		origen: 'Escribe el dominio (https://www.youtube.com/embed/{{id}}) o una ruta del sitio (/videos/{{id}}).',
		atributo: 'En un <iframe> o un <embed>, un dato solo va en src (con el dominio escrito), title, width, height, class, id o aria-*.',
	}
	var CONTEXT_FIX = 'Ahí el navegador lo lee distinto que la importación: sácalo de ahí.'
	//Qué hacer cuando un valor no casa con su «pattern» de las reglas; el mismo sentido que MarkRules::PATTERN_HINTS.
	var PATTERN_FIX = {
		name: 'Usa solo minúsculas, números y guiones, sin espacios ni tildes.',
		page: 'Usa solo minúsculas, números y guiones, sin espacios ni tildes; si la página está en una carpeta de site/pages/, con ella delante (por ejemplo, «servicios/riego»), hasta cuatro tramos.',
		fragment: 'Pon el id de la sección, sin «#»: letras, números, «-», «_», «:» o «.», empezando por una letra (por ejemplo, anchor="equipo").',
		classList: 'Pon uno o más nombres de clase separados por espacios (por ejemplo, current-class="w--current").',
		sizes: 'Escribe medidas como sizes="(max-width: 600px) 100vw, 50vw", sin comillas ni < >.',
	}
	//Los atributos de URL y la lista blanca de safeUrl() son los del servidor (MarkRegistry::safeUrl) y los de pcs.js.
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

	var HIDDEN = /(^|\/)(\.|__MACOSX(\/|$)|Thumbs\.db$|desktop\.ini$)/i

	//──── SHA-256 en JavaScript puro: con doble clic (file://) no siempre hay crypto.subtle ────
	var K = [
		0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3,
		0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
		0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
		0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
		0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208,
		0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
	]

	function sha256(bytes) {
		var length = bytes.length
		var total = ((length + 9 + 63) >> 6) << 6
		var data = new Uint8Array(total)
		data.set(bytes)
		data[length] = 0x80
		var bits = length * 8
		var view = new DataView(data.buffer)
		view.setUint32(total - 4, bits >>> 0)
		view.setUint32(total - 8, Math.floor(bits / 0x100000000))
		var h = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]
		var w = new Uint32Array(64)
		for (var offset = 0; offset < total; offset += 64) {
			for (var i = 0; i < 16; i++) {
				w[i] = view.getUint32(offset + i * 4)
			}
			for (i = 16; i < 64; i++) {
				var a15 = w[i - 15]
				var a2 = w[i - 2]
				var s0 = ((a15 >>> 7) | (a15 << 25)) ^ ((a15 >>> 18) | (a15 << 14)) ^ (a15 >>> 3)
				var s1 = ((a2 >>> 17) | (a2 << 15)) ^ ((a2 >>> 19) | (a2 << 13)) ^ (a2 >>> 10)
				w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0
			}
			var a = h[0], b = h[1], c = h[2], d = h[3], e = h[4], f = h[5], g = h[6], hh = h[7]
			for (i = 0; i < 64; i++) {
				var S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7))
				var t1 = (hh + S1 + ((e & f) ^ (~e & g)) + K[i] + w[i]) | 0
				var S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10))
				var t2 = (S0 + ((a & b) ^ (a & c) ^ (b & c))) | 0
				hh = g
				g = f
				f = e
				e = (d + t1) | 0
				d = c
				c = b
				b = a
				a = (t1 + t2) | 0
			}
			h[0] = (h[0] + a) | 0
			h[1] = (h[1] + b) | 0
			h[2] = (h[2] + c) | 0
			h[3] = (h[3] + d) | 0
			h[4] = (h[4] + e) | 0
			h[5] = (h[5] + f) | 0
			h[6] = (h[6] + g) | 0
			h[7] = (h[7] + hh) | 0
		}
		return h
			.map(function (value) {
				return ('00000000' + (value >>> 0).toString(16)).slice(-8)
			})
			.join('')
	}

	function utf8(text) {
		if (typeof TextEncoder !== 'undefined') {
			return new TextEncoder().encode(text)
		}
		return new Uint8Array(Buffer.from(text, 'utf8'))
	}

	//──── Un lector de HTML pequeño que recuerda la línea de cada etiqueta: el del navegador la pierde ────
	function lineFinder(text) {
		var starts = [0]
		for (var i = 0; i < text.length; i++) {
			if (text.charCodeAt(i) === 10) {
				starts.push(i + 1)
			}
		}
		return function (index) {
			var low = 0
			var high = starts.length - 1
			while (low < high) {
				var middle = (low + high + 1) >> 1
				if (starts[middle] <= index) {
					low = middle
				} else {
					high = middle - 1
				}
			}
			return low + 1
		}
	}

	//La etiqueta que empieza en lt, o null, como SiteLint::tagAt(): dead guarda desde dónde ya se sabe que no se cierra, porque
	//miles de «<» pueden llegar al mismo sitio. Las expresiones llevan «y»: sin ella, cada «<» buscaría en toda la página.
	var TAG = /<(\/?)([a-zA-Z][a-zA-Z0-9:-]*)((?:\s+[^\s"'>\/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>`]+))?)*)\s*(\/?)>/y
	var TAG_NAME = /<\/?[a-zA-Z][a-zA-Z0-9:-]*/y
	var TAG_ATTRIBUTE = /\s+[^\s"'>\/=]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s"'=<>`]+))?/y

	function execAt(pattern, text, index) {
		pattern.lastIndex = index
		return pattern.exec(text)
	}

	function tagAt(text, lt, dead) {
		var name = execAt(TAG_NAME, text, lt)
		if (!name || dead.has(lt + name[0].length)) {
			return null
		}
		var match = execAt(TAG, text, lt)
		if (match) {
			return match
		}
		var position = lt + name[0].length
		while (!dead.has(position)) {
			dead.add(position)
			var attribute = execAt(TAG_ATTRIBUTE, text, position)
			if (!attribute) {
				break
			}
			position += attribute[0].length
		}
		return null
	}

	//Los contenedores más cercanos por encima (above[tag], foreign, raw, inForeign), un objeto común a los que comparten sitio:
	//subir a buscarlos desde cada elemento crecería con el cuadrado de la página.
	var ABOVE = ['template', 'pcs-list', 'pcs-form', 'noscript', 'math']
	var HTML_AGAIN = ['foreignobject', 'desc', 'title', 'mi', 'mo', 'mn', 'ms', 'mtext']

	function belowOf(element) {
		var tag = element.tag
		var isForeign = tag === 'svg' || tag === 'math'
		//Donde vuelve a ser HTML, por dentro de un <svg> o un <math>.
		var isHtml = HTML_AGAIN.indexOf(tag) !== -1 || tag === 'annotation-xml' && /^(text\/html|application\/xhtml\+xml)$/i.test(element.attrs.encoding || '')
		if (ABOVE.indexOf(tag) === -1 && RAW_CONTEXT_ELEMENTS.indexOf(tag) === -1 && !isForeign && !(isHtml && element.above.inForeign)) {
			return element.above
		}
		var below = Object.assign({}, element.above)
		if (ABOVE.indexOf(tag) !== -1) {
			below[tag] = element
		}
		if (RAW_CONTEXT_ELEMENTS.indexOf(tag) !== -1) {
			below.raw = tag
		}
		if (isForeign) {
			below.foreign = tag
		}
		below.inForeign = !isHtml && (isForeign || element.above.inForeign)
		return below
	}

	//Lo que el navegador cierra solo al leer una etiqueta de apertura: qué cierra y hasta dónde busca. Como el analizador del
	//servidor, y solo esto: lo demás sigue siendo el recorrido por texto de siempre, el mismo de SiteLint.
	var CLOSES_PARAGRAPH = 'address article aside blockquote center details dialog dir div dl fieldset figcaption figure footer form h1 h2 h3 h4 h5 h6 header hgroup hr li dd dt listing main menu nav ol p plaintext pre search section summary table ul xmp'.split(' ')
	var PARAGRAPH_LIMITS = 'applet button caption html marquee object table td template th'.split(' ')
	var ITEM_LIMITS = 'applet area article aside base basefont bgsound blockquote body br button caption center col colgroup dd details dir dl dt embed fieldset figcaption figure footer form frame frameset h1 h2 h3 h4 h5 h6 head header hgroup hr html iframe img input keygen li link listing main marquee menu meta nav noembed noframes noscript object ol param plaintext pre script search section select source style summary table tbody td template textarea tfoot th thead title tr track ul wbr xmp'.split(' ')
	var TABLE_LIMITS = ['table', 'template', 'html']
	var OPTION_LIMITS = ['select', 'datalist', 'template', 'html']
	var CLOSES_IN_TABLE = { td: ['td', 'th'], th: ['td', 'th'], tr: ['tr'], tbody: ['tbody', 'thead', 'tfoot'], thead: ['tbody', 'thead', 'tfoot'], tfoot: ['tbody', 'thead', 'tfoot'] }

	//El elemento más de fuera que cierra, desde current, la apertura de tag; null si no cierra ninguno.
	function closedBy(tag, current) {
		function nearest(from, wanted, limits) {
			for (var node = from; node && node.tag !== '#root'; node = node.parent) {
				if (wanted.indexOf(node.tag) !== -1) {
					return node
				}
				if (limits.indexOf(node.tag) !== -1 || node.below.inForeign) {
					return null
				}
			}
			return null
		}
		var closed = null
		if (CLOSES_IN_TABLE[tag]) {
			closed = nearest(current, CLOSES_IN_TABLE[tag], TABLE_LIMITS)
		} else if (tag === 'li' || tag === 'dd' || tag === 'dt') {
			closed = nearest(current, tag === 'li' ? ['li'] : ['dd', 'dt'], ITEM_LIMITS)
		} else if (tag === 'option' || tag === 'optgroup') {
			closed = tag === 'optgroup' && nearest(current, ['optgroup'], OPTION_LIMITS) || nearest(current, ['option'], OPTION_LIMITS.concat('optgroup'))
		}
		if (CLOSES_PARAGRAPH.indexOf(tag) !== -1) {
			closed = nearest(closed ? closed.parent : current, ['p'], PARAGRAPH_LIMITS) || closed
		}
		return closed
	}

	//Con closing, además, los cierres que el HTML deja omitir.
	function parseHtml(text, closing) {
		var lineAt = lineFinder(text)
		var dead = new Set()
		//Cuántas hay abiertas de cada etiqueta: un cierre sin pareja no sube hasta la raíz.
		var open = new Map()
		var below = { foreign: '', raw: '', inForeign: false }
		var root = { tag: '#root', attrs: {}, attrList: [], children: [], parent: null, line: 1, above: below, below: below }
		var current = root
		var position = 0
		var attrPattern = /([^\s"'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g

		function addText(from, to) {
			if (to > from) {
				current.children.push({ tag: '#text', text: text.slice(from, to), line: lineAt(from), parent: current, above: current.below })
			}
		}

		while (position < text.length) {
			var lt = text.indexOf('<', position)
			if (lt === -1) {
				addText(position, text.length)
				break
			}
			if (text.startsWith('<!--', lt)) {
				addText(position, lt)
				var endComment = text.indexOf('-->', lt + 4)
				//Aparte de children: un comentario no cuenta como contenido de una marca.
				current.comments = current.comments || []
				current.comments.push({ text: text.slice(lt + 4, endComment === -1 ? text.length : endComment), line: lineAt(lt) })
				position = endComment === -1 ? text.length : endComment + 3
				continue
			}
			if (text.startsWith('<!', lt) || text.startsWith('<?', lt)) {
				addText(position, lt)
				//<!…> y <?…> los lee el navegador como un comentario, hasta el primer «>».
				var endBogus = text.indexOf('>', lt)
				current.comments = current.comments || []
				current.comments.push({ text: text.slice(lt + 2, endBogus === -1 ? text.length : endBogus), line: lineAt(lt) })
				var endDecl = text.indexOf('>', lt)
				position = endDecl === -1 ? text.length : endDecl + 1
				continue
			}
			var match = tagAt(text, lt, dead)
			if (!match) {
				//El navegador sí la lee como etiqueta, con el {{campo}} dentro del nombre: se anota para avisar.
				var named = /^<[a-zA-Z][^\t\n\f\r \/>]*/.exec(text.slice(lt, lt + 200))
				if (named && /\{\{|\}\}/.test(named[0])) {
					current.children.push({ tag: '#field-in-name', attrs: {}, attrList: [], children: [], parent: current, line: lineAt(lt), above: current.below })
				}
				addText(position, lt + 1)
				position = lt + 1
				continue
			}
			addText(position, lt)
			var isEnd = match[1] === '/'
			var tag = match[2].toLowerCase()
			position = lt + match[0].length
			if (isEnd) {
				if (open.get(tag)) {
					do {
						var closed = current.tag
						open.set(closed, open.get(closed) - 1)
						current = current.parent
					} while (closed !== tag)
				}
				continue
			}
			var last = closing && !current.below.inForeign ? closedBy(tag, current) : null
			while (last && current !== last.parent) {
				open.set(current.tag, open.get(current.tag) - 1)
				current = current.parent
			}
			var element = { tag: tag, attrs: {}, attrList: [], children: [], parent: current, line: lineAt(lt), above: current.below }
			var attrMatch
			attrPattern.lastIndex = 0
			while ((attrMatch = attrPattern.exec(match[3]))) {
				var name = attrMatch[1].toLowerCase()
				var value = attrMatch[2] !== undefined ? attrMatch[2] : attrMatch[3] !== undefined ? attrMatch[3] : attrMatch[4] !== undefined ? attrMatch[4] : ''
				if (!(name in element.attrs)) {
					element.attrs[name] = decodeEntities(value)
					element.attrList.push(name)
				}
			}
			current.children.push(element)
			if (VOID.indexOf(tag) !== -1 || match[4] === '/' && tag.indexOf('-') === -1) {
				continue
			}
			//Dentro de <svg> o <math>, <title>, <style> o <script> no son texto crudo: el navegador lee lo de dentro.
			if (RAW.indexOf(tag) !== -1 && !current.below.inForeign) {
				//Sin toLowerCase() sobre el texto entero: una «İ» cambia de longitud y desplazaría el cierre.
				var rawClose = new RegExp('</' + tag, 'gi')
				rawClose.lastIndex = position
				var rawFound = rawClose.exec(text)
				var endRaw = rawFound ? rawFound.index : -1
				var stop = endRaw === -1 ? text.length : endRaw
				element.children.push({ tag: '#text', text: text.slice(position, stop), line: lineAt(position), parent: element, raw: true, above: belowOf(element) })
				var closeEnd = endRaw === -1 ? text.length : text.indexOf('>', endRaw)
				position = closeEnd === -1 ? text.length : closeEnd + 1
				continue
			}
			element.below = belowOf(element)
			open.set(tag, (open.get(tag) || 0) + 1)
			current = element
		}
		return root
	}

	//MarkRules::reservedAttributes(): los data-pcs-* de las listas, la ficha y el motor, que no son de ninguna marca.
	function reservedAttributes(rules) {
		var lists = rules.lists
		return Object.keys(lists.attributes || {}).concat([lists.item, lists.empty, lists.initial || 'data-pcs-initial', lists.more, lists.loading, lists.error, lists.search, lists.filter, lists.options, lists.url, RECORD_ATTRIBUTE], (rules.attributeMarks || {}).engine || [])
	}

	//Las marcas que pueden ir como atributo («attribute» en su regla), como MarkRules::attributeMarks(): [{ attribute, mark, on
	//(null si vale en cualquiera), value, keep, others: { 'data-pcs-x': 'x' }, content }]. Con unas reglas viejas, ninguna.
	function attributeMarksOf(rules) {
		var reserved = rules && rules.lists ? reservedAttributes(rules) : []
		return Object.keys(rules && rules.marks || {}).filter(function (mark) {
			return rules.attributeMarks && rules.marks[mark].attribute && typeof rules.marks[mark].attribute === 'object'
		}).map(function (mark) {
			var rule = rules.marks[mark]
			var form = rule.attribute
			var others = {}
			Object.keys(rule.attributes || {}).forEach(function (name) {
				if (name !== form.value && reserved.indexOf('data-pcs-' + name) === -1) {
					others['data-pcs-' + name] = name
				}
			})
			return { attribute: 'data-' + mark, mark: mark, on: Array.isArray(form.on) ? form.on : null, value: form.value, keep: form.keep === true, others: others, content: rule.content }
		})
	}

	//MarkRules::attributeMarkProblem(): [qué, qué hacer] si la marca no va en esa etiqueta; si va, null.
	function attributeMarkProblem(mark, tag, rules) {
		if (mark.on ? mark.on.indexOf(tag) !== -1 : tag.indexOf('pcs-') !== 0 && (rules.attributeMarks.notOn || []).indexOf(tag) === -1) {
			return null
		}
		var where = mark.on ? 'Va en ' + mark.on.map(function (on) { return '<' + on + '>' }).join(' o ') : 'Va en un elemento con contenido propio'
		return [mark.attribute + ' no puede ir en <' + tag + '>.', where + '; donde no lo hay, usa <' + mark.mark + '>.']
	}

	//MarkRules::attributeMarkClash(): una lista o una ficha que además lleva una marca que sustituye al elemento.
	function attributeMarkClash(mark, attrs) {
		var isList = Object.prototype.hasOwnProperty.call(attrs, 'data-pcs-list')
		if (!isList && !Object.prototype.hasOwnProperty.call(attrs, RECORD_ATTRIBUTE)) {
			return null
		}
		return ['Un elemento no puede llevar ' + mark.attribute + ' y ' + (isList ? 'data-pcs-list' : RECORD_ATTRIBUTE) + ' a la vez.', 'Pon ' + (isList ? 'la lista' : 'la ficha') + ' en un elemento de dentro o de fuera.']
	}

	//Los blancos que quita trim() en PHP: un espacio duro no es un blanco.
	function isBlank(value) {
		return /^[ \t\n\r\0\x0B]*$/.test(value)
	}

	//MarkRules::replacedAttributes(): los atributos del elemento que pone la marca en su lugar (el href con data-pcs-link).
	function replacedAttributes(node, marks, rules) {
		var mark = marks.filter(function (each) {
			return !each.keep && Object.prototype.hasOwnProperty.call(node.attrs, each.attribute) && attributeMarkProblem(each, node.tag, rules) === null
		})[0]
		var own = mark ? Object.keys(mark.others).map(function (written) { return mark.others[written] }) : []
		return mark ? ((rules.attributeMarks.replaces || {})[node.tag] || []).filter(function (name) { return own.indexOf(name) === -1 }) : []
	}

	function setAttribute(node, name, value) {
		if (!Object.prototype.hasOwnProperty.call(node.attrs, name)) {
			node.attrList.push(name)
		}
		node.attrs[name] = value
	}

	function removeAttribute(node, name) {
		delete node.attrs[name]
		node.attrList = node.attrList.filter(function (each) { return each !== name })
	}

	//Un elemento con marcas por atributo pasa a la marca de siempre, como Compiler::translateAttributeMarks(): la que lo
	//sustituye le cambia la etiqueta (written guarda la suya) y la que lo deja («keep») envuelve su contenido.
	function translateNode(node, marks, rules, problem) {
		var found = []
		var replacing = null
		marks.forEach(function (mark) {
			if (!Object.prototype.hasOwnProperty.call(node.attrs, mark.attribute)) {
				return
			}
			var misplaced = attributeMarkProblem(mark, node.tag, rules)
			if (misplaced) {
				problem(node, misplaced[0], misplaced[1])
				return
			}
			if (!mark.keep && replacing) {
				problem(node, 'Un elemento no puede llevar ' + replacing.mark.attribute + ' y ' + mark.attribute + ' a la vez.', 'Deja uno de los dos: cada uno pone su propio elemento.')
				return
			}
			var one = { mark: mark, attrs: {} }
			one.attrs[mark.value] = node.attrs[mark.attribute]
			Object.keys(mark.others).forEach(function (written) {
				if (Object.prototype.hasOwnProperty.call(node.attrs, written)) {
					one.attrs[mark.others[written]] = node.attrs[written]
				}
			})
			found.push(one)
			replacing = mark.keep ? replacing : one
		})
		var replaced = replacedAttributes(node, marks, rules)
		found.forEach(function (one) {
			[one.mark.attribute].concat(Object.keys(one.mark.others)).forEach(function (written) {
				removeAttribute(node, written)
			})
		})
		var clash = replacing && attributeMarkClash(replacing.mark, node.attrs)
		if (clash) {
			//Se queda en lista o ficha, para que lo suyo se siga comprobando.
			problem(node, clash[0], clash[1])
			replaced.forEach(function (name) {
				removeAttribute(node, name)
			})
			replacing = null
		}
		found.forEach(function (one) {
			if (!one.mark.keep) {
				return
			}
			var inner = { tag: one.mark.mark, attrs: one.attrs, attrList: Object.keys(one.attrs), children: node.children, parent: node, line: node.line, isAttribute: true }
			inner.children.forEach(function (child) {
				child.parent = inner
			})
			node.children = [inner]
		})
		if (replacing) {
			node.written = node.tag
			node.isAttribute = true
			node.tag = replacing.mark.mark
			replaced.forEach(function (name) {
				removeAttribute(node, name)
			})
			Object.keys(replacing.attrs).forEach(function (name) {
				setAttribute(node, name, replacing.attrs[name])
			})
		}
	}

	//Todas las de una página, menos las de dentro de una <template>, que no se resuelven: problem(nodo, qué, qué hacer). Lo que
	//hay por encima de cada elemento (above) cambia con las etiquetas y se vuelve a anotar.
	function translateMarks(tree, rules, problem) {
		var marks = attributeMarksOf(rules)
		if (marks.length === 0) {
			return
		}
		var pending = tree.children.slice().reverse()
		while (pending.length) {
			var node = pending.pop()
			node.above = node.parent.below
			if (!node.children) {
				continue
			}
			if (closest(node, 'template')) {
				marks.forEach(function (mark) {
					if (Object.prototype.hasOwnProperty.call(node.attrs, mark.attribute)) {
						problem(node, 'Dentro de una <template> no van marcas: ' + mark.attribute + ' no se resolvería en el sitio real.', 'Sácala de la <template>; dentro solo van HTML y {{campos}}.')
					}
				})
			} else {
				translateNode(node, marks, rules, problem)
			}
			node.below = belowOf(node)
			for (var index = node.children.length - 1; index >= 0; index--) {
				pending.push(node.children[index])
			}
		}
	}

	//Los data-pcs-* que existen, cada uno con los que tiene que llevar al lado, como MarkRules::knownAttributes(); null con unas
	//reglas viejas, que no los dicen.
	function knownAttributes(rules) {
		if (!rules.attributeMarks || !rules.lists) {
			return null
		}
		var known = {}
		var alone = reservedAttributes(rules)
		attributeMarksOf(rules).forEach(function (mark) {
			alone.push(mark.attribute)
			Object.keys(mark.others).forEach(function (written) {
				known[written] = (known[written] || []).concat(mark.attribute)
			})
		})
		Object.keys(rules.marks).forEach(function (mark) {
			alone = alone.concat(Object.keys(rules.marks[mark].attributes || {}).filter(function (name) { return name.indexOf('data-pcs-') === 0 }))
		})
		alone.forEach(function (name) {
			known[name] = []
		})
		return known
	}

	function decodeEntities(value) {
		return value.replace(/&(amp|lt|gt|quot|#39|apos);/g, function (all, name) {
			return { amp: '&', lt: '<', gt: '>', quot: '"', '#39': "'", apos: "'" }[name]
		})
	}

	//─── Lo que finge, las URL ajenas y los bloques copiados (ADR 0087, puntos 4, 8 y 10). Las dos últimas, igual que
	//SiteLint.php en la importación: misma lista (rules.json), mismo recorrido por texto y blancos solo ASCII.
	var BUTTON_CLASSES = ['btn', 'button', 'w-button']
	var FIELD_CLASS = /^(search|field|input)(-|$)/i
	var INTERACTIVE = ['a', 'button', 'input', 'select', 'textarea', 'pcs-link', 'pcs-form', 'form', 'iframe', 'details', 'label']
	var IMAGE = /\.(jpe?g|png|gif|webp|avif)$/i
	var PART_PATH_NOTE = ' (en una parte, las rutas se escriben como desde site/, porque la parte se pinta dentro de la página)'
	var LINT_URL_ATTRIBUTES = ['src', 'href', 'srcset', 'data-srcset', 'poster', 'data-src', 'data-bg', 'data-background', 'action', 'formaction']
	//Los que reescribe el compilador (Compiler::URL_ATTRIBUTES), y de ellos, SiteLint::PAGES_FILE_ATTRIBUTES.
	var PAGE_URL_ATTRIBUTES = ['src', 'href', 'poster', 'data-src', 'srcset', 'data-srcset']
	var PAGES_FILE_ATTRIBUTES = ['poster', 'data-src', 'srcset', 'data-srcset']
	var RESOURCE_RELS = ['stylesheet', 'preload', 'modulepreload', 'prefetch', 'icon', 'apple-touch-icon', 'manifest']
	var SCRIPT_TYPES = ['', 'text/javascript', 'application/javascript', 'module']
	var NAMESPACE_HOSTS = ['www.w3.org']
	var BLANK = /[\t\n\f\r ]+/g
	var TEXT_URL = /[`'"(][\t\n\f\r ]*((?:https?:)?\/\/(?:localhost|\d{1,3}(?:\.\d{1,3}){3}|[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,})(?::\d+)?[^\t\n\f\r '"`()<>]*)/g
	var STYLE_URL = /url\([\t\n\f\r ]*['"]?((?:https?:)?\/\/[^'")\t\n\f\r ]+)/gi
	var BLOCK_MINIMUM = 300
	var BLOCK_PAGES = 3

	//No finge lo que maneja un JavaScript: lleva un data-pcs- (el kit) o un prefijo del proyecto (SiteContract::handleAttributes).
	//Los de keeping, no: su marca deja el elemento como está (data-pcs-text).
	function isHandled(node, handled, keeping) {
		return Object.keys(node.attrs || {}).some(function (name) {
			return keeping.indexOf(name) === -1 && ['data-pcs-'].concat(handled).some(function (prefix) {
				return name.indexOf(prefix) === 0
			})
		})
	}

	//Lo mismo que SiteLint::fakes(): enlaces sin destino, imágenes sin alt, formularios que no envían, botones y campos que
	//solo son un dibujo, y un elemento interactivo dentro de un enlace, una vez y por el enlace más cercano.
	function lintFakes(path, tree, report, handled, keeping) {
		//De cada elemento: su enlace más cercano, lo que se pulsa dentro de él y si contiene un campo de verdad. Una pasada:
		//buscarlo desde cada uno crecería con el cuadrado de la página.
		var nodes = []
		var linkOf = new Map()
		var insideLink = new Map()
		var hasField = new Set()
		var hasFilter = new Set()
		walk(tree, function (node) {
			if (!node.attrs) {
				return
			}
			nodes.push(node)
			var link = node.parent.tag === 'a' || node.parent.tag === 'pcs-link' ? node.parent : linkOf.get(node.parent)
			if (link) {
				linkOf.set(node, link)
				if (INTERACTIVE.indexOf(node.tag) !== -1) {
					insideLink.set(link, insideLink.get(link) || [])
					insideLink.get(link).push(node)
				}
			}
		})
		for (var last = nodes.length - 1; last >= 0; last--) {
			if (hasField.has(nodes[last]) || ['input', 'select', 'textarea'].indexOf(nodes[last].tag) !== -1) {
				hasField.add(nodes[last].parent)
			}
			if (hasFilter.has(nodes[last]) || 'data-pcs-filter' in nodes[last].attrs) {
				hasFilter.add(nodes[last].parent)
			}
		}
		nodes.forEach(function (node) {
			var classes = (node.attrs['class'] || '').toLowerCase().split(/\s+/).filter(Boolean)
			var handledHere = isHandled(node, handled || [], keeping || [])
				; (insideLink.get(node) || []).forEach(function (inner) {
					report('aviso', path, inner.line, 'Hay un <' + inner.tag + '> dentro de un enlace: un enlace no puede llevar dentro otro elemento que se pulse.', 'Sácalo del enlace, o quita uno de los dos.')
				})
			if (node.tag === 'a') {
				var href = node.attrs.href
				if (href === undefined) {
					//Un <a id> o <a name> sin href es un ancla de destino, no un enlace.
					if (!handledHere && !('id' in node.attrs) && !('name' in node.attrs)) {
						report('aviso', path, node.line, 'Un enlace sin href no lleva a ninguna parte.', 'Ponle su destino (otra página, una sección con #id o una dirección), o usa <button> si es una acción.')
					}
				} else if (!handledHere && /^(#?|javascript:.*)$/i.test(href.replace(/\s+/g, ''))) {
					report('aviso', path, node.line, 'Un enlace finge: href="' + href.trim() + '" no lleva a ninguna parte.', 'Ponle su destino de verdad (otra página, una sección con #id o una dirección), o usa <button> si es una acción.')
				}
			} else if (node.tag === 'img' && !('alt' in node.attrs)) {
				report('aviso', path, node.line, 'Una imagen sin alt.', 'Ponle un alt que diga qué muestra, o alt="" si es solo adorno.')
			} else if (node.tag === 'form') {
				var action = node.attrs.action
				//Sin action, el JavaScript de las listas aplica los filtros en vez de enviarlo; con «#» no lo toca y finge.
				var isFilters = hasFilter.has(node) && (action || '').trim() === ''
				if (!closest(node, 'pcs-form') && !handledHere && !isFilters && (action === undefined || action.trim() === '' || action.trim() === '#')) {
					report('aviso', path, node.line, 'Un formulario que no envía a ninguna parte.', 'Envuélvelo en <pcs-form action="…"> con la acción que te dé el equipo del proyecto.')
				}
			} else if ((node.tag === 'div' || node.tag === 'span') && !handledHere) {
				//Con role="button" y tabindex ya es un botón accesible (los menús de Webflow): no finge.
				var fakeButton = (node.attrs.role || '').toLowerCase() === 'button' ? !('tabindex' in node.attrs) : classes.some(function (name) { return BUTTON_CLASSES.indexOf(name) !== -1 })
				if (fakeButton) {
					report('aviso', path, node.line, 'Un <' + node.tag + '> finge ser un botón.', 'Usa <button> para una acción o <a> con su destino para ir a otra página.')
				} else if (classes.some(function (name) { return FIELD_CLASS.test(name) })) {
					if (!hasField.has(node)) {
						report('aviso', path, node.line, 'Un <' + node.tag + '> parece un campo y no lo es.', 'Pon dentro un <input>, <select> o <textarea> de verdad (y su <label>).')
					}
				}
			}
		})
	}

	//Los comentarios, en blanco y con sus saltos (las líneas no se mueven): /* */ en CSS; en JS, además // fuera de cadenas
	//y de expresiones regulares (una / tras ( , = : [ ! & | ? { } ; o al empezar). Límite: no es un analizador de JS.
	function withoutComments(text, kind) {
		var out = ''
		var quote = ''
		var previous = ''
		var blank = function (piece) { return piece.replace(/[^\n]/g, ' ') }
		for (var i = 0; i < text.length; i++) {
			var ch = text[i]
			if (quote !== '') {
				out += ch
				if (ch === '\\') {
					out += i + 1 < text.length ? text[++i] : ''
				} else if (ch === quote) {
					quote = ''
				}
			} else if (ch === '"' || ch === "'" || (kind === 'js' && ch === '`')) {
				quote = ch
				out += ch
			} else if (kind === 'js' && ch === '/' && text[i + 1] !== '/' && text[i + 1] !== '*' && '(,=:[!&|?{};'.indexOf(previous) !== -1) {
				var inClass = false
				out += ch
				for (i++; i < text.length && text[i] !== '\n'; i++) {
					out += text[i]
					if (text[i] === '\\') {
						out += i + 1 < text.length ? text[++i] : ''
					} else if (text[i] === '[') {
						inClass = true
					} else if (text[i] === ']') {
						inClass = false
					} else if (text[i] === '/' && !inClass) {
						break
					}
				}
				previous = '/'
				continue
			} else if (ch === '/' && text[i + 1] === '*') {
				var close = text.indexOf('*/', i + 2)
				var stop = close === -1 ? text.length : close + 2
				out += blank(text.slice(i, stop))
				i = stop - 1
			} else if (kind === 'js' && ch === '/' && text[i + 1] === '/') {
				var newline = text.indexOf('\n', i)
				var end = newline === -1 ? text.length : newline
				out += blank(text.slice(i, end))
				i = end - 1
			} else {
				out += ch
			}
			if (!/[\t\n\f\r ]/.test(ch)) {
				previous = ch
			}
		}
		return out
	}

	function knownHostList(rules) {
		var known = []
		var groups = rules && rules.knownHosts && typeof rules.knownHosts === 'object' ? rules.knownHosts : {}
		Object.keys(groups).forEach(function (group) {
			(Array.isArray(groups[group]) ? groups[group] : []).forEach(function (host) {
				known.push(String(host).toLowerCase())
			})
		})
		return known
	}

	//URL absolutas a hosts fuera de la lista; path, el archivo del paquete con su nombre (exact: con el final de su ruta),
	//lo único que cuenta en la navegación. inputs: [{ file, text, kind }]; con rules, lo que pone una marca por atributo no cuenta.
	function externalUrls(inputs, knownHosts, packagePaths, rules) {
		var found = []
		var marks = attributeMarksOf(rules)
		//Un archivo solo puede ser el de una dirección si se llama como su último tramo.
		var byName = new Map()
		packagePaths.forEach(function (candidate) {
			var name = candidate.split('/').pop()
			byName.set(name, byName.get(name) || [])
			byName.get(name).push(candidate)
		})
		function consider(file, line, value, navigation) {
			var url = String(value).replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '')
			var match = /^(?:https?:)?\/\/([^/?#]*)([^?#]*)/i.exec(url)
			if (!match) {
				return
			}
			var host = match[1].replace(/^.*@/, '').replace(/:\d*$/, '').toLowerCase()
			if (host === '' || NAMESPACE_HOSTS.indexOf(host) !== -1 || knownHosts.indexOf(host) !== -1) {
				return
			}
			var urlPath = match[2]
			var last = urlPath.split('/').pop()
			var path = ''
			var exact = false
			if (last !== '') {
				; (byName.get(last) || []).forEach(function (candidate) {
					var tails = [candidate].concat(candidate.indexOf('assets/') === 0 ? [candidate.slice(7)] : [])
					//Exacta solo si coincide al menos una carpeta: «…/style.css» de otro dominio es solo el nombre.
					var isExact = tails.some(function (tail) { return tail.indexOf('/') !== -1 && urlPath.slice(-tail.length - 1) === '/' + tail })
					if (isExact && !exact) {
						path = candidate
						exact = true
					} else if (!exact && path === '') {
						path = candidate
					}
				})
			}
			if (path !== '' || !navigation) {
				found.push({ file: file, line: line, url: url, host: host, path: path, exact: exact })
			}
		}
		function scanText(file, text, firstLine, kind) {
			text = withoutComments(text, kind)
			var lineAt = lineFinder(text)
			var match
			TEXT_URL.lastIndex = 0
			while ((match = TEXT_URL.exec(text))) {
				consider(file, firstLine + lineAt(match.index) - 1, match[1], false)
			}
		}
		inputs.forEach(function (input) {
			if (input.kind !== 'html') {
				scanText(input.file, input.text, 1, input.kind)
				return
			}
			walk(parseHtml(input.text), function (node) {
				if (node.tag === '#text') {
					var parent = node.parent
					if (node.raw && parent && (parent.tag === 'style' || parent.tag === 'script' && !('src' in parent.attrs) && SCRIPT_TYPES.indexOf((parent.attrs.type || '').trim().toLowerCase()) !== -1)) {
						scanText(input.file, node.text, node.line, parent.tag === 'style' ? 'css' : 'js')
					}
					return
				}
				var rels = (node.attrs.rel || '').toLowerCase().split(/\s+/)
				var navigation = node.tag === 'a' || node.tag === 'link' && !rels.some(function (rel) { return RESOURCE_RELS.indexOf(rel) !== -1 })
				var replaced = marks.length ? replacedAttributes(node, marks, rules) : []
				LINT_URL_ATTRIBUTES.forEach(function (name) {
					if (!(name in node.attrs) || replaced.indexOf(name) !== -1) {
						return
					}
					var values = name === 'srcset' || name === 'data-srcset' ? node.attrs[name].split(',').map(function (candidate) { return candidate.replace(/^[\t\n\f\r ]+/, '').split(/[\t\n\f\r ]+/)[0] }) : [node.attrs[name]]
					values.forEach(function (value) {
						consider(input.file, node.line, value, navigation && name === 'href')
					})
				})
				if ('style' in node.attrs) {
					var match
					STYLE_URL.lastIndex = 0
					while ((match = STYLE_URL.exec(node.attrs.style))) {
						consider(input.file, node.line, match[1], false)
					}
				}
			})
		})
		return found
	}

	//Bloques de 300+ caracteres sin blancos, idénticos en 3+ páginas y fuera de <pcs-part>: uno por bloque, el más externo,
	//en la primera página. Recorrido propio por texto, el mismo de SiteLint.php. pages: { 'site/x.html': texto }.
	function repeatedBlocks(pages) {
		//Contenido de un elemento (su texto sin blancos, con cada hijo cambiado por « número ») => su número: así cada carácter
		//se guarda una vez, aunque lo contengan mil elementos.
		var numbers = new Map()
		var perPage = {}
		var pagesOf = []
		Object.keys(pages).sort().forEach(function (file) {
			perPage[file] = blocksOf(pages[file], numbers)
			var seen = new Set()
			perPage[file].forEach(function (element) {
				if (element.block !== null && !seen.has(element.block)) {
					seen.add(element.block)
					pagesOf[element.block] = pagesOf[element.block] || []
					pagesOf[element.block].push(file)
				}
			})
		})
		var result = []
		var reported = new Set()
		function qualifies(element) {
			return element.block !== null && pagesOf[element.block].length >= BLOCK_PAGES
		}
		Object.keys(perPage).sort().forEach(function (file) {
			perPage[file].forEach(function (element) {
				//Si algún elemento que lo contiene ya cuenta: se hereda del padre, que va antes.
				element.covered = element.parent !== null && (element.parent.covered || qualifies(element.parent))
				if (element.covered || !qualifies(element) || reported.has(element.block)) {
					return
				}
				reported.add(element.block)
				result.push({ file: file, line: element.line, pages: pagesOf[element.block].slice() })
			})
		})
		return result
	}

	//Los elementos de una página para repeatedBlocks(), en orden: el número de su contenido (null si no cuenta), su padre y
	//su línea. Lo mismo que SiteLint::blocksOf().
	function blocksOf(text, numbers) {
		var lineAt = lineFinder(text)
		var elements = []
		var stack = []
		var open = new Map()
		var dead = new Set()
		var position = 0
		//Hasta dónde se ha guardado ya el texto.
		var kept = 0
		function keepText(to) {
			if (stack.length) {
				var piece = text.slice(kept, to).replace(BLANK, '')
				stack[stack.length - 1].content += piece
				stack[stack.length - 1].length += Array.from(piece).length
			}
			kept = to
		}
		while (position < text.length) {
			var lt = text.indexOf('<', position)
			if (lt === -1) {
				break
			}
			if (text.startsWith('<!--', lt)) {
				var endComment = text.indexOf('-->', lt + 4)
				position = endComment === -1 ? text.length : endComment + 3
				continue
			}
			if (text.startsWith('<!', lt) || text.startsWith('<?', lt)) {
				var endDecl = text.indexOf('>', lt)
				position = endDecl === -1 ? text.length : endDecl + 1
				continue
			}
			var match = tagAt(text, lt, dead)
			if (!match) {
				position = lt + 1
				continue
			}
			var tag = match[2].toLowerCase()
			var isClosing = match[1] === '/'
			position = lt + match[0].length
			if (isClosing ? !open.get(tag) : VOID.indexOf(tag) !== -1 || match[4] === '/' && tag.indexOf('-') === -1) {
				continue
			}
			keepText(isClosing ? position : lt)
			if (!isClosing) {
				var parent = stack.length ? stack[stack.length - 1].element : null
				var element = { block: null, parent: parent, line: lineAt(lt), inPart: tag === 'pcs-part' || parent !== null && parent.inPart }
				elements.push(element)
				stack.push({ element: element, tag: tag, content: '', length: 0 })
				open.set(tag, (open.get(tag) || 0) + 1)
				if (RAW.indexOf(tag) === -1) {
					continue
				}
				//El cierre se busca sin pasar el texto a minúsculas: toLowerCase() cambia longitudes (İ) y desplaza.
				var closing = new RegExp('</' + tag, 'gi')
				closing.lastIndex = position
				var found = closing.exec(text)
				var closeEnd = found ? text.indexOf('>', found.index) : -1
				if (closeEnd === -1) {
					break
				}
				position = closeEnd + 1
				keepText(position)
			}
			//Lo que quedó abierto dentro es texto de quien se cierra.
			var inner = []
			var size = 0
			do {
				var closed = stack.pop()
				open.set(closed.tag, open.get(closed.tag) - 1)
				inner.push(closed.content)
				size += closed.length
			} while (closed.tag !== tag)
			var content = inner.reverse().join('')
			if (!numbers.has(content)) {
				numbers.set(content, numbers.size)
			}
			if (size >= BLOCK_MINIMUM && !closed.element.inPart && ['html', 'head', 'body'].indexOf(tag) === -1) {
				closed.element.block = numbers.get(content)
			}
			if (stack.length) {
				stack[stack.length - 1].content += ' ' + numbers.get(content) + ' '
				stack[stack.length - 1].length += size
			}
		}
		return elements
	}

	//En orden de documento. Con una pila y no con llamadas: el diseñador decide lo hondo que es el árbol.
	function walk(node, visit, inTemplate) {
		var stack = [{ children: node.children, next: 0, inTemplate: inTemplate }]
		while (stack.length) {
			var top = stack[stack.length - 1]
			if (top.next === top.children.length) {
				stack.pop()
				continue
			}
			var child = top.children[top.next++]
			visit(child, top.inTemplate)
			if (child.children && child.children.length) {
				stack.push({ children: child.children, next: 0, inTemplate: top.inTemplate || child.tag === 'template' })
			}
		}
	}

	//De una pasada, lo que lleva dentro cada elemento a cualquier profundidad: closesNoscript, un «</noscript» en él;
	//linksToRecord, un {{url}} en sus comentarios o en lo de dentro (no en sus atributos); hasSearchInput, el campo de buscar.
	function markContents(tree, searchInput) {
		var closing = /<\/noscript/i
		var field = /\{\{\s*[@!]?url\s*\}\}/
		var nodes = []
		walk(tree, function (node) {
			nodes.push(node)
		})
		for (var index = nodes.length - 1; index >= 0; index--) {
			var node = nodes[index]
			var texts = node.tag === '#text' ? [node.text] : node.attrList.map(function (name) { return node.attrs[name] })
			var comments = (node.comments || []).map(function (comment) { return comment.text })
			node.closesNoscript = node.closesNoscript === true || texts.concat(comments).some(function (text) { return closing.test(text) })
			node.linksToRecord = node.linksToRecord === true || comments.some(function (text) { return field.test(text) })
			if (node.closesNoscript) {
				node.parent.closesNoscript = true
			}
			if (node.linksToRecord || texts.some(function (text) { return field.test(text) })) {
				node.parent.linksToRecord = true
			}
			if (node.hasSearchInput || node.tag === 'input' && node.attrs.name === searchInput) {
				node.parent.hasSearchInput = true
			}
		}
	}

	//Lo mismo que Compiler::isUnsafeFieldAttribute(): el href de MathML, <meta http-equiv=refresh> y las animaciones SVG.
	var ANIMATION_ELEMENTS = ['set', 'animate', 'animatetransform', 'animatemotion']
	var ANIMATION_VALUE_ATTRIBUTES = ['to', 'from', 'values', 'by']

	function unsafeElsewhere(node, attribute) {
		if (node.tag === 'annotation-xml') {
			return true
		}
		if (attribute === 'content' && node.tag === 'meta' && (node.attrs['http-equiv'] || '').trim().toLowerCase() === 'refresh') {
			return true
		}
		if (ANIMATION_VALUE_ATTRIBUTES.indexOf(attribute) !== -1 && ANIMATION_ELEMENTS.indexOf(node.tag) !== -1) {
			return true
		}
		return (attribute === 'href' || attribute === 'xlink:href') && (node.tag === 'math' || closest(node, 'math') !== null)
	}

	//El <svg> o <math> que contiene a node, o '': como Compiler::insideSvgOrMath(), también por un foreignObject o el
	//texto de MathML.
	function foreignOf(node) {
		return node.above.foreign
	}

	//El elemento de RAW_CONTEXT_ELEMENTS que es o contiene a node, o ''.
	function rawContextOf(node) {
		return RAW_CONTEXT_ELEMENTS.indexOf(node.tag) !== -1 ? node.tag : node.above.raw
	}

	//El más cercano de los de ABOVE; de otra etiqueta no se guarda.
	function closest(node, tag) {
		return node.above[tag] || null
	}

	function textOf(node) {
		if (node.tag === '#text') {
			return node.text
		}
		return (node.children || []).map(textOf).join('')
	}

	//──── Los datos de ejemplo: data/<recurso>.js se ejecuta con una ventana de mentira, sin tocar la página ────
	function evaluateData(text) {
		var fake = { PCS_DATA: {} }
		new Function('window', 'document', 'globalThis', '"use strict";\n' + text)(fake, undefined, fake)
		return fake.PCS_DATA || {}
	}

	function evaluateParts(text) {
		var fake = {}
		new Function('window', 'document', 'globalThis', '"use strict";\n' + text)(fake, undefined, fake)
		return fake
	}

	function quote(value) {
		return JSON.stringify(value)
	}

	//──── Lo generado: siempre igual para la misma carpeta, para que volver a comprobar no cambie nada ────
	//Escrito como lo deja bin/formatear (tabuladores, listas en una línea): regenerar no cambia el archivo del repositorio.
	function literal(value, depth) {
		if (Array.isArray(value)) {
			return '[' + value.map(function (item) {
				return literal(item, depth)
			}).join(', ') + ']'
		}
		if (value && typeof value === 'object') {
			var keys = Object.keys(value)
			if (keys.length === 0) {
				return '{}'
			}
			var inner = '\t'.repeat(depth + 1)
			return '{\n' + keys.map(function (key) {
				return inner + quote(key) + ': ' + literal(value[key], depth + 1)
			}).join(',\n') + '\n' + '\t'.repeat(depth) + '}'
		}
		return quote(value)
	}

	function buildRulesJs(rules) {
		return '/* Generado desde pcs/rules.json por CHECK.html (o por la exportación). No se edita a mano. */\n' + 'window.PCS_RULES = ' + literal(rules, 0) + '\n'
	}

	//PCS_RESOURCES, los recursos con data/<r>.js: la vista previa los carga en <head>, antes que los scripts del diseñador.
	//PCS_RECORDS, { recurso: página } de las fichas, con las claves ordenadas: los mismos bytes que DesignerKit::partsScript().
	function buildPartsJs(parts, pages, formatVersion, resources, records) {
		var names = Object.keys(parts).sort()
		var lines = ['/* Generado por CHECK.html desde la carpeta parts/. No se edita a mano: se cambia parts/<nombre>.html y se vuelve a comprobar. */']
		lines.push('window.PCS_PARTS = {')
		names.forEach(function (name, index) {
			lines.push('\t' + quote(name) + ': ' + quote(parts[name]) + (index < names.length - 1 ? ',' : ''))
		})
		lines.push('}')
		lines.push('window.PCS_PAGES = ' + literal(pages.slice().sort(), 0))
		lines.push('window.PCS_RESOURCES = ' + literal((resources || []).slice().sort(), 0))
		var sortedRecords = {}
		Object.keys(records || {}).sort().forEach(function (resource) {
			sortedRecords[resource] = records[resource]
		})
		lines.push('window.PCS_RECORDS = ' + literal(sortedRecords, 0))
		lines.push('window.PCS_PARTS_INFO = { "formatVersion": ' + quote(formatVersion) + ' }')
		return lines.join('\n') + '\n'
	}

	function fingerprints(files) {
		var result = {}
		Object.keys(files)
			.sort()
			.forEach(function (path) {
				if (path.indexOf(SITE) !== 0 || HIDDEN.test(path.slice(SITE.length))) {
					return
				}
				var file = files[path]
				result[path] = sha256(file.bytes || utf8(file.text || ''))
			})
		return result
	}

	//MarkRules::isWideEncoded(): una página o una parte en UTF-16 o UTF-32. La marca de orden de bytes solo está en los bytes.
	function isWide(file) {
		var bytes = file.bytes || []
		var text = file.text || ''
		if (bytes[0] === 0xFF && bytes[1] === 0xFE || bytes[0] === 0xFE && bytes[1] === 0xFF) {
			return true
		}
		return text.indexOf('\0') !== -1 && /<\x00(?:\x00\x00|[a-z/!]\x00)|\x00<\x00[a-z/!]|\x00\x00\x00<|^(?:[^\x00]\x00){2}|^(?:\x00[^\x00]){2}|^[^\x00]\x00\x00\x00|^\x00\x00/i.test(text)
	}

	//Las marcas abiertas una dentro de otra que se pueden pintar: CompiledView::MAX_OPENED.
	var MAX_OPENED = 512

	//Lo que ocupa una página si las reglas no traen pageMaxBytes: MarkRules::PAGE_MAX_BYTES.
	var PAGE_MAX_BYTES = 2097152

	function sizeOf(file) {
		return file.bytes ? file.bytes.length : typeof file.size === 'number' ? file.size : utf8(file.text || '').length
	}

	function run(inputFiles, givenRules) {
		var problems = []
		var files = {}
		Object.keys(inputFiles).forEach(function (path) {
			files[path.replace(/\\/g, '/').replace(/^\.\//, '')] = inputFiles[path]
		})

		function report(level, file, line, what, fix) {
			problems.push({ level: level, file: file, line: line || 0, message: what, fix: fix || '' })
		}

		var rules = givenRules
		if (!rules && files[RULES_FILE]) {
			try {
				rules = JSON.parse(files[RULES_FILE].text)
			} catch (error) {
				report('error', RULES_FILE, 0, 'El archivo de reglas está dañado.', 'No se toca la carpeta site/.pcs/: vuelve a pedir el paquete.')
			}
		}
		if (!rules || !rules.marks) {
			report('error', RULES_FILE, 0, 'No encuentro las reglas de las marcas.', 'Elige la carpeta del paquete entera (la que tiene CHECK.html y la carpeta site/).')
			return { problems: problems, generated: {}, changed: [] }
		}
		//Una página enorme no se mira, y las demás tampoco: lo mismo que MarkRules::oversizedPages() en la importación.
		var pageLimit = Number(rules.pageMaxBytes) > 0 ? Number(rules.pageMaxBytes) : PAGE_MAX_BYTES
		Object.keys(files).sort().forEach(function (path) {
			if (path.indexOf(SITE) === 0 && /\.html?$/i.test(path) && !HIDDEN.test(path.slice(SITE.length)) && sizeOf(files[path]) > pageLimit) {
				report('error', path, 0, 'Esta página pasa de ' + Math.round(pageLimit / 1048576 * 10) / 10 + ' MB.', 'Saca de ella lo que va en site/assets/: imágenes, estilos o scripts escritos dentro del HTML.')
			}
		})
		if (problems.length) {
			return { problems: problems, generated: {}, changed: [] }
		}
		//No se pueden leer: se dice y lo demás las ve vacías.
		var unreadable = {}
		Object.keys(files).sort().forEach(function (path) {
			var isPart = /^site\/parts\/[^/]+\.html$/i.test(path)
			if ((isPart || /^site\/([^/]+|pages\/[^/]+\/.+)\.html$/i.test(path)) && !HIDDEN.test(path.slice(SITE.length)) && isWide(files[path])) {
				report('error', path, 0, (isPart ? 'Esta parte' : 'Esta página') + ' está guardada en UTF-16 o UTF-32, y el sitio solo lee UTF-8: no se vería.', 'Guárdala como UTF-8 (en tu editor, «Guardar con codificación»).')
				unreadable[path] = true
				files[path] = { bytes: files[path].bytes, size: files[path].size, text: '' }
			}
		})
		var namePattern = new RegExp(rules.namePattern)
		var pagePattern = new RegExp(rules.pagePattern || rules.namePattern)
		var fieldPattern = new RegExp(rules.fieldPattern)
		var markNames = Object.keys(rules.marks)
		//Las listas por atributo (rules.json, `lists`); con unas reglas viejas sin la sección, sus nombres de siempre.
		var lists = rules.lists ? { attribute: 'data-pcs-list', attributes: rules.lists.attributes || {}, empty: rules.lists.empty, initial: rules.lists.initial || 'data-pcs-initial', more: rules.lists.more, loading: rules.lists.loading || 'data-pcs-loading', error: rules.lists.error || 'data-pcs-error', search: rules.lists.search, searchInput: rules.lists.searchInput, filter: rules.lists.filter || 'data-pcs-filter', options: rules.lists.options || 'data-pcs-options' } : { attribute: 'data-pcs-list', attributes: {}, empty: 'data-pcs-empty', initial: 'data-pcs-initial', more: 'data-pcs-more', loading: 'data-pcs-loading', error: 'data-pcs-error', search: 'data-pcs-search', searchInput: 'q', filter: 'data-pcs-filter', options: 'data-pcs-options' }
		//Si las reglas declaran atributos comunes (class, id, data-*…), valen en cualquier marca; si no, ninguno.
		var globalAttributes = Array.isArray(rules.globalAttributes) ? rules.globalAttributes : []
		function isGlobalAttribute(name) {
			return globalAttributes.some(function (allowed) {
				return allowed.slice(-1) === '*' ? name.indexOf(allowed.slice(0, -1)) === 0 : name === allowed
			})
		}

		//El nombre de la página de un archivo («about», «servicios/riego») o null si no es una página; como PublicSite::pageFiles().
		function pageOf(path) {
			var root = /^site\/([^/]+)\.html$/i.exec(path)
			if (root) {
				return root[1]
			}
			var nested = /^site\/pages\/([^/]+\/.+)\.html$/.exec(path)
			return nested && pagePattern.test(nested[1]) && nested[1].length <= NESTED_NAME_LENGTH && !/\/index$/.test(nested[1]) ? nested[1] : null
		}

		//La carpeta desde la que se escriben las rutas de un archivo, relativa a site/; las de una parte, desde site/.
		function directoryOf(path) {
			return /^site\/pages\//.test(path) ? path.slice(SITE.length, path.lastIndexOf('/') + 1) : ''
		}

		//Lo mal puesto en site/pages/, con los textos de SiteImporter::nestedPageProblem().
		function checkNested(path) {
			var page = path.slice((SITE + 'pages/').length).replace(/\.html$/, '')
			var segments = page.split('/')
			if (segments.length === 1) {
				report('error', path, 0, 'Las páginas de un solo nivel van en la raíz de site/.', 'Muévela a site/' + page + '.html.')
			} else if (segments[segments.length - 1].toLowerCase() === 'index') {
				report('error', path, 0, 'La portada de un tema no va dentro de su carpeta.', 'Es la página site/' + pagePath(segments.slice(0, -1).join('/')) + '.')
			} else if (segments.length > PAGE_LEVELS) {
				report('error', path, 0, 'Esta página está en demasiadas carpetas, una dentro de otra.', 'Como mucho, ' + PAGE_LEVELS + ' niveles contando la página: site/pages/a/b/c/pagina.html.')
			} else if (!pagePattern.test(page)) {
				report('error', path, 0, 'El nombre de la página o de una de sus carpetas no vale.', 'Usa solo minúsculas, números y guiones (por ejemplo «servicios/sobre-nosotros.html») y cambia sus enlaces.')
			} else if (page.length > NESTED_NAME_LENGTH) {
				report('error', path, 0, 'El nombre de esta página, con sus carpetas, es demasiado largo.', 'Como mucho, ' + NESTED_NAME_LENGTH + ' caracteres entre todos los tramos.')
			}
		}

		var pages = []
		var parts = {}
		Object.keys(files).forEach(function (path) {
			var page = /^site\/([^/]+)\.html$/i.exec(path)
			var part = /^site\/parts\/([^/]+)\.html$/i.exec(path)
			if (page) {
				if (!namePattern.test(page[1])) {
					report('error', path, 0, 'El nombre de la página «' + page[1] + '» no vale.', 'Renómbrala solo con minúsculas, números y guiones (por ejemplo, «sobre-nosotros.html»).')
				}
				pages.push(page[1])
			} else if (part) {
				if (!namePattern.test(part[1])) {
					report('error', path, 0, 'El nombre de la parte «' + part[1] + '» no vale.', 'Renómbrala solo con minúsculas, números y guiones (por ejemplo, «menu-principal.html»).')
				}
				parts[part[1]] = files[path].text
			} else if (/^site\/parts\/.+\/.+\.html$/i.test(path)) {
				report('aviso', path, 0, 'Las partes van sueltas en site/parts/, no en subcarpetas.', 'Muévela directamente a site/parts/.')
			} else if (HIDDEN.test(path.slice(SITE.length))) {
				//Lo oculto (._x.html de un Mac) no se importa ni se comprueba: decir dónde moverlo sería falso.
				return
			} else if (/^site\/pages\/.+\.[hH][tT][mM][lL]$/.test(path)) {
				checkNested(path)
				if (pageOf(path) !== null) {
					pages.push(pageOf(path))
				}
			} else if (/^site\/(?!assets\/|data\/|parts\/).+\/[^/]+\.[hH][tT][mM][lL]$/.test(path)) {
				report('aviso', path, 0, 'Esta página no se publicará: no está en la raíz de site/ ni en site/pages/.', 'Muévela a site/ o, si va dentro de un tema, a site/pages/<tema>/.')
			}
		})
		if (pages.length === 0) {
			report('error', 'site/', 0, 'No hay ninguna página en site/.', 'Comprueba que elegiste la carpeta del paquete (la que tiene CHECK.html) y que tus páginas están en site/ con extensión .html.')
		} else if (pages.every(function (page) { return page.indexOf('/') !== -1 })) {
			report('error', 'site/', 0, 'No hay ninguna página en la raíz de site/.', 'En site/pages/ van las que cuelgan de un tema; la portada, site/index.html, va en la raíz, y sin ninguna página ahí no se recibe el paquete.')
		}

		var data = {}
		//Un recurso con datos de ejemplo: «constructor» o «__proto__» no lo son aunque data los herede.
		function hasData(resource) {
			return Object.prototype.hasOwnProperty.call(data, resource)
		}
		var examples = {}
		var paginated = {}
		var needsText = {}
		var filters = {}
		//El buscador de todo el sitio: sus filas llevan a páginas y a registros de otros recursos. Un «search» del proyecto que da
		//filas sin texto es un recurso como los demás.
		function isSearcher(resource) {
			return resource === 'search' && needsText[resource] === true
		}
		function examplesOf(resource, field) {
			return examples[resource].map(function (item) {
				var value = item && item[field] !== undefined && item[field] !== null ? item[field] : (data[resource][field] || {}).example
				return value === undefined || value === null ? '' : String(value)
			})
		}
		Object.keys(files).forEach(function (path) {
			var match = /^site\/data\/([^/]+)\.js$/i.exec(path)
			if (!match) {
				return
			}
			var resource = match[1]
			var loaded
			try {
				loaded = evaluateData(files[path].text)
			} catch (error) {
				report('error', path, 0, 'Los datos de ejemplo tienen un error de escritura: ' + error.message + '.', 'Si lo tocaste, deshaz el cambio; si no, pide el archivo de nuevo.')
				return
			}
			var set = loaded[resource]
			if (!set || typeof set !== 'object') {
				report('error', path, 0, 'Este archivo no define los datos de «' + resource + '».', 'El archivo site/data/' + resource + '.js debe empezar por window.PCS_DATA[\'' + resource + '\'] = {…}.')
				return
			}
			var fields = set.fields && typeof set.fields === 'object' ? set.fields : {}
			Object.keys(fields).forEach(function (field) {
				if (!fieldPattern.test(field)) {
					report('error', path, 0, 'El campo «' + field + '» tiene un nombre que no vale.', 'Usa letras, números y guion bajo, empezando por una letra.')
				}
			})
				; (Array.isArray(set.items) ? set.items : []).forEach(function (item, index) {
					Object.keys(item || {}).forEach(function (key) {
						if (!Object.prototype.hasOwnProperty.call(fields, key)) {
							report('aviso', path, 0, 'El ejemplo n.º ' + (index + 1) + ' trae «' + key + '», que no es un campo de «' + resource + '».', 'Ese dato no existe en el sistema: no lo uses en el diseño.')
						}
					})
				})
			data[resource] = fields
			paginated[resource] = set.paginated === true
			needsText[resource] = !!set.search && set.search.required === true
			filters[resource] = set.filters && typeof set.filters === 'object' ? set.filters : {}
			examples[resource] = (Array.isArray(set.items) ? set.items : []).concat([{}])
		})

		//Las fichas: recordOf { página: recurso } y recordPage { recurso: página }, antes de mirar las páginas, porque un
		//enlace a la ficha (T8) puede estar en cualquier página o parte. La meta cuenta en una página, aunque no esté en <head>.
		var recordOf = {}
		var recordPage = {}
		var recordLine = {}
		Object.keys(files)
			.sort()
			.forEach(function (path) {
				var page = pageOf(path)
				if (page === null) {
					return
				}
				var metas = []
				walk(parseHtml(files[path].text || ''), function (node, inTemplate) {
					if (isRecordMeta(node, inTemplate)) {
						metas.push(node)
					}
				})
				if (metas.length === 0) {
					return
				}
				if (metas.length > 1) {
					report('error', path, metas[1].line, 'Esta página declara dos veces de qué recurso es la ficha.', 'Deja una sola <meta name="pcs-record">.')
				}
				var resource = (metas[0].attrs.content || '').trim()
				recordOf[page] = resource
				recordLine[page] = metas[0].line
				if (resource === '') {
					report('error', path, metas[0].line, 'La meta pcs-record no dice de qué recurso es la ficha.', 'Escribe el recurso: <meta name="pcs-record" content="publications">.')
				}
				if (page.indexOf('/') !== -1) {
					report('error', path, metas[0].line, 'Una página que está en una carpeta no puede ser la ficha de un recurso.', 'Llévala a la raíz de site/, como site/<nombre>.html.')
					return
				}
				if (FRAMEWORK_PAGES.indexOf(page) !== -1) {
					report('error', path, metas[0].line, 'La portada y la página de contacto no pueden ser la ficha de un recurso.', 'Pon la meta pcs-record en una página propia.')
					return
				}
				//Un nombre no válido tampoco tiene datos de ejemplo: la importación tampoco lo acepta.
				if (resource !== '' && !hasData(resource)) {
					var known = Object.keys(data)
					report('error', path, metas[0].line, 'No hay datos de ejemplo para «' + resource + '».', known.length ? 'Los recursos que hay son: ' + known.join(', ') + '.' : 'Falta site/data/' + resource + '.js: pídeselo al equipo del proyecto.')
				}
				if (isSearcher(resource)) {
					report('error', path, metas[0].line, 'El buscador no tiene ficha: cada resultado ya lleva a su propia página.', 'Quita la <meta name="pcs-record" content="' + resource + '">.')
				}
				if (!namePattern.test(resource)) {
					return
				}
				if (Object.prototype.hasOwnProperty.call(recordPage, resource)) {
					report('error', path, metas[0].line, 'Dos páginas son la ficha de «' + resource + '»: «' + recordPage[resource] + '» y «' + page + '».', 'Deja la meta pcs-record en una sola.')
					return
				}
				recordPage[resource] = page
			})
		var recordPages = Object.keys(recordPage).map(function (resource) {
			return recordPage[resource]
		})
		function isNamedMeta(node, inTemplate, name) {
			return node.tag === 'meta' && !inTemplate && (node.attrs.name || '').trim().toLowerCase() === name
		}
		function isRecordMeta(node, inTemplate) {
			return isNamedMeta(node, inTemplate, RECORD_META)
		}
		var LIST_IN_RECORD = ['Hay una lista dentro del molde de una ficha: el molde pinta un solo registro.', 'Saca la lista del molde.']
		var LINK_TO_RECORD = ['Un enlace a la ficha de un recurso no lleva a ningún registro.', 'Enlaza la ficha desde una lista, con {{url}}.']

		var partUses = {}

		function checkLocalReference(path, element, attribute, fromPart) {
			var value = (element.attrs[attribute] || '').trim()
			//Con un {{campo}} no se sabe qué archivo será: no se comprueba.
			if (!value || /^([a-z][a-z0-9+.-]*:|\/\/|#|\?)/i.test(value) || value.indexOf('{{') !== -1) {
				return
			}
			var clean = value.split('#')[0].split('?')[0]
			if (!clean) {
				return
			}
			var target = resolve(SITE + (isRelative(value) ? directoryOf(path) : ''), clean)
			//El lector (site/.pcs/) no es del diseñador: lo vigila checkIntegrity con `protected`, también donde no se ve.
			if (target.indexOf(READER) === 0) {
				return
			}
			var link = /^site\/([^/]+|pages\/[^/]+\/.+)\.html?$/i.exec(target)
			var linked = link ? link[1].replace(/^pages\//, '') : null
			//Si el archivo existe o no lo mira lintSite(), igual que la importación (SiteLint::references()).
			if (/\.html?$/i.test(clean) && element.tag === 'a' && linked !== null && recordPages.indexOf(linked) !== -1) {
				report('error', path, element.line, LINK_TO_RECORD[0], LINK_TO_RECORD[1])
			} else if (/\.html?$/i.test(clean) && element.tag === 'a' && linked !== null) {
				report('error', path, element.line, 'El enlace <a href="' + value + '"> va a otra página con un enlace normal, que no funcionará en el sitio real.', 'Pon data-pcs-link="' + linked + '" en ese mismo <a>, o cámbialo por <pcs-link page="' + linked + '">…</pcs-link>.')
			}
		}

		//Un formulario que abre otra página: los casos y los textos de Compiler::rewriteUrl().
		function checkPageForm(path, node, attribute) {
			var link = /^(?:([^/]+)|pages\/([^/]+\/.+))\.html$/.exec(joined(directoryOf(path), trimBlanks(node.attrs[attribute]).split(/[?#]/)[0]))
			var page = link ? link[1] || link[2] : null
			if (page !== null && !files[SITE + pagePath(page)]) {
				report('error', path, node.line, 'El formulario va a la página «' + page + '», que no existe.', 'Crea site/' + pagePath(page) + ' o corrige el nombre.')
			} else if (page !== null && recordPages.indexOf(page) !== -1) {
				report('error', path, node.line, LINK_TO_RECORD[0], LINK_TO_RECORD[1])
			}
		}

		function checkFile(path, isPart) {
			if (unreadable[path]) {
				return
			}
			var text = files[path].text || ''
			var tree = parseHtml(text, true)
			var reader = '<script src="' + directoryOf(path).replace(/[^/]+\//g, '../') + '.pcs/pcs.js"></script>'
			var hasScript = false
			var scriptBefore = false
			var hasTitle = false
			var hasMeta = false
			var listIds = {}
			var controls = []
			var filterControls = []
			var recordElements = 0
			var parentMetas = []
			translateMarks(tree, rules, function (node, what, fix) {
				report('error', path, node.line, what, fix)
			})
			markContents(tree, lists.searchInput)
			walk(tree, function (node, inTemplate) {
				//El molde de una <pcs-list> o el de una lista por atributo, también desde una <template> anidada: las mismas reglas.
				var isMold = moldOf(node) !== null
				var inMold = inTemplate && isMold
				if (node.comments && isMold) {
					node.comments.forEach(function (comment) {
						if (comment.text.indexOf('{{') !== -1) {
							report('error', path, comment.line, 'Hay un {{campo}} en un comentario del molde.', 'Sácalo del comentario.')
						}
					})
				}
				var context = inMold ? rawContextOf(node) : ''
				if (node.tag === 'noscript' && node.closesNoscript) {
					report('error', path, node.line, 'Un <noscript> lleva «</noscript» dentro (en un atributo, un comentario o un texto).', 'El navegador lo cierra ahí y lee lo demás distinto que la importación: quítalo de dentro del <noscript>.')
				}
				var inRecordMold = inMold && isRecordMold(moldOf(node))
				if (inMold && node.tag === 'noscript') {
					report('error', path, node.line, 'Hay un <noscript> en el molde de una ' + (inRecordMold ? 'ficha' : 'lista') + '.', 'Sácalo: el navegador lo lee distinto que la importación.')
				}
				if (node.tag === '#field-in-name') {
					if (inMold) {
						report('error', path, node.line, 'Hay un {{campo}} en el nombre de una etiqueta.', NAME_FIX)
					}
					return
				}
				if (node.tag === '#text') {
					//El de un <noscript>, que ya no puede estar, lo dice él.
					if (context && context !== 'noscript' && node.text.indexOf('{{') !== -1) {
						report('error', path, node.line, 'Hay un {{campo}} dentro de <' + context + '>.', CONTEXT_FIX)
					}
					if (!node.raw) {
						checkPlaceholders(path, node.line, node.text, node, inTemplate, null)
					} else if (inTemplate && node.parent && (node.parent.tag === 'script' || node.parent.tag === 'style') && node.text.indexOf('{{') !== -1) {
						report('error', path, node.line, 'Hay un {{campo}} dentro de <' + node.parent.tag + '> en el molde de una ' + (isRecordMold(moldOf(node)) ? 'ficha' : 'lista') + '.', UNSAFE_FIX)
					}
					return
				}
				//Las marcas con contenido abiertas hasta aquí; dentro de una <template> no van marcas, y ya se dice.
				var opens = !inTemplate && rules.marks[node.tag] && ['inline', 'any'].indexOf(rules.marks[node.tag].content || 'any') !== -1
				node.opened = (node.parent && node.parent.opened || 0) + (opens ? 1 : 0)
				if (opens && node.opened === MAX_OPENED + 1) {
					report('error', path, node.line, 'Aquí hay más de ' + MAX_OPENED + ' marcas abiertas, una dentro de otra: no se pintaría nada.', 'Cierra las que se quedaron abiertas (por ejemplo, un <pcs-link> sin su </pcs-link>).')
				}
				if (node.tag === 'script' && /(^|\/)\.pcs\/pcs\.js$/.test(node.attrs.src || '')) {
					if (!isPart && !hasScript && ('async' in node.attrs || 'defer' in node.attrs || (node.attrs.type || '').trim().toLowerCase() === 'module')) {
						report('aviso', path, node.line, 'La vista previa se carga con async, defer o type="module": tus scripts no verán las partes ni las marcas pintadas.', 'Escríbelo tal cual, en <head>: ' + reader + ', sin async, defer ni type.')
					}
					hasScript = true
				} else if (node.tag === 'script' && !isPart && !inTemplate && !hasScript && !scriptBefore && /^(|text\/javascript|application\/javascript|module)$/i.test((node.attrs.type || '').trim())) {
					scriptBefore = true
					report('aviso', path, node.line, 'Hay un <script> antes de la vista previa: si busca algo de tus partes o de tus marcas, no lo encontrará.', 'Pon ' + reader + ' en <head>, antes de cualquier otro <script>.')
				}
				if (node.tag === 'title' && !inTemplate) {
					hasTitle = true
				}
				node.attrList.forEach(function (attribute) {
					var value = node.attrs[attribute]
					if (inMold && /\{\{|\}\}/.test(attribute)) {
						report('error', path, node.line, 'Hay un {{campo}} en el nombre del atributo ' + attribute + '.', NAME_FIX)
					}
					//Un fallo, un error: el del atributo peligroso lo dice checkPlaceholders().
					var loading = inMold && !(value.indexOf('{{') !== -1 && isUnsafeAttribute(node, attribute)) ? loadingFieldProblem(node.tag, attribute, value) : ''
					if (inMold && !loading && URL_ATTRIBUTES.indexOf(attribute) !== -1 && attribute !== 'srcset' && attribute !== 'data-srcset' && !urlStartIsFixed(value)) {
						report('error', path, node.line, 'En ' + attribute + ', un dato puede decidir el esquema de la dirección.', URL_START_FIX)
					}
					if (loading) {
						report('error', path, node.line, loading === 'atributo' ? 'En <' + node.tag + '>, un dato en ' + attribute + '.' : loading === 'origen' ? 'En el src de <' + node.tag + '>, un dato decide de dónde se carga.' : 'En <' + node.tag + '> no va ningún dato.', LOADING_FIX[loading])
					}
					var around = inMold && node.parent ? rawContextOf(node.parent) : ''
					//El de un <noscript> ya lo dice él, como con los textos.
					if (around && around !== 'noscript' && value.indexOf('{{') !== -1) {
						report('error', path, node.line, 'Hay un {{campo}} dentro de <' + around + '>.', CONTEXT_FIX)
					}
					if (value.indexOf('{{') !== -1) {
						checkPlaceholders(path, node.line, value, node, inTemplate, attribute)
					}
				})
				if (node.tag === 'img' || node.tag === 'script' || node.tag === 'source' || node.tag === 'video' || node.tag === 'audio') {
					checkLocalReference(path, node, 'src', isPart)
				}
				if (node.tag === 'link' || node.tag === 'a') {
					checkLocalReference(path, node, 'href', isPart)
				}
				if (pageFormAttribute(node)) {
					checkPageForm(path, node, pageFormAttribute(node))
				}
				//Si alguno va por atributo lo dice nestedForms(), igual que la importación.
				if (node.tag === 'form' && closest(node, 'pcs-form') && !closest(node, 'pcs-form').written) {
					report('error', path, node.line, 'Hay un <form> dentro de <pcs-form>.', 'Quita el <form>: <pcs-form> ya es el formulario.')
				}
				if (node.tag === 'base') {
					report('error', path, node.line, 'Tu página trae su propio <base>.', 'Quita tu <base>; el sitio pone el suyo.')
				}
				if (isPart && isRecordMeta(node, inTemplate)) {
					report('error', path, node.line, 'La meta pcs-record no puede ir en una parte.', 'Llévala a la página de la ficha.')
				}
				if (isNamedMeta(node, inTemplate, PARENT_META)) {
					parentMetas.push(node)
				}
				var isList = Object.prototype.hasOwnProperty.call(node.attrs, lists.attribute)
				var isRecord = Object.prototype.hasOwnProperty.call(node.attrs, RECORD_ATTRIBUTE)
				if (isList && isRecord) {
					report('error', path, node.line, 'Un elemento no puede ser lista y ficha a la vez.', 'Usa data-pcs-list o data-pcs-record, no los dos.')
				}
				//T17, como las marcas: el navegador lee <svg>, <math> y <noscript> distinto que la importación.
				;[RECORD_ATTRIBUTE, lists.attribute].forEach(function (attribute) {
					var where = !inTemplate && Object.prototype.hasOwnProperty.call(node.attrs, attribute) ? foreignOf(node) || (closest(node, 'noscript') ? 'noscript' : '') : ''
					if (where) {
						report('error', path, node.line, attribute + ' está dentro de <' + where + '>: el navegador lo lee distinto que la importación.', 'Sácalo de ahí.')
					}
				})
				if (!inTemplate && isList) {
					checkAttributeList(path, node, listIds)
				}
				if (!inTemplate && (isList || (node.tag === 'pcs-list' && Object.prototype.hasOwnProperty.call(node.attrs, 'resource')))) {
					checkListWithoutRecord(path, node)
				}
				if (!inTemplate && isRecord) {
					recordElements++
					if (!isList) {
						checkRecordElement(path, node, isPart)
					}
				}
				if (inTemplate && isRecord) {
					report('error', path, node.line, 'data-pcs-record no puede ir dentro del molde de una lista ni de otra ficha.', 'Sácalo del molde.')
				}
				var inRecordMoldHere = inTemplate && isRecordMold(moldOf(node))
				if (inRecordMoldHere && isList) {
					report('error', path, node.line, LIST_IN_RECORD[0], LIST_IN_RECORD[1])
				} else if (inTemplate && isList) {
					report('error', path, node.line, 'Hay una lista (' + lists.attribute + ') dentro del molde de otra lista: no se resolvería en el sitio real.', 'Ponlas una junto a otra, cada una con su <template> (por ejemplo, la destacada con ' + lists.attribute + ' y data-pcs-count="1", y el resto con data-pcs-skip="1").')
				}
				if (!inTemplate && [lists.more, lists.search, lists.loading, lists.error].some(function (attribute) { return Object.prototype.hasOwnProperty.call(node.attrs, attribute) })) {
					controls.push(node)
				}
				if (!inTemplate && Object.prototype.hasOwnProperty.call(node.attrs, lists.options) && (node.tag !== 'select' || !Object.prototype.hasOwnProperty.call(node.attrs, lists.filter))) {
					report('error', path, node.line, lists.options + ' solo va en un <select> con ' + lists.filter + '.', 'Ponlo en el <select> del filtro, o quítalo.')
				}
				if (!inTemplate && Object.prototype.hasOwnProperty.call(node.attrs, lists.filter)) {
					filterControls.push(node)
				}
				if (node.tag.indexOf('pcs-') !== 0) {
					return
				}
				if (inRecordMoldHere && node.tag === 'pcs-list') {
					report('error', path, node.line, LIST_IN_RECORD[0], LIST_IN_RECORD[1])
				} else if (inTemplate) {
					report('error', path, node.line, 'Dentro de una <template> no van marcas: <' + node.tag + '> no se resolvería en el sitio real.', 'Sácala de la <template>; dentro solo van HTML y {{campos}}.')
				}
				if (node.tag === 'pcs-meta') {
					hasMeta = true
				}
				var foreign = node.tag === 'pcs-list' || node.tag === 'pcs-part' ? foreignOf(node) : ''
				if (foreign) {
					report('error', path, node.line, '<' + node.tag + '> está dentro de <' + foreign + '>.', 'Sácala de ahí: una lista o una parte no puede ir dentro de <svg> ni de <math>.')
				}
				if ((node.tag === 'pcs-list' || node.tag === 'pcs-part') && closest(node, 'noscript')) {
					report('error', path, node.line, '<' + node.tag + '> está dentro de <noscript>.', 'Sácala de ahí: el navegador lee un <noscript> distinto que la importación.')
				}
				checkMark(path, node, isPart)
			})
			checkListControls(path, controls, listIds)
			checkListFilters(path, filterControls, listIds)
			var page = isPart ? '' : pageOf(path)
			checkParentMetas(path, page, parentMetas)
			if (page && recordOf[page] && FRAMEWORK_PAGES.indexOf(page) === -1 && page.indexOf('/') === -1 && recordElements === 0) {
				report('error', path, recordLine[page], 'Esta página es la ficha de «' + recordOf[page] + '», pero no tiene ningún elemento con data-pcs-record.', 'Marca dónde van los datos: <article data-pcs-record="' + recordOf[page] + '"><template>…</template></article>.')
			}
			if (!isPart) {
				if (!hasScript) {
					report('aviso', path, 1, 'La página no carga la vista previa.', 'Pon ' + reader + ' dentro de <head>: sin eso las marcas no se ven al abrirla.')
				}
				if (hasMeta && !hasTitle) {
					report('aviso', path, 0, 'La página no tiene <title>.', 'Pon <title>Nombre de la página</title> en <head>: es el título que usará el sitio real.')
				}
			}
		}

		//La sección de una página (<meta name="pcs-parent">); los mismos casos y textos que Compiler::parentPage().
		function checkParentMetas(path, page, metas) {
			if (page === '') {
				metas.forEach(function (meta) {
					report('error', path, meta.line, 'La meta pcs-parent no puede ir en una parte.', 'Llévala a cada página de esa sección.')
				})
				return
			}
			if (metas.length === 0) {
				return
			}
			if (metas.length > 1) {
				report('error', path, metas[1].line, 'Esta página declara dos veces cuál es su sección.', 'Deja una sola <meta name="pcs-parent">.')
			}
			var parent = (metas[0].attrs.content || '').trim()
			if (parent === '') {
				report('error', path, metas[0].line, 'La meta pcs-parent no dice cuál es la sección de la página.', 'Escribe el nombre de su página, sin .html: <meta name="pcs-parent" content="news">.')
			} else if (parent === page) {
				report('error', path, metas[0].line, 'La sección de esta página es ella misma.', 'Nombra otra página, o quita la meta pcs-parent.')
			} else if (!pagePattern.test(parent) || !files[SITE + pagePath(parent)]) {
				report('error', path, metas[0].line, 'La sección de esta página es «' + parent + '», una página que no existe.', 'Escribe el nombre de una página de site/, sin .html.')
			} else if (recordPages.indexOf(parent) !== -1) {
				report('error', path, metas[0].line, 'La sección de esta página es «' + parent + '», la ficha de un recurso, y ningún enlace del menú puede ir a ella.', 'Nombra la página que lleva la lista de ese recurso.')
			}
		}

		function isUnsafeAttribute(node, attribute) {
			return /^on/i.test(attribute) || attribute === 'style' || attribute === 'srcdoc' || (attribute === 'data' && node.tag === 'object') || unsafeElsewhere(node, attribute)
		}

		function checkPlaceholders(path, line, text, node, inTemplate, attribute) {
			PLACEHOLDER.lastIndex = 0
			var match
			var start = line
			//Como el servidor: un atributo peligroso es un error lleve los datos que lleve, y un campo mal escrito, uno por molde.
			var isUnsafe = false
			var mold = inTemplate ? moldOf(node) : null
			var isNew = function (field) {
				mold.wrong = mold.wrong || {}
				var key = 'campo ' + field
				var found = !mold.wrong[key]
				mold.wrong[key] = true
				return found
			}
			while ((match = PLACEHOLDER.exec(text))) {
				//La línea del {{campo}}, no la del texto en el que va.
				line = attribute ? start : start + text.slice(0, match.index).split('\n').length - 1
				var field = match[1].replace(/^[\t\n\v\f\r ]+|[\t\n\v\f\r ]+$/g, '')
				var list = inTemplate ? listOf(node) : null
				if (!inTemplate || !list) {
					report('aviso', path, line, '{{' + field + '}} está fuera de una lista: se verá tal cual.', 'Los {{campos}} solo se rellenan dentro de la <template> de una <pcs-list>.')
					continue
				}
				if (attribute && isUnsafeAttribute(node, attribute)) {
					if (isUnsafe) {
						continue
					}
					isUnsafe = true
					report('error', path, line, '{{' + field + '}} está dentro del atributo ' + attribute + '.', UNSAFE_FIX)
					continue
				}
				if (!fieldPattern.test(field)) {
					if (!isNew(field)) {
						continue
					}
					report('error', path, line, '{{' + field + '}} no es un nombre de campo válido.', 'Escribe el nombre tal cual aparece en site/data/' + (list.attrs.resource || '<recurso>') + '.js, sin espacios raros ni símbolos.')
					continue
				}
				var resource = list.attrs.resource
				if (hasData(resource) && !Object.prototype.hasOwnProperty.call(data[resource], field)) {
					isNew(field) && report('error', path, line, 'El campo {{' + field + '}} no existe en «' + resource + '».', 'Los campos que hay son: ' + (Object.keys(data[resource]).join(', ') || 'ninguno') + '. Pedir uno nuevo es trabajo de programación.')
				} else if (hasData(resource) && (data[resource][field] || {}).type === 'html' && !list.record) {
					isNew(field) && report('error', path, line, 'El campo «{{' + field + '}}» lleva HTML y no se pinta en una lista.', 'Úsalo en la ficha, no en el molde de la lista.')
				} else if (hasData(resource) && (data[resource][field] || {}).type === 'html' && !soleContent(node, text, match[0], attribute)) {
					report('error', path, line, 'El campo «{{' + field + '}}» lleva HTML: solo puede ser el único contenido de un elemento.', 'Ponlo solo dentro de un elemento: <div>{{' + field + '}}</div>.')
				} else if (hasData(resource) && attribute && URL_ATTRIBUTES.indexOf(attribute) !== -1) {
					var refused = examplesOf(resource, field).filter(function (value) {
						return value !== '' && safeUrl(value) === ''
					})
					if (refused.length) {
						report('aviso', path, line, 'Un dato de ejemplo de {{' + field + '}} («' + refused[0] + '») no es una dirección que se pueda usar en ' + attribute + ': en el sitio saldrá vacío.', 'Si el dato real fuera así, no enlazaría a nada; avisa al equipo del sistema si lo esperabas.')
					}
				}
			}
		}

		//Un campo html (D4) va solo como ÚNICO contenido de texto de un elemento: ni en un atributo ni junto a otro texto. Solo
		//en la <template> de una ficha (S6) cuenta como el único contenido de su contenedor.
		function soleContent(node, text, placeholder, attribute) {
			var parent = node.parent
			var inElement = !!parent && (parent.tag !== 'template' || isRecordMold(parent)) && parent.tag.charAt(0) !== '#'
			return !attribute && node.tag === '#text' && text.trim() === placeholder && inElement && parent.children.length === 1
		}

		//Si una <template> es la del vacío o la de antes de buscar: el servidor las pinta tal cual, sin datos.
		function isState(template) {
			return [lists.empty, lists.initial].some(function (name) { return Object.prototype.hasOwnProperty.call(template.attrs || {}, name) })
		}

		//La lista de un {{campo}}: la del molde de una lista por atributo (la <template> hija directa, sin data-pcs-empty, de
		//un elemento con data-pcs-list) o la <pcs-list> que lo contiene. Con la forma de una <pcs-list> (attrs.resource).
		function listOf(node) {
			var template = moldOf(node)
			var owner = template && template.parent
			if (owner && owner.attrs && Object.prototype.hasOwnProperty.call(owner.attrs, lists.attribute)) {
				return { attrs: { resource: owner.attrs[lists.attribute] } }
			}
			if (owner && owner.attrs && Object.prototype.hasOwnProperty.call(owner.attrs, RECORD_ATTRIBUTE)) {
				return { attrs: { resource: owner.attrs[RECORD_ATTRIBUTE] }, record: true }
			}
			return template ? closest(template, 'pcs-list') : null
		}

		//El molde de node, también desde una <template> anidada; las de isState() no lo son.
		function moldOf(node) {
			var template = node.tag === 'template' ? node : closest(node, 'template')
			var passed = []
			var mold = null
			//El de cada <template> se guarda: unas dentro de otras, buscarlo desde cada elemento crecería con el cuadrado.
			for (; template && mold === null; template = closest(template, 'template')) {
				if (template.mold !== undefined) {
					mold = template.mold
					break
				}
				passed.push(template)
				var owner = template.parent
				if (closest(template, 'pcs-list') || owner && owner.attrs && (Object.prototype.hasOwnProperty.call(owner.attrs, lists.attribute) || Object.prototype.hasOwnProperty.call(owner.attrs, RECORD_ATTRIBUTE)) && !isState(template)) {
					mold = template
				}
			}
			passed.forEach(function (each) {
				each.mold = mold
			})
			return mold
		}

		//Una lista por atributo: sus atributos (las reglas de `lists`), su molde y que el recurso tenga datos de ejemplo.
		function checkAttributeList(path, node, listIds) {
			var resource = node.attrs[lists.attribute]
			Object.keys(lists.attributes).forEach(function (name) {
				var spec = lists.attributes[name]
				var value = node.attrs[name]
				if (value === undefined || (value === '' && !spec.required && Array.isArray(spec.values))) {
					if (value === undefined && spec.required) {
						report('error', path, node.line, 'A la lista le falta el atributo ' + name + '.', 'Escríbelo así: ' + name + '="…".')
					}
					return
				}
				if (value === '' && spec.required) {
					report('error', path, node.line, 'El atributo ' + name + ' de la lista está vacío.', 'Pon el nombre del recurso: ' + name + '="noticias", por ejemplo.')
					return
				}
				if (spec.pattern && !new RegExp(rules[spec.pattern + 'Pattern'] || spec.pattern).test(value)) {
					report('error', path, node.line, 'El valor ' + name + '="' + value + '" de la lista no vale.', PATTERN_FIX[spec.pattern] || 'Corrígelo como indica GUIDE.html.')
				}
				if (spec.integer && (!/^\d+$/.test(value) || Number(value) < spec.integer.min || Number(value) > spec.integer.max)) {
					report('error', path, node.line, 'El valor ' + name + '="' + value + '" de la lista no vale.', 'Pon un número entero entre ' + spec.integer.min + ' y ' + spec.integer.max + '.')
				}
				if (Array.isArray(spec.values) && spec.values.indexOf(value) === -1) {
					report('error', path, node.line, 'El valor ' + name + '="' + value + '" de la lista no existe.', 'Escríbelo sin valor: ' + name + '.')
				}
			})
			var templates = node.children.filter(function (child) {
				return child.tag === 'template' && !isState(child)
			})
			if (templates.length === 0) {
				report('error', path, node.line, 'La lista data-pcs-list="' + resource + '" no tiene una <template> hija directa con lo que se repite.', 'Pon dentro del contenedor, como hija directa, <template> con el HTML de UN elemento de la lista; se repite solo.')
			}
			if (resource && namePattern.test(resource) && !hasData(resource)) {
				var known = Object.keys(data)
				report('error', path, node.line, 'No hay datos de ejemplo para «' + resource + '».', known.length ? 'Los recursos que hay son: ' + known.join(', ') + '.' : 'Falta site/data/' + resource + '.js: pídeselo al equipo del proyecto.')
			}
			if (node.attrs.id) {
				listIds[node.attrs.id] = resource
			}
		}

		//El elemento de una ficha (data-pcs-record): solo en una página, y en la que es la ficha de su recurso. Su molde, sus
		//{{campos}} y lo que no puede ir dentro los miran moldOf() y listOf(), igual que en una lista por atributo.
		function checkRecordElement(path, node, isPart) {
			var resource = node.attrs[RECORD_ATTRIBUTE]
			if (isPart) {
				report('error', path, node.line, 'data-pcs-record no puede ir en una parte: una parte se pinta en todas las páginas.', 'Llévalo a la página de la ficha.')
				return
			}
			if (recordOf[pageOf(path)] !== resource && isSearcher(resource)) {
				report('error', path, node.line, 'El buscador no tiene ficha: cada resultado ya lleva a su propia página.', 'Quita data-pcs-record="' + resource + '".')
			} else if (recordOf[pageOf(path)] !== resource) {
				report('error', path, node.line, 'data-pcs-record="' + resource + '" solo puede ir en la página que es la ficha de «' + resource + '».', 'Añade <meta name="pcs-record" content="' + resource + '"> en su <head>, o quita el atributo.')
			}
			var molds = node.children.filter(function (child) {
				return child.tag === 'template' && !isState(child)
			})
			if (molds.length === 0) {
				report('error', path, node.line, 'El elemento data-pcs-record="' + resource + '" no tiene una <template> dentro: es el molde con el que se pinta la ficha.', 'Pon dentro una <template> con los {{campos}}.')
			}
		}

		//Si template es el molde de una ficha: la <template> hija directa de un elemento con data-pcs-record.
		function isRecordMold(template) {
			var owner = template && template.parent
			return !!owner && !!owner.attrs && Object.prototype.hasOwnProperty.call(owner.attrs, RECORD_ATTRIBUTE) && !Object.prototype.hasOwnProperty.call(owner.attrs, lists.attribute) && !closest(template, 'pcs-list')
		}

		//Una lista que enlaza cada elemento ({{url}}) sin la ficha de su recurso en el paquete: aviso, con el texto de
		//SiteImporter::checkListsWithoutRecord() (H763). Un recurso sin datos ya es error en su página; las filas del buscador enlazan a los de otros.
		function checkListWithoutRecord(path, node) {
			var isMark = node.tag === 'pcs-list'
			var resource = (node.attrs[isMark ? 'resource' : lists.attribute] || '').trim()
			if (resource === '' || Object.prototype.hasOwnProperty.call(recordPage, resource) || !hasData(resource) || isSearcher(resource) || !node.linksToRecord) {
				return
			}
			var mark = isMark ? '<pcs-list resource="' + resource + '">' : lists.attribute + '="' + resource + '"'
			report('aviso', path, node.line, 'La lista ' + mark + ' enlaza cada elemento con {{url}}, pero el paquete no trae la ficha de «' + resource + '»: el enlace abrirá la página de fábrica del módulo, no una del diseño.', 'Si el diseño tiene la página del detalle, ponle <meta name="pcs-record" content="' + resource + '"> y márcala con data-pcs-record; si no, quita el enlace o déjalo así a propósito.')
		}

		//Cada «Cargar más», búsqueda, indicador de espera y aviso de fallo apunta al id de una lista por atributo de la misma página; la búsqueda es un
		//<form> con su <input name="q">; y si el recurso no se puede paginar, se avisa: no hará nada.
		function checkListControls(path, controls, listIds) {
			controls.forEach(function (node) {
				;[lists.more, lists.search, lists.loading, lists.error].forEach(function (attribute) {
					if (!Object.prototype.hasOwnProperty.call(node.attrs, attribute)) {
						return
					}
					var id = (node.attrs[attribute] || '').trim()
					if (!Object.prototype.hasOwnProperty.call(listIds, id)) {
						report('error', path, node.line, attribute + '="' + id + '" apunta a un id que no es una lista (data-pcs-list) de esta página.', 'Pon el id del contenedor de la lista: <div id="noticias" data-pcs-list="…"> y ' + attribute + '="noticias".')
						return
					}
					if (attribute === lists.search) {
						if ((node.written || node.tag) !== 'form' || !node.hasSearchInput) {
							report('error', path, node.line, attribute + '="' + id + '" va en un <form> con un <input name="' + lists.searchInput + '">.', 'Escríbelo así: <form ' + attribute + '="' + id + '"><input type="search" name="' + lists.searchInput + '"></form>.')
						}
					}
					if (hasData(listIds[id]) && !paginated[listIds[id]]) {
						report('aviso', path, node.line, attribute + '="' + id + '": el recurso «' + listIds[id] + '» no se puede paginar ni buscar, así que no hará nada.', 'Pídeselo al equipo del proyecto o quita ' + attribute + '.')
					}
				})
			})
		}

		//Cada filtro (data-pcs-filter) apunta a una lista de la misma página, va en un control y nombra un filtro del recurso; los
		//mismos casos y textos que Compiler::checkListFilters().
		function checkListFilters(path, nodes, listIds) {
			nodes.forEach(function (node) {
				var id = (node.attrs[lists.filter] || '').trim()
				var written = lists.filter + '="' + id + '"'
				if (!Object.prototype.hasOwnProperty.call(listIds, id)) {
					report('error', path, node.line, written + ' apunta a un id que no es una lista (data-pcs-list) de esta página.', 'Pon el id del contenedor de la lista: <div id="noticias" data-pcs-list="…"> y ' + lists.filter + '="noticias".')
					return
				}
				var tag = node.written || node.tag
				if (['select', 'input', 'button'].indexOf(tag) === -1) {
					report('error', path, node.line, written + ' está en un <' + tag + '>: un filtro va en un <select>, un <input> o un <button>.', 'Ponlo en el control con el que se elige.')
					return
				}
				var type = (node.attrs.type || '').trim().toLowerCase()
				if (node.tag === 'input' && ['button', 'submit', 'reset', 'image', 'file', 'hidden'].indexOf(type) !== -1) {
					report('error', path, node.line, 'El <input type="' + type + '"> con ' + written + ' no puede filtrar: no se elige nada en él.', 'Usa un <button type="button"> con su value, un <select> o un <input> en el que se escriba o se marque.')
				}
				if (node.tag === 'button' && type !== 'button') {
					report('error', path, node.line, 'El <button> con ' + written + ' no lleva type="button": al pulsarlo enviaría su formulario.', 'Escríbelo así: <button type="button" …>.')
				}
				var resource = listIds[id]
				if (!hasData(resource)) {
					return
				}
				var filter = (node.attrs.name || '').trim()
				var names = Object.keys(filters[resource])
				var known = names.length ? 'Los filtros de ese recurso son: ' + names.join(', ') + '.' : 'Ese recurso no tiene filtros: pídeselos al equipo del proyecto o quita ' + lists.filter + '.'
				if (filter === '') {
					report('error', path, node.line, 'A ' + written + ' le falta el atributo name, que dice qué filtro es.', known)
				} else if (names.indexOf(filter) === -1) {
					report('error', path, node.line, 'El recurso «' + resource + '» no tiene un filtro «' + filter + '».', known)
				} else if (node.tag === 'select' && Object.prototype.hasOwnProperty.call(node.attrs, lists.options) && !Array.isArray((filters[resource][filter] || {}).options)) {
					report('error', path, node.line, 'El filtro «' + filter + '» de «' + resource + '» no da opciones: ' + lists.options + ' no añadiría ninguna.', 'Escribe tú las <option> y quita ' + lists.options + ', o pídeselas al equipo del proyecto.')
				}
				if (!paginated[resource]) {
					report('aviso', path, node.line, 'El recurso «' + resource + '» no se puede paginar ni buscar, así que ' + written + ' no hará nada.', 'Pídeselo al equipo del proyecto o quita ese atributo.')
				}
			})
		}

		function checkMark(path, node, isPart) {
			var rule = rules.marks[node.tag]
			if (!rule) {
				report('error', path, node.line, 'La marca <' + node.tag + '> no existe.', 'Las que existen son: ' + markNames.map(function (name) { return '<' + name + '>' }).join(', ') + '. Revisa cómo está escrita.')
				return
			}
			var attributes = rule.attributes || {}
			Object.keys(attributes).forEach(function (name) {
				var spec = attributes[name]
				var value = node.attrs[name]
				if (value === undefined || value === '' || node.isAttribute && isBlank(value)) {
					if (spec.required) {
						report('error', path, node.line, 'A <' + node.tag + '> le falta el atributo ' + name + '.', 'Escríbelo así: <' + node.tag + ' ' + name + '="…">.')
					}
					return
				}
				if (spec.pattern) {
					var source = rules[spec.pattern + 'Pattern'] || spec.pattern
					if (!new RegExp(source).test(value)) {
						report('error', path, node.line, 'El valor ' + name + '="' + value + '" de <' + node.tag + '> no vale.', PATTERN_FIX[spec.pattern] || 'Corrígelo como indica GUIDE.html.')
					}
				}
				if (spec.integer) {
					var number = Number(value)
					if (!/^\d+$/.test(value) || number < spec.integer.min || number > spec.integer.max) {
						report('error', path, node.line, 'El valor ' + name + '="' + value + '" de <' + node.tag + '> no vale.', 'Pon un número entero entre ' + spec.integer.min + ' y ' + spec.integer.max + '.')
					}
				}
				if (Array.isArray(spec.values) && spec.values.indexOf(value) === -1) {
					report('error', path, node.line, 'El valor ' + name + '="' + value + '" de <' + node.tag + '> no existe.', 'Usa uno de estos: ' + spec.values.join(', ') + '.')
				}
			})
			var dropped = []
			node.attrList.forEach(function (name) {
				if (!Object.prototype.hasOwnProperty.call(attributes, name) && !isGlobalAttribute(name)) {
					//Por atributo, como en la importación, es un error; con la marca de siempre se quedó en aviso.
					report(node.written ? 'error' : 'aviso', path, node.line, '<' + node.tag + '> no usa el atributo ' + name + '.', 'Quítalo, o pásalo al elemento de dentro si es para estilo.')
				} else if (rule.passesGlobalAttributes === false && !Object.prototype.hasOwnProperty.call(attributes, name)) {
					dropped.push(name)
				}
			})
			if (dropped.length) {
				report('aviso', path, node.line, '<' + node.tag + '> lleva ' + dropped.join(', ') + ': en el sitio real no llegan.', 'Pon esos atributos en un elemento que envuelva la imagen (por ejemplo, un <span>), o quítalos.')
			}
			var elements = node.children.filter(function (child) {
				return child.tag !== '#text'
			})
			var text = node.children
				.filter(function (child) {
					return child.tag === '#text'
				})
				.map(textOf)
				.join('')
				.trim()
			if (rule.content === 'empty' && (elements.length > 0 || text !== '')) {
				report('aviso', path, node.line, 'Lo que hay dentro de <' + node.tag + '> se pierde.', 'Déjala vacía: <' + node.tag + ' …></' + node.tag + '>.')
			}
			if (rule.content === 'text' && elements.length > 0) {
				report('error', path, node.line, '<' + node.tag + '> solo admite texto, y tiene etiquetas dentro.', 'Pon las etiquetas fuera: <strong><pcs-text key="…">texto</pcs-text></strong>.')
			}
			if (rule.content === 'template') {
				var templates = elements.filter(function (child) {
					return child.tag === 'template'
				})
				if (templates.length !== 1) {
					report('error', path, node.line, '<' + node.tag + '> necesita una sola <template> dentro, y tiene ' + templates.length + '.', 'Pon dentro <template> con el HTML de UN elemento de la lista; se repite solo.')
				} else if (elements.length > 1 || text !== '') {
					report('aviso', path, node.line, 'Lo que hay en <' + node.tag + '> fuera de la <template> se pierde.', 'Mételo dentro de la <template> o sácalo de la lista.')
				}
			}
			if (node.tag === 'pcs-part' && node.attrs.name && namePattern.test(node.attrs.name)) {
				if (!files[SITE + 'parts/' + node.attrs.name + '.html']) {
					report('error', path, node.line, 'La parte «' + node.attrs.name + '» no existe.', 'Crea site/parts/' + node.attrs.name + '.html o corrige el nombre.')
				}
				if (isPart) {
					var from = path.replace(/^site\/parts\//, '').replace(/\.html$/i, '')
						; (partUses[from] = partUses[from] || []).push({ name: node.attrs.name, line: node.line })
				}
			}
			if (node.tag === 'pcs-link' && recordPages.indexOf(node.attrs.page || '') !== -1) {
				report('error', path, node.line, LINK_TO_RECORD[0], LINK_TO_RECORD[1])
			}
			if (node.tag === 'pcs-link' && node.attrs.page && pagePattern.test(node.attrs.page) && !files[SITE + pagePath(node.attrs.page)]) {
				report('error', path, node.line, 'El enlace va a la página «' + node.attrs.page + '», que no existe.', 'Crea site/' + pagePath(node.attrs.page) + ' o corrige el nombre.')
			}
			if (node.tag === 'pcs-list' && node.attrs.resource && namePattern.test(node.attrs.resource) && !hasData(node.attrs.resource)) {
				var known = Object.keys(data)
				report('error', path, node.line, 'No hay datos de ejemplo para «' + node.attrs.resource + '».', known.length ? 'Los recursos que hay son: ' + known.join(', ') + '. Si necesitas otro, pídeselo al equipo del proyecto: lo registra en el sistema y te manda su site/data/<recurso>.js.' : 'Falta site/data/' + node.attrs.resource + '.js: pídeselo al equipo del proyecto, que registra el recurso en el sistema y te manda ese archivo.')
			}
		}

		Object.keys(files)
			.sort()
			.forEach(function (path) {
				if (pageOf(path) !== null) {
					checkFile(path, false)
				} else if (/^site\/parts\/[^/]+\.html$/i.test(path)) {
					checkFile(path, true)
				}
			})

		//Una parte que se incluye a sí misma, directa o por otra, colgaría la página.
		Object.keys(partUses).forEach(function (start) {
			var seen = {}
			var stack = [start]
			while (stack.length) {
				var name = stack.pop()
					; (partUses[name] || []).forEach(function (use) {
						if (use.name === start) {
							report('error', SITE + 'parts/' + name + '.html', use.line, 'La parte «' + start + '» acaba incluyéndose a sí misma.', 'Quita la <pcs-part> que cierra el círculo.')
						} else if (!seen[use.name]) {
							seen[use.name] = true
							stack.push(use.name)
						}
					})
			}
		})

		checkContract(Array.isArray(rules.contract) ? rules.contract : [])
		//Los prefijos que sirve el proyecto, antes del lint: una referencia a ellos no se busca en el paquete.
		var served = []
		try {
			served = files['pcs.json'] ? servedPrefixes(JSON.parse(files['pcs.json'].text).served, rules) : []
		} catch (error) {
			served = []
		}
		if (served.length) {
			report('aviso', 'pcs.json', 0, 'Lo que empieza por ' + served.join(', ') + ' lo sirve el proyecto: en la vista previa esos enlaces no abren nada; en el sitio, sí.', 'Nada que hacer: esos archivos no viajan en el paquete.')
		}
		lintSite()
		checkExampleImages()

		//Las imágenes que nombran los datos de ejemplo. Aviso y no error: solo se ven en la vista previa; la importación no lee data/.
		//Las del lector (.pcs/) no se miran: las trae el paquete, y el navegador puede no dejar ver esa carpeta.
		function checkExampleImages() {
			var lower = {}
			Object.keys(files).forEach(function (path) {
				lower[path.toLowerCase()] = path
			})
			Object.keys(data).sort().forEach(function (resource) {
				Object.keys(data[resource]).forEach(function (field) {
					if ((data[resource][field] || {}).type !== 'image') {
						return
					}
					//El último es el registro sin campos, que solo se pinta si no hay ninguno.
					var values = examplesOf(resource, field)
					values = values.length > 1 ? values.slice(0, -1) : values
					values.forEach(function (value, index) {
						var clean = value.trim()
						if (values.indexOf(value) !== index || /^([a-z][a-z0-9+.-]*:|\/\/)/i.test(clean) || servedPath(clean, served) !== null) {
							return
						}
						clean = clean.split('#')[0].split('?')[0]
						var target = clean === '' ? '' : resolve(SITE, clean)
						if (target === '' || target.indexOf(READER) === 0 || Object.prototype.hasOwnProperty.call(files, target)) {
							return
						}
						var other = lower[target.toLowerCase()]
						report('aviso', SITE + 'data/' + resource + '.js', 0, 'La imagen de ejemplo «' + value + '» no existe (recurso «' + resource + '», campo «' + field + '»): en la vista previa se verá rota.', other ? 'Escribe el nombre tal cual: el archivo se llama «' + other + '».' : 'Copia el archivo en esa ruta o pídeselo al equipo del proyecto, que es quien genera esos datos. En el sitio real la imagen la pone el sistema.')
					})
				})
			})
		}

		//Lo mismo que SiteLint::problems(), con los mismos textos y en su orden: lo que no es de un sitio, el peso de las
		//imágenes, las referencias (HTML, partes y CSS), lo que finge, las URL ajenas y los bloques repetidos.
		function lintSite() {
			var visible = {}
			Object.keys(files).forEach(function (path) {
				if (path.indexOf(SITE) === 0 && !HIDDEN.test(path.slice(SITE.length))) {
					visible[path.slice(SITE.length)] = files[path]
				}
			})
			var names = Object.keys(visible).sort()
			var forbidden = rules.forbiddenFilesPattern ? new RegExp(rules.forbiddenFilesPattern, 'i') : null
			var unserved = rules.unservedFilesPattern ? new RegExp(rules.unservedFilesPattern, 'i') : null
			var limit = Number(rules.imageWarningBytes) || 0
			names.forEach(function (path) {
				if (forbidden && forbidden.test(path)) {
					report('error', SITE + path, 0, 'Este tipo de archivo no se admite en un sitio: el servidor podría ejecutarlo.', 'Quítalo; el sitio solo lleva HTML, CSS, JavaScript, imágenes, fuentes y documentos.')
				} else if (unserved && unserved.test(path)) {
					report('error', SITE + path, 0, 'Este archivo no se admite en un sitio: por su nombre, el servidor no lo serviría y no se vería.', 'Si el sitio lo usa, cámbiale el nombre (por ejemplo, «Inter.var.woff2» por «Inter-var.woff2») y corrige sus enlaces; si no, quítalo.')
				}
				var size = sizeOf(visible[path])
				if (limit > 0 && IMAGE.test(path) && size > limit) {
					report('aviso', SITE + path, 0, 'Esta imagen pesa ' + Math.round(size / 1024) + ' KB (más de ' + Math.round(limit / 1024) + ' KB): tarda en cargar.', 'Guárdala más ligera (WebP, a la medida en que se ve) antes de devolver el paquete.')
				}
			})
			var lower = {}
			names.forEach(function (path) {
				if (!Object.prototype.hasOwnProperty.call(lower, path.toLowerCase())) {
					lower[path.toLowerCase()] = path
				}
			})
			function localTarget(base, value) {
				//Con un {{campo}} en cualquier sitio no se sabe qué archivo será: no se comprueba.
				if (value === '' || /^([a-z][a-z0-9+.-]*:|\/\/|#|\?)/i.test(value) || value.indexOf('{{') !== -1) {
					return null
				}
				var clean = value.split('#')[0].split('?')[0]
				if (clean === '') {
					return null
				}
				var target = resolve(base, clean)
				//El lector (site/.pcs/) no es del diseñador: lo vigila checkIntegrity con `protected`, también donde no se ve.
				return (SITE + target).indexOf(READER) === 0 ? null : target
			}
			function reference(file, line, value, target, note, tag) {
				//La raíz del paquete («/», «./»): no es un archivo y en la vista previa no lleva a la portada; el mismo texto que
				//SiteLint.php. tag vacío es un url() de CSS.
				if (target === '') {
					if (tag === 'a') {
						report('error', file, line, 'El enlace «' + value + '» no lleva a la portada del paquete.', 'Pon data-pcs-link="index" en ese mismo <a>, o cámbialo por <pcs-link page="index">…</pcs-link>: el sitio sirve la portada en su dirección.')
					} else {
						report('error', file, line, '«' + value + '» apunta a la raíz del sitio, no a un archivo del paquete.', 'Escribe la ruta del archivo dentro de site/ (por ejemplo, assets/…).')
					}
					return
				}
				if (Object.prototype.hasOwnProperty.call(visible, target)) {
					return
				}
				var other = lower[target.toLowerCase()]
				if (other !== undefined) {
					report('error', file, line, 'El archivo «' + value + '» no existe con esas mayúsculas: se llama «' + other + '».', 'Escribe el nombre tal cual: en el servidor una mayúscula cambia el archivo.')
					return
				}
				report('error', file, line, 'El archivo «' + value + '» no existe' + note + '.', 'Corrige la ruta o copia el archivo a site/assets/.')
			}
			var handled = Array.isArray(rules.handledAttributes) ? rules.handledAttributes : []
			var marks = attributeMarksOf(rules)
			var keeping = marks.filter(function (mark) { return mark.keep }).map(function (mark) { return mark.attribute })
			var known = knownAttributes(rules)
			var attributeForms = marks.some(function (mark) { return mark.attribute === 'data-pcs-form' })
			var htmlPaths = names.filter(function (path) {
				return /^([^/]+|parts\/[^/]+|pages\/[^/]+\/.+)\.html$/i.test(path)
			})
			//SiteLint::climbing(): las rutas de una página anidada que se salen de site/, con los mismos atributos y su CSS.
			function climbing(file, node, base) {
				var replaced = marks.length ? replacedAttributes(node, marks, rules) : []
				var values = attributeValues(node, replaced, PAGE_URL_ATTRIBUTES.concat(pageFormAttribute(node) || [])).concat(cssValues(cssOf(node, replaced)))
				var up = base.replace(/[^/]+\//g, '../')
				unique(values).forEach(function (value) {
					if (climbs(base, value)) {
						report('error', file, node.line, 'La ruta «' + value + '» sube más carpetas de las que hay: se sale de site/.', 'Desde esta página, lo de site/ se escribe con ' + up + ' delante (por ejemplo, ' + up + 'assets/…).')
					}
				})
			}
			//SiteLint::rootForm(): un formulario o un botón que envía a una dirección que empieza por «/».
			function rootForm(file, node, base) {
				var sending = sendingOf(node)
				var value = sending ? trimBlanks(sending.value) : ''
				if (!/^\/(?!\/)/.test(value) || sending.attribute === 'action' && isAttributeForm(node) || value.indexOf('{{') !== -1 || servedPath(value, served) !== null || isHandled(node, handled, keeping)) {
					return
				}
				var what = sending.attribute === 'action' ? 'El formulario' : 'El botón'
				var target = joined('', value.split('#')[0].split('?')[0])
				if (!/^(?:post|dialog)$/i.test(sending.method) && (target === '' || /\.html?$/i.test(target))) {
					report('aviso', file, node.line, what + ' va a «' + value + '»: con «/» delante, el sitio no la convierte en la dirección de la página y la vista previa no la abre.', 'Escribe la ruta desde esta página, como en un enlace: ' + sending.attribute + '="' + base.replace(/[^/]+\//g, '../') + (target || 'index.html') + '".')
				} else {
					report('aviso', file, node.line, what + ' va a «' + value + '», una dirección del servidor: el sitio la deja tal cual y la vista previa no la abre.', 'Si es una página del sitio, escribe su archivo, como en un enlace. Si es un envío, usa <pcs-form> con la acción que te dé el equipo del proyecto; y si la dirección te la dio él, déjala.')
				}
			}
			//SiteLint::attributeValues(), cssOf() y cssValues().
			function attributeValues(node, replaced, names) {
				var values = []
				names.forEach(function (name) {
					var value = replaced.indexOf(name) === -1 ? node.attrs[name] || '' : ''
					values = values.concat(name.indexOf('srcset') !== -1 ? value.split(',').map(function (one) { return trimBlanks(one).split(/[\t\n\f\r ]+/)[0] }) : [trimBlanks(value)])
				})
				return values
			}
			function cssOf(node, replaced) {
				var css = replaced.indexOf('style') === -1 ? node.attrs.style || '' : ''
				if (node.tag === 'style') {
					node.children.forEach(function (child) {
						css += ' ' + (child.text || '')
					})
				}
				return css
			}
			function cssValues(css) {
				var values = []
				var pattern = /url\([\t\n\f\r ]*['"]?([^'")]+)/gi
				var match
				while ((match = pattern.exec(css))) {
					values.push(trimBlanks(match[1]))
				}
				return values
			}
			function isInPages(target) {
				return target.indexOf('pages/') === 0 && Object.prototype.hasOwnProperty.call(visible, target)
			}
			function reportInPages(file, line, value) {
				report('error', file, line, 'El archivo «' + value + '» está en site/pages/, y de ahí solo se publican las páginas.', 'Muévelo a site/assets/ y cambia la ruta.')
			}
			//SiteLint::inPages(): lo demás que un elemento de una página o de una parte coge de site/pages/. Una página (.html) no cuenta.
			function inPages(file, node, base) {
				var replaced = marks.length ? replacedAttributes(node, marks, rules) : []
				var values = attributeValues(node, replaced, PAGES_FILE_ATTRIBUTES).concat(cssValues(withoutComments(cssOf(node, replaced), 'css')))
				//El de src o href, si está ahí, ya lo dice el recorrido de las referencias.
				var name = attributes[node.tag]
				var reference = name && replaced.indexOf(name) === -1 ? trimBlanks(node.attrs[name] || '') : ''
				unique(values).forEach(function (value) {
					//Las que suben de más en una página anidada son de climbing(); en la raíz, el navegador se queda en ella.
					var target = value !== reference && (base === '' || !isRelative(value) || !climbs(base, value)) ? localTarget(base, value) : null
					if (target !== null && isInPages(target) && !/\.html?$/i.test(target) && servedPath(target, served) === null) {
						reportInPages(file, node.line, value)
					}
				})
			}
			var attributes = { img: 'src', script: 'src', source: 'src', video: 'src', audio: 'src', link: 'href', a: 'href' }
			var views = {}
			htmlPaths.forEach(function (path) {
				var tree = parseHtml(visible[path].text || '')
				views[path] = searchesOf(tree, unreadable[SITE + path] === true)
				var base = directoryOf(SITE + path)
				walk(tree, function (node) {
					if (base !== '' && node.attrs) {
						climbing(SITE + path, node, base)
					}
					if (node.attrs) {
						inPages(SITE + path, node, base)
					}
					if (node.attrs) {
						rootForm(SITE + path, node, base)
					}
					var pageAttribute = node.attrs ? pageFormAttribute(node) : ''
					var isPageForm = pageAttribute !== ''
					var attribute = pageAttribute || (node.attrs ? attributes[node.tag] : undefined)
					if (!attribute || marks.length && replacedAttributes(node, marks, rules).indexOf(attribute) !== -1) {
						return
					}
					var value = (node.attrs[attribute] || '').replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '')
					var isFromPage = base !== '' && isRelative(value)
					if (isFromPage && climbs(base, value)) {
						return
					}
					var target = localTarget(isFromPage ? base : '', value)
					if (servedPath(isFromPage ? target || '' : value, served) !== null) {
						return
					}
					if (target === null || ((node.tag === 'a' || isPageForm) && /^(?:[^/]+|pages\/[^/]+\/.+)\.html?$/i.test(target))) {
						return
					}
					//Un <link> a otra página sí llega: su href se reescribe como el de un enlace.
					if (isInPages(target) && (node.tag !== 'link' || !/\.html?$/i.test(target))) {
						reportInPages(SITE + path, node.line, value)
						return
					}
					reference(SITE + path, node.line, value, target, path.indexOf('parts/') === 0 ? PART_PATH_NOTE : '', node.tag)
				})
				lintFakes(SITE + path, tree, report, handled, keeping)
				uselessAttributes(SITE + path, tree, known, handled)
				uselessInitial(SITE + path, tree)
				if (attributeForms) {
					nestedForms(SITE + path, tree)
				}
			})
			listsWithoutText(views)
			names.forEach(function (path) {
				if (!/^assets\/.+\.css$/i.test(path)) {
					return
				}
				var clean = withoutComments(visible[path].text || '', 'css')
				var lineAt = lineFinder(clean)
				var directory = path.indexOf('/') !== -1 ? path.slice(0, path.lastIndexOf('/') + 1) : ''
				//SiteLint::CSS_URL_PATTERN: sin los grupos 2 y 3, un url() sin cerrar, que se consume para no volver a leerlo.
				var pattern = /url\([\t\n\f\r ]*(?:(['"])([^'")]*)\1[\t\n\f\r ]*\)|([^'")]*)\)|(?:(?!url\([\t\n\f\r ]*['"])[^'")])*)/gi
				var match
				while ((match = pattern.exec(clean))) {
					if (!match[1] && match[3] === undefined) {
						continue
					}
					var value = (match[1] ? match[2] : match[3]).replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '')
					var target = localTarget(directory, value)
					//Una hoja de assets/ se copia sin reescribir y su url() relativa sale de statics/<sitio>/: no llega a lo servido.
					if (target !== null && servedPath(target, served) !== null) {
						report('error', SITE + path, lineAt(match.index), '«' + value + '» es un archivo que sirve el proyecto, y una hoja de estilos de assets/ se copia tal cual: desde ahí no llega.', 'Pon esa url() en un style= o en un <style> de la página, que el sitio sí reescribe.')
					} else if (target !== null && isInPages(target)) {
						reportInPages(SITE + path, lineAt(match.index), value)
					} else if (target !== null) {
						reference(SITE + path, lineAt(match.index), value, target, '', '')
					}
				}
			})
			var urlInputs = htmlPaths.map(function (path) {
				return { file: SITE + path, text: visible[path].text || '', kind: 'html' }
			}).concat(names.filter(function (path) {
				return /^assets\/.+\.(css|js)$/i.test(path)
			}).map(function (path) {
				return { file: SITE + path, text: visible[path].text || '', kind: /\.js$/i.test(path) ? 'js' : 'css' }
			}))
			externalUrls(urlInputs, knownHostList(rules), names, rules).forEach(function (url) {
				if (url.exact) {
					report('error', url.file, url.line, 'Es una ruta local disfrazada: «' + url.url + '» apunta a un archivo que está en el paquete (' + url.path + ').', 'Enlázalo con su ruta relativa dentro del paquete, la de site/' + url.path + '.')
				} else if (url.path !== '') {
					report('aviso', url.file, url.line, 'Quizá una ruta local disfrazada: «' + url.url + '» se llama como un archivo del paquete (' + url.path + ').', 'Si es ese archivo, enlázalo con su ruta relativa (site/' + url.path + '); si es otro de fuera, déjalo.')
				} else {
					report('aviso', url.file, url.line, 'Una dirección absoluta a un servicio que el proyecto no conoce (' + url.host + ').', 'Si el archivo es tuyo, ponlo en el paquete y enlázalo con su ruta relativa; si es un servicio de fuera, pídele al equipo del proyecto que lo añada a su lista.')
				}
			})
			var pageTexts = {}
			htmlPaths.forEach(function (path) {
				if (path.indexOf('parts/') !== 0) {
					pageTexts[SITE + path] = visible[path].text || ''
				}
			})
			repeatedBlocks(pageTexts).forEach(function (block) {
				report('aviso', block.file, block.line, 'Este bloque aparece igual en ' + block.pages.length + ' páginas (' + block.pages.map(function (path) { return path.slice(SITE.length) }).join(', ') + '): parece una parte.', 'Pásalo a site/parts/<nombre>.html y ponlo en cada página con <pcs-part name="<nombre>"></pcs-part>.')
			})
		}

		//Como SiteLint::searchesOf(): sus listas que necesitan un texto, a cuáles buscan sus campos, sus partes y si puede llevar algo que
		//aquí no se ve.
		function searchesOf(tree, isUnknown) {
			var view = { lists: [], searches: [], parts: [], isUnknown: isUnknown }
			var marks = attributeMarksOf(rules).filter(function (mark) { return KIT_MARKS.indexOf(mark.mark) === -1 })
			walk(tree, function (node, inTemplate) {
				if (!node.attrs) {
					return
				}
				if (node.tag === 'pcs-part') {
					view.parts.push((node.attrs.name || '').trim())
				}
				//Una marca del proyecto puede pintar el campo.
				if (node.tag.indexOf('pcs-') === 0 && KIT_MARKS.indexOf(node.tag) === -1 || marks.some(function (mark) { return mark.attribute in node.attrs })) {
					view.isUnknown = true
				}
				if (lists.search in node.attrs) {
					view.searches.push(node.attrs[lists.search].trim())
				}
				var isMark = node.tag === 'pcs-list'
				var resource = node.attrs[isMark ? 'resource' : lists.attribute]
				if (resource && !inTemplate && (isMark || !('data-pcs-url' in node.attrs)) && needsText[resource] === true) {
					view.lists.push({ line: node.line, resource: resource, id: (node.attrs.id || '').trim(), isMark: isMark })
				}
			})
			return view
		}

		//Las listas que se quedarían siempre como antes de buscar; como SiteLint::listsWithoutText().
		function listsWithoutText(views) {
			var paths = Object.keys(views).filter(function (path) { return views[path].lists.length > 0 })
			var reached = !paths.length ? [] : Object.keys(views).filter(function (path) { return path.indexOf('parts/') !== 0 }).map(function (page) {
				var found = [page]
				for (var position = 0; position < found.length; position++) {
					; (views[found[position]] ? views[found[position]].parts : []).forEach(function (name) {
						var part = 'parts/' + name + '.html'
						if (found.indexOf(part) === -1) {
							found.push(part)
						}
					})
				}
				return found
			})
			paths.forEach(function (path) {
				var around = [].concat.apply([], reached.filter(function (found) { return found.indexOf(path) !== -1 }))
				views[path].lists.forEach(function (list) {
					var mayHaveText = !list.isMark && (around.length === 0 || around.some(function (one) {
						return !views[one] || views[one].isUnknown || list.id !== '' && views[one].searches.indexOf(list.id) !== -1
					}))
					if (!mayHaveText) {
						report('aviso', SITE + path, list.line, 'A la lista de «' + list.resource + '» no le llega ningún texto: se queda siempre como antes de buscar.', list.isMark ? 'Cámbiala por un contenedor con data-pcs-list, y ponle data-pcs-url o un formulario con data-pcs-search="<id de la lista>" y un <input name="q">: <pcs-list> no puede llevar un buscador.' : 'Pon un formulario con data-pcs-search="<id de la lista>" y un <input name="q">, o data-pcs-url en la lista si el texto llega en la dirección de la página.')
					}
				})
			})
		}

		//Una <template data-pcs-initial> en la lista de un recurso que da filas sin buscar; como SiteLint::uselessInitial().
		function uselessInitial(file, tree) {
			walk(tree, function (node) {
				var resource = node.tag === 'template' && lists.initial in node.attrs ? (node.parent.attrs || {})[lists.attribute] : undefined
				if (resource !== undefined && hasData(resource) && !needsText[resource]) {
					report('aviso', file, node.line, 'La lista de «' + resource + '» lleva una <template ' + lists.initial + '>, pero «' + resource + '» da resultados sin buscar nada: no se verá nunca.', 'Quítala: es para las listas que no enseñan nada hasta que se escribe algo.')
				}
			})
		}

		//SiteLint::nestedForms(): un formulario dentro de otro, si alguno de los dos va por atributo.
		function nestedForms(file, tree) {
			var formOf = new Map()
			function isAttribute(node) {
				return node.tag === 'form' && Object.prototype.hasOwnProperty.call(node.attrs, 'data-pcs-form')
			}
			walk(tree, function (node) {
				var isForm = node.parent.tag === 'form' || node.parent.tag === 'pcs-form'
				var outer = isForm ? node.parent : formOf.get(node.parent)
				if (!outer || !node.attrs) {
					return
				}
				formOf.set(node, outer)
				if ((node.tag === 'form' || node.tag === 'pcs-form') && (isAttribute(node) || isAttribute(outer))) {
					report('error', file, node.line, 'Un formulario está dentro de otro: el navegador quita el de dentro.', 'Sácalo de ahí: cada formulario va por su lado.')
				}
			})
		}

		//SiteLint::uselessAttributes(): un data-pcs-* desconocido, sin la marca que lo lee o del sistema no hace nada, y nada más lo diría.
		function uselessAttributes(file, tree, known, handled) {
			var engine = known ? rules.attributeMarks.engine || [] : []
			walk(tree, function (node) {
				; (known && node.attrList || []).forEach(function (name) {
					if (name.indexOf('data-pcs-') !== 0 || handled.some(function (prefix) { return name.indexOf(prefix) === 0 })) {
						return
					}
					var companions = Object.prototype.hasOwnProperty.call(known, name) ? known[name] : null
					if (companions === null) {
						report('aviso', file, node.line, 'No conozco el atributo «' + name + '»: no hará nada.', 'Revisa cómo está escrito; los que existen están en GUIDE.html.')
					} else if (engine.indexOf(name) !== -1) {
						report('aviso', file, node.line, 'El atributo «' + name + '» lo escribe el sistema: en el diseño no se pone.', 'Quítalo.')
					} else if (companions.length && !companions.some(function (attribute) { return attribute in node.attrs })) {
						report('aviso', file, node.line, name + ' solo hace algo junto a ' + companions.join(' o ') + '.', 'Pon ' + companions.join(' o ') + ' en ese elemento, o quítalo.')
					}
				})
			})
		}

		//Lo que el proyecto exige a las páginas (`contract` de las reglas, SiteContract en el servidor): el mismo veredicto
		//y los mismos textos que SiteContract::problems(). Los elementos se cuentan con parseHtml, plantillas incluidas.
		function checkContract(contract) {
			var visible = {}
			Object.keys(files).forEach(function (path) {
				if (path.indexOf(SITE) === 0 && !HIDDEN.test(path.slice(SITE.length))) {
					visible[path.slice(SITE.length)] = files[path]
				}
			})
			var contractPages = Object.keys(visible)
				.map(function (path) {
					return /^(?:[^/]+|pages\/[^/]+\/.+)\.html$/i.test(path) ? path.slice(0, -5) : null
				})
				.filter(function (page) {
					return page !== null
				})
				.sort()
			function has(path) {
				return Object.prototype.hasOwnProperty.call(visible, path)
			}
			var level = 'error'
			function fail(path, message, fix) {
				report(level, SITE + path, 0, message, fix + ' ' + CONTRACT_FIX)
			}
			function targetPath(target) {
				if (target.indexOf('parts/') === 0 && namePattern.test(target.slice(6))) {
					return target + '.html'
				}
				return pagePattern.test(target) ? pagePath(target) : target
			}
			var contractMarks = attributeMarksOf(rules)
			contract.forEach(function (requirement) {
				//Una exigencia que el proyecto no puede dictar al pie de la letra va como aviso (SiteContract::requireText).
				level = requirement.level === 'aviso' ? 'aviso' : 'error'
				var type = String(requirement.type || '')
				var target = String(requirement.target || '')
				var message = String(requirement.message || '')
				if (type === 'file') {
					if (!has(target)) {
						fail(target, message || 'Falta este archivo.', 'El proyecto lo necesita en esta ruta.')
					}
					return
				}
				var paths = target === '*' ? contractPages.map(function (page) { return page + '.html' }) : [targetPath(target)]
				paths.forEach(function (path) {
					if (!has(path)) {
						fail(path, message || 'Falta este archivo.', 'El proyecto necesita que exista y lo mira.')
						return
					}
					var text = visible[path].text || ''
					if (type === 'text' && text.indexOf(String(requirement.text)) === -1) {
						fail(path, message || 'Falta un texto que el proyecto necesita.', 'Tiene que estar, tal cual: «' + requirement.text + '».')
					} else if (type === 'forbidText' && text.indexOf(String(requirement.text)) !== -1) {
						fail(path, message || 'Hay un texto que el proyecto no admite.', 'Quita «' + requirement.text + '».')
					} else if (type === 'element') {
						var count = 0
						var matches = Array.isArray(requirement.matches) ? requirement.matches : [requirement.match || {}]
						var base = directoryOf(SITE + path)
						walk(parseHtml(text), function (node) {
							if (node.tag !== '#text' && matches.some(function (match) {
								var asMark = contractAsMark(node, String(match.tag || ''), contractMarks, rules)
								return contractMatches(node, match, base) || asMark !== null && contractMatches(asMark, match, base)
							})) {
								count++
							}
						}, false)
						var min = Number(requirement.min)
						var max = requirement.max === undefined || requirement.max === null ? null : Number(requirement.max)
						if (count < min || (max !== null && count > max)) {
							var range = max === null ? 'al menos ' + min : min === max ? 'exactamente ' + min : 'entre ' + min + ' y ' + max
							fail(path, message || 'No está lo que el proyecto necesita.', 'Hay ' + count + ' «' + requirement.selector + '» y tiene que haber ' + range + '.')
						}
					}
				})
			})
		}

		//──── Lo generado y lo que ha cambiado ────
		var generated = {}
		var changed = []
		var formatVersion = rules.formatVersion || 1
		var resources = Object.keys(files)
			.map(function (path) {
				var match = /^site\/data\/([^/]+)\.js$/i.exec(path)
				return match && namePattern.test(match[1]) ? match[1] : ''
			})
			.filter(Boolean)
		generated[PARTS_FILE] = buildPartsJs(parts, pages, formatVersion, resources, recordPage)

		var previousParts = null
		if (files[PARTS_FILE]) {
			try {
				previousParts = evaluateParts(files[PARTS_FILE].text).PCS_PARTS || {}
			} catch (error) {
				previousParts = {}
			}
		}
		var stale = Object.keys(parts).filter(function (name) {
			return !previousParts || previousParts[name] !== parts[name]
		})
		if (previousParts) {
			Object.keys(previousParts).forEach(function (name) {
				if (!Object.prototype.hasOwnProperty.call(parts, name)) {
					stale.push(name)
				}
			})
		}
		if (stale.length) {
			report('aviso', PARTS_FILE, 0, 'El paquete de partes no estaba al día (' + stale.sort().join(', ') + ').', 'Pulsa «Actualizar el paquete»: la vista previa usa el paquete, no los archivos de site/parts/.')
		}

		var manifest = { name: '', formatVersion: formatVersion, files: {} }
		var protectedFiles = null
		var servedList = null
		if (files['pcs.json']) {
			try {
				var previous = JSON.parse(files['pcs.json'].text)
				manifest.name = typeof previous.name === 'string' ? previous.name : ''
				protectedFiles = previous.protected && typeof previous.protected === 'object' ? previous.protected : null
				//served lo escribe el proyecto: pasa tal cual, y lo valida la importación.
				servedList = Array.isArray(previous.served) ? previous.served : null
				if (previous.formatVersion !== formatVersion) {
					report('aviso', 'pcs.json', 0, 'El sitio se hizo con otra versión del formato (' + previous.formatVersion + '; ahora ' + formatVersion + ').', 'Pulsa «Actualizar el paquete» y vuelve a comprobar.')
				}
			} catch (error) {
				report('aviso', 'pcs.json', 0, 'El manifiesto pcs.json está dañado.', 'Pulsa «Actualizar el paquete»: se vuelve a escribir.')
			}
		}
		var after = {}
		Object.keys(files).forEach(function (path) {
			after[path] = files[path]
		})
		Object.keys(generated).forEach(function (path) {
			after[path] = { text: generated[path] }
		})
		manifest.files = fingerprints(after)
		if (protectedFiles) {
			manifest.protected = protectedFiles
			checkIntegrity(files, protectedFiles, report)
		} else {
			report('aviso', 'pcs.json', 0, 'El paquete no trae las huellas de las piezas que no se tocan: no se puede comprobar que estén intactas.', 'Pide el paquete de nuevo al equipo del sistema.')
		}
		if (servedList && servedList.length) {
			manifest.served = servedList
		}
		generated['pcs.json'] = JSON.stringify(manifest, null, 4) + '\n'

		Object.keys(generated).forEach(function (path) {
			if (!files[path] || files[path].text !== generated[path]) {
				changed.push(path)
			}
		})

		return { problems: problems, generated: generated, changed: changed }
	}

	//`protected` lo escribe la exportación y aquí solo se comprueba: el lector y los archivos del agente, intactos.
	function checkIntegrity(files, protectedFiles, report) {
		var paths = Object.keys(protectedFiles).sort()
		var missing = paths.filter(function (path) {
			return !files[path]
		})
		if (paths.length > 0 && missing.length === paths.length) {
			report('aviso', 'site/.pcs/', 0, 'No veo las carpetas ocultas (site/.pcs/, .claude/…): no se pudo comprobar que estén intactas.', 'Usa Chrome o Edge, que dejan ver la carpeta entera, o pide al equipo que lo compruebe.')
			return
		}
		paths.forEach(function (path) {
			if (!files[path]) {
				report('error', path, 0, 'Falta una pieza que no se toca.', 'Vuelve a pedir el paquete o restaura ' + path + ' desde el original.')
			} else if (sha256(files[path].bytes || utf8(files[path].text || '')) !== protectedFiles[path]) {
				//Un archivo de site/ fuera del lector es la integración del proyecto (SiteContract::requireFile con origen).
				if (path.indexOf(SITE) === 0 && path.indexOf(READER) !== 0) {
					report('error', path, 0, 'Este archivo es del proyecto: no lo cambies.', 'Pide el paquete nuevo al equipo del proyecto, que lo trae al día, o restaura ' + path + ' desde el paquete.')
				} else {
					report('error', path, 0, 'Se cambió una pieza que no se toca.', 'Vuelve a pedir el paquete o restaura ' + path + ' desde el original.')
				}
			}
		})
		Object.keys(files).forEach(function (path) {
			if (path.indexOf(READER) === 0 && !Object.prototype.hasOwnProperty.call(protectedFiles, path) && !HIDDEN.test(path.slice(READER.length))) {
				report('error', path, 0, 'Hay un archivo que no es del paquete dentro de site/.pcs/.', 'Bórralo: en site/.pcs/ solo va lo que trae el paquete.')
			}
		})
	}

	//SiteContract::asMark(): el elemento que lleva esa marca como atributo, como se leería con su etiqueta; null si no la lleva
	//o si está mal puesta.
	function contractAsMark(node, tag, marks, rules) {
		var mark = marks.filter(function (each) { return each.mark === tag })[0]
		if (!mark || !Object.prototype.hasOwnProperty.call(node.attrs, mark.attribute) || attributeMarkProblem(mark, node.tag, rules)) {
			return null
		}
		var removed = [mark.attribute].concat(Object.keys(mark.others))
		if (!mark.keep) {
			//De dos marcas que sustituyen al elemento solo se resuelve la primera.
			var first = marks.filter(function (each) {
				return !each.keep && Object.prototype.hasOwnProperty.call(node.attrs, each.attribute) && !attributeMarkProblem(each, node.tag, rules)
			})[0]
			if (first !== mark || attributeMarkClash(mark, node.attrs)) {
				return null
			}
			removed = removed.concat(replacedAttributes(node, marks, rules))
		}
		var attrs = {}
		Object.keys(node.attrs).forEach(function (name) {
			if (removed.indexOf(name) === -1) {
				attrs[name] = node.attrs[name]
			}
		})
		attrs[mark.value] = node.attrs[mark.attribute]
		Object.keys(mark.others).forEach(function (written) {
			if (Object.prototype.hasOwnProperty.call(node.attrs, written)) {
				attrs[mark.others[written]] = node.attrs[written]
			}
		})
		return { tag: tag, attrs: attrs }
	}

	//SiteLint::fromSite(): una ruta relativa a esa carpeta, como se escribiría desde site/; null si no lo es o si sale de site/.
	function fromSite(base, value) {
		if (!isRelative(value) || climbs(base, value)) {
			return null
		}
		var path = value.split(/[?#]/)[0]
		return joined(base, path) + value.slice(path.length)
	}

	//SiteContract::fromSite(): lo mismo, y de la lista de un srcset, cada dirección por su lado, con su descriptor.
	function contractFromSite(name, value, base) {
		if (name.indexOf('srcset') === -1) {
			return fromSite(base, value)
		}
		return value.split(',').map(function (one) {
			var candidate = trimBlanks(one)
			var url = candidate.split(/[\t\n\f\r ]/)[0]
			var resolved = fromSite(base, url)
			return trimBlanks((resolved === null ? url : resolved) + ' ' + trimBlanks(candidate.slice(url.length)))
		}).join(', ')
	}

	//Un elemento contra un selector ya descompuesto (SiteContract::parseSelector): tag, id, clases y atributos. En una página
	//de site/pages/ (base, su carpeta), una ruta del selector vale también resuelta desde site/.
	function contractMatches(node, match, base) {
		if (match.tag && node.tag !== match.tag) {
			return false
		}
		if (match.id && node.attrs.id !== match.id) {
			return false
		}
		var classes = (node.attrs['class'] || '').replace(/^[ \t\n\f\r]+|[ \t\n\f\r]+$/g, '').split(/[ \t\n\f\r]+/)
		var wanted = Array.isArray(match.classes) ? match.classes : []
		for (var i = 0; i < wanted.length; i++) {
			if (classes.indexOf(wanted[i]) === -1) {
				return false
			}
		}
		var attributes = Array.isArray(match.attributes) ? match.attributes : []
		for (var k = 0; k < attributes.length; k++) {
			var name = attributes[k][0]
			var value = attributes[k][1]
			if (!Object.prototype.hasOwnProperty.call(node.attrs, name)) {
				return false
			}
			if (value === null || value === undefined || node.attrs[name] === value) {
				continue
			}
			var resolved = base !== '' && PAGE_URL_ATTRIBUTES.indexOf(name) !== -1 ? contractFromSite(name, node.attrs[name], base) : null
			var wantedURL = resolved === null ? null : contractFromSite(name, value, '')
			if (resolved === null || resolved !== (wantedURL === null ? value : wantedURL)) {
				return false
			}
		}
		return true
	}

	//Los tramos que puede tener una página: SiteImporter::PAGE_LEVELS.
	var PAGE_LEVELS = 4

	//Lo que puede medir el nombre de una anidada: PublicSite::NESTED_NAME_LENGTH.
	var NESTED_NAME_LENGTH = 150

	//El archivo de una página dentro de site/: PublicSite::pagePath().
	function pagePath(page) {
		return (page.indexOf('/') !== -1 ? 'pages/' : '') + page + '.html'
	}

	//Una ruta relativa a la carpeta de su página: PublicSite::isRelativeReference().
	function isRelative(value) {
		return value !== '' && !/^(?:[a-z][a-z0-9+.-]*:|[/\\#?]|\{\{)/i.test(value)
	}

	//Si una ruta relativa, desde esa carpeta, sale de site/: SiteLint::climbs().
	function climbs(base, value) {
		var depth = base.split('/').length - 1
		return isRelative(value) && value.split(/[?#]/)[0].replace(/%2e/gi, '.').split('/').some(function (segment) {
			depth += segment === '..' ? -1 : segment === '.' || segment === '' ? 0 : 1
			return depth < 0
		})
	}

	//Compiler::formOpensPage(): si enviar un <form> es abrir una página del sitio, como un enlace.
	function formOpensPage(method, value) {
		var action = trimBlanks(value)
		return !/^(?:post|dialog)$/i.test(method) && isRelative(action) && action.indexOf('{{') === -1 && /\.html$/.test(action.split(/[?#]/)[0])
	}

	function isAttributeForm(node) {
		return node.tag === 'form' && 'data-pcs-form' in node.attrs
	}

	//SiteLint::sendingOf(): a dónde envía un <form> o un botón con formaction, y con qué método; null si no envía.
	function sendingOf(node) {
		var attrs = node.attrs || {}
		if (node.tag === 'form' && 'action' in attrs) {
			return { attribute: 'action', value: attrs.action, method: isAttributeForm(node) ? 'post' : attrs.method || '' }
		}
		if (['button', 'input'].indexOf(node.tag) === -1 || !('formaction' in attrs)) {
			return null
		}
		var method = 'formmethod' in attrs ? attrs.formmethod : null
		for (var up = node.parent; method === null && up; up = up.parent) {
			if (up.tag === 'form' || up.tag === 'pcs-form') {
				method = up.tag === 'pcs-form' || isAttributeForm(up) ? 'post' : up.attrs.method || ''
			}
		}
		return { attribute: 'formaction', value: attrs.formaction, method: method || '' }
	}

	//El atributo por el que un formulario o su botón abren una página del sitio; vacío si no. Como SiteLint::pageFormAttribute().
	function pageFormAttribute(node) {
		var sending = sendingOf(node)
		return sending && formOpensPage(sending.method, sending.value) ? sending.attribute : ''
	}

	function trimBlanks(value) {
		return value.replace(/^[\t\n\f\r ]+|[\t\n\f\r ]+$/g, '')
	}

	//Sin repetidos y en su orden, en una pasada: la lista de un srcset la decide el diseñador.
	function unique(values) {
		var seen = new Map()
		return values.filter(function (value) {
			var isNew = !seen.has(value)
			seen.set(value, true)
			return isNew
		})
	}

	function resolve(base, relative) {
		return decodeURIComponentSafe(joined(base, relative))
	}

	//SiteLint::joined(): sin «.» ni «..»; los «..» de más se quedan en site/.
	function joined(base, relative) {
		var segments = (base + relative).split('/')
		var out = []
		segments.forEach(function (segment) {
			if (segment === '..') {
				out.pop()
			} else if (segment !== '.' && segment !== '') {
				out.push(segment)
			}
		})
		return out.join('/')
	}

	//Los prefijos de `served` (pcs.json) con la forma de rules.json; los demás no cuentan. Como PublicSite::servedPrefixes().
	function servedPrefixes(served, rules) {
		var pattern = rules && rules.servedPattern ? new RegExp(rules.servedPattern) : null
		if (!pattern || !Array.isArray(served)) {
			return []
		}
		return served.filter(function (prefix, index) {
			return typeof prefix === 'string' && pattern.test(prefix) && served.indexOf(prefix) === index
		}).sort()
	}

	//La ruta a la raíz del sitio si la referencia cae en un prefijo servido; si no, null. Como PublicSite::servedPath(): se
	//compara decodificada (los %XX de ASCII bastan para ver «.», «/» y «\») y un tramo «.» o «..» no casa con ninguno.
	function servedPath(value, prefixes) {
		if (!prefixes.length || value === '' || value.indexOf('{{') !== -1 || /^([a-z][a-z0-9+.-]*:|\/\/|#|\?)/i.test(value)) {
			return null
		}
		var path = value.charAt(0) === '/' ? value.slice(1) : value
		var decoded = path.split('#')[0].split('?')[0].replace(/%([0-7][0-9a-fA-F])/g, function (all, hex) {
			return String.fromCharCode(parseInt(hex, 16))
		})
		if (decoded.split(/[\/\\]/).some(function (segment) { return segment === '.' || segment === '..' })) {
			return null
		}
		return prefixes.some(function (prefix) { return decoded.indexOf(prefix) === 0 && decoded.length > prefix.length }) ? path : null
	}

	function decodeURIComponentSafe(value) {
		try {
			return decodeURIComponent(value)
		} catch (error) {
			return value
		}
	}

	var api = { run: run, safeUrl: safeUrl, urlStartIsFixed: urlStartIsFixed, originIsFixed: originIsFixed, loadingFieldProblem: loadingFieldProblem, parseHtml: parseHtml, externalUrls: externalUrls, repeatedBlocks: repeatedBlocks, knownHostList: knownHostList, sha256: sha256, utf8: utf8, buildRulesJs: buildRulesJs, buildPartsJs: buildPartsJs, servedPath: servedPath, servedPrefixes: servedPrefixes }
	if (typeof module !== 'undefined' && module.exports) {
		module.exports = api
	} else {
		global.PCSCheck = api
	}
})(typeof window !== 'undefined' ? window : this)
