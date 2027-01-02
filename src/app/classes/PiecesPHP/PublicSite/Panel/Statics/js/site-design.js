window.addEventListener('load', function () {

	const root = document.querySelector('[data-site-design]')
	if (root === null) {
		return
	}

	const POLL_MS = 4000
	const MAX_FAILURES = 3

	const queue = root.querySelector('[data-site-design-queue]')
	const queueList = root.querySelector('[data-site-design-queue-list]')
	const stale = root.querySelector('[data-site-design-stale]')
	const scheduleLine = root.querySelector('[data-site-design-line]')
	const news = root.querySelector('[data-site-design-news]')
	const form = root.querySelector('[data-site-design-form]')
	const initial = JSON.parse(root.getAttribute('data-state'))

	$('[data-site-design-detail].ui.accordion').accordion()

	//──── La cola ──────────────────────────────────────────────────────────────────────────────────────────
	//Los nombres vienen de los archivos que alguien subió: siempre como texto.
	const paint = function (state) {
		queue.hidden = state.pending.length === 0
		stale.hidden = state.stale !== true
		scheduleLine.textContent = state.scheduleLine
		queueList.replaceChildren(...state.pending.map(function (item) {
			const row = document.createElement('div')
			row.className = 'item'
			const name = document.createElement('strong')
			name.className = 'ui breaking text'
			name.textContent = item.name
			const detail = document.createElement('div')
			detail.className = 'description'
			const text = document.createElement('span')
			text.className = 'ui small muted text'
			text.textContent = item.detail
			detail.appendChild(text)
			row.append(name, detail)
			return row
		}))
	}

	//Con la tarea parada también: quien acaba de poner la línea tiene que ver que ya corre.
	const shouldAsk = (state) => state.pending.length > 0 || state.stale === true

	let failures = 0
	const poll = function () {
		fetch(root.getAttribute('data-status-url'), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
			.then(function (response) {
				if (!response.ok) {
					throw new Error(String(response.status))
				}
				return response.json()
			})
			.then(function (state) {
				failures = 0
				paint(state)
				if (state.latest !== initial.latest) {
					const fileInput = form === null ? null : form.querySelector('input[type="file"]')
					//Con un zip ya elegido o una pregunta abierta, recargar tiraría lo que se está haciendo.
					if ((fileInput === null || fileInput.files.length === 0) && document.querySelector('.ui.modal.visible') === null) {
						window.location.reload()
						return
					}
					news.hidden = false
				}
				if (shouldAsk(state)) {
					setTimeout(poll, POLL_MS)
				}
			})
			.catch(function () {
				failures++
				if (failures < MAX_FAILURES) {
					setTimeout(poll, POLL_MS)
				}
			})
	}

	paint(initial)
	if (shouldAsk(initial)) {
		setTimeout(poll, POLL_MS)
	}

	//──── Subir ────────────────────────────────────────────────────────────────────────────────────────────
	if (form !== null) {
		new SimpleUploadPlaceholder({ containerSelector: '[data-site-design-file]' })
		genericFormHandler('[data-site-design-form]', {
			validate: function () {
				const file = form.querySelector('input[type="file"]').files[0]
				if (file !== undefined && file.size > Number(root.getAttribute('data-max-bytes'))) {
					errorMessage(root.querySelector('h1').firstChild.textContent, root.getAttribute('data-too-big'))
					return false
				}
				return true
			},
		})
	}

	//──── Volver a una versión ─────────────────────────────────────────────────────────────────────────────
	root.querySelectorAll('[data-site-design-restore]').forEach(function (button) {
		button.addEventListener('click', async function () {
			const label = button.textContent.trim()
			const confirmed = await confirmAction({
				title: label,
				message: button.getAttribute('data-confirm'),
				confirmText: label,
				cancelText: button.getAttribute('data-confirm-no'),
			})
			if (!confirmed) {
				return
			}
			const body = new FormData()
			body.set('id', button.getAttribute('data-site-design-restore'))
			body.set(root.getAttribute('data-token-field'), root.getAttribute('data-token'))
			button.classList.add('loading', 'disabled')
			fetch(root.getAttribute('data-restore-url'), { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
				.then((response) => response.json())
				.then(function (data) {
					if (data.success !== true) {
						throw new Error(data.message)
					}
					successMessage(data.name, data.message)
					setTimeout(() => window.location.reload(), 1500)
				})
				.catch(function (error) {
					button.classList.remove('loading', 'disabled')
					errorMessage(label, error.message)
				})
		})
	})

	//──── La línea del programador ─────────────────────────────────────────────────────────────────────────
	const copy = root.querySelector('[data-site-design-copy]')
	//Sin HTTPS el navegador no da el portapapeles: la línea se copia a mano.
	copy.hidden = navigator.clipboard === undefined
	copy.addEventListener('click', function () {
		navigator.clipboard.writeText(scheduleLine.textContent).then(function () {
			successMessage(copy.getAttribute('data-copied'))
		})
	})
})
