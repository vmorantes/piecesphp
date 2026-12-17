/**
 * @param {RichEditorAdapterOptions} adapterOptions 
 * @param {Array} [toolbar=null] 
 * @param {Boolean} [silentError=true]
 */
function RichEditorAdapterComponent(adapterOptions = {}, toolbar = null, silentError = true) {
	//──── Types ─────────────────────────────────────────────────────────────────────────────
	/**
	 * @typedef RichEditorAdapterOptions
	 * @property {String} [containerSelector=[rich-editor-adapter-component]]
	 * @property {String} [textareaTargetSelector=[rich-editor-adapter-component] + textarea[target]]
	 * @property {String} [fileManagerConfigURL]
	 * @property {String} [fileManagerUIURL]
	 * @property {Function} [onChange]
	 */
	adapterOptions

	//──── Variables ─────────────────────────────────────────────────────────────────────────
	/**
	 * @property {RichEditorAdapterComponent}
	 */
	let instance = this

	/**
	 * @property {HTMLElement}
	 */
	let eventer = document.createElement('div')

	/**
	 * @property {String}
	 */
	let langGroup = 'richEditor'
	let langGroupFileManager = 'filemanager-lang'

	RichEditorAdapterComponent.registerDynamicMessages(langGroup)
	registerDynamicLocalizationMessages(langGroupFileManager)

	//──── Misc. vars ──────────────────────────────────────────────────────────────────────

	/**
	 * @property {Array}
	 */
	let toolbarDefault = {
		items: [
			'heading',
			'|',
			'undo',
			'redo',
			'|',
			'fontBackgroundColor',
			'fontColor',
			'fontFamily',
			'|',
			'bold',
			'italic',
			'underline',
			'strikethrough',
			'link',
			'removeFormat',
			'|',
			'alignment',
			'blockQuote',
			'bulletedList',
			'numberedList',
			'outdent',
			'indent',
			'|',
			'CKFinder',
			'imageUpload',
			'mediaEmbed',
			'insertTable',
			'|',
			'superscript',
			'subscript',
			'htmlEmbed',
			'horizontalLine',
			//'codeBlock'
		]
	}

	/**
	 * @property {String}
	 */
	let containerSelector = '[rich-editor-adapter-component]'

	/**
	 * @property {Function}
	 */
	let onChange = () => { }
	/**
	 * @property {String}
	 */
	let textareaTargetSelector = `${containerSelector} + textarea[target]`

	/**
	 * Modal de selector de archivos
	 * @property {$|null} 
	 */
	let fileManagerModal = null

	/**
	 * @property {String}
	 */
	let fileManagerConfigURL = ''

	/**
	 * @property {String}
	 */
	let fileManagerUIURL = ''

	/**
	 * @property {Object}
	 */
	let fileManager = null

	/**
	 * @property {String}
	 */
	let uploadTargetHash = 'l1_Lw'

	/**
	 * Escuchador de la elección en el explorador: uno por instancia
	 * @property {Function|null}
	 */
	let explorerMessageListener = null

	/**
	 * Token CSRF de elFinder: uno por instancia del editor, no por archivo
	 * @property {String|null}
	 */
	let csrfToken = null

	/**
	 * Petición del token en vuelo: las subidas simultáneas comparten la misma
	 * @property {Promise|null}
	 */
	let csrfTokenRequest = null

	/**
	 * @property {String}
	 */
	let idComponent = 'componentID_' + generateUniqueID()

	//──── Components vars ───────────────────────────────────────────────────────────────────

	/**
	 * @property {Array}
	 */
	let toolbarOptions = {}

	/**
	 * @property {Object}
	 */
	let editorInstance = null

	/**
	 * @property {$}
	 */
	let component = null

	/**
	 * @property {$}
	 */
	let textareaTarget = null

	//──── Methods ───────────────────────────────────────────────────────────────────────────

	this.on = function (event, callback) {
		eventer.addEventListener(event, callback)
	}

	this.off = function (event, callback) {
		eventer.removeEventListener(event, callback)
	}

	//──── Functions ─────────────────────────────────────────────────────────────────────────

	/**
	 * @function instantiate
	 * @param {RichEditorAdapterOptions} adapterOptions 
	 */
	function instantiate(adapterOptions) {

		showGenericLoader('RichEditorAdapterComponent')

		try {

			configs(adapterOptions)

			toolbarOptions = toolbar !== null && typeof toolbar == 'object' && Array.isArray(toolbar.items) ? toolbar : toolbarDefault
			//Sin URL del explorador (sin permiso o sin el módulo) el botón no se ofrece: abriría un modal vacío.
			if (fileManagerUIURL.length === 0) {
				toolbarOptions = Object.assign({}, toolbarOptions, { items: toolbarOptions.items.filter((item) => item !== 'CKFinder') })
			}
			//Sin URL del conector no hay adónde subir: el botón de subir imagen fallaría siempre.
			if (fileManagerConfigURL.length === 0) {
				toolbarOptions = Object.assign({}, toolbarOptions, { items: toolbarOptions.items.filter((item) => item !== 'imageUpload') })
			}
			component = $(containerSelector)
			textareaTarget = $(textareaTargetSelector)

			//Verificar que el selector no esté en uso por otra instancia del Editor
			if (textareaTarget.length < 1) {
				throw new Error(_i18n(langGroup, 'Falta(n) el componente o el textarea en el DOM.'))
			} else {
				if (RichEditorAdapterComponent.componentsSelectors.indexOf(containerSelector) === -1 && RichEditorAdapterComponent.componentsSelectors.indexOf(textareaTargetSelector) === -1) {
					RichEditorAdapterComponent.componentsSelectors.push(containerSelector)
					RichEditorAdapterComponent.componentsSelectors.push(textareaTargetSelector)
				} else {
					throw new Error(formatStr(
						_i18n(langGroup, 'El componente "%r" ya está en uso.'),
						[
							containerSelector,
						]
					))
				}
			}

			instantiateEditor()

			removeGenericLoader('RichEditorAdapterComponent')

		} catch (error) {

			if (silentError !== true) {
				if (typeof errorMessage == 'function') {
					errorMessage(_i18n(langGroup, 'Error en RichEditorAdapterComponent'), _i18n(langGroup, 'Ha ocurrido un error al instanciar.'))
				} else {
					console.error(_i18n(langGroup, 'Ha ocurrido un error al instanciar RichEditorAdapterComponent.'))
				}
			}

			console.error(error)
		}

	}

	/**
	 * Instancia el editor de texto
	 */
	function instantiateEditor() {

		component.remove()
		textareaTarget.attr('id-component-rich-editor', idComponent)

		ClassicEditor
			.create(document.querySelector(`[id-component-rich-editor="${idComponent}"]`), {
				toolbar: toolbarOptions,
				language: typeof pcsphpGlobals !== 'undefined' ? pcsphpGlobals.lang : 'es',
				image: {
					toolbar: [
						'imageTextAlternative',
						'imageStyle:alignLeft',
						'imageStyle:alignCenter',
						'imageStyle:alignRight',
						'imageStyle:full',
						'linkImage',
						'resizeImage:original',
					],
					resizeUnit: 'px',
					resizeOptions: [
						{
							name: 'resizeImage:original',
							value: null,
							icon: 'original'
						},
					],
					styles: [
						'full',
						'alignLeft',
						'alignCenter',
						'alignRight',
					],
				},
				table: {
					contentToolbar: [
						'tableColumn',
						'tableRow',
						'mergeTableCells',
						'tableCellProperties',
						'tableProperties'
					]
				},
				mediaEmbed: {
					previewsInData: true,
				},
				licenseKey: '',
			})
			.then(editor => {
				editorInstance = editor
				editorInstance.model.document.on('change:data', () => {
					textareaTarget.val(editorInstance.getData())
					onChange(instance, editorInstance.getData())
				})

				const CKFinder = editor.commands.get('ckfinder')
				const fileRepository = editorInstance.plugins.get('FileRepository')

				textareaTarget.get(0).updateRichEditor = function (value) {
					editorInstance.setData(value)
				}

				textareaTarget.get(0).getRichEditorData = function () {
					return editorInstance.getData()
				}

				textareaTarget.get(0).onChangeRichEditor = function (callback) {
					editorInstance.model.document.on('change:data', () => {
						callback(instance, editorInstance.getData())
					})
				}

				CKFinder.execute = () => {
					explorerHandler(uploadTargetHash)
				}
				fileRepository.createUploadAdapter = loader => {
					return new UploadAdapter(loader)
				}

				//El botón de subir descarta en silencio lo que no es una imagen de sus tipos (image.upload.types; sin
				//configurar, los de CKEditor): se avisa con el mismo texto que da el gestor a un tipo no permitido.
				const imageTypes = ((editor.config.get('image.upload.types') || ['jpeg', 'png', 'gif', 'bmp', 'webp', 'tiff'])).map(type => String(type).toLowerCase())
				editor.ui.view.element.addEventListener('change', function (event) {
					const input = event.target
					if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.closest('.ck-file-dialog-button')) {
						return
					}
					Array.from(input.files || []).forEach(file => {
						const match = /^image\/(.+)$/.exec(String(file.type || '').toLowerCase())
						if (match === null || !imageTypes.includes(match[1])) {
							errorMessage(_i18n(langGroup, 'Error'), uploadErrorText({ warning: ['errUploadFile', file.name, 'errUploadMime', file.type ? '(' + file.type + ')' : ''] }))
						}
					})
				}, true)

				eventer.dispatchEvent(new Event(RichEditorAdapterComponent.events.instanceReady))

			})
			.catch(error => {
				console.error('Oops, something went wrong!')
				console.error('Please, report the following error on https://github.com/ckeditor/ckeditor5/issues with the build id and the error stack trace:')
				console.warn('Build id: jphltcuj0rzv-bt20ajtolrmd')
				console.error(error)
			})

	}

	/**
	 * @function configs
	 * @param {RichEditorAdapterOptions} adapterOptions 
	 */
	function configs(adapterOptions) {

		if (typeof adapterOptions.onChange == 'function') {
			onChange = adapterOptions.onChange
		}

		if (typeof adapterOptions.containerSelector == 'string' && adapterOptions.containerSelector.length > 0) {
			containerSelector = adapterOptions.containerSelector
		}

		if (typeof adapterOptions.textareaTargetSelector == 'string' && adapterOptions.textareaTargetSelector.length > 0) {
			textareaTargetSelector = adapterOptions.textareaTargetSelector
		}

		//Las URL del explorador las da el servidor (FileManagerRoutes): armarlas aquí perdía el prefijo admin/.
		const fromServer = (pcsphpGlobals.frontConfigurationsFromBackend || {}).richEditorFileManagerURLs || {}

		if (typeof adapterOptions.fileManagerConfigURL == 'string' && adapterOptions.fileManagerConfigURL.length > 0) {
			fileManagerConfigURL = adapterOptions.fileManagerConfigURL
		} else {
			fileManagerConfigURL = typeof fromServer.configuration == 'string' ? fromServer.configuration : ''
		}

		if (typeof adapterOptions.fileManagerUIURL == 'string' && adapterOptions.fileManagerUIURL.length > 0) {
			fileManagerUIURL = adapterOptions.fileManagerUIURL
		} else {
			fileManagerUIURL = typeof fromServer.explorer == 'string' ? fromServer.explorer : ''
		}

	}

	/**
	 * Abre el explorador de archivos y maneja las inserciones
	 * @param {String} target
	 * @returns {Promise}
	 */
	function explorerHandler(target = null) {
		return new Promise((resolve) => {

			const explorerURL = new URL(fileManagerUIURL, pcsphpGlobals.baseURL)
			explorerURL.searchParams.set('target', target)

			fileManagerModalCreate(explorerURL.href)
			const explorerIframe = fileManagerModal.find('#fileManagerIframe').get(0) || null

			//Uno solo: los de aperturas anteriores insertarían la elección otra vez por cada uno.
			if (explorerMessageListener !== null) {
				window.removeEventListener('message', explorerMessageListener, false)
			}
			explorerMessageListener = function (event) {
				//Solo cuenta la elección del iframe de este modal y de esta misma instalación; lo demás se ignora.
				if (event.origin !== window.location.origin || explorerIframe === null || event.source !== explorerIframe.contentWindow) {
					return
				}
				if (event.data !== null && typeof event.data == 'object' && typeof event.data.ckeditorSelection !== 'undefined' && event.data.ckeditorSelection) {
					window.removeEventListener('message', explorerMessageListener, false)
					explorerMessageListener = null
					const fileURL = event.data.fileURL
					const fileType = fileURL.split('.').pop()
					const imagesTypes = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tiff', 'ico', 'webp', 'svg']
					const isImage = imagesTypes.includes(fileType.toLowerCase())
					if (isImage) {
						insertImages(fileURL)
					} else {
						insertLink(fileURL)
					}
					fileManagerModalDestroy()
				}
			}
			window.addEventListener('message', explorerMessageListener, false)

			resolve()

		})
	}

	/**
	 * Crea el modal del explorador de archivos
	 * @param {String} url 
	 */
	function fileManagerModalCreate(url) {
		const $modal = $(`<div id="fileManagerModal" class="ui modal">
			<div class="content">
				<iframe id="fileManagerIframe" src="${url}" style="width: 100%; height: 500px; border: none;"></iframe>
			</div>
		</div>`)
		$('body').append($modal)
		$modal.modal({
			closable: true,
			onHidden: () => { }
		}).modal('show')
		fileManagerModal = $modal
	}

	/**
	 * Destruye el modal del explorador de archivos
	 * @param {String} url 
	 */
	function fileManagerModalDestroy() {
		if (fileManagerModal !== null) {
			fileManagerModal.modal('hide')
			fileManagerModal.remove()
		}
	}

	/**
	 * Pide a elFinder el token CSRF que exige «upload» (open con init=1) y lo guarda para la instancia
	 * @param {String|null} [staleToken=null] El token que el servidor rechazó: solo ese se renueva
	 * @returns {Promise<String>}
	 */
	function requestCSRFToken(staleToken = null) {

		if (csrfToken !== null && csrfToken !== staleToken) {
			return Promise.resolve(csrfToken)
		}

		if (csrfTokenRequest !== null) {
			return csrfTokenRequest
		}

		csrfToken = null

		const openURL = new URL(fileManagerConfigURL, pcsphpGlobals.baseURL)
		openURL.searchParams.set('cmd', 'open')
		openURL.searchParams.set('init', 1)
		openURL.searchParams.set('target', uploadTargetHash)

		csrfTokenRequest = new Promise(function (resolve, reject) {
			getRequest(openURL)
				.done(data => {
					const token = data !== null && typeof data == 'object' && typeof data.csrf == 'string' && data.csrf.length > 0 ? data.csrf : null
					if (token !== null) {
						csrfToken = token
						resolve(token)
					} else {
						reject(data)
					}
				})
				.fail(errorData => {
					reject(errorData)
				})
				.always(() => {
					csrfTokenRequest = null
				})
		})

		return csrfTokenRequest

	}

	/**
	 * @param {String} text
	 * @returns {String}
	 */
	function escapeNoticeText(text) {
		return String(text)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;')
	}

	/**
	 * El texto legible de una lista de errores de elFinder, como lo arma su cliente: claves traducidas y sus $1, $2… con los parámetros que las siguen
	 * @param {String|Array} errors
	 * @returns {String}
	 */
	function elFinderErrorText(errors) {

		const flat = []
		const flatten = (value) => {
			if (Array.isArray(value)) {
				value.forEach(flatten)
			} else if ((typeof value == 'string' && value.length > 0) || typeof value == 'number') {
				flat.push(String(value))
			}
		}
		flatten(errors)

		const consumed = []
		const parts = []
		for (let i = 0; i < flat.length; i++) {
			if (consumed.includes(i)) {
				continue
			}
			const translated = _i18n(langGroupFileManager, flat[i])
			parts.push(String(translated).replace(/\$(\d+)/g, (match, placeholder) => {
				const index = i + parseInt(placeholder)
				if (index < flat.length) {
					consumed.push(index)
					return flat[index]
				}
				return match
			}))
		}

		return parts.join(' ')

	}

	/**
	 * El aviso de una subida fallida, siempre como texto
	 * @param {Object|String|null} errorData Respuesta de elFinder o jqXHR
	 * @returns {String}
	 */
	function uploadErrorText(errorData) {

		let text = ''

		if (typeof errorData == 'string') {
			text = errorData
		} else if (errorData !== null && typeof errorData == 'object') {
			const response = errorData.responseJSON !== null && typeof errorData.responseJSON == 'object' ? errorData.responseJSON : errorData
			//El «message» ya viene traducido (p. ej. el 401 sin sesión); su «error» es un código, no una clave de elFinder.
			if (typeof response.message == 'string') {
				text = response.message
			}
			if (text.length === 0 && typeof response.error != 'undefined') {
				text = elFinderErrorText(response.error)
			}
			if (text.length === 0 && typeof response.warning != 'undefined') {
				text = elFinderErrorText(response.warning)
			}
		}

		//El toast pinta HTML: lo que llega del servidor se escapa para que se vea como texto.
		return text.length > 0 ? escapeNoticeText(text) : _i18n(langGroup, 'No se pudo subir el archivo.')

	}

	/**
	 * @param {Object} loader 
	 */
	function UploadAdapter(loader) {

		const handleError = function (errorData, reject) {
			errorMessage(_i18n(langGroup, 'Error'), uploadErrorText(errorData))
			//Sin argumento: CKEditor mostraría el motivo con window.alert.
			reject()
		}

		let upload = function (file, resolve, reject) {

			if (fileManagerConfigURL.length === 0) {
				handleError(_i18n(langGroup, 'No se pueden subir imágenes desde el editor en esta instalación.'), reject)
				return
			}

			const uploadURL = new URL(fileManagerConfigURL, pcsphpGlobals.baseURL)
			uploadURL.searchParams.set('cmd', 'upload')
			uploadURL.searchParams.set('target', uploadTargetHash)
			uploadURL.searchParams.set('overwrite', 0)

			const send = function (token, retried) {

				const formUploadData = new FormData()
				formUploadData.append('upload[]', file)

				//Token caducado o de otra sesión: se renueva y se repite la subida una sola vez.
				const retryOrFail = function (response, errorData) {
					if (!retried && response !== null && typeof response == 'object' && response.csrfReload === true) {
						requestCSRFToken(token).then(newToken => send(newToken, true), tokenError => handleError(tokenError, reject))
					} else {
						handleError(errorData, reject)
					}
				}

				postRequest(uploadURL, formUploadData, { 'X-elFinder-CSRF': token })
					.done(data => {
						if (data !== null && typeof data == 'object' && Array.isArray(data.added) && data.added.length > 0) {
							const uploadedElement = data.added[0]
							const uploadedElementURL = uploadedElement.url
							const fileURL = uploadedElementURL.replace(pcsphpGlobals.baseURL, '').replace(/(^\/|\/$)/g, '')
							resolve({
								'default': fileURL,
							})
						} else {
							//Un archivo rechazado llega con 200, sin «added» y con el motivo en «warning».
							retryOrFail(data, data !== null && typeof data == 'object' ? data : null)
						}
					})
					.fail((errorData) => {
						const responseJSON = errorData !== null && typeof errorData == 'object' && errorData.responseJSON !== null && typeof errorData.responseJSON == 'object' ? errorData.responseJSON : null
						retryOrFail(responseJSON, errorData)
					})

			}

			requestCSRFToken().then(token => send(token, false), tokenError => handleError(tokenError, reject))

		}

		this.upload = function () {

			return new Promise(function (resolve, reject) {

				if (loader.file instanceof Promise || (loader.file && typeof loader.file.then === 'function')) {

					loader.file.then(function (file) {
						upload(file, resolve, reject)
					})

				} else {
					upload(loader.file, resolve, reject)
				}

			})

		}

		this.abort = function () {
			fileManagerModalDestroy()
		}

	}

	/**
	 * @param {String[]|String} url 
	 * @returns {void}
	 */
	function insertImages(url) {

		const model = editorInstance.model
		const imgCmd = editorInstance.commands.get('imageInsert')
		let inserted = false

		model.change(writer => {
			const selectedElement = model.document.selection.getSelectedElement()
			//Con un widget seleccionado imageInsert está deshabilitado y no hace nada: se inserta detrás, sin sustituirlo.
			if (selectedElement !== null && model.schema.isObject(selectedElement)) {
				writer.setSelection(writer.createPositionAfter(selectedElement))
				imgCmd.refresh()
			}
			if (imgCmd.isEnabled) {
				editorInstance.execute('imageInsert', { source: url })
				inserted = true
			}
		})

		if (!inserted) {
			errorMessage(_i18n(langGroup, 'Error'), _i18n(langGroup, 'No se puede insertar la imagen en esta posición del texto.'))
		}

	}

	/**
	 * @param {String} url 
	 * @param {Object} attributes 
	 */
	function insertLink(url, attributes = {}) {
		let linkName = decodeURIComponent(url).split('/').pop()
		linkName = typeof linkName == 'string' && linkName.length > 0 ? linkName : url
		editorInstance.model.enqueueChange('transparent', writer => {
			const textNode = writer.createText(linkName, {
				...attributes,
				linkHref: url
			})
			const position = editorInstance.model.document.selection.getFirstPosition()
			editorInstance.model.insertContent(textNode, position)
		})
	}

	instantiate(adapterOptions)

	return instance
}

RichEditorAdapterComponent.events = {
	instanceReady: 'instanceReady',
}

RichEditorAdapterComponent.componentsSelectors = []

/**
* @param {String} name 
* @returns {void}
*/
RichEditorAdapterComponent.registerDynamicMessages = function (name) {

	if (typeof pcsphpGlobals != 'object') {
		pcsphpGlobals = {}
	}
	if (typeof pcsphpGlobals.messages != 'object') {
		pcsphpGlobals.messages = {}
	}
	if (typeof pcsphpGlobals.messages.es != 'object') {
		pcsphpGlobals.messages.es = {}
	}
	if (typeof pcsphpGlobals.messages.en != 'object') {
		pcsphpGlobals.messages.en = {}
	}

	let es = {
	}

	let en = {
		'Falta(n) el componente o el textarea en el DOM.': 'The component or textarea is missing in the DOM.',
		'Error en RichEditorAdapterComponent': 'Error in RichEditorAdapterComponent',
		'Ha ocurrido un error al instanciar.': 'An error occurred while instantiating.',
		'Ha ocurrido un error al instanciar RichEditorAdapterComponent.': 'An error occurred while instantiating RichEditorAdapterComponent.',
		'El componente "%r" ya está en uso.': 'The component "%r" is already in use.',
		'Error': 'Error',
		'No se puede insertar la imagen en esta posición del texto.': 'The image cannot be inserted at this position in the text.',
		'Debe seleccionar una imagen': 'You must select an image',
		'No se pudo subir el archivo.': 'The file could not be uploaded.',
		'No se pueden subir imágenes desde el editor en esta instalación.': 'Images cannot be uploaded from the editor in this installation.',
	}

	for (let i in es) {
		if (typeof pcsphpGlobals.messages.es[name] == 'undefined') pcsphpGlobals.messages.es[name] = {}
		pcsphpGlobals.messages.es[name][i] = es[i]
	}

	for (let i in en) {
		if (typeof pcsphpGlobals.messages.en[name] == 'undefined') pcsphpGlobals.messages.en[name] = {}
		pcsphpGlobals.messages.en[name][i] = en[i]
	}
}
