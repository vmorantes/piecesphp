showGenericLoader('my-profile')
window.addEventListener('load', function () {

	removeGenericLoader('my-profile')

	const langGroup = 'global'
	registerDynamicLocalizationMessages(langGroup)

	/* Configuraciones iniciales */
	//Tooltip
	$('[data-tooltip]').popup()

	//Mapa
	const loaderMap = 'loaderMap-' + generateUniqueID()
	showGenericLoader(loaderMap)
	configurateMap().catch((error) => console.error(error)).finally(() => removeGenericLoader(loaderMap))

	async function configurateMap() {

		let mapBoxAdapterLocation = new MapBoxAdapter()
		let mapBoxAdapterLocationMobile = new MapBoxAdapter()
		const longitudeInput = $(`[longitude-mapbox-handler]`)
		const latitudeInput = $(`[latitude-mapbox-handler]`)

		return fetch(pcsphpGlobals.mapboxKeyURL).then(response => response.text()).then(function (key) {
			mapBoxAdapterLocation.setKey(key).configurateWhitForm(
				{},
				{
					defaultLongitude: longitudeInput.val(),
					defaultLatitude: latitudeInput.val(),
					ignoreDefaultCss: true,
					idMapContainer: 'map',
					draggableMarker: false,
				},
				{
					withMarker: true,
					withGeolocator: false,
					withNav: false,
					withScale: false,
					withGeocoder: false,
					withFullscreen: true,
					zoom: 10,
					dragPan: false,
				},
			)
			mapBoxAdapterLocationMobile.setKey(key).configurateWhitForm(
				{},
				{
					defaultLongitude: longitudeInput.val(),
					defaultLatitude: latitudeInput.val(),
					ignoreDefaultCss: true,
					idMapContainer: 'map-mobile',
					draggableMarker: false,
				},
				{
					withMarker: true,
					withGeolocator: false,
					withNav: false,
					withScale: false,
					withGeocoder: false,
					withFullscreen: true,
					zoom: 10,
					dragPan: false,
				},
			)
		})

	}
})
