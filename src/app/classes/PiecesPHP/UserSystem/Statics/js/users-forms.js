$(document).ready(function (e) {

	$('.user-form-component .menu .item').tab({
		context: $('.user-form-component')
	})

	$('.user-form-component #context-sub-tabs .menu .item').tab({
		context: 'parent'
	})

	configProfilePhoto()
	configRevokeUserSessions()
	adoptChangeTypeForm()
	//Después de adoptChangeTypeForm() y antes de genericFormHandler. Uno con la opción elegida deshabilitada (la organización
	//eliminada) se queda nativo: montado leería null y obligaría a cambiarla para guardar.
	configFomanticDropdown('form.users select.ui.dropdown:not(:has(option:checked:disabled))')
	configChangeUserType()

	const formConfiguration = {
		onSetFormData: function (formData) {
			return formData
		},
	}

	//Un selector por modo, no por tipo: user-form.php pinta el mismo formulario para cualquier tipo, también uno del
	//proyecto (user-types.php), y lleva las clases `users <modo>` (ADR 0078).
	const forms = {}
	const usersFormsSelectors = {
		create: 'form.users.create',
		//El cambio de tipo lleva las mismas clases que la edición, pero su manejador pregunta antes: configChangeUserType().
		edit: 'form.users.edit:not([data-change-type])',
		profile: 'form.users.profile',
	}

	for (const formMode in usersFormsSelectors) {
		forms[formMode] = genericFormHandler(usersFormsSelectors[formMode], formConfiguration)
		if (formMode == 'create' || formMode == 'edit') {
			forms[formMode].find(`[name="organization"][hidden]`).closest('.field').hide()
		}
	}

	function configRevokeUserSessions() {
		const selector = 'form[revoke-user-sessions]'
		const form = $(selector)
		if (form.length < 1) {
			return
		}
		//El toast pinta el mensaje como HTML y el mensaje lleva el nombre de usuario: se escapa.
		const asText = (value) => $('<div>').text(typeof value == 'string' ? value : '').html()
		genericFormHandler(selector, {
			confirmation: {
				selector: `${selector} button[type="submit"]`,
				title: asText(form.data('confirmation-title')),
				message: asText(form.data('confirmation-message')),
				confirmClass: 'red',
			},
		})
	}

	//El formulario del tipo destino puede ser uno reescrito por el proyecto, sin los datos del cambio: se los pone el envoltorio.
	function adoptChangeTypeForm() {
		const target = document.querySelector('[data-change-type-target]')
		const form = target !== null ? target.querySelector('form.users') : null
		if (form === null) {
			return
		}
		form.setAttribute('action', target.getAttribute('data-action'))
		form.setAttribute('data-change-type', '')
		form.setAttribute('data-confirmation-title', target.getAttribute('data-confirmation-title'))
		form.setAttribute('data-confirmation-message', target.getAttribute('data-confirmation-message'))
		let type = form.querySelector('input[name="type"]')
		if (type === null) {
			type = document.createElement('input')
			type.type = 'hidden'
			type.name = 'type'
			form.prepend(type)
		}
		type.value = target.getAttribute('data-type')
		//Solo viajan id, type y organization: lo demás queda a la vista sin editarse, y las contraseñas, ocultas.
		const kept = ['id', 'type', 'organization']
		form.querySelectorAll('input, select, textarea').forEach((control) => {
			const field = control.closest('.field')
			//Lo que comparte .field con un control que viaja (el buscador de la organización) tampoco se toca.
			const travels = (name) => control.name === name || (field !== null && field.querySelector(`[name="${name}"]`) !== null)
			if (kept.some(travels) || ['submit', 'button', 'reset'].includes(control.type)) {
				return
			}
			control.disabled = true
			control.required = false
			if (field !== null) {
				field.classList.add('disabled')
				field.classList.remove('required')
				if (control.type == 'password') {
					field.hidden = true
				}
			}
		})
	}

	function configChangeUserType() {
		const selector = 'form.users[data-change-type]'
		const form = $(selector)
		if (form.length < 1) {
			return
		}
		const asText = (value) => $('<div>').text(typeof value == 'string' ? value : '').html()
		const handler = genericFormHandler(selector, {
			confirmation: {
				selector: `${selector} button[type="submit"]`,
				title: asText(form.data('confirmation-title')),
				message: asText(form.data('confirmation-message')),
				confirmClass: 'red',
			},
		})
		handler.find(`[name="organization"][hidden]`).closest('.field').hide()
	}

	function configProfilePhoto() {

		const section = document.querySelector('[data-user-avatar]')
		if (section === null) {
			return
		}

		new ContentImageEditor().onApply('user-avatar-card', function (file) {

			const formData = new FormData()
			formData.set('user_id', section.getAttribute('data-user-avatar'))
			formData.set('image', file)

			showGenericLoader('CARGA_FOTO_PERFIL')

			postRequest(section.getAttribute('data-user-avatar-url'), formData).done(function (res) {
				if (res.success) {
					//El aviso antes que la recarga: recargar al momento lo borraba sin que se viera.
					successMessage(_i18n('titles', 'success'), res.message, () => window.location.reload())
				} else {
					errorMessage(_i18n('titles', 'error'), res.message)
				}
			}).fail(function (res) {
				console.error(res)
			}).always(function () {
				removeGenericLoader('CARGA_FOTO_PERFIL')
			})

		})

	}

})
