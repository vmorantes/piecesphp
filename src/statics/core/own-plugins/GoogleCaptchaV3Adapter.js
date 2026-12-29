/**
 * @function GoogleCaptchaV3Adapter
 *  
 * @param {AdapterOptions} configurations  
 */
function GoogleCaptchaV3Adapter(configurations = {}) {

	const LANG_GROUP = 'GoogleCaptchaV3Adapter'

	GoogleCaptchaV3Adapter.registerDynamicMessages(LANG_GROUP)

	/**
	 * @typedef AdapterOptions
	 * @property {String} [apiURL=https://www.google.com/recaptcha/api.js?render=reCAPTCHA_site_key]
	 * @property {URL} [backendURL=recaptcha/google-recaptcha-v3/action/recaptcha-verify/]
	 * @property {String} key
	 */

	//──── Valores de configuración ──────────────────────────────────────────────────────────
	/** @type {AdapterOptions} Configuración por defecto de la clase */
	let defaultAdapterOptions = {
		apiURL: 'https://www.google.com/recaptcha/api.js',
		backendURL: new URL('recaptcha/google-recaptcha-v3/action/recaptcha-verify/', document.baseURI),
		key: '',
	}

	//──── Objetos ───────────────────────────────────────────────────────────────────────────
	/** @type {GoogleCaptchaV3Adapter} Instancia */ let instance = this
	/** @type {AdapterOptions} Configuraciones de la clase */ let adapterOptions

	//──── Eventos personalizados ────────────────────────────────────────────────────────────	
	/** @type {String} */ let eventsPrefix = 'event-GoogleCaptchaV3Adapter'
	/** @type {HTMLElement} */ let eventer = document.createElement('eventer-GoogleCaptchaV3Adapter')
	/** @type {Event[]} */ let events = {
		prepare: {
			event: new Event(`${eventsPrefix}-prepare`),
			data: {},
			wasDispatch: false,
			canDispatch: function (element) {
				return element.wasDispatch
			},
		},
		failed: {
			event: new Event(`${eventsPrefix}-failed`),
			data: { reason: '' },
			wasDispatch: false,
			canDispatch: function (element) {
				return element.wasDispatch
			},
		},
	}

	//──── Varios ────────────────────────────────────────────────────────────────────────────
	/** @type {Number} Tope de cada espera, en milisegundos */ const WAIT_LIMIT = 10 * 1000
	/** @type {Boolean} El evento prepare ya salió */ let isPrepared = false
	/** @type {Boolean} La API está en la página y no consta que se haya quedado a medias */ let isLoaded = false
	/** @type {{promise: Promise<void>, resolve: Function, reject: Function, expired: Boolean, isRenewed: Boolean}|null} La carga en curso */ let loading = null
	/** @type {HTMLScriptElement|null} */ let apiScript = null
	/** @type {Number} */ let scriptCount = 0
	/** @type {AbortController[]} Las comprobaciones de una carga colgada que siguen esperando */ let checks = []
	/** @type {Number} */ let lastRun = 0
	/** @type {Number} El execute() más nuevo, sin contar los renew() */ let lastExecute = 0
	/** @type {Number} El intento más nuevo que ha dado un resultado válido */ let lastAnswered = 0
	/** @type {String} El último motivo escrito en la consola: los reintentos no lo repiten */ let lastWarned = ''

	prepare(configurations)

	/**
	 * Pide un token y lo verifica en el servidor, con la pantalla de carga. Si no puede, emite failed; y si el servidor
	 * contestó con `verify` pero sin un resultado válido, antes llama a callback con success en false.
	 *
	 * @method execute
	 * @param {Function(response:Object, success:Boolean, message:String, token:String)} callback
	 * @returns {void}
	 */
	this.execute = (callback) => {
		run(callback, 'grecaptcha-execute-GoogleCaptchaV3Adapter')
	}

	/**
	 * Como execute, sin pantalla de carga: para renovar o reintentar mientras alguien usa la página.
	 *
	 * @method renew
	 * @param {Function(response:Object, success:Boolean, message:String, token:String)} callback
	 * @returns {void}
	 */
	this.renew = (callback) => {
		run(callback, null)
	}

	/**
	 * prepare: la API ha cargado; sale una sola vez, aunque sea tarde. failed: una carga, un execute o un renew no ha podido,
	 * y su segundo argumento lleva en `reason` dónde: load, ready, execute o verify.
	 *
	 * @method on
	 * @param {String} eventName
	 * @param {Function} callback
	 * @returns {void}
	 */
	this.on = (eventName, callback) => {

		let eventPrefixed = `${eventsPrefix}-${eventName}`

		if (typeof events[eventName] !== 'undefined' && typeof callback == 'function') {

			eventer.addEventListener(eventPrefixed, function (e) {

				let eventConfig = events[eventName]

				callback(e, eventConfig.data)

				events[eventName].wasDispatch = true

			})

		}

	}

	/**
	 * @method dispatch
	 * @param {String} eventName
	 * @returns {void}
	 */
	this.dispatch = (eventName) => {

		if (typeof events[eventName] !== 'undefined') {

			let eventConfig = events[eventName]

			let eventObject = eventConfig.event
			let wasDispatch = eventConfig.wasDispatch
			let canDispatch = eventConfig.canDispatch(eventConfig)

			if (canDispatch) {
				eventer.dispatchEvent(events[eventName].event)
			}

		}

	}

	/**
	 * @function prepare
	 * @param {AdapterOptions} configurations 
	 */
	function prepare(configurations = {}) {
		const loaderName = 'PREPARE-GoogleCaptchaV3Adapter'
		showGenericLoader(loaderName)
		try {

			configOptions(configurations)

			const wait = waitWithLimit(loaderName, () => 'load')
			load().then(wait.end, wait.fail)

		} catch (error) {
			errorMessage(_i18n(LANG_GROUP, 'Error'), _i18n(LANG_GROUP, 'Ha ocurrido un error al configurar GoogleCaptchaV3Adapter'))
			console.error(error)
			removeGenericLoader(loaderName)
			//Tras el constructor: antes nadie ha podido llamar a on().
			setTimeout(() => notifyFailure('load'), 0)
		}

	}

	/**
	 * @function run
	 * @param {Function} callback
	 * @param {String|null} loaderName Sin nombre, sin pantalla de carga
	 * @returns {Promise<void>}
	 */
	async function run(callback, loaderName) {

		const number = ++lastRun
		let stage = 'load'

		if (loaderName !== null) {
			lastExecute = number
			showGenericLoader(loaderName)
		}

		const wait = waitWithLimit(loaderName, () => stage)
		//Pasado el tope sigue viva por si contesta tarde. Antes de pedir el token cede ante otra más nueva, que espera la misma carga;
		//después, solo si la nueva ya ha contestado: si no, con un servidor lento cada reintento tiraría el anterior.
		const newest = () => stage === 'load' || stage === 'ready' ? lastRun : lastAnswered
		//Un execute() cede siempre ante otro execute(): quien envía en el callback y pulsa dos veces no envía dos.
		const isReplaced = () => wait.isOver() && (number < newest() || (loaderName !== null && number < lastExecute))
		//Una verificación colgada no se queda ocupando una conexión con el servidor.
		const verification = new AbortController()
		let verificationLimit = null
		let result = null
		let isValid = false

		try {

			await load()
			if (isReplaced()) {
				return
			}

			stage = 'ready'
			await new Promise((resolve) => grecaptcha.ready(resolve))
			apiIsHere()
			if (isReplaced()) {
				return
			}

			stage = 'execute'
			const token = await grecaptcha.execute(adapterOptions.key, { action: 'submit' })
			if (!isText(token)) {
				throw new Error('reCAPTCHA no ha devuelto un token')
			}
			if (isReplaced()) {
				return
			}

			stage = 'verify'
			verificationLimit = setTimeout(() => verification.abort(), 3 * WAIT_LIMIT)
			const response = await fetch(new URL(adapterOptions.backendURL.href), {
				method: 'POST',
				signal: verification.signal,
				headers: {
					'Content-Type': 'application/json'
				},
				body: JSON.stringify({
					'token': token,
				})
			})
			result = await response.json()
			const verify = result !== null && typeof result == 'object' ? result.verify : null
			if (verify === null || typeof verify != 'object') {
				throw new Error('La verificación no ha contestado lo esperado')
			}
			isValid = response.ok && typeof verify.success == 'boolean' && (!verify.success || isText(verify.token))
			//Pasado el tope, failed ya salió: una respuesta tardía solo cuenta si vale.
			if (isReplaced() || (!isValid && wait.isOver())) {
				return
			}

		} catch (error) {
			wait.fail(error)
			return
		} finally {
			clearTimeout(verificationLimit)
		}

		if (isValid) {
			lastAnswered = Math.max(lastAnswered, number)
			lastWarned = ''
		}

		//Fuera del try: un error de quien llama no es un fallo del captcha.
		try {
			const success = isValid && result.verify.success
			const message = !success ? _i18n(LANG_GROUP, 'No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.') : 'OK'
			callback(result, success, message, result.verify.token)
		} finally {
			if (isValid) {
				wait.end()
			} else {
				wait.fail(new Error('La verificación no ha contestado un resultado válido'))
			}
		}

	}

	/**
	 * Una espera con tope: acaba una sola vez, retira su pantalla de carga y, si acaba mal, avisa con failed.
	 *
	 * @function waitWithLimit
	 * @param {String|null} loaderName
	 * @param {Function():String} getStage
	 * @returns {{end: Function, fail: Function, isOver: Function():Boolean}}
	 */
	function waitWithLimit(loaderName, getStage) {

		let isOver = false

		const end = () => {
			if (isOver) {
				return false
			}
			isOver = true
			clearTimeout(limit)
			if (loaderName !== null) {
				removeGenericLoader(loaderName)
			}
			return true
		}

		const fail = (error) => {
			if (end()) {
				//El siguiente intento pide otra vez el script: puede haber llegado y no terminar de arrancar.
				if (getStage() === 'ready') {
					isLoaded = false
				}
				if (lastWarned !== getStage()) {
					lastWarned = getStage()
					console.warn('GoogleCaptchaV3Adapter', getStage(), error)
				}
				notifyFailure(getStage())
			}
		}

		const limit = setTimeout(() => {
			if (getStage() === 'load' && loading !== null) {
				loading.expired = true
			}
			fail(new Error('Tiempo de espera agotado'))
		}, WAIT_LIMIT)

		return { end, fail, isOver: () => isOver }

	}

	/**
	 * Carga la API si no está. Una carga en curso se comparte; si agotó su tope, se comprueba si el servicio ha vuelto.
	 *
	 * @function load
	 * @returns {Promise<void>}
	 */
	function load() {

		if (isLoaded) {
			return Promise.resolve()
		}

		if (loading === null) {
			const next = { expired: false, isRenewed: false }
			next.promise = new Promise((resolve, reject) => {
				next.resolve = resolve
				next.reject = reject
			})
			insertScript(apiURL())
			loading = next
		} else if (loading.expired) {
			const current = loading
			current.expired = false
			current.isRenewed = false
			checkService()
			setTimeout(() => {
				//Con un script nuevo ya pedido no se pregunta otra vez: cada respuesta pondría otro más.
				if (loading === current && !current.expired && !current.isRenewed) {
					checkService()
				}
			}, WAIT_LIMIT / 2)
		}

		return loading.promise

	}

	/**
	 * La dirección de la API, distinta en cada intento: el navegador une dos peticiones iguales, y la nueva se quedaría
	 * esperando a la colgada.
	 *
	 * @function apiURL
	 * @returns {String}
	 */
	function apiURL() {
		const url = new URL(adapterOptions.apiURL)
		url.searchParams.set('render', adapterOptions.key)
		if (scriptCount > 0) {
			url.searchParams.set('pcs-retry', `${Date.now()}-${scriptCount}`)
		}
		scriptCount++
		return url.href
	}

	/**
	 * Con el script colgado, pregunta por él con fetch y solo lo cambia si hay respuesta: un script pedido no se puede
	 * cancelar, y unos cuantos colgados agotan las conexiones del navegador con ese servidor.
	 *
	 * @function checkService
	 * @returns {void}
	 */
	function checkService() {

		const check = new AbortController()
		const insert = () => {
			if (loading !== null && checks.includes(check)) {
				stopChecks(0)
				loading.isRenewed = true
				insertScript(apiURL())
			}
		}

		checks.push(check)
		//Quedan dos a la vez: la nueva no corta a la anterior, que puede estar a punto de contestar.
		stopChecks(2)
		//También si falla: una política de contenido puede prohibir el fetch y permitir el script.
		fetch(apiURL(), { mode: 'no-cors', cache: 'no-store', signal: check.signal }).then(insert, insert)

	}

	/**
	 * @function stopChecks
	 * @param {Number} remaining Cuántas se dejan, las más nuevas
	 * @returns {void}
	 */
	function stopChecks(remaining) {
		while (checks.length > remaining) {
			checks.shift().abort()
		}
	}

	/**
	 * @function insertScript
	 * @param {String} url
	 * @returns {void}
	 */
	function insertScript(url) {

		const script = document.createElement('script')

		const failed = (error) => {
			//El script reemplazado ya no decide: la carga la lleva el nuevo.
			if (script === apiScript && loading !== null) {
				const current = loading
				loading = null
				current.reject(error)
			}
		}
		script.onload = () => {
			//Un bloqueador puede servir un archivo vacío en su lugar: carga, pero no trae la API.
			if (typeof grecaptcha != 'undefined' && grecaptcha !== null && typeof grecaptcha.ready == 'function') {
				apiIsHere()
			} else {
				failed(new Error('El script ha cargado sin grecaptcha'))
			}
		}
		script.onerror = () => failed(new Error('El script no ha cargado'))
		script.async = true
		script.src = url

		if (apiScript !== null) {
			apiScript.remove()
		}
		apiScript = script
		document.body.appendChild(script)

	}

	/**
	 * @function apiIsHere
	 * @returns {void}
	 */
	function apiIsHere() {

		isLoaded = true
		stopChecks(0)

		if (loading !== null) {
			const current = loading
			loading = null
			current.resolve()
		}

		if (!isPrepared) {
			isPrepared = true
			eventer.dispatchEvent(events.prepare.event)
		}

	}

	/**
	 * @function notifyFailure
	 * @param {String} reason
	 * @returns {void}
	 */
	function notifyFailure(reason) {
		events.failed.data = { reason }
		eventer.dispatchEvent(events.failed.event)
	}

	/**
	 * @function isText
	 * @param {*} value
	 * @returns {Boolean}
	 */
	function isText(value) {
		return typeof value == 'string' && value.length > 0
	}

	/**
	 * @function configOptions
	 * @param {AdapterOptions} configurations 
	 */
	function configOptions(configurations = {}) {
		//Configuraciones de adapterOptions
		adapterOptions = processByDefaultValues(defaultAdapterOptions, configurations)
	}

	/**
	 * @function processByStructure
	 * @param {Object} defaultValues 
	 * @param {Object} data 
	 * @returns {Object}
	 */
	function processByDefaultValues(defaultValues, data) {

		for (let option in defaultValues) {
			let defaultOption = defaultValues[option]
			if (typeof data[option] == 'undefined') {
				data[option] = defaultOption
			} else {
				if (typeof data[option] != typeof defaultOption) {
					data[option] = defaultOption
				}
			}
		}

		return data

	}

	return this

}

GoogleCaptchaV3Adapter.registerDynamicMessages = function (name) {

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
		'Error': 'Error',
		'Ha ocurrido un error al configurar GoogleCaptchaV3Adapter': 'Ha ocurrido un error al configurar GoogleCaptchaV3Adapter',
		'No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.': 'No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.',
		'No ha cargado la comprobación antirrobots': 'No ha cargado la comprobación antirrobots',
		'Puede impedirlo un bloqueador de anuncios o la red. Permita reCAPTCHA en esta página o revise su conexión, espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.': 'Puede impedirlo un bloqueador de anuncios o la red. Permita reCAPTCHA en esta página o revise su conexión, espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.',
		'No se ha podido completar la comprobación antirrobots': 'No se ha podido completar la comprobación antirrobots',
		'El servidor no ha contestado como se esperaba o se ha perdido la conexión. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.': 'El servidor no ha contestado como se esperaba o se ha perdido la conexión. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.',
	}
	let en = {
		'Error': 'Error',
		'Ha ocurrido un error al configurar GoogleCaptchaV3Adapter': 'An error occurred while configuring GoogleCaptchaV3Adapter',
		'No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.': 'The anti-robot check was not passed. Wait a few seconds and send again: what you wrote is still here.',
		'No ha cargado la comprobación antirrobots': 'The anti-robot check did not load',
		'Puede impedirlo un bloqueador de anuncios o la red. Permita reCAPTCHA en esta página o revise su conexión, espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.': 'An ad blocker or your network may be preventing it. Allow reCAPTCHA on this page or check your connection, wait a few seconds and send again: what you wrote is still here.',
		'No se ha podido completar la comprobación antirrobots': 'The anti-robot check could not be completed',
		'El servidor no ha contestado como se esperaba o se ha perdido la conexión. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.': 'The server did not answer as expected or the connection was lost. Wait a few seconds and send again: what you wrote is still here.',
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
