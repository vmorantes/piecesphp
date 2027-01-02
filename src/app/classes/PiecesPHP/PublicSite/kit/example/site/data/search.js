window.PCS_DATA = window.PCS_DATA || {}
window.PCS_DATA["search"] = {
	"fields": {
		"title": {
			"type": "text",
			"example": "Talleres del primer semestre"
		},
		"excerpt": {
			"type": "text",
			"example": "…el trozo de la página donde aparece lo que se busca…"
		},
		"url": {
			"type": "url",
			"example": "index.html"
		},
		"kind": {
			"type": "text",
			"example": "Página"
		},
		"source": {
			"type": "text",
			"example": "pages"
		},
		"date": {
			"type": "date",
			"example": "20 de noviembre de 2026"
		},
		"dateISO": {
			"type": "date",
			"example": "2026-11-20"
		}
	},
	"items": [
		{
			"title": "Quiénes somos",
			"excerpt": "La asociación vecinal que mantiene abierto el molino de Puentelirio: sus espacios, su historia y su equipo.",
			"url": "about.html",
			"kind": "Página",
			"source": "pages",
			"date": "",
			"dateISO": ""
		},
		{
			"title": "Taller de reparación",
			"excerpt": "Cómo funciona el taller de reparación de Casa Puentelirio: qué se arregla, qué hay que traer y cuándo está abierto.",
			"url": "pages/about/workshop.html",
			"kind": "Página",
			"source": "pages",
			"date": "",
			"dateISO": ""
		},
		{
			"title": "Contacto",
			"excerpt": "Escríbenos o ven a vernos: horario, dirección y cómo llegar a Casa Puentelirio.",
			"url": "contact.html",
			"kind": "Página",
			"source": "pages",
			"date": "",
			"dateISO": ""
		},
		{
			"title": "Documentos",
			"excerpt": "Reglamento, solicitudes, programa de talleres e informe anual de Casa Puentelirio.",
			"url": "documents.html",
			"kind": "Página",
			"source": "pages",
			"date": "",
			"dateISO": ""
		},
		{
			"title": "Casa Puentelirio: biblioteca y taller de reparación",
			"excerpt": "Biblioteca, taller de reparación y huerto de semillas en el antiguo molino de Puentelirio. Entrada libre de lunes a sábado.",
			"url": "index.html",
			"kind": "Página",
			"source": "pages",
			"date": "",
			"dateISO": ""
		},
		{
			"title": "Noticias",
			"excerpt": "Avisos, talleres y actividades de Casa Puentelirio.",
			"url": "news.html",
			"kind": "Página",
			"source": "pages",
			"date": "",
			"dateISO": ""
		},
		{
			"title": "Abrimos las inscripciones a los talleres del primer semestre",
			"excerpt": "Doce talleres gratuitos, en horario de mañana y de tarde. Las plazas se asignan por orden de inscripción.",
			"url": "news-item.html?pcs-item=0",
			"kind": "Publicación",
			"source": "publications",
			"date": "18 de diciembre de 2026",
			"dateISO": "2026-12-18"
		},
		{
			"title": "La biblioteca amplía su horario los sábados",
			"excerpt": "A partir de enero, la sala de lectura y el préstamo estarán disponibles también los sábados por la tarde.",
			"url": "news-item.html?pcs-item=1",
			"kind": "Publicación",
			"source": "publications",
			"date": "11 de diciembre de 2026",
			"dateISO": "2026-12-11"
		},
		{
			"title": "Así fue la jornada de puertas abiertas",
			"excerpt": "Vecinos de todas las edades recorrieron las instalaciones y conversaron con los equipos de trabajo.",
			"url": "news-item.html?pcs-item=2",
			"kind": "Publicación",
			"source": "publications",
			"date": "27 de noviembre de 2026",
			"dateISO": "2026-11-27"
		},
		{
			"title": "Publicamos el informe anual de actividades",
			"excerpt": "El documento resume los programas del año, el uso de los recursos y las metas para el siguiente.",
			"url": "news-item.html?pcs-item=3",
			"kind": "Publicación",
			"source": "publications",
			"date": "13 de noviembre de 2026",
			"dateISO": "2026-11-13"
		},
		{
			"title": "Un taller de huerta para toda la familia",
			"excerpt": "Cuatro sesiones prácticas para sembrar, regar y cosechar en espacios pequeños, con materiales incluidos.",
			"url": "news-item.html?pcs-item=4",
			"kind": "Publicación",
			"source": "publications",
			"date": "30 de octubre de 2026",
			"dateISO": "2026-10-30"
		},
		{
			"title": "La sala de lectura reabre renovada",
			"excerpt": "Más luz natural, nuevas mesas de estudio y un rincón infantil, tras seis semanas de obras.",
			"url": "news-item.html?pcs-item=5",
			"kind": "Publicación",
			"source": "publications",
			"date": "16 de octubre de 2026",
			"dateISO": "2026-10-16"
		},
		{
			"title": "Buscamos voluntarios para acompañar a personas mayores",
			"excerpt": "Dos horas a la semana bastan para leer, conversar o dar un paseo. Incluye una formación inicial.",
			"url": "news-item.html?pcs-item=6",
			"kind": "Publicación",
			"source": "publications",
			"date": "2 de octubre de 2026",
			"dateISO": "2026-10-02"
		},
		{
			"title": "Cinco hábitos para ahorrar agua en casa",
			"excerpt": "Pequeños cambios en la cocina, el baño y el jardín que reducen el consumo desde el primer día.",
			"url": "news-item.html?pcs-item=7",
			"kind": "Publicación",
			"source": "publications",
			"date": "18 de septiembre de 2026",
			"dateISO": "2026-09-18"
		}
	],
	"paginated": true,
	"filters": {
		"kind": {
			"field": "source",
			"match": "equals",
			"options": [
				{
					"value": "pages",
					"label": "Página"
				},
				{
					"value": "publications",
					"label": "Publicación"
				}
			]
		}
	},
	"search": {
		"fields": [
			"title",
			"excerpt"
		],
		"required": true
	}
}
