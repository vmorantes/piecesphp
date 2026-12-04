'use strict'

/*
 * js-texts.cjs - Los textos del JS para el mapa del código (ADR 0091, R5). Lo lanza PiecesPHP\Core\Atlas\JsTexts.
 *
 * Uso: node js-texts.cjs <src> <carpeta de typescript> <raíz> [<raíz>…]
 *
 * Las raíces, relativas a <src>, las pasa JsTexts::ROOTS: son su única fuente. Sin ninguna, «no-aplica».
 *
 * ANALIZA el JS con el parser de TypeScript (createProgram con allowJs para resolver variables por ámbito); no carga ni
 * ejecuta nada del árbol. Imprime UN JSON por stdout:
 *  - status: 'aplica' | 'no-aplica'; reason (solo si no aplica).
 *  - universe: {files: [ruta], excluded: [{file, reason}]}.
 *  - requests: [{file, line, group, key, precision, groupVia, groupAt, wrapperAt, reason}]: cada llamada a _i18n(); por un
 *    envoltorio (const t = (x) => _i18n('g', x)), una por cada llamada a t(), con su archivo:línea y wrapperAt.
 *  - entries: [{file, line, lang, group, key, value, form, via}]: cada entrada de diccionario vista.
 *  - duplicates: [{lang, group, key, sites: ['archivo:línea'], values}].
 *  - serverGroups: [{file, line, group, precision, groupVia, wrapperAt, reason}]: los grupos pedidos al servidor.
 *  - notSeen: [{file, line, what, reason}].
 *  - versions: {node, typescript}; ms.
 * Las rutas, relativas a <src>. Sin dependencias: solo el typescript que se le pasa.
 */

const fs = require('fs')
const path = require('path')

const EXACT = 'exacta'
const GROUP_DYNAMIC = 'grupo dinámico'
const KEY_DYNAMIC = 'clave dinámica'
const DYNAMIC = 'dinámica'
const WRAPPER = 'por envoltorio'
const NOT_A_CALL = 'no es una llamada'
const SERVER_LOADER = 'registerDynamicLocalizationMessages'

const FORM_STATIC = 'translations'
const FORM_LOOP = 'registro por bucle'
const FORM_ASSIGN = 'asignación'

const TS_SOURCES = 'statics/core/ts'
const TS_TARGET = 'statics/core/js'
const TRANSLATIONS_DIR = 'statics/core/js/translations'

const started = Date.now()
const srcRoot = process.argv[2]
const tsDir = process.argv[3]
const roots = process.argv.slice(4)

function out(data) {
	process.stdout.write(JSON.stringify(data))
}

if (typeof srcRoot !== 'string' || typeof tsDir !== 'string' || !fs.existsSync(srcRoot)) {
	out({ status: 'no-aplica', reason: 'uso: node js-texts.cjs <src> <carpeta de typescript> <raíz> [<raíz>…]' })
	process.exit(0)
}

if (roots.length === 0) {
	out({ status: 'no-aplica', reason: 'sin raíces que recorrer: las pasa JsTexts::ROOTS por argv, después de <src> y <carpeta de typescript>' })
	process.exit(0)
}

let ts
try {
	ts = require(path.resolve(tsDir))
} catch (e) {
	out({ status: 'no-aplica', reason: 'no se pudo cargar typescript desde ' + tsDir + ': ' + String(e && e.code ? e.code : e) })
	process.exit(0)
}

const rel = (abs) => path.relative(srcRoot, abs).split(path.sep).join('/')

function walk(dir, list) {
	let items
	try {
		items = fs.readdirSync(dir, { withFileTypes: true })
	} catch (e) {
		return
	}
	for (const item of items) {
		const abs = path.join(dir, item.name)
		if (item.isDirectory()) {
			if (item.name !== 'node_modules') {
				walk(abs, list)
			}
		} else if (item.isFile() && item.name.endsWith('.js')) {
			list.push(abs)
		}
	}
}

const universe = []
const excluded = []
for (const root of roots) {
	const found = []
	const inside = path.relative(path.resolve(srcRoot), path.resolve(srcRoot, root))
	if (inside === '..' || inside.startsWith('..' + path.sep) || path.isAbsolute(inside)) {
		excluded.push({ file: root, reason: 'raíz fuera de src/: no se recorre' })
		continue
	}
	walk(path.join(srcRoot, root), found)
	for (const abs of found.sort()) {
		const file = rel(abs)
		if (root === 'app/classes' && !/\/Statics\/js\//.test(file)) {
			excluded.push({ file, reason: 'fuera de */Statics/js/' })
		} else if (file.endsWith('.min.js')) {
			excluded.push({ file, reason: 'minificado (*.min.js)' })
		} else if (file.startsWith(TS_TARGET + '/') && fs.existsSync(path.join(srcRoot, TS_SOURCES, file.slice(TS_TARGET.length + 1).replace(/\.js$/, '.ts')))) {
			excluded.push({ file, reason: 'compilado por gulp ts-vendor desde ' + TS_SOURCES + '/' + file.slice(TS_TARGET.length + 1).replace(/\.js$/, '.ts') })
		} else if (fs.existsSync(abs.replace(/\.js$/, '.ts'))) {
			excluded.push({ file, reason: 'compilado: tiene su .ts al lado' })
		} else {
			universe.push(abs)
		}
	}
}

const program = ts.createProgram(universe, {
	allowJs: true,
	checkJs: false,
	noLib: true,
	noResolve: true,
	noEmit: true,
	types: [],
	target: ts.ScriptTarget.Latest,
})
const checker = program.getTypeChecker()

const requests = []
const entries = []
const notSeen = []
const serverGroups = []

const lineOf = (node) => node.getSourceFile().getLineAndCharacterOfPosition(node.getStart()).line + 1
const at = (node) => rel(node.getSourceFile().fileName) + ':' + lineOf(node)
const unwrap = (node) => {
	while (node && (ts.isParenthesizedExpression(node) || ts.isAsExpression && ts.isAsExpression(node))) {
		node = node.expression
	}
	return node
}
const literalText = (node) => {
	node = unwrap(node)
	return node && (ts.isStringLiteral(node) || ts.isNoSubstitutionTemplateLiteral(node)) ? node.text : null
}
const isFunctionLike = (node) => ts.isFunctionDeclaration(node) || ts.isFunctionExpression(node) || ts.isArrowFunction(node) || ts.isMethodDeclaration(node)

// Todas las asignaciones de cada símbolo, por archivo, para saber si una variable cambia de valor.
const assignmentsCache = new Map()
function assignmentsOf(sourceFile) {
	if (assignmentsCache.has(sourceFile)) {
		return assignmentsCache.get(sourceFile)
	}
	const map = new Map()
	const visit = (node) => {
		if (ts.isBinaryExpression(node) && node.operatorToken.kind >= ts.SyntaxKind.FirstAssignment && node.operatorToken.kind <= ts.SyntaxKind.LastAssignment && ts.isIdentifier(node.left)) {
			const symbol = checker.getSymbolAtLocation(node.left)
			if (symbol) {
				if (!map.has(symbol)) {
					map.set(symbol, [])
				}
				map.get(symbol).push(node)
			}
		}
		ts.forEachChild(node, visit)
	}
	visit(sourceFile)
	assignmentsCache.set(sourceFile, map)
	return map
}

/**
 * El valor literal de una expresión: {value, via, at} si se resuelve; {reason} si no. Sigue variables y parámetros.
 */
function resolveString(node, depth = 0) {
	node = unwrap(node)
	const text = literalText(node)
	if (text !== null) {
		return { value: text, via: 'literal', at: null }
	}
	if (!node) {
		return { reason: 'sin argumento' }
	}
	if (!ts.isIdentifier(node)) {
		return { reason: 'expresión ' + ts.SyntaxKind[node.kind] }
	}
	if (depth > 4) {
		return { reason: 'demasiados saltos' }
	}
	const symbol = checker.getSymbolAtLocation(node)
	const file = node.getSourceFile()
	const declarations = symbol && symbol.declarations ? symbol.declarations.filter((d) => d.getSourceFile() === file) : []
	if (declarations.length === 0) {
		return { reason: 'variable «' + node.text + '» sin declaración en el archivo' }
	}
	if (declarations.length > 1) {
		return { reason: 'variable «' + node.text + '» declarada ' + declarations.length + ' veces' }
	}
	const declaration = declarations[0]
	if (ts.isParameter(declaration)) {
		return { reason: 'parámetro «' + node.text + '»', parameter: declaration }
	}
	if (!ts.isVariableDeclaration(declaration) || !declaration.initializer) {
		return { reason: 'variable «' + node.text + '» sin valor inicial literal' }
	}
	const value = literalText(declaration.initializer)
	if (value === null) {
		return { reason: 'variable «' + node.text + '» con valor no literal' }
	}
	const writes = (assignmentsOf(file).get(symbol) || []).filter((assignment) => literalText(assignment.right) !== value)
	if (writes.length > 0) {
		return { reason: 'variable «' + node.text + '» reasignada en ' + at(writes[0]) }
	}
	return { value, via: 'variable', at: at(declaration) }
}

/**
 * Los valores con que se llama a la función que declara un parámetro, en el mismo archivo: [{value, via, at}] y los no
 * resueltos [{at, reason}].
 */
function resolveParameter(parameter) {
	const fn = parameter.parent
	const index = fn.parameters.indexOf(parameter)
	let symbol = null
	if (ts.isFunctionDeclaration(fn) && fn.name) {
		symbol = checker.getSymbolAtLocation(fn.name)
	} else if ((ts.isFunctionExpression(fn) || ts.isArrowFunction(fn)) && fn.parent) {
		const holder = fn.parent
		if (ts.isVariableDeclaration(holder) || ts.isPropertyAssignment(holder)) {
			symbol = checker.getSymbolAtLocation(holder.name)
		} else if (ts.isBinaryExpression(holder) && holder.right === fn) {
			symbol = checker.getSymbolAtLocation(ts.isPropertyAccessExpression(holder.left) ? holder.left.name : holder.left)
		}
	} else if (ts.isMethodDeclaration(fn)) {
		symbol = checker.getSymbolAtLocation(fn.name)
	}
	const values = []
	const failures = []
	if (!symbol) {
		return { values, failures: [{ at: at(parameter), reason: 'función anónima: no se ven sus llamadas' }] }
	}
	const file = parameter.getSourceFile()
	const visit = (node) => {
		if (ts.isCallExpression(node)) {
			const callee = ts.isPropertyAccessExpression(node.expression) ? node.expression.name : node.expression
			if (checker.getSymbolAtLocation(callee) === symbol) {
				const resolved = resolveString(node.arguments[index], 1)
				if (resolved.value !== undefined) {
					values.push({ value: resolved.value, via: resolved.via === 'literal' ? 'llamada' : 'llamada y variable', at: at(node), call: at(node) })
				} else {
					failures.push({ at: at(node), reason: resolved.reason, call: at(node) })
				}
			}
		}
		ts.forEachChild(node, visit)
	}
	visit(file)
	if (values.length === 0 && failures.length === 0) {
		failures.push({ at: at(parameter), reason: 'parámetro «' + parameter.name.getText() + '»: ninguna llamada en el archivo' })
	}
	return { values, failures }
}

/**
 * Como resolveString, pero un parámetro se resuelve por sus llamadas: devuelve una lista de valores.
 */
function resolveStrings(node) {
	const resolved = resolveString(node)
	if (resolved.value !== undefined) {
		return { values: [resolved], failures: [] }
	}
	if (resolved.parameter) {
		return resolveParameter(resolved.parameter)
	}
	return { values: [], failures: [{ at: node ? at(node) : null, reason: resolved.reason }] }
}

// --- Peticiones: _i18n(grupo, clave)

/**
 * Las parejas grupo × clave de una llamada. Si las dos salen de las llamadas a la misma función envoltorio, van por
 * sitio de llamada, no cruzadas.
 */
function pairs(groups, keys) {
	const list = []
	const groupValues = groups.values.length > 0 ? groups.values : [null]
	const keyValues = keys.values.length > 0 ? keys.values : [null]
	for (const group of groupValues) {
		for (const key of keyValues) {
			if (group && key && group.call && key.call && group.call !== key.call) {
				continue
			}
			list.push([group, key])
		}
	}
	return list
}

function scanRequests(sourceFile) {
	const file = rel(sourceFile.fileName)
	const visit = (node) => {
		if (ts.isIdentifier(node) && node.text === '_i18n') {
			const parent = node.parent
			const isCall = ts.isCallExpression(parent) && parent.expression === node
			const isDeclaration = ts.isFunctionDeclaration(parent) && parent.name === node
			if (isCall) {
				const site = lineOf(parent)
				const groups = resolveStrings(parent.arguments[0])
				const keys = resolveStrings(parent.arguments[1])
				for (const [group, key] of pairs(groups, keys)) {
					const wrapped = (group && group.call) || (key && key.call)
					let precision = group && key ? EXACT : (!group && !key ? DYNAMIC : (group ? KEY_DYNAMIC : GROUP_DYNAMIC))
					if (precision === EXACT && wrapped) {
						precision = WRAPPER
					}
					const reasons = []
					if (!group) {
						reasons.push('grupo: ' + groups.failures.map((f) => f.reason).join('; '))
					}
					if (!key) {
						reasons.push('clave: ' + keys.failures.map((f) => f.reason).join('; '))
					}
					const callAt = wrapped ? (key && key.call ? key.at : group.at) : null
					requests.push({
						file: callAt ? callAt.replace(/:\d+$/, '') : file,
						line: callAt ? Number(callAt.replace(/^.*:/, '')) : site,
						group: group ? group.value : null,
						key: key ? key.value : null,
						precision,
						groupVia: group ? group.via : null,
						groupAt: group && !group.call ? group.at : null,
						wrapperAt: wrapped ? file + ':' + site : null,
						reason: reasons.length > 0 ? reasons.join(' | ') : null,
					})
				}
				if (groups.values.length > 0 && keys.values.length > 0) {
					// Una llamada al envoltorio que no se resuelve es una petición más, no se calla.
					for (const [failure, side] of groups.failures.map((f) => [f, 'grupo']).concat(keys.failures.map((f) => [f, 'clave']))) {
						const other = side === 'grupo' ? keys.values.find((k) => !k.call || k.call === failure.call) : groups.values.find((g) => !g.call || g.call === failure.call)
						requests.push({
							file: failure.at.replace(/:\d+$/, ''),
							line: Number(failure.at.replace(/^.*:/, '')),
							group: side === 'grupo' ? null : (other ? other.value : null),
							key: side === 'clave' ? null : (other ? other.value : null),
							precision: side === 'grupo' ? GROUP_DYNAMIC : KEY_DYNAMIC,
							groupVia: side === 'grupo' || !other ? null : other.via,
							groupAt: side === 'grupo' || !other || other.call ? null : other.at,
							wrapperAt: file + ':' + site,
							reason: side + ': ' + failure.reason,
						})
					}
				}
			} else if (!isDeclaration && !(ts.isTypeOfExpression(parent) && parent.expression === node)) {
				notSeen.push({ file, line: lineOf(node), what: 'petición', reason: NOT_A_CALL + ': _i18n usado como valor' })
			}
		}
		ts.forEachChild(node, visit)
	}
	visit(sourceFile)
}

// --- Grupos que se piden al servidor: registerDynamicLocalizationMessages(grupo | [grupos])

function scanServerGroups(sourceFile) {
	const file = rel(sourceFile.fileName)
	const visit = (node) => {
		if (ts.isCallExpression(node) && ts.isIdentifier(node.expression) && node.expression.text === SERVER_LOADER) {
			const argument = unwrap(node.arguments[0])
			const items = argument && ts.isArrayLiteralExpression(argument) ? argument.elements : [argument]
			for (const item of items) {
				const groups = resolveStrings(item)
				for (const group of groups.values) {
					serverGroups.push({ file: group.call ? group.at.replace(/:\d+$/, '') : file, line: group.call ? Number(group.at.replace(/^.*:/, '')) : lineOf(node), group: group.value, precision: group.call ? WRAPPER : EXACT, groupVia: group.via, wrapperAt: group.call ? file + ':' + lineOf(node) : null, reason: null })
				}
				for (const failure of groups.failures) {
					const call = failure.call || null
					serverGroups.push({ file: call ? call.replace(/:\d+$/, '') : file, line: call ? Number(call.replace(/^.*:/, '')) : lineOf(node), group: null, precision: GROUP_DYNAMIC, groupVia: null, wrapperAt: call ? file + ':' + lineOf(node) : null, reason: failure.reason })
				}
			}
		}
		ts.forEachChild(node, visit)
	}
	visit(sourceFile)
}

// --- Diccionarios

/**
 * La cadena de accesos desde pcsphpGlobals.messages (o window.pcsphpGlobals.messages): [nodo de cada nivel] o null.
 */
function messagesPath(node) {
	const parts = []
	node = unwrap(node)
	while (ts.isPropertyAccessExpression(node) || ts.isElementAccessExpression(node)) {
		parts.unshift(ts.isPropertyAccessExpression(node) ? node.name : node.argumentExpression)
		node = unwrap(node.expression)
		if (ts.isPropertyAccessExpression(node) && node.name.text === 'messages') {
			let base = unwrap(node.expression)
			if (ts.isPropertyAccessExpression(base) && base.name.text === 'pcsphpGlobals' && ts.isIdentifier(base.expression) && ['window', 'globalThis', 'self'].includes(base.expression.text)) {
				base = base.name
			}
			if (ts.isIdentifier(base) && base.text === 'pcsphpGlobals') {
				return parts
			}
			return null
		}
	}
	return null
}

const partValues = (part) => (ts.isIdentifier(part) && ts.isPropertyAccessExpression(part.parent) && part.parent.name === part)
	? { values: [{ value: part.text, via: 'literal', at: null }], failures: [] }
	: resolveStrings(part)

const propertyName = (property) => {
	if (!ts.isPropertyAssignment(property)) {
		return null
	}
	const name = property.name
	if (ts.isIdentifier(name) || ts.isStringLiteral(name) || ts.isNumericLiteral(name) || ts.isNoSubstitutionTemplateLiteral(name)) {
		return name.text
	}
	return null
}

/**
 * Las entradas de un objeto literal {clave: valor}; lo que no es propiedad literal va a notSeen.
 */
function objectEntries(object, lang, group, form, via) {
	for (const property of object.properties) {
		const key = propertyName(property)
		if (key === null) {
			notSeen.push({ file: rel(object.getSourceFile().fileName), line: lineOf(property), what: 'diccionario', reason: 'propiedad no literal en ' + lang + '.' + group })
			continue
		}
		const value = literalText(property.initializer)
		entries.push({ file: rel(object.getSourceFile().fileName), line: lineOf(property), lang, group, key, value, form, via })
	}
}

function scanStaticTranslations(sourceFile) {
	const file = rel(sourceFile.fileName)
	if (!file.startsWith(TRANSLATIONS_DIR + '/')) {
		return
	}
	for (const statement of sourceFile.statements) {
		if (!ts.isVariableStatement(statement)) {
			continue
		}
		for (const declaration of statement.declarationList.declarations) {
			const match = ts.isIdentifier(declaration.name) ? /^PCSPHP_TRANSLATIONS_([A-Z]{2})$/.exec(declaration.name.text) : null
			const init = unwrap(declaration.initializer)
			if (!match) {
				continue
			}
			if (!init || !ts.isObjectLiteralExpression(init)) {
				notSeen.push({ file, line: lineOf(declaration), what: 'diccionario', reason: declaration.name.text + ' no es un objeto literal' })
				continue
			}
			const lang = match[1].toLowerCase()
			for (const groupProperty of init.properties) {
				const group = propertyName(groupProperty)
				const groupValue = group !== null ? unwrap(groupProperty.initializer) : null
				if (group === null || !ts.isObjectLiteralExpression(groupValue)) {
					notSeen.push({ file, line: lineOf(groupProperty), what: 'diccionario', reason: 'grupo no literal o que no es un objeto' })
					continue
				}
				objectEntries(groupValue, lang, group, FORM_STATIC, declaration.name.text)
			}
		}
	}
}

/**
 * El objeto literal de una variable local (const es = {...}), o null.
 */
function objectOf(node) {
	node = unwrap(node)
	if (ts.isObjectLiteralExpression(node)) {
		return node
	}
	if (!ts.isIdentifier(node)) {
		return null
	}
	const symbol = checker.getSymbolAtLocation(node)
	const declarations = symbol && symbol.declarations ? symbol.declarations.filter((d) => d.getSourceFile() === node.getSourceFile()) : []
	if (declarations.length !== 1 || !ts.isVariableDeclaration(declarations[0])) {
		return null
	}
	const init = unwrap(declarations[0].initializer)
	return init && ts.isObjectLiteralExpression(init) ? init : null
}

/**
 * El for…in que declara el identificador, si lo hay: {loop, object}.
 */
function forInOf(identifier) {
	if (!ts.isIdentifier(identifier)) {
		return null
	}
	const symbol = checker.getSymbolAtLocation(identifier)
	const declaration = symbol && symbol.declarations ? symbol.declarations[0] : null
	if (!declaration || !ts.isVariableDeclaration(declaration)) {
		return null
	}
	const list = declaration.parent
	const loop = list && list.parent
	if (loop && ts.isForInStatement(loop) && loop.initializer === list) {
		return { loop, object: loop.expression, symbol }
	}
	return null
}

function scanAssignments(sourceFile) {
	const file = rel(sourceFile.fileName)
	const visit = (node) => {
		if (ts.isBinaryExpression(node) && node.operatorToken.kind === ts.SyntaxKind.EqualsToken) {
			const parts = messagesPath(node.left)
			if (parts !== null && parts.length > 0) {
				handleAssignment(node, parts, file)
			}
		}
		ts.forEachChild(node, visit)
	}
	visit(sourceFile)
}

function handleAssignment(node, parts, file) {
	const right = unwrap(node.right)
	const line = lineOf(node)
	if (ts.isObjectLiteralExpression(right) && right.properties.length === 0) {
		return
	}
	if (parts.length > 3) {
		notSeen.push({ file, line, what: 'diccionario', reason: 'más de tres niveles bajo pcsphpGlobals.messages' })
		return
	}
	const langs = partValues(parts[0])
	if (langs.values.length === 0) {
		notSeen.push({ file, line, what: 'diccionario', reason: 'idioma no resuelto: ' + langs.failures.map((f) => f.reason).join('; ') })
		return
	}
	if (parts.length === 1) {
		if (!ts.isObjectLiteralExpression(right)) {
			notSeen.push({ file, line, what: 'diccionario', reason: 'el idioma entero recibe una expresión (' + node.right.getText().slice(0, 80) + ')' })
			return
		}
		for (const lang of langs.values) {
			for (const groupProperty of right.properties) {
				const group = propertyName(groupProperty)
				const groupValue = group !== null ? unwrap(groupProperty.initializer) : null
				if (group === null || !ts.isObjectLiteralExpression(groupValue)) {
					notSeen.push({ file, line: lineOf(groupProperty), what: 'diccionario', reason: 'grupo no literal o que no es un objeto' })
					continue
				}
				objectEntries(groupValue, lang.value, group, FORM_ASSIGN, 'messages.' + lang.value)
			}
		}
		return
	}
	const groups = partValues(parts[1])
	if (groups.values.length === 0) {
		notSeen.push({ file, line, what: 'diccionario', reason: 'grupo no resuelto: ' + groups.failures.map((f) => f.reason).join('; ') })
		return
	}
	for (const failure of groups.failures) {
		notSeen.push({ file, line, what: 'diccionario', reason: 'grupo parcial: ' + failure.at + ' ' + failure.reason })
	}
	if (parts.length === 2) {
		if (!ts.isObjectLiteralExpression(right)) {
			notSeen.push({ file, line, what: 'diccionario', reason: 'el grupo recibe una expresión (' + node.right.getText().slice(0, 80) + ')' })
			return
		}
		for (const lang of langs.values) {
			for (const group of groups.values) {
				objectEntries(right, lang.value, group.value, FORM_ASSIGN, 'messages.' + lang.value + '.' + group.value + (group.at ? ' (grupo en ' + group.at + ')' : ''))
			}
		}
		return
	}
	const loop = forInOf(unwrap(parts[2]))
	if (loop !== null) {
		const object = objectOf(loop.object)
		if (object === null) {
			notSeen.push({ file, line, what: 'diccionario', reason: 'bucle sobre un objeto que no es literal (' + loop.object.getText().slice(0, 80) + ')' })
			return
		}
		const identity = ts.isIdentifier(right) && checker.getSymbolAtLocation(right) === loop.symbol
		const sameObject = ts.isElementAccessExpression(right) && ts.isIdentifier(unwrap(right.argumentExpression)) && checker.getSymbolAtLocation(unwrap(right.argumentExpression)) === loop.symbol && objectOf(right.expression) === object
		if (!identity && !sameObject) {
			notSeen.push({ file, line, what: 'diccionario', reason: 'bucle cuyo valor no es la clave ni el objeto recorrido (' + node.right.getText().slice(0, 80) + ')' })
			return
		}
		for (const lang of langs.values) {
			for (const group of groups.values) {
				for (const property of object.properties) {
					const key = propertyName(property)
					if (key === null) {
						notSeen.push({ file, line: lineOf(property), what: 'diccionario', reason: 'propiedad no literal' })
						continue
					}
					entries.push({
						file,
						line: lineOf(property),
						lang: lang.value,
						group: group.value,
						key,
						value: identity ? key : literalText(property.initializer),
						form: FORM_LOOP,
						via: 'bucle en ' + file + ':' + line + (identity ? ' (valor = clave)' : '') + (group.at ? '; grupo en ' + group.at : ''),
					})
				}
			}
		}
		return
	}
	const keys = partValues(parts[2])
	if (keys.values.length === 0) {
		notSeen.push({ file, line, what: 'diccionario', reason: 'clave no resuelta: ' + keys.failures.map((f) => f.reason).join('; ') })
		return
	}
	for (const lang of langs.values) {
		for (const group of groups.values) {
			for (const key of keys.values) {
				entries.push({ file, line, lang: lang.value, group: group.value, key: key.value, value: literalText(right), form: FORM_ASSIGN, via: 'asignación directa' })
			}
		}
	}
}

for (const abs of universe) {
	const sourceFile = program.getSourceFile(abs)
	if (!sourceFile) {
		notSeen.push({ file: rel(abs), line: 0, what: 'archivo', reason: 'el parser no lo cargó' })
		continue
	}
	scanRequests(sourceFile)
	scanServerGroups(sourceFile)
	scanStaticTranslations(sourceFile)
	scanAssignments(sourceFile)
}

const byKey = new Map()
for (const entry of entries) {
	const id = JSON.stringify([entry.lang, entry.group, entry.key])
	if (!byKey.has(id)) {
		byKey.set(id, [])
	}
	byKey.get(id).push(entry)
}
const duplicates = []
for (const [id, sites] of byKey) {
	if (sites.length > 1) {
		const [lang, group, key] = JSON.parse(id)
		duplicates.push({ lang, group, key, sites: sites.map((e) => e.file + ':' + e.line), values: [...new Set(sites.map((e) => e.value))] })
	}
}

out({
	status: 'aplica',
	universe: { files: universe.map(rel), excluded },
	requests,
	entries,
	duplicates,
	serverGroups,
	notSeen,
	versions: { node: process.version, typescript: ts.version },
	ms: Date.now() - started,
})
