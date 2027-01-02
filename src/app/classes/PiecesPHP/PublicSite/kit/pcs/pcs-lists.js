//«Cargar más», búsqueda y filtros de las listas por atributo, igual en la vista previa y en el sitio; cada petición avisa (aria-busy,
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
	var INITIAL = 'data-pcs-initial'
	var MORE = 'data-pcs-more'
	var LOADING = 'data-pcs-loading'
	var ERROR = 'data-pcs-error'
	var SEARCH = 'data-pcs-search'
	var SEARCH_INPUT = 'q'
	var FILTER = 'data-pcs-filter'
	//Lo escriben el servidor y pcs.js en el molde de una lista con data-pcs-url: los parámetros de la dirección que lee.
	var PARAMS = 'data-pcs-params'
	var DONE = 'data-pcs-done'
	//Lo escribe el servidor en un control al que le pone lo que pide la dirección: lo que traía del diseño ('1' o '0' si se elige).
	var DEFAULT = 'data-pcs-default'
	//Lo escriben el servidor y pcs.js en el «Cargar más» que ocultan ellos: el que ya traía hidden del diseño no se enseña.
	var HIDDEN = 'data-pcs-hidden'
	//Lo que añaden al style de ese «Cargar más»: un display de la hoja del diseño puede más que hidden, y sin JavaScript se vería.
	var HIDDEN_STYLE = ';display:none!important'
	//Lo escribe el servidor en el molde: los textos de ANNOUNCEMENTS en el idioma de la página. En la vista previa, estos.
	var TEXTS = 'data-pcs-texts'
	var ANNOUNCEMENTS = {
		none: 'No hay resultados.',
		one: 'Se muestra 1 resultado. No hay más.',
		oneMore: 'Se muestra 1 resultado. Hay más.',
		many: 'Se muestran {n} resultados. No hay más.',
		manyMore: 'Se muestran {n} resultados. Hay más.',
	}
	//Entre vaciar la región y escribirla: con el mismo texto que antes y sin esta pausa, el lector de pantalla no lo repite.
	var ANNOUNCE_DELAY_MS = 150
	//La clave propia en history.state; lo de otros scripts se queda.
	var HISTORY_KEY = 'pcsLists'
	//Lo que da el servidor de una vez (rules.json, lists.maxLimit) y las filas que se reponen al volver: seis peticiones como mucho.
	//De ahí en adelante sigue «Cargar más».
	var MAX_LIMIT = 50
	var MAX_RESTORED_ROWS = 300
	//Safari corta a las 100 escrituras del historial en 30 s.
	var SAVE_DELAY_MS = 400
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

	//La <template> de una lista: su molde (sin state), la del vacío (EMPTY) o la de antes de buscar (INITIAL).
	function childTemplate(container, state) {
		for (var i = 0; i < container.children.length; i++) {
			var child = container.children[i]
			var own = child.localName !== 'template' ? null : child.hasAttribute(EMPTY) ? EMPTY : child.hasAttribute(INITIAL) ? INITIAL : ''
			if (own === (state || '')) {
				return child
			}
		}
		return null
	}

	function number(element, name, fallback) {
		var value = element.getAttribute(name)
		return value !== null && /^\d+$/.test(value) ? Number(value) : fallback
	}

	//El valor de un control, limpio como lo limpia el servidor.
	function clean(value) {
		return String(value === null || value === undefined ? '' : value).replace(/[\x00-\x1F\x7F]/g, '').trim()
	}

	//Los filtros que traen valor.
	function filled(filters) {
		var kept = {}
		Object.keys(filters || {}).forEach(function (name) {
			if (filters[name]) {
				kept[name] = filters[name]
			}
		})
		return kept
	}

	//Un texto por cada combinación de búsqueda y filtros: para saber si ya se pidió.
	function keyOf(query, filters) {
		return JSON.stringify([query || ''].concat(Object.keys(filters).sort().map(function (name) {
			return [name, filters[name]]
		})))
	}

	//Lo que da valor a un parámetro de la lista (q o un filtro): un campo ('value'), los botones del filtro ('button') o sus
	//casillas y radios ('check'). seen, lo último leído o escrito: así se sabe cuál cambió.
	function Control(name, kind, elements) {
		this.name = name
		this.kind = kind
		this.elements = elements
		this.seen = ''
		this.initial = ''
	}

	function isOn(element, kind) {
		return kind === 'button' ? element.getAttribute('aria-pressed') === 'true' : element.checked === true
	}

	Control.prototype.read = function () {
		var kind = this.kind
		if (kind === 'value') {
			return clean(this.elements[0].value)
		}
		var on = this.elements.filter(function (element) {
			return isOn(element, kind)
		})[0]
		return on ? clean(on.value) : ''
	}

	//Un valor que el control no tiene lo deja sin elegir: no puede decir otra cosa que lo que se ve.
	Control.prototype.write = function (value) {
		var kind = this.kind
		var element = this.elements[0]
		if (kind !== 'value') {
			var chosen = false
			this.elements.forEach(function (one) {
				var on = !chosen && clean(one.value) === value
				chosen = chosen || on
				if (kind === 'button') {
					one.setAttribute('aria-pressed', on ? 'true' : 'false')
				} else {
					one.checked = on
				}
			})
		} else if (this.read() !== value || element.selectedIndex === -1) {
			//Un <select> sin nada elegido también se lee vacío: sin la segunda condición se quedaría en blanco en vez de en «Todas».
			if (element.localName === 'select') {
				element.selectedIndex = Array.prototype.map.call(element.options, function (option) {
					return clean(option.value)
				}).indexOf(value)
			} else {
				element.value = value
			}
		}
		this.seen = this.read()
	}

	//La primera fila nueva recibe el foco aunque no sea de las que lo admiten; al perderlo queda como estaba.
	function focusOn(node, preventScroll) {
		node.focus({ preventScroll: preventScroll })
		if (document.activeElement === node) {
			return
		}
		node.setAttribute('tabindex', '-1')
		node.addEventListener('blur', function () {
			node.removeAttribute('tabindex')
		}, { once: true })
		node.focus({ preventScroll: preventScroll })
	}

	function List(container) {
		this.container = container
		this.resource = container.getAttribute(LIST) || ''
		this.template = childTemplate(container)
		this.empty = childTemplate(container, EMPTY)
		this.initial = childTemplate(container, INITIAL)
		this.count = Math.max(1, number(container, 'data-pcs-count', 10))
		this.skip = number(container, 'data-pcs-skip', 0)
		this.offset = this.template ? number(this.template, 'data-pcs-next', this.skip + this.count) : 0
		this.final = !this.template || this.template.getAttribute('data-pcs-final') === '1'
		//query y filters, los de las filas que se ven; wanted, lo que dicen los controles; asked, lo último pedido (null si falló)
		//y tried, lo último intentado aunque fallara.
		this.query = ''
		this.filters = {}
		this.wanted = Object.create(null)
		this.fields = []
		this.params = this.addressParams()
		this.readAddress()
		this.asked = keyOf(this.query, this.filters)
		this.tried = this.asked
		this.searching = false
		this.request = 0
		this.controls = []
		this.indicators = []
		this.failures = []
		//Los elementos del estado vacío, o del de antes de buscar, que se ven y, mientras el aviso de fallo los oculta, el display que tenían.
		this.blank = this.paintedEmpty()
		this.displays = null
		//Las filas que se ven y las que había sin «Cargar más»: si son más, al volver a la página se reponen (saved).
		this.shown = this.paintedRows()
		this.base = this.shown
		this.saved = null
		this.restoring = false
		//Lo que no pide el visitante (reponer, o releer los controles al arrancar) no se anuncia.
		this.silent = true
		this.byKeyboard = false
		this.status = null
		this.timer = null
		this.texts = this.announcements()
	}

	List.prototype.paintedRows = function () {
		if (!this.template || this.blank.length > 0) {
			return 0
		}
		var perRow = this.template.content && this.template.content.children ? this.template.content.children.length : 0
		var painted = Array.prototype.filter.call(this.container.children, function (child) {
			return child.hasAttribute(ITEM)
		}).length
		return perRow > 0 ? Math.round(painted / perRow) : Math.max(0, this.offset - this.skip)
	}

	List.prototype.announcements = function () {
		try {
			var texts = JSON.parse((this.template && this.template.getAttribute(TEXTS)) || 'null')
			return texts && typeof texts === 'object' ? texts : null
		} catch (error) {
			return null
		}
	}

	//La región viva, oculta a la vista. Tiene que estar en la página, vacía, antes de escribir en ella.
	List.prototype.addStatus = function () {
		if (this.status || !document.body) {
			return
		}
		var status = document.createElement('div')
		status.setAttribute('role', 'status')
		status.setAttribute('aria-live', 'polite')
		status.setAttribute('data-pcs-status', '')
		if (!this.texts) {
			status.setAttribute('lang', 'es')
		}
		status.style.cssText = 'position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;padding:0!important;border:0!important;overflow:hidden!important;clip-path:inset(50%)!important;white-space:nowrap!important'
		document.body.appendChild(status)
		this.status = status
	}

	//Las que se ven y si hay más; nunca un total, que no se conoce.
	List.prototype.announce = function (initial) {
		var status = this.status
		if (!status || this.silent || initial) {
			return
		}
		var name = this.shown === 0 ? 'none' : (this.shown === 1 ? 'one' : 'many') + (this.final ? '' : 'More')
		var text = (this.texts && typeof this.texts[name] === 'string' ? this.texts[name] : ANNOUNCEMENTS[name]).replace('{n}', String(this.shown))
		clearTimeout(this.timer)
		this.timer = setTimeout(function () {
			status.textContent = text
		}, ANNOUNCE_DELAY_MS)
	}

	//«Cargar más» se ha retirado con el foco puesto: pasa a la primera fila nueva o, si no vino ninguna, a la última que hay.
	List.prototype.moveFocus = function (nodes) {
		var items = Array.prototype.filter.call(this.container.children, function (child) {
			return child.hasAttribute(ITEM)
		})
		var target = nodes[0] || items[items.length - 1]
		if (target) {
			//Con el ratón, el foco cambia y la página no se mueve.
			focusOn(target, !this.byKeyboard)
		}
	}

	//Repone las filas de saved si las que se ven son de la misma búsqueda y los mismos filtros.
	List.prototype.restore = function () {
		var self = this
		var saved = self.saved
		if (!saved || self.searching || saved.key !== self.asked || saved.key !== keyOf(self.query, self.filters)) {
			return
		}
		self.saved = null
		self.restoring = true
		self.silent = true
		visit.back = saved.back
		var wanted = Math.min(saved.rows, MAX_RESTORED_ROWS)
		var step = function () {
			var before = self.shown
			if (before >= wanted || self.final || !self.restoring) {
				self.restoring = false
				visit.settle()
				return
			}
			var loaded = self.load(false, '', null, Math.min(MAX_LIMIT, wanted - before))
			var ticket = self.request
			loaded.then(function () {
				//Otra petición la sustituyó, o falló: hasta aquí.
				self.restoring = self.restoring && ticket === self.request && self.shown > before
				step()
			})
		}
		step()
	}

	//La entrada del historial: cuántas filas añadió cada lista y a qué altura se dejó la página.
	var visit = {
		lists: {},
		back: null,
		touched: false,
		timer: null,

		state: function () {
			var state = window.history ? window.history.state : undefined
			return state === null || Object.prototype.toString.call(state) === '[object Object]' ? state : undefined
		},

		write: function (entry) {
			var state = visit.state()
			if (state === undefined || (!entry && (!state || !state[HISTORY_KEY]))) {
				return
			}
			var next = Object.assign({}, state)
			delete next[HISTORY_KEY]
			if (entry) {
				next[HISTORY_KEY] = entry
			}
			try {
				window.history.replaceState(Object.keys(next).length > 0 ? next : null, '')
			} catch (error) {
				//Un navegador que no deja escribir en el historial: al volver, la primera tanda.
			}
		},

		//Solo al volver: una recarga conserva history.state, y sin borrarlo lo repondría la vuelta siguiente.
		open: function (lists) {
			visit.lists = lists
			var entry = (visit.state() || {})[HISTORY_KEY]
			var navigation = typeof performance !== 'undefined' && performance.getEntriesByType ? performance.getEntriesByType('navigation')[0] : null
			if (!entry || !entry.lists || !navigation || navigation.type !== 'back_forward') {
				visit.write(null)
				return
			}
			Object.keys(lists).forEach(function (id) {
				var saved = Object.prototype.hasOwnProperty.call(entry.lists, id) ? entry.lists[id] : null
				if (saved && typeof saved.key === 'string' && saved.rows > 0) {
					lists[id].saved = { key: saved.key, rows: saved.rows, back: { x: Number(entry.x) || 0, y: Number(entry.y) || 0 } }
				}
			})
		},

		isRestoring: function () {
			return Object.keys(visit.lists).some(function (id) {
				return visit.lists[id].restoring
			})
		},

		//A la altura de antes, salvo que el visitante ya se esté moviendo o que el diseño lleve su propia cuenta.
		settle: function () {
			if (visit.isRestoring()) {
				return
			}
			if (visit.back && !visit.touched && window.history.scrollRestoration !== 'manual') {
				window.scrollTo({ left: visit.back.x, top: visit.back.y, behavior: 'instant' })
			}
			if (document.readyState === 'complete') {
				visit.back = null
			}
			visit.save()
		},

		save: function () {
			clearTimeout(visit.timer)
			//Sin terminar de volver, la altura de ahora no es la que dejó.
			if (visit.isRestoring() || (visit.back && !visit.touched)) {
				return
			}
			var entry = null
			Object.keys(visit.lists).forEach(function (id) {
				var list = visit.lists[id]
				if (list.shown > list.base) {
					entry = entry || { x: Math.round(window.scrollX || 0), y: Math.round(window.scrollY || 0), lists: {} }
					entry.lists[id] = { key: keyOf(list.query, list.filters), rows: list.shown }
				}
			})
			visit.write(entry)
		},

		listen: function () {
			['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach(function (name) {
				window.addEventListener(name, function () {
					visit.touched = true
				}, { passive: true, capture: true })
			})
			window.addEventListener('scroll', function () {
				clearTimeout(visit.timer)
				visit.timer = setTimeout(visit.save, SAVE_DELAY_MS)
			}, { passive: true })
			//Antes de irse: con el clic de un enlace todavía no ha salido de la página.
			window.addEventListener('click', visit.save, true)
			window.addEventListener('pagehide', visit.save)
			window.addEventListener('hashchange', visit.save)
			//Las imágenes que faltaban pueden haber alargado la página.
			window.addEventListener('load', visit.settle)
		},
	}

	List.prototype.addressParams = function () {
		return ((this.template && this.template.getAttribute(PARAMS)) || '').split(' ').filter(Boolean)
	}

	//Con data-pcs-url, las filas que ya se ven son las que pide la dirección. De un parámetro repetido vale el último, como en PHP.
	List.prototype.readAddress = function () {
		if (this.params.length === 0) {
			return
		}
		var self = this
		var search = new URLSearchParams(location.search)
		self.params.forEach(function (name) {
			self.wanted[name] = clean(search.getAll(name).pop())
		})
		self.query = self.wanted[SEARCH_INPUT] || ''
		self.filters = self.wantedFilters()
	}

	List.prototype.wantedFilters = function () {
		var filters = filled(this.wanted)
		delete filters[SEARCH_INPUT]
		return filters
	}

	//Los controles, según la dirección. Un valor que ninguno de los suyos puede decir no se puede quitar desde la página: manda
	//lo que dicen ellos, y apply() recarga.
	List.prototype.setControls = function () {
		var self = this
		self.params.forEach(function (name) {
			var value = self.wanted[name]
			var own = self.fields.filter(function (control) {
				return control.name === name
			})
			if (!value || own.length === 0) {
				return
			}
			own.forEach(function (control) {
				control.write(value)
			})
			if (!own.some(function (control) { return control.seen === value })) {
				self.wanted[name] = own[0].seen
				own.forEach(function (control) {
					control.write(self.wanted[name])
				})
			}
		})
	}

	//Lee los controles: manda el que cambió, y los demás del mismo parámetro lo siguen.
	List.prototype.readControls = function () {
		var self = this
		var changed = {}
		self.fields.forEach(function (control) {
			var value = control.read()
			if (value !== control.seen && !Object.prototype.hasOwnProperty.call(changed, control.name)) {
				changed[control.name] = true
				self.wanted[control.name] = value
			}
		})
		self.fields.forEach(function (control) {
			control.write(self.wanted[control.name] || '')
		})
	}

	//Recarga si los controles piden algo distinto. byUser: también si es lo mismo que falló; al arrancar o al volver a la página, no.
	List.prototype.apply = function (byUser) {
		this.readControls()
		if (byUser) {
			this.saved = null
			this.restoring = false
			this.silent = false
			//Con un lector de pantalla no hay pulsación ni tecla: la página ya no vuelve a la altura guardada.
			visit.touched = true
		}
		var query = this.wanted[SEARCH_INPUT] || ''
		var filters = this.wantedFilters()
		if (keyOf(query, filters) !== (byUser ? this.asked : this.tried)) {
			this.load(true, query, filters)
		}
	}

	//La dirección de la página con lo que se busca, para compartirla; los demás parámetros y el fragmento, como estaban.
	List.prototype.share = function () {
		if (this.params.length === 0 || !window.history || !window.history.replaceState) {
			return
		}
		var self = this
		try {
			var kept = location.search.replace(/^\?/, '').split('&').filter(function (pair) {
				return pair !== '' && self.params.indexOf(new URLSearchParams(pair).keys().next().value) === -1
			})
			self.params.forEach(function (name) {
				var value = name === SEARCH_INPUT ? self.query : self.filters[name]
				if (value) {
					kept.push(encodeURIComponent(name) + '=' + encodeURIComponent(value))
				}
			})
			var search = kept.length ? '?' + kept.join('&') : ''
			if (search !== location.search) {
				window.history.replaceState(window.history.state, '', location.href.split(/[?#]/)[0] + search + location.hash)
			}
		} catch (error) {
			//Un navegador que no deja cambiar la dirección (un archivo abierto con doble clic): la lista ya está bien.
		}
	}

	//El vacío (o lo de antes de buscar) que ya venía pintado lleva data-pcs-item como las filas: se reconoce porque la primera página no gastó ninguna fila
	//tras el salto. Con la ficha excluida, una gastada puede ser ella: entonces decide si dice lo mismo que su <template>.
	List.prototype.paintedEmpty = function () {
		var used = this.offset - (this.query || Object.keys(this.filters).length > 0 ? 0 : this.skip)
		var doubtful = used === 1 && this.container.hasAttribute('data-pcs-exclude-current')
		if (!(this.empty || this.initial) || !this.final || (used > 0 && !(doubtful && this.empty))) {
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
	List.prototype.fetch = function (offset, limit, query, filters) {
		var self = this
		var excludeCurrent = self.container.hasAttribute('data-pcs-exclude-current')
		var preview = window.PCSPreview && typeof window.PCSPreview.listRows === 'function'
		if (preview) {
			return Promise.resolve(window.PCSPreview.listRows(self.resource, offset, limit, query, excludeCurrent, filters || {}))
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
		Object.keys(filters || {}).forEach(function (name) {
			url.searchParams.set(name, filters[name])
		})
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
				return { items: rows.slice(self.skip), isFinal: page.isFinal, next: next, fields: page.fields, initial: page.initial }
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

	//Desde aquí, si se ve o no lo dice solo su display. El style vuelve a ser el del diseño.
	function reveal(control) {
		if (control.hasAttribute(HIDDEN)) {
			control.removeAttribute(HIDDEN)
			control.hidden = false
			var style = control.getAttribute('style') || ''
			var own = style.slice(-HIDDEN_STYLE.length) === HIDDEN_STYLE ? style.slice(0, -HIDDEN_STYLE.length) : null
			if (own) {
				control.setAttribute('style', own)
			} else if (own === '') {
				control.removeAttribute('style')
			}
		}
	}

	List.prototype.update = function () {
		var final = this.final
		this.controls.forEach(function (control) {
			if (final) {
				control.style.display = 'none'
				control.setAttribute(DONE, '')
			} else {
				if (control.hasAttribute(DONE)) {
					control.style.display = ''
					control.removeAttribute(DONE)
				}
				reveal(control)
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

	//El estado vacío, o el de antes de buscar, no se ve junto al aviso de fallo. Si el diseño no puso aviso, se queda: sin él no habría nada.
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

	//offset, final, query y filters son los de las filas que se ven: solo los cambia una respuesta buena (y final, un 404), y por eso «Cargar
	//más» tras una búsqueda fallida sigue con el texto de esas filas. Mientras se busca no se pide más: las filas van a cambiar. limit, solo al reponer.
	List.prototype.load = function (reset, query, filters, limit) {
		var self = this
		if (!self.template || (!reset && (self.final || self.searching))) {
			return Promise.resolve()
		}
		var text = reset ? query || '' : self.query
		var chosen = filled(reset ? filters : self.filters)
		//El salto es de la primera página sin buscar ni filtrar: al buscar escondería los primeros resultados.
		var skipped = text || Object.keys(chosen).length > 0 ? 0 : self.skip
		var offset = reset ? skipped : self.offset
		self.asked = keyOf(text, chosen)
		if (reset) {
			self.tried = self.asked
		}
		self.searching = !!reset
		var ticket = ++self.request
		self.waiting(true)
		self.failed(false)
		clearTimeout(self.timer)
		if (self.status) {
			self.status.textContent = ''
		}
		self.container.dispatchEvent(new CustomEvent('pcs:loading', { bubbles: true, detail: { reset: !!reset } }))
		return new Promise(function (resolve) {
			var together = reset && skipped > 0 && self.container.hasAttribute('data-pcs-exclude-current')
			resolve(together ? self.fetchFirst(text) : self.fetch(offset, limit || self.count, text, chosen))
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
			var focused = !reset && self.controls.some(function (control) {
				return control === document.activeElement
			})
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
					self.shown = (reset ? 0 : self.shown) + count
					self.base = reset ? count : self.base
					//next lo da el servidor contando la ficha excluida; sin él (servidor anterior), se suma lo recibido.
					self.offset = typeof page.next === 'number' && page.next > offset ? page.next : offset + count
					self.final = page.isFinal !== false || count === 0
					self.query = text
					self.filters = chosen
					var state = page.initial === true ? self.initial : self.empty
					if (reset && count === 0 && state) {
						self.blank = self.insert(document.importNode(state.content, true))
						nodes = nodes.concat(self.blank)
					}
					self.update()
					if (reset) {
						self.share()
					}
					self.announce(page.initial === true)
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
				if (focused && self.final) {
					self.moveFocus(nodes)
				}
				visit.save()
				self.container.dispatchEvent(new CustomEvent('pcs:loaded', { bubbles: true, detail: { nodes: nodes, count: count, final: self.final, error: error } }))
				if (reset) {
					//Lo que el navegador repone en los controles tras arrancar: las filas guardadas pueden ser de esta búsqueda.
					self.restore()
				}
			}
		})
	}

	//Lo que hace un formulario con los controles de una lista: al vaciarlo se leen después, y si solo lleva filtros y no tiene
	//action, enviarlo aplica los filtros en vez de navegar.
	function bindForm(form, list) {
		form.addEventListener('reset', function (event) {
			setTimeout(function () {
				if (event.defaultPrevented) {
					return
				}
				list.fields.forEach(function (control) {
					//El navegador no devuelve los botones a como estaban: aquí, a como los trajo el diseño.
					if (control.kind === 'button' && control.elements[0].form === form) {
						control.write(control.initial)
						control.seen = null
					}
				})
				list.apply(true)
			}, 0)
		})
		if (!form.hasAttribute(SEARCH) && clean(form.getAttribute('action')) === '') {
			form.addEventListener('submit', function (event) {
				event.preventDefault()
				list.apply(true)
			})
		}
	}

	//El control de un filtro: su grupo ya creado, si es un botón o una casilla más de los suyos, o uno nuevo.
	function bindFilter(element, list) {
		var name = clean(element.getAttribute('name'))
		var tag = element.localName
		var kind = tag === 'button' ? 'button' : tag === 'input' && isCheck(element) ? 'check' : tag === 'select' || tag === 'input' ? 'value' : ''
		if (!name || !kind) {
			return
		}
		var control = kind === 'value' ? null : list.fields.filter(function (one) {
			return one.name === name && one.kind === kind
		})[0]
		if (control) {
			control.elements.push(element)
		} else {
			control = new Control(name, kind, [element])
			list.fields.push(control)
		}
		var choose = function (on) {
			control.elements.forEach(function (one) {
				if (kind === 'button') {
					one.setAttribute('aria-pressed', on && one === element ? 'true' : 'false')
				} else if (kind === 'check') {
					one.checked = on && one === element
				}
			})
			//Manda el que se acaba de tocar, aunque diga lo mismo que antes: otro control del filtro pudo elegir lo que este no tiene.
			control.seen = null
			list.apply(true)
		}
		if (kind !== 'button') {
			element.addEventListener('change', function () {
				choose(element.checked === true)
			})
			return
		}
		var original = element.getAttribute(DEFAULT)
		element.removeAttribute(DEFAULT)
		if (original !== null ? original === '1' : isOn(element, kind)) {
			control.initial = clean(element.value)
		}
		element.addEventListener('click', function (event) {
			event.preventDefault()
			//El que ya está no pide nada, salvo que las filas que se ven no sean las suyas porque falló: así se reintenta.
			choose(true)
		})
	}

	function isCheck(element) {
		return ['radio', 'checkbox'].indexOf(element.type) !== -1
	}

	function bindSearch(form, list) {
		var input = form.querySelector('input[name="' + SEARCH_INPUT + '"]')
		if (!input) {
			return
		}
		var timer = null
		var run = function () {
			list.apply(true)
		}
		list.fields.push(new Control(SEARCH_INPUT, 'value', [input]))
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

	//Lo que el servidor puso según la dirección se queda a la vista, pero vaciar el formulario vuelve a lo del diseño. Primero se
	//guarda todo lo que se ve y al final se repone: cambiar el valor de fábrica de uno puede cambiar lo elegido en otro.
	function restoreDefaults() {
		var controls = Array.prototype.filter.call(document.querySelectorAll('[' + DEFAULT + ']'), function (element) {
			return element.localName !== 'button'
		})
		var seen = controls.map(function (element) {
			var select = element.localName === 'option' ? element.closest('select') : null
			return select ? [select, 'selectedIndex', select.selectedIndex] : isCheck(element) ? [element, 'checked', element.checked] : [element, 'value', element.value]
		})
		controls.forEach(function (element) {
			var original = element.getAttribute(DEFAULT)
			element.removeAttribute(DEFAULT)
			if (element.localName === 'option') {
				element.defaultSelected = original === '1'
			} else if (isCheck(element)) {
				element.defaultChecked = original === '1'
			} else {
				element.defaultValue = original
			}
		})
		seen.forEach(function (one) {
			if (one[0][one[1]] !== one[2]) {
				one[0][one[1]] = one[2]
			}
		})
	}

	//«Cargar más» viene oculto: el de una lista ya leída que tiene más se enseña sin esperar al resto de la página.
	function showMore() {
		Array.prototype.forEach.call(document.querySelectorAll('[' + MORE + ']'), function (control) {
			var container = document.getElementById(control.getAttribute(MORE))
			var template = container && container.hasAttribute(LIST) ? childTemplate(container) : null
			if (template && template.getAttribute('data-pcs-final') === '0') {
				reveal(control)
			}
		})
	}

	function start() {
		var rules = window.PCS_RULES && window.PCS_RULES.lists
		if (rules) {
			ITEM = rules.item
			EMPTY = rules.empty
			INITIAL = rules.initial || INITIAL
			MORE = rules.more
			//Unas reglas exportadas antes del indicador o del aviso no los traen: el nombre de siempre.
			LOADING = rules.loading || LOADING
			ERROR = rules.error || ERROR
			SEARCH = rules.search
			SEARCH_INPUT = rules.searchInput
			//Unas reglas de antes de los filtros no lo traen.
			FILTER = rules.filter || FILTER
			MAX_LIMIT = rules.maxLimit || MAX_LIMIT
		}
		restoreDefaults()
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
				list.saved = null
				list.restoring = false
				list.silent = false
				visit.touched = true
				//Con Intro, Espacio o un lector de pantalla, detail es 0.
				list.byKeyboard = event.detail === 0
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
				bindForm(form, list)
			}
		})
		var bound = []
		Array.prototype.forEach.call(document.querySelectorAll('[' + FILTER + ']'), function (element) {
			var list = listOf(clean(element.getAttribute(FILTER)))
			if (!list) {
				return
			}
			bindFilter(element, list)
			var form = element.form
			var isBound = bound.some(function (pair) {
				return pair[0] === form && pair[1] === list
			})
			//El de su propia búsqueda ya está enlazado; el de otra lista, o uno sin búsqueda, no.
			if (form && !isBound && listOf(form.getAttribute(SEARCH)) !== list) {
				bound.push([form, list])
				bindForm(form, list)
			}
		})
		visit.open(lists)
		visit.listen()
		Object.keys(lists).forEach(function (id) {
			lists[id].addStatus()
			lists[id].update()
			lists[id].setControls()
			lists[id].apply(false)
			lists[id].restore()
		})
		//El navegador puede restaurar los controles al volver atrás, después de arrancar.
		window.addEventListener('pageshow', function () {
			Object.keys(lists).forEach(function (id) {
				lists[id].apply(false)
			})
		})
	}

	if (document.readyState === 'loading') {
		showMore()
		document.addEventListener('DOMContentLoaded', start)
	} else {
		start()
	}
})()
