//La página de subida de un ticket del MCP (ADR 0102 §2). Sin librerías: la CSP solo deja este archivo.
//El secreto sale del fragmento (no viaja al servidor) y va siempre en el cuerpo de un POST, sin cookies.
window.addEventListener('DOMContentLoaded', function () {

	const root = document.querySelector('[data-mcp-upload]')
	if (root === null) {
		return
	}
	const text = (name) => root.getAttribute('data-text-' + name) || ''
	const infoURL = root.getAttribute('data-info-url') || ''
	const uploadURL = root.getAttribute('data-upload-url') || ''
	const ticketField = root.getAttribute('data-ticket-field') || 'ticket'
	const message = root.querySelector('[data-mcp-upload-message]')
	const form = root.querySelector('[data-mcp-upload-form]')
	const fieldsBox = root.querySelector('[data-mcp-upload-fields]')
	const summaryBox = root.querySelector('[data-mcp-upload-summary]')
	const submit = root.querySelector('[data-mcp-upload-submit]')

	const say = function (value, kind) {
		message.textContent = value
		message.classList.toggle('is-error', kind === 'error')
		message.classList.toggle('is-success', kind === 'success')
	}

	const secret = window.location.hash.replace(/^#/, '')
	//Fuera de la barra y del historial: quien vea la pantalla o el historial no se lleva el ticket.
	window.history.replaceState(null, '', window.location.pathname + window.location.search)
	if (!/^[A-Za-z0-9_-]{43}$/.test(secret)) {
		say(text('no-ticket'), 'error')
		return
	}

	//El mismo envío para pedir los campos y para subir: POST, sin cookies. Con 'no-referrer' el POST saldría con
	//«Origin: null» (Fetch) y el servidor lo rechaza con 403; 'same-origin' no manda el Referer a nadie de fuera.
	const post = function (url, data) {
		return fetch(url, { method: 'POST', body: data, credentials: 'omit', cache: 'no-store', referrerPolicy: 'same-origin' })
			.then(function (response) {
				return response.json().then(
					(body) => ({ status: response.status, body: body }),
					() => ({ status: response.status, body: null })
				)
			})
	}
	const problemOf = function (body) {
		return body !== null && typeof body.message === 'string' && body.message !== '' ? body.message : text('unknown')
	}

	let fields = []

	//Una fila del resumen, como la tarjeta del panel: la etiqueta aparte y el valor en su bloque con borde, para que un
	//«etiqueta: valor» escrito dentro de un valor no se confunda con otra fila. Lo recortado lo dice: nada en silencio.
	const summaryItem = function (row) {
		const item = document.createElement('li')
		const label = typeof row.label === 'string' ? row.label : ''
		if (label !== '') {
			const labelBox = document.createElement('strong')
			labelBox.className = 'mcp-upload-summary-label'
			labelBox.setAttribute('data-mcp-upload-summary-label', '')
			labelBox.textContent = label
			item.appendChild(labelBox)
		}
		const value = document.createElement('span')
		value.className = 'mcp-upload-summary-value'
		value.setAttribute('data-mcp-upload-summary-value', '')
		value.textContent = typeof row.value === 'string' ? row.value : ''
		const omitted = Number.isInteger(row.omitted) && row.omitted > 0 ? row.omitted : 0
		if (omitted > 0) {
			const more = document.createElement('small')
			more.className = 'mcp-upload-summary-omitted'
			more.setAttribute('data-mcp-upload-summary-omitted', '')
			more.textContent = text('omitted').replace('${n}', String(omitted))
			value.appendChild(more)
		}
		item.appendChild(value)
		return item
	}

	const paint = function (info) {
		root.querySelector('[data-mcp-upload-title]').textContent = info.tool && typeof info.tool.title === 'string' ? info.tool.title : ''
		const expires = new Date(info.expiresAt)
		root.querySelector('[data-mcp-upload-expires]').textContent = isNaN(expires.getTime()) ? '' : text('expires').replace('%date%', expires.toLocaleString().replace(/\.$/, ''))
		summaryBox.textContent = ''
		if (Array.isArray(info.summaryRows)) {
			for (const row of info.summaryRows) {
				summaryBox.appendChild(summaryItem(row !== null && typeof row === 'object' ? row : {}))
			}
		} else {
			//Un servidor anterior a summaryRows: solo «etiqueta: valor» en texto.
			for (const line of Array.isArray(info.summary) ? info.summary : []) {
				const item = document.createElement('li')
				item.textContent = typeof line === 'string' ? line : ''
				summaryBox.appendChild(item)
			}
		}
		summaryBox.hidden = summaryBox.childElementCount === 0
		fields = Array.isArray(info.fields) ? info.fields : []
		fieldsBox.textContent = ''
		for (const field of fields) {
			const id = 'mcp-upload-' + field.name
			const wrapper = document.createElement('div')
			wrapper.className = 'mcp-upload-field'
			const label = document.createElement('label')
			label.htmlFor = id
			label.textContent = field.label + ' '
			const mark = document.createElement('small')
			mark.textContent = '(' + (field.required ? text('required') : text('optional')) + ')'
			label.appendChild(mark)
			const input = document.createElement('input')
			input.type = 'file'
			input.id = id
			input.name = field.name
			input.required = field.required === true
			const accept = Array.isArray(field.accept) ? field.accept : []
			if (accept.length > 0) {
				input.accept = accept.join(',')
			}
			const hint = document.createElement('small')
			hint.className = 'mcp-upload-hint'
			hint.textContent = (accept.length > 0 ? text('limits').replace('%types%', accept.join(', ')) : text('limits-any')).replace('%size%', field.maxText)
			wrapper.append(label, input, hint)
			fieldsBox.appendChild(wrapper)
		}
		form.hidden = false
	}

	//Lo que el servidor va a rechazar igual, dicho antes de subir megas para nada.
	const localProblem = function () {
		for (const field of fields) {
			const input = form.querySelector('input[name="' + CSS.escape(field.name) + '"]')
			const file = input !== null && input.files.length > 0 ? input.files[0] : null
			if (file === null) {
				if (field.required) {
					return text('missing').replace('%label%', field.label)
				}
				continue
			}
			if (file.size > field.maxBytes) {
				return text('too-big').replace('%label%', field.label).replace('%size%', field.maxText)
			}
		}
		return null
	}

	//Sin <form>: la página no tiene acción propia (form-action 'none'); el envío es siempre este fetch.
	submit.addEventListener('click', function () {
		const problem = localProblem()
		if (problem !== null) {
			say(problem, 'error')
			return
		}
		const data = new FormData()
		data.append(ticketField, secret)
		for (const field of fields) {
			const input = form.querySelector('input[name="' + CSS.escape(field.name) + '"]')
			if (input !== null && input.files.length > 0) {
				data.append(field.name, input.files[0])
			}
		}
		submit.disabled = true
		say(text('sending'), null)
		post(uploadURL, data)
			.then(function (answer) {
				const body = answer.body
				if (answer.status === 200 && body !== null && body.success === true) {
					form.hidden = true
					say(text('done') + (typeof body.message === 'string' && body.message !== '' ? ' ' + body.message : ''), 'success')
					return
				}
				//Con el ticket gastado o caducado no hay segundo intento: el formulario sobra.
				const spent = body !== null && body.ticketSpent === true
				say(text('failed') + ' ' + problemOf(body) + (spent ? ' ' + text('spent') : ''), 'error')
				if (spent || answer.status === 410 || answer.status === 401) {
					form.hidden = true
				} else {
					submit.disabled = false
				}
			})
			.catch(function () {
				say(text('network'), 'error')
				submit.disabled = false
			})
	})

	say(text('loading'), null)
	const infoData = new FormData()
	infoData.append(ticketField, secret)
	post(infoURL, infoData)
		.then(function (answer) {
			if (answer.status === 200 && answer.body !== null && answer.body.success === true) {
				say('', null)
				paint(answer.body)
				return
			}
			say(problemOf(answer.body), 'error')
		})
		.catch(() => say(text('network'), 'error'))

})
