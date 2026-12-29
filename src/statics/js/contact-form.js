window.addEventListener(pcsphpGlobals.events.configurationsAndWindowLoad, function (e) {

	let formSelector = '[contact-form]'

	let captchaResponse = {}
	let captchaResult = false
	let captchaMessage = ''
	let captchaToken = ''
	let captchaAdapterDefined = typeof GoogleCaptchaV3Adapter !== 'undefined'
	//La clave de sitio llega del servidor (api-keys.php). Vacía: sin adaptador, y el servidor rechaza el envío.
	let captchaSiteKey = pcsphpGlobals.frontConfigurationsFromBackend.GoogleReCaptchaV3SiteKey
	captchaSiteKey = typeof captchaSiteKey == 'string' ? captchaSiteKey.trim() : ''
	/** @type {String|null} Dónde falló el último intento de captcha (el `reason` de failed); null si no ha fallado */ let captchaFailure = null
	let captchaTokenTime = 0
	let recaptchaEval = () => { }
	let recaptchaRestart = () => { }
	let recaptchaInsist = () => { }
	let recaptchaReplace = () => { }
	let recaptchaWhenReplaced = (/** @type {Function} */ callback) => callback()

	if (captchaAdapterDefined && captchaSiteKey.length > 0) {
		let captchaAdapter = new GoogleCaptchaV3Adapter({
			key: captchaSiteKey,
		})
		let captchaRunning = false
		let startedAt = 0
		let insistUntil = 0
		let insistTimer = 0
		/** @type {Function|null} */ let restorePrevious = null
		/** @type {Boolean} Se espera el relevo del token que llevó un envío fallido */ let replacing = false
		/** @type {Function[]} */ let whenReplaced = []
		const replaced = function () {
			replacing = false
			whenReplaced.splice(0).forEach((callback) => callback())
		}
		//El último token no pasó la prueba: el adaptador dio su mensaje y ningún token vale.
		const isRejected = () => !captchaResult && captchaMessage.length > 0
		recaptchaEval = function () {
			if (captchaRunning) {
				return
			}
			captchaRunning = true
			restorePrevious = null
			startedAt = Date.now()
			clearTimeout(insistTimer)
			//Desde un fallo o un rechazo y hasta que algo salga bien, sin pantalla de carga: quien ya está escribiendo no se queda sin página.
			captchaAdapter[captchaFailure === null && !replacing && !isRejected() ? 'execute' : 'renew'](function (response, success, message, token) {
				captchaRunning = false
				captchaFailure = null
				const previous = [captchaResult, captchaToken, captchaTokenTime, insistUntil]
				//Con un token nuevo no se vuelve atrás, aunque falle otro intento que siga en marcha.
				restorePrevious = success ? null : () => { [captchaResult, captchaToken, captchaTokenTime, insistUntil] = previous }
				insistUntil = 0
				clearTimeout(insistTimer)
				captchaResponse = response
				captchaResult = success
				captchaMessage = message
				captchaToken = token
				captchaTokenTime = Date.now()
				//Si el relevo no pasa la prueba, vuelve el que había: puede no estar gastado, y quien escribe no se queda parado.
				if (replacing && restorePrevious !== null) {
					restorePrevious()
				}
				replaced()
			})
		}
		recaptchaRestart = function () {
			//El token es de un solo uso: el que acaba de servir no vale para otro envío.
			captchaResult = false
			captchaMessage = ''
			captchaToken = ''
			recaptchaEval()
		}
		//Tras un envío parado, reintenta de fondo cada 5 s durante 2 minutos: al volver el servicio, el primer reenvío sale.
		recaptchaInsist = function () {
			insistUntil = Date.now() + 120 * 1000
			recaptchaEval()
		}
		//Tras un envío fallido el token puede estar gastado: se pide otro, y el que hay se queda hasta que llegue.
		recaptchaReplace = function () {
			replacing = true
			recaptchaInsist()
		}
		//Quien reenvía enseguida espera al relevo en curso; el adaptador le pone tope.
		recaptchaWhenReplaced = function (callback) {
			if (replacing) {
				whenReplaced.push(callback)
			} else {
				callback()
			}
		}
		captchaAdapter.on('prepare', function () {
			recaptchaEval()
			setInterval(recaptchaEval, 120 * 1000)
		})
		captchaAdapter.on('failed', function (e, data) {
			captchaRunning = false
			captchaFailure = data.reason
			//Un resultado que no vale llega al callback justo antes de failed: el token que ya había sigue sirviendo.
			if (restorePrevious !== null) {
				restorePrevious()
				restorePrevious = null
			}
			//El servidor guarda cada token una hora: si no se ha podido renovar, el que hay sirve hasta poco antes.
			if (Date.now() - captchaTokenTime > 55 * 60 * 1000) {
				captchaResult = false
			}
			clearTimeout(insistTimer)
			if (Date.now() < insistUntil) {
				insistTimer = setTimeout(recaptchaEval, Math.max(1000, 5000 - (Date.now() - startedAt)))
			}
			replaced()
		})
	} else {
		captchaResult = true
	}

	//El campo puede ir dentro de su etiqueta: se quita de la copia para que el aviso lleve solo el nombre. Sin etiqueta, vacío.
	let labelName = function (/** @type {HTMLInputElement} */ element) {
		let label = (element.labels && element.labels[0]) || element.parentElement.querySelector('label')
		if (!label) {
			return ''
		}
		let copy = /** @type {HTMLElement} */ (label.cloneNode(true))
		copy.querySelectorAll('input, select, textarea, button').forEach((control) => control.remove())
		return copy.innerHTML.trim()
	}

	//Un `invalid` por campo, en su orden: el foco es del primero que lo acepte. Se rearma con setTimeout y no con una
	//microtarea, que con un clic de verdad corre entre un `invalid` y el siguiente.
	let invalidFocused = false
	let focusFirstInvalid = function (/** @type {HTMLElement} */ element) {
		if (invalidFocused) {
			return
		}
		element.focus()
		invalidFocused = document.activeElement === element
		if (invalidFocused) {
			setTimeout(() => { invalidFocused = false }, 0)
		}
	}

	//Con un campo propio: el del formulario puede ser type="text". El patrón pide lo que el servidor y el navegador no: el
	//punto del dominio, y ninguno al principio, al final ni doble antes de la arroba.
	let isEmail = function (/** @type {String} */ value) {
		let probe = document.createElement('input')
		probe.type = 'email'
		probe.pattern = '[^.@]+([.][^.@]+)*@.+[.].+'
		//Puesto desde aquí, el navegador no convierte un dominio con eñe o tildes y lo daría por malo: esas letras cuentan como una x.
		probe.value = value.trim().replace(/[^\x00-\x7F](?!.*@)/g, 'x')
		return probe.validity.valid
	}

	let form = genericFormHandler(formSelector, {
		onSetFormData: function (formData, form) {
			return new Promise(function (resolve) {
				const current = captchaToken
				recaptchaWhenReplaced(function () {
					formData.set('tokenCaptcha', captchaResult ? captchaToken : current)
					resolve(formData)
				})
			})
		},
		validate: function (form) {
			let valid = true
			if (!captchaResult) {
				valid = false
				if (captchaFailure !== null) {
					let texts = captchaFailure === 'verify' ? [
						'No se ha podido completar la comprobación antirrobots',
						'El servidor no ha contestado como se esperaba o se ha perdido la conexión. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.',
					] : [
						'No ha cargado la comprobación antirrobots',
						'Puede impedirlo un bloqueador de anuncios o la red. Permita reCAPTCHA en esta página o revise su conexión, espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.',
					]
					//12 s para leerlo entero. Con contact-notices.css no manda displayTime sino su variable: se pone solo en este aviso,
					//y solo si el diseño no ha dado la suya.
					errorMessage(_i18n('GoogleCaptchaV3Adapter', texts[0]), _i18n('GoogleCaptchaV3Adapter', texts[1]), null, {
						displayTime: 12000,
						onShow: function () {
							let box = this[0]
							if (getComputedStyle(box).getPropertyValue('--contact-notice-duration').trim() === '') {
								box.style.setProperty('--contact-notice-duration', '12s')
							}
						},
					})
					recaptchaInsist()
				} else {
					//Sin respuesta todavía no hay mensaje: un aviso vacío no dice nada.
					errorMessage(`${captchaMessage || _i18n('errors', 'unknown_error_try_later')}`, '')
					//El aviso dice que se vuelva a enviar: con el token rechazado no saldría nunca.
					if (captchaMessage.length > 0) {
						recaptchaInsist()
					}
				}
			}
			return valid
		},
		onSuccess: function () {
			recaptchaRestart()
			form[0].reset()
		},
		onError: function (formProcess) {
			recaptchaReplace()
			//El navegador da por bueno un campo con solo espacios y el servidor no: el foco va al que rechaza.
			let elements = Array.from(formProcess[0].elements)
			let rejected = elements.find((element) => ['name', 'email', 'message'].includes(element.name) && element.value.trim().length === 0)
				|| elements.find((element) => element.name === 'email' && !isEmail(element.value))
			if (rejected) {
				rejected.focus()
			}
		},
		onInvalidEvent: function (event) {
			/** @type {HTMLElement} */ let element = event.target
			let validationMessage = element.validationMessage
			errorMessage([labelName(element), validationMessage].filter((text) => text.length > 0).join(': '))
			event.preventDefault()
			focusFirstInvalid(element)
		}
	})

})
