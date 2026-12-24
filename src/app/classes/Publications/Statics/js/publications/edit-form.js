showGenericLoader('_CARGA_INICIAL_')
window.addEventListener('load', function () {

	const translatableProperties = JSON.parse(atob(getVariableFromHTML('translatableProperties')))
	const translationsLangs = JSON.parse(atob(getVariableFromHTML('translationsLangs')))
	const defaultLang = atob(getVariableFromHTML('defaultLang'))
	const baseLang = atob(getVariableFromHTML('baseLang'))
	const previousTranslationsPromises = []
	const imageEditor = new ContentImageEditor()

	const tabsLang = $('.lang-tabs [data-tab]').tab({
		onVisible: function (tabName) {
			//Crear nuevo objeto URL con la URL actual
			const url = new URL(window.location.href)
			//Actualizar o agregar el parámetro lang
			url.searchParams.set('lang', tabName)
			//Actualizar la URL del navegador sin recargar la página
			window.history.pushState({}, '', url)
		}
	})
	const formsByLang = new Map()
	const saveButtons = $('[lang-container] button[type="submit"][save]')

	for (const lang in translationsLangs) {
		configByLang(lang)
	}
	saveButtons.on('click', function (event) {
		const loaderName = 'sendAllForms'
		const formsByLangKeys = Array.from(formsByLang.keys())
		const sendPromises = []

		showGenericLoader(loaderName)

		for (const lang of formsByLangKeys) {
			const wasFormChanged = formsByLang.get(lang).wasFormChanged
			const form = formsByLang.get(lang).form
			if (wasFormChanged || baseLang == lang) {
				const isValid = form.get(0).checkValidity()
				sendPromises.push(new Promise(function (resolve) {
					form.onSuccessFinally = function (formProcess, formData, response) {
						resolve({
							form: form,
							isValid: isValid,
							response: response,
						})
					}
					if (isValid) {
						form.trigger('submit')
					} else {
						resolve({
							form: form,
							isValid: isValid,
							response: null,
						})
					}
				}))
			}
		}

		Promise.all(sendPromises).then(function (resolvedResponses) {

			if (resolvedResponses.every(response => response.isValid)) {

				const resolvedResponse = resolvedResponses.find(response => response.response !== null)
				const toReloadPage = () => {
					setTimeout(function (e) {
						window.location.reload()
					}, 1500)
				}

				if (resolvedResponse !== null) {

					const response = resolvedResponse.response

					if (resolvedResponse !== null) {
						const responseValues = response.values
						const redirectURL = responseValues.redirect_to
						const validRedirection = typeof redirectURL == 'string' && redirectURL.trim().length > 0
						if (validRedirection) {
							setTimeout(function (e) {
								window.location = redirectURL
							}, 1500)
						} else {
							toReloadPage()
						}
					} else {
						toReloadPage()
					}

				}

			}

		})

		removeGenericLoader(loaderName)

	})

	//Lanzar evento de traducción lista para configurar
	const publicationsTranslationsReadyToConfigEvent = 'publicationsTranslationsReadyToConfig'
	showGenericLoader(publicationsTranslationsReadyToConfigEvent)
	Promise.all(previousTranslationsPromises).then(function () {
		window.dispatchEvent(new Event(publicationsTranslationsReadyToConfigEvent))
		removeGenericLoader(publicationsTranslationsReadyToConfigEvent)
	})

	removeGenericLoader('_CARGA_INICIAL_')

	function configByLang(lang) {

		const langsQuantity = Object.keys(translationsLangs).length
		let langPrefix = `<small>(${translationsLangs[lang]})</small> `
		if (langsQuantity < 2) {
			langPrefix = ''
		}

		window.dispatchEvent(new Event('canDeletePublication'))
		const triggerChange = function () {
			formsByLang.get(lang).wasFormChanged = true
		}
		//Objeto externo para el formulario
		let formExternal = {
			form: null,
			wasFormChanged: false,
			lang: lang,
		}
		formsByLang.set(lang, formExternal)

		/* Traducciones */
		const langGroup = 'appPublicationsLang'
		registerDynamicLocalizationMessages(langGroup)

		/* Selectores y elementos de interfaz */
		const baseSelector = `[lang-container="${lang}"]`
		const formSelector = `${baseSelector} .ui.form.publications`

		//Tarjetas de imagen: solo viaja la que se cambió, con el nombre de su campo.
		const editedImages = {}
		const onImage = (cardId, field) => imageEditor.onApply(cardId, (file) => {
			editedImages[field] = file
			triggerChange()
		})
		onImage(`main-image-${lang}`, 'mainImage')
		onImage(`thumb-image-${lang}`, 'thumbImage')
		onImage(`og-image-${lang}`, 'ogImage')

		//Editores de texto
		let richEditorAdapter = null
		previousTranslationsPromises.push(new Promise(function (resolve) {
			richEditorAdapter = new RichEditorAdapterComponent({
				containerSelector: `${baseSelector} [rich-editor-adapter-component]`,
				textareaTargetSelector: `${baseSelector} textarea[name='content']`,
				onChange: function () {
					triggerChange()
				}
			})
			richEditorAdapter.on(RichEditorAdapterComponent.events.instanceReady, function () {
				resolve()
			})
		}))

		//Calendar
		configGroupCalendar(`calendar-group-js-lang-${lang}`)

		//Adjuntos: la pieza attachments-field.php, una por formulario de idioma
		const attachmentsField = new AttachmentsField($(`${formSelector} [data-attachments-field="attachments"]`), {
			onChange: triggerChange,
		})

		/* Configuraciones iniciales */
		configFomanticDropdown(`${baseSelector} .ui.dropdown:not(.langs)`) //Debe inciarse antes de genericFormHandler para la validación

		formsByLang.get(lang).form = genericFormHandler(formSelector, {
			onSetFormData: function (formData) {
				for (const field in editedImages) {
					formData.set(field, editedImages[field])
				}

				attachmentsField.appendTo(formData)
				return formData
			},
			toast: false,
			onSuccess: function (formProcess, formData, response) {
				attachmentsField.forgetDeleted()
				successMessage(`${langPrefix}${response.name}`, response.message)
			},
			onError: function (formProcess, formData, response) {
				errorMessage(`${langPrefix}${response.name}`, response.message)
			},
		})
		let form = formsByLang.get(lang).form

		//Inutilizar botón de guardado
		const saveButton = form.find('button[type="submit"][save]')
		saveButton.on('click', function (e) {
			e.preventDefault()
		})

		//Verificar si hubo actividad en el formulario
		form.find('input, select, textarea').on('input', triggerChange)
		form.find('input, select, textarea').on('change', triggerChange)
		form.find('input, select, textarea').on('keyup', triggerChange)

		//Tabs
		const tabsContent = $(`${baseSelector} .tabs-controls [data-tab]`).tab({
			context: baseSelector,
			onVisible: function (tabName) {
			}
		})

		//Otros
		form.find('input, select, textarea').attr('autocomplete', 'off')
		form.find('.checkbox').checkbox()
		$('.ui.accordion').accordion()

		configTranslations()

		function configTranslations() {

			const fieldsNotTranstalables = form.find('[translatable="no"]')
			fieldsNotTranstalables.addClass('disabled')

		}
	}

})


