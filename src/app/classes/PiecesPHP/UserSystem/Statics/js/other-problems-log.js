window.addEventListener('load', function () {

	//Registros › Otros problemas: solo lectura, por servidor.
	const table = $('table[data-other-problems-table]')
	if (table.length > 0) {
		//Sin exportar: lo escribe un anónimo (H670).
		dataTableServerProccesing(table, table.attr('url'), 20, { responsive: false, exportButton: false })
	}

})
