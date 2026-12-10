/**
 * La ventana del asistente (ADR 0075): textos en data-* desde topbar.php; la respuesta, SIEMPRE como texto, y como
 * acciones solo los enlaces del mismo origen.
 */
class PanelAssistant {

	/**
	 * @param {HTMLElement} root El contenedor .ui.chat con [panel-assistant]
	 */
	constructor(root) {
		this.root = root
		this.url = root.dataset.url || ''
		this.confirmUrl = root.dataset.confirmUrl || ''
		this.limitMessage = root.dataset.limitMessage || ''
		this.limitShown = false
		this.texts = PanelAssistant.parse(root.dataset.text, {})
		const suggestions = PanelAssistant.parse(root.dataset.suggestions, [])
		const networkError = typeof this.texts.networkError === 'string' ? this.texts.networkError : ''
		delete this.texts.networkError
		this.networkError = networkError
		//Los textos de la tarjeta de confirmación; no son del componente chat. Los de archivo llevan ${label}, ${limit} y ${accept}.
		const confirmTexts = this.texts.confirm !== null && typeof this.texts.confirm === 'object' ? this.texts.confirm : {}
		delete this.texts.confirm
		const confirmText = (key, fallback) => typeof confirmTexts[key] === 'string' ? confirmTexts[key] : fallback
		this.confirmTexts = {
			intro: confirmText('intro', '${title}'),
			yes: confirmText('yes', 'OK'),
			no: confirmText('no', '×'),
			destructive: confirmText('destructive', '!'),
			confirmAgain: confirmText('confirmAgain', 'OK?'),
			fileRequired: confirmText('fileRequired', '${label}'),
			fileTooBig: confirmText('fileTooBig', '${label}: ${limit}'),
			fileType: confirmText('fileType', '${label}: ${accept}'),
			omitted: confirmText('omitted', '… (+${n})'),
			showAll: confirmText('showAll', '…'),
			markup: confirmText('markup', '<>'),
			unknown: confirmText('unknown', this.networkError),
			notDone: confirmText('notDone', this.networkError),
		}
		//La conversación, en el navegador (H329): por usuario, y se olvida tras forgetAfterMinutes sin uso.
		this.storageKey = PanelAssistant.STORAGE_PREFIX + String(root.dataset.userId || '0')
		const minutes = parseInt(String(root.dataset.forgetAfterMinutes || ''), 10)
		this.forgetAfterMs = (Number.isFinite(minutes) && minutes > 0 ? minutes : 60) * 60000
		this.$chat = $(root).chat({
			position: root.dataset.position || 'right',
			suggestions: Array.isArray(suggestions) ? suggestions : [],
			text: this.texts,
			//«No sé si se hizo» (kind unknown) es un aviso, no un fallo: no invita a repetir.
			notices: { unknown: 'warning' },
			onSubmit: (text) => this.ask(text),
			onNew: () => this.forget(),
			onOpen: () => this.showLimit(),
			onClose: () => this.restoreFocus(),
		})
		this.restore()
	}

	/**
	 * El prefijo de las claves de localStorage; salir de la sesión borra todas (PiecesPHPSystemUserHelper).
	 */
	static STORAGE_PREFIX = 'pcsphp-assistant-'

	/**
	 * Cuántas intervenciones se guardan como mucho; al pasar, se quitan las más viejas por pares.
	 */
	static MAX_TURNS = 20

	/**
	 * Los turnos, tal como los da «get history» (role, text, meta con la firma), con el tope por pares.
	 *
	 * @param {Array<{role: string, text: string, meta: *}>} turns
	 * @returns {Array<{role: string, text: string, meta: *}>}
	 */
	static capped(turns) {
		const kept = turns.slice()
		while (kept.length > PanelAssistant.MAX_TURNS) {
			kept.splice(0, 2)
		}
		return kept
	}

	/**
	 * Guarda la conversación y la hora de la última actividad. Sin almacenamiento, no hace nada.
	 *
	 * @returns {void}
	 */
	save() {
		try {
			const turns = (this.$chat.chat('get history') || []).map((turn) => ({ role: turn.role, text: turn.text, meta: turn.meta === undefined ? null : turn.meta }))
			localStorage.setItem(this.storageKey, JSON.stringify({ at: Date.now(), turns: PanelAssistant.capped(turns) }))
		} catch (e) {
			//Navegador privado o almacenamiento bloqueado: el chat sigue, sin guardar.
		}
	}

	/**
	 * Borra la conversación guardada («Nueva conversación»).
	 *
	 * @returns {void}
	 */
	forget() {
		try {
			localStorage.removeItem(this.storageKey)
		} catch (e) {
			//Sin almacenamiento no hay nada que borrar.
		}
	}

	/**
	 * Repinta la conversación guardada, sin pedir nada al servidor; si caducó o no se puede leer, la borra.
	 *
	 * @returns {void}
	 */
	restore() {
		let saved = null
		try {
			saved = PanelAssistant.parse(localStorage.getItem(this.storageKey) || '', null)
		} catch (e) {
			return
		}
		if (saved === null) {
			return
		}
		const valid = typeof saved === 'object' && Number.isFinite(saved.at) && Array.isArray(saved.turns)
		if (!valid || Date.now() - saved.at > this.forgetAfterMs) {
			this.forget()
			return
		}
		saved.turns.forEach((turn) => {
			if (turn === null || typeof turn !== 'object' || typeof turn.text !== 'string' || !['user', 'assistant'].includes(turn.role)) {
				return
			}
			this.$chat.chat(turn.role === 'user' ? 'add user' : 'add assistant', turn.text, turn.meta === null ? undefined : turn.meta)
		})
	}

	/**
	 * @param {string|undefined} json
	 * @param {*} fallback
	 * @returns {*}
	 */
	static parse(json, fallback) {
		try {
			return json ? JSON.parse(json) : fallback
		} catch (e) {
			return fallback
		}
	}

	/**
	 * Solo los enlaces que llevan al mismo origen que la página: el modelo no puede ofrecer un botón hacia fuera.
	 *
	 * @param {*} links
	 * @param {string} base La dirección de la página (location.href)
	 * @returns {{title: string, url: string}[]}
	 */
	static sameOriginLinks(links, base) {
		if (!Array.isArray(links)) {
			return []
		}
		const origin = new URL(base).origin
		return links.filter((link) => {
			if (link === null || typeof link !== 'object' || typeof link.title !== 'string' || typeof link.url !== 'string') {
				return false
			}
			try {
				return new URL(link.url, base).origin === origin
			} catch (e) {
				return false
			}
		}).map((link) => ({ title: link.title, url: link.url }))
	}

	/**
	 * @returns {void}
	 */
	showLimit() {
		if (this.limitMessage !== '' && !this.limitShown) {
			this.limitShown = true
			this.$chat.chat('add notice', 'unavailable', this.limitMessage)
		}
	}

	/**
	 * Abierto desde el menú de usuario (a 390), el lanzador queda oculto al cerrar el menú: el foco vuelve al menú.
	 *
	 * @returns {void}
	 */
	restoreFocus() {
		const active = document.activeElement
		//Si el foco sigue en la ventana que se cierra, en body o en algo oculto (el item del menú), no volvió a ningún sitio.
		if (active === null || active === document.body || active.offsetParent === null || this.root.contains(active)) {
			const menu = document.querySelector('[user-options-dropdown]')
			if (menu !== null) {
				menu.focus()
			}
		}
	}

	/**
	 * El historial que se manda: lo pintado menos el último turno, que es la pregunta recién enviada.
	 *
	 * @returns {{role: string, content: string, signature: (string|null)}[]}
	 */
	history() {
		const turns = this.$chat.chat('get history') || []
		return turns.slice(0, -1).map((turn) => ({
			role: turn.role,
			content: turn.text,
			signature: turn.meta && typeof turn.meta === 'object' && typeof turn.meta.signature === 'string' ? turn.meta.signature : null,
		}))
	}

	/**
	 * @param {string} text
	 * @returns {void}
	 */
	ask(text) {
		const history = this.history()
		this.save()
		this.$chat.chat('set thinking', true)
		fetch(this.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
			body: JSON.stringify({ question: text, history: history }),
		})
			.then((response) => response.json().catch(() => null))
			.then((data) => {
				if (data === null || typeof data !== 'object') {
					this.$chat.chat('add notice', 'error', this.networkError)
					return
				}
				this.showAnswer(data)
				if (data.ok === true && data.pending !== null && typeof data.pending === 'object') {
					this.showPending(data.pending)
				}
			})
			.catch(() => {
				this.$chat.chat('add notice', 'error', this.networkError)
			})
	}

	/**
	 * Pinta una respuesta del servidor (de la pregunta o de la confirmación): el turno del asistente con su firma y sus
	 * enlaces, o el aviso.
	 *
	 * @param {*} data
	 * @returns {void}
	 */
	showAnswer(data) {
		if (data.ok === true) {
			this.$chat.chat('add assistant', String(data.answer || ''), { signature: data.signature || null })
			this.save()
			const links = PanelAssistant.sameOriginLinks(data.links, location.href)
			if (links.length > 0) {
				this.$chat.chat('add actions', links)
			}
			return
		}
		//unknown: el servidor no sabe si la acción se hizo; se pinta su texto y no se reintenta nada.
		const kind = data.kind === 'unavailable' || data.kind === 'unknown' ? data.kind : 'error'
		this.$chat.chat('add notice', kind, typeof data.error === 'string' && data.error !== '' ? data.error : this.networkError)
	}

	/**
	 * Control como espacio y bidi fuera, en todo lo que pinta la tarjeta: un bidi puede invertir lo que la persona lee
	 * antes de confirmar. El servidor ya limpia el resumen; esto cubre también el título, los argumentos y las etiquetas.
	 */
	static CONTROL_CHARS = /[\u0000-\u001F\u007F-\u009F]/g
	static BIDI_CHARS = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/g
	/**
	 * Los demás de formato invisibles (U+200B, U+2060, U+FEFF, U+00AD…): esconden texto en lo que la persona lee.
	 */
	static FORMAT_CHARS = /\p{Cf}/gu

	/**
	 * Cuánto dura armado el «Sí» de una acción destructiva tras la primera pulsación; pasado, vuelve a su texto.
	 */
	static CONFIRM_GRACE_MS = 5000

	/**
	 * La segunda pulsación de lo destructivo solo cuenta pasado este tiempo desde el armado: un doble clic o un rebote
	 * no confirman.
	 */
	static CONFIRM_MIN_MS = 800

	/**
	 * Los rechazos de la puerta de confirmación (origen, tamaño, tipo), anteriores a ejecutar: solo con el cuerpo vacío.
	 */
	static NOT_DONE_STATUSES = [403, 413, 415]

	/**
	 * Si la segunda pulsación sobre un «Sí» armado confirma: ni un clic de un doble clic (detail > 1) ni una que llegue
	 * antes de CONFIRM_MIN_MS. El teclado da detail 0 y cuenta como una pulsación.
	 *
	 * @param {{detail: number}} event
	 * @param {number} armedAt Cuándo se armó (performance.now())
	 * @param {number} now
	 * @returns {boolean}
	 */
	static secondPressCounts(event, armedAt, now) {
		return !(event.detail > 1) && now - armedAt >= PanelAssistant.CONFIRM_MIN_MS
	}

	/**
	 * Una tecla mantenida (autorrepetición) no pulsa el «Sí»: sin esto, Enter sostenido arma y confirma solo.
	 *
	 * @param {{repeat: boolean, key: string}} event
	 * @returns {boolean}
	 */
	static isHeldKey(event) {
		return event.repeat === true && (event.key === 'Enter' || event.key === ' ')
	}

	/**
	 * @param {*} value
	 * @param {boolean} keepBreaks Si conserva los saltos de línea (los párrafos de un valor); el resto de control, fuera
	 * @returns {string}
	 */
	static neutral(value, keepBreaks = false) {
		const text = String(value === undefined || value === null ? '' : value)
		if (keepBreaks) {
			return text.replace(/\r\n/g, '\n').split('\n').map((line) => PanelAssistant.neutral(line)).join('\n')
		}
		return text.replace(PanelAssistant.CONTROL_CHARS, ' ').replace(PanelAssistant.BIDI_CHARS, '').replace(PanelAssistant.FORMAT_CHARS, '')
	}

	/**
	 * La etiqueta de una fila, con sus dos puntos: la descripción del esquema suele acabar en punto.
	 *
	 * @param {*} label
	 * @returns {string}
	 */
	static rowLabel(label) {
		const text = PanelAssistant.neutral(label)
		const trimmed = text.replace(/[\s.:]+$/, '')
		return (trimmed !== '' ? trimmed : text) + ':'
	}

	/**
	 * En base 1000, la de FileValidator, con un decimal redondeado en enteros: el mismo texto que da el servidor
	 * (McpRouteDispatcher::readableBytes()) para el mismo tamaño.
	 *
	 * @param {number} bytes
	 * @returns {string}
	 */
	static size(bytes) {
		const unit = bytes >= 1000000 ? 1000000 : 1000
		const tenths = Math.max(1, Math.floor((bytes * 10 + unit / 2) / unit))
		return Math.floor(tenths / 10) + (tenths % 10 === 0 ? '' : '.' + (tenths % 10)) + (unit === 1000000 ? ' MB' : ' KB')
	}

	/**
	 * Las filas de la tarjeta: el resumen del servidor (label y value) o, si no lo trae, los argumentos tal cual. La
	 * etiqueta va aparte del valor (text, y full entero si omitted > 0); markup avisa de HTML o enlaces en el entero.
	 *
	 * @param {*} pending
	 * @returns {{label: string, text: string, full: string, omitted: number, markup: boolean}[]}
	 */
	static rows(pending) {
		const summary = Array.isArray(pending.summary) ? pending.summary.filter((row) => row !== null && typeof row === 'object' && row.label !== undefined) : []
		if (summary.length > 0) {
			return summary.map((row) => {
				//Sin etiqueta, una línea del resumen propio de la herramienta: solo su valor.
				const label = row.label === '' ? '' : PanelAssistant.rowLabel(row.label)
				const omitted = Number.isInteger(row.omitted) && row.omitted > 0 ? row.omitted : 0
				return {
					label: label,
					text: PanelAssistant.neutral(row.value, true),
					full: PanelAssistant.neutral(omitted > 0 && typeof row.full === 'string' ? row.full : row.value, true),
					omitted: omitted,
					markup: row.markup === true,
				}
			})
		}
		const args = pending.arguments !== null && typeof pending.arguments === 'object' ? pending.arguments : {}
		return Object.keys(args).map((key) => {
			const value = args[key]
			const text = PanelAssistant.neutral(typeof value === 'string' ? value : JSON.stringify(value), true)
			return { label: PanelAssistant.rowLabel(key), text: text, full: text, omitted: 0, markup: false }
		})
	}

	/**
	 * Los campos de archivo que pide la acción, sin los que no traen nombre.
	 *
	 * @param {*} pending
	 * @returns {{name: string, label: string, required: boolean, accept: string[], maxBytes: number}[]}
	 */
	static fileFields(pending) {
		if (!Array.isArray(pending.files)) {
			return []
		}
		return pending.files.filter((field) => field !== null && typeof field === 'object' && typeof field.name === 'string' && field.name !== '').map((field) => ({
			name: field.name,
			label: PanelAssistant.neutral(typeof field.label === 'string' && field.label !== '' ? field.label : field.name),
			required: field.required === true,
			accept: Array.isArray(field.accept) ? field.accept.filter((extension) => typeof extension === 'string' && extension !== '').map((extension) => extension.toLowerCase()) : [],
			maxBytes: Number.isFinite(field.maxBytes) && field.maxBytes > 0 ? field.maxBytes : 0,
		}))
	}

	/**
	 * @param {string} template
	 * @param {Object<string, string>} values
	 * @returns {string}
	 */
	static fillText(template, values) {
		return Object.keys(values).reduce((text, key) => text.split('${' + key + '}').join(values[key]), template)
	}

	/**
	 * La tarjeta de una acción que espera confirmación, bajo el último turno del asistente: qué va a hacer, con qué
	 * datos, los archivos que pida, y «Sí» o «No». Todo como texto. Lo destructivo va en rojo, con su aviso, y su «Sí»
	 * pide una segunda pulsación. Se responde una sola vez; el testigo no se guarda en el navegador.
	 *
	 * @param {{token: string, tool: string, title: string, effect: string, summary: Array, files: Array, arguments: Object}} pending
	 * @returns {void}
	 */
	showPending(pending) {
		if (typeof pending.token !== 'string' || typeof pending.tool !== 'string') {
			return
		}
		const turns = this.root.querySelectorAll('.conversation > .assistant.turn')
		const turn = turns.length > 0 ? turns[turns.length - 1] : null
		if (turn === null) {
			return
		}
		const destructive = pending.effect === 'destructive'
		const card = document.createElement('div')
		card.className = destructive ? 'ui red segment' : 'ui segment'
		card.setAttribute('data-assistant-pending', '')
		card.setAttribute('data-effect', destructive ? 'destructive' : 'write')
		const intro = document.createElement('p')
		intro.textContent = this.confirmTexts.intro.split('${title}').join(PanelAssistant.neutral(pending.title || pending.tool))
		card.appendChild(intro)
		if (destructive) {
			const warning = document.createElement('div')
			warning.className = 'ui small negative message'
			warning.setAttribute('data-assistant-destructive', '')
			warning.textContent = this.confirmTexts.destructive
			card.appendChild(warning)
		}
		const rows = PanelAssistant.rows(pending)
		if (rows.length > 0) {
			const list = document.createElement('ul')
			rows.forEach((row) => {
				const item = document.createElement('li')
				//Un valor sin espacios no puede empujar «Ver todo» fuera de la tarjeta.
				item.style.overflowWrap = 'anywhere'
				if (row.label !== '') {
					const label = document.createElement('strong')
					label.setAttribute('data-assistant-label', '')
					label.style.fontWeight = 'bold'
					label.textContent = row.label
					item.appendChild(label)
				}
				//El valor, en su bloque con borde: un «etiqueta: valor» escrito dentro no se confunde con una fila.
				const value = document.createElement('span')
				value.setAttribute('data-assistant-row', '')
				value.style.display = 'block'
				value.style.fontWeight = 'normal'
				value.style.marginLeft = '0.25em'
				value.style.paddingLeft = '0.75em'
				value.style.borderLeft = '3px solid rgba(34, 36, 38, 0.15)'
				//Los párrafos del valor (\n) se ven como saltos, también en «Ver todo»; el texto sigue sin interpretarse.
				value.style.whiteSpace = 'pre-line'
				value.textContent = row.omitted > 0 ? row.text + PanelAssistant.fillText(this.confirmTexts.omitted, { n: String(row.omitted) }) : row.text
				item.appendChild(value)
				if (row.markup) {
					const mark = document.createElement('span')
					mark.className = 'ui tiny orange label'
					mark.setAttribute('data-assistant-markup', '')
					mark.textContent = this.confirmTexts.markup
					item.appendChild(mark)
				}
				if (row.omitted > 0) {
					const more = document.createElement('button')
					more.type = 'button'
					more.className = 'ui mini basic button'
					more.setAttribute('data-assistant-show-all', '')
					more.textContent = this.confirmTexts.showAll
					//El valor entero, como texto: lo que el servidor recortó puede traer HTML y aquí no se interpreta.
					more.addEventListener('click', () => {
						value.textContent = row.full
						more.remove()
					})
					item.appendChild(more)
				}
				list.appendChild(item)
			})
			card.appendChild(list)
		}
		const fields = PanelAssistant.fileFields(pending)
		const inputs = []
		if (fields.length > 0) {
			const form = document.createElement('div')
			form.className = 'ui small form'
			fields.forEach((field, index) => {
				const wrapper = document.createElement('div')
				wrapper.className = field.required ? 'required field' : 'field'
				const label = document.createElement('label')
				const input = document.createElement('input')
				input.type = 'file'
				input.id = 'panel-assistant-file-' + Date.now() + '-' + index
				input.name = field.name
				input.setAttribute('data-assistant-file', field.name)
				if (field.accept.length > 0) {
					input.accept = field.accept.join(',')
				}
				if (field.required) {
					input.required = true
				}
				label.htmlFor = input.id
				label.textContent = field.label
				wrapper.appendChild(label)
				wrapper.appendChild(input)
				form.appendChild(wrapper)
				inputs.push({ field: field, input: input })
			})
			card.appendChild(form)
		}
		const problem = document.createElement('p')
		problem.setAttribute('role', 'alert')
		problem.setAttribute('data-assistant-file-error', '')
		problem.hidden = true
		const problemText = document.createElement('span')
		problemText.className = 'ui error text'
		problem.appendChild(problemText)
		card.appendChild(problem)
		const showProblem = (text) => {
			problemText.textContent = text
			problem.hidden = text === ''
		}
		//El primer archivo de cada campo que no cumpla: obligatorio sin elegir, tipo fuera de accept o más de maxBytes.
		const fileProblem = () => {
			for (const { field, input } of inputs) {
				const file = input.files !== null && input.files.length > 0 ? input.files[0] : null
				if (file === null) {
					if (field.required) {
						return PanelAssistant.fillText(this.confirmTexts.fileRequired, { label: field.label })
					}
					continue
				}
				const dot = file.name.lastIndexOf('.')
				const extension = dot >= 0 ? file.name.slice(dot).toLowerCase() : ''
				if (field.accept.length > 0 && !field.accept.includes(extension)) {
					return PanelAssistant.fillText(this.confirmTexts.fileType, { label: field.label, accept: field.accept.join(', ') })
				}
				if (field.maxBytes > 0 && file.size > field.maxBytes) {
					return PanelAssistant.fillText(this.confirmTexts.fileTooBig, { label: field.label, limit: PanelAssistant.size(field.maxBytes) })
				}
			}
			return ''
		}
		inputs.forEach(({ input }) => input.addEventListener('change', () => showProblem(fileProblem())))
		const yes = document.createElement('button')
		yes.type = 'button'
		yes.className = destructive ? 'ui negative small button' : 'ui primary small button'
		yes.textContent = this.confirmTexts.yes
		const no = document.createElement('button')
		no.type = 'button'
		no.className = 'ui basic small button'
		no.textContent = this.confirmTexts.no
		card.appendChild(yes)
		card.appendChild(no)
		let answered = false
		let armed = null
		let armedAt = 0
		const disarm = () => {
			if (armed !== null) {
				clearTimeout(armed)
				armed = null
			}
			yes.textContent = this.confirmTexts.yes
			yes.removeAttribute('data-armed')
		}
		const answer = (decision) => {
			//Una sola respuesta por tarjeta: el testigo vale una vez.
			if (answered) {
				return
			}
			answered = true
			disarm()
			//Con «No» ya no se manda nada: un aviso de archivo pendiente no tiene a qué referirse.
			if (decision === 'no') {
				showProblem('')
			}
			yes.disabled = true
			no.disabled = true
			yes.classList.add('disabled')
			no.classList.add('disabled')
			inputs.forEach(({ input }) => {
				input.disabled = true
			})
			const files = decision === 'yes' ? inputs.filter(({ input }) => input.files !== null && input.files.length > 0).map(({ field, input }) => ({ name: field.name, file: input.files[0] })) : []
			this.sendDecision(pending, decision, decision === 'yes' && inputs.length > 0 ? files : null)
		}
		yes.addEventListener('keydown', (event) => {
			if (PanelAssistant.isHeldKey(event)) {
				event.preventDefault()
			}
		})
		yes.addEventListener('click', (event) => {
			if (answered) {
				return
			}
			const text = fileProblem()
			showProblem(text)
			if (text !== '') {
				disarm()
				return
			}
			//Lo destructivo no sale con un clic: el primero arma el botón y el segundo, dentro del plazo, confirma.
			if (destructive && armed === null) {
				yes.textContent = this.confirmTexts.confirmAgain
				yes.setAttribute('data-armed', '')
				armedAt = performance.now()
				armed = setTimeout(disarm, PanelAssistant.CONFIRM_GRACE_MS)
				return
			}
			if (destructive && !PanelAssistant.secondPressCounts(event, armedAt, performance.now())) {
				return
			}
			answer('yes')
		})
		no.addEventListener('click', () => answer('no'))
		turn.appendChild(card)
	}

	/**
	 * Manda la respuesta de la persona a la ruta de confirmación y pinta lo que vuelva. Con campos de archivo y «Sí»,
	 * multipart/form-data (los argumentos, como JSON en un campo de texto); si no, JSON. Con FormData no se pone
	 * Content-Type: lo pone el navegador con su boundary.
	 *
	 * @param {{token: string, tool: string, arguments: Object}} pending
	 * @param {string} decision 'yes' o 'no'
	 * @param {{name: string, file: File}[]|null} files Los archivos elegidos; null si la acción no pide ninguno o es «No»
	 * @returns {void}
	 */
	sendDecision(pending, decision, files = null) {
		if (this.confirmUrl === '') {
			this.$chat.chat('add notice', 'error', this.networkError)
			return
		}
		const args = pending.arguments !== null && typeof pending.arguments === 'object' ? pending.arguments : {}
		let request = null
		if (files !== null) {
			const form = new FormData()
			form.append('token', pending.token)
			form.append('decision', decision)
			form.append('tool', pending.tool)
			form.append('arguments', JSON.stringify(args))
			files.forEach(({ name, file }) => form.append(name, file, file.name))
			request = { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' }, body: form }
		} else {
			request = {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
				body: JSON.stringify({ token: pending.token, decision: decision, tool: pending.tool, arguments: args }),
			}
		}
		//Un «Sí» sin respuesta legible (no JSON, red caída, 5xx, un 4xx con cuerpo ajeno) pudo ejecutarse: «no sé si se
		//hizo». Un «No» no hace nada en el servidor, así que su fallo es el de red de siempre.
		const unreadable = (status = 0, empty = false) => {
			//Solo el rechazo de la puerta (origen, tamaño, tipo: 403, 413, 415 sin cuerpo) es seguro que no se hizo.
			if (decision === 'yes' && empty && PanelAssistant.NOT_DONE_STATUSES.includes(status)) {
				this.$chat.chat('add notice', 'error', this.confirmTexts.notDone)
				return
			}
			if (decision === 'yes') {
				this.$chat.chat('add notice', 'unknown', this.confirmTexts.unknown)
				return
			}
			this.$chat.chat('add notice', 'error', this.networkError)
		}
		this.$chat.chat('set thinking', true)
		fetch(this.confirmUrl, request)
			.then((response) => response.text().catch(() => null).then((body) => ({ status: Number.isInteger(response.status) ? response.status : 0, body: body })))
			.then(({ status, body }) => {
				const empty = typeof body === 'string' && body.trim() === ''
				let data = null
				if (typeof body === 'string' && !empty) {
					try {
						data = JSON.parse(body)
					} catch (error) {
						data = null
					}
				}
				if (data === null || typeof data !== 'object') {
					unreadable(status, empty)
					return
				}
				this.showAnswer(data)
			})
			.catch(() => unreadable())
	}
}

window.addEventListener('load', () => {
	const root = document.querySelector('[panel-assistant]')
	if (root !== null && typeof $.fn.chat === 'function') {
		window.pcsPanelAssistant = new PanelAssistant(root)
	}
})
