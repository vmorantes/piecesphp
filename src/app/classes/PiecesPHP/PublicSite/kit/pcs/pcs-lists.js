//«Cargar más» y búsqueda de las listas por atributo, igual en la vista previa y en el sitio; cada petición avisa (aria-busy,
//pcs:loading, pcs:loaded). Los datos, siempre como texto (nodeValue y setAttribute, nunca innerHTML).
; (function () {
	'use strict'

	if (window.PCS_LISTS_LOADED) {
		return
	}
	window.PCS_LISTS_LOADED = true

	var SEARCH_DELAY_MS = 300
	var LIST = 'data-pcs-list'
	var ITEM = 'data-pcs-item'
	var EMPTY = 'data-pcs-empty'
	var MORE = 'data-pcs-more'
	var LOADING = 'data-pcs-loading'
	var ERROR = 'data-pcs-error'
	var SEARCH = 'data-pcs-search'
	var SEARCH_INPUT = 'q'
	var DONE = 'data-pcs-done'
	//Los mismos blancos que pcs.js y el servidor: \s de JavaScript admite además espacios Unicode (el NBSP) que ellos no.
	var PLACEHOLDER = /\{\{[\t\n\v\f\r ]*(@?)([A-Za-z][A-Za-z0-9_]*)[\t\n\v\f\r ]*\}\}/g
	//Los de pcs.js y del servidor (MarkRegistry::safeUrl, Compiler::URL_FIELD_ATTRIBUTES).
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

	function fill(text, item, fields, asUrl) {
		return text.replace(PLACEHOLDER, function (all, at, field) {
			var value = item && Object.prototype.hasOwnProperty.call(item, field) && item[field] !== undefined && item[field] !== null ? String(item[field]) : ''
			var type = fields && fields[field] && fields[field].type
			return asUrl || at === '@' || type === 'url' || type === 'image' ? safeUrl(value) : value
		})
	}

	function fillNode(root, item, fields) {
		var walker = document.createTreeWalker(root, NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT)
		var node = walker.currentNode
		while (node) {
			if (node.nodeType === 3) {
				if (node.nodeValue.indexOf('{{') !== -1) {
					node.textContent = fill(node.nodeValue, item, fields, false)
				}
			} else if (node.nodeType === 1) {
				for (var i = 0; i < node.attributes.length; i++) {
					var attribute = node.attributes[i]
					if (attribute.value.indexOf('{{') !== -1) {
						node.setAttribute(attribute.name, fill(attribute.value, item, fields, URL_ATTRIBUTES.indexOf(attribute.name.toLowerCase()) !== -1))
					}
				}
			}
			node = walker.nextNode()
		}
	}

	function childTemplate(container, empty) {
		for (var i = 0; i < container.children.length; i++) {
			var child = container.children[i]
			if (child.localName === 'template' && child.hasAttribute(EMPTY) === empty) {
				return child
			}
		}
		return null
	}

	function number(element, name, fallback) {
		var value = element.getAttribute(name)
		return value !== null && /^\d+$/.test(value) ? Number(value) : fallback
	}

	function List(container) {
		this.container = container
		this.resource = container.getAttribute(LIST) || ''
		this.template = childTemplate(container, false)
		this.empty = childTemplate(container, true)
		this.count = Math.max(1, number(container, 'data-pcs-count', 10))
		this.skip = number(container, 'data-pcs-skip', 0)
		this.offset = this.template ? number(this.template, 'data-pcs-next', this.skip + this.count) : 0
		this.final = !this.template || this.template.getAttribute('data-pcs-final') === '1'
		this.query = ''
		this.asked = ''
		this.searching = false
		this.request = 0
		this.controls = []
		this.indicators = []
		this.failures = []
		//Los elementos del estado vacío que se ven y, mientras el aviso de fallo los oculta, el display que tenían.
		this.blank = this.paintedEmpty()
		this.displays = null
	}

	//El vacío que ya venía pintado lleva data-pcs-item como las filas: se reconoce porque la primera página no gastó ninguna fila
	//tras el salto. Con la ficha excluida, una gastada puede ser ella: entonces decide si dice lo mismo que su <template>.
	List.prototype.paintedEmpty = function () {
		var used = this.offset - this.skip
		var doubtful = used === 1 && this.container.hasAttribute('data-pcs-exclude-current')
		if (!this.empty || !this.final || (used > 0 && !doubtful)) {
			return []
		}
		var painted = Array.prototype.filter.call(this.container.children, function (child) {
			return child.hasAttribute(ITEM)
		})
		var words = function (nodes) {
			return Array.prototype.map.call(nodes, function (node) {
				return node.textContent
			}).join('')
		}
		return doubtful && words(painted) !== words(this.empty.content.children) ? [] : painted
	}

	//De dónde salen las filas: los ejemplos en la vista previa, la ruta del sitio fuera de ella. Siempre {items, isFinal}, y next si el servidor lo da.
	List.prototype.fetch = function (offset, limit, query) {
		var self = this
		var excludeCurrent = self.container.hasAttribute('data-pcs-exclude-current')
		var preview = window.PCSPreview && typeof window.PCSPreview.listRows === 'function'
		if (preview) {
			return Promise.resolve(window.PCSPreview.listRows(self.resource, offset, limit, query, excludeCurrent))
		}
		var source = self.template ? self.template.getAttribute('data-pcs-source') : ''
		if (!source) {
			return Promise.resolve({ items: [], isFinal: true })
		}
		var url = new URL(source, document.baseURI)
		url.searchParams.set('offset', String(offset))
		url.searchParams.set('limit', String(limit))
		if (query) {
			url.searchParams.set('q', query)
		}
		if (excludeCurrent) {
			url.searchParams.set('exclude', location.pathname)
		}
		return fetch(url.href, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
			.then(function (response) {
				if (response.status === 404) {
					return { items: [], isFinal: true, error: true, missing: true }
				}
				return response.ok ? response.json() : { items: [], isFinal: true, error: true }
			})
			.catch(function () {
				return { items: [], isFinal: true, error: true }
			})
	}

	//La primera página cuando se salta y además se excluye la ficha abierta: el salto cuenta sin ella, como en la primera pintada, y
	//un offset la contaría. Se piden también las saltadas; si el servidor da menos (su límite), se sigue desde next.
	List.prototype.fetchFirst = function (query) {
		var self = this
		var wanted = self.skip + self.count
		var rows = []
		var ask = function (offset) {
			return Promise.resolve(self.fetch(offset, wanted - rows.length, query)).then(function (page) {
				if (!page || page.error === true || !Array.isArray(page.items)) {
					return page
				}
				rows = rows.concat(page.items)
				var next = typeof page.next === 'number' ? page.next : offset + page.items.length
				if (page.isFinal === false && rows.length < wanted && next > offset) {
					return ask(next)
				}
				return { items: rows.slice(self.skip), isFinal: page.isFinal, next: next, fields: page.fields }
			})
		}
		return ask(0)
	}

	List.prototype.clear = function () {
		Array.prototype.slice.call(this.container.children).forEach(function (child) {
			if (child.hasAttribute(ITEM)) {
				child.remove()
			}
		})
	}

	//Las filas, justo antes del molde, cada elemento de primer nivel con data-pcs-item; devuelve los elementos nuevos.
	List.prototype.insert = function (fragment) {
		var nodes = Array.prototype.slice.call(fragment.children)
		nodes.forEach(function (node) {
			node.setAttribute(ITEM, '')
		})
		this.container.insertBefore(fragment, this.template)
		return nodes
	}

	List.prototype.update = function () {
		var final = this.final
		this.controls.forEach(function (control) {
			if (final) {
				control.style.display = 'none'
				control.setAttribute(DONE, '')
			} else {
				control.style.display = ''
				control.removeAttribute(DONE)
			}
		})
	}

	//Lo que ve el usuario mientras espera: aria-busy en el contenedor y los indicadores (data-pcs-loading) sin hidden.
	List.prototype.waiting = function (busy) {
		if (busy) {
			this.container.setAttribute('aria-busy', 'true')
		} else {
			this.container.removeAttribute('aria-busy')
		}
		this.indicators.forEach(function (indicator) {
			indicator.hidden = !busy
		})
	}

	//El aviso de fallo del diseño (data-pcs-error): sin hidden desde que una petición falla hasta que se pide otra.
	List.prototype.failed = function (error) {
		this.failures.forEach(function (failure) {
			failure.hidden = !error
		})
	}

	//El estado vacío no se ve junto al aviso de fallo. Si el diseño no puso aviso, se queda: sin él no habría nada.
	List.prototype.hideEmpty = function (hide) {
		if (hide && !this.displays && this.failures.length > 0) {
			this.displays = this.blank.map(function (node) {
				var display = node.style.display
				node.style.display = 'none'
				return display
			})
		} else if (!hide && this.displays) {
			var displays = this.displays
			this.displays = null
			this.blank.forEach(function (node, index) {
				node.style.display = displays[index]
			})
		}
	}

	//offset, final y query son los de las filas que se ven: solo los cambia una respuesta buena (y final, un 404), y por eso «Cargar
	//más» tras una búsqueda fallida sigue con el texto de esas filas. Mientras se busca no se pide más: las filas van a cambiar.
	List.prototype.load = function (reset, query) {
		var self = this
		if (!self.template || (!reset && (self.final || self.searching))) {
			return Promise.resolve()
		}
		var text = reset ? query || '' : self.query
		//El salto es de la primera página sin buscar: al buscar escondería los primeros resultados.
		var skipped = text ? 0 : self.skip
		var offset = reset ? skipped : self.offset
		self.asked = text
		self.searching = !!reset
		var ticket = ++self.request
		self.waiting(true)
		self.failed(false)
		self.container.dispatchEvent(new CustomEvent('pcs:loading', { bubbles: true, detail: { reset: !!reset } }))
		return new Promise(function (resolve) {
			var together = reset && skipped > 0 && self.container.hasAttribute('data-pcs-exclude-current')
			resolve(together ? self.fetchFirst(text) : self.fetch(offset, self.count, text))
		}).catch(function () {
			return null
		}).then(function (page) {
			//Una petición sustituida (una búsqueda tras otra) no toca nada: la espera la cierra la vigente.
			if (ticket !== self.request) {
				return
			}
			var count = 0
			var nodes = []
			var error = true
			//Un 404: el recurso no existe o no tiene paginador, y repetir no sirve. Otra búsqueda sí se pide: si responde, la lista sigue.
			var missing = !!page && page.error === true && page.missing === true
			try {
				if (missing) {
					self.final = true
					self.update()
				}
				if (page && page.error !== true && Array.isArray(page.items)) {
					var fields = page.fields || {}
					//Los moldes se rellenan antes de quitar nada: si uno falla, las filas que había siguen.
					var copies = page.items.map(function (item) {
						var copy = document.importNode(self.template.content, true)
						fillNode(copy, item, fields)
						return copy
					})
					if (reset) {
						self.clear()
						self.blank = []
						self.displays = null
					}
					copies.forEach(function (copy) {
						nodes = nodes.concat(self.insert(copy))
					})
					count = copies.length
					//next lo da el servidor contando la ficha excluida; sin él (servidor anterior), se suma lo recibido.
					self.offset = typeof page.next === 'number' && page.next > offset ? page.next : offset + count
					self.final = page.isFinal !== false || count === 0
					self.query = text
					if (reset && count === 0 && self.empty) {
						self.blank = self.insert(document.importNode(self.empty.content, true))
						nodes = nodes.concat(self.blank)
					}
					self.update()
					if (nodes.length) {
						self.container.dispatchEvent(new CustomEvent('pcs:items', { bubbles: true, detail: { nodes: nodes } }))
					}
					error = false
				}
			} finally {
				//También si algo de arriba lanza: aria-busy no se queda puesto y pcs:loaded sale con error.
				self.searching = false
				if (error && reset && !missing) {
					//Nada pedido: la misma búsqueda se puede repetir. Si falló «Cargar más», no: recortaría las filas cargadas.
					self.asked = null
				}
				self.waiting(false)
				self.failed(error && !missing)
				self.hideEmpty(error && !missing)
				self.container.dispatchEvent(new CustomEvent('pcs:loaded', { bubbles: true, detail: { nodes: nodes, count: count, final: self.final, error: error } }))
			}
		})
	}

	function bindSearch(form, list) {
		var input = form.querySelector('input[name="' + SEARCH_INPUT + '"]')
		if (!input) {
			return
		}
		var timer = null
		var run = function () {
			var query = input.value.trim()
			if (query === list.asked) {
				return
			}
			list.load(true, query)
		}
		input.addEventListener('input', function () {
			clearTimeout(timer)
			timer = setTimeout(run, SEARCH_DELAY_MS)
		})
		form.addEventListener('submit', function (event) {
			event.preventDefault()
			clearTimeout(timer)
			run()
		})
	}

	function start() {
		var rules = window.PCS_RULES && window.PCS_RULES.lists
		if (rules) {
			ITEM = rules.item
			EMPTY = rules.empty
			MORE = rules.more
			//Unas reglas exportadas antes del indicador o del aviso no los traen: el nombre de siempre.
			LOADING = rules.loading || LOADING
			ERROR = rules.error || ERROR
			SEARCH = rules.search
			SEARCH_INPUT = rules.searchInput
		}
		var lists = {}
		var listOf = function (id) {
			var container = id ? document.getElementById(id) : null
			if (!container || !container.hasAttribute(LIST)) {
				return null
			}
			if (!lists[id]) {
				lists[id] = new List(container)
			}
			return lists[id]
		}
		Array.prototype.forEach.call(document.querySelectorAll('[' + MORE + ']'), function (control) {
			var list = listOf(control.getAttribute(MORE))
			if (!list) {
				return
			}
			list.controls.push(control)
			control.addEventListener('click', function (event) {
				event.preventDefault()
				list.load(false)
			})
		})
		Array.prototype.forEach.call(document.querySelectorAll('[' + LOADING + ']'), function (indicator) {
			var list = listOf(indicator.getAttribute(LOADING))
			if (list) {
				list.indicators.push(indicator)
			}
		})
		Array.prototype.forEach.call(document.querySelectorAll('[' + ERROR + ']'), function (failure) {
			var list = listOf(failure.getAttribute(ERROR))
			if (list) {
				list.failures.push(failure)
			}
		})
		Array.prototype.forEach.call(document.querySelectorAll('form[' + SEARCH + ']'), function (form) {
			var list = listOf(form.getAttribute(SEARCH))
			if (list) {
				bindSearch(form, list)
			}
		})
		Object.keys(lists).forEach(function (id) {
			lists[id].update()
		})
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start)
	} else {
		start()
	}
})()
