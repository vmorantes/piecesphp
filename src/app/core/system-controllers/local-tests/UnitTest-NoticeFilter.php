<?php

//P427: los avisos del panel pasan por sanitizeNoticeHTML (helpers.js) y el correo del sitio se escapa. Mira el código: el
//comportamiento, bin/tools/navegador/mide-avisos.js y mide-correo-sistema.js. No escribe.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/notice-filter', function ($args) {

    echoTerminal("\e[33m[TEST:notice-filter] Los avisos del panel pasan por el filtro de HTML\e[39m");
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

    $codigo = (string) @file_get_contents(basepath('statics/core/js/helpers.js'));
    $check($codigo !== '', 'c1 CANARIO: se lee statics/core/js/helpers.js');
    //El cuerpo de una función de nivel superior: de su «function nombre(» a la siguiente «\nfunction ».
    $cuerpo = function (string $nombre) use ($codigo): string {
        $inicio = strpos($codigo, "\nfunction {$nombre}(");
        if ($inicio === false) {
            return '';
        }
        $fin = strpos($codigo, "\nfunction ", $inicio + 1);
        return substr($codigo, $inicio, $fin === false ? null : $fin - $inicio);
    };

    echoTerminal('[1] El filtro');
    $filtro = $cuerpo('sanitizeNoticeHTML');
    $check($filtro !== '' && str_contains($filtro, "document.createElement('template')"), '1a sanitizeNoticeHTML existe y parsea en un <template>, que no ejecuta nada');
    $check(preg_match("/const dropped = \\[([^\\]]*)\\]/", $filtro, $quitadas) === 1 && count(array_intersect(['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'MATH', 'TEMPLATE', 'NOSCRIPT'], array_map(fn ($t) => trim($t, " '"), explode(',', $quitadas[1])))) === 9,
        '1b quita enteras script, style, iframe, object, embed, svg, math, template y noscript', $quitadas[1] ?? '');
    $check(preg_match("/const allowed = \\[([^\\]]*)\\]/", $filtro, $permitidas) === 1 && !preg_match("/'(IMG|INPUT|FORM|BUTTON|SCRIPT|IFRAME|SVG|STYLE|LINK|META|BASE)'/", $permitidas[1]),
        '1c ninguna etiqueta peligrosa en la lista de permitidas', $permitidas[1] ?? '');
    $check(str_contains($filtro, "['http', 'https', 'mailto']") && str_contains($filtro, "'noopener noreferrer'"), '1d los enlaces: solo http, https, mailto o relativos, con rel="noopener noreferrer"');
    $check(str_contains($filtro, "const href = (node.getAttribute('href') || '').trim()") && str_contains($filtro, "const src = (node.getAttribute('src') || '').trim()") && str_contains($filtro, "!hrefAllowed(href)") && str_contains($filtro, "element.setAttribute('href', href)") && str_contains($filtro, "element.setAttribute('src', src)"),
        '1d.1 se valida exactamente lo que se escribe (recortado antes): un espacio Unicode delante del esquema no lo cuela');
    $check(preg_match("/allowed\\.push\\(([^)]*)\\)/", $filtro, $ricas) === 1 && !preg_match("/'(INPUT|FORM|BUTTON|SCRIPT|IFRAME|SVG|STYLE|LINK|META|BASE|OBJECT|EMBED|VIDEO|AUDIO)'/", $ricas[1]),
        '1e el perfil rich no añade ninguna etiqueta peligrosa', $ricas[1] ?? '');
    $check(str_contains($filtro, "const srcAllowed = (src) => urlAllowed(src, ['http', 'https'])") && str_contains($filtro, "tag === 'IMG' && (!allowed.includes(tag) || !srcAllowed(src))"),
        '1f una imagen solo con src http, https o relativo; si no, desaparece');

    echoTerminal('');
    echoTerminal('[2] Los cuatro ayudantes de aviso filtran el título y el mensaje');
    foreach (['successMessage', 'warningMessage', 'infoMessage', 'errorMessage'] as $ayudante) {
        $c = $cuerpo($ayudante);
        $check($c !== '' && str_contains($c, "title = sanitizeNoticeHTML(") && str_contains($c, "message = sanitizeNoticeHTML("), "2 {$ayudante}()");
    }

    echoTerminal('');
    echoTerminal('[3] El correo del sitio en las páginas de acceso se pinta como texto');
    $notificaciones = (string) @file_get_contents(basepath('app/classes/PiecesPHP/Notifications/Statics/js/notifications-list.js'));
    $check(str_contains($notificaciones, 'sanitizeNoticeHTML(news.content, { rich: true })'), '3a el contenido de una notificación pasa por el perfil rich');
    $escape = "systemMail = systemMail.replace(/[&<>\"']/g,";
    foreach (['user-blocked', 'recovery-password', 'other-problems', 'user-forget'] as $pagina) {
        $js = (string) @file_get_contents(basepath("app/classes/PiecesPHP/UserSystem/Statics/js/{$pagina}.js"));
        $posEscape = strpos($js, $escape);
        $posUso = strpos($js, 'systemMail,');
        $check($posEscape !== false && $posUso !== false && $posEscape < $posUso, "3b {$pagina}.js escapa el correo antes de usarlo");
    }
    foreach (['user_blocked', 'user_forget', 'password', 'other-problems'] as $vista) {
        $php = (string) @file_get_contents(basepath("app/classes/PiecesPHP/UserSystem/Views/usuarios/problems/{$vista}.php"));
        $check(str_contains($php, "data-system-mail=\"<?= escape_html((string) \\PiecesPHP\\Core\\ConfigHelpers\\MailConfig::getValue('user')); ?>\""), "3c {$vista}.php escapa el atributo data-system-mail");
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('P427: los avisos del panel (successMessage, warningMessage, infoMessage, errorMessage) pasan título y mensaje por sanitizeNoticeHTML, que quita lo peligroso. El contenido de una notificación, con el perfil rich; el correo del sitio de las páginas de acceso, escapado. Mira el código; el comportamiento, bin/tools/navegador/mide-avisos.js y mide-correo-sistema.js.')->setEffects([CliActions::EFFECT_NONE])->register();
