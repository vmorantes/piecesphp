//Las claves de API de cada persona (Mi espacio › Seguridad). El secreto solo vive en el campo del modal: nada en
//localStorage, en la URL, en un aviso ni en la consola.
window.addEventListener('load', function () {

	const container = document.querySelector('[data-api-keys-mine]')
	if (container === null) {
		return
	}

	//Sin iniciar, la casilla solo se marca acertando en su cuadrado: el texto no la marca.
	$(container).find('.ui.checkbox').checkbox()

	//La lista se repinta con la del servidor, sin recargar: recargar volvería a la primera pestaña.
	const refreshList = function () {
		fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
			.then((response) => response.ok ? response.text() : Promise.reject(response.status))
			.then(function (html) {
				const fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-api-keys-list]')
				const current = container.querySelector('[data-api-keys-list]')
				if (fresh !== null && current !== null) {
					current.replaceWith(fresh)
				}
			})
			.catch(() => window.location.reload())
	}

	const modal = $(container).find('[data-api-keys-secret-modal]').first()
	const secretInput = container.querySelector('[data-api-keys-secret]')
	if (modal.length > 0 && secretInput !== null) {
		modal.modal({
			closable: false,
			autofocus: false,
			onHidden: function () {
				secretInput.value = ''
				refreshList()
			},
		})
		modal.find('[data-api-keys-secret-close]').on('click', () => modal.modal('hide'))
		modal.find('[data-api-keys-copy]').on('click', function () {
			const button = this
			secretInput.select()
			if (navigator.clipboard === undefined) {
				return
			}
			navigator.clipboard.writeText(secretInput.value).then(function () {
				successMessage(button.getAttribute('data-copied-message') || '')
			})
		})
	}

	const form = $(container).find('form[data-api-keys-add]')
	if (form.length > 0) {

		const expires = form.find('[data-api-keys-expires]')
		const tomorrow = new Date()
		tomorrow.setHours(0, 0, 0, 0)
		tomorrow.setDate(tomorrow.getDate() + 1)
		//Sin máximo: la caducidad la elige cada uno (el calendario del panel no lleva tope). Solo si el panel ya lo
		//inició: pedirle algo antes lo iniciaría sin el formato d-m-Y del panel.
		if (expires.data('module-calendar') !== undefined) {
			expires.calendar('set minDate', tomorrow)
		}

		form.find('[data-api-keys-expires-in]').on('click', function () {
			const date = new Date()
			date.setHours(0, 0, 0, 0)
			const amount = this.getAttribute('data-api-keys-expires-in')
			if (amount === '30d') {
				date.setDate(date.getDate() + 30)
			} else if (amount === '1y') {
				date.setFullYear(date.getFullYear() + 1)
			} else if (amount === '50y') {
				date.setFullYear(date.getFullYear() + 50)
			}
			expires.calendar('set date', date)
		})

		const clearCredentials = function () {
			form.find('input[name="password"], input[name="totp"]').val('')
		}

		genericFormHandler(form, {
			ignoreRedirection: true,
			ignoreReload: true,
			onSuccess: function (formProcess, formData, response) {
				clearCredentials()
				const key = response.values && typeof response.values.key === 'string' ? response.values.key : ''
				if (key === '' || modal.length === 0 || secretInput === null) {
					refreshList()
					return
				}
				form.get(0).reset()
				expires.calendar('clear')
				secretInput.value = key
				modal.modal('show')
			},
			onError: clearCredentials,
		})
	}

	//Delegado: la lista se repinta entera tras cada acción.
	container.addEventListener('click', function (event) {
		const revoke = event.target.closest('[data-api-keys-revoke]')
		if (revoke === null) {
			return
		}
		event.preventDefault()
		//confirmAction pinta el mensaje como HTML y lleva la etiqueta de la clave: se escapa.
		const message = $('<div></div>').text(revoke.getAttribute('data-confirmation-message') || '').html()
		confirmAction({ message: message, confirmClass: 'red' }).then(function (confirmed) {
			if (!confirmed) {
				return
			}
			postRequest(revoke.getAttribute('data-api-keys-revoke'), new FormData())
				.done(function (response) {
					const title = typeof response.name === 'string' ? response.name : ''
					const message = typeof response.message === 'string' ? response.message : ''
					if (response.success === true) {
						successMessage(title, message)
					} else {
						errorMessage(title, message)
					}
					refreshList()
				})
				.fail(function (jqXHR) {
					const response = jqXHR.responseJSON || {}
					errorMessage(typeof response.name === 'string' ? response.name : '', typeof response.message === 'string' ? response.message : '')
					refreshList()
				})
		})
	})

})
