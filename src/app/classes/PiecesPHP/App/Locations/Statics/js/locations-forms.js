window.addEventListener('load', function () {

	//La región de un país: se puede escribir una que no esté en la lista.
	if ($('.ui.dropdown.regions').length > 0) {
		configFomanticDropdown('.ui.dropdown.regions', {
			allowAdditions: true,
		})
	}

	//Las coordenadas son obligatorias y sus campos van ocultos: sin ellas no se envía y se piden junto al mapa.
	const coordinates = $('form.locations').find('[latitude-mapbox-handler], [longitude-mapbox-handler]')
	if (coordinates.length > 0) {
		genericFormHandler('form.locations', {
			validate: function () {
				const empty = coordinates.toArray().find((input) => input.value === '')
				if (typeof empty === 'undefined') {
					return true
				}
				//El navegador no valida un campo oculto: como texto por un instante, avisa con el mensaje de la vista.
				const type = empty.type
				empty.type = 'text'
				empty.setCustomValidity(coordinates.filter('[data-required-message]').attr('data-required-message'))
				empty.checkValidity()
				empty.setCustomValidity('')
				empty.type = type
				//El mensaje se lee junto al mapa; en la lista de arriba queda solo el nombre del campo.
				const item = empty.form.querySelector(`[error-form-container] li[data-name="${empty.dataset.id}"]`)
				if (item !== null) {
					item.replaceChildren(item.querySelector('strong'))
				}
				return false
			},
		})
		//El aviso se va en cuanto el mapa da una posición, como en cualquier otro campo.
		window.addEventListener(MapBoxAdapter.events.ConfigurationWithFormReady, function () {
			MapBoxAdapter.instances.forEach((adapter) => adapter.on(MapBoxAdapter.events.ChangeMarkerPosition, () => coordinates.closest('.field').children('label').trigger('change')))
		})
	}

	//Eliminar un punto: con confirmación, y la respuesta de la acción decide (los textos los trae el botón).
	document.querySelectorAll('[delete-point-button]').forEach(function (button) {
		button.addEventListener('click', function (e) {
			e.preventDefault()
			const data = e.currentTarget.dataset
			confirmAction({
				title: data.title,
				message: data.message,
				confirmText: data.confirm,
				cancelText: data.cancel,
				confirmClass: 'red',
			}).then(function (confirmed) {
				if (!confirmed) {
					return
				}
				showGenericLoader('ELIMINAR_PUNTO')
				postRequest(data.route).then(function (res) {
					if (res.success) {
						successMessage(res.name, res.message)
						setTimeout(function () {
							if (res.values.redirect) {
								window.location.href = res.values.redirect_to
							}
						}, 1000)
					} else {
						errorMessage(res.name, res.message)
					}
				}).always(function () {
					removeGenericLoader('ELIMINAR_PUNTO')
				})
			})
		})
	})

})
