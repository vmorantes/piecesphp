<?php

//H381: las temporales tapan las tablas solo en esta conexión; apagar de verdad pide constants.php, así que las rutas se miran en el código.
//@areas src/app/classes/Forms/
//@areas src/app/classes/Documents/

use Documents\Seeds\DocumentsSeeder;
use Forms\Categories\CategoriesRoutes;
use Forms\Categories\Mappers\CategoriesMapper;
use Forms\DocumentTypes\DocumentTypesRoutes;
use Forms\DocumentTypes\Mappers\DocumentTypesMapper;
use Forms\FormsRoutes;
use Forms\Seeds\DocumentTypesSeeder;
use Forms\Seeds\FormCategoriesSeeder;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use Terminal\Seeding\SeedPlanner;

CliActions::make('unit-tests:core/forms-off-boot', function ($args) {

    echoTerminal("\e[33m[TEST:forms-off-boot] Con Formularios apagado, la siembra no toca sus tablas\e[39m");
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
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };
    $sinError = function (callable $paso) {
        try {
            return ['ok' => true, 'valor' => $paso(), 'error' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'valor' => null, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200)];
        }
    };
    /** Código de un archivo sin comentarios: una mención en un comentario no es una guarda. */
    $code = function (string $relative): string {
        $clean = '';
        foreach (token_get_all((string) file_get_contents(basepath($relative))) as $token) {
            if (is_array($token)) {
                if ($token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT) {
                    $clean .= $token[1];
                }
            } else {
                $clean .= $token;
            }
        }
        return (string) preg_replace('/\s+/', ' ', $clean);
    };
    $sembradores = fn (): array => array_map('get_class', SeedPlanner::discover('all'));
    //Lo que hace gates al contar lo sembrado: lee la tabla de cada sembrador que corre.
    $contarSembrado = fn (): int => array_sum(array_map('count', SeedPlanner::seededIds(SeedPlanner::order(SeedPlanner::discover('all')))));
    $suyos = [FormCategoriesSeeder::class, DocumentTypesSeeder::class, DocumentsSeeder::class];

    echoTerminal('[0] El registro de rutas y los subinterruptores, en el código');
    $check(str_contains($code('app/classes/Forms/FormsRoutes.php'), 'if (self::ENABLE) { CategoriesRoutes::routes($groupAdministration); DocumentTypesRoutes::routes($groupAdministration);'), '0a las rutas de las categorías y de los tipos se registran dentro de la condición sobre FormsRoutes::ENABLE');
    $check(str_contains($code('app/classes/Forms/Categories/CategoriesRoutes.php'), 'if (self::ENABLE) { $groupAdministration = CategoriesController::routes($groupAdministration);'), '0b las de las categorías, además, dentro de la suya');
    $check(str_contains($code('app/classes/Forms/DocumentTypes/DocumentTypesRoutes.php'), 'if (self::ENABLE) { $groupAdministration = DocumentTypesController::routes($groupAdministration);'), '0c las de los tipos, además, dentro de la suya');
    $check(str_contains($code('app/classes/Forms/Categories/CategoriesRoutes.php'), 'return FORMS_MODULE_CATEGORIES_ENABLE && FormsRoutes::enabled();'), '0d CategoriesRoutes::enabled() mira su subinterruptor y el de Formularios');
    $check(str_contains($code('app/classes/Forms/DocumentTypes/DocumentTypesRoutes.php'), 'return FORMS_MODULE_DOCUMENTS_TYPES_ENABLE && DocumentsRoutes::switchedOn() && FormsRoutes::enabled();'), '0e DocumentTypesRoutes::enabled() mira su subinterruptor, el de Documentos (sin la cadena) y el de Formularios');
    $check(str_contains($code('app/classes/Forms/Seeds/FormCategoriesSeeder.php'), 'public function enabled(): bool { return CategoriesRoutes::enabled(); }'), '0f el sembrador de categorías mira CategoriesRoutes::enabled()');
    $check(str_contains($code('app/classes/Forms/Seeds/DocumentTypesSeeder.php'), 'public function enabled(): bool { return DocumentTypesRoutes::enabled(); }'), '0g el sembrador de tipos mira DocumentTypesRoutes::enabled()');
    $check(str_contains($code('app/classes/PiecesPHP/AdminPanel/Views/panel/pages/design-sheet/index.php'), '\\Forms\\Categories\\CategoriesRoutes::ENABLE ? \\Forms\\Categories\\Controllers\\CategoriesController::routeName(\'list\') : \'\''), '0h la hoja de diseño solo enlaza las categorías con su módulo encendido');

    $database = (new BaseModel())->getDatabase();
    $pdoCategorias = CategoriesMapper::model()->getDatabase();
    $pdoTipos = DocumentTypesMapper::model()->getDatabase();
    if (!$check($database !== null && $pdoCategorias !== null && $pdoTipos !== null, 'c1 hay conexión a la base')) {
        return $balance();
    }
    $conexion = fn ($pdo): int => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    //La temporal solo tapa en su conexión: los mappers y esta prueba tienen que compartirla.
    if (!$check($conexion($database) === $conexion($pdoCategorias) && $conexion($database) === $conexion($pdoTipos), 'c2 CANARIO: los mappers de Formularios y la prueba usan la misma conexión')) {
        return $balance();
    }

    $tablas = [CategoriesMapper::TABLE, DocumentTypesMapper::TABLE];
    //Sin la tabla (el módulo apagado desde el principio), la temporal la crea en vez de taparla: la prueba vale igual.
    $existian = [];
    foreach ($tablas as $tabla) {
        $existian[$tabla] = $sinError(fn () => $database->query("SELECT 1 FROM `{$tabla}` LIMIT 1")->fetchAll())['ok'];
    }
    $tapadas = [];
    $antes = FormsRoutes::swapEnabledForTesting(null);
    try {
        foreach ($tablas as $tabla) {
            $database->exec("CREATE TEMPORARY TABLE `{$tabla}` (zz_sin_columnas INT)");
            $tapadas[] = $tabla;
            $lectura = $sinError(fn () => $database->query("SELECT id FROM `{$tabla}` LIMIT 1")->fetchAll());
            $check(!$lectura['ok'], "c3 CANARIO: con {$tabla} tapada, leerla falla", $lectura['ok'] ? 'no falló' : '');
        }

        echoTerminal('');
        echoTerminal('[1] Encendido');
        if (!CategoriesRoutes::ENABLE || !DocumentTypesRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 1a-1b: esta instalación tiene apagados Formularios o uno de sus subinterruptores.");
        } else {
            FormsRoutes::swapEnabledForTesting(true);
            $dentro = array_values(array_intersect([FormCategoriesSeeder::class, DocumentTypesSeeder::class], $sembradores()));
            $check(count($dentro) === 2, '1a CANARIO: encendido, sus dos sembradores entran en la siembra', implode(', ', $dentro));
            $r = $sinError($contarSembrado);
            $check(!$r['ok'], '1b CANARIO: encendido, contar lo sembrado lee sus tablas (falla contra las tapadas)', $r['ok'] ? 'no falló' : '');
        }

        echoTerminal('');
        echoTerminal('[2] Apagado');
        FormsRoutes::swapEnabledForTesting(false);
        $check(!FormsRoutes::enabled() && !CategoriesRoutes::enabled() && !DocumentTypesRoutes::enabled(), '2a Formularios, sus categorías y sus tipos dicen apagado');
        $check(!(new FormCategoriesSeeder())->enabled() && !(new DocumentTypesSeeder())->enabled() && !(new DocumentsSeeder())->enabled(), '2b los sembradores de categorías, tipos y documentos dicen apagado');
        $fuera = array_values(array_intersect($suyos, $sembradores()));
        $check($fuera === [], '2c ninguno de los tres entra en la siembra', implode(', ', $fuera));
        $r = $sinError($contarSembrado);
        $check($r['ok'], '2d contar lo sembrado (gates, seed) no toca sus tablas', $r['error']);
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        FormsRoutes::swapEnabledForTesting($antes);
        foreach ($tapadas as $tabla) {
            $database->exec("DROP TEMPORARY TABLE IF EXISTS `{$tabla}`");
        }
        foreach ($tablas as $tabla) {
            $real = $sinError(fn () => $database->query("SELECT COUNT(*) FROM `{$tabla}`")->fetchColumn());
            $check($existian[$tabla] ? $real['ok'] : !$real['ok'], $existian[$tabla] ? "z1 {$tabla}: la real vuelve a verse en esta conexión" : "z1 {$tabla}: no había tabla, y la temporal ya no está", $real['error']);
        }
    }

    return $balance();

})->setDescription('H381: con Formularios apagado, los sembradores de categorías, tipos de documento y documentos no entran en la siembra y contar lo sembrado no toca sus tablas (tapadas en la sesión por temporales); las rutas y los subinterruptores, mirado en el código.')->setEffects([CliActions::EFFECT_DATABASE])->register();
