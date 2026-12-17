/**
 * marca.js — la corrida de prueba de bin/con-marca (ADR 0063), si la hay, en las peticiones del recorrido.
 *
 * Con PCSPHP_TEST_RUN válido en el entorno, cada petición a la PROPIA instalación lleva X-PCSPHP-Test-Run con ese valor:
 * lo que el servidor escriba al servirla sale marcado y la poda de bin/con-marca lo retira. El servidor solo la acepta en
 * una instalación local (GenericHandler::testRunFrom()). A otro origen no se manda: un mapa externo no tiene por qué verla.
 */
'use strict'

const CABECERA = 'X-PCSPHP-Test-Run'
const PATRON = /^t[0-9]+-[0-9a-f]{12}$/
const CORRIDA = PATRON.test(process.env.PCSPHP_TEST_RUN || '') ? process.env.PCSPHP_TEST_RUN : null

//Las cabeceras de la petición, con la de la corrida si va a ese origen; null si no hay que tocarla.
function cabecerasDe(req, origen) {
    if (CORRIDA === null) return null
    let destino = null
    try { destino = new URL(req.url()).origin } catch (e) { return null }
    return destino === origen ? { ...req.headers(), [CABECERA.toLowerCase()]: CORRIDA } : null
}

module.exports = { CABECERA, CORRIDA, cabecerasDe }
