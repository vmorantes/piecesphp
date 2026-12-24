<?php

//H563: cada condición de ConfigConditions, forzada en el proceso, dice por qué no se cumple; y una suite que la declara
//(//@requires-config) no aplica con ese motivo y vuelve a aplicar al reponerla. Solo escribe un temporal (3b).
//@areas nucleo

use PiecesPHP\AdminPanel\HomeDestinationRegistry;
use PiecesPHP\AI\AICapabilityRegistry;
use PiecesPHP\Core\Config;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserTypes;
use Terminal\ConfigConditions;

CliActions::make('unit-tests:core/gates-config-conditions', function ($args) {

    echoTerminal("\e[33m[TEST:gates-config-conditions] Lo que no aplica a la configuración se mide, y vuelve a aplicar sola\e[39m");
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
    $suites = rtrim(str_replace('\\', '/', basepath('')), '/') . '/app/core/system-controllers/local-tests/';
    $decide = fn(string $file): array => ConfigConditions::evaluate(ConfigConditions::declaredBy($suites . $file));

    //Cada caso: la condición, cómo se fuerza y cómo se repone. Con la configuración de fábrica todas se cumplen.
    $langs = new \ReflectionProperty(Config::class, 'appAllowedLangs');
    $tipos = require UserTypes::file();
    //Sobre el archivo del proyecto. Un 2 que siguiera en retire, o declarado dos veces, sería un error del archivo y
    //regiría la versión buena: la condición forzada no cambiaría (un clon con retire [2]).
    $conGeneral = function (array $cambios) use ($tipos): void {
        $data = is_array($tipos) ? $tipos : ['types' => [], 'retire' => []];
        $general = UsersModel::TYPE_USER_GENERAL;
        $propio = [];
        $data['types'] = array_values(array_filter(is_array($data['types'] ?? null) ? $data['types'] : [], function ($tipo) use ($general, &$propio): bool {
            if (is_array($tipo) && ($tipo['id'] ?? null) === $general) {
                $propio = $tipo;
                return false;
            }
            return true;
        }));
        $data['retire'] = array_values(array_filter(is_array($data['retire'] ?? null) ? $data['retire'] : [], fn($codigo): bool => $codigo !== $general));
        $data['types'][] = array_merge($propio, ['id' => $general], $cambios);
        UserTypes::fromArray($data);
    };
    $casos = [
        'public-pages' => [fn() => set_config('public_area', false), fn($antes) => set_config('public_area', $antes), fn() => get_config('public_area')],
        'public-data' => [fn() => set_config('public_area', false), fn($antes) => set_config('public_area', $antes), fn() => get_config('public_area')],
        'ai:translation' => [fn() => AICapabilityRegistry::remove('translation'), fn($antes) => AICapabilityRegistry::swapForTesting($antes), function () { $copia = AICapabilityRegistry::swapForTesting(); AICapabilityRegistry::swapForTesting($copia); return $copia; }],
        'lang:en' => [fn() => $langs->setValue(null, ['es']), fn($antes) => $langs->setValue(null, $antes), fn() => $langs->getValue()],
        'general-organization' => [fn() => $conGeneral(['organization' => false]), fn() => UserTypes::reload(), fn() => null],
        'general-profile' => [fn() => $conGeneral(['profile' => false]), fn() => UserTypes::reload(), fn() => null],
        'factory-label:' . UsersModel::TYPE_USER_GENERAL => [fn() => $conGeneral(['label' => 'General']), fn() => UserTypes::reload(), fn() => null],
        'type:' . UsersModel::TYPE_USER_INSTITUCIONAL => [fn() => UserTypes::fromArray(['types' => [], 'retire' => [UsersModel::TYPE_USER_INSTITUCIONAL]]), fn() => UserTypes::reload(), fn() => null],
        'creatable:' . UsersModel::TYPE_USER_ADMIN_ORG => [fn() => UserTypes::fromArray(['types' => [['id' => UsersModel::TYPE_USER_ADMIN_ORG, 'creatable' => false]], 'retire' => []]), fn() => UserTypes::reload(), fn() => null],
        //Un proyecto puede haber registrado ya el inicio del 0: se sustituye (register() lanzaría) y swapForTesting lo repone.
        'factory-home:' . UsersModel::TYPE_USER_ROOT => [fn() => HomeDestinationRegistry::has(UsersModel::TYPE_USER_ROOT) ? HomeDestinationRegistry::replace(UsersModel::TYPE_USER_ROOT, fn($request, $response) => null) : HomeDestinationRegistry::register(UsersModel::TYPE_USER_ROOT, fn($request, $response) => null), fn($antes) => HomeDestinationRegistry::swapForTesting($antes), function () { $copia = HomeDestinationRegistry::swapForTesting(); HomeDestinationRegistry::swapForTesting($copia); return $copia; }],
    ];

    echoTerminal('[1] Cada condición: se cumple de fábrica, no se cumple forzada y vuelve a cumplirse al reponerla');
    foreach ($casos as $condicion => [$forzar, $reponer, $guardar]) {
        $antes = $guardar();
        //En una instalación que ya no la cumple, 1a y 1c no tienen nada que comprobar; 1b sigue.
        $deEntrada = ConfigConditions::unmet($condicion);
        try {
            if ($deEntrada !== null) {
                echoTerminal("   \e[33m[OMITIDA]\e[39m 1a y 1c {$condicion}: {$deEntrada}.");
            } else {
                $check(true, "1a {$condicion}: se cumple con la configuración de fábrica");
            }
            $forzar();
            $motivo = ConfigConditions::unmet($condicion);
            $check(is_string($motivo) && $motivo !== '', "1b {$condicion}: forzada, dice por qué no", (string) $motivo);
        } finally {
            $reponer($antes);
        }
        if ($deEntrada === null) {
            $check(ConfigConditions::unmet($condicion) === null, "1c {$condicion}: repuesta, se cumple otra vez", (string) ConfigConditions::unmet($condicion));
        }
    }

    echoTerminal('');
    echoTerminal('[2] La cabecera //@requires-config: lo que gates decide con una suite que la declara');
    foreach (['UnitTest-PublicationsTrueUrl.php' => 'public-pages', 'UnitTest-SeoMetadata.php' => 'lang:en'] as $archivo => $condicion) {
        [$forzar, $reponer, $guardar] = $casos[$condicion];
        $check(in_array($condicion, ConfigConditions::declaredBy($suites . $archivo), true), "2a {$archivo} declara {$condicion}", implode(' ', ConfigConditions::declaredBy($suites . $archivo)));
        $deEntrada = $decide($archivo)['reason'];
        if ($deEntrada !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 2b y 2d {$archivo}: {$deEntrada}.");
        } else {
            $check($decide($archivo) === ['invalid' => [], 'reason' => null], "2b {$archivo}: de fábrica, gates la corre");
        }
        $antes = $guardar();
        try {
            $forzar();
            $decision = $decide($archivo);
            $check(is_string($decision['reason']) && str_starts_with($decision['reason'], "{$condicion}: "), "2c {$archivo}: forzada, NO APLICA con su motivo", (string) $decision['reason']);
        } finally {
            $reponer($antes);
        }
        if ($deEntrada === null) {
            $check($decide($archivo)['reason'] === null, "2d {$archivo}: repuesta, gates vuelve a correrla");
        }
    }

    echoTerminal('');
    echoTerminal('[3] Lo mal escrito no se calla: es un fallo, no una omisión');
    $invalida = ConfigConditions::evaluate(['public-pages', 'idioma:en', 'type:doce']);
    $check($invalida['invalid'] === ['idioma:en', 'type:doce'] && $invalida['reason'] === null, '3a una condición desconocida y un tipo que no es número salen como inválidas', json_encode($invalida) ?: '');
    $check(ConfigConditions::unmet('constant:PHP_VERSION') !== null && ConfigConditions::unmet('constant:ZZ_GATES_SIN_DEFINIR') !== null && ConfigConditions::unmet('constant:FILE_MANAGER_MODULE') === (FILE_MANAGER_MODULE === true ? null : ConfigConditions::unmet('constant:FILE_MANAGER_MODULE')),
        '3c constant: no basta con estar definida, tiene que valer true; sin definir tampoco cumple');
    $temporal = tempnam(sys_get_temp_dir(), 'zz-gates-config-');
    $escrito = $temporal !== false && file_put_contents($temporal, "<?php\n//@requires-config public-pages  lang:en\n//@requires-config lang:en\nCliActions::make('x', fn() => null);\n//@requires-config ai:translation\n") !== false;
    $check($escrito && ConfigConditions::declaredBy((string) $temporal) === ['public-pages', 'lang:en'], '3b se leen varias por línea, sin repetir, y solo las de la cabecera', json_encode($escrito ? ConfigConditions::declaredBy((string) $temporal) : null) ?: '');
    if ($temporal !== false && is_file($temporal)) {
        //RETORNO-IGNORADO: lo comprueba z1.
        unlink($temporal);
    }
    $check($temporal === false || !is_file($temporal), 'z1 el temporal de 3b se borra');

    echoTerminal('');
    echoTerminal('[4] Un proyecto que ya registra el inicio del 0: forzar no lanza y repone el suyo');
    [$forzar, $reponer, $guardar] = $casos['factory-home:' . UsersModel::TYPE_USER_ROOT];
    $registroOriginal = HomeDestinationRegistry::swapForTesting();
    $delProyecto = fn($request, $response) => null;
    try {
        HomeDestinationRegistry::swapForTesting([UsersModel::TYPE_USER_ROOT => ['destination' => $delProyecto, 'onlyApproved' => true]]);
        $antes = $guardar();
        $forzado = null;
        try {
            $forzar();
        } catch (\Throwable $e) {
            $forzado = get_class($e) . ': ' . $e->getMessage();
        } finally {
            $reponer($antes);
        }
        $check($forzado === null, '4a con el inicio del 0 ya registrado, forzar la condición no lanza', (string) $forzado);
        $repuesto = HomeDestinationRegistry::swapForTesting();
        HomeDestinationRegistry::swapForTesting($repuesto);
        $check(($repuesto[UsersModel::TYPE_USER_ROOT]['destination'] ?? null) === $delProyecto, '4b y al reponer vuelve el destino del proyecto, no el de la prueba');
    } finally {
        HomeDestinationRegistry::swapForTesting($registroOriginal);
    }

    $total = $passed + $failed;
    echoTerminal(' ');
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setEffects([CliActions::EFFECT_FILES])->setDescription('H563: cada condición de ConfigConditions forzada en el proceso dice por qué no se cumple y vuelve a cumplirse al reponerla; una suite con //@requires-config no aplica con su motivo y vuelve a correr; lo mal escrito sale como inválido.')->register();
