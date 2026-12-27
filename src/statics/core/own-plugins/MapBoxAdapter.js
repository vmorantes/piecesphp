/**
 * @function MapBoxAdapter
 */
function MapBoxAdapter(mapStyle = MapBoxAdapter.styles.MapboxStreets) {

	const langGroup = 'MapBoxAdapter'

	MapBoxAdapter.registerDynamicMessages(langGroup)

	/**
	 * @typedef {Object} ResponseConfigurate
	 * @property {mapboxgl.Map} map 
	 * @property {mapboxgl.Marker} marker 
	 * @property {MapboxGeocoder} geocoder 
	 * @property {mapboxgl.GeolocateControl} geolocator 
	 * @property {mapboxgl.FullscreenControl} fullscreen 
	 * @property {mapboxgl.ScaleControl} scale 
	 * @property {mapboxgl.NavigationControl} nav
	 * @property {String|null} mapID
	 */
	/**
	 * @typedef {Object} ConfigurationObject
	 * @property {Number} [defaultLongitude] 
	 * @property {Number} [defaultLatitude] 
	 * @property {String} [idMapContainer=map] 
	 * @property {Boolean} [ignoreDefaultCss=false] 
	 * @property {boolean} [draggableMarker=true] 
	 * @property {boolean} [fillEmptyCoordinates=true] Con false, un formulario sin coordenadas las deja vacías hasta que la persona ponga una ubicación
	 */
	/**
	 * @typedef {Object} ConfigurationFormObject
	 * @property {HTMLElement|$} longitudeInput 
	 * @property {HTMLElement|$} latitudeInput 
	 * @property {HTMLElement|$} altitudeInput 
	 * @property {HTMLElement|$} accuracyInput 
	 * @property {HTMLElement|$} selectCountry 
	 * @property {HTMLElement|$} selectState
	 * @property {HTMLElement|$} selectCity 
	 * @property {HTMLElement|$} triggerDrawView 
	 * @property {HTMLElement|$} triggerSatelitalView 
	 * @property {HTMLElement|$} triggerCenterView 
	 */
	/**
	 * @typedef {Object} ConfigurationMapBox
	 * @property {boolean} [withMarker=true] 
	 * @property {boolean} [withGeolocator=true] 
	 * @property {boolean} [withNav=true] 
	 * @property {boolean} [withScale=true] 
	 * @property {boolean} [withFullscreen=true] 
	 * @property {Number} [zoom=7] 
	 * @property {boolean} [doubleClickZoom=false] 
	 */
	let ignore

	/**
	 * @property {string} key
	 */
	let instanceKey = ''

	/**
	 * @property {string} style
	 */
	let instanceStyle = typeof mapStyle == 'string' && mapStyle.trim().length > 0 ? mapStyle.trim() : MapBoxAdapter.styles.MapboxStreets

	/**
	 * @type {MapBoxAdapter} instance
	 */
	let instance = this

	/**
	 * @type {Object} events
	 */
	let events = {}

	/**
	 * @type {HTMLElement} eventer
	 */
	let eventer = document.createElement('div')

	/**
	 * @type {Number} placements Sube cada vez que se pone la posición o se elige otro lugar: la respuesta de una elección anterior ya no vale
	 */
	let placements = 0

	/**
	 * @type {Number} choices Lo mismo para lo que se teclea en el buscador, sin las lecturas de «mi ubicación», que llegan solas
	 */
	let choices = 0

	/**
	 * Si hay texto propio para el idioma de la página: el español es la clave; en los demás, solo si está traducida
	 * @param {String} message
	 * @returns {Boolean}
	 */
	const hasTranslation = function (message) {
		const messages = pcsphpGlobals.messages[pcsphpGlobals.lang]
		return pcsphpGlobals.lang === 'es' || Boolean(messages && messages[langGroup] && messages[langGroup][message])
	}

	/**
	 * Vacía y cierra la lista de sugerencias del buscador
	 * @param {MapboxGeocoder} geocoder
	 * @returns {void}
	 */
	const clearSuggestions = function (geocoder) {
		const typeahead = geocoder._typeahead
		if (typeahead && typeof typeahead.clear == 'function') {
			typeahead.clear()
		}
		if (typeahead && typeahead.list && typeof typeahead.list.hide == 'function') {
			typeahead.list.hide()
		}
	}

	MapBoxAdapter.instances.push(instance)

	/**
	 * @type {ResponseConfigurate}
	 */
	this.currentMapElements = null

	/**
	 * @type {Function} Si devuelve true no hace búsqueda automática con el geocoder
	 */
	this.ignoreSearch = () => false

	/** 
	 * @param {String} eventName 
	 * @param {Function} callback 
	 * @returns {MapBoxAdapter}
	 */
	this.on = function (eventName, callback) {

		eventName = typeof eventName == 'string' && eventName.trim().length > 0 ? eventName.trim() : null
		callback = typeof callback == 'function' ? callback : null

		if (eventName !== null && callback !== null) {

			if (typeof events[eventName] == 'undefined') {
				events[eventName] = {}
			}

			const codeCallback = generateUniqueID()
			events[eventName][codeCallback] = function () {
				if (eventName === MapBoxAdapter.events.ChangeMarkerPosition) {
					callback(instance.currentMapElements.marker)
				} else {
					callback()
				}
			}

			eventer.addEventListener(`MapBoxAdapterCustomEvent-${eventName}`, events[eventName][codeCallback])
		}

		return this

	}

	/** 
	 * @param {String} eventName
	 * @returns {MapBoxAdapter}
	 */
	this.off = function (eventName) {

		eventName = typeof eventName == 'string' && eventName.trim().length > 0 ? eventName.trim() : null

		if (eventName !== null) {

			if (typeof events[eventName] == 'object') {

				for (const codeCallback in events[eventName]) {
					const callback = events[eventName][codeCallback]
					eventer.removeEventListener(`MapBoxAdapterCustomEvent-${eventName}`, callback)
				}

			}

		}

		return this

	}

	/** 
	 * @param {String} eventName 
	 * @returns {MapBoxAdapter}
	 */
	this.dispatch = function (eventName) {

		eventName = typeof eventName == 'string' && eventName.trim().length > 0 ? eventName.trim() : null

		if (eventName !== null) {
			eventer.dispatchEvent(new Event(`MapBoxAdapterCustomEvent-${eventName}`))
		}

		return this

	}

	/**
	 * @method setKey
	 * @description Configura la llave de la API MapBox
	 * @param {string} key
	 * @returns {MapBoxAdapter}
	 */
	this.setKey = function (key) {
		instanceKey = key
		return instance
	}

	/**
	 * @method getElevation
	 * @description Configura la llave de la API MapBox
	 * @param {Number} lng
	 * @param {Number} lat
	 * @returns {Promise}
	 */
	this.getElevation = function (lng, lat) {

		return new Promise(function (resolve) {

			const loaderName = generateUniqueID('getElevation')
			showGenericLoader(loaderName)

			const apiTileURL = `https://api.mapbox.com/v4/mapbox.mapbox-terrain-v2/tilequery/${lng},${lat}.json?layers=contour&limit=50&access_token=${instanceKey}`

			const query = fetch(apiTileURL, {
				method: 'GET',
			})

			query.then(res => res.json()).then(function (data) {
				const allFeatures = data.features
				const elevations = allFeatures.map((feature) => feature.properties.ele)
				let highestElevation = Math.max(...elevations)
				highestElevation = isFinite(highestElevation) && !isNaN(highestElevation) ? highestElevation : 0
				resolve(highestElevation.toFixed(3))
			}).finally(() => removeGenericLoader(loaderName))

		})

	}

	/**
	 * @method isFullscreen
	 * @returns {Bool}
	 */
	this.isFullscreen = function () {
		let isFullScreen = false
		if (typeof this.currentMapElements == 'object') {
			if (this.currentMapElements.map instanceof mapboxgl.Map) {
				if (this.currentMapElements.fullscreen instanceof mapboxgl.FullscreenControl) {
					isFullScreen = document.fullscreenElement === this.currentMapElements.map.getContainer()
				}
			}
		}
		return isFullScreen
	}

	/**
	 * @method stopFollowing
	 * @description Apaga «mi ubicación»: la posición la pone ya la persona, y el control la volvería a mover en cada lectura
	 * @returns {MapBoxAdapter}
	 */
	this.stopFollowing = function () {
		if (instance.currentMapElements === null) {
			return instance
		}
		const { map, geolocator } = instance.currentMapElements
		const isFollowing = () => geolocator._geolocateButton && geolocator._geolocateButton.getAttribute('aria-pressed') === 'true'
		if (isFollowing()) {
			//En segundo plano, la primera pulsación vuelve a centrar y la segunda apaga: el mapa se queda donde estaba.
			const camera = { center: map.getCenter(), zoom: map.getZoom() }
			geolocator.trigger()
			if (isFollowing()) {
				geolocator.trigger()
			}
			map.jumpTo(camera)
		}
		return instance
	}

	/**
	 * @method configurate
	 * @description Configura los parámetros iniciales de MapBox
	 * @param {ConfigurationObject} configurations
	 * @param {ConfigurationMapBox} inputOptionsMapbox
	 * @returns {Promise<ResponseConfigurate>}
	 */
	this.configurate = function (configurations = {}, inputOptionsMapbox = {}) {

		return new Promise(function (resolve, reject) {

			/**
			 * @type {mapboxgl.MapboxOptions}
			 */
			let mapboxOptions = {
				withMarker: true,
				withGeolocator: true,
				withNav: true,
				withScale: true,
				withGeocoder: true,
				withFullscreen: true,
				zoom: 7,
				doubleClickZoom: false,
				style: instanceStyle,
			}

			let defaultLongitude = typeof configurations.defaultLongitude != 'undefined' ? configurations.defaultLongitude : null
			let defaultLatitude = typeof configurations.defaultLatitude != 'undefined' ? configurations.defaultLatitude : null
			let draggableMarker = typeof configurations.draggableMarker != 'undefined' ? configurations.draggableMarker : true
			let idContainer = typeof configurations.idMapContainer != 'undefined' ? configurations.idMapContainer : 'map'

			let container = $('#' + idContainer)
			let mapID = container.data('map-id')
			mapID = typeof mapID != 'undefined' && mapID !== null ? mapID.toString() : null
			mapID = mapID !== null && mapID.length > 0 ? mapID : null
			mapID = mapID !== null ? mapID : generateUniqueID()

			//Configurar opciones entrantex
			for (let property in inputOptionsMapbox) {
				mapboxOptions[property] = inputOptionsMapbox[property]
			}

			//Opciones fijas
			mapboxOptions.container = idContainer

			//Los textos de los controles, en el idioma de la página si los tenemos; si no, los de mapbox-gl.
			const controlTexts = {
				'AttributionControl.ToggleAttribution': 'Mostrar u ocultar los créditos',
				'FullscreenControl.Enter': 'Pantalla completa',
				'FullscreenControl.Exit': 'Salir de pantalla completa',
				'GeolocateControl.FindMyLocation': 'Buscar mi ubicación',
				'GeolocateControl.LocationNotAvailable': 'Ubicación no disponible',
				'LogoControl.Title': 'Página de Mapbox',
				'Map.Title': 'Mapa',
				'NavigationControl.ResetBearing': 'Orientar al norte',
				'NavigationControl.ZoomIn': 'Acercar',
				'NavigationControl.ZoomOut': 'Alejar',
				'ScrollZoomBlocker.CtrlMessage': 'Usa Ctrl y la rueda para acercar o alejar el mapa',
				'ScrollZoomBlocker.CmdMessage': 'Usa ⌘ y la rueda para acercar o alejar el mapa',
				'TouchPanBlocker.Message': 'Usa dos dedos para mover el mapa',
			}
			const ownTexts = {}
			for (const key in controlTexts) {
				if (hasTranslation(controlTexts[key])) {
					ownTexts[key] = _i18n(langGroup, controlTexts[key])
				}
			}
			mapboxOptions.locale = Object.assign(ownTexts, mapboxOptions.locale)

			const ignoreDefaultCss = configurations.ignoreDefaultCss === true
			//Sin llave no hay mapa: el contenedor no se agranda y el aviso ocupa lo suyo.
			const hasKey = typeof instanceKey == 'string' && instanceKey.trim().length > 0
			//`visible`: dentro de un `ui form`, Fomantic oculta el mensaje que no lo lleva.
			const showWarning = (text) => container.empty().append($('<div class="ui warning visible message"></div>').text(text))
			const parentStyle = container.parent().attr('style')
			const containerStyle = container.attr('style')
			if (!ignoreDefaultCss && hasKey) {
				container.parent().css({
					position: 'relative',
					height: '500px',
					width: '100%'

				})
				container.css({
					position: 'absolute',
					top: '0',
					bottom: '0',
					width: '100%'
				})
			}

			if (container.length > 0) {
				//Sin llave, mapbox-gl lanza en su constructor y corta todo lo de después: se avisa en el sitio del mapa y no
				//se crea. La promesa queda pendiente, como cuando no hay contenedor.
				if (!hasKey) {
					showWarning(_i18n(langGroup, 'Falta la llave de MapBox: configúrela en Configuración › Sistema › Llaves de Mapas.'))
					return
				}
				mapboxgl.accessToken = instanceKey

				//Sin posición propia, el centro por omisión de Configuración › Sistema; si tampoco llega, el de reserva.
				const configuredCenter = typeof pcsphpGlobals == 'object' && pcsphpGlobals.mapDefaultCenter ? pcsphpGlobals.mapDefaultCenter : null
				let longitude = defaultLongitude === null ? (configuredCenter !== null ? configuredCenter.longitude : -74.8199524) : defaultLongitude
				let latitude = defaultLatitude === null ? (configuredCenter !== null ? configuredCenter.latitude : 4.6854957) : defaultLatitude

				let mapboxInstance = null
				try {
					mapboxInstance = new mapboxgl.Map(mapboxOptions)
				} catch (error) {
					if (mapboxgl.supported()) {
						throw error
					}
					//Sin WebGL, como sin llave: el aviso, con el sitio del mapa como estaba, y la promesa pendiente.
					container.removeClass('mapboxgl-map').attr('style', containerStyle || '')
					container.parent().attr('style', parentStyle || '')
					showWarning(_i18n(langGroup, 'Este navegador no puede mostrar el mapa: la ubicación no se puede cambiar aquí.'))
					return
				}

				let marker = new mapboxgl.Marker({
					draggable: draggableMarker
				})

				let scale = new mapboxgl.ScaleControl({
					maxWidth: 80,
					unit: 'metric'
				})

				let nav = new mapboxgl.NavigationControl({
					showCompass: false,
				})

				let geolocator = new mapboxgl.GeolocateControl({
					positionOptions: {
						enableHighAccuracy: true
					},
					trackUserLocation: true
				})

				let fullscreen = new mapboxgl.FullscreenControl()

				let geocoderOptions = {
					accessToken: mapboxgl.accessToken,
					autocomplete: true,
					localGeocoder: (query) => {
						// match anything which looks like a decimal degrees coordinate pair
						var matches = query.match(/^[ ]*(?:Lat: )?(-?\d+\.?\d*)[, ]+(?:Lng: )?(-?\d+\.?\d*)[ ]*$/i)
						if (!matches) {
							return null
						}

						function coordinateFeature(lng, lat) {
							return {
								center: [lng, lat],
								geometry: {
									type: "Point",
									coordinates: [lng, lat]
								},
								place_name: 'Lat: ' + lat + ', Lng: ' + lng, // eslint-disable-line camelcase
								place_type: ['coordinate'], // eslint-disable-line camelcase
								properties: {},
								type: 'Feature'
							}
						}

						var coord1 = Number(matches[1])
						var coord2 = Number(matches[2])
						var geocodes = []

						if (coord1 < -90 || coord1 > 90) {
							// must be lng, lat
							geocodes.push(coordinateFeature(coord1, coord2))
						}

						if (coord2 < -90 || coord2 > 90) {
							// must be lat, lng
							geocodes.push(coordinateFeature(coord2, coord1))
						}

						if (geocodes.length === 0) {
							// else could be either lng, lat or lat, lng
							geocodes.push(coordinateFeature(coord1, coord2))
							geocodes.push(coordinateFeature(coord2, coord1))
						}

						return geocodes
					},
					zoom: mapboxOptions.zoom,
					placeholder: _i18n(langGroup, 'Buscar un sitio')
				}

				let geocoder = new MapboxGeocoder(geocoderOptions)

				if (mapboxOptions.withNav) {
					mapboxInstance.addControl(nav, 'top-left')
				}
				if (mapboxOptions.withScale) {
					mapboxInstance.addControl(scale)
				}
				if (mapboxOptions.withGeocoder) {
					mapboxInstance.addControl(geocoder)
					//El geocodificador 2.3.0 lee entity.features sin mirar si la petición falló (red, clave, cuota): geocoder.query()
					//lanzaba un TypeError al elegir País o Ciudad. Va después de addControl, que es donde lo enlaza.
					const onQueryResult = geocoder._onQueryResult
					geocoder._onQueryResult = function (response) {
						if (response && response.entity && Array.isArray(response.entity.features)) {
							onQueryResult(response)
						}
					}
					if (geocoder._clearEl && hasTranslation('Borrar la búsqueda')) {
						geocoder._clearEl.setAttribute('aria-label', _i18n(langGroup, 'Borrar la búsqueda'))
					}
					//Una búsqueda vale para lo que se estaba escribiendo: si después se puso la posición, su lista no se abre.
					let typedAt = 0
					let isSearching = false
					const geocode = geocoder._geocode
					geocoder._geocode = function (text) {
						const askedAt = typedAt
						const response = geocode.call(geocoder, text)
						const discardOld = () => {
							if (askedAt !== choices) {
								clearSuggestions(geocoder)
							} else if (document.activeElement !== geocoder._inputEl && geocoder._typeahead && geocoder._typeahead.list) {
								//Ya se salió del buscador: la lista espera cerrada a que se vuelva a él, sin tapar el mapa.
								geocoder._typeahead.list.hide()
							}
						}
						response.then(discardOld, discardOld)
						return response
					}
					//Sin este corte, al salir del buscador el «change» del navegador repite el último resultado y pisa la posición puesta después.
					if (geocoder.container) {
						geocoder.container.addEventListener('change', (e) => {
							if (e.isTrusted) {
								e.stopPropagation()
								//Ese «change» también enseñaba la × de un texto sin elegir.
								if (geocoder._inputEl && geocoder._clearEl && geocoder._inputEl.value) {
									geocoder._clearEl.style.display = 'block'
								}
							}
						}, true)
						geocoder.container.addEventListener('input', () => {
							typedAt = choices
							isSearching = true
						}, true)
						geocoder.container.addEventListener('focus', () => {
							isSearching = false
						}, true)
						//Tab elige si hay sugerencias a la vista y se está buscando; si no, sale del buscador, que lo retiene siempre.
						geocoder.container.addEventListener('keydown', (e) => {
							if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
								isSearching = true
							}
							const list = geocoder._typeahead ? geocoder._typeahead.list : null
							const hasSuggestions = list && list.items && list.items.length > 0 && list.element && list.element.style.display !== 'none'
							if (e.key === 'Tab' && !(hasSuggestions && isSearching)) {
								e.stopPropagation()
							}
						}, true)
					}
					//Con sugerencias o con el foco en el buscador, Tab o Enter volverían a elegir el sitio encima de lo puesto a mano.
					const leaveSearch = () => {
						placements++
						choices++
						clearSuggestions(geocoder)
						if (geocoder._inputEl && document.activeElement === geocoder._inputEl) {
							geocoder._inputEl.blur()
						}
					}
					marker.on('dragstart', leaveSearch)
					mapboxInstance.on('dblclick', leaveSearch)
				}
				if (mapboxOptions.withGeolocator) {
					mapboxInstance.addControl(geolocator)
				}
				if (mapboxOptions.withFullscreen) {
					mapboxInstance.addControl(fullscreen)
				}
				//Un botón sin type (la × del buscador) sería el envío por omisión del formulario que contiene el mapa.
				container.find('button:not([type])').attr('type', 'button')

				mapboxInstance.setCenter([longitude, latitude])

				if (mapboxOptions.withMarker) {
					marker.setLngLat([longitude, latitude]).addTo(mapboxInstance)
					instance.dispatch(MapBoxAdapter.events.ChangeMarkerPosition)
				}

				mapboxInstance.on('load', (e) => {
					if (defaultLatitude == null && defaultLongitude == null) {

						if (mapboxOptions.withGeolocator && configurations.fillEmptyCoordinates !== false) {
							geolocator.trigger()
						}

					}
				})

				if (mapboxOptions.withGeolocator) {
					geolocator.on('geolocate', (pos) => {
						placements++
						let coordinates = pos.coords
						let lat = coordinates.latitude
						let lng = coordinates.longitude
						marker.setLngLat([lng, lat])
						instance.dispatch(MapBoxAdapter.events.ChangeMarkerPosition)
					})
					marker.on('dragstart', () => instance.stopFollowing())
				}

				let returnObject = {}

				returnObject.map = mapboxInstance
				returnObject.marker = marker
				returnObject.geocoder = geocoder
				returnObject.geolocator = geolocator
				returnObject.fullscreen = fullscreen
				returnObject.scale = scale
				returnObject.nav = nav
				returnObject.mapID = mapID

				resolve(returnObject)

				instance.currentMapElements = returnObject
				window.dispatchEvent(new Event(MapBoxAdapter.events.ConfigurationReady))
			}

		})
	}

	/**
	 * @method configurateWhitForm
	 * @description Configura los parámetros iniciales de MapBox y asocia con entradas de un formulario
	 * que controla cambios dinámicos en el mapa
	 * @param {ConfigurationFormObject} controls
	 * @param {ConfigurationObject} defaultValues
	 * @param {ConfigurationMapBox} configMapBox
	 * @returns {Promise<ResponseConfigurate>}
	 */
	this.configurateWhitForm = function (controls = {}, defaultValues = {}, configMapBox = {}) {

		let longitudeInput = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let latitudeInput = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let altitudeInput = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let accuracyInput = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let triggerDrawView = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let triggerSatelitalView = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let triggerCenterView = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let selectCountry = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let selectState = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')
		let selectCity = $('.ELEMENT_NOT_EXISTS#ELEMENT_NOT_EXISTS')

		if (controls.longitudeInput instanceof HTMLElement || controls.longitudeInput instanceof $) {
			longitudeInput = controls.longitudeInput
		}
		if (controls.latitudeInput instanceof HTMLElement || controls.latitudeInput instanceof $) {
			latitudeInput = controls.latitudeInput
		}
		if (controls.altitudeInput instanceof HTMLElement || controls.altitudeInput instanceof $) {
			altitudeInput = controls.altitudeInput
		}
		if (controls.accuracyInput instanceof HTMLElement || controls.accuracyInput instanceof $) {
			accuracyInput = controls.accuracyInput
		}
		if (controls.triggerDrawView instanceof HTMLElement || controls.triggerDrawView instanceof $) {
			triggerDrawView = controls.triggerDrawView
		}
		if (controls.triggerSatelitalView instanceof HTMLElement || controls.triggerSatelitalView instanceof $) {
			triggerSatelitalView = controls.triggerSatelitalView
		}
		if (controls.triggerCenterView instanceof HTMLElement || controls.triggerCenterView instanceof $) {
			triggerCenterView = controls.triggerCenterView
		}
		if (controls.selectCountry instanceof HTMLElement || controls.selectCountry instanceof $) {
			selectCountry = controls.selectCountry
		}
		if (controls.selectState instanceof HTMLElement || controls.selectState instanceof $) {
			selectState = controls.selectState
		}
		if (controls.selectCity instanceof HTMLElement || controls.selectCity instanceof $) {
			selectCity = controls.selectCity
		}

		let longitudeSetted = ''
		let latitudeSetted = ''

		let hasInputsControl = longitudeInput.length > 0 && latitudeInput.length > 0

		//Sin llave no hay mapa que ponga la ubicación: los dos campos ocultos pasan a teclearse y los botones del mapa sobran.
		if (hasInputsControl && (typeof instanceKey != 'string' || instanceKey.trim().length === 0)) {
			$(latitudeInput).attr({ type: 'number', step: 'any', min: -90, max: 90, placeholder: _i18n(langGroup, 'Latitud'), 'aria-label': _i18n(langGroup, 'Latitud') })
			$(longitudeInput).attr({ type: 'number', step: 'any', min: -180, max: 180, placeholder: _i18n(langGroup, 'Longitud'), 'aria-label': _i18n(langGroup, 'Longitud') })
			//Con un valor dentro, el placeholder desaparece y no se sabe cuál es cuál: cada uno lleva su etiqueta.
			for (const [input, text] of [[$(latitudeInput), _i18n(langGroup, 'Latitud')], [$(longitudeInput), _i18n(langGroup, 'Longitud')]]) {
				if (!input.attr('id')) {
					input.attr('id', generateUniqueID())
				}
				input.before($('<label></label>').attr('for', input.attr('id')).text(text))
			}
			//La segunda etiqueta, separada del campo de arriba: sin margen quedaba pegada a él (a 390, en Mi perfil). En
			//bloque, porque una etiqueta suelta es inline y no toma el margen.
			$(longitudeInput).prev('label').css({ display: 'block', 'margin-top': '1em' })
			$(triggerDrawView).hide()
			$(triggerSatelitalView).hide()
			$(triggerCenterView).hide()
			//Su contenedor, solo si no lleva más que esos botones y notas (<small>): la nota de mover el cursor sobra sin mapa.
			const buttonsHolder = $(triggerCenterView).parent()
			const onlyButtons = buttonsHolder.children().toArray().every((child) => child.tagName === 'SMALL' || [triggerDrawView, triggerSatelitalView, triggerCenterView].some((trigger) => $(trigger).is(child)))
			if (buttonsHolder.length > 0 && onlyButtons) {
				buttonsHolder.hide()
			}
		}

		let hasAltitudeInput = altitudeInput.length > 0
		let hasAccuracyInput = accuracyInput.length > 0

		let hasData = false
		let keepFailData = false
		const fillEmptyCoordinates = defaultValues.fillEmptyCoordinates !== false

		if (hasInputsControl) {

			hasData = longitudeInput.val().length > 0 && latitudeInput.val().length > 0

			if (hasData) {
				let lng = longitudeInput.val()
				let lat = latitudeInput.val()
				if (lat > 90 || lat < -90) {
					errorMessage(_i18n(langGroup, 'Información'), _i18n(langGroup, `La latitud debe ser un valor comprendido desde -90 hasta 90`), {
						timeout: 6000,
					})
					hasData = false
					keepFailData = true
				}
				if (lng > 180 || lng < -180) {
					errorMessage(_i18n(langGroup, 'Información'), _i18n(langGroup, `La longitud debe ser un valor comprendido desde -180 hasta 180`), {
						timeout: 6000,
					})
					hasData = false
					keepFailData = true
				}
				longitudeSetted = lng
				latitudeSetted = lat
			}

		}

		let config = null

		if (hasData) {

			defaultValues.defaultLongitude = longitudeSetted
			defaultValues.defaultLatitude = latitudeSetted
			config = instance.configurate(defaultValues, configMapBox)

		} else {

			config = instance.configurate(defaultValues, configMapBox)

		}

		let drawView = 'mapbox://styles/mapbox/streets-v10'
		let satelitalView = 'mapbox://styles/mapbox/satellite-v9'

		return new Promise(function (resolve) {

			config.then((res) => {

				let mapboxInstance = res.map
				let marker = res.marker
				let geocoder = res.geocoder
				let geolocator = res.geolocator
				let mapID = res.mapID

				if (triggerDrawView.length > 0 && triggerSatelitalView.length > 0) {

					triggerDrawView.off('click')
					triggerDrawView.on('click', (e) => {
						e.preventDefault()
						mapboxInstance.setStyle(drawView)
					})

					triggerSatelitalView.off('click')
					triggerSatelitalView.on('click', (e) => {
						e.preventDefault()
						mapboxInstance.setStyle(satelitalView)
					})

				}

				if (hasInputsControl) {

					let coords = marker.getLngLat()
					let lng = coords.lng
					let lat = coords.lat

					//El marcador nace en el centro por omisión: eso no es una ubicación que haya puesto la persona.
					if (!keepFailData && (hasData || fillEmptyCoordinates)) {
						longitudeInput.val(lng)
						latitudeInput.val(lat)
					} else if (!keepFailData) {
						//Una sola coordenada no es una ubicación: no se envía a medias.
						longitudeInput.val('')
						latitudeInput.val('')
					}

					longitudeInput.off('change')
					longitudeInput.on('change', function (e) {
						let lng = $(this).val()
						let lat = latitudeInput.val()
						placements++
						choices++
						instance.stopFollowing()
						mapboxInstance.setCenter([lng, lat])
						marker.setLngLat([lng, lat])
						instance.dispatch(MapBoxAdapter.events.ChangeMarkerPosition)
						instance.getElevation(lng, lat).then(function (altitude) {
							altitudeInput.val(altitude)
						})
					})

					latitudeInput.off('change')
					latitudeInput.on('change', function (e) {
						let lng = longitudeInput.val()
						let lat = $(this).val()
						placements++
						choices++
						instance.stopFollowing()
						mapboxInstance.setCenter([lng, lat])
						marker.setLngLat([lng, lat])
						instance.dispatch(MapBoxAdapter.events.ChangeMarkerPosition)
						instance.getElevation(lng, lat).then(function (altitude) {
							altitudeInput.val(altitude)
						})
					})

				}

				if (hasAltitudeInput && (hasData || fillEmptyCoordinates)) {
					let coords = marker.getLngLat()
					instance.getElevation(coords.lng, coords.lat).then(function (altitude) {
						altitudeInput.val(altitude)
					})
				}

				geolocator.on('geolocate', (pos) => {

					let coordinates = pos.coords
					let lat = coordinates.latitude
					let lng = coordinates.longitude
					let accuracy = coordinates.accuracy.toFixed(3)

					if (hasAccuracyInput) {
						accuracyInput.val(accuracy)
					}

					if (hasInputsControl) {
						longitudeInput.val(lng)
						latitudeInput.val(lat)
					}

					instance.getElevation(lng, lat).then(function (altitude) {
						altitudeInput.val(altitude)
					})

				})

				triggerCenterView.off('click')
				triggerCenterView.on('click', function (e) {

					e.preventDefault()
					let coords = marker.getLngLat()

					let lng = coords.lng
					let lat = coords.lat
					mapboxInstance.setCenter([lng, lat])

				})

				let selectForSearch = selectCity.length > 0 ? selectCity : (
					selectState.length > 0 ? selectState : (
						selectCountry.length > 0 ? selectCountry : $(generateUniqueID('NONE'))
					)
				)

				if (selectForSearch.length > 0) {

					let searchTimer = null

					const placeAt = function ([lng, lat]) {
						placements++
						instance.stopFollowing()
						mapboxInstance.flyTo({
							center: [
								lng,
								lat
							]
						})

						marker.setLngLat([lng, lat])
						instance.dispatch(MapBoxAdapter.events.ChangeMarkerPosition)

						if (hasInputsControl) {
							longitudeInput.val(lng)
							latitudeInput.val(lat)
						}
					}

					/**
					 * Busca lo elegido en País, Departamento o Ciudad y pone ahí la posición. Va aparte del buscador: no abre su lista
					 * ni le deja puesto el tipo de sitio.
					 * @param {String[]} names De lo más concreto a lo más general
					 * @param {String} type place, region o country
					 * @param {Number} askedAt La cuenta de `placements` al elegir; el segundo intento conserva la del primero
					 * @param {Boolean} isApproximate
					 * @returns {void}
					 */
					const searchSelected = function (names, type, askedAt, isApproximate = false) {
						const query = names.join(', ')
						const showLoading = (display) => {
							if (geocoder._loadingEl) {
								geocoder._loadingEl.style.display = display
							}
						}
						showLoading('block')
						geocoder.mapboxClient.geocodeForward(query, Object.assign({}, geocoder.options, { types: type })).then((response) => {
							showLoading('none')
							const features = response && response.entity && Array.isArray(response.entity.features) ? response.entity.features : []
							if (askedAt !== placements || features.length === 0) {
								return
							}
							if (features[0].place_type.includes(type)) {
								//Con la persona escribiendo en el buscador, solo se pone la posición: su texto y su lista no se tocan.
								if (document.activeElement === geocoder._inputEl) {
									placeAt(features[0].geometry.coordinates)
								} else {
									geocoder._onQueryResult(response)
								}
								return
							}
							const widerNames = names.slice(1)
							const willRetry = !isApproximate && widerNames.length > 0
							infoMessage(_i18n(langGroup, 'Información'), formatStr(
								willRetry ? _i18n(langGroup, `La ubicación "%r" no se encontró en el mapa, se usará una posición aproximada.`) : _i18n(langGroup, `La ubicación "%r" no se encontró en el mapa.`),
								[
									query,
								]
							))
							if (willRetry) {
								searchSelected(widerNames, type, askedAt, true)
							}
						}, () => showLoading('none'))
					}

					selectForSearch.on('change', function (e) {

						instance.stopFollowing()
						instance.ignoreSearch = typeof instance.ignoreSearch == 'function' ? instance.ignoreSearch : () => false

						let optionCountry = selectCountry.find(`option`).filter(':selected')
						let optionState = selectState.find(`option`).filter(':selected')
						let optionCity = selectCity.find(`option`).filter(':selected')

						placements++
						choices++
						clearTimeout(searchTimer)
						if (instance.ignoreSearch(optionCountry.val(), optionState.val(), optionCity.val())) {
							return
						}

						const nameOf = (option) => typeof option.val() == 'string' && option.val().trim().length > 0 ? option.html().trim() : ''
						const selected = [
							{ type: 'place', name: nameOf(optionCity) },
							{ type: 'region', name: nameOf(optionState) },
							{ type: 'country', name: nameOf(optionCountry) },
						].filter((place) => place.name.length > 0)

						//Sin buscador en el mapa no hay con qué buscar. Una elección lanza varios `change` seguidos: se busca una vez, con el último.
						if (selected.length > 0 && geocoder.mapboxClient) {
							clearSuggestions(geocoder)
							const askedAt = placements
							searchTimer = setTimeout(() => searchSelected(selected.map((place) => place.name), selected[0].type, askedAt), 50)
						}

					})

					geocoder.on('result', function (r) {
						choices++
						placeAt(r.result.geometry.coordinates)
					})
				}

				mapboxInstance.on('dblclick', (e) => {

					let coords = e.lngLat

					let lng = coords.lng
					let lat = coords.lat

					instance.stopFollowing()
					marker.setLngLat([lng, lat])
					instance.dispatch(MapBoxAdapter.events.ChangeMarkerPosition)

					if (hasInputsControl) {
						longitudeInput.val(lng)
						latitudeInput.val(lat)
						longitudeInput.trigger('change')
						latitudeInput.trigger('change')
					}

					if (hasAltitudeInput) {
						instance.getElevation(lng, lat).then(function (altitude) {
							altitudeInput.val(altitude)
						})
					}

					if (hasAccuracyInput) {
						accuracyInput.val(0)
					}

				})

				marker.on('dragend', (e) => {

					let coords = marker.getLngLat()

					let lng = coords.lng
					let lat = coords.lat

					if (hasInputsControl) {
						longitudeInput.val(lng)
						latitudeInput.val(lat)
						longitudeInput.trigger('change')
						latitudeInput.trigger('change')
					}

					if (hasAltitudeInput) {
						instance.getElevation(lng, lat).then(function (altitude) {
							altitudeInput.val(altitude)
						})
					}

					if (hasAccuracyInput) {
						accuracyInput.val(0)
					}

				})

				resolve(res)
				window.dispatchEvent(new Event(MapBoxAdapter.events.ConfigurationWithFormReady))

			})

		})
	}

}
/**
 * @type {MapBoxAdapter[]}
 */
MapBoxAdapter.instances = []
/**
 * @param {String} id
 * @returns {MapBoxAdapter|null}
 */
MapBoxAdapter.instanceByID = function (id) {
	const instances = MapBoxAdapter.instances
	let instance = null
	for (const i of instances) {
		if (i.currentMapElements.mapID == id) {
			instance = i
			break
		}
	}
	return instance
}
/**
 * @property {String} ChangeMarkerPosition Devuelve los parámetros: marker
 */
MapBoxAdapter.events = {
	ChangeMarkerPosition: 'ChangeMarkerPosition',
	ConfigurationReady: 'ConfigurationReady',
	ConfigurationWithFormReady: 'ConfigurationWithFormReady',
}
/**
 * @see https://docs.mapbox.com/api/maps/styles/
 */
MapBoxAdapter.styles = {
	MapboxStreets: 'mapbox://styles/mapbox/streets-v11',
	MapboxOutdoors: 'mapbox://styles/mapbox/outdoors-v11',
	MapboxLight: 'mapbox://styles/mapbox/light-v10',
	MapboxDark: 'mapbox://styles/mapbox/dark-v10',
	MapboxSatellite: 'mapbox://styles/mapbox/satellite-v9',
	MapboxSatelliteStreets: 'mapbox://styles/mapbox/satellite-streets-v11',
	MapboxNavigationDay: 'mapbox://styles/mapbox/navigation-day-v1',
	MapboxNavigationNight: 'mapbox://styles/mapbox/navigation-night-v1',
}

/**
 * @param {String} name 
 * @returns {void}
 */
MapBoxAdapter.registerDynamicMessages = function (name) {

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
		'Información': 'Information',
		'La ubicación "%r" no se encontró en el mapa, se usará una posición aproximada.': 'The location "%r" was not found on the map, an approximate position will be used.',
		'La ubicación "%r" no se encontró en el mapa.': 'The location "%r" was not found on the map.',
		'Falta la llave de MapBox: configúrela en Configuración › Sistema › Llaves de Mapas.': 'The MapBox key is missing: set it in Settings › System › Maps keys.',
		'Este navegador no puede mostrar el mapa: la ubicación no se puede cambiar aquí.': 'This browser cannot show the map: the location cannot be changed here.',
		'La latitud debe ser un valor comprendido desde -90 hasta 90': 'Latitude must be a value from -90 to 90',
		'La longitud debe ser un valor comprendido desde -180 hasta 180': 'Longitude must be a value from -180 to 180',
		'Buscar un sitio': 'Search for a place',
		'Borrar la búsqueda': 'Clear the search',
		'Mostrar u ocultar los créditos': 'Toggle attribution',
		'Pantalla completa': 'Enter fullscreen',
		'Salir de pantalla completa': 'Exit fullscreen',
		'Buscar mi ubicación': 'Find my location',
		'Ubicación no disponible': 'Location not available',
		'Página de Mapbox': 'Mapbox homepage',
		'Mapa': 'Map',
		'Orientar al norte': 'Reset bearing to north',
		'Acercar': 'Zoom in',
		'Alejar': 'Zoom out',
		'Usa Ctrl y la rueda para acercar o alejar el mapa': 'Use ctrl + scroll to zoom the map',
		'Usa ⌘ y la rueda para acercar o alejar el mapa': 'Use ⌘ + scroll to zoom the map',
		'Usa dos dedos para mover el mapa': 'Use two fingers to move the map',
		'Latitud': 'Latitude',
		'Longitud': 'Longitude',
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
