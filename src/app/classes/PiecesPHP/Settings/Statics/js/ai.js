showGenericLoader('ai')
window.addEventListener('load', () => {

	/**
	 * @param {FormData} formData
	 */
	const onSetFormData = function (formData) {
		//Un toggle sin marcar no viaja: se manda siempre, 1 o 0.
		form.find('[data-ai-toggle]').each(function () {
			formData.set(this.name, $(this).parent().checkbox('is checked') ? 1 : 0)
		})
		//Sin ningún tipo elegido el campo no viaja: se manda un elemento vacío, que es la lista vacía («solo root»).
		form.find('select[data-ai-user-types]').each(function () {
			if (!formData.has(this.name)) {
				formData.append(this.name, '')
			}
		})
		//«Otro…» manda lo escrito en su campo.
		form.find('select[data-ai-model-select][name]').each(function () {
			if ($(this).val() === OTHER) {
				formData.set(this.name, String($(this).closest('.field').find('[data-ai-model-other]').val() || '').trim())
			}
		})
		return formData
	}
	genericFormHandler(`form.tokens-limit`)
	let form = genericFormHandler(`form.ai`, {
		onSetFormData: (formData) => {
			return onSetFormData(formData)
		},
		onSuccess: (formProcess, formData, response) => {
			applyNewProviderIds(response)
			rememberSavedKeys()
			rememberDestinations()
		},
		onError: (formProcess, formData, response) => {
			applyNewProviderIds(response)
		},
	})

	form.find('.ui.checkbox').checkbox()
	//«Ninguno» y «La de fábrica» (valor vacío) se pueden volver a elegir: con placeholder 'auto' salían del menú.
	form.find('select.ui.dropdown').not('[data-ai-model-select], [data-ai-capability-provider], [data-ai-reasoning-effort]').dropdown()
	form.find('select[data-ai-capability-provider], select[data-ai-reasoning-effort]').dropdown({ placeholder: false })

	//Las pestañas (General, Proveedores, Funciones, Registro): la activa vive en la URL (#general… #registro), y la
	//cuota de tokens, que es otro formulario, solo se ve con General.
	const quotaForm = $('form[data-ai-quota]')
	const tabItems = form.find('[data-ai-tabs] [data-tab]')
	const tabs = tabItems.tab({
		onVisible: function (tabName) {
			//Sobre la dirección de la página: el panel lleva <base href>, y un «#…» suelto se resuelve contra la portada.
			const url = new URL(window.location.href)
			url.hash = tabName
			history.replaceState(null, '', url)
			quotaForm.prop('hidden', tabName !== 'general')
			//«Registro» solo se lee: sin la barra de guardar.
			form.find('.form-action-bar').prop('hidden', tabName === 'registro')
		},
	})
	const tabFromURL = window.location.hash.replace('#', '')
	if (tabFromURL !== '' && form.find('[data-ai-tabs] [data-tab="' + CSS.escape(tabFromURL) + '"]').length > 0) {
		tabs.tab('change tab', tabFromURL)
	}
	quotaForm.prop('hidden', (form.find('[data-ai-tabs] .item.active').attr('data-tab') || 'general') !== 'general')
	form.find('.form-action-bar').prop('hidden', form.find('[data-ai-tabs] .item.active').attr('data-tab') === 'registro')
	//Un campo que no vale en una pestaña oculta: antes del aviso, se abre su pestaña y se le da el foco. El foco va a la
	//vuelta siguiente: genericFormHandler cancela el aviso del navegador (que no lo da) y pinta el suyo en el mismo turno.
	const showInvalid = function () {
		const invalid = form.get(0).querySelector('.ui.tab :invalid')
		if (invalid === null) {
			return
		}
		const panel = invalid.closest('.ui.tab[data-tab]')
		if (panel !== null && !panel.classList.contains('active')) {
			tabs.tab('change tab', panel.getAttribute('data-tab'))
		}
		setTimeout(function () {
			invalid.focus()
		}, 0)
	}
	form.on('click', 'button[type="submit"]', showInvalid)
	form.get(0).addEventListener('invalid', function (event) {
		const panel = event.target instanceof Element ? event.target.closest('.ui.tab[data-tab]') : null
		if (panel !== null && !panel.classList.contains('active')) {
			tabs.tab('change tab', panel.getAttribute('data-tab'))
		}
	}, true)

	//Los modelos: lista cerrada con las listas que trae la página (por registro: las del proveedor o las de respaldo, y las
	//recordadas), el valor actual y, al final, «Otro…», que enseña el campo para escribirlo. Cambiar de proveedor repuebla.
	const OTHER = '__other__'
	const providers = form.find('[data-ai-providers]')
	let modelLists = {}
	try {
		modelLists = JSON.parse(String(providers.attr('data-ai-models') || '{}')) || {}
	} catch (error) {
		modelLists = {}
	}
	const otherText = String(providers.attr('data-other-text') || '…')
	const fillModels = function (select, providerID, current) {
		const capability = String(select.attr('data-ai-model-capability') || 'chat')
		const list = modelLists[providerID] || {}
		const names = []
		const add = (name) => {
			if (typeof name === 'string' && name !== '' && !names.includes(name)) {
				names.push(name)
			}
		}
		const offered = Array.isArray(list[capability]) ? list[capability] : []
		const remembered = Array.isArray(list.remembered) ? list.remembered : []
		offered.forEach(add)
		remembered.forEach(add)
		add(current)
		const other = select.closest('.field').find('[data-ai-model-other]')
		select.empty()
		names.forEach((name) => select.append($('<option></option>').val(name).text(name)))
		select.append($('<option></option>').val(OTHER).text(otherText))
		select.val(current !== '' ? current : (names[0] || OTHER))
		select.attr('data-ai-model-provider', providerID)
		other.prop('hidden', select.val() !== OTHER)
		//Ya montado, el componente rehace su menú solo al ver cambiar las opciones. Desmontarlo y volver a montarlo le
		//añadía un segundo menú, que no se cerraba ni al elegir un modelo ni al pulsar fuera.
		if (select.parent().hasClass('dropdown')) {
			return
		}
		select.dropdown({
			fullTextSearch: true,
			onChange: function (value) {
				other.prop('hidden', value !== OTHER)
			},
		})
		select.dropdown('set selected', select.val())
		other.prop('hidden', select.val() !== OTHER)
	}
	form.find('select[data-ai-model-select]').each(function () {
		const select = $(this)
		select.attr('data-ai-saved-provider', String(select.attr('data-ai-model-provider') || ''))
		fillModels(select, String(select.attr('data-ai-model-provider') || ''), String(select.attr('data-current') || ''))
	})
	//Solo si cambió de verdad: rehacer sus opciones (refreshCapabilityProviders) también dispara «change».
	form.find('select[data-ai-capability-provider]').each(function () {
		$(this).attr('data-ai-last-provider', String($(this).val() || ''))
	})
	form.on('change', 'select[data-ai-capability-provider]', function () {
		const providerID = String($(this).val() || '')
		if (providerID === String($(this).attr('data-ai-last-provider') || '')) {
			return
		}
		$(this).attr('data-ai-last-provider', providerID)
		const section = $(this).closest('[data-ai-capability]')
		const model = section.find('select[data-ai-model-select]')
		//De vuelta al proveedor guardado, su modelo guardado; si no, el primero de la lista del nuevo.
		fillModels(model, providerID, providerID === String(model.attr('data-ai-saved-provider') || '') ? String(model.attr('data-current') || '') : '')
		refreshEfforts(section)
	})

	//«Funciones» sale de las filas de «Proveedores» tal como están en la página: sobrenombre y tipo editados, filas quitadas.
	//Una fila nueva entra al guardarla, con el id que le da el servidor.
	const parseData = (element, name) => {
		try {
			return JSON.parse(String(element.attr(name) || '{}')) || {}
		} catch (error) {
			return {}
		}
	}
	const typeInfo = parseData(providers, 'data-ai-types')
	const effortLabels = parseData(providers, 'data-ai-effort-labels')
	const fitsNeeds = (type, needs) => {
		const capabilities = Array.isArray((typeInfo[type] || {}).capabilities) ? typeInfo[type].capabilities : []
		return needs === 'speech' ? capabilities.includes('speech') : capabilities.includes('chat') && (needs !== 'tools' || capabilities.includes('tools'))
	}
	const savedProviderRows = () => form.find('[data-ai-provider]').toArray().map((element) => {
		const row = $(element)
		return { id: String(row.attr('data-ai-provider-id') || ''), alias: String(row.find('input[name$="[alias]"]').val() || '').trim(), type: String(row.find('select[data-ai-provider-type]').val() || '') }
	}).filter((provider) => provider.id !== '')
	//Las opciones nuevas solo si cambian: el componente rehace su menú solo al verlas cambiar (nunca se vuelve a montar).
	const setOptions = (select, choices, value) => {
		const before = JSON.stringify(select.find('option').toArray().map((option) => [option.value, option.textContent]))
		if (before === JSON.stringify(choices)) {
			return
		}
		select.empty()
		choices.forEach(([optionValue, text]) => select.append($('<option></option>').val(optionValue).text(text)))
		select.val(value)
	}
	const refreshEfforts = function (section) {
		const effortSelect = section.find('select[data-ai-reasoning-effort]')
		const providerID = String(section.find('select[data-ai-capability-provider]').val() || '')
		const provider = savedProviderRows().find((candidate) => candidate.id === providerID)
		if (effortSelect.length === 0 || (providerID !== '' && provider === undefined)) {
			return
		}
		const efforts = provider !== undefined && Array.isArray((typeInfo[provider.type] || {}).efforts) ? typeInfo[provider.type].efforts : []
		const values = [''].concat(efforts)
		const current = String(effortSelect.val() || '')
		setOptions(effortSelect, values.map((effort) => [effort, String(effortLabels[effort] || effort)]), values.includes(current) ? current : '')
	}
	//La que una función ya usa se queda en ella aunque se quite o deje de servirle: al guardar, el servidor dice por qué no.
	const refreshCapabilityProviders = function () {
		const saved = savedProviderRows()
		form.find('select[data-ai-capability-provider]').each(function () {
			const select = $(this)
			const current = String(select.val() || '')
			const needs = String(select.attr('data-ai-needs') || 'chat')
			const choices = [['', select.find('option').filter((index, option) => option.value === '').text()]]
			saved.filter((provider) => provider.id === current || fitsNeeds(provider.type, needs)).forEach((provider) => {
				choices.push([provider.id, `${provider.alias} (${String((typeInfo[provider.type] || {}).name || provider.type)})`])
			})
			if (current !== '' && !choices.some(([id]) => id === current)) {
				choices.push([current, select.find('option').filter((index, option) => option.value === current).text()])
			}
			setOptions(select, choices, current)
			refreshEfforts(select.closest('[data-ai-capability]'))
		})
	}
	//Tras guardar, las filas nuevas toman su id: así salen en «Funciones» y el guardado siguiente no las da por nuevas.
	const applyNewProviderIds = function (response) {
		const ids = response && response.values && typeof response.values.aiNewProviderIds === 'object' && response.values.aiNewProviderIds !== null ? response.values.aiNewProviderIds : {}
		Object.entries(ids).forEach(([index, id]) => {
			const idInput = form.find('[data-ai-provider] input[type="hidden"]').filter((position, input) => input.name.endsWith(`[providers][${index}][id]`))
			const row = idInput.closest('[data-ai-provider]')
			if (row.length === 0 || typeof id !== 'string' || id === '') {
				return
			}
			const testSelect = row.find('select[data-ai-provider-test-model]')
			modelLists[id] = Object.assign({}, modelLists[unsavedListID(row)] || {})
			idInput.val(id)
			row.attr('data-ai-provider-id', id)
			testSelect.attr('data-ai-model-provider', id)
			lastRequested.delete(row.get(0))
		})
		refreshCapabilityProviders()
	}
	form.on('input change', '[data-ai-provider] input[name$="[alias]"], [data-ai-provider] select[data-ai-provider-type]', function () {
		refreshCapabilityProviders()
	})

	//«Añadir precio» (ADR 0077 §8): una fila más con el modelo de la lista cerrada del registro, o «Otro…».
	form.on('click', '[data-ai-price-add]', function () {
		const button = $(this)
		const prices = button.closest('[data-ai-prices]')
		const template = prices.find('template[data-ai-price-template]').get(0)
		if (template === undefined) {
			return
		}
		const index = parseInt(String(button.attr('data-next-index') || '0'), 10) || 0
		button.attr('data-next-index', String(index + 1))
		const row = $(template.innerHTML.replaceAll('__PRICE__', `new${index}`))
		prices.find('[data-ai-prices-list]').append(row)
		const select = row.find('select[data-ai-model-select]')
		fillModels(select, String(select.attr('data-ai-model-provider') || ''), '')
		select.parent().find('input.search').trigger('focus')
	})

	//«Quitar» en una fila de precio: al guardar, el servidor olvida ese modelo del registro (el que usa una función no la tiene).
	form.on('click', '[data-ai-price-remove]', function () {
		$(this).closest('[data-ai-price]').remove()
	})

	//«N» solo cuenta con «Cada N días» y «Cada N meses». Sin JS se ve siempre, y no hace daño.
	const showLength = function (select) {
		const owner = $(select).closest('[data-ai-capability], [data-ai-provider]')
		owner.find('[data-ai-period-length]').toggle(['every-days', 'every-months'].includes($(select).val()))
	}
	form.on('change', 'select[data-ai-period]', function () {
		showLength(this)
	})
	form.find('select[data-ai-period]').each(function () {
		showLength(this)
	})

	//Los proveedores: la dirección y la cabecera solo con «Personalizado»; añadir copia la plantilla; quitar la saca del
	//formulario (al guardar, el servidor rechaza quitar uno que una función usa).
	const showCustom = function (select) {
		$(select).closest('[data-ai-provider]').find('[data-ai-provider-custom]').prop('hidden', $(select).val() !== 'custom')
	}
	form.on('change', 'select[data-ai-provider-type]', function () {
		showCustom(this)
	})
	//El origen de la clave: escrita (campo y «Quitar la guardada») o del archivo (su nombre).
	form.on('change', 'select[data-ai-key-source]', function () {
		const row = $(this).closest('[data-ai-provider]')
		const fromFile = $(this).val() === 'file'
		row.find('[data-ai-key-stored]').prop('hidden', fromFile)
		row.find('[data-ai-key-file]').prop('hidden', !fromFile)
	})
	//H651: con clave guardada, cambiar el tipo, la dirección o la cabecera sin pegar otra hace que el guardado la pida; la
	//fila lo dice antes. El destino se compara como SettingsController::aiProviderDestinationChanged().
	const destination = (row) => {
		const type = String(row.find('select[data-ai-provider-type]').val() || '')
		const custom = type === 'custom'
		const field = (name) => String(row.find(`[name$="[${name}]"]`).val() || '').trim()
		return JSON.stringify([type, custom ? field('baseUrl').replace(/\/+$/, '') : '', custom ? field('keyHeader') : ''])
	}
	const savedDestination = new WeakMap()
	const showKeyMoved = (row) => {
		const notice = row.find('[data-ai-key-moved]')
		if (notice.length === 0) {
			return
		}
		const hasSaved = String(row.attr('data-ai-key-saved') || '') === '1'
		const moved = savedDestination.has(row.get(0)) && savedDestination.get(row.get(0)) !== destination(row)
		const typed = String(row.find('input[name$="[key]"]').val() || '').trim() !== ''
		const cleared = row.find('[data-clear-saved]').is(':checked')
		const fromFile = row.find('select[data-ai-key-source]').val() === 'file'
		notice.prop('hidden', !hasSaved || !moved || typed || cleared || fromFile)
	}
	//Tras guardar, lo que la fila tiene guardado, en el orden de SettingsController::aiProviderKeysFromInput(): el origen
	//«archivo» la quita; la clave escrita gana a «Quitar la guardada»; sin escribir, «Quitar la guardada» la quita.
	const rememberSavedKeys = () => {
		form.find('[data-ai-provider]').each(function () {
			const row = $(this)
			if (String(row.attr('data-ai-provider-id') || '') === '') {
				return
			}
			const keyInput = row.find('input[name$="[key]"]')
			const written = String(keyInput.val() || '').trim()
			const clear = row.find('[data-clear-saved]')
			const showSaved = (saved, last) => {
				row.attr('data-ai-key-saved', saved ? '1' : '')
				//Como al recargar: el campo vacío (la clave escrita no se queda a la vista ni viaja si luego cambia el
				//destino), su marcador y «Quitar la guardada» solo con clave guardada.
				keyInput.val('')
				keyInput.attr('placeholder', saved ? String(keyInput.attr('data-placeholder-saved') || '').replace('%last%', () => last) : String(keyInput.attr('data-placeholder-empty') || ''))
				clear.prop('checked', false)
				row.find('[data-ai-clear-wrap]').prop('hidden', !saved)
			}
			if (row.find('select[data-ai-key-source]').val() === 'file') {
				showSaved(false, '')
			} else if (written !== '') {
				showSaved(true, Array.from(written).slice(-4).join(''))
			} else if (clear.is(':checked')) {
				showSaved(false, '')
			}
		})
	}
	const rememberDestinations = () => {
		form.find('[data-ai-provider]').each(function () {
			savedDestination.set(this, destination($(this)))
			showKeyMoved($(this))
		})
	}
	form.on('input change', '[data-ai-provider] select[data-ai-provider-type], [data-ai-provider] input[name$="[baseUrl]"], [data-ai-provider] input[name$="[keyHeader]"], [data-ai-provider] input[name$="[key]"], [data-ai-provider] [data-clear-saved], [data-ai-provider] select[data-ai-key-source]', function () {
		showKeyMoved($(this).closest('[data-ai-provider]'))
	})
	rememberDestinations()
	const list = form.find('[data-ai-providers-list]')
	const addButton = form.find('[data-ai-provider-add]')
	const template = form.find('template[data-ai-provider-template]').get(0)
	addButton.on('click', function () {
		const index = parseInt(addButton.attr('data-next-index'), 10) || 0
		addButton.attr('data-next-index', String(index + 1))
		const row = $(template.innerHTML.replaceAll('__INDEX__', `new${index}`))
		list.append(row)
		form.find('[data-ai-providers-empty]').remove()
		row.find('select.ui.dropdown').not('[data-ai-model-select]').dropdown()
		showTypeModels(row)
		row.find('.ui.checkbox').checkbox()
		row.find('select[data-ai-period]').each(function () {
			showLength(this)
		})
		row.find('input[type="text"]').first().trigger('focus')
	})
	form.on('click', '[data-ai-provider-remove]', function () {
		$(this).closest('[data-ai-provider]').remove()
		refreshCapabilityProviders()
	})

	//«Probar»: una llamada mínima con los campos de la fila (o su id, si está guardada); no guarda nada.
	const testURL = String(form.find('[data-ai-providers]').attr('data-test-url') || '')
	if (testURL === '') {
		form.find('[data-ai-provider-test]').remove()
	}
	form.on('click', '[data-ai-provider-test]', function () {
		const button = $(this)
		const row = button.closest('[data-ai-provider]')
		const result = row.find('[data-ai-provider-test-result]')
		const field = (name) => String(row.find(`[name$="[${name}]"]`).val() || '')
		const data = new FormData()
		data.set('id', field('id'))
		data.set('type', field('type'))
		data.set('alias', field('alias'))
		data.set('key', field('key'))
		data.set('baseUrl', field('baseUrl'))
		data.set('keyHeader', field('keyHeader'))
		data.set('keySource', field('keySource'))
		data.set('keyFile', field('keyFile'))
		const testSelect = row.find('select[data-ai-provider-test-model]')
		data.set('model', testSelect.val() === OTHER ? String(row.find('[data-ai-model-other]').val() || '').trim() : String(testSelect.val() || ''))
		button.addClass('loading disabled')
		result.text('')
		postRequest(testURL, data)
			.done(function (response) {
				result.text(typeof response.message === 'string' ? response.message : '')
				result.toggleClass('green', response.ok === true).toggleClass('red', response.ok !== true)
			})
			.fail(function (jqXHR) {
				const response = jqXHR.responseJSON || {}
				result.text(typeof response.message === 'string' ? response.message : '').addClass('red').removeClass('green')
			})
			.always(function () {
				button.removeClass('loading disabled')
			})
	})

	//«Actualizar modelos»: pide la lista al proveedor de la fila guardada y repuebla los desplegables que lo usan.
	const modelsURL = String(providers.attr('data-models-url') || '')
	if (modelsURL === '') {
		form.find('[data-ai-provider-models-refresh]').remove()
	}
	form.on('click', '[data-ai-provider-models-refresh]', function () {
		const button = $(this)
		const row = button.closest('[data-ai-provider]')
		const providerID = String(row.attr('data-ai-provider-id') || '')
		if (providerID === '') {
			loadUnsavedModels(row)
			return
		}
		const source = row.find('[data-ai-models-source]')
		const data = new FormData()
		data.set('id', providerID)
		button.addClass('loading disabled')
		postRequest(modelsURL, data)
			.done(function (response) {
				const message = typeof response.message === 'string' ? response.message : ''
				if (response.ok === true && Array.isArray(response.models)) {
					const list = modelLists[providerID] || {}
					list.chat = response.models
					list.speech = response.models
					list.source = 'provider'
					list.fetchedAt = response.fetchedAt
					modelLists[providerID] = list
					//Y-m-d H:i:s → d-m-Y H:i, como SettingsController::aiPeriodStartText() en la vista.
					const at = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/.exec(String(response.fetchedAt))
					const atText = at ? `${at[3]}-${at[2]}-${at[1]} ${at[4]}` : String(response.fetchedAt)
					source.text(String(providers.attr('data-provider-list-template') || '').replace('%fecha%', atText))
					form.find('select[data-ai-model-select]').each(function () {
						const select = $(this)
						if (String(select.attr('data-ai-model-provider') || '') === providerID) {
							const current = select.val() === OTHER ? '' : String(select.val() || '')
							fillModels(select, providerID, current)
						}
					})
					successMessage(typeof response.name === 'string' ? response.name : '', message)
				} else {
					errorMessage(typeof response.name === 'string' ? response.name : '', message)
				}
			})
			.fail(function (jqXHR) {
				const response = jqXHR.responseJSON || {}
				errorMessage(typeof response.name === 'string' ? response.name : '', typeof response.message === 'string' ? response.message : '')
			})
			.always(function () {
				button.removeClass('loading disabled')
			})
	})

	//Un proveedor sin guardar: los modelos de respaldo de su tipo y, con la clave escrita, los del proveedor (POST, sin
	//guardar nada). La clave no se guarda en ningún atributo: lo pedido por última vez vive en memoria.
	const unsavedListID = (row) => 'new:' + String(row.find('select[data-ai-provider-test-model]').attr('id') || '')
	const lastRequested = new WeakMap()
	const showTypeModels = function (row) {
		const select = row.find('select[data-ai-provider-test-model]')
		let byType = {}
		try {
			byType = JSON.parse(String(select.attr('data-ai-type-models') || '{}')) || {}
		} catch (error) {
			byType = {}
		}
		const fallback = byType[String(row.find('select[data-ai-provider-type]').val() || '')] || {}
		const listID = unsavedListID(row)
		modelLists[listID] = { chat: Array.isArray(fallback.chat) ? fallback.chat : [], speech: Array.isArray(fallback.speech) ? fallback.speech : [] }
		row.find('[data-ai-models-source]').text(typeof fallback.text === 'string' ? fallback.text : '').removeClass('red').addClass('muted')
		lastRequested.delete(row.get(0))
		fillModels(select, listID, '')
	}
	const loadUnsavedModels = function (row, onlyIfChanged = false) {
		const field = (name) => String(row.find(`[name$="[${name}]"]`).val() || '')
		const data = new FormData()
		data.set('id', '')
		for (const name of ['type', 'baseUrl', 'keyHeader', 'keySource', 'key']) {
			data.set(name, field(name))
		}
		const signature = JSON.stringify([...data.values()])
		if (onlyIfChanged && (field('key').trim() === '' || lastRequested.get(row.get(0)) === signature)) {
			return
		}
		lastRequested.set(row.get(0), signature)
		const source = row.find('[data-ai-models-source]')
		const button = row.find('[data-ai-provider-models-refresh]').addClass('loading disabled')
		const isLatest = () => lastRequested.get(row.get(0)) === signature
		const showFailure = (message) => {
			//El tema solo colorea un span.ui.*.text: en el <p> de la fuente, la clase red no pinta nada.
			source.empty().append($('<span class="ui red text"></span>').text(message)).removeClass('red muted')
		}
		postRequest(modelsURL, data)
			.done(function (response) {
				if (!isLatest()) {
					return
				}
				const message = typeof response.message === 'string' ? response.message : ''
				if (response.ok === true && Array.isArray(response.models)) {
					const listID = unsavedListID(row)
					const select = row.find('select[data-ai-provider-test-model]')
					const current = String(select.val() || '')
					modelLists[listID] = { chat: response.models, speech: response.models }
					fillModels(select, listID, response.models.includes(current) ? current : '')
					source.text(message).removeClass('red').addClass('muted')
				} else {
					showFailure(message)
				}
			})
			.fail(function (jqXHR) {
				if (isLatest()) {
					const response = jqXHR.responseJSON || {}
					showFailure(typeof response.message === 'string' ? response.message : '')
				}
			})
			.always(function () {
				button.removeClass('loading disabled')
			})
	}
	if (modelsURL !== '') {
		const unsavedRow = (element) => {
			const row = $(element).closest('[data-ai-provider]')
			return String(row.attr('data-ai-provider-id') || '') === '' ? row : null
		}
		let typing = null
		form.on('input', '[data-ai-provider] input[name$="[key]"]', function () {
			const row = unsavedRow(this)
			clearTimeout(typing)
			if (row !== null) {
				typing = setTimeout(() => loadUnsavedModels(row, true), 800)
			}
		})
		form.on('change', '[data-ai-provider] input[name$="[key]"], [data-ai-provider] input[name$="[baseUrl]"], [data-ai-provider] input[name$="[keyHeader]"], [data-ai-provider] select[data-ai-key-source]', function () {
			const row = unsavedRow(this)
			if (row !== null) {
				clearTimeout(typing)
				loadUnsavedModels(row, true)
			}
		})
		form.on('change', '[data-ai-provider] select[data-ai-provider-type]', function () {
			const row = unsavedRow(this)
			if (row !== null) {
				showTypeModels(row)
				loadUnsavedModels(row, true)
			}
		})
	} else {
		form.on('change', '[data-ai-provider] select[data-ai-provider-type]', function () {
			const row = $(this).closest('[data-ai-provider]')
			if (String(row.attr('data-ai-provider-id') || '') === '') {
				showTypeModels(row)
			}
		})
	}

	//«Reiniciar el contador»: el periodo empieza ahora; lo gastado se conserva en su fila.
	form.find('[data-ai-usage-reset]').on('click', function () {
		const button = $(this)
		confirmAction({ message: $('<p></p>').text(button.data('confirm-message')).prop('outerHTML'), confirmClass: 'red' }).then(function (confirmed) {
			if (!confirmed) {
				return
			}
			const data = new FormData()
			data.set('capability', button.attr('data-ai-usage-reset'))
			postRequest(button.data('url'), data)
				.done(function (response) {
					const title = typeof response.name === 'string' ? response.name : ''
					const message = typeof response.message === 'string' ? response.message : ''
					if (response.success === true) {
						const line = button.closest('[data-ai-capability]').find('[data-ai-usage]')
						const quota = parseInt(line.data('quota'), 10) || 0
						const template = String(quota > 0 ? line.data('template-quota') : line.data('template'))
						//Y-m-d H:i:s → d-m-Y H:i, como SettingsController::aiPeriodStartText() en la vista.
						const start = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2})/.exec(String(response.periodStart))
						const startText = start ? `${start[3]}-${start[2]}-${start[1]} ${start[4]}` : String(response.periodStart)
						line.text(template.replace('%usage%', String(response.usage)).replace('%quota%', String(quota)).replace('%start%', startText))
						successMessage(title, message)
					} else {
						errorMessage(title, message)
					}
				})
				.fail(function (jqXHR) {
					const response = jqXHR.responseJSON || {}
					errorMessage(typeof response.name === 'string' ? response.name : '', typeof response.message === 'string' ? response.message : '')
				})
		})
	})

	removeGenericLoader('ai')

})
