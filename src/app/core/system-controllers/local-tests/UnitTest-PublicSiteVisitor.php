<?php

//Lo que nota un visitante de una lista del sitio por marcas, con un navegador de verdad: en el sitio (SiteRenderer y SiteLists::data())
//y en la vista previa. Sin Node, puppeteer-core o navegador se dice qué se omite.
//@areas nucleo

use PiecesPHP\Core\Config;
use PiecesPHP\PublicSite\DesignerKit;
use PiecesPHP\PublicSite\MarkContext;
use PiecesPHP\PublicSite\MarkRules;
use PiecesPHP\PublicSite\ResourceContract;
use PiecesPHP\PublicSite\ResourceRegistry;
use PiecesPHP\PublicSite\SiteImporter;
use PiecesPHP\PublicSite\SiteLists;
use PiecesPHP\PublicSite\SiteRenderer;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/public-site-visitor', function ($args) {

    echoTerminal("\e[33m[TEST:PublicSiteVisitor] Las listas del sitio, en el navegador: volver, oír, el foco y sin JavaScript\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $skipped = 0;
    $check = function (bool $condition, string $name, mixed $detail = '') use (&$passed, &$failed): void {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            $text = is_string($detail) ? $detail : (string) json_encode($detail, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($text !== '' ? ' — ' . mb_substr($text, 0, 1500) : ''));
        }
    };

    $root = rtrim(sys_get_temp_dir(), '/') . '/zz-site-visitor-' . getmypid() . '-' . bin2hex(random_bytes(3));
    $site = 'zz-visitor';
    $kit = DesignerKit::KIT_DIRECTORY;
    $module = dirname(rtrim(basepath(''), '/\\')) . '/node_modules/puppeteer-core';
    $chrome = (string) getenv('CHROME');
    foreach (explode(\PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser', 'microsoft-edge'] as $name) {
            $chrome = $chrome === '' && @is_executable("{$directory}/{$name}") ? "{$directory}/{$name}" : $chrome;
        }
    }

    $page = fn (string $body): string => "<!DOCTYPE html>\n<html lang=\"es\">\n<head><meta charset=\"utf-8\"><title>ZZ</title><script src=\".pcs/pcs.js\"></script>"
        . '<style>.zz-row{display:block;height:400px}.zz-more{display:inline-block}</style>'
    //Otro script que ya usa el historial: lo suyo se tiene que quedar.
        . "<script>if (history.state === null) { history.replaceState({ zz: 7 }, '') }</script></head>\n<body>\n{$body}\n</body>\n</html>\n";
    $list = fn (string $id, int $count, string $extra = '', string $class = 'zz-row'): string => "<div id=\"{$id}\" data-pcs-list=\"zz-rows\" data-pcs-count=\"{$count}\" {$extra}><template><a class=\"{$class}\" href=\"{{url}}\">{{title}}</a></template><template data-pcs-empty><p>Nada</p></template></div>"
        . "<button type=\"button\" class=\"zz-more\" id=\"{$id}-more\" data-pcs-more=\"{$id}\">Cargar más</button>";
    $controls = '<form id="zz-form" data-pcs-search="zz-l"><input name="q" id="zz-q"></form><select id="zz-kind" name="kind" data-pcs-filter="zz-l"><option value="">Todos</option><option value="a">A</option><option value="b">B</option></select>';
    $bodies = [
        'index' => $controls . $list('zz-l', 3, 'data-pcs-url') . $list('zz-m', 2) . '<a id="zz-away" data-pcs-link="otra" href="otra.html">Otra</a>',
        'suelta' => $controls . $list('zz-l', 3) . '<a id="zz-away" data-pcs-link="otra" href="otra.html">Otra</a>',
        'larga' => $list('zz-l', 50, '', 'zz-line') . '<a id="zz-away" data-pcs-link="otra" href="otra.html">Otra</a>',
        'otra' => "<p>Otra</p><pre id=\"zz-pre\">\n\nuno</pre><textarea id=\"zz-area\">\n\ndos</textarea><template id=\"zz-tpl\"><pre>\n\ntres</pre></template>"
            . "<div id=\"zz-p\" data-pcs-list=\"zz-rows\" data-pcs-count=\"1\"><template><pre>\n\n{{title}}</pre></template></div><button data-pcs-more=\"zz-p\" id=\"zz-p-more\">Más</button>",
    ];

    $previousResources = ResourceRegistry::swapForTesting(null);
    $previousGet = $_GET;
    $previousLang = [Config::get_lang(), get_config('app_lang')];
    try {
        $fields = [
            'title' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'Título ZZ'],
            'url' => ['type' => ResourceContract::TYPE_URL, 'example' => '#'],
            'kind' => ['type' => ResourceContract::TYPE_TEXT, 'example' => 'a'],
        ];
        $row = fn (int $i): array => ['title' => "Fila {$i}.", 'url' => '#', 'kind' => ['a', 'b', 'c'][$i % 3]];
        $rows = array_map($row, range(0, 399));
        $select = fn (string $query, array $filters): array => array_values(array_filter($rows, fn (array $one): bool => ($query === '' || str_contains($one['title'], $query)) && (($filters['kind'] ?? '') === '' || $one['kind'] === $filters['kind'])));
        ResourceRegistry::register(new ResourceContract('zz-rows', $fields, fn (int $count): array => array_slice($rows, 0, $count), array_slice($rows, 0, 12), fn (int $offset, int $limit, string $query, MarkContext $context, array $filters): array => array_slice($select($query, $filters), $offset, $limit), ['kind' => ['field' => 'kind']]));

        foreach ($bodies as $name => $body) {
            SiteImporter::write("{$root}/package/site/{$name}.html", $page($body));
            SiteImporter::write("{$root}/view/pages/{$name}.html", $page($body));
        }
        SiteImporter::write("{$root}/package/site/contacto.html", $page('<pcs-form action="contact"><label>Nombre <input name="name" required></label><label>Correo <input name="email" required></label><label>Mensaje <input name="message" required></label><button id="zz-send">Enviar</button></pcs-form>'));
        foreach (['pcs.js', 'pcs-lists.js', 'contact-notices.css'] as $file) {
            SiteImporter::write("{$root}/package/site/.pcs/{$file}", (string) file_get_contents("{$kit}/pcs/{$file}"));
        }
        SiteImporter::write("{$root}/package/site/.pcs/rules.js", DesignerKit::rulesScript(MarkRules::rules()));
        SiteImporter::write("{$root}/package/site/parts/parts.js", DesignerKit::partsScript([], [...array_keys($bodies), 'contacto']));
        foreach (DesignerKit::dataScripts() as $relative => $script) {
            SiteImporter::write("{$root}/package/site/{$relative}", $script);
        }

        $serve = function (string $name, array $query, string $lang) use ($site, $root, $previousLang): string {
            $_GET = $query;
            Config::set_lang($lang);
            set_config('app_lang', $lang);
            try {
                $html = (new SiteRenderer($site, "{$root}/view", "{$root}/cache"))->renderPage($name);
            } finally {
                Config::set_lang($previousLang[0]);
                set_config('app_lang', $previousLang[1]);
            }
            //En la terminal no hay rutas del sitio: aquí, las del servidor de la prueba.
            $html = (string) preg_replace(['/<base [^>]*>/', '/data-pcs-source=""/', '/href="[^"]*"( id="zz-away")/'], ['<base href="/">', 'data-pcs-source="/zz-data"', 'href="/otra"$1'], $html);
            $html = (string) preg_replace('/(id="zz-away"[^>]*) href="[^"]*"/', '$1 href="/otra"', $html);
            return str_replace('</body>', '<script src="/zz-lists.js"></script></body>', $html);
        };

        echoTerminal('[1/3] Lo que pinta el servidor');
        $html = $serve('index', [], 'es');
        $texts = preg_match('/data-pcs-texts="([^"]*)"/', $html, $match) === 1 ? json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true) : null;
        $check(is_array($texts) && array_keys($texts) === ['none', 'one', 'oneMore', 'many', 'manyMore'] && !in_array('', $texts, true), 'a1 el molde lleva los cinco textos', $texts);
        $listsJs = (string) file_get_contents("{$kit}/pcs/pcs-lists.js");
        $check(is_array($texts) && array_filter($texts, fn (string $text, string $key): bool => !str_contains($listsJs, "\t\t{$key}: '{$text}',"), \ARRAY_FILTER_USE_BOTH) === [], 'a2 y son los de la vista previa', $texts);
        $english = preg_match('/data-pcs-texts="([^"]*)"/', $serve('index', [], 'en'), $match) === 1 ? json_decode(html_entity_decode($match[1], \ENT_QUOTES | \ENT_HTML5), true) : null;
        $check(is_array($english) && is_array($texts) && array_intersect($english, $texts) === [], 'a3 en inglés, los cinco traducidos', $english);
        $check(preg_match_all('/data-pcs-hidden="" style=";display:none!important"/', $html) === 2, 'a4 «Cargar más» sale con un display que puede más que el de la hoja del diseño', strstr($html, 'zz-l-more'));
        $suffix = MarkRules::HIDDEN_STYLE;
        $check(str_contains($listsJs, "var HIDDEN_STYLE = '{$suffix}'") && str_contains((string) file_get_contents("{$kit}/pcs/pcs.js"), "+ '{$suffix}')"), 'a5 el mismo texto en los tres sitios');
        echoTerminal(' ');

        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        $missing = match (true) {
            $node === '' => 'no hay node en el PATH',
            !is_dir($module) => 'no está node_modules/puppeteer-core',
            $chrome === '' => 'no hay Chrome, Chromium ni Edge en el PATH ni en la variable CHROME',
            default => '',
        };
        if ($missing !== '') {
            $skipped++;
            echoTerminal("   \e[33m[OMITIDA]\e[39m todo lo del navegador: {$missing}.");
        } else {
            $script = <<<'JS'
                const http = require('http'), fs = require('fs'), readline = require('readline')
                const [module_, chrome, root, lists] = process.argv.slice(2)
                const puppeteer = require(module_)
                const waiting = new Map()
                let asked = 0
                readline.createInterface({ input: process.stdin }).on('line', (line) => { const one = JSON.parse(line); waiting.get(one.id)(one.body); waiting.delete(one.id) })
                //Lo que solo sabe PHP se le pide por la salida estándar, una línea cada vez.
                const php = (what, name, query, lang) => new Promise((resolve) => { const id = ++asked; waiting.set(id, resolve); process.stdout.write(JSON.stringify({ id, what, name, query, lang }) + '\n') })
                const requests = []
                let fails = false, slow = 0
                const server = http.createServer(async (req, res) => {
                    const url = new URL(req.url, 'http://localhost'), query = Object.fromEntries(url.searchParams)
                    const send = (type, body, status = 200) => { res.writeHead(status, { 'Content-Type': type + '; charset=utf-8', ...(type.endsWith('json') ? { 'Cache-Control': 'no-store' } : {}) }); res.end(body) }
                    if (url.pathname === '/zz-lists.js') { return send('application/javascript', fs.readFileSync(lists)) }
                    if (url.pathname === '/zz-data') {
                        requests.push([Number(query.offset), Number(query.limit)])
                        await sleep(slow)
                        return fails ? send('text/plain', '', 500) : send('application/json', await php('data', 'zz-rows', query))
                    }
                    const [, lang, name] = /^\/(?:(en)\/)?(index|suelta|larga|otra)$/.exec(url.pathname) || []
                    return name ? send('text/html', await php('page', name, query, lang || 'es')) : send('text/plain', '', 404)
                })
                const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
                const open = (extra) => puppeteer.launch({ executablePath: chrome, headless: true, userDataDir: root + '/profile-' + Math.random().toString(36).slice(2), args: ['--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu', ...extra], defaultViewport: { width: 800, height: 600 } })
                const run = async () => {
                    await new Promise((r) => server.listen(0, '127.0.0.1', r))
                    const origin = 'http://127.0.0.1:' + server.address().port
                    const out = { site: {}, preview: {} }
                    const modes = { site: (name) => origin + '/' + name, preview: (name) => 'file://' + root + '/package/site/' + name + '.html' }
                    //Sin la caché de páginas enteras del navegador, que devuelve la página como estaba: con ella, abajo.
                    const browser = await open(['--disable-features=BackForwardCache'])
                    for (const [mode, at] of Object.entries(modes)) {
                        const o = out[mode]
                        const page = await browser.newPage()
                        //Nada sale del equipo: lo que el <head> del framework pida a otro sitio se corta.
                        await page.setRequestInterception(true)
                        page.on('request', (r) => r.url().startsWith(origin) || r.url().startsWith('file:') || r.url().startsWith('data:') ? r.continue() : r.abort())
                        const errors = []
                        page.on('pageerror', (e) => errors.push(String(e.message)))
                        const count = (id) => page.evaluate((i) => document.querySelectorAll('#' + i + ' > a[data-pcs-item]').length, id)
                        const both = async () => [await count('zz-l'), await count('zz-m')]
                        const until = async (id, n) => { for (let i = 0; i < 60 && await count(id) !== n; i++) { await sleep(50) } return count(id) }
                        const more = async (id, n) => { await page.evaluate((i) => document.getElementById(i + '-more').click(), id); return until(id, n) }
                        const visit = async (name) => { await page.goto(at(name), { waitUntil: 'load' }); await sleep(150) }
                        //No con waitForNavigation(): también le vale el replaceState() que hace la lista con ese mismo clic.
                        const away = async () => { await page.evaluate(() => document.getElementById('zz-away').click()); await page.waitForFunction(() => /otra/.test(location.pathname) && document.readyState === 'complete', { timeout: 10000 }) }
                        const back = async () => { requests.length = 0; await page.goBack({ waitUntil: 'load' }); await sleep(700) }
                        const y = () => page.evaluate(() => Math.round(scrollY))
                        const state = () => page.evaluate(() => history.state)
                        const said = async () => { await sleep(350); return page.evaluate(() => Array.from(document.querySelectorAll('[role="status"][data-pcs-status]')).map((s) => s.textContent)) }

                        await visit('otra')
                        await page.evaluate(() => document.getElementById('zz-p-more').click()); await sleep(300)
                        o.blank = await page.evaluate(() => [...document.querySelectorAll('#zz-pre, #zz-p > pre')].map((e) => e.textContent).concat(document.getElementById('zz-area').value, document.getElementById('zz-tpl').content.firstChild.textContent))
                        await visit('index')
                        o.first = await both()
                        await more('zz-l', 6); await more('zz-l', 9); await more('zz-m', 4)
                        await page.evaluate(() => scrollTo(0, 2300)); await sleep(600);
                        o.zz = (await state()).zz
                        await away(); await back()
                        o.back = [await both(), await y(), (await state()).zz, requests.slice()]
                        o.quiet = await said()
                        //Lo que sigue desde lo repuesto, sin repetir ni saltar filas.
                        await more('zz-l', 12)
                        o.follows = await page.evaluate(() => Array.from(document.querySelectorAll('#zz-l > a')).map((a) => a.textContent))
                        await page.evaluate(() => scrollTo(0, 900)); await sleep(600)
                        await away(); await back()
                        o.again = [await both(), await y()]
                        await page.reload({ waitUntil: 'load' }); await sleep(500)
                        o.reload = [await both(), await state()]
                        await away(); await back()
                        o.afterReload = await both()
                        await visit('index')
                        o.fresh = await both()
                        //El visitante se mueve mientras se repone: la página no salta.
                        await more('zz-l', 6); await page.evaluate(() => scrollTo(0, 1500)); await sleep(600); await away()
                        const touch = await page.evaluateOnNewDocument(() => addEventListener('pcs:loading', () => { dispatchEvent(new WheelEvent('wheel')); scrollTo(0, 50) }))
                        await back(); o.touched = [await count('zz-l'), (await y()) !== 1500]
                        await page.removeScriptToEvaluateOnNewDocument(touch.identifier)
                        if (mode === 'site') {
                            //Con un lector de pantalla, ni rueda ni tecla: pulsar «Cargar más» o buscar ya es moverse.
                            o.assisted = []
                            for (const act of ["document.getElementById('zz-l-more').click()", "document.getElementById('zz-form').requestSubmit()"]) {
                                await visit('index'); await more('zz-l', 6); await page.evaluate(() => scrollTo(0, 1500)); await sleep(600); await away()
                                slow = 300
                                const one = await page.evaluateOnNewDocument('addEventListener("pcs:loading", () => setTimeout(() => { ' + act + '; scrollTo(0, 50) }, 50), { once: true })')
                                await back(); await sleep(900); slow = 0
                                o.assisted.push(await y())
                                await page.removeScriptToEvaluateOnNewDocument(one.identifier)
                            }
                        }

                        //Un filtro en la dirección: al volver, sus filas; y si se quita después, las de antes no.
                        await visit('index')
                        await page.select('#zz-kind', 'b'); await sleep(250)
                        o.filtered = await count('zz-l')
                        await more('zz-l', mode === 'site' ? 6 : 4); await away(); await back()
                        o.filteredBack = [await count('zz-l'), await page.evaluate(() => [location.search, document.getElementById('zz-kind').value])]
                        //Sin la dirección, el navegador repone el control después de arrancar.
                        await visit('suelta')
                        await page.select('#zz-kind', 'b'); await sleep(250)
                        await more('zz-l', mode === 'site' ? 6 : 4); await away(); await back()
                        o.looseBack = [await count('zz-l'), await page.evaluate(() => document.getElementById('zz-kind').value)]
                        await visit('suelta')
                        await more('zz-l', 6); await page.select('#zz-kind', 'b'); await sleep(250); await away(); await back()
                        o.changedBack = [await count('zz-l'), await page.evaluate(() => document.getElementById('zz-kind').value)]
                        o.changedRows = await page.evaluate(() => Array.from(document.querySelectorAll('#zz-l > a')).map((a) => a.textContent).join(' '))

                        //Lo que oye un lector de pantalla.
                        await visit('index')
                        o.said = { start: await said() }
                        await page.type('#zz-q', 'Fila 1.'); await sleep(500); o.said.one = await said()
                        await page.evaluate(() => { document.getElementById('zz-q').value = '' }); await page.type('#zz-q', 'zz'); await sleep(500); o.said.none = await said()
                        await page.evaluate(() => { document.getElementById('zz-q').value = ''; document.getElementById('zz-form').requestSubmit() }); await sleep(300)
                        await page.select('#zz-kind', 'b'); await sleep(250); o.said.filter = await said()
                        await more('zz-l', mode === 'site' ? 6 : 4); o.said.more = await said()
                        o.status = await page.evaluate(() => { const s = document.querySelector('[data-pcs-status]'), r = s.getBoundingClientRect(); return [s.getAttribute('aria-live'), r.width <= 1 && r.height <= 1, s.closest('[aria-hidden],[hidden]') === null, s.lang] })

                        //El foco al retirarse «Cargar más»: las filas de «Fila 1» son pocas y se acaban.
                        const focus = async (how) => {
                            await visit('index')
                            await page.type('#zz-q', mode === 'site' ? 'Fila 39' : 'Fila'); await sleep(500)
                            const before = await count('zz-l')
                            for (let i = 0; i < 6 && await page.evaluate(() => getComputedStyle(document.getElementById('zz-l-more')).display !== 'none'); i++) {
                                await page.evaluate(() => document.getElementById('zz-l-more').scrollIntoView({ block: 'end' })); await sleep(100)
                                o[how + 'Y'] = await y(); o[how + 'Rows'] = await count('zz-l')
                                if (how === 'keyboard') { await page.focus('#zz-l-more'); await page.keyboard.press('Enter') } else { await page.click('#zz-l-more') }
                                await sleep(350)
                            }
                            return [before, await page.evaluate((n) => { const all = Array.from(document.querySelectorAll('#zz-l > a')); return [all.indexOf(document.activeElement) === n, document.activeElement.localName] }, o[how + 'Rows']), (await y()) === o[how + 'Y']]
                        }
                        o.keyboard = await focus('keyboard')
                        o.mouse = await focus('mouse')

                        if (mode === 'site') {
                            //Una fila que no admite el foco lo recibe igual, y al perderlo queda como estaba.
                            await visit('larga')
                            for (let n = 100; n <= 350; n += 50) { await more('zz-l', n) }
                            await away(); await back(); await until('zz-l', 300)
                            o.capped = [await count('zz-l'), requests.slice()]
                            await visit('index'); await more('zz-l', 6); await away(); fails = true; await back(); fails = false
                            o.failedBack = [await count('zz-l'), await page.evaluate(() => getComputedStyle(document.getElementById('zz-l-more')).display)]
                            await page.goto(origin + '/en/index', { waitUntil: 'load' }); await more('zz-l', 6); o.english = (await said())[0]
                            await page.setJavaScriptEnabled(false)
                            await page.goto(origin + '/index', { waitUntil: 'load' })
                            o.withoutScript = [await (await page.$('#zz-l-more')).boundingBox(), (await page.$$('#zz-l > a')).length]
                            await page.setJavaScriptEnabled(true)
                        }
                        if (mode === 'preview') {
                            await page.goto(at('contacto') + '?pcs-form=error', { waitUntil: 'load' }); await sleep(200)
                            const press = async () => { await page.evaluate(() => document.getElementById('zz-send').click()); await sleep(150); return page.evaluate(() => Array.from(document.querySelectorAll('.toast-box')).map((b) => b.textContent)) }
                            o.notices = [(await press()).length, (await press()).length]
                            await page.evaluate(() => document.querySelectorAll('form input').forEach((i) => { i.value = 'zz@example.com' }))
                            o.notices.push((await press()).length, (await press()).length, (await press()).length)
                        }
                        o.errors = errors.filter((e) => !/\$|jQuery|pcsphpGlobals/.test(e))
                        await page.close()
                    }
                    await browser.close()
                    const cached = await open(['--enable-features=BackForwardCache'])
                    const page = await cached.newPage()
                    const rowsOf = () => page.evaluate(() => document.querySelectorAll('#zz-l > a[data-pcs-item]').length)
                    await page.evaluateOnNewDocument(() => addEventListener('pageshow', (e) => { window.zzPersisted = e.persisted }))
                    await page.goto(origin + '/suelta', { waitUntil: 'load' })
                    await page.evaluate(() => document.getElementById('zz-l-more').click()); await sleep(400)
                    await page.evaluate(() => scrollTo(0, 700)); await sleep(600)
                    await page.evaluate(() => document.getElementById('zz-away').click()); await page.waitForFunction(() => /otra/.test(location.pathname) && document.readyState === 'complete', { timeout: 10000 })
                    requests.length = 0
                    await page.goBack(); await sleep(600)
                    out.cached = await page.evaluate(() => [window.zzPersisted === true, Math.round(scrollY)]).then(async (o) => [...o, await rowsOf(), requests.length])
                    await cached.close()
                    process.stderr.write(JSON.stringify(out))
                    process.exit(0)
                }
                run().catch((e) => { process.stderr.write(JSON.stringify({ error: String(e && e.stack || e) })); process.exit(1) })
                JS;
            SiteImporter::write("{$root}/run.js", $script);
            $process = proc_open([$node, "{$root}/run.js", $module, $chrome, $root, "{$kit}/pcs/pcs-lists.js"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "{$root}/out.json", 'w']], $pipes);
            if (is_resource($process)) {
                $until = time() + 240;
                while (time() < $until && ($line = fgets($pipes[1])) !== false) {
                    $ask = json_decode($line, true);
                    if (!is_array($ask)) {
                        continue;
                    }
                    $query = is_array($ask['query'] ?? null) ? $ask['query'] : [];
                    $body = $ask['what'] === 'data'
                        ? (string) json_encode(SiteLists::data('zz-rows', $query, new MarkContext($site, 'site-lists', null, 'https://zz.invalid/zz', null, '', []))['body'])
                        : $serve((string) $ask['name'], $query, (string) $ask['lang']);
                    //RETORNO-IGNORADO: si node ya no está, fgets() termina el bucle.
                    fwrite($pipes[0], json_encode(['id' => $ask['id'], 'body' => $body]) . "\n");
                }
                //RETORNO-IGNORADO: el resultado es el archivo de salida.
                proc_terminate($process);
                //RETORNO-IGNORADO: el resultado es el archivo de salida.
                proc_close($process);
            }
            $out = json_decode((string) @file_get_contents("{$root}/out.json"), true);
            $check(is_array($out) && isset($out['site'], $out['preview']), 'b0 CANARIO: el navegador recorrió las dos', $out ?? (string) @file_get_contents("{$root}/out.json"));
            $names = ['site' => '[2/3] El sitio', 'preview' => '[3/3] La vista previa'];
            foreach (is_array($out) && isset($out['site']) ? $names : [] as $mode => $title) {
                $o = $out[$mode];
                $isSite = $mode === 'site';
                $p = $isSite ? 's' : 'v';
                echoTerminal($title);
                $check($o['first'] === [3, 2] && $o['fresh'] === [3, 2], "{$p}1 una visita nueva empieza por la primera tanda", [$o['first'], $o['fresh']]);
                $check($o['back'][0] === [9, 4] && abs($o['back'][1] - 2300) <= 2, "{$p}2 al volver, cada lista con las filas que tenía y la página a la misma altura", $o['back']);
                $check($o['zz'] === 7 && $o['back'][2] === 7, "{$p}3 lo que otro script guardó en el historial sigue ahí", [$o['zz'], $o['back'][2]]);
                $check(count(array_unique($o['follows'])) === 12 && $o['follows'][11] === 'Fila 11.' && $o['again'][0] === [12, 4] && abs($o['again'][1] - 900) <= 2, "{$p}4 «Cargar más» sigue sin repetir ni saltar filas, y una segunda vuelta también las repone", [$o['follows'], $o['again']]);
                $check($o['reload'] === [[3, 2], ['zz' => 7]] && $o['afterReload'] === [3, 2], "{$p}5 una recarga empieza de nuevo y olvida lo guardado, también para la vuelta siguiente", [$o['reload'], $o['afterReload']]);
                //En la vista previa las filas vuelven antes de que el navegador reponga él la altura: ahí no hay salto que medir.
                $check($o['touched'] === [6, true] || (!$isSite && $o['touched'][0] === 6), "{$p}6 si el visitante ya se mueve, las filas vuelven y la página no salta", $o['touched']);
                $check($o['filtered'] === 3 && $o['filteredBack'] === [$isSite ? 6 : 4, ['?kind=b', 'b']], "{$p}7 con un filtro en la dirección, las suyas", [$o['filtered'], $o['filteredBack']]);
                $check($o['looseBack'] === [$isSite ? 6 : 4, 'b'], "{$p}8 sin la dirección, las del filtro que el navegador repone en el control", $o['looseBack']);
                $check($o['changedBack'] === [3, 'b'] && $o['changedRows'] === 'Fila 1. Fila 4. Fila 7.', "{$p}9 si cambió el filtro, no se repone lo de antes", [$o['changedBack'], $o['changedRows']]);
                $check($o['said']['start'] === ['', ''] && $o['quiet'] === ['', ''], "{$p}10 al abrir y al volver no se anuncia nada", [$o['said']['start'], $o['quiet']]);
                $check([$o['said']['one'][0], $o['said']['none'][0]] === ['Se muestra 1 resultado. No hay más.', 'No hay resultados.'], "{$p}11 buscar: uno y cero", $o['said']);
                $check([$o['said']['filter'][0], $o['said']['more'][0], $o['said']['more'][1]] === ['Se muestran 3 resultados. Hay más.', $isSite ? 'Se muestran 6 resultados. Hay más.' : 'Se muestran 4 resultados. No hay más.', ''], "{$p}12 filtrar y cargar más: cuántas se ven y si hay más; la otra lista calla", $o['said']);
                $check($o['status'] === ['polite', true, true, $isSite ? '' : 'es'], "{$p}13 la región no se ve y el lector la lee", $o['status']);
                $check($o['keyboard'][0] === 3 && $o['keyboard'][1] === [true, 'a'], "{$p}14 al retirarse «Cargar más» con el teclado, el foco pasa a la primera fila nueva", $o['keyboard']);
                $check($o['mouse'][1] === [true, 'a'] && $o['mouse'][2] === true, "{$p}15 con el ratón también, y la página no se mueve", [$o['mouse'], $o['mouseY']]);
                $check($o['blank'] === ["\nuno", "\nFila 0.", "\nFila 1.", "\ndos", "\ntres"], "{$p}18 un <pre> o un <textarea> que empieza con una línea en blanco la conserva: en la página, en una fila pintada, en una añadida y en una <template>", $o['blank']);
                $check($o['errors'] === [], "{$p}16 sin errores de JavaScript", $o['errors']);
                if (!$isSite) {
                    $check($o['notices'] === [3, 3, 1, 1, 1], 'v17 en el formulario, los avisos de un intento sustituyen a los del anterior; los de un mismo intento salen juntos', $o['notices']);
                }
                if ($isSite) {
                    $check($o['assisted'] === [50, 50], 's22 ni si pulsa «Cargar más» o busca sin rueda, toque ni tecla mientras se repone', $o['assisted']);
                    $check($o['back'][3] !== [] && count($o['back'][3]) === 2, 's17 una sola petición por lista para reponer seis y dos filas', $o['back'][3]);
                    $check($o['capped'] === [300, array_map(fn (int $i): array => [$i * 50, 50], range(1, 5))], 's18 de 350 filas repone 300, de 50 en 50', $o['capped']);
                    $check($o['failedBack'] === [3, 'inline-block'], 's19 si al volver falla la petición, queda la primera tanda con su «Cargar más»', $o['failedBack']);
                    $check($o['english'] === 'Showing 6 results. There are more.', 's20 en inglés, en inglés', $o['english']);
                    $check($o['withoutScript'] === [null, 3], 's21 sin JavaScript, las filas están y «Cargar más» no se ve aunque la hoja del diseño le dé un display', $o['withoutScript']);
                }
                echoTerminal(' ');
            }
            if (($out['cached'][0] ?? null) === true) {
                $check($out['cached'] === [true, 700, 6, 0], 'k1 si el navegador guardó la página entera, no se pide ni se repite nada', $out['cached']);
            } elseif (is_array($out)) {
                $skipped++;
                echoTerminal("   \e[33m[OMITIDA]\e[39m k1: este navegador no guardó la página entera al salir.");
            }
        }
    } catch (\Throwable $e) {
        $check(false, 'x9 la suite terminó sin excepciones', get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    } finally {
        $_GET = $previousGet;
        ResourceRegistry::swapForTesting($previousResources);
        $left = SiteImporter::removeTree($root);
        $check($left === 0 && !is_dir($root), 'z1 el temporal se borró', "{$left} sin borrar");
    }

    $total = $passed + $failed;
    $omitted = $skipped > 0 ? ", {$skipped} OMITIDAS" : '';
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS{$omitted} \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS{$omitted} \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Las listas del sitio por marcas con un navegador de verdad, servidas y en la vista previa: volver atrás, los avisos para un lector de pantalla, el foco tras «Cargar más» y la página sin JavaScript.')->setEffects([CliActions::EFFECT_NONE])->register();
