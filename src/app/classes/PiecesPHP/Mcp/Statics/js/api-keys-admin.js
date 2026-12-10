window.addEventListener('load', function () {

	const root = document.querySelector('[data-api-keys-admin]')
	if (root === null) {
		return
	}
	const text = (name) => root.getAttribute('data-text-' + name) || ''
	const escapeText = (value) => $('<div></div>').text(String(value)).html()

	let dataTable = null
	const table = $('table[data-api-keys-table]')
	if (table.length > 0) {
		dataTable = dataTableServerProccesing(table, table.attr('url'), 20, { responsive: false, autoWidth: false }).DataTable()
	}

	$('.tabs-controls [data-tab]').tab({
		onVisible: function () {
			if (dataTable !== null) {
				dataTable.columns.adjust()
			}
		},
	})
	$(root).find('.ui.checkbox').checkbox()

	const responseOf = (jqXHR) => jqXHR.responseJSON || {}
	const showError = function (response) {
		errorMessage(typeof response.name === 'string' ? response.name : '', typeof response.message === 'string' ? response.message : '')
	}
	const send = function (url, data, onDone) {
		postRequest(url, data)
			.done(function (response) {
				if (response.success === true) {
					successMessage(typeof response.name === 'string' ? response.name : '', typeof response.message === 'string' ? response.message : '')
					onDone(response)
				} else {
					showError(response)
				}
			})
			.fail((jqXHR) => showError(responseOf(jqXHR)))
	}
	//Tras guardar o volver a fábrica la matriz cambia entera: la página se vuelve a pintar, después del aviso.
	const reloadSoon = () => setTimeout(() => window.location.reload(), 1500)

	//La actividad de una clave, como TEXTO: el nombre y el registro no se meten como marcado.
	const modal = $('[data-api-key-activity-modal]').first()
	if (modal.length > 0) {
		modal.modal({ autofocus: true })
	}
	const showActivity = function (url) {
		getRequest(url)
			.done(function (response) {
				if (response.success !== true) {
					showError(response)
					return
				}
				modal.find('[data-api-key-activity-title]').text('#' + response.key.id + ' · ' + response.key.label)
				const usage = response.usage || {}
				modal.find('[data-api-key-activity-usage]').text(text('usage')
					.replace('%minute%', usage.minute).replace('%maxMinute%', usage.maxMinute)
					.replace('%day%', usage.day).replace('%maxDay%', usage.maxDay))
				const rows = modal.find('[data-api-key-activity-rows]').empty()
				const entries = Array.isArray(response.activity) ? response.activity : []
				for (const entry of entries) {
					rows.append($('<tr></tr>')
						.append($('<td class="collapsing"></td>').text(entry.createdAt))
						.append($('<td></td>').text(entry.text)))
				}
				modal.find('[data-api-key-activity-empty]').prop('hidden', entries.length > 0)
				modal.modal('show')
			})
			.fail((jqXHR) => showError(responseOf(jqXHR)))
	}

	//Delegado: DataTables vuelve a pintar las filas en cada página.
	document.addEventListener('click', function (event) {
		const activity = event.target.closest('[data-api-key-activity]')
		if (activity !== null && modal.length > 0) {
			event.preventDefault()
			showActivity(activity.getAttribute('data-api-key-activity'))
			return
		}
		const revoke = event.target.closest('[data-api-key-revoke]')
		if (revoke !== null) {
			event.preventDefault()
			confirmAction({ message: escapeText(revoke.getAttribute('data-confirmation-message') || ''), confirmClass: 'red' }).then(function (confirmed) {
				if (confirmed) {
					send(revoke.getAttribute('data-api-key-revoke'), new FormData(), () => dataTable !== null ? dataTable.ajax.reload(null, false) : null)
				}
			})
			return
		}
		const reset = event.target.closest('[data-api-keys-policy-reset]')
		if (reset !== null) {
			event.preventDefault()
			confirmAction({ message: escapeText(reset.getAttribute('data-confirmation-message') || ''), confirmClass: 'red' }).then(function (confirmed) {
				if (confirmed) {
					send(reset.getAttribute('data-api-keys-policy-reset'), new FormData(), reloadSoon)
				}
			})
		}
	})

	//La política: primero el ensayo (dryRun); si hay claves vivas que pierden herramientas, se confirma con su lista.
	const form = document.querySelector('[data-api-keys-policy-form]')
	const dryRun = form !== null ? form.querySelector('[data-api-keys-dry-run]') : null
	if (form !== null && dryRun !== null) {
		const save = function () {
			dryRun.value = 'no'
			send(form.getAttribute('action'), new FormData(form), reloadSoon)
		}
		form.addEventListener('submit', function (event) {
			event.preventDefault()
			dryRun.value = 'yes'
			const data = new FormData(form)
			dryRun.value = 'no'
			postRequest(form.getAttribute('action'), data)
				.done(function (response) {
					if (response.success !== true) {
						showError(response)
						return
					}
					const losing = Array.isArray(response.losing) ? response.losing : []
					const others = Number(response.others) || 0
					if (losing.length === 0 && others === 0) {
						save()
						return
					}
					let message = '<p>' + escapeText(text('losing-intro')) + '</p><ul class="ui list">'
					for (const key of losing) {
						const tools = Array.isArray(key.tools) ? key.tools.join(', ') : ''
						message += '<li>' + escapeText('#' + key.id + ' · ' + key.label + ' (' + key.owner + '): ' + tools) + '</li>'
					}
					message += '</ul>'
					if (others > 0) {
						message += '<p>' + escapeText(text('losing-others').replace('%count%', others)) + '</p>'
					}
					confirmAction({ title: text('losing-title'), message: message, confirmText: text('losing-confirm'), confirmClass: 'red' }).then(function (confirmed) {
						if (confirmed) {
							save()
						}
					})
				})
				.fail((jqXHR) => showError(responseOf(jqXHR)))
		})
	}

})
