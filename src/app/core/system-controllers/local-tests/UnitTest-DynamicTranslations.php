<?php

//@areas src/app/classes/PiecesPHP/LocalizationSystem/ src/app/classes/API/

use API\Controllers\APIController;
use PiecesPHP\Core\Config;
use PiecesPHP\LocalizationSystem\Util\DynamicTranslationsHelper;
use PiecesPHP\Terminal\CliActions;

$cliTaskName = 'unit-tests';
$cliTaskFlag = 'core/dynamic-translations';
$cliTaskDescription = 'Lo que guardan las traducciones dinámicas conserva la forma de la clave y no trae carga';

CliActions::make("{$cliTaskName}:{$cliTaskFlag}", function ($args) {

    echoTerminal('[TEST:DynamicTranslations] Iniciando suite...', true, "\r\n", '33');
    echoTerminal('');

    $passed = 0;
    $failed = 0;

    $check = function (bool $condition, string $name, ?string $detail = null) use (&$passed, &$failed) {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}");
        }
        if ($detail !== null) {
            echoTerminal("      - {$detail}");
        }
        return $condition;
    };

    //──── 1. Lo legítimo se acepta tal cual ─────────────────────────────────────────────
    echoTerminal('[1/7] acceptTranslations() acepta lo que conserva la forma de la clave');

    $claves = ['Hola', 'Hola <b>mundo</b>', 'Ver <a href="/terminos">términos</a>'];
    $resultado = DynamicTranslationsHelper::acceptTranslations($claves, [
        'Hola' => 'Hello',
        'Hola <b>mundo</b>' => 'Hello <b>world</b>',
        'Ver <a href="/terminos">términos</a>' => 'See <a href="/terminos">terms</a>',
    ]);
    $check(($resultado['accepted']['Hola'] ?? null) === 'Hello', 'sin HTML: se acepta');
    $check(($resultado['accepted']['Hola <b>mundo</b>'] ?? null) === 'Hello <b>world</b>', 'con <b>…</b>: se acepta');
    $check(($resultado['accepted']['Ver <a href="/terminos">términos</a>'] ?? null) === 'See <a href="/terminos">terms</a>', 'con <a href>: se acepta y el enlace se conserva');
    $check($resultado['rejected'] === [], 'nada rechazado', json_encode($resultado['rejected'], JSON_UNESCAPED_UNICODE) ?: null);
    echoTerminal(' ');

    //──── 2. Lo que cambia la forma o trae carga se rechaza ─────────────────────────────
    echoTerminal('[2/7] acceptTranslations() rechaza, cada una con su motivo');

    $claves = ['Texto', 'Imagen <img src="a.png">', 'Enlace <a href="/x">aquí</a>', 'Falta', '<script>x</script>'];
    $resultado = DynamicTranslationsHelper::acceptTranslations($claves, [
        'Texto' => 'Text <b>bold</b>',
        'Imagen <img src="a.png">' => 'Image <img src="a.png" onerror="alert(1)">',
        'Enlace <a href="/x">aquí</a>' => 'Link <a href="javascript:alert(1)">here</a>',
        '<script>x</script>' => '<script>x</script>',
        'Sobra' => 'Extra',
    ]);
    $motivo = fn (string $clave): ?string => $resultado['rejected'][$clave] ?? null;
    //DISCRIMINANTE de la guarda: sin la comparación de etiquetas, esta pasaría como aceptada.
    $check($motivo('Texto') === 'etiquetas-distintas', 'una etiqueta añadida: rechazada por etiquetas distintas', var_export($motivo('Texto'), true));
    $check($motivo('Imagen <img src="a.png">') === 'atributo-on', 'un onerror: rechazado', var_export($motivo('Imagen <img src="a.png">'), true));
    $check($motivo('Enlace <a href="/x">aquí</a>') === 'javascript', 'un javascript: rechazado', var_export($motivo('Enlace <a href="/x">aquí</a>'), true));
    $check($motivo('Falta') === 'falta', 'una clave que falta: rechazada', var_export($motivo('Falta'), true));
    $check($motivo('<script>x</script>') === 'etiqueta-prohibida:script', 'un <script> en la clave: rechazado aunque la clave también lo tenga', var_export($motivo('<script>x</script>'), true));
    $check($resultado['accepted'] === [], 'ninguna de las anteriores se acepta', json_encode($resultado['accepted'], JSON_UNESCAPED_UNICODE) ?: null);
    echoTerminal(' ');

    //──── 3. Solo cuentan las claves pedidas ────────────────────────────────────────────
    echoTerminal('[3/7] Lo que la IA añade sin que se pidiera no entra');

    $check(!array_key_exists('Sobra', $resultado['accepted']) && !array_key_exists('Sobra', $resultado['rejected']), 'una clave que sobra: ignorada');
    echoTerminal(' ');

    //──── 4. El esqueleto del original se conserva ─────────────────────────────────────
    echoTerminal('[4/7] Lo aceptado conserva el esqueleto: etiquetas tal cual y no más «"», «<» ni «>» fuera de ellas');

    //La pareja real de about-us en francés (JSON históricos): quita las dos «"» del original y debe seguir pasando.
    $aboutUsKey = 'Iniciativa del <span class="blue-span"><strong>Institut français Colombia (IFCol)</strong></span>, organismo de la <span class="blue-span"><strong>Embajada de Francia en Colombia</strong></span>, nace en el marco del FEF-R "amplificar las coaliciones de actores para promover la cooperación científica entre Francia y Colombia" con el objetivo de reforzar la cooperación científica bilateral. Para responder a esta necesidad, <span class="blue-span">la plataforma</span> actúa como el punto de encuentro para investigadores, instituciones y proyectos de ambos países, creando un entorno digital donde el conocimiento se comparte, las ideas florecen y las oportunidades se hacen realidad.';
    $aboutUsValue = 'Initiative de l’<span class="blue-span"><strong>Institut français Colombia (IFCol)</strong></span>, organisme de <span class="blue-span"><strong>l’Ambassade de France en Colombie</strong></span>, née dans le cadre du FEF-R amplifier des coalitions d’acteurs au service de la coopération scientifique France-Colombie » avec pour objectif de renforcer la coopération scientifique bilatérale. Pour répondre à ce besoin, <span class="blue-span">la plateforme</span> agit comme un point de rencontre pour les chercheurs, institutions et projets des deux pays, créant un environnement numérique où le savoir se partage, les idées fleurissent et les opportunités deviennent réalité.';
    $aceptables = [
        'Hola <strong>mundo</strong>' => 'Hello <strong>world</strong>',
        'Lea los <a href="/terminos?x=1">términos</a>' => 'Read the <a href="/terminos?x=1">terms</a>',
        'No recuerdo <b>mi usuario</b>' => "I don't remember <b>my user</b>",
        'La <em>inscripción</em> está abierta' => "L'<em>inscription</em> est ouverte",
        $aboutUsKey => $aboutUsValue,
    ];
    $resultado = DynamicTranslationsHelper::acceptTranslations(array_keys($aceptables), $aceptables);
    $check(($resultado['accepted']['Hola <strong>mundo</strong>'] ?? null) === 'Hello <strong>world</strong>', 'con <strong>: se acepta');
    $check(isset($resultado['accepted']['Lea los <a href="/terminos?x=1">términos</a>']), 'con <a href="…"> igual: se acepta');
    $check(isset($resultado['accepted']['No recuerdo <b>mi usuario</b>']), 'con apóstrofo en inglés: se acepta');
    $check(isset($resultado['accepted']['La <em>inscripción</em> está abierta']), "francés con «l'»: se acepta");
    $check(isset($resultado['accepted'][$aboutUsKey]), 'la pareja real de about-us en francés (2 «"» → 0): se acepta');
    $check($resultado['rejected'] === [], 'nada rechazado', json_encode($resultado['rejected'], JSON_UNESCAPED_UNICODE) ?: null);

    $rechazables = [
        'Hola <b>mundo</b>' => 'Hello "<b>world</b>',
        'Negrita <b>aquí</b>' => 'Bold <b class="x">here</b>',
        'Ver <a href="/x">aquí</a>' => 'See <a href="/y">here</a>',
        'Abrir <a href="/x">enlace</a>' => 'Open <a href="/x">link" onerror="zz(1)</a>',
        'Uno <i>dos</i>' => 'One <i>two</i> >',
        'Nombre del campo' => 'X" autofocus onfocus="zz(1)" x="',
        //Sin on…=, para que solo los pare el esqueleto (on…= ya lo rechaza atributo-on en cualquier sitio).
        'Cerrar <a href="/x">enlace</a>' => 'Close <a href="/x">link" autofocus x="</a>',
        'Apellido del campo' => 'X" autofocus x="',
    ];
    $resultado = DynamicTranslationsHelper::acceptTranslations(array_keys($rechazables), $rechazables);
    $motivo = fn (string $clave): ?string => $resultado['rejected'][$clave] ?? null;
    //DISCRIMINANTE de la guarda: sin la regla del esqueleto, todas estas pasarían como aceptadas.
    $check($motivo('Hola <b>mundo</b>') === 'estructura-distinta', 'una «"» de más: rechazada', var_export($motivo('Hola <b>mundo</b>'), true));
    $check($motivo('Negrita <b>aquí</b>') === 'estructura-distinta', 'un atributo nuevo: rechazado', var_export($motivo('Negrita <b>aquí</b>'), true));
    $check($motivo('Ver <a href="/x">aquí</a>') === 'estructura-distinta', 'un href cambiado: rechazado', var_export($motivo('Ver <a href="/x">aquí</a>'), true));
    $check($motivo('Abrir <a href="/x">enlace</a>') !== null, 'un onerror metido fuera de la etiqueta: rechazado', var_export($motivo('Abrir <a href="/x">enlace</a>'), true));
    $check($motivo('Cerrar <a href="/x">enlace</a>') === 'estructura-distinta', 'comillas y un atributo metidos fuera de la etiqueta: rechazado', var_export($motivo('Cerrar <a href="/x">enlace</a>'), true));
    $check($motivo('Uno <i>dos</i>') === 'estructura-distinta', 'un «>» suelto de más: rechazado', var_export($motivo('Uno <i>dos</i>'), true));
    $check($motivo('Nombre del campo') !== null, 'comillas y un onfocus en una clave que no las trae (pintada en un atributo): rechazada', var_export($motivo('Nombre del campo'), true));
    $check($motivo('Apellido del campo') === 'estructura-distinta', 'comillas en una clave que no las trae (pintada en un atributo): rechazada', var_export($motivo('Apellido del campo'), true));
    $check($resultado['accepted'] === [], 'ninguna de las anteriores se acepta', json_encode($resultado['accepted'], JSON_UNESCAPED_UNICODE) ?: null);
    echoTerminal(' ');

    //──── 5. Etiquetas con «>» entre comillas, on…= fuera de etiqueta y marcadores ──────
    echoTerminal('[5/7] Un «>» entre comillas no cierra la etiqueta, on…= se rechaza en cualquier sitio y los marcadores se conservan');

    $casos = [
        'Título <span title="a>b">Hola</span>' => 'Title <span title="a>" onmouseover=x(1) >Hola</span>',
        'Aviso <span title="a>b">Hola</span>' => 'Notice <span title="a>" autofocus>Hola</span>',
        'Etiqueta del campo' => "x' onmouseover='x(1)'",
        'Hola "mundo" aquí' => 'Hola " onmouseover="x(1)"',
        'Ponemos on= aquí, con salmón=rico' => 'We put on= here, with saumon=bon',
        'Hola %s' => 'Hello %s %s',
        'Saludo %s' => 'Greeting %999999999s',
        'Hola ${x}' => 'Hello',
        '%1$s de %2$s' => '%2$s of %1$s',
        '50 % de descuento' => '50 % de réduction',
        '30 % de recargo' => '30% surcharge',
        'Fue contactado desde %s' => 'Contacted from % s ',
    ];
    $resultado = DynamicTranslationsHelper::acceptTranslations(array_keys($casos), $casos);
    $motivo = fn (string $clave): ?string => $resultado['rejected'][$clave] ?? null;
    $check($motivo('Título <span title="a>b">Hola</span>') !== null, 'un «>» dentro de title y un onmouseover después: rechazado', var_export($motivo('Título <span title="a>b">Hola</span>'), true));
    //DISCRIMINANTE de la etiqueta con comillas: sin ella, «<span title="a>» se toma por la etiqueta entera y esto pasa.
    $check($motivo('Aviso <span title="a>b">Hola</span>') === 'estructura-distinta', 'un «>» dentro de title y un atributo colado: rechazado', var_export($motivo('Aviso <span title="a>b">Hola</span>'), true));
    //DISCRIMINANTE de on…= en cualquier sitio: sin «<» delante, la regla vieja no lo veía.
    $check($motivo('Etiqueta del campo') === 'atributo-on', "x' onmouseover='x(1)': rechazado", var_export($motivo('Etiqueta del campo'), true));
    $check($motivo('Hola "mundo" aquí') === 'atributo-on', 'Hola " onmouseover="x(1)" con clave de dos «"»: rechazado', var_export($motivo('Hola "mundo" aquí'), true));
    $check(isset($resultado['accepted']['Ponemos on= aquí, con salmón=rico']), '«on=» y «salmón=» en texto normal: se aceptan', var_export($motivo('Ponemos on= aquí, con salmón=rico'), true));
    //DISCRIMINANTE de los marcadores: sin la regla, los tres pasarían.
    $check($motivo('Hola %s') === 'marcadores-distintos', 'un %s de más: rechazado', var_export($motivo('Hola %s'), true));
    $check($motivo('Saludo %s') === 'marcadores-distintos', '%999999999s en lugar de %s: rechazado', var_export($motivo('Saludo %s'), true));
    $check($motivo('Hola ${x}') === 'marcadores-distintos', 'un ${x} perdido: rechazado', var_export($motivo('Hola ${x}'), true));
    $check(isset($resultado['accepted']['%1$s de %2$s']), '%1$s y %2$s reordenados: se aceptan', var_export($motivo('%1$s de %2$s'), true));
    //Para sprintf «50 % de» es «% d»: la traducción lo conserva o se rechaza.
    $check(isset($resultado['accepted']['50 % de descuento']), '«50 % de» conservado («% d» para sprintf): se acepta', var_export($motivo('50 % de descuento'), true));
    $check($motivo('30 % de recargo') === 'marcadores-distintos', '«30 % de» → «30% surcharge» («% d» → «% s»): rechazado', var_export($motivo('30 % de recargo'), true));
    $check(isset($resultado['accepted']['Fue contactado desde %s']), '«% s» cuenta como %s: se acepta', var_export($motivo('Fue contactado desde %s'), true));
    echoTerminal(' ');

    //──── 6. Marcadores con los que sprintf lanzaría ─────────────────────────────────────
    echoTerminal('[6/7] Lo que haría lanzar a sprintf(__(…)) no se acepta, aunque la clave lo traiga igual');

    //Con la clave 'Hola %s', cada uno de estos hace que sprintf($valor, 'X') lance (ArgumentCountError o ValueError).
    $lanzan = ['%h', '%H', '%ls', '% sabor', '%*s', '%.*s', '%y', '%', '%5'];
    foreach ($lanzan as $sufijo) {
        $valor = "Hello %s {$sufijo}";
        $resultado = DynamicTranslationsHelper::acceptTranslations(['Hola %s'], ['Hola %s' => $valor]);
        //DISCRIMINANTE del lector fiel a sprintf: con el anterior, los nueve pasaban.
        $check(($resultado['rejected']['Hola %s'] ?? null) === 'marcadores-distintos', "'Hola %s' → '{$valor}': rechazado", var_export($resultado['rejected']['Hola %s'] ?? null, true));
    }
    //El relleno «'» toma UN byte en sprintf: con «ñ» lee el segundo byte como conversión y lanza.
    $resultado = DynamicTranslationsHelper::acceptTranslations(['Hola %s'], ['Hola %s' => "Hello %'ñs"]);
    $check(($resultado['rejected']['Hola %s'] ?? null) === 'marcadores-distintos', "DISCRIMINANTE: 'Hola %s' → 'Hello %'ñs' (relleno de varios bytes): rechazado", var_export($resultado['rejected']['Hola %s'] ?? null, true));
    $resultado = DynamicTranslationsHelper::acceptTranslations(['Hola %5s'], ['Hola %5s' => "Hello %'*5s"]);
    $check(isset($resultado['accepted']['Hola %5s']), "'Hola %5s' → 'Hello %'*5s' (relleno ASCII): se acepta", var_export($resultado['rejected']['Hola %5s'] ?? null, true));
    $resultado = DynamicTranslationsHelper::acceptTranslations(['Total %y', 'Quedan 5 %'], ['Total %y' => 'Total %y', 'Quedan 5 %' => '5 % left %']);
    $check(($resultado['rejected']['Total %y'] ?? null) === 'marcadores-distintos', 'una conversión desconocida se rechaza aunque la clave la traiga igual', var_export($resultado['rejected']['Total %y'] ?? null, true));
    $check(($resultado['rejected']['Quedan 5 %'] ?? null) === 'marcadores-distintos', 'un «%» al final del valor se rechaza aunque la clave lo traiga', var_export($resultado['rejected']['Quedan 5 %'] ?? null, true));
    $resultado = DynamicTranslationsHelper::acceptTranslations(['%1$s de %2$s', 'Hola %ls'], ['%1$s de %2$s' => '%2$s of %1$s', 'Hola %ls' => 'Hello %s']);
    $check(isset($resultado['accepted']['%1$s de %2$s']), '%1$s y %2$s reordenados: se aceptan', var_export($resultado['rejected']['%1$s de %2$s'] ?? null, true));
    $check(isset($resultado['accepted']['Hola %ls']), '«%ls» es «%s» para sprintf (la «l» no consume argumento): se acepta', var_export($resultado['rejected']['Hola %ls'] ?? null, true));
    echoTerminal(' ');

    //──── 7. translateGroup no traduce al idioma por omisión ────────────────────────────
    echoTerminal('[7/7] translateGroup rechaza como destino el idioma por omisión del sitio');

    $validar = new \ReflectionMethod(APIController::class, 'dynamicTranslationsInputError');
    $controlador = new APIController();
    $porOmision = Config::get_default_lang();
    $otro = null;
    foreach (Config::get_allowed_langs() as $idioma) {
        if ($idioma !== $porOmision) {
            $otro = $idioma;
            break;
        }
    }
    $error = $validar->invoke($controlador, $porOmision, 'zz-agente-jrn', ['Hola']);
    //DISCRIMINANTE: sin la comprobación, el idioma por omisión está entre los permitidos y pasa.
    $check($error === __(APIController::LANG_GROUP, 'El idioma de destino es el idioma por omisión del sitio: no se traduce.'), "to={$porOmision} (el idioma por omisión): rechazado", var_export($error, true));
    $check($otro !== null && $validar->invoke($controlador, $otro, 'zz-agente-jrn', ['Hola']) === null, 'otro idioma permitido (' . var_export($otro, true) . '): pasa la validación');
    echoTerminal(' ');

    //──── Balance ───────────────────────────────────────────────────────────────────────
    echoTerminal(str_repeat('=', 80));
    echoTerminal(" BALANCE FINAL: {$passed}/" . ($passed + $failed) . " PASADAS ");
    echoTerminal(str_repeat('=', 80));
    echoTerminal('');
    echoTerminal('[TEST:DynamicTranslations] Suite finalizada.', true, "\r\n", $failed === 0 ? '32' : '31');
    echoTerminal('');

    return [
        'success' => $failed === 0,
        'message' => $failed === 0
            ? "Las traducciones dinámicas solo aceptan lo que conserva la forma ({$passed} comprobaciones)."
            : "{$failed} comprobaciones fallaron.",
    ];

})->setDescription($cliTaskDescription)->setEffects([CliActions::EFFECT_NONE])->register();
