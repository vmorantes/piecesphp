window.addEventListener('load', function () {

	//Salud de la instalación: las pestañas (Resumen y un grupo en cada una). Acotado a esta vista: `.menu .item` sin más
	//tomaría también el menú lateral.
	const tabs = $('[data-system-health-tabs] .item')
	tabs.tab()

	//?tab=<grupo> abre esa pestaña: la usan el aviso de los archivos privados y la recarga tras comprobarlos.
	const asked = new URLSearchParams(window.location.search).get('tab')
	const askedTab = tabs.toArray().find(function (item) {
		return item.getAttribute('data-tab') === 'system-health-' + asked
	})
	if (askedTab !== undefined) {
		tabs.tab('change tab', askedTab.getAttribute('data-tab'))
	}

	//Archivos privados desde la web: el servidor prepara los archivos, este navegador los pide y el servidor guarda el resultado.
	const probe = document.querySelector('[data-private-files-probe]')
	if (probe === null) {
		return
	}
	const button = probe.querySelector('[data-private-files-probe-run]')
	const token = probe.getAttribute('data-token')
	const headers = { 'X-Requested-With': 'XMLHttpRequest' }
	//Lo que respondió el servidor. Sin conexión, o con algo que no es JSON (otra página), un mensaje que se entienda.
	const post = async function (request) {
		let response = null
		let data = null
		try {
			response = await request
			data = await response.json()
		} catch (error) {
			throw new Error(_i18n('system-status', 'El servidor no respondió lo que se esperaba. Vuelve a cargar la página e inténtalo de nuevo.'))
		}
		if (!response.ok) {
			throw new Error(typeof data.error === 'string' ? data.error : String(response.status))
		}
		return data
	}
	button.addEventListener('click', async function () {
		button.disabled = true
		button.classList.add('loading')
		try {
			const opening = new FormData()
			opening.append('formToken', token)
			const started = await post(fetch(probe.getAttribute('data-start-url'), { method: 'POST', body: opening, credentials: 'same-origin', headers: headers }))
			const result = await PrivateFilesProbe.run(started)
			const body = new FormData()
			body.append('formToken', token)
			body.append('probe', started.probe)
			body.append('canary', result.canary ? 'yes' : 'no')
			body.append('verdicts', JSON.stringify(result.verdicts))
			await post(fetch(probe.getAttribute('data-finish-url'), { method: 'POST', body: body, credentials: 'same-origin', headers: headers }))
			//La fila, el resumen y el aviso flotante los vuelve a pintar el servidor.
			const url = new URL(window.location.href)
			url.searchParams.set('tab', 'security')
			url.hash = ''
			window.location.assign(url.toString())
		} catch (error) {
			errorMessage(_i18n('system-status', 'Error'), error.message)
			button.disabled = false
			button.classList.remove('loading')
		}
	})
})
