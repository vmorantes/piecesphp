<?php

//Los avisos del formulario de contacto: qué dice el servidor de un campo en blanco o de un correo mal escrito, adónde va el foco, el captcha que no carga y su hoja.
//Ni correo ni base: cada cuerpo se rechaza antes. El registro de errores sí crece (y se poda). El JavaScript, con node, sin red.
//@areas nucleo

use App\Controller\ContactFormsController;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/contact-notices', function ($args) {

    echoTerminal("\e[33m[TEST:ContactNotices] Los avisos del formulario de contacto\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
    };
    $json = fn($value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

    echoTerminal('[1/5] El servidor nombra el campo que falta');
    $form = ['from' => 'https://zz-prueba.test/', 'name' => 'zz-agente', 'email' => 'zz-agente@example.com', 'message' => 'zz mensaje'];
    $post = function (array $body): array {
        $request = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-contact'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($body);
        $response = (new ContactFormsController())->contactMessage($request, new ResponseRoute());
        $decoded = json_decode((string) $response->getBody(), true);
        return ['status' => $response->getStatusCode()] + (is_array($decoded) ? $decoded : []);
    };
    $one = fn(string $label): string => strReplaceTemplate((string) __(LANG_GROUP, 'Falta un campo obligatorio: %FIELDS%.'), ['%FIELDS%' => $label]);
    $labels = [
        'name' => (string) __(LANG_GROUP, 'Nombre'),
        'email' => (string) __(LANG_GROUP, 'Correo electrónico'),
        'message' => (string) __(LANG_GROUP, 'Mensaje'),
        'from' => 'from',
    ];
    foreach ($labels as $fieldName => $label) {
        $got = [];
        foreach (['espacios' => [$fieldName => '   '], 'espacio duro' => [$fieldName => "\u{00A0}"], 'vacío' => [$fieldName => ''], 'nulo' => [$fieldName => null], 'sin el campo' => []] as $case => $override) {
            $response = $post($override + array_diff_key($form, [$fieldName => true]));
            $got[$case] = $response['message'] ?? null;
        }
        $check(array_unique(array_values($got)) === [$one($label)], "s1 {$fieldName} con espacios, vacío, nulo o ausente: «{$one($label)}»", $json($got));
    }
    $response = $post(['name' => ' ', 'message' => "\n\t"] + $form);
    $check(($response['message'] ?? null) === strReplaceTemplate((string) __(LANG_GROUP, 'Faltan campos obligatorios: %FIELDS%.'), ['%FIELDS%' => "{$labels['name']}, {$labels['message']}"]), 's2 si faltan varios, los nombra todos en un solo mensaje', $json($response));
    $values = ['redirect' => false, 'redirect_to' => null, 'reload' => false];
    $check($response['status'] === 200 && ($response['success'] ?? null) === false && ($response['singleOperation'] ?? null) === true && ($response['name'] ?? null) === __(LANG_GROUP, 'Mensaje') && ($response['values'] ?? null) === $values, 's3 la respuesta conserva su código y su forma: 200, success false, singleOperation, name y values', $json($response));
    $generic = (string) __(LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');
    $response = $post(['name' => ['zz']] + $form);
    $check(($response['message'] ?? null) === $generic && ($response['success'] ?? null) === false, 's4 un valor que no es texto se rechaza sin enseñar el mensaje técnico del parámetro', $json($response));
    $english = [lang(LANG_GROUP, 'Falta un campo obligatorio: %FIELDS%.', 'en'), lang(LANG_GROUP, 'Faltan campos obligatorios: %FIELDS%.', 'en')];
    $check($english === ['A required field is missing: %FIELDS%.', 'Required fields are missing: %FIELDS%.'], 's5 los dos mensajes tienen su inglés', $json($english));
    $invalidEmail = (string) __(LANG_GROUP, 'El correo electrónico no es válido.');
    $got = [];
    //Sin tokenCaptcha: si la comprobación fuera después del captcha, saldría el mensaje del captcha.
    foreach (['zz-no-es-correo', 'zz@', '@example.com', 'zz@example', 'zz agente@example.com', 'zz@example.com, zz@example.org', 'correo-malo', 'a@b', 'zz..a@example.com', '.zz@example.com', 'zz.@example.com', 'josé@example.com', 'josé@muñoz.es', 'zz@mu ñoz.es', 'zz@-ñ-.es'] as $email) {
        $response = $post(['email' => $email] + $form);
        $got[$email] = $response['message'] ?? null;
    }
    $check(array_unique(array_values($got)) === [$invalidEmail], "s6 un correo mal escrito se rechaza antes del captcha: «{$invalidEmail}»", $json($got));
    $check($response['status'] === 200 && ($response['success'] ?? null) === false && ($response['singleOperation'] ?? null) === true && ($response['name'] ?? null) === __(LANG_GROUP, 'Mensaje') && ($response['values'] ?? null) === $values, 's7 con el código y la forma de los demás rechazos', $json($response));
    //Sin claves, el captcha rechaza sin leer la base.
    $keys = [];
    foreach (['GoogleReCaptchaV3SecretKey', 'GoogleReCaptchaV3TestSecretKey'] as $keyName) {
        $keys[$keyName] = get_config($keyName);
        set_config($keyName, '');
    }
    try {
        $got = [];
        foreach (['  zz-agente@example.com ', "\u{00A0}zz-agente@example.com\u{00A0}", 'info@muñoz.es', "\u{00A0}info@muñoz.es"] as $email) {
            $got[$email] = $post(['email' => $email] + $form)['message'] ?? null;
        }
    } finally {
        foreach ($keys as $keyName => $original) {
            set_config($keyName, $original === false ? null : $original);
        }
    }
    $captchaFail = (string) __(LANG_GROUP, 'CAPTCHA_FAIL');
    //Sin ext-intl el dominio no se convierte y PHPMailer tampoco podría enviar: se rechaza.
    $withAccents = function_exists('idn_to_ascii') ? $captchaFail : $invalidEmail;
    $check(array_values($got) === [$captchaFail, $captchaFail, $withAccents, $withAccents], 's8 uno bien escrito, aunque lleve espacios o espacios duros alrededor, llega al captcha; con eñe en el dominio, ' . (function_exists('idn_to_ascii') ? 'también' : 'no, porque falta ext-intl'), $json($got));
    $started = hrtime(true);
    $response = $post(['email' => 'zz@' . str_repeat('ñ.', 200000) . 'es'] + $form);
    $elapsed = (hrtime(true) - $started) / 1e9;
    $check(($response['message'] ?? null) === $invalidEmail && $elapsed < 0.3, 's8c uno desmesurado se rechaza por su largo, sin analizarlo', $json([$response['message'] ?? null, round($elapsed, 3)]));
    //Lo que se valida es lo que recibe el correo: PHPMailer acepta para contestar lo mismo que se ha dado por bueno.
    $controller = new \ReflectionClass(ContactFormsController::class);
    $replyTo = [];
    foreach (["\u{00A0}zz-agente@example.com\u{00A0}", 'info@muñoz.es', 'josé@example.com', 'zz@-ñ-.es', 'zz..a@example.com', 'a@b'] as $email) {
        $clean = $controller->getMethod('cleanEmail')->invoke(null, $email);
        $mail = new \PHPMailer\PHPMailer\PHPMailer(false);
        $mail->CharSet = 'UTF-8';
        $accepted = \PHPMailer\PHPMailer\PHPMailer::validateAddress($mail->punyencodeAddress($clean), 'php');
        $replyTo[$email] = [$controller->getMethod('isValidEmail')->invoke(null, $clean), $accepted];
    }
    $check(array_filter($replyTo, fn(array $pair): bool => $pair[0] !== $pair[1]) === [] && $replyTo["\u{00A0}zz-agente@example.com\u{00A0}"][0] === true, 's8b de estos correos, el servidor acepta los mismos que PHPMailer al enviar', $json($replyTo));
    $check(lang(LANG_GROUP, 'El correo electrónico no es válido.', 'en') === 'The email address is not valid.', 's9 y tiene su inglés');
    $check(str_contains((string) file_get_contents(basepath('app/view/pages/contact.php')), '<input type="email" name="email"'), 's10 el campo de la página de contacto es de correo: el navegador lo comprueba antes de enviar');
    echoTerminal(' ');

    echoTerminal('[2/5] El foco y el texto de los avisos (contact-form.js)');
    $script = <<<'JS'
const vm = require('vm')
const source = process.argv[1]
const forms = [{}]
const load = (extra) => {
	//El campo de correo del navegador: su formato y, si lo hay, el patrón.
	const probe = () => ({
		get validity() {
			const format = /^[a-zA-Z0-9.!#$%&'*+\/=?^_`{|}~-]+@[a-zA-Z0-9-]+(\.[a-zA-Z0-9-]+)*$/
			return { valid: this.type !== 'email' || (format.test(this.value.trim()) && new RegExp(`^(?:${this.pattern || '.*'})$`, 'v').test(this.value.trim())) }
		},
	})
	const doc = { activeElement: null, createElement: probe, addEventListener: () => { } }
	const focused = []
	const errors = []
	const loaders = []
	let start = null
	let options = null
	const sandbox = {
		document: doc,
		setTimeout,
		setInterval: () => 0,
		pcsphpGlobals: { events: { configurationsAndWindowLoad: 'zz-load' }, frontConfigurationsFromBackend: { GoogleReCaptchaV3SiteKey: 'zz-clave' } },
		_i18n: (group, text) => `${group}/${text}`,
		errorMessage: (title, message) => errors.push([title, message]),
		genericFormHandler: (selector, given) => { options = given; return [{ reset: () => { } }] },
		showGenericLoader: (name) => loaders.push(name),
		removeGenericLoader: () => { },
		$: () => ({ find: () => ({ toast: () => { } }), last: () => ({ get: () => [] }) }),
		...extra,
	}
	sandbox.window = sandbox
	sandbox.addEventListener = (type, callback) => { start = callback }
	vm.runInNewContext(source, sandbox)
	start({})
	const own = {}
	const field = (name, value, focusable = true) => ({
		form: own,
		name,
		value,
		validationMessage: 'zz-falta',
		labels: [{ cloneNode: () => ({ querySelectorAll: () => [], innerHTML: ` ${name} ` }) }],
		focus() {
			focused.push(name)
			if (focusable) {
				doc.activeElement = this
			}
		},
	})
	const invalid = (target) => {
		let prevented = false
		options.onInvalidEvent({ target, preventDefault: () => { prevented = true } })
		return prevented
	}
	return { focused, errors, loaders, options, field, invalid }
}
const tick = () => new Promise((resolve) => setTimeout(resolve, 5));
(async () => {
	const out = {}
	let page = load({})
	const fields = ['name', 'email', 'message'].map((name) => page.field(name, ''))
	out.prevented = []
	for (const field of fields) {
		out.prevented.push(page.invalid(field))
		//El navegador vacía las microtareas entre un `invalid` y el siguiente cuando el envío nace de un clic.
		await Promise.resolve()
	}
	out.first = [...page.focused]
	out.errors = page.errors.map((error) => error[0])
	await tick()
	page.invalid(fields[2])
	out.second = page.focused.slice(out.first.length)

	page = load({})
	for (const field of [page.field('zz-hidden', '', false), page.field('email', ''), page.field('message', '')]) {
		page.invalid(field)
	}
	out.unfocusable = page.focused

	page = load({})
	const answer = (values) => {
		const from = page.focused.length
		page.options.onError([{ elements: Object.entries(values).map(([name, value]) => page.field(name, value)) }])
		return page.focused.slice(from)
	}
	out.blank = [
		answer({ from: 'x', name: 'Ana', email: 'a@b.co', subject: '  ', message: '   ' }),
		answer({ from: 'x', name: 'Ana', email: 'a@b.co', message: 'Hola' }),
	]
	out.email = ['ana', 'ana@casa', 'juan..perez@example.com', '.a@example.com', 'a.@example.com', 'josé@muñoz.es'].map((email) => answer({ from: 'x', name: 'Ana', email, message: 'Hola' }))
	out.goodEmail = [' a@b.co ', 'juan.perez@example.com', 'a.b.c@sub.example.com', '\u00a0a@b.co', 'info@muñoz.es'].map((email) => answer({ from: 'x', name: 'Ana', email, message: 'Hola' }))
	out.email.push(answer({ from: 'x', name: ' ', email: 'ana', message: 'Hola' }))

	page = load({ GoogleCaptchaV3Adapter: function () { this.on = () => { } } })
	out.captcha = [page.options.validate(forms), page.options.validate(forms), page.errors, page.loaders]
	process.stdout.write(JSON.stringify(out))
})()
JS;
    $output = shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg((string) file_get_contents(basepath('statics/js/contact-form.js'))) . ' 2>&1');
    $out = is_string($output) ? json_decode($output, true) : null;
    $check(is_array($out), 'f0 CANARIO: node corre contact-form.js y devuelve el resultado', substr((string) $output, 0, 400));
    $out = is_array($out) ? $out : [];
    $check(($out['errors'] ?? null) === ['name: zz-falta', 'email: zz-falta', 'message: zz-falta'] && ($out['prevented'] ?? null) === [true, true, true], 'f1 con tres campos inválidos salen los tres avisos, cada uno con su nombre', $json($out));
    $check(($out['first'] ?? null) === ['name'], 'f2 y el foco va una sola vez, al primero', $json($out['first'] ?? null));
    $check(($out['second'] ?? null) === ['message'], 'f3 en el envío siguiente vuelve a ir al primero que falle entonces', $json($out['second'] ?? null));
    $check(($out['unfocusable'] ?? null) === ['zz-hidden', 'email'], 'f4 si el primero no admite el foco, va al siguiente', $json($out['unfocusable'] ?? null));
    $check(($out['blank'] ?? null) === [['message'], []], 'f5 rechazado por el servidor, el foco va al obligatorio con solo espacios; sin ninguno, no se mueve', $json($out['blank'] ?? null));
    $check(($out['email'] ?? null) === [['email'], ['email'], ['email'], ['email'], ['email'], ['email'], ['name']] && ($out['goodEmail'] ?? null) === [[], [], [], [], []], 'f5b y si lo que falla es el correo, a él, aunque su campo sea de texto; con otro en blanco, al que está en blanco; y uno bueno no lo mueve', $json([$out['email'] ?? null, $out['goodEmail'] ?? null]));
    $check(($out['captcha'] ?? null) === [false, false, [], ['contact-form-captcha']], 'f6 sin respuesta del CAPTCHA todavía, el envío no sale ni da un error: espera, con una sola pantalla de carga', $json($out['captcha'] ?? null));
    //El papel lo pone el complemento: si deja de ponerlo, contact-form.js tendría que hacerlo.
    $check(preg_match('/\$toast = \$\(\'<div\/>\', \{ role: \'alert\' \}\)/', (string) file_get_contents(basepath('statics/plugins/fomantic-piecesphp/components/toast.js'))) === 1, 'f7 el aviso lleva role="alert": un lector de pantalla lo anuncia');
    echoTerminal(' ');

    echoTerminal('[3/5] El captcha que no puede (GoogleCaptchaV3Adapter.js con contact-form.js)');
    $captchaScript = <<<'JS'
const vm = require('vm')
const [adapterSource, formSource] = process.argv.slice(1)
const forms = [{}]
const settle = async () => {
	for (let i = 0; i < 5; i++) {
		await new Promise((resolve) => setImmediate(resolve))
	}
}
const pass = { status: 200, body: { verify: { success: true, token: 'zz-token' } } }
//Un reloj propio: los topes se prueban sin esperarlos. `world` dice qué contestan Google y nuestro servidor.
const open = async (world = {}, lang = 'es') => {
	let now = 1e9
	let timers = []
	let timerId = 0
	const page = { loaders: new Set(), errors: [], scripts: [], inserted: 0, posts: 0, executes: 0, intervals: 0, failed: [], prepared: 0, loaderNames: [], resumed: 0, tokens: [], urls: [], signals: [], warnings: 0 }
	const timer = (repeat) => (callback, ms) => {
		page.intervals += repeat ? 1 : 0
		timers.push({ id: ++timerId, at: now + ms, ms, repeat, callback })
		return timerId
	}
	page.world = { server: () => pass, execute: () => Promise.resolve('zz-google'), ready: (callback) => callback(), check: () => Promise.resolve({}), ...world }
	const body = {
		appendChild: (script) => {
			page.inserted++
			page.scripts.push(script)
			page.urls.push(script.src)
			//Con world.script contesta solo: 'arrives' o 'fails'. Sin él, lo decide el caso.
			setImmediate(() => page.world.script === 'arrives' ? page.arrive(script) : (page.world.script === 'fails' ? page.block(script) : null))
		}
	}
	let start = null
	let options = null
	const sandbox = {
		URL, Event, Promise, JSON, AbortController,
		Date: { now: () => now },
		console: { warn: () => { page.warnings++ }, error: () => { } },
		setTimeout: timer(false),
		setInterval: timer(true),
		clearTimeout: (id) => { timers = timers.filter((item) => item.id !== id) },
		document: {
			baseURI: 'https://zz-prueba.test/', body, activeElement: null, addEventListener: () => { },
			createElement: (name) => name === 'script' ? { remove() { page.scripts = page.scripts.filter((item) => item !== this) } } : new EventTarget(),
		},
		fetch: async (url, given) => {
			if (String(url).startsWith('https://www.google.com/')) {
				page.urls.push(String(url))
				return page.world.check()
			}
			page.posts++
			page.signals.push(given.signal)
			const answer = await page.world.server(page.later)
			return { ok: answer.status === 200, status: answer.status, json: async () => answer.body === undefined ? JSON.parse('<html>') : answer.body }
		},
		showGenericLoader: (name) => { page.loaders.add(name); page.loaderNames.push(name) },
		removeGenericLoader: (name) => page.loaders.delete(name),
		errorMessage: (title, message, onClose, given) => page.errors.push([title, message, given]),
		genericFormHandler: (selector, given) => { options = given; return [{ reset: () => { } }] },
		$: () => ({ trigger: () => { page.resumed++; page.send() }, find: () => ({ toast: () => { } }), last: () => ({ get: () => [] }) }),
		pcsphpGlobals: { events: { configurationsAndWindowLoad: 'zz-load' }, frontConfigurationsFromBackend: { GoogleReCaptchaV3SiteKey: 'zz-clave' } },
		addEventListener: (type, callback) => { start = callback },
	}
	sandbox.window = sandbox
	page.sandbox = sandbox
	sandbox._i18n = (group, text) => ((sandbox.pcsphpGlobals.messages[lang] || {})[group] || {})[text] || text
	vm.createContext(sandbox)
	vm.runInContext(adapterSource, sandbox)
	const Adapter = sandbox.GoogleCaptchaV3Adapter
	sandbox.GoogleCaptchaV3Adapter = function (given) {
		page.adapter = new Adapter(given)
		page.adapter.on('failed', (e, data) => page.failed.push(data.reason))
		page.adapter.on('prepare', () => page.prepared++)
		return page.adapter
	}
	Object.assign(sandbox.GoogleCaptchaV3Adapter, Adapter)
	vm.runInContext(formSource, sandbox)
	page.arrive = async (script = page.scripts.at(-1), withApi = true) => {
		if (withApi) {
			sandbox.grecaptcha = { ready: (callback) => page.world.ready(callback), execute: () => page.world.execute(++page.executes) }
		}
		script.onload()
		await settle()
	}
	page.later = (seconds, value) => new Promise((resolve) => timer(false)(() => resolve(value), seconds * 1000))
	page.block = async (script = page.scripts.at(-1)) => { script.onerror?.(new Event('error')); await settle() }
	page.wait = async (seconds) => {
		const until = now + seconds * 1000
		for (; ;) {
			const next = timers.filter((item) => item.at <= until).sort((a, b) => a.at - b.at)[0]
			if (next === undefined) {
				break
			}
			now = Math.max(now, next.at)
			if (next.repeat) {
				next.at += next.ms
			} else {
				timers = timers.filter((item) => item !== next)
			}
			next.callback()
			await settle()
		}
		now = until
	}
	page.send = async () => {
		const valid = options.validate(forms)
		if (valid) {
			await options.onSetFormData({ set: (name, value) => page.tokens.push(value) })
		}
		await settle()
		return valid
	}
	page.sent = async () => { options.onSuccess([{ reset: () => { } }]); await settle() }
	page.notSent = async () => { options.onError([{ elements: [] }]); await settle() }
	page.state = () => ({ loaders: page.loaders.size, notices: page.errors.length, failed: page.failed.join() })
	start({})
	await settle()
	return page
}
const never = () => new Promise(() => { });
(async () => {
	const out = {}
	//Cada fallo: cómo queda la página al cargar, qué dice al enviar y si el envío siguiente sale cuando ya se puede.
	const failures = {
		blocked: [{}, (page) => page.block()],
		empty: [{}, (page) => page.arrive(undefined, false)],
		slow: [{}, (page) => page.wait(10)],
		ready: [{ ready: () => { } }, async (page) => { await page.arrive(); await page.wait(10) }],
		throws: [{ ready: () => { throw new Error('zz') } }, (page) => page.arrive()],
		rejected: [{ execute: () => Promise.reject(null) }, (page) => page.arrive()],
		noToken: [{ execute: () => undefined }, (page) => page.arrive()],
		mute: [{ execute: never }, async (page) => { await page.arrive(); await page.wait(10) }],
		status500: [{ server: () => ({ status: 500, body: pass.body }) }, (page) => page.arrive()],
		notJson: [{ server: () => ({ status: 200 }) }, (page) => page.arrive()],
		otherShape: [{ server: () => ({ status: 200, body: { message: 'zz', verify: [] } }) }, (page) => page.arrive()],
		noServerToken: [{ server: () => ({ status: 200, body: { verify: { success: true } } }) }, (page) => page.arrive()],
		network: [{ server: () => Promise.reject(new TypeError('zz')) }, (page) => page.arrive()],
		noAnswer: [{ server: never }, async (page) => { await page.arrive(); await page.wait(10) }],
	}
	out.failures = {}
	for (const [name, [world, happen]] of Object.entries(failures)) {
		const page = await open(world)
		const covered = page.loaders.size
		await happen(page)
		const loaded = page.state()
		Object.assign(page.world, { server: () => pass, execute: () => Promise.resolve('zz-google'), ready: (callback) => callback() })
		const before = page.loaderNames.length
		const inserted = page.inserted
		const first = await page.send()
		if (page.inserted > inserted) {
			await page.arrive()
		}
		const second = await page.send()
		out.failures[name] = { covered, ...loaded, sends: [first, second], tokens: page.tokens, title: page.errors.map((error) => error[0]), text: page.errors.every((error) => error[1].length > 40 && error[2]?.displayTime >= 10000), retryLoaders: page.loaderNames.length - before, scripts: page.scripts.length, reloaded: page.inserted - inserted, prepared: page.prepared, intervals: page.intervals }
	}

	let page = await open()
	await page.arrive()
	out.fine = { ...page.state(), loaderNames: page.loaderNames, sends: await page.send(), posts: page.posts, scripts: page.inserted }

	//El script llega pasado el tope, sin que nadie haya enviado.
	page = await open()
	await page.wait(12)
	const before = page.loaderNames.length
	await page.arrive()
	out.lateScript = { ...page.state(), covers: page.loaderNames.length - before, send: await page.send(), posts: page.posts, scripts: page.inserted, prepared: page.prepared, intervals: page.intervals }

	//Con el script colgado se envía tres veces: un solo script en la página y una sola espera. Llegan los dos.
	page = await open()
	await page.wait(12)
	const [old] = page.scripts
	for (let i = 0; i < 3; i++) {
		await page.send()
	}
	out.pending = { scripts: page.scripts.length, inserted: page.inserted, notices: page.errors.length, failed: page.failed.join() }
	await page.arrive(old)
	await page.arrive()
	out.bothArrive = { ...page.state(), send: await page.send(), posts: page.posts, prepared: page.prepared, intervals: page.intervals }

	//Quien llama a execute() sin esperar a la carga la comparte: un solo script y su respuesta.
	page = await open()
	page.adapter.execute((response, success, message, token) => { out.early = [success, token] })
	await settle()
	await page.arrive()
	out.shared = { inserted: page.inserted, answer: out.early, ...page.state() }

	//El script viejo falla después de pedir el nuevo: no estropea la carga nueva.
	page = await open()
	await page.wait(12)
	const [older] = page.scripts
	await page.send()
	await page.block(older)
	await page.arrive()
	out.oldFails = { failed: page.failed.join(), send: await page.send() }

	//El servidor contesta tarde; y dos veces, la vieja después de la nueva.
	let answers = []
	const held = () => new Promise((resolve) => answers.push(resolve))
	page = await open({ server: held })
	await page.arrive()
	await page.wait(10)
	answers[0](pass)
	await settle()
	out.lateServer = { ...page.state(), send: await page.send() }
	answers = []
	page = await open({ server: held })
	await page.arrive()
	await page.wait(10)
	await page.send()
	answers[1]?.(pass)
	await settle()
	answers[0]({ status: 200, body: { verify: { success: false, token: 'zz-viejo' } } })
	await settle()
	out.oldAnswer = { ...page.state(), send: await page.send(), tokens: page.tokens }

	//Las renovaciones, una cada 2 minutos: bien, dos que no contestan, una que sale y otra más. En cada una, si se tapa.
	page = await open()
	await page.arrive()
	const renew = async (server, seconds) => {
		const from = page.loaderNames.length
		page.world.server = server
		await page.wait(seconds)
		const during = page.loaders.size
		await page.wait(119 - seconds)
		return { shown: page.loaderNames.length - from, during, ...page.state() }
	}
	await page.wait(119)
	out.renewals = [await renew(() => pass, 2), await renew(never, 2), await renew(never, 2)]
	out.renewalSend = await page.send()
	out.renewals.push(await renew(() => pass, 2), await renew(() => pass, 2))
	page.world.server = never
	await page.wait(3600)
	out.expired = { send: await page.send(), notices: page.errors.length }

	//Tras un envío bueno el token está gastado: si no hay otro, el siguiente se para aquí y lo dice.
	page = await open()
	await page.arrive()
	page.world.server = () => ({ status: 500 })
	await page.send()
	await page.sent()
	out.spent = { ...page.state(), send: await page.send(), title: page.errors[0]?.[0] }

	//Un rechazo de verdad no es un fallo, y un error de quien llama a execute() tampoco.
	page = await open({ server: () => ({ status: 200, body: { verify: { success: false, token: 'zz' } } }) })
	await page.arrive()
	out.refused = { ...page.state(), send: await page.send(), title: page.errors[0]?.[0] }
	//Y el aviso no miente: se pide otro token sin tapar la página, y el envío siguiente lleva ese. Si tampoco pasa, igual.
	page.world.server = () => ({ status: 200, body: { verify: { success: true, token: 'zz-otro' } } })
	const shownRefused = page.loaderNames.length
	out.refusedAgain = [page.posts, await page.send(), page.posts, await page.send(), page.tokens, page.loaderNames.length - shownRefused, page.errors.length]
	page = await open({ server: () => ({ status: 200, body: { verify: { success: false, token: 'zz' } } }) })
	await page.arrive()
	await page.send()
	const refusedPosts = page.posts
	await page.wait(60)
	out.refusedInsists = page.posts - refusedPosts
	page = await open()
	await page.arrive()
	process.once('unhandledRejection', (error) => { out.thrown = error })
	page.adapter.execute(() => { throw 'zz-de-quien-llama' })
	await settle()
	out.caller = page.state()

	//Lo que recibe quien solo usa el callback, y en qué orden, cuando el servidor contesta algo que no vale.
	out.answers = {}
	const oddAnswers = {
		empty: { status: 200, body: { message: 'zz', verify: [] } },
		status500: { status: 500, body: pass.body },
		noToken: { status: 200, body: { verify: { success: true } } },
		notJson: { status: 200 },
		noVerify: { status: 200, body: { message: 'zz' } },
	}
	for (const [name, answer] of Object.entries(oddAnswers)) {
		page = await open()
		await page.arrive()
		const steps = []
		page.world.server = () => answer
		page.adapter.on('failed', (e, data) => steps.push(data.reason))
		page.adapter.execute((response, success, message) => steps.push([success, message]))
		await settle()
		out.answers[name] = [steps, page.loaders.size]
	}
	//Y si esa respuesta llega pasado el tope, no hay un segundo aviso ni se pierde el estado de fallo.
	page = await open({ server: held })
	answers = []
	await page.arrive()
	await page.wait(10)
	answers[0](oddAnswers.empty)
	await settle()
	await page.send()
	out.lateInvalid = [page.failed.join(), page.errors.map((error) => error[0])]
	page = await open()
	await page.arrive()
	page.world.server = () => oddAnswers.empty
	await page.wait(121)
	out.keepsToken = [page.failed.join(), await page.send(), page.tokens]

	//La hoja de los avisos fija la duración con su variable: el aviso la pone solo si nadie la ha dado.
	page = await open()
	await page.block()
	await page.send()
	out.duration = ['', ' 4s'].map((given) => {
		const set = []
		page.sandbox.getComputedStyle = () => ({ getPropertyValue: () => given })
		page.errors[0][2].onShow?.call([{ style: { setProperty: (...values) => set.push(values) } }])
		return set
	})

	//El servicio vuelve mientras se lee el aviso: el primer reenvío sale. El colgado, además, con otra dirección cada vez.
	out.recovers = {}
	const hung = [{ check: never }, (page) => page.wait(10)]
	for (const [name, [world, happen]] of Object.entries({ ...failures, hung })) {
		const page = await open(world)
		await happen(page)
		page.world.script = ['blocked', 'empty'].includes(name) ? 'fails' : (['slow', 'hung'].includes(name) ? null : 'arrives')
		const shown = page.loaderNames.length
		const first = await page.send()
		await page.wait(12)
		Object.assign(page.world, { server: () => pass, execute: () => Promise.resolve('zz-google'), ready: (callback) => callback(), check: () => Promise.resolve({}), script: 'arrives' })
		await page.wait(11)
		const second = await page.send()
		const posts = page.posts
		await page.wait(60)
		out.recovers[name] = [first, second, page.errors.length, page.loaderNames.length - shown, page.scripts.length, new Set(page.urls).size === page.urls.length, page.posts - posts <= 1]
	}

	//Sin volver nunca: cuánto insiste, que para, que la consola no se llena y que otro envío lo vuelve a empezar.
	page = await open({ script: 'fails' })
	await page.wait(1)
	const attempts = async (seconds) => { const from = page.inserted; await page.wait(seconds); return page.inserted - from }
	out.insists = [await attempts(300)]
	await page.send()
	out.insists.push(await attempts(130), await attempts(600))
	await page.send()
	out.insists.push(await attempts(20), page.errors.length, page.warnings)
	out.addresses = page.urls.every((url) => new URL(url).searchParams.get('render') === 'zz-clave') && !page.urls[0].includes('pcs-retry')

	//Colgado del todo: no se acumulan scripts, que no se pueden cancelar.
	page = await open({ check: never })
	await page.wait(11)
	await page.send()
	await page.wait(6)
	out.hungScripts = [page.urls.length]
	await page.wait(194)
	out.hungScripts.push(page.inserted, page.urls.length)
	//Una política de contenido que prohíbe la comprobación, pero no el script.
	page = await open({ check: () => Promise.reject(new TypeError('zz')) })
	await page.wait(11)
	page.world.script = 'arrives'
	await page.send()
	out.policy = await page.send()
	//Ya salió bien: un fallo posterior no hereda la insistencia de antes.
	page.world.server = () => ({ status: 500 })
	const answered = page.posts
	await page.sent()
	await page.wait(60)
	out.stops = page.posts - answered

	//Un servidor que siempre tarda 12 s, más que el tope: los reintentos no tiran el intento que está por contestar.
	page = await open({ script: 'arrives', server: (later) => later(12, pass) })
	await page.wait(11)
	await page.send()
	await page.wait(2)
	out.slowServer = [await page.send(), page.errors.length]
	await page.wait(9)
	out.slowServer.push(await page.send())

	//Dos execute() seguidos con ese servidor, como quien envía dentro del callback y pulsa otra vez: un solo callback.
	page = await open({ script: 'arrives' })
	page.world.server = (later) => later(12, pass)
	const calls = []
	page.adapter.execute(() => calls.push('primero'))
	await page.wait(11)
	page.adapter.execute(() => calls.push('segundo'))
	await page.wait(30)
	out.twice = [calls, page.loaders.size]

	//El servicio contesta a la pregunta, pero el script nuevo se cuelga siempre: uno por intento, no dos.
	page = await open()
	await page.wait(11)
	await page.send()
	await page.wait(200)
	out.hungAfterCheck = [page.inserted]
	//Y en el intento siguiente, si la pregunta se cuelga, se repite.
	page.world.check = never
	const asked = page.urls.length
	await page.send()
	await page.wait(6)
	out.hungAfterCheck.push(page.urls.length - asked)

	//Una verificación colgada se corta: no se quedan ocupando conexiones.
	page = await open({ script: 'arrives', server: never })
	await page.wait(11)
	await page.send()
	await page.wait(200)
	out.aborted = [page.posts > 5, page.signals.every((signal) => signal.aborted)]

	//Un envío que falla: el token puede estar gastado y se pide otro. Cada respuesta del servidor lleva el suyo.
	const numbered = () => {
		let count = 0
		return () => ({ status: 200, body: { verify: { success: true, token: `zz-${++count}` } } })
	}
	const failedSend = async (server) => {
		const page = await open({ server: numbered(), script: 'arrives' })
		await page.wait(1)
		await page.send()
		page.shownBefore = page.loaderNames.length
		page.postsBefore = page.posts
		page.world.server = server || page.world.server
		return page
	}
	const summary = (page) => ({ shown: page.loaderNames.length - page.shownBefore, posts: page.posts - page.postsBefore, notices: page.errors.length, tokens: page.tokens })
	page = await failedSend()
	await page.notSent()
	await page.send()
	out.replaced = summary(page)
	//Mientras llega el nuevo: dos fallos seguidos piden uno solo, y quien reenvía lo espera.
	const other = numbered()
	other()
	page = await failedSend((later) => later(3, other()))
	await page.notSent()
	await page.notSent()
	const waiting = page.send()
	await settle()
	out.waits = [page.tokens.length]
	await page.wait(3)
	await waiting
	out.waits.push(summary(page))
	//El relevo no llega: vale el que había, sin quedarse esperando, y se insiste hasta que vuelve el servicio.
	out.notReplaced = {}
	const refusals = { status500: () => ({ status: 500 }), invalid: () => oddAnswers.empty, refused: () => ({ status: 200, body: { verify: { success: false, token: 'zz-malo' } } }), mute: never }
	for (const [name, server] of Object.entries(refusals)) {
		page = await failedSend(server)
		await page.notSent()
		await page.wait(11)
		await page.send()
		const { posts, ...rest } = summary(page)
		page.world.server = other
		await page.wait(12)
		const recovered = page.tokens.length
		await page.send()
		out.notReplaced[name] = { ...rest, tokens: page.tokens.map((token, index) => index < recovered ? token : token !== 'zz-1'), again: posts > 1 }
	}
	//Con el relevo hecho, la renovación periódica sigue como siempre.
	page = await failedSend()
	await page.notSent()
	await page.wait(121)
	out.afterReplaced = summary(page)

	//Una renovación de fondo falló y el token que había valió para enviar: el envío siguiente espera el suyo, no recibe aquel fallo.
	page = await open()
	await page.arrive()
	page.world.server = () => ({ status: 500 })
	await page.wait(121)
	const sentFirst = await page.send()
	page.world.server = (later) => later(3, pass)
	await page.sent()
	const sentSecond = [await page.send(), page.errors.length]
	await page.wait(4)
	out.oldFailure = [page.failed.join(), sentFirst, ...sentSecond, page.tokens.length, page.errors.length]

	//Quien envía antes de tiempo espera: con el token, su envío sale solo y una vez; si no llega, recibe su aviso y la página queda libre.
	page = await open()
	const early = [await page.send(), await page.send(), page.loaders.size, page.errors.length]
	await page.arrive()
	await page.wait(1)
	out.waiting = { arrives: [...early, page.resumed, page.tokens, page.loaders.size, page.errors.length] }
	const ends = {
		blocked: [{}, (page) => page.block()],
		slow: [{}, () => { }],
		noAnswer: [{ server: never }, (page) => page.arrive()],
		status500: [{ server: () => ({ status: 500 }) }, (page) => page.arrive()],
		refused: [{ server: () => ({ status: 200, body: { verify: { success: false, token: 'zz' } } }) }, (page) => page.arrive()],
	}
	for (const [name, [world, happen]] of Object.entries(ends)) {
		page = await open(world)
		await page.send()
		await happen(page)
		await page.wait(10)
		out.waiting[name] = [page.resumed, page.tokens, page.loaders.size, page.errors.length]
	}

	out.refusedTexts = []
	for (const lang of ['es', 'en']) {
		const refused = await open({ server: () => ({ status: 200, body: { verify: { success: false, token: 'zz' } } }) }, lang)
		await refused.arrive()
		await refused.send()
		out.refusedTexts.push(refused.errors[0][0])
	}
	page = await open({}, 'en')
	await page.block()
	await page.send()
	const server = await open({ server: () => ({ status: 500 }) }, 'en')
	await server.arrive()
	await server.send()
	out.english = [...page.errors[0].slice(0, 2), ...server.errors[0].slice(0, 2)]
	process.stdout.write(JSON.stringify(out))
})()
JS;
    $output = shell_exec('timeout 30 node -e ' . escapeshellarg($captchaScript) . ' ' . escapeshellarg((string) file_get_contents(basepath('statics/core/own-plugins/GoogleCaptchaV3Adapter.js'))) . ' ' . escapeshellarg((string) file_get_contents(basepath('statics/js/contact-form.js'))) . ' 2>&1');
    $out = is_string($output) ? json_decode($output, true) : null;
    $check(is_array($out), 'c0 CANARIO: node corre los dos archivos y devuelve el resultado', substr((string) $output, 0, 400));
    $out = is_array($out) ? $out : [];
    $check(($out['fine'] ?? null) === ['loaders' => 0, 'notices' => 0, 'failed' => '', 'loaderNames' => ['PREPARE-GoogleCaptchaV3Adapter'], 'sends' => true, 'posts' => 1, 'scripts' => 1], 'c1 si todo va bien: la comprobación va sin pantalla de carga (la del adaptador se retira en el acto), y el envío pasa', $json($out['fine'] ?? null));
    $notLoaded = 'No ha cargado la comprobación antirrobots';
    $notCompleted = 'No se ha podido completar la comprobación antirrobots';
    $failures = [
        'blocked' => ['el script no carga', 'load', $notLoaded, 1],
        'empty' => ['el script carga sin grecaptcha', 'load', $notLoaded, 1],
        'slow' => ['el script no llega en 10 s', 'load', $notLoaded, 1],
        'ready' => ['grecaptcha.ready() no contesta', 'ready', $notLoaded, 1],
        'throws' => ['grecaptcha.ready() lanza un error', 'ready', $notLoaded, 1],
        'rejected' => ['execute() se rechaza', 'execute', $notLoaded, 0],
        'noToken' => ['execute() no da un token', 'execute', $notLoaded, 0],
        'mute' => ['execute() no contesta', 'execute', $notLoaded, 0],
        'status500' => ['nuestro servidor da un 500', 'verify', $notCompleted, 0],
        'notJson' => ['nuestro servidor no contesta JSON', 'verify', $notCompleted, 0],
        'otherShape' => ['nuestro servidor contesta otra cosa', 'verify', $notCompleted, 0],
        'noServerToken' => ['nuestro servidor acepta sin token', 'verify', $notCompleted, 0],
        'network' => ['nuestro servidor no está', 'verify', $notCompleted, 0],
        'noAnswer' => ['nuestro servidor no contesta', 'verify', $notCompleted, 0],
    ];
    foreach ($failures as $case => [$what, $reason, $title, $reloaded]) {
        $wanted = ['covered' => 0, 'loaders' => 0, 'notices' => 0, 'failed' => $reason, 'sends' => [false, true], 'tokens' => ['zz-token'], 'title' => [$title], 'text' => true, 'retryLoaders' => 0, 'scripts' => 1, 'reloaded' => $reloaded, 'prepared' => 1, 'intervals' => 1];
        $check(($out['failures'][$case] ?? null) === $wanted, "c2 {$what}: la página queda libre y sin avisos, al enviar lo dice, y el envío siguiente sale", $json($out['failures'][$case] ?? null));
    }
    $check(($out['lateScript'] ?? null) === ['loaders' => 0, 'notices' => 0, 'failed' => 'load', 'covers' => 0, 'send' => true, 'posts' => 1, 'scripts' => 1, 'prepared' => 1, 'intervals' => 1], 'c3 el script que llega tarde deja el formulario listo, sin tapar ni avisar', $json($out['lateScript'] ?? null));
    $check(($out['pending'] ?? null) === ['scripts' => 1, 'inserted' => 2, 'notices' => 3, 'failed' => 'load'], 'c4 tres envíos con la carga pendiente: un aviso en cada uno, un solo script en la página y un solo reintento', $json($out['pending'] ?? null));
    $check(($out['bothArrive'] ?? null) === ['loaders' => 0, 'notices' => 3, 'failed' => 'load', 'send' => true, 'posts' => 1, 'prepared' => 1, 'intervals' => 1], 'c5 si al final llegan los dos scripts, cuenta una vez', $json($out['bothArrive'] ?? null));
    $check(($out['oldFailure'] ?? null) === ['verify', true, false, 0, 2, 0], 'c5d un fallo anterior que no impidió un envío no se cuenta como motivo en el siguiente: espera su token y sale', $json($out['oldFailure'] ?? null));
    $waiting = is_array($out['waiting'] ?? null) ? $out['waiting'] : [];
    $check(($waiting['arrives'] ?? null) === [false, false, 1, 0, 1, ['zz-token'], 0, 0], 'c5b quien envía antes de que haya token espera, y al llegar sale su envío, una sola vez y con él', $json($waiting['arrives'] ?? null));
    $ends = array_diff_key($waiting, ['arrives' => true]);
    $check(count($ends) === 5 && array_filter($ends, fn (mixed $end): bool => $end !== [1, [], 0, 1]) === [], 'c5c y si no llega o no pasa la prueba, recibe un aviso, no sale ningún envío y la pantalla de carga se retira', $json($ends));
    $check(($out['oldFails'] ?? null) === ['failed' => 'load', 'send' => true], 'c6 el fallo del script reemplazado no estropea la carga nueva', $json($out['oldFails'] ?? null));
    $check(($out['lateServer'] ?? null) === ['loaders' => 0, 'notices' => 0, 'failed' => 'verify', 'send' => true], 'c7 la verificación que contesta tarde también vale', $json($out['lateServer'] ?? null));
    $check(($out['oldAnswer'] ?? null) === ['loaders' => 0, 'notices' => 1, 'failed' => 'verify', 'send' => true, 'tokens' => ['zz-token']], 'c8 y una respuesta vieja no pisa a la nueva', $json($out['oldAnswer'] ?? null));
    $renewals = is_array($out['renewals'] ?? null) ? $out['renewals'] : [];
    $free = ['loaders' => 0, 'notices' => 0];
    $check(($renewals[0] ?? null) === ['shown' => 0, 'during' => 0] + $free + ['failed' => ''], 'c9 la renovación periódica va sin pantalla de carga', $json($renewals[0] ?? null));
    $check(($renewals[1] ?? null) === ['shown' => 0, 'during' => 0] + $free + ['failed' => 'verify'] && ($out['renewalSend'] ?? null) === true, 'c10 la que falla no avisa a quien escribe, y el token que hay sigue sirviendo', $json([$renewals[1] ?? null, $out['renewalSend'] ?? null]));
    $check(($renewals[2] ?? null) === ['shown' => 0, 'during' => 0] + $free + ['failed' => 'verify,verify'] && ($renewals[3]['shown'] ?? null) === 0 && ($renewals[4]['shown'] ?? null) === 0, 'c11 y así siguen tras un fallo y cuando una vuelve a salir bien', $json(array_slice($renewals, 2)));
    $check(($out['expired'] ?? null) === ['send' => false, 'notices' => 1], 'c12 si no se renueva y el servidor ya ha olvidado el token, el envío se para y lo dice', $json($out['expired'] ?? null));
    $check(($out['spent'] ?? null) === ['loaders' => 0, 'notices' => 0, 'failed' => 'verify', 'send' => false, 'title' => $notCompleted], 'c13 el token de un envío que salió no se usa otra vez', $json($out['spent'] ?? null));
    $check(($out['refused'] ?? null) === ['loaders' => 0, 'notices' => 0, 'failed' => '', 'send' => false, 'title' => 'No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.'], 'c14 no pasar la prueba no es un fallo: sigue con su mensaje', $json($out['refused'] ?? null));
    $check(($out['refusedAgain'] ?? null) === [2, false, 3, true, ['zz-otro'], 0, 2], 'c36 y al avisar pide otro token sin tapar la página: el envío siguiente lleva el nuevo', $json($out['refusedAgain'] ?? null));
    $check(($out['refusedInsists'] ?? null) === 0, 'c37 un rechazo no se reintenta solo: uno por cada envío', $json($out['refusedInsists'] ?? null));
    $texts = [lang(LANG_GROUP, 'CAPTCHA_FAIL', 'es'), lang(LANG_GROUP, 'CAPTCHA_FAIL', 'en')];
    $check($texts === ['No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.', 'The anti-robot check was not passed. Wait a few seconds and send again: what you wrote is still here.'] && ($out['refusedTexts'] ?? null) === $texts, 'c38 el servidor y el navegador lo dicen igual, en español y en inglés', $json([$texts, $out['refusedTexts'] ?? null]));
    $check(($out['caller'] ?? null) === ['loaders' => 0, 'notices' => 0, 'failed' => ''] && ($out['thrown'] ?? null) === 'zz-de-quien-llama', 'c15 un error de quien llama a execute() no se toma por un fallo, y no deja la pantalla de carga', $json([$out['caller'] ?? null, $out['thrown'] ?? null]));
    $check(($out['shared'] ?? null) === ['inserted' => 1, 'answer' => [true, 'zz-token'], 'loaders' => 0, 'notices' => 0, 'failed' => ''], 'c16 un execute() antes de que cargue el script espera a esa misma carga', $json($out['shared'] ?? null));
    $refusal = [false, 'No ha pasado la comprobación antirrobots. Espere unos segundos y vuelva a enviar: lo que ha escrito sigue aquí.'];
    $check(($out['answers'] ?? null) === ['empty' => [[$refusal, 'verify'], 0], 'status500' => [[$refusal, 'verify'], 0], 'noToken' => [[$refusal, 'verify'], 0], 'notJson' => [['verify'], 0], 'noVerify' => [['verify'], 0]], 'c17 si el servidor contesta con verify pero sin un resultado válido, el callback recibe el rechazo y después sale failed; sin verify, solo failed', $json($out['answers'] ?? null));
    $check(($out['lateInvalid'] ?? null) === ['verify', [$notCompleted]], 'c18 y si llega tarde no repite el fallo ni lo borra', $json($out['lateInvalid'] ?? null));
    $check(($out['keepsToken'] ?? null) === ['verify', true, ['zz-token']], 'c19 una renovación así no estropea el token que ya había', $json($out['keepsToken'] ?? null));
    $check(($out['duration'] ?? null) === [[['--contact-notice-duration', '12s']], []], 'c20 el aviso dura 12 s también con la hoja de los avisos, salvo que el diseño haya puesto su duración', $json($out['duration'] ?? null));
    foreach ($failures + ['hung' => ['el servicio acepta la petición y no contesta']] as $case => [$what]) {
        $check(($out['recovers'][$case] ?? null) === [false, true, 1, 0, 1, true, true], "c21 {$what}: si vuelve mientras se lee el aviso, el primer reenvío sale, sin más avisos ni pantalla de carga", $json($out['recovers'][$case] ?? null));
    }
    $insists = is_array($out['insists'] ?? null) ? $out['insists'] : [];
    $check(count($insists) === 6 && $insists[0] === 0 && $insists[1] >= 20 && $insists[1] <= 25 && $insists[2] === 0 && $insists[3] >= 3 && $insists[4] === 2 && $insists[5] === 1, 'c22 solo insiste tras un envío parado, cada 5 s y 2 minutos; otro envío lo vuelve a empezar, y la consola lo dice una vez', $json($insists));
    $check(($out['addresses'] ?? null) === true, 'c23 la primera petición lleva la dirección de siempre, y todas la clave', $json($out['addresses'] ?? null));
    $check(($out['hungScripts'][0] ?? null) === 3 && ($out['hungScripts'][1] ?? null) === 1 && ($out['hungScripts'][2] ?? 99) <= 26, 'c24 con el servicio colgado pregunta otra vez cada 5 s, y no acumula scripts', $json($out['hungScripts'] ?? null));
    $check(($out['policy'] ?? null) === true, 'c25 si la página no deja preguntar, pide el script igualmente', $json($out['policy'] ?? null));
    $check(($out['stops'] ?? null) === 1, 'c26 en cuanto sale bien deja de insistir', $json($out['stops'] ?? null));
    $check(($out['slowServer'] ?? null) === [true, 1, true], 'c27 un reintento no descarta al intento que está por contestar, ni su fallo le quita el token', $json($out['slowServer'] ?? null));
    $check(($out['aborted'] ?? null) === [true, true], 'c28 una verificación que no contesta acaba cortada', $json($out['aborted'] ?? null));
    $check(($out['twice'] ?? null) === [['segundo'], 0], 'c29 un execute() pasado de tope cede ante otro más nuevo: se llama a un solo callback', $json($out['twice'] ?? null));
    $check(($out['hungAfterCheck'][0] ?? 0) > 2 && ($out['hungAfterCheck'][0] ?? 99) <= 13 && ($out['hungAfterCheck'][1] ?? null) === 2, 'c30 si el script nuevo también se cuelga, se pide uno por intento y no dos', $json($out['hungAfterCheck'] ?? null));
    $check(($out['replaced'] ?? null) === ['shown' => 0, 'posts' => 1, 'notices' => 0, 'tokens' => ['zz-1', 'zz-2']], 'c32 tras un envío que falla se pide otro token sin tapar la página, y el reenvío lo lleva', $json($out['replaced'] ?? null));
    $check(($out['waits'] ?? null) === [1, ['shown' => 0, 'posts' => 1, 'notices' => 0, 'tokens' => ['zz-1', 'zz-2']]], 'c33 dos fallos seguidos piden uno solo, y quien reenvía antes de que llegue lo espera', $json($out['waits'] ?? null));
    foreach (['status500' => ['nuestro servidor da un 500', true], 'invalid' => ['nuestro servidor contesta otra cosa', true], 'mute' => ['nuestro servidor no contesta', true], 'refused' => ['no pasa la prueba', false]] as $case => [$what, $again]) {
        $check(($out['notReplaced'][$case] ?? null) === ['shown' => 0, 'notices' => 0, 'tokens' => ['zz-1', 'zz-1', $again], 'again' => $again], "c34 si el token nuevo no llega ({$what}), el reenvío lleva el que había" . ($again ? ', y se insiste hasta tener otro' : ''), $json($out['notReplaced'][$case] ?? null));
    }
    $check(($out['afterReplaced'] ?? null) === ['shown' => 0, 'posts' => 2, 'notices' => 0, 'tokens' => ['zz-1']], 'c35 y la renovación periódica sigue, sin tapar la página', $json($out['afterReplaced'] ?? null));
    $english = is_array($out['english'] ?? null) ? $out['english'] : [];
    $check(count($english) === 4 && str_starts_with($english[0], 'The anti-robot check did not load') && str_contains($english[1], 'ad blocker') && str_starts_with($english[2], 'The anti-robot check could not') && str_starts_with($english[3], 'The server did not answer'), 'c31 los dos avisos tienen su inglés', $json($english));
    echoTerminal(' ');

    echoTerminal('[4/5] La hoja de los avisos');
    $cssFile = basepath('statics/css/contact-notices.css');
    $css = is_file($cssFile) ? (string) file_get_contents($cssFile) : '';
    $check($css !== '', 'h0 está compilada (gulp sass)', $cssFile);
    $css = (string) preg_replace(['#/\*.*?\*/#s', '/@keyframes\s+[\w-]+\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/'], '', $css);
    $selectors = [];
    //RETORNO-IGNORADO: sin coincidencias, h1 cae por no encontrar ningún selector.
    preg_match_all('/([^{};]+)\{(?=[^{}]*\})/', $css, $selectorMatches);
    foreach ($selectorMatches[1] as $group) {
        array_push($selectors, ...array_map(trim(...), explode(',', $group)));
    }
    $strays = array_values(array_filter($selectors, fn(string $selector): bool => preg_match('/^(html\[data-theme=["\']?(dark|auto)["\']?\] )?\.ui\.toast-container( |$)/', $selector) !== 1));
    $check(count($selectors) > 15 && $strays === [], 'h1 solo toca el contenedor de avisos y lo de dentro (' . count($selectors) . ' selectores)', $json($strays));
    $check(!str_contains($css, '@import') && !str_contains($css, 'url(') && !str_contains($css, 'font-family'), 'h2 no trae otra hoja, ni archivos, ni fuentes');
    $check(preg_match('/\.ui\.toast-container\{[^}]*position:fixed;[^}]*pointer-events:none/', $css) === 1, 'h3 es fija y, vacía, no tapa los clics de su esquina');
    $closes = array_filter(['wait' => '/\.wait\.progressing\{[^}]*animation:contact-notice-fade [^}]*!important/', 'in' => '/\.scale\.in\{[^}]*animation-name:contact-notice-in\s*!important/', 'out' => '/\.scale\.out\{[^}]*animation-name:contact-notice-fade\s*!important/', 'reduced' => '/prefers-reduced-motion[^{]*\{[^{]*\.scale\.in\{[^}]*animation-name:contact-notice-fade\s*!important/'], fn (string $pattern): bool => preg_match($pattern, $css) !== 1);
    $check($closes === [], 'h4 la espera, la entrada y la salida del aviso llevan su animación con !important: sin una de ellas, un diseño que apague las suyas lo deja fijo', 'faltan: ' . implode(', ', array_keys($closes)));
    $luminance = function (string $hex): float {
        $channels = array_map(fn(string $pair): float => hexdec($pair) / 255, str_split(ltrim($hex, '#'), 2));
        $linear = array_map(fn(float $c): float => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, $channels);
        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    };
    $contrast = function (string $a, string $b) use ($luminance): float {
        $pair = [$luminance($a), $luminance($b)];
        return (max($pair) + 0.05) / (min($pair) + 0.05);
    };
    $themes = ['claro' => '/(?:^|\})\.ui\.toast-container\{([^}]*)\}/', 'oscuro' => '/html\[data-theme=["\']?dark["\']?\] \.ui\.toast-container\{([^}]*)\}/', 'automático' => '/html\[data-theme=["\']?auto["\']?\] \.ui\.toast-container\{([^}]*)\}/'];
    foreach ($themes as $theme => $pattern) {
        $colors = [];
        if (preg_match($pattern, $css, $block) === 1 && (int) preg_match_all('/--_notice-(\w+):\s*(#[0-9a-f]{6})/i', $block[1], $colorMatches) > 0) {
            $colors = array_combine($colorMatches[1], $colorMatches[2]);
        }
        $background = $colors['background'] ?? '#000000';
        $ratios = [];
        foreach (['color', 'error', 'success', 'neutral'] as $colorName) {
            $ratios[$colorName] = isset($colors[$colorName]) ? round($contrast($colors[$colorName], $background), 2) : 0.0;
        }
        $check(min($ratios) >= 4.5, "h5 {$theme}: el texto y los colores de cada tipo dan 4,5 o más sobre el fondo", $json($ratios));
    }
    echoTerminal(' ');

    echoTerminal('[5/5] La página de contacto, en el navegador');
    //La de la instalación local o, con PCSPHP_WALK_BASE, otra (la de un sitio por marcas). Google, la verificación y el envío los contesta
    //la propia prueba: no sale ningún correo ni llega nada al servidor.
    $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
    if ($base === '') {
        $matrixPath = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/permissions-matrix.json';
        $matrix = is_file($matrixPath) ? json_decode((string) file_get_contents($matrixPath), true) : null;
        $base = is_array($matrix) ? (string) ($matrix['medido']['base'] ?? '') : '';
    }
    $module = dirname(rtrim(basepath(''), '/\\')) . '/node_modules/puppeteer-core';
    $chrome = (string) getenv('CHROME');
    foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge'] as $name) {
            $chrome = $chrome === '' && @is_executable("{$directory}/{$name}") ? "{$directory}/{$name}" : $chrome;
        }
    }
    $skipped = 0;
    if ($base === '' || $chrome === '' || !is_dir($module)) {
        $skipped++;
        echoTerminal("   \e[33m[OMITIDA]\e[39m hace falta una base con la que pedir, node_modules/puppeteer-core y Chrome, Chromium o Edge.");
    } else {
        $browserScript = <<<'JS'
const [module_, chrome, url, profile] = process.argv.slice(2)
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const run = async () => {
	const browser = await require(module_).launch({ executablePath: chrome, headless: true, userDataDir: profile, acceptInsecureCerts: true, args: ['--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu'], defaultViewport: { width: 390, height: 844 } })
	const out = {}
	const visit = async (world) => {
		const page = await browser.newPage()
		page.sent = []
		await page.setRequestInterception(true)
		page.on('request', async (r) => {
			const answer = (contentType, body) => r.respond({ status: 200, contentType, headers: { 'Access-Control-Allow-Origin': '*' }, body }).catch(() => { })
			if (r.url().includes('/recaptcha/api.js')) {
				await sleep(300)
				return world.blocked ? r.abort().catch(() => { }) : answer('application/javascript', 'window.grecaptcha = { ready: (callback) => callback(), execute: () => Promise.resolve("zz-google") }')
			}
			if (r.url().includes('recaptcha-verify')) {
				await sleep(world.delay || 0)
				return answer('application/json', JSON.stringify({ verify: { success: true, token: 'zz-token' } }))
			}
			if (r.method() === 'POST' && /\/contact\//.test(r.url())) {
				page.names = (page.names || []).concat(/name="name"\r\n\r\n([^\r]*)/.exec(r.postData() || '')?.[1] ?? '')
				page.sent.push(/name="tokenCaptcha"\r\n\r\n([^\r]*)/.exec(r.postData() || '')?.[1] ?? '')
				return answer('application/json', JSON.stringify({ success: false, name: 'ZZ envío', message: 'ZZ no salió ' + page.sent.length }))
			}
			return r.url().startsWith(new URL(url).origin) || r.url().startsWith('data:') ? r.continue().catch(() => { }) : r.abort().catch(() => { })
		})
		//Lo que de verdad tapa el centro de la ventana, mirado en cada fotograma.
		await page.evaluateOnNewDocument(() => {
			window.zzCovered = []
			const look = () => {
				const on = document.elementFromPoint(innerWidth / 2, innerHeight / 2)
				const loader = on && on.closest('generic-loader-element')
				if (loader && /captcha/i.test(loader.dataset.name)) { window.zzCovered.push(loader.dataset.name) }
				requestAnimationFrame(look)
			}
			requestAnimationFrame(look)
		})
		if (world.two) {
			await page.evaluateOnNewDocument(() => addEventListener('DOMContentLoaded', () => {
				const copy = document.querySelector('[contact-form]').cloneNode(true)
				copy.id = 'zz-second'
				document.body.append(copy)
			}))
		}
		await page.goto(url, { waitUntil: 'load' })
		return page
	}
	const covered = (page) => page.evaluate(() => document.elementFromPoint(innerWidth / 2, innerHeight / 2)?.closest('generic-loader-element') !== null)
	const notices = (page) => page.evaluate(() => Array.from(document.querySelectorAll('.toast-container .toast-box')).map((box) => box.textContent.replace(/\s+/g, ' ').trim()))
	const fill = (page) => page.evaluate(() => document.querySelectorAll('[contact-form] input:not([type=hidden]):not([type=checkbox]), [contact-form] textarea').forEach((field) => { field.value = field.name === 'email' ? 'zz@example.com' : 'ZZ' }))
	const send = (page) => page.evaluate(() => document.querySelector('[contact-form] [type=submit]').click())

	let page = await visit({ delay: 900 })
	await sleep(1500)
	out.quiet = await page.evaluate(() => window.zzCovered)
	out.ownForm = await page.evaluate(() => document.querySelectorAll('[contact-form]').length)

	await send(page); await sleep(400)
	out.invalid = [(await notices(page)).length]
	await send(page); await send(page); await sleep(900)
	out.invalid.push((await notices(page)).length)
	//Un aviso de otra cosa de la página no es de este formulario.
	await page.evaluate(() => errorMessage('ZZ de otro', 'ZZ')); await sleep(300)
	await fill(page); await send(page); await sleep(900)
	out.failed = [await notices(page)]
	await send(page); await sleep(900); await send(page); await sleep(900)
	out.failed.push(await notices(page))
	out.tokens = page.sent
	await page.close()

	page = await visit({ delay: 1500 })
	await fill(page); await send(page); await sleep(700)
	out.early = [await covered(page), page.sent.length, (await notices(page)).length]
	await sleep(2200)
	out.early.push(page.sent, await covered(page))
	await page.close()

	//Dos formularios, el de la página sin rellenar y el del pie: solo sale, solo se vacía y solo se avisa del que se envió.
	page = await visit({ delay: 1500, two: true })
	await page.evaluate(() => document.querySelectorAll('#zz-second input:not([type=hidden]):not([type=checkbox]), #zz-second textarea').forEach((field) => { field.value = field.name === 'email' ? 'zz@example.com' : 'ZZ pie' }))
	await page.evaluate(() => document.querySelector('#zz-second [type=submit]').click()); await sleep(3000)
	out.two = [page.names || [], await notices(page)]
	await send(page); await sleep(400)
	out.two.push((await notices(page)).filter((text) => text.includes('ZZ no salió')).length)
	await page.close()

	page = await visit({ blocked: true })
	await fill(page); await send(page); await sleep(1200)
	out.blocked = [await covered(page), page.sent, await notices(page)]
	await send(page); await sleep(900); await send(page); await sleep(900)
	out.blocked.push((await notices(page)).length)
	await browser.close()
	process.stdout.write(JSON.stringify(out))
}
run().then(() => process.exit(0), (e) => { process.stdout.write(JSON.stringify({ error: String(e && e.stack || e) })); process.exit(1) })
JS;
        $folder = rtrim(sys_get_temp_dir(), '/') . '/zz-contact-' . getmypid() . '-' . bin2hex(random_bytes(3));
        \PiecesPHP\PublicSite\SiteImporter::write("{$folder}/run.js", $browserScript);
        $output = (string) shell_exec('timeout -k 5 120 node ' . implode(' ', array_map(escapeshellarg(...), ["{$folder}/run.js", $module, $chrome, rtrim($base, '/') . '/contact/', "{$folder}/profile"])) . ' 2>/dev/null');
        $out = json_decode($output, true);
        $out = is_array($out) ? $out : ['error' => mb_substr($output, 0, 400)];
        $check(($out['ownForm'] ?? null) === 1, 'n0 CANARIO: el navegador abre la página con su formulario', $json($out));
        $check(($out['quiet'] ?? null) === [], 'n1 la pantalla de carga no tapa la página en ningún fotograma mientras se comprueba reCAPTCHA', $json($out['quiet'] ?? null));
        $invalid = is_array($out['invalid'] ?? null) ? $out['invalid'] : [];
        $check(($invalid[0] ?? 0) >= 3 && ($invalid[1] ?? null) === $invalid[0], 'n2 los avisos de los campos de un intento salen juntos, y los del siguiente los sustituyen', $json($invalid));
        $sent = is_array($out['failed'] ?? null) ? $out['failed'] : [[], []];
        $check(count($sent[0]) === 2 && str_contains($sent[0][0], 'ZZ de otro') && str_contains($sent[0][1], 'ZZ no salió 1'), 'n3 al enviar se quitan los de este formulario, y el aviso de otra cosa de la página se queda', $json($sent[0]));
        $check(count(array_filter($sent[1], fn (string $text): bool => str_contains($text, 'ZZ no salió'))) === 1 && str_contains((string) end($sent[1]), 'ZZ no salió 3') && ($out['tokens'] ?? null) === ['zz-token', 'zz-token', 'zz-token'], 'n4 tras tres envíos fallidos queda el último aviso; cada envío, con su token', $json([$sent[1], $out['tokens'] ?? null]));
        $check(($out['early'] ?? null) === [true, 0, 0, ['zz-token'], false], 'n5 quien envía antes de que acabe la comprobación espera con la pantalla de carga, sin error; su envío sale una vez, con token, y la página queda libre', $json($out['early'] ?? null));
        $two = is_array($out['two'] ?? null) ? $out['two'] : [[], []];
        $check($two[0] === ['ZZ pie'] && count($two[1]) === 1, 'n5b con dos formularios, al llegar el token sale solo el que se envió', $json($two));
        $check(($two[2] ?? null) === 1, 'n5c y los avisos de uno no quitan los del otro', $json($two));
        $blocked = is_array($out['blocked'] ?? null) ? $out['blocked'] : [];
        $check(($blocked[0] ?? null) === false && ($blocked[1] ?? null) === [] && count($blocked[2] ?? []) === 1 && ($blocked[3] ?? null) === 1, 'n6 si reCAPTCHA no carga, recibe su aviso, uno aunque insista; no sale nada y la página queda libre', $json($blocked));
        $left = \PiecesPHP\PublicSite\SiteImporter::removeTree($folder);
        $check($left === 0, 'n7 el temporal se borró', "{$left} sin borrar");
    }
    echoTerminal(' ');

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los avisos del formulario de contacto: el campo que falta, por su nombre; el correo mal escrito; el foco, al primero; el captcha que no carga; y su hoja de estilos, que solo toca los avisos.')->setEffects([CliActions::EFFECT_FILES])->register();
