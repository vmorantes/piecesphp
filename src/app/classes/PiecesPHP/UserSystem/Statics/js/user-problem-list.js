$(document).ready(function (e) {

	const LOADER_NAME = "RECOVERY_LOADER"
	const LANG_GROUP = "userProblems"

	//Con `<base>`, `href="#"` llevaría al inicio: las opciones abren ventanas.
	$('nav.cards a[href="#"]').on("click", (event) => event.preventDefault())

	//El fondo de esta página, en el panel de marca: sin imagen (o sin el atributo) queda el del tema.
	const brand = $("[bg-js]")
	const brandData = brand.attr("bg-js")
	if (typeof brandData == "string" && brandData !== "") {
		try {
			const brandImages = JSON.parse(atob(brandData))
			const brandImage = Array.isArray(brandImages) ? brandImages[0] : null
			if (typeof brandImage == "string" && brandImage !== "") {
				brand.addClass("with-image").css("background-image", `url(${brandImage})`)
			}
		} catch (error) {
			console.error(error)
		}
	}

	//Las URLs las pinta la vista con routeName() en [data-problems-routes]: sin ellas no se inventa ninguna.
	const routesElement = $("[data-problems-routes]")
	const routeAttribute = (attribute) => {
		const value = routesElement.first().attr(attribute)
		if (typeof value == "string" && value.trim() !== "") {
			return value.trim()
		}
		console.error(`Problemas para ingresar: falta ${attribute} en [data-problems-routes]`)
		return null
	}
	const otherProblemsPage = typeof OTHER_PROBLEMS_FORM == "string" && OTHER_PROBLEMS_FORM !== "" ? OTHER_PROBLEMS_FORM : null

	const recoveryItemUserAndPass = $("nav [recovery-user-pass]")
	const recoveryModalUserAndPass = $("[modal-password]")
	const recoveryItemUserName = $("nav [recovery-user-name]")
	const recoveryModalUserName = $("[modal-user-name]")
	const recoveryItemUserBlocked = $("nav [user-blocked]")
	const recoveryModalUserBlocked = $("[modal-user-blocked]")
	const userProblemItem = $("[other-problem-item]")
	const userProblemModal = $("[modal-user-support]")
	//Sin restoreFocus: Fomantic devolvía el foco a la tarjeta al terminar de ocultar y se lo quitaba al aviso abierto
	//justo después; el foco lo lleva esta pantalla.
	const modalSettings = (onShow) => ({ closeIcon: false, allowMultiple: true, restoreFocus: false, onShow })

	//El valor recortado; también queda recortado en el campo, para que la validación nativa vea lo que se envía.
	const trimmedValue = (field) => {
		const value = String(field.val() ?? "").trim()
		field.val(value)
		return value
	}

	//── Ventanas superpuestas (el aviso común y «No tengo un usuario») ─────────────────────────────────────────────

	//Escape, botón «Cerrar» y clic fuera; el foco va al título al abrir y vuelve a quien la abrió al cerrar.
	const createOverlay = (element, titleId) => {
		const card = element.find(".card-ui-center")
		const title = card.find(".title").first()
		if (!title.attr("id")) {
			title.attr("id", titleId)
		}
		title.attr("tabindex", "-1")
		card.attr({ role: "alertdialog", "aria-modal": "true", "aria-labelledby": title.attr("id") })
		const overlay = {
			element,
			returnFocus: null,
			isOpen: () => element.length > 0 && !element.hasClass("modal-no-user"),
			//Sin foco útil (el botón que envió se desactiva durante la petición y lo pierde), vuelve a `fallback`.
			open: (fallback = null) => {
				const active = document.activeElement
				overlay.returnFocus = active && active !== document.body ? active : fallback
				element.removeClass("modal-no-user")
				title.trigger("focus")
			},
			close: (restoreFocus = true) => {
				if (!overlay.isOpen()) {
					return
				}
				element.addClass("modal-no-user")
				const target = overlay.returnFocus
				overlay.returnFocus = null
				if (restoreFocus && target && target.isConnected && $(target).is(":visible")) {
					target.focus()
				}
			},
		}
		element.on("click", ".container-modals", (event) => {
			if (event.target === event.currentTarget) {
				overlay.close()
			}
		})
		return overlay
	}

	const noUser = createOverlay($("#modalNoUser"), "problems-no-user-title")
	noUser.element.find("[close-no-user]").on("click", () => noUser.close())
	$("#modalNoUserButton").on("click", function (e) {
		e.preventDefault()
		noUser.open()
	})

	const notice = createOverlay($("[notifications-modal]"), "problems-notice-title")

	//En captura: Fomantic cierra su ventana con Escape en `document`, y con el aviso encima se quedaba huérfano.
	window.addEventListener("keydown", (event) => {
		if (event.key !== "Escape") {
			return
		}
		const overlay = notice.isOpen() ? notice : (noUser.isOpen() ? noUser : null)
		if (overlay !== null) {
			event.preventDefault()
			event.stopImmediatePropagation()
			overlay.close()
		}
	}, true)

	const closeNotice = (restoreFocus = true) => {
		notice.close(restoreFocus)
		notice.element.attr("modal-type", "")
	}

	const closeButton = () => $('<button type="button" class="btn support gray" close-notice></button>')
		.text(_i18n(LANG_GROUP, "Cerrar"))
		.on("click", () => closeNotice())

	//«Solicitar soporte»: la ventana de soporte de esta página; sin ella, la página de otros problemas.
	const supportButton = () => {
		if (userProblemModal.length > 0) {
			return $('<button type="button" class="btn support"></button>')
				.text(_i18n(LANG_GROUP, "Solicitar soporte"))
				.on("click", () => {
					closeNotice(false)
					openSupport()
				})
		}
		const link = $('<a class="btn support"></a>').text(_i18n(LANG_GROUP, "Solicitar soporte"))
		if (otherProblemsPage !== null) {
			link.attr("href", otherProblemsPage)
		}
		return link
	}

	const loginLink = () => {
		const link = $('<a class="btn support"></a>').text(_i18n(LANG_GROUP, "Iniciar Sesión"))
		const url = routeAttribute("data-login")
		if (url !== null) {
			link.attr("href", url)
		}
		return link
	}

	const retryText = (seconds) => {
		const wait = Math.ceil(Number(seconds))
		if (!Number.isFinite(wait) || wait <= 0) {
			return ""
		}
		return wait <= 60
			? formatStr(_i18n(LANG_GROUP, "Podrá intentarlo de nuevo en %r segundos."), [wait])
			: formatStr(_i18n(LANG_GROUP, "Podrá intentarlo de nuevo en %r minutos."), [Math.ceil(wait / 60)])
	}

	/**
	 * @param {String} type El código de error del servidor, o uno propio de esta pantalla
	 * @param {String} serverMessage
	 * @param {Object} options source (la ventana de pasos de la que viene: «Nuevo Código» actúa sobre ella y no sobre
	 * otra), withSupport, retryAfter (segundos)
	 */
	const openNotice = (type, serverMessage = "", options = {}) => {
		const source = options.source || null
		const actions = $('<div class="actions"></div>')
		let title = ""
		let message = ""

		if (type === "EXPIRED_OR_NOT_EXIST_CODE") {
			title = _i18n(LANG_GROUP, "ERROR CÓDIGO INCORRECTO")
			message = _i18n(LANG_GROUP, "El código ingresado esta errado, por favor vuelva a ingresar el código, solicite uno nuevo o puede crear una solicitud de soporte para informar del error.")
			actions.addClass("code-error").append(supportButton())
			if (source !== null) {
				actions.append(
					$('<button type="button" class="btn support green" other-code></button>')
						.text(_i18n(LANG_GROUP, "Nuevo Código"))
						.on("click", () => requestNewCode(source))
				)
			}
		} else if (type === "NOT_MATCH_PASSWORDS") {
			title = _i18n(LANG_GROUP, "ERROR CONTRASEÑAS DISTINTAS")
			message = _i18n(LANG_GROUP, "Las contraseñas no coinciden: escriba la misma en los dos campos.")
		} else if (type === "SUCCESS_PASSWORD_CHANGE") {
			title = _i18n(LANG_GROUP, "SU CONTRASEÑA HA SIDO CAMBIADA")
			message = _i18n(LANG_GROUP, "Ingrese con su correo y la nueva contraseña")
			actions.addClass("login").append(loginLink())
		} else {
			//Un código que esta ventana no conoce: el mensaje del servidor; «ERROR DESCONOCIDO» solo si no manda ninguno.
			const hasMessage = typeof serverMessage == "string" && serverMessage.trim() !== ""
			title = hasMessage ? _i18n(LANG_GROUP, "NO SE PUDO COMPLETAR") : _i18n(LANG_GROUP, "ERROR DESCONOCIDO")
			message = hasMessage ? serverMessage : _i18n(LANG_GROUP, "Por favor intente nuevamente.")
			if (options.withSupport === true) {
				actions.append(supportButton())
			}
			type = ""
		}

		const wait = retryText(options.retryAfter)
		if (wait !== "") {
			message = `${message} ${wait}`
		}
		actions.append(closeButton())

		notice.element.attr("modal-type", type)
		notice.element.find(".title").text(title)
		notice.element.find(".description p").first().text(message)
		notice.element.find(".alert-modal-options").empty().append(actions)
		if (notice.isOpen()) {
			notice.element.find(".title").trigger("focus")
		} else {
			notice.open(source !== null ? source.submit.get(0) : null)
		}
	}

	//Un rechazo que no llega con 200 (el límite de intentos, 429; un cuerpo inválido, 400) trae su mensaje en el JSON.
	const showFailure = (jqXHR, source) => {
		const body = jqXHR && typeof jqXHR.responseJSON === "object" && jqXHR.responseJSON !== null ? jqXHR.responseJSON : {}
		openNotice(typeof body.error === "string" ? body.error : "", typeof body.message === "string" ? body.message : "", {
			source,
			retryAfter: jqXHR && jqXHR.status === 429 ? body.retryAfter : null,
		})
	}

	//── Envíos ────────────────────────────────────────────────────────────────────────────────────────────────────

	//Con una petición en vuelo la ventana no envía otra (dos Enter seguidos pedían dos códigos y adelantaban el paso dos
	//veces); sin la URL de su atributo, tampoco.
	const canSend = (owner, attribute) => {
		if (owner.busy) {
			return false
		}
		if (routeAttribute(attribute) === null) {
			openNotice("", "", { source: owner.isSteps ? owner : null })
			return false
		}
		return true
	}

	//Cada postRequest va en su sitio con el atributo LITERAL de su URL: así unit-tests:core/js-request-fields cruza lo que
	//manda cada paso con lo que exige su ruta. Aquí, lo común: el cargador se quita en el final de la petición, sea cual sea.
	const send = (owner, request, onDone) => {
		owner.busy = true
		owner.submit.prop("disabled", true)
		showGenericLoader(LOADER_NAME)
		request
			.always(() => {
				owner.busy = false
				owner.submit.prop("disabled", false)
				removeGenericLoader(LOADER_NAME)
			})
			.done((res) => onDone(res && typeof res === "object" ? res : {}))
			.fail((jqXHR) => showFailure(jqXHR, owner.isSteps ? owner : null))
	}

	//── Ventanas de pasos ─────────────────────────────────────────────────────────────────────────────────────────

	/**
	 * @param {$} modal
	 * @param {Object} config finalStep (el paso sin formulario, 0 si no hay), emailOnlyInStepOne, onReset, onBackToStart,
	 * onHasCode, currentEmail, requestCode(win, email), handlers (paso => función)
	 */
	const createStepWindow = (modal, config) => {
		const win = {
			isSteps: true,
			modal,
			form: modal.find("form").first(),
			steps: modal.find(".steps").children(),
			indicator: modal.find("[steps]"),
			back: modal.find("button.back"),
			submit: modal.find("button.next"),
			hasCode: modal.find("button[has-code]"),
			onlyStart: modal.find("[only-start]"),
			finalButtons: $(),
			step: 1,
			busy: false,
			config,
		}

		if (config.finalStep > 0) {
			const login = $('<a final-login></a>').text(_i18n(LANG_GROUP, "Iniciar Sesión"))
			const loginUrl = routeAttribute("data-login")
			if (loginUrl !== null) {
				login.attr("href", loginUrl)
			}
			const close = $('<button type="button" final-close></button>')
				.text(_i18n(LANG_GROUP, "Cerrar"))
				.on("click", () => modal.modal("hide"))
			win.finalButtons = login.add(close).hide()
			modal.find(".buttons-action-area").append(win.finalButtons)
		}

		win.goTo = (step) => {
			const isFinal = step === config.finalStep
			win.step = step
			win.steps.hide()
			$(win.steps[step - 1]).show()
			win.indicator.text(step)
			//En el paso 1 «Atrás» no lleva a ninguna parte: invisible sin mover los demás botones.
			win.back.css("visibility", step === 1 ? "hidden" : "").toggle(!isFinal)
			win.submit.toggle(!isFinal)
			win.finalButtons.toggle(isFinal)
			win.onlyStart.css("opacity", step === 1 ? "1" : "0").prop("disabled", step !== 1)
			//Obligatorio solo lo del paso a la vista: un campo oculto y obligatorio bloquearía el envío sin decir por qué.
			win.form.find("[name='code']").prop("required", step === 2)
			if (config.emailOnlyInStepOne) {
				win.form.find("[name='email']").prop("required", step === 1)
			}
			if (typeof config.onStep === "function") {
				config.onStep(step)
			}
		}

		win.reset = () => {
			win.form.get(0).reset()
			win.modal.find("[user-name]").text("")
			if (config.finalStep > 0) {
				$(win.steps[config.finalStep - 1]).find("h3").text("")
			}
			if (typeof config.onReset === "function") {
				config.onReset()
			}
			win.goTo(1)
		}

		win.back.on("click", (evt) => {
			evt.preventDefault()
			if (win.step <= 1 || win.step === config.finalStep) {
				return
			}
			if (win.step === 2 && typeof config.onBackToStart === "function") {
				config.onBackToStart()
			}
			win.goTo(win.step - 1)
		})

		win.hasCode.on("click", (evt) => {
			evt.preventDefault()
			if (typeof config.onHasCode === "function") {
				config.onHasCode()
			}
			win.goTo(2)
		})

		modal.find("[close-modal]").on("click", (evt) => {
			evt.preventDefault()
			modal.modal("hide")
		})

		win.form.on("submit", (evt) => {
			evt.preventDefault()
			if (win.busy) {
				return
			}
			const handler = config.handlers[win.step]
			if (typeof handler === "function") {
				handler(win)
			}
		})

		modal.modal(modalSettings(() => win.reset()))
		return win
	}

	//Pide otro código desde el aviso: vuelve al paso 1 de ESA ventana con su correo y, si lo hay, lo pide.
	const requestNewCode = (win) => {
		closeNotice(false)
		if (!win || !win.modal.modal("is active")) {
			return
		}
		const email = win.config.currentEmail()
		win.form.find("[name='code']").val("")
		if (typeof win.config.onBackToStart === "function") {
			win.config.onBackToStart()
		}
		win.goTo(1)
		const emailField = win.form.find("[name='email']")
		emailField.val(email)
		if (email === "") {
			emailField.trigger("focus")
			return
		}
		win.config.requestCode(win, email)
	}

	//── Restablecer contraseña ────────────────────────────────────────────────────────────────────────────────────

	//El servidor pide «username» en los tres pasos (cuenta los intentos por persona): es el correo del paso 1, o el de este
	//campo si la persona llegó por «Ya tengo un código»; resolveUser() lo acepta como correo.
	const hasCodeUser = recoveryModalUserAndPass.find("[has-code-user]")
	const passwordEmail = recoveryModalUserAndPass.find("[name='email']")
	//Por «Ya tengo un código» el correo va en el paso 2; si no, el del paso 1 es obligatorio.
	//Desactivado, el campo que no se usa no valida ni viaja: uno viejo bloqueaba el envío o pisaba al otro correo.
	const showHasCodeUser = (show) => {
		hasCodeUser.prop("hidden", !show).find("input").prop({ required: show, disabled: !show })
		if (!show) {
			hasCodeUser.find("input").val("")
		}
		passwordEmail.prop({ required: !show, disabled: show })
	}
	const passwordUsername = () => {
		const field = hasCodeUser.find("input")
		return field.length > 0 && !field.prop("disabled") ? trimmedValue(field) : trimmedValue(passwordEmail)
	}

	const passwordWindow = createStepWindow(recoveryModalUserAndPass, {
		finalStep: 0,
		emailOnlyInStepOne: false,
		onStep: (step) => recoveryModalUserAndPass.find("[name='password'], [name='password2']").prop("required", step === 3),
		onReset: () => showHasCodeUser(false),
		onHasCode: () => {
			showHasCodeUser(true)
			hasCodeUser.find("input").val(trimmedValue(passwordEmail))
		},
		onBackToStart: () => {
			const typed = hasCodeUser.find("input").prop("disabled") ? "" : String(hasCodeUser.find("input").val() ?? "").trim()
			showHasCodeUser(false)
			if (typed !== "" && trimmedValue(passwordEmail) === "") {
				passwordEmail.val(typed)
			}
		},
		currentEmail: passwordUsername,
		requestCode: (win, email) => {
			if (!canSend(win, "data-recovery-code")) {
				return
			}
			const formData = new FormData()
			formData.set("username", email)
			send(win, postRequest(routesElement.attr("data-recovery-code"), formData), (res) => {
				if (res.send_mail || res.success) {
					successMessage(_i18n(LANG_GROUP, "Si el correo está registrado, recibirá un código en él. Si pidió uno hace menos de un minuto, use ese. Puede pedir hasta cinco códigos por hora."), "", null, noticeOptions())
					showHasCodeUser(false)
					win.goTo(2)
				} else {
					openNotice(res.error, res.message, { source: win })
				}
			})
		},
		handlers: {
			1: (win) => {
				const email = trimmedValue(passwordEmail)
				if (!win.form.get(0).reportValidity() || email === "") {
					return
				}
				win.config.requestCode(win, email)
			},
			2: (win) => {
				const username = passwordUsername()
				const code = trimmedValue(win.form.find("[name='code']"))
				if (!win.form.get(0).reportValidity() || username === "" || code === "") {
					return
				}
				if (!canSend(win, "data-verify-password-code")) {
					return
				}
				const formData = new FormData()
				formData.set("username", username)
				formData.set("code", code)
				send(win, postRequest(routesElement.attr("data-verify-password-code"), formData), (res) => {
					if (res.success) {
						if (typeof res.message === "string" && res.message !== "") {
							successMessage(res.message, "", null, noticeOptions())
						}
						win.modal.find("[user-name]").text(username)
						win.goTo(3)
					} else {
						openNotice(res.error, res.message, { source: win })
					}
				})
			},
			3: (win) => {
				if (!canSend(win, "data-create-password-code")) {
					return
				}
				const formData = new FormData()
				formData.set("username", passwordUsername())
				formData.set("code", trimmedValue(win.form.find("[name='code']")))
				formData.set("password", String(win.form.find("[name='password']").val() ?? ""))
				formData.set("repassword", String(win.form.find("[name='password2']").val() ?? ""))
				send(win, postRequest(routesElement.attr("data-create-password-code"), formData), (res) => {
					if (res.success) {
						win.modal.modal("hide")
						openNotice("SUCCESS_PASSWORD_CHANGE")
					} else {
						openNotice(res.error, res.message, { source: win })
					}
				})
			},
		},
	})
	recoveryItemUserAndPass.on("click", () => passwordWindow.modal.modal("show"))

	//── Recuperar usuario y Usuario bloqueado ─────────────────────────────────────────────────────────────────────

	//Las dos piden el código con el correo y lo resuelven con «code» y «type», nada más (contrato de las rutas). Sus
	//peticiones van en cada ventana, no aquí: ver send().
	const createProblemWindow = (modal, requestCode, resolveCode) => {
		const emailField = modal.find("[name='email']")
		return createStepWindow(modal, {
			finalStep: 3,
			emailOnlyInStepOne: true,
			currentEmail: () => trimmedValue(emailField),
			requestCode,
			handlers: {
				1: (win) => {
					const email = trimmedValue(emailField)
					if (!win.form.get(0).reportValidity() || email === "") {
						return
					}
					win.config.requestCode(win, email)
				},
				2: (win) => {
					const code = trimmedValue(win.form.find("[name='code']"))
					if (!win.form.get(0).reportValidity() || code === "") {
						return
					}
					resolveCode(win, code)
				},
			},
		})
	}

	//En una pantalla estrecha el aviso de arriba cae sobre la X de la ventana y se traga su clic (censo de JRU): abajo.
	const noticeOptions = () => (window.matchMedia("(max-width: 767px)").matches ? { position: "bottom center" } : {})

	const codeRequested = (win, sentText) => (res) => {
		if (res.send_mail === true) {
			successMessage(sentText, "", null, noticeOptions())
			win.goTo(2)
		} else {
			openNotice(res.error, res.message, { source: win })
		}
	}

	const showFinalStep = (win, message) => {
		$(win.steps[2]).find("h3").text(typeof message === "string" ? message : "")
		win.goTo(3)
	}

	const userNameWindow = createProblemWindow(
		recoveryModalUserName,
		(win, email) => {
			if (!canSend(win, "data-forget-code")) {
				return
			}
			const formData = new FormData()
			formData.set("type", "TYPE_USER_FORGET")
			formData.set("username", email)
			send(win, postRequest(routesElement.attr("data-forget-code"), formData), codeRequested(win, _i18n(LANG_GROUP, "Si el correo está registrado, recibirá un código en él para ver su usuario. Si pidió uno hace menos de un minuto, use ese.")))
		},
		(win, code) => {
			if (!canSend(win, "data-forget-resolve")) {
				return
			}
			const formData = new FormData()
			formData.set("type", "TYPE_USER_FORGET")
			formData.set("code", code)
			send(win, postRequest(routesElement.attr("data-forget-resolve"), formData), (res) => {
				if (res.success === true) {
					showFinalStep(win, res.message)
				} else {
					openNotice(res.error, res.message, { source: win })
				}
			})
		}
	)
	recoveryItemUserName.on("click", () => userNameWindow.modal.modal("show"))

	const userBlockedWindow = createProblemWindow(
		recoveryModalUserBlocked,
		(win, email) => {
			if (!canSend(win, "data-blocked-code")) {
				return
			}
			const formData = new FormData()
			formData.set("type", "TYPE_USER_BLOCKED")
			formData.set("username", email)
			send(win, postRequest(routesElement.attr("data-blocked-code"), formData), codeRequested(win, _i18n(LANG_GROUP, "Si el correo está registrado y la cuenta está bloqueada, recibirá un código en él. Si pidió uno hace menos de un minuto, use ese.")))
		},
		(win, code) => {
			if (!canSend(win, "data-blocked-resolve")) {
				return
			}
			const formData = new FormData()
			formData.set("type", "TYPE_USER_BLOCKED")
			formData.set("code", code)
			send(win, postRequest(routesElement.attr("data-blocked-resolve"), formData), (res) => {
				//El servidor rechaza con success:false y error NO_ERROR («no está bloqueado», «contacte con el soporte»):
				//decide success, nunca el código de error.
				if (res.success === true) {
					showFinalStep(win, res.message)
				} else {
					openNotice(res.error, res.message, { source: win, withSupport: true })
				}
			})
		}
	)
	recoveryItemUserBlocked.on("click", () => userBlockedWindow.modal.modal("show"))

	//── Solicitud de soporte ──────────────────────────────────────────────────────────────────────────────────────

	const supportForm = userProblemModal.find("form").first()
	const supportAllSteps = userProblemModal.find(".steps").children()
	const support = {
		isSteps: false,
		busy: false,
		submit: supportForm.find("button[type=submit]"),
	}
	supportForm.find("[name='name'], [name='lastname'], [name='email'], [name='message']").prop("required", true)

	const openSupport = () => {
		for (const win of [passwordWindow, userNameWindow, userBlockedWindow]) {
			if (win.modal.modal("is active")) {
				win.modal.modal("hide")
			}
		}
		userProblemModal.modal("show")
	}

	userProblemModal.modal(modalSettings(() => {
		noUser.close(false)
		supportForm.get(0).reset()
		support.submit.show()
		supportAllSteps.hide()
		$(supportAllSteps[0]).show()
	}))

	userProblemItem.on("click", (evt) => {
		evt.preventDefault()
		openSupport()
	})

	supportForm.on("submit", (e) => {
		e.preventDefault()
		if (!canSend(support, "data-other-problems")) {
			return
		}
		const fields = supportForm.find("input[name], textarea[name]").not("[type=hidden]")
		fields.each((index, field) => {
			trimmedValue($(field))
		})
		if (!supportForm.get(0).reportValidity()) {
			return
		}
		const formData = new FormData(supportForm.get(0))
		send(support, postRequest(routesElement.attr("data-other-problems"), formData), (res) => {
			if (res.send_mail) {
				$(supportAllSteps[0]).hide()
				$(supportAllSteps[1]).show()
				support.submit.hide()
			} else if (res.success === true) {
				//Guardado sin enviar: recibido, con el texto del servidor; el paso final promete un correo que no llegará.
				supportForm.get(0).reset()
				userProblemModal.modal("hide")
				successMessage(res.message, "", null, noticeOptions())
			} else {
				openNotice(res.error, res.message)
			}
		})
	})

	userProblemModal.find("[close-modal]").on("click", (evt) => {
		evt.preventDefault()
		userProblemModal.modal("hide")
	})

})
