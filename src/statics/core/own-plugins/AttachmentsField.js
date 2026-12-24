/**
 * @function AttachmentsField
 *
 * Maneja una pieza `panel/built-in/content/attachments-field.php`: un AttachmentPlaceholder por anexo, añadir desde la
 * `<template>` de la pieza y quitar. Solo mira dentro de su contenedor. Necesita jQuery y AttachmentPlaceholder.
 * El protocolo que añade appendTo() está en el docblock de la pieza.
 *
 * @param {Element|$} container El `[data-attachments-field]` de la pieza.
 * @param {{onChange?: function(AttachmentsField): void}} [options] onChange: al elegir archivo, al añadir y al quitar.
 */
function AttachmentsField(container, options = {}) {

	const instance = this
	const root = $(container).get(0)
	const field = root !== undefined ? (root.getAttribute('data-attachments-field') || '') : ''
	const onChange = options !== null && typeof options == 'object' && typeof options.onChange == 'function' ? options.onChange : () => { }

	/** @type {{placeholder: AttachmentPlaceholder, id: String|null}[]} */
	let entries = []
	/** @type {String[]} */
	const deletedIDs = []
	let addedCounter = 0
	/** @type {HTMLTemplateElement|null} */
	let template = null

	/**
	 * @returns {String}
	 */
	this.getField = function () {
		return field
	}

	/**
	 * @returns {AttachmentPlaceholder[]}
	 */
	this.getAttachments = function () {
		return entries.map((entry) => entry.placeholder)
	}

	/**
	 * Añade un anexo nuevo desde la `<template>` de la pieza.
	 * @returns {AttachmentPlaceholder|null}
	 */
	this.add = function () {
		if (template === null) {
			return null
		}
		const element = document.importNode(template.content, true).querySelector('[data-dynamic-attachment]')
		if (element === null) {
			return null
		}
		addedCounter++
		const uniqueID = generateUniqueID('attach-id-')
		element.setAttribute('data-dynamic-attachment', uniqueID)
		setAttributeOn(element.querySelector(':scope > label'), 'for', uniqueID)
		setAttributeOn(element.querySelector(':scope > input[type="file"]'), 'id', uniqueID)
		setAttributeOn(element.querySelector(':scope > .field.name > label'), 'for', `${uniqueID}-name`)
		setAttributeOn(element.querySelector('input[attachment-name]'), 'id', `${uniqueID}-name`)
		const title = element.querySelector('[data-attachment-title]')
		if (title !== null) {
			title.textContent = `${title.textContent.trim()} #${addedCounter}`
		}
		root.insertBefore(element, template)
		const entry = register(element)
		entry.placeholder.setName(title !== null ? title.textContent : '')
		onChange(instance)
		return entry.placeholder
	}

	/**
	 * Añade el protocolo de la pieza: N desde 1 por anexo enviado, y M desde 1 por baja.
	 * @param {FormData} formData
	 * @returns {FormData}
	 */
	this.appendTo = function (formData) {
		let counter = 0
		for (const entry of entries) {
			const placeholder = entry.placeholder
			const file = placeholder.getSelectedFile()
			const name = placeholder.getName()
			if (entry.id !== null) {
				counter++
				formData.append(`${field}ID_${counter}`, entry.id)
				if (placeholder.wasChange() && file !== null) {
					formData.append(`${field}File_${counter}`, file)
				}
				formData.append(`${field}Name_${counter}`, typeof name == 'string' ? name : '')
			} else if (file !== null) {
				counter++
				formData.append(`${field}File_${counter}`, file)
				formData.append(`${field}Name_${counter}`, typeof name == 'string' ? name : '')
			}
		}
		deletedIDs.forEach((attachmentID, index) => {
			formData.append(`${field}Delete_${index + 1}`, attachmentID)
		})
		return formData
	}

	/**
	 * Tras guardar: las bajas ya no existen en el servidor, y reenviarlas haría rechazar el siguiente guardado.
	 * @returns {AttachmentsField}
	 */
	this.forgetDeleted = function () {
		deletedIDs.length = 0
		return this
	}

	/**
	 * @param {Element|null} element
	 * @param {String} name
	 * @param {String} value
	 */
	function setAttributeOn(element, name, value) {
		if (element !== null) {
			element.setAttribute(name, value)
		}
	}

	/**
	 * @param {Element} element
	 * @returns {{placeholder: AttachmentPlaceholder, id: String|null}}
	 */
	function register(element) {
		const rawID = (element.getAttribute('data-attachment-id') || '').trim()
		const entry = {
			placeholder: new AttachmentPlaceholder($(element)),
			id: /^[0-9]+$/.test(rawID) ? rawID : null,
		}
		entry.placeholder.onSelected(() => onChange(instance))
		const removeButton = element.querySelector(':scope > [data-attachment-remove]')
		if (removeButton !== null) {
			removeButton.addEventListener('click', function (event) {
				event.preventDefault()
				remove(entry)
			})
		}
		entries.push(entry)
		return entry
	}

	/**
	 * Un existente queda anotado para la baja; uno nuevo solo se descarta.
	 * @param {{placeholder: AttachmentPlaceholder, id: String|null}} entry
	 */
	function remove(entry) {
		if (entry.id !== null && !deletedIDs.includes(entry.id)) {
			deletedIDs.push(entry.id)
		}
		entry.placeholder.remove()
		entries = entries.filter((item) => item !== entry)
		onChange(instance)
	}

	//──── Inicialización ────────────────────────────────────────────────────────────────────
	if (root === undefined) {
		return
	}

	template = root.querySelector(':scope > template[data-attachments-template]')

	for (const element of Array.from(root.querySelectorAll(':scope > .attach-placeholder[data-dynamic-attachment]'))) {
		register(element)
	}

	//La tarjeta de cada anexo tiene el foco en lugar de su entrada de archivo, que mide cero: Intro o Espacio la abren.
	root.addEventListener('keydown', function (event) {
		const label = event.target instanceof Element ? event.target : null
		const own = label !== null && label.matches('.attach-placeholder[data-dynamic-attachment] > label[for]') && label.parentElement !== null && label.parentElement.parentElement === root
		if (!own || (event.key !== 'Enter' && event.key !== ' ')) {
			return
		}
		event.preventDefault()
		label.click()
	})

	const addTrigger = root.querySelector(':scope > [data-attachments-add]')
	if (addTrigger !== null) {
		addTrigger.addEventListener('click', function (event) {
			event.preventDefault()
			instance.add()
		})
		addTrigger.addEventListener('keydown', function (event) {
			if (event.key === 'Enter' || event.key === ' ') {
				event.preventDefault()
				instance.add()
			}
		})
	}

	return this
}
