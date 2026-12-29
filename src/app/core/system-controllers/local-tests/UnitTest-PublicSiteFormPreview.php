<?php

//El envío simulado de <pcs-form> en la vista previa del diseñador: valida y avisa como el sitio servido, sin peticiones, y su
//hoja es la del sitio. pcs.js corre con node en un DOM simulado.
//@areas nucleo

use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\SiteExporter;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:public-site/form-preview', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteFormPreview] El envío simulado de un formulario en la vista previa\e[39m");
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
    $dump = fn (mixed $value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $repository = dirname(rtrim(basepath(), '/'));
    $kit = DesignerKit::KIT_DIRECTORY;

    echoTerminal('[1/3] La hoja del kit es la del sitio');
    //Las huellas de la cabecera no piden compilar nada; con Sass en node_modules, además se compila y se compara de verdad.
    $sourceFile = basepath('statics/sass/contact-notices.scss');
    $copyFile = "{$kit}/pcs/contact-notices.css";
    $fingerprint = fn (string $text): string => substr(hash('sha256', $text), 0, 16);
    [$header, $body] = explode("\n", (string) file_get_contents($copyFile), 2) + ['', ''];
    //RETORNO-IGNORADO: sin las huellas, h1 y h2 caen.
    preg_match('/Origen ([0-9a-f]{16}), copia ([0-9a-f]{16})\. \*\/$/', $header, $stamp);
    $source = (string) file_get_contents($sourceFile);
    $howTo = 'compila contact-notices.scss con estilo expanded, ponlo en kit/pcs/contact-notices.css bajo su cabecera, pásale bin/formatear y escribe en ella: Origen ' . $fingerprint($source) . ', copia <las 16 primeras cifras del sha256 de lo que va tras la primera línea>';
    $check(($stamp[1] ?? '') === $fingerprint($source), 'h1 la copia se hizo desde el contact-notices.scss de hoy', $howTo);
    $check(($stamp[2] ?? '') === $fingerprint($body), 'h2 y nadie la cambió a mano', $howTo);
    if (is_dir("{$repository}/node_modules/sass")) {
        $script = 'const s=require(process.argv[1]),f=require("fs");process.stdout.write(JSON.stringify([s.compile(process.argv[2],{style:"compressed"}).css,s.compileString(f.readFileSync(process.argv[3],"utf8"),{syntax:"css",style:"compressed"}).css]))';
        $compiled = json_decode((string) shell_exec('node -e ' . escapeshellarg($script) . ' ' . escapeshellarg("{$repository}/node_modules/sass") . ' ' . escapeshellarg($sourceFile) . ' ' . escapeshellarg($copyFile) . ' 2>/dev/null'), true);
        $check(is_array($compiled) && strlen((string) $compiled[0]) > 1000 && $compiled[0] === $compiled[1], 'h3 compiladas las dos ahora con Sass, dicen lo mismo', $howTo);
    } else {
        echoTerminal("   \e[33m[OMITIDA]\e[39m h3: sin node_modules/sass no se puede compilar; la paridad la sostienen h1 y h2.");
    }
    echoTerminal(' ');

    echoTerminal('[2/3] La validación, los avisos y el envío (pcs.js)');
    $preview = (string) file_get_contents("{$kit}/pcs/pcs.js");
    $start = strpos($preview, "\n\t//──── El envío simulado de <pcs-form>");
    $end = strpos($preview, "\n\t//Las marcas que quedan dentro de unos nodos");
    $code = $start !== false && $end !== false ? substr($preview, $start, $end - $start) : '';
    foreach (['copyAttributes', 'moveChildren'] as $function) {
        $code .= preg_match("/\n\tfunction {$function}\(.*?\n\t\}\n/s", $preview, $match) === 1 ? $match[0] : '';
    }
    $script = <<<'JS'
let input = ''
process.stdin.on('data', (d) => input += d).on('end', () => {
	class El {
		constructor(name) { this.localName = name; this.nodes = []; this.attrs = {}; this.on = {}; this.className = ''; this.parentElement = null; this.style = { setProperty() { } } }
		get attributes() { return Object.entries(this.attrs).map(([name, value]) => ({ name, value })) }
		get firstChild() { return this.nodes[0] || null }
		get children() { return this.nodes.filter((node) => node instanceof El) }
		get textContent() { return this.nodes.map((node) => node instanceof El ? node.textContent : node.text).join('') }
		set textContent(text) { this.nodes = [{ text }] }
		get all() { return this.children.flatMap((child) => [child, ...child.all]) }
		get elements() { return this.all.filter((field) => field.name) }
		get classList() {
			const list = () => this.className.split(' ').filter(Boolean)
			return { add: (...names) => { this.className = [...new Set([...list(), ...names])].join(' ') }, remove: (...names) => { this.className = list().filter((name) => !names.includes(name)).join(' ') } }
		}
		getAttribute(name) { return name in this.attrs ? this.attrs[name] : null }
		setAttribute(name, value) { this.attrs[name] = value }
		insertBefore(node, before) { this.nodes.splice(before ? this.nodes.indexOf(before) : this.nodes.length, 0, node); if (node.parentElement) node.parentElement.nodes = node.parentElement.nodes.filter((other) => other !== node); node.parentElement = this; return node }
		appendChild(node) { return this.insertBefore(node, null) }
		remove() { this.parentElement.nodes = this.parentElement.nodes.filter((node) => node !== this); this.parentElement = null }
		replaceWith(node) { this.parentElement.insertBefore(node, this); this.remove() }
		cloneNode() { const copy = new El(this.localName); this.nodes.forEach((node) => copy.appendChild(node instanceof El ? node.cloneNode() : { text: node.text })); return copy }
		querySelectorAll(selector) { return this.all.filter((node) => selector.split(', ').includes(node.localName)) }
		querySelector(selector) { return this.querySelectorAll(selector)[0] || null }
		addEventListener(type, listener) { (this.on[type] = this.on[type] || []).push(listener) }
		fire(type, target) { let prevented = false; (this.on[type] || []).forEach((listener) => listener({ target: target || this, preventDefault: () => { prevented = true } })); return prevented }
	}
	const { code } = JSON.parse(input)
	const page = (action, search, values, animationName) => {
		const doc = new El('document')
		doc.head = doc.appendChild(new El('head'))
		doc.body = doc.appendChild(new El('body'))
		doc.head.appendChild(new El('zz-design'))
		//La validez de un <input type="email">: la regla del navegador, resumida, y su pattern; de otro tipo, válido siempre.
		doc.createElement = (name) => Object.defineProperty(new El(name), 'validity', { get() { return { valid: this.type !== 'email' || this.value === '' || (/^[^\s@]+@[^\s@.]+(\.[^\s@.]+)*$/.test(this.value.trim()) && (!this.pattern || new RegExp('^(?:' + this.pattern + ')$').test(this.value.trim()))) } } })
		doc.createTextNode = (text) => ({ text })
		doc.querySelector = () => doc.body.children.find((child) => child.className.includes('toast-container')) || null
		const mark = doc.body.appendChild(new El('pcs-form'))
		mark.attrs = { action, class: 'zz-form' }
		const fields = {}
		for (const [name, value] of Object.entries(values)) {
			//El de message va dentro de su etiqueta, con su texto inicial; el de email no tiene la suya (sin for): se busca en su caja.
			const label = new El('label')
			const field = new El(name === 'message' ? 'textarea' : 'input')
			Object.assign(field, { name, value, validationMessage: 'zz-falta', labels: name === 'email' ? [] : [label], focus() { doc.activeElement = this } })
			label.appendChild({ text: ` Tu ${name} ` })
			const box = mark.appendChild(new El('div'))
			box.appendChild(label)
			;(name === 'message' ? label : box).appendChild(field)
			field.appendChild({ text: 'zz-inicial' })
			fields[name] = field
		}
		const timers = []
		const toasts = []
		const window = { location: { search }, getComputedStyle: () => ({ animationName }) }
		class FormData { constructor(form) { this.form = form } get(name) { const field = this.form.elements.find((one) => one.name === name); return field ? field.value : null } }
		const render = new Function('document', 'window', 'FormData', 'setTimeout', 'siteUrl', 'showToast', code + ';return renderForm')(doc, window, FormData, (callback, time) => timers.push([callback, time]), (path) => 'site/' + path, (text) => toasts.push(text))
		const form = render(mark).nodes[0]
		form.resets = 0
		form.reset = () => { form.resets++ }
		const boxes = () => doc.querySelector() ? doc.querySelector().children : []
		const notices = () => boxes().map((box) => { const toast = box.children[0]; const [header, message] = toast.children.find((child) => child.className === 'content').children; return [toast.className.split(' ')[0], toast.attrs.role, header.textContent, message.nodes.map((node) => node instanceof El ? '|' : node.text).join('')] })
		return { doc, form, fields, timers, toasts, boxes, notices }
	}
	const full = { name: 'Ana', email: 'a@b.co', message: 'Hola' }
	const out = {}
	let p = page('contact', '', full, 'x')
	out.head = p.doc.head.children.map((child) => child.href || child.localName)
	out.form = [p.form.attrs, p.form.className]
	out.prevented = ['name', 'email', 'message'].map((name) => p.form.fire('invalid', p.fields[name]))
	out.invalid = p.notices()
	out.focus = p.doc.activeElement.name
	const send = (action, search, values) => { const one = page(action, search, values, 'x'); const prevented = one.form.fire('submit'); return [prevented, one.notices(), one.form.resets, one.doc.activeElement ? one.doc.activeElement.name : null] }
	out.success = send('contact', '', full)
	out.error = send('contact', '?a=1&pcs-form=error', full)
	out.other = [send('zz-boletin', '', { correo: ' ' }), send('zz-boletin', '?pcs-form=error', { correo: 'x' })]
	out.blank = send('contact', '', { ...full, message: ' \n ' })
	out.email = ['ana', 'ana@@b.co', ' a@b.co '].map((email) => send('contact', '', { ...full, email }))
	out.emailTyped = ['ana@casa', 'ana@casa.co'].map((email) => { const one = page('contact', '', { ...full, email }, 'x'); one.fields.email.type = 'email'; one.form.fire('submit'); return [one.notices()[0][0], one.doc.activeElement ? one.doc.activeElement.name : null] })
	out.emailBlank = send('contact', '', { ...full, email: 'ana', message: ' ' })
	out.emailOther = send('zz-boletin', '', { email: 'ana' })
	out.missing = send('contact', '?pcs-form=error', { email: ' ' })
	p = page('contact', '', full, 'x')
	p.form.fire('submit')
	const box = p.boxes()[0]
	const toast = box.children[0]
	out.markup = [p.doc.querySelector().className, box.className, toast.className, toast.children.map((child) => [child.localName, child.className, child.children.map((inner) => inner.className)])]
	box.fire('animationend', box)
	out.shown = box.className
	box.fire('animationend', toast.children[2])
	out.leaving = box.className
	box.fire('animationend', box)
	out.gone = p.boxes().length
	p = page('contact', '', full, 'none')
	p.form.fire('submit')
	for (let turn = 0; turn < 2; turn++) p.timers.splice(0).forEach(([callback]) => callback())
	out.still = p.boxes().length
	p = page('contact', '', full, 'x')
	p.doc.head.children[0].fire('error')
	p.form.fire('submit')
	out.sheetless = [p.toasts, p.boxes().length]
	process.stdout.write(JSON.stringify(out))
})
JS;
    $process = proc_open(['node', '-e', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $output = '';
    if (is_resource($process)) {
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y f0 cae.
        fwrite($pipes[0], (string) json_encode(['code' => $code], JSON_UNESCAPED_UNICODE));
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y f0 cae.
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        //RETORNO-IGNORADO: si node falla, la salida no es JSON y f0 cae.
        proc_close($process);
    }
    $out = json_decode($output, true);
    $check(is_array($out), 'f0 CANARIO: node corre el formulario de pcs.js y devuelve el resultado', substr($output, 0, 600));
    $out = is_array($out) ? $out : [];
    $get = fn (string $key): mixed => $out[$key] ?? null;
    $line = '|Vista previa: no se envió a nadie.';
    $check($get('head') === ['site/.pcs/contact-notices.css', 'zz-design'], 'f1 la hoja llega sola y delante de la del diseño', $dump($get('head')));
    $check($get('invalid') === [['error', 'alert', 'Tu name: zz-falta', ''], ['error', 'alert', 'Tu email: zz-falta', ''], ['error', 'alert', 'Tu message: zz-falta', '']], 'f2 un aviso por campo inválido, con su nombre, también con el campo dentro de su etiqueta', $dump($get('invalid')));
    $check($get('prevented') === [true, true, true] && $get('focus') === 'name', 'f3 sin el globo del navegador, y el foco se queda en el primero', $dump([$get('prevented'), $get('focus')]));
    $check($get('success') === [true, [['success', 'alert', 'Mensaje', 'El mensaje ha sido enviado.' . $line]], 1, null], 'f4 si todo vale: el aviso de éxito, que dice que es una vista previa, y el formulario se vacía', $dump($get('success')));
    $unknown = 'Ha ocurrido un error desconocido, intente más tarde.';
    $check($get('error') === [true, [['error', 'alert', 'Mensaje', $unknown . $line]], 0, null], 'f5 con ?pcs-form=error: el de error, y lo escrito se queda', $dump($get('error')));
    $check($get('other') === [[true, [['success', 'alert', 'Formulario', 'El formulario ha sido enviado.' . $line]], 1, null], [true, [['error', 'alert', 'Formulario', $unknown . $line]], 0, null]], 'f6 otra acción también avisa, sin los campos ni los textos de Contacto', $dump($get('other')));
    $check($get('blank') === [true, [['error', 'alert', 'Mensaje', 'Falta un campo obligatorio: Mensaje.' . $line]], 0, 'message'], 'f7 un campo de Contacto con solo espacios: el mensaje del servidor, el foco en él y nada se borra', $dump($get('blank')));
    $check($get('missing') === [true, [['error', 'alert', 'Mensaje', 'Faltan campos obligatorios: Nombre, Correo electrónico, Mensaje.' . $line]], 0, 'email'], 'f8 y los que el formulario ni trae, también: todos en un solo aviso', $dump($get('missing')));
    $badEmail = [true, [['error', 'alert', 'Mensaje', 'El correo electrónico no es válido.' . $line]], 0, 'email'];
    $check($get('email') === [$badEmail, $badEmail, $get('success')], 'f8b un correo mal escrito, aunque el campo no sea type="email": el aviso del servidor, el foco en él y nada se borra; con espacios alrededor, vale', $dump($get('email')));
    $pattern = fn (string $file): string => preg_match("/probe\.pattern = '([^']+)'\s+(?:\/\/[^\n]*\s+)*probe\.value = ([^\n]+)/", (string) file_get_contents($file), $match) === 1 ? $match[1] . ' | ' . $match[2] : "sin pattern en {$file}";
    $check($get('emailTyped') === [['error', 'email'], ['success', null]] && $pattern("{$kit}/pcs/pcs.js") === $pattern(basepath('statics/js/contact-form.js')), 'f8d un dominio sin punto (ana@casa), que un type="email" da por bueno, tampoco vale: lo rechaza el servidor; con el mismo patrón y el mismo valor que el sitio', $dump([$get('emailTyped'), $pattern("{$kit}/pcs/pcs.js")]));
    $check($get('emailBlank') === [true, [['error', 'alert', 'Mensaje', 'Falta un campo obligatorio: Mensaje.' . $line]], 0, 'message'] && ($get('emailOther')[1][0][0] ?? null) === 'success', 'f8c primero lo que falta; y de otra acción no se juzga el correo', $dump([$get('emailBlank'), $get('emailOther')]));
    $check($get('leaving') === 'floating toast-box compact transition visible animating scale out' && $get('gone') === 0, 'f9 el aviso se va al acabar su espera y su salida', $dump([$get('shown'), $get('leaving'), $get('gone')]));
    $check($get('still') === 0, 'f10 y también si el diseño lo deja sin animaciones', $dump($get('still')));
    $check($get('sheetless') === [['Mensaje El mensaje ha sido enviado. Vista previa: no se envió a nadie.'], 0], 'f11 sin la hoja, el aviso sale igual, en su caja de siempre', $dump($get('sheetless')));
    $check($code !== '' && preg_match('/\bfetch\b|XMLHttpRequest|sendBeacon|\.submit\(|jquery|\$\(/i', $code) !== 1, 'f12 no pide nada ni usa jQuery');

    //El marcado y los textos salen de quien los pone en el sitio: si cambian allí, la vista previa deja de parecerse.
    $toastJs = (string) file_get_contents(basepath('statics/plugins/fomantic-piecesphp/components/toast.js'));
    $classNames = (string) strstr($toastJs, "className: {\n");
    $piece = fn (string $key): string => preg_match("/^\s+{$key}: '([^']*)',$/m", $classNames, $match) === 1 ? $match[1] : "sin {$key}";
    $markup = [
        'top right ' . $piece('container'),
        $piece('box') . ' compact transition visible animating scale in',
        'success ' . $piece('toast') . ' compact visible',
        [['i', $piece('success') . ' ' . $piece('icon'), []], ['div', $piece('content'), ['ui header', $piece('message')]], ['span', 'wait ' . $piece('progressing') . ' ' . $piece('pausable'), []]],
    ];
    $check($get('markup') === $markup && $piece('title') === 'ui header' && str_contains($preview, "'checkmark' : '" . $piece('error') . "'"), 'f13 el marcado es el del complemento de avisos del sitio', $dump([$get('markup'), $markup]));
    $controller = (string) file_get_contents(basepath('app/controller/ContactFormsController.php'));
    $texts = ["'El mensaje ha sido enviado.'", "'El correo electrónico no es válido.'", "'{$unknown}'", "'Falta un campo obligatorio: %FIELDS%.'", "'Faltan campos obligatorios: %FIELDS%.'", "'name' => __(LANG_GROUP, 'Nombre')", "'email' => __(LANG_GROUP, 'Correo electrónico')", "'message' => __(LANG_GROUP, 'Mensaje')", "new ResultOperations([], __(LANG_GROUP, 'Mensaje'))"];
    $absent = array_values(array_filter($texts, fn (string $text): bool => !str_contains($controller, $text)));
    $check($absent === [], 'f14 los textos de Contacto son los de su controlador', $dump($absent));
    echoTerminal(' ');

    echoTerminal('[3/3] El paquete');
    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-form-' . getmypid() . '-' . bin2hex(random_bytes(3));
    try {
        SiteImporter::write("{$root}/repo/files/design/PROJECT.md", "# ZZ\n\n## Pendientes conocidos\n\nNinguno.\n");
        SiteImporter::ensureDirectory("{$root}/out");
        $export = (new SiteExporter('zz-form', "{$root}/out/paquete", false, null, "{$root}/view", "{$root}/statics", repositoryRoot: "{$root}/repo"))->export();
        $manifest = json_decode((string) @file_get_contents("{$root}/out/paquete/pcs.json"), true);
        $protected = is_array($manifest) ? ($manifest['protected'] ?? []) : [];
        $check($export['ok'] && ($protected['site/.pcs/contact-notices.css'] ?? null) === hash_file('sha256', $copyFile) && @hash_file('sha256', "{$root}/out/paquete/site/.pcs/contact-notices.css") === hash_file('sha256', $copyFile), 'k1 la hoja viaja en el paquete, igual, y queda en protected', $dump([$export['problems'], $protected]));
    } catch (\Throwable $e) {
        $check(false, 'x9 la exportación terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }
    echoTerminal(' ');

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El envío simulado de <pcs-form> en la vista previa: valida y avisa como el sitio servido, sin peticiones, con la misma hoja.')->setEffects([CliActions::EFFECT_NONE])->register();
