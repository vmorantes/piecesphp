//«Cargar más» y búsqueda de las listas por atributo, igual en la vista previa y en el sitio. Los datos, siempre como texto
//(nodeValue y setAttribute, nunca innerHTML).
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
		this.request = 0
		this.controls = []
	}

	//De dónde salen las filas: los ejemplos en la vista previa, la ruta del sitio fuera de ella. Siempre {items, isFinal}, y next si el servidor lo da.
	List.prototype.fetch = function (offset, limit) {
		var self = this
		var preview = window.PCSPreview && typeof window.PCSPreview.listRows === 'function'
		if (preview) {
			return Promise.resolve(window.PCSPreview.listRows(self.resource, offset, limit, self.query))
		}
		var source = self.template ? self.template.getAttribute('data-pcs-source') : ''
		if (!source) {
			return Promise.resolve({ items: [], isFinal: true })
		}
		var url = new URL(source, document.baseURI)
		url.searchParams.set('offset', String(offset))
		url.searchParams.set('limit', String(limit))
		if (self.query) {
			url.searchParams.set('q', self.query)
		}
		if (self.container.hasAttribute('data-pcs-exclude-current')) {
			url.searchParams.set('exclude', location.pathname)
		}
		return fetch(url.href, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
			.then(function (response) {
				return response.ok ? response.json() : { items: [], isFinal: true }
			})
			.catch(function () {
				return { items: [], isFinal: true }
			})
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

	List.prototype.load = function (reset) {
		var self = this
		if (!self.template || (!reset && self.final)) {
			return Promise.resolve()
		}
		if (reset) {
			self.offset = self.skip
			self.final = false
		}
		var ticket = ++self.request
		return self.fetch(self.offset, self.count).then(function (page) {
			if (ticket !== self.request) {
				return
			}
			if (reset) {
				self.clear()
			}
			var items = page && Array.isArray(page.items) ? page.items : []
			var fields = page && page.fields ? page.fields : {}
			var nodes = []
			items.forEach(function (item) {
				var copy = document.importNode(self.template.content, true)
				fillNode(copy, item, fields)
				nodes = nodes.concat(self.insert(copy))
			})
			//next lo da el servidor contando la ficha excluida; sin él (servidor anterior), se suma lo recibido.
			self.offset = page && typeof page.next === 'number' && page.next > self.offset ? page.next : self.offset + items.length
			self.final = !page || page.isFinal !== false || items.length === 0
			if (reset && items.length === 0 && self.empty) {
				nodes = nodes.concat(self.insert(document.importNode(self.empty.content, true)))
			}
			self.update()
			if (nodes.length) {
				self.container.dispatchEvent(new CustomEvent('pcs:items', { bubbles: true, detail: { nodes: nodes } }))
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
			if (query === list.query) {
				return
			}
			list.query = query
			list.load(true)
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
