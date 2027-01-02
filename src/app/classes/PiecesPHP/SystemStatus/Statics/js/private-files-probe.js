/**
 * Pide como un visitante cualquiera (sin cookies ni caché) los archivos de prueba de las carpetas privadas, de uno en uno.
 *
 * Antes y después, un estático público de control: si no llega con su texto, nada cuenta como protegido.
 */
const PrivateFilesProbe = (function () {

	const TIMEOUT = 15000
	//Las respuestas que dicen «esto no se entrega». Un 429, un 5xx, una redirección u otra página no dicen nada del archivo.
	const REFUSALS = [401, 403, 404, 410]

	//Lo que respondió una dirección; null si no hubo respuesta o se cortó.
	const ask = async function (url) {
		try {
			const response = await fetch(url, { credentials: 'omit', cache: 'no-store', signal: AbortSignal.timeout(TIMEOUT) })
			return { status: response.status, ok: response.ok, redirected: response.redirected, body: await response.text() }
		} catch (error) {
			return null
		}
	}

	const verdict = async function (url, text) {
		const answer = await ask(url)
		if (answer !== null && text !== '' && answer.body.includes(text)) {
			return 'served'
		}
		return answer !== null && !answer.redirected && REFUSALS.includes(answer.status) ? 'protected' : 'unchecked'
	}

	const arrives = async function (canary) {
		const answer = await ask(canary.url)
		return answer !== null && answer.ok && canary.text !== '' && answer.body.includes(canary.text)
	}

	/**
	 * @param {{text: string, files: Object<string,Object<string,string>>, canary: {url: string, text: string}}} probe
	 * @returns {Promise<{canary: boolean, verdicts: Object<string,Object<string,string>>}>}
	 */
	const run = async function (probe) {
		const before = await arrives(probe.canary)
		const verdicts = {}
		//De uno en uno: un freno a las peticiones seguidas respondería por el servidor web.
		for (const folder of Object.keys(probe.files)) {
			verdicts[folder] = {}
			for (const extension of Object.keys(probe.files[folder])) {
				verdicts[folder][extension] = before ? await verdict(probe.files[folder][extension], probe.text) : 'unchecked'
			}
		}
		return { canary: before && await arrives(probe.canary), verdicts: verdicts }
	}

	return { run: run }
})()
