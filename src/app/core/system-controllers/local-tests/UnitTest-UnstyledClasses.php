<?php

//verify-integrity 82: ninguna clase nueva sin estilo ni gancho en el marcado. Provoca sobre el universo en memoria; no toca ninguna vista.
//@areas nucleo

use PiecesPHP\Terminal\CliActions;
use Terminal\Tasks\VerifyIntegrityTask;

CliActions::make('unit-tests:core/unstyled-classes', function ($args) {

    echoTerminal("\e[33m[TEST:unstyled-classes] Ninguna clase nueva sin estilo ni gancho en el marcado (comprobación 82)\e[39m");
    echoTerminal('');

    $passed = 0;
    $failed = 0;
    $check = function (bool $condition, string $name, string $detail = '') use (&$passed, &$failed): bool {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    };
    $json = fn ($value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    $root = dirname(rtrim(str_replace('\\', '/', basepath('')), '/'));
    //Solo las líneas que nombran la clase provocada: el resto del universo no es asunto de cada caso.
    $about = fn (array $failures, string $class): array => array_values(array_filter($failures, fn (string $line): bool => str_contains($line, "«{$class}»")));

    try {
        $sources = VerifyIntegrityTask::unstyledClassesSources($root);
        $baseline = VerifyIntegrityTask::readUnstyledClassesBaseline($root);
        $check($sources !== null && $baseline !== null, '0a el universo del árbol y la lista congelada se leen');
        if ($sources === null || $baseline === null) {
            throw new \RuntimeException('sin universo o sin lista congelada');
        }
        $check(isset($sources['styles']['src/statics/plugins/fomantic-piecesphp/semantic.css']) && !isset($sources['styles']['src/statics/css/style.css']) && !isset($sources['styles']['src/statics/plugins/semantic/semantic.css']),
            '0b el CSS del tema da estilo; el compilado ignorado y el Fomantic viejo, no');
        $check(array_filter(array_keys($sources['markup']), fn (string $file): bool => str_contains($file, '/local-tests/') || str_contains($file, '/PublicSite/kit/')) === [],
            '0c ni las suites ni el kit son marcado');

        echoTerminal('[1] El árbol de verdad');
        $tree = VerifyIntegrityTask::checkUnstyledClasses(null, null);
        $check($tree === [], '1a el marcado del framework no tiene clases nuevas sin estilo fuera de la lista congelada', implode(' · ', array_slice($tree, 0, 5)));

        //Una vista con marcado de verdad, en memoria: el archivo del repositorio no se toca.
        $view = '';
        foreach ($sources['markup'] as $file => $code) {
            if (str_contains($file, '/Views/') && str_contains($code, 'class="')) {
                $view = $file;
                break;
            }
        }
        $check($view !== '', '1b hay una vista con marcado para provocar', $view);
        $with = function (string $classes, array $extraJs = [], array $extraStyles = []) use ($sources, $view): array {
            $copy = $sources;
            $copy['markup'][$view] = (string) preg_replace('/class="/', 'class="' . $classes . ' ', $copy['markup'][$view], 1);
            $copy['js'] = $extraJs + $copy['js'];
            $copy['styles'] = $extraStyles + $copy['styles'];
            //Sin suites: las cadenas de esta misma suite no deben salvar lo que se provoca.
            $copy['suites'] = [];
            return $copy;
        };
        $hook = 'zz-suite-' . 'hook';
        echoTerminal(' ');

        echoTerminal('[2] Provocaciones sobre una copia en memoria de ' . $view);
        $brand = $about(VerifyIntegrityTask::checkUnstyledClasses($with('brand-color'), $baseline), 'brand-color');
        $check(count($brand) === 1 && str_contains($brand[0], $view . ':'), '2a brand-color añadida a una vista CAE, con su archivo y su línea', $json($brand));
        $theme = $about(VerifyIntegrityTask::checkUnstyledClasses($with('ui primary button'), $baseline), 'primary');
        $check($theme === [], '2b una clase del tema (ui primary button) pasa', $json($theme));
        $hooked = $about(VerifyIntegrityTask::checkUnstyledClasses($with($hook, ['src/statics/js/zz-suite.js' => "\$('div ." . $hook . "').on('click', f);\n"]), $baseline), $hook);
        $unhooked = $about(VerifyIntegrityTask::checkUnstyledClasses($with($hook), $baseline), $hook);
        $check($hooked === [] && count($unhooked) === 1, '2c DISCRIMINANTE: con un JS que la selecciona pasa; sin él, cae', $json([$hooked, $unhooked]));
        $scss = $about(VerifyIntegrityTask::checkUnstyledClasses($with('zz-suite-scss', [], ['src/statics/sass/zz-suite.scss' => ".zz-suite-scss { color: red; }\n"]), $baseline), 'zz-suite-scss');
        $check($scss === [], '2d una clase con su regla en un SCSS pasa', $json($scss));
        $zone = $about(VerifyIntegrityTask::checkUnstyledClasses($with('zz-suite-view'), $baseline), 'zz-suite-view');
        $check($zone === [], '2e la raíz de una vista (-view, ADR 0069) pasa', $json($zone));
        $dynamic = VerifyIntegrityTask::checkUnstyledClasses($with('zz-dyn-<?= $x; ?> <?= $y ? \'zz-php\' : \'\'; ?>'), $baseline);
        $check($about($dynamic, 'zz-dyn-') === [] && $about($dynamic, 'zz-php') === [], '2f lo que sale de PHP, y lo pegado a ello, no cuenta', $json($dynamic));
        echoTerminal(' ');

        echoTerminal('[3] La lista congelada');
        $frozen = $about(VerifyIntegrityTask::checkUnstyledClasses($with('brand-color'), ['declared' => $baseline['declared'], 'frozen' => $baseline['frozen'] + ['brand-color' => [$view]]]), 'brand-color');
        $elsewhere = $about(VerifyIntegrityTask::checkUnstyledClasses($with('brand-color'), ['declared' => $baseline['declared'], 'frozen' => $baseline['frozen'] + ['brand-color' => ['src/app/zz-otra.php']]]), 'brand-color');
        $check($frozen === [] && count($elsewhere) === 1, '3a congelada en ESE archivo pasa; congelada en otro, cae', $json([$frozen, $elsewhere]));
        $gone = VerifyIntegrityTask::checkUnstyledClasses($sources, ['declared' => $baseline['declared'], 'frozen' => $baseline['frozen'] + ['zz-suite-gone' => [$view]]]);
        $check($about($gone, 'zz-suite-gone') === [], '3b una congelada que ya no está no falla: baja la cuenta', $json($about($gone, 'zz-suite-gone')));
        $declared = $about(VerifyIntegrityTask::checkUnstyledClasses($with('brand-color'), ['declared' => $baseline['declared'] + ['brand-color' => 'zz: nombra una zona'], 'frozen' => $baseline['frozen']]), 'brand-color');
        $stale = $about(VerifyIntegrityTask::checkUnstyledClasses($sources, ['declared' => $baseline['declared'] + ['zz-suite-declared' => 'zz'], 'frozen' => $baseline['frozen']]), 'zz-suite-declared');
        $check($declared === [] && count($stale) === 1 && str_contains($stale[0], 'ya no aparece'), '3c declarada con su motivo pasa; declarada que no se usa, cae', $json([$declared, $stale]));
        echoTerminal(' ');

        echoTerminal('[4] Lo que no da estilo');
        $suffix = $about(VerifyIntegrityTask::checkUnstyledClasses($with('stats-box'), $baseline), 'stats-box');
        $check(count($suffix) === 1, '4a stats-box CAE: «.#{$x}-box» sin prefijo fijo no da estilo a cualquier *-box', $json($suffix));
        $site = 'zzsitio';
        $fake = [
            "src/statics/{$site}/css/site.css" => ".zz-site-only { color: red; }\n",
            "src/statics/{$site}/sass/site.scss" => ".zz-site-only { color: red; }\n",
            "src/statics/{$site}/js/site.js" => "\$('.zz-site-only').addCl" . "ass('zz-site-added');\n",
        ];
        $withSite = $with('zz-site-only');
        $roles = [];
        foreach ($fake as $file => $code) {
            $roles[$file] = VerifyIntegrityTask::unstyledClassesRole($file, [$site], true);
            $role = $roles[$file];
            if ($role !== null) {
                $withSite[$role][$file] = $code;
            }
        }
        $siteOut = $about(VerifyIntegrityTask::checkUnstyledClasses($withSite, $baseline), 'zz-site-only');
        $siteAdded = $about(VerifyIntegrityTask::checkUnstyledClasses($withSite, $baseline), 'zz-site-added');
        $check(array_filter($roles) === [] && VerifyIntegrityTask::unstyledClassesRole("src/app/view/{$site}/pages/index.php", [$site], true) === null && count($siteOut) === 1 && $siteAdded === [],
            '4b los estáticos de un sitio por marcas (CSS, SCSS, JS) y su vista no cuentan: ni dan estilo ni gancho ni uso', $json([$roles, $siteOut, $siteAdded]));
        $check(VerifyIntegrityTask::unstyledClassesRole("src/statics/{$site}/css/site.css", [], true) === 'styles' && VerifyIntegrityTask::unstyledClassesRole("src/statics/{$site}/js/site.js", [], true) === 'js',
            '4c DISCRIMINANTE: sin declarar el sitio, los mismos archivos sí entran');
        $theme = 'src/statics/plugins/fomantic-piecesphp/zz.css';
        $check(VerifyIntegrityTask::unstyledClassesRole($theme, [], false) === null && VerifyIntegrityTask::unstyledClassesRole($theme, [], true) === 'styles'
            && VerifyIntegrityTask::unstyledClassesRole('src/statics/sass/zz.scss', [], false) === 'styles' && VerifyIntegrityTask::unstyledClassesRole('src/app/zz.php', [], false) === 'markup',
            '4d una hoja CSS solo da estilo versionada; el SCSS y el marcado nuevos sí cuentan');
        echoTerminal(' ');

        echoTerminal('[5] Los canarios');
        $noTheme = VerifyIntegrityTask::checkUnstyledClasses(array_merge($sources, ['styles' => array_filter($sources['styles'], fn (string $file): bool => !str_contains($file, 'fomantic-piecesphp'), ARRAY_FILTER_USE_KEY)]), $baseline);
        $noMarkup = VerifyIntegrityTask::checkUnstyledClasses(array_merge($sources, ['markup' => [], 'js' => []]), $baseline);
        $check(count($noTheme) === 1 && str_contains($noTheme[0], 'canario') && count($noMarkup) === 1 && str_contains($noMarkup[0], 'canario'), '5a sin el tema, o con el universo vacío, aborta en vez de dar un cero', $json([$noTheme, $noMarkup]));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('verify-integrity 82: una clase nueva sin estilo ni gancho en el marcado cae; la del tema, la del SCSS, el gancho de JS, la raíz -view y lo dinámico, no.')->setEffects([CliActions::EFFECT_NONE])->register();
