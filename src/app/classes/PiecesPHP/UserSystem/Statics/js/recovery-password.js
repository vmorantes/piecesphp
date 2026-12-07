

$(document).ready(function (e) {

	//Mientras su petición está en vuelo, el formulario no se vuelve a enviar (dos clics mandaban dos).
	const lockForm = (form, locked) => {
		form.data('sending', locked)
		form.find('.field').toggleClass('disabled', locked)
		form.find('button[type=submit]').prop('disabled', locked)
	}
	//Recorta antes de enviar: lo que se valida es lo que viaja.
	const trimFields = (form) => form.find('input[name]:not([type=password]):not([type=hidden]), textarea[name]').each((index, field) => {
		field.value = field.value.trim()
	})

	let delayHide = 500
	let delayShow = 500

	let queryURL = window.location.search
	let paramsURL = new URLSearchParams(queryURL)

	let container = $('.form-container')

	let systemMail = container.attr('data-system-mail')

	if (typeof systemMail == 'string' && systemMail.trim().length > 0) {
		systemMail = systemMail.trim()
	} else {
		systemMail = 'sample@sample.com'
	}
	//Va dentro del HTML del aviso: escapado, porque el correo del sitio lo escribe un administrador.
	systemMail = systemMail.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c])

	let recoveryContainer = container.find('[recovery]')
	let codeContainer = container.find('[code]')
	let changePasswordContainer = container.find('[change-password]')
	let errorContainer = container.find('[error]')
	let finishContainer = container.find('[finish]')
	let hasCode = container.find('[has-code]')
	let repeat = container.find('[repeat]')
	let messageBox = container.find('[message]')

	let headerMain = $('.container .topbar.one')
	let headerCode = $('.container .topbar.two')
	let headerChangePassword = $('.container .topbar.two-two')
	let headerWrongCode = $('.container .topbar.four')
	let headerFinish = $('.container .topbar.five')

	let lang = pcsphpGlobals.lang == pcsphpGlobals.defaultLang ? '' : pcsphpGlobals.lang + '/'

	let recoveryForm = recoveryContainer.find('form')
	let codeForm = codeContainer.find('form')
	codeForm.find("[name='code']").prop('required', true)
	let changePasswordForm = changePasswordContainer.find('form')

	codeContainer.hide()
	changePasswordContainer.hide()
	errorContainer.hide()
	finishContainer.hide()

	recoveryForm.on('submit', function (e) {

		e.preventDefault()

		if (recoveryForm.data('sending') === true) {
			return false
		}
		trimFields(recoveryForm)
		if (!recoveryForm[0].reportValidity()) {
			return false
		}

		let recovery = postRequest(lang + 'users/recovery-code', new FormData(recoveryForm[0]))

		lockForm(recoveryForm, true)

		recovery.done(function (res) {

			if (res.send_mail === true) {

				recoveryContainer.hide(delayHide)
				codeContainer.show(delayShow)

				headerMain.hide(delayHide)
				headerCode.show(delayShow)

				messageBox.html(
					formatStr(
						_i18n('userProblems', 'Ingrese el código enviado a su correo, el correo puede estar en "No deseado", por favor revise la carpeta de Spam. El remitente del correo es <strong>%r</strong>.'),
						[
							systemMail,
						]
					)
				)

				codeForm.find("[name='username']").val(recoveryForm.find("[name='username']").val())
				recoveryForm[0].reset()

			} else {

				messageBox.html(res.message)

			}

		})

		recovery.fail(function (jqXHR) {

			console.error(jqXHR)
			if (jqXHR.status === 429 && jqXHR.responseJSON && typeof jqXHR.responseJSON.message == 'string') {
				messageBox.text(jqXHR.responseJSON.message)
			} else {
				messageBox.html(_i18n('errors', 'unexpected_error_try_later'))
			}

		})

		recovery.always(function () {

			lockForm(recoveryForm, false)

		})

		return false
	})

	codeForm.on('submit', function (e) {

		e.preventDefault()

		if (codeForm.data('sending') === true) {
			return false
		}
		trimFields(codeForm)
		if (!codeForm[0].reportValidity()) {
			return false
		}

		let recovery = postRequest(lang + 'users/verify-create-password-code', new FormData(codeForm[0]))

		lockForm(codeForm, true)

		recovery.done(function (res) {

			if (res.success === true) {

				headerCode.hide(delayHide)
				codeContainer.hide(delayHide)

				headerChangePassword.show(delayShow)
				changePasswordContainer.show(delayShow)

				messageBox.html(``)
				changePasswordForm.find("[name='code']").val(codeForm.find("[name='code']").val())
				changePasswordForm.find("[name='username']").val(codeForm.find("[name='username']").val())
				codeForm[0].reset()

			} else {

				if (res.error == 'EXPIRED_OR_NOT_EXIST_CODE') {

					headerCode.hide(delayHide)
					codeContainer.hide(delayHide)

					headerWrongCode.show(delayShow)
					errorContainer.show(delayShow)

					messageBox.html(_i18n('userProblems', 'El código ingresado está errado, por favor vuelva a ingresar el código, solicite uno nuevo o cree una solicitud de soporte para informar del error.'))

					recoveryForm[0].reset()

				} else {
					messageBox.html(res.message)
				}

			}

		})

		recovery.fail(function (jqXHR) {

			console.error(jqXHR)
			if (jqXHR.status === 429 && jqXHR.responseJSON && typeof jqXHR.responseJSON.message == 'string') {
				messageBox.text(jqXHR.responseJSON.message)
			} else {
				messageBox.html(_i18n('errors', 'unexpected_error_try_later'))
			}

		})

		recovery.always(function () {

			lockForm(codeForm, false)

		})

		return false
	})

	changePasswordForm.on('submit', function (e) {

		e.preventDefault()

		if (changePasswordForm.data('sending') === true) {
			return false
		}
		trimFields(changePasswordForm)
		if (!changePasswordForm[0].reportValidity()) {
			return false
		}

		let recovery = postRequest(lang + 'users/create-password-code', new FormData(changePasswordForm[0]))

		lockForm(changePasswordForm, true)

		recovery.done(function (res) {

			if (res.success === true) {

				headerChangePassword.hide(delayHide)
				changePasswordContainer.hide(delayHide)

				headerFinish.show(delayShow)
				finishContainer.show(delayShow)

				messageBox.html(`<h1>${_i18n('userProblems', 'Ingrese con su correo y la nueva contraseña')}</h1>`)

				changePasswordForm[0].reset()

			} else {

				if (res.error == 'NOT_MATCH_PASSWORDS') {

					messageBox.html(_i18n('userProblems', 'Las contraseñas no coinciden'))
					changePasswordForm.find("[type='password']").parent().addClass('error')

				} else {

					changePasswordForm.find("[type='password']").parent().removeClass('error')
					messageBox.html(res.message)

				}

			}

		})

		recovery.fail(function (jqXHR) {

			console.error(jqXHR)
			if (jqXHR.status === 429 && jqXHR.responseJSON && typeof jqXHR.responseJSON.message == 'string') {
				messageBox.text(jqXHR.responseJSON.message)
			} else {
				messageBox.html(_i18n('errors', 'unexpected_error_try_later'))
			}

		})

		recovery.always(function () {

			lockForm(changePasswordForm, false)

		})

		return false
	})

	hasCode.on('click', function (e) {
		e.preventDefault()

		headerMain.hide(delayHide)
		recoveryContainer.hide(delayHide)

		headerCode.show(delayShow)
		codeContainer.show(delayShow)

		return false
	})

	repeat.on('click', function (e) {
		e.preventDefault()
		recoveryContainer.show(delayShow)
		headerMain.show(delayShow)

		headerCode.hide(delayHide)
		codeContainer.hide(delayHide)

		headerChangePassword.hide(delayHide)
		changePasswordContainer.hide(delayHide)

		headerWrongCode.hide(delayHide)

		errorContainer.hide(delayHide)
		finishContainer.hide(delayHide)

		messageBox.html('')
		return false
	})

	if (paramsURL.has('code')) {
		let code = paramsURL.get('code').trim()
		if (code.length > 0) {
			codeForm.find("[name='code']").val(code)
			if (paramsURL.has('email')) {
				codeForm.find("[name='username']").val(paramsURL.get('email').trim())
			}
			hasCode.trigger('click')
		}
	}
})
