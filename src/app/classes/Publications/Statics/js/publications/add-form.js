showGenericLoader('_CARGA_INICIAL_')
window.addEventListener('load', function () {

	window.dispatchEvent(new Event('canDeletePublication'))

	/* Traducciones */
	const langGroup = 'appPublicationsLang'
	registerDynamicLocalizationMessages(langGroup)

	/* Selectores y elementos de interfaz */
	const formSelector = `.ui.form.publications`

	//Tarjetas de imagen: lo aplicado en el editor se envía al guardar, con el nombre de su campo.
	const editedImages = {}
	const imageEditor = new ContentImageEditor()
	imageEditor.onApply('main-image', (file) => editedImages.mainImage = file)
	imageEditor.onApply('thumb-image', (file) => editedImages.thumbImage = file)
	imageEditor.onApply('og-image', (file) => editedImages.ogImage = file)

	//Editores de texto
	let richEditorAdapter = new RichEditorAdapterComponent({
		containerSelector: '[rich-editor-adapter-component]',
		textareaTargetSelector: "textarea[name='content']",
	})

	//Adjuntos: la pieza attachments-field.php
	const attachmentsField = new AttachmentsField($(`${formSelector} [data-attachments-field="attachments"]`))

	/* Configuraciones iniciales */
	configFomanticDropdown('.ui.dropdown:not(.langs)') //Debe inciarse antes de genericFormHandler para la validación

	let toFormEditForTranstation = false
	let form = genericFormHandler(formSelector, {
		onSetFormData: function (formData) {

			for (const field in editedImages) {
				formData.set(field, editedImages[field])
			}
			formData.set('toTranslation', toFormEditForTranstation ? 'yes' : 'no')

			attachmentsField.appendTo(formData)
			return formData
		},
	})

	//Botones de guardado
	let regularSaveButton = form.find('button[type="submit"][save]')
	let toTranslationButtonSubmit = form.find('button[type="submit"][add-translation]')

	//Comportamiento del botón de agregar traducción
	toTranslationButtonSubmit.on('click', function (event) {
		event.preventDefault()
		toFormEditForTranstation = true
		regularSaveButton.trigger('click')
	})

	//Tabs
	const tabs = $('.tabs-controls [data-tab]').tab({
		onVisible: function (tabName) {
		}
	})

	//Otros
	form.find('input, select, textarea').attr('autocomplete', 'off')
	form.find('.checkbox').checkbox()
	//Solo los del formulario: uno global reiniciaba el de la navegación del shell sin su selector.ignore del riel.
	form.find('.ui.accordion').accordion()

	removeGenericLoader('_CARGA_INICIAL_')

})


