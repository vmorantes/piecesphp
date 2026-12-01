<?php

//H381: la temporal tapa la tabla solo en esta conexión; apagar de verdad pide constants.php, así que las rutas se miran en el código.
//@areas src/app/classes/Documents/
//@areas src/app/classes/Forms/

use Documents\DocumentsRoutes;
use Documents\Mappers\DocumentsMapper;
use Documents\Seeds\DocumentsSeeder;
use Forms\DocumentTypes\DocumentTypesRoutes;
use Forms\FormsRoutes;
use Forms\Seeds\DocumentTypesSeeder;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use Terminal\Seeding\SeedPlanner;

CliActions::make('unit-tests:core/documents-off-boot', function ($args) {

    echoTerminal("\e[33m[TEST:documents-off-boot] Con Documentos apagado, la siembra no toca su tabla\e[39m");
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

    echoTerminal('[0] El registro de rutas, en el código');
    $rutas = $code('app/classes/Documents/DocumentsRoutes.php');
    $check(str_contains($rutas, 'if (self::ENABLE) { $groupAdministration = DocumentsController::routes($groupAdministration);'), '0a las rutas de Documentos se registran dentro de la condición sobre ENABLE');
    $check(str_contains($rutas, 'const ENABLE = DOCUMENTS_MODULE_ENABLE && DocumentTypesRoutes::ENABLE;'), '0b ENABLE mira su interruptor y el de los tipos de documento');
    $protegidos = $code('app/core/extensions/protected-files.php');
    $check(!str_contains($protegidos, 'DocumentsMapper'), '0c protected-files.php solo protege la carpeta de subidas: no lee la tabla');
    $check(str_contains($code('app/classes/Documents/Seeds/DocumentsSeeder.php'), 'public function enabled(): bool { return DocumentsRoutes::enabled(); }'), '0d su sembrador mira DocumentsRoutes::enabled()');

    $database = (new BaseModel())->getDatabase();
    $pdoDelMapper = DocumentsMapper::model()->getDatabase();
    if (!$check($database !== null && $pdoDelMapper !== null, 'c1 hay conexión a la base')) {
        return $balance();
    }
    $conexion = fn ($pdo): int => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    //La temporal solo tapa en su conexión: el mapper y esta prueba tienen que compartirla.
    if (!$check($conexion($database) === $conexion($pdoDelMapper), 'c2 CANARIO: el mapper de Documentos y la prueba usan la misma conexión')) {
        return $balance();
    }

    $tabla = DocumentsMapper::TABLE;
    //Sin la tabla (el módulo apagado desde el principio), la temporal la crea en vez de taparla: la prueba vale igual.
    $existia = $sinError(fn () => $database->query("SELECT 1 FROM `{$tabla}` LIMIT 1")->fetchAll())['ok'];
    $tapada = false;
    $antes = DocumentsRoutes::swapEnabledForTesting(null);
    $antesFormularios = FormsRoutes::swapEnabledForTesting(null);
    try {
        $database->exec("CREATE TEMPORARY TABLE `{$tabla}` (zz_sin_columnas INT)");
        $tapada = true;
        $lectura = $sinError(fn () => $database->query("SELECT id FROM `{$tabla}` LIMIT 1")->fetchAll());
        $check(!$lectura['ok'], 'c3 CANARIO: con la tabla tapada, leerla falla', $lectura['ok'] ? 'no falló' : '');

        echoTerminal('');
        echoTerminal('[1] Encendido');
        if (!DocumentsRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 1a-1b: esta instalación tiene Documentos (o los tipos de documento) apagados.");
        } else {
            DocumentsRoutes::swapEnabledForTesting(true);
            $check(in_array(DocumentsSeeder::class, $sembradores(), true), '1a CANARIO: encendido, su sembrador entra en la siembra');
            $check(in_array(DocumentTypesSeeder::class, $sembradores(), true), '1c CANARIO: encendido, el de los tipos de documento también');
            $r = $sinError($contarSembrado);
            $check(!$r['ok'], '1b CANARIO: encendido, contar lo sembrado lee la tabla (falla contra la tapada)', $r['ok'] ? 'no falló' : '');
        }

        echoTerminal('');
        echoTerminal('[2] Apagado');
        DocumentsRoutes::swapEnabledForTesting(false);
        $check(!DocumentsRoutes::enabled(), '2a DocumentsRoutes::enabled() dice apagado');
        $check(!(new DocumentsSeeder())->enabled(), '2b su sembrador dice apagado');
        $check(!in_array(DocumentsSeeder::class, $sembradores(), true), '2c su sembrador no entra en la siembra');
        $r = $sinError($contarSembrado);
        $check($r['ok'], '2d contar lo sembrado (gates, seed) no toca la tabla', $r['error']);
        //Los tipos de documento cuelgan de Documentos (DOCUMENTS_MODULE_ENABLE en su ENABLE): apagado, tampoco se siembran.
        $check(!DocumentTypesRoutes::enabled(), '2e DocumentTypesRoutes::enabled() dice apagado');
        $check(!in_array(DocumentTypesSeeder::class, $sembradores(), true), '2f el sembrador de los tipos de documento no entra en la siembra');

        echoTerminal('');
        echoTerminal('[3] Con Formularios apagado, Documentos también (sus tipos de documento son de Formularios)');
        DocumentsRoutes::swapEnabledForTesting(null);
        FormsRoutes::swapEnabledForTesting(false);
        $check(!DocumentsRoutes::enabled(), '3a DocumentsRoutes::enabled() dice apagado');
        $check(!in_array(DocumentsSeeder::class, $sembradores(), true), '3b su sembrador no entra en la siembra');
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        DocumentsRoutes::swapEnabledForTesting($antes);
        FormsRoutes::swapEnabledForTesting($antesFormularios);
        if ($tapada) {
            $database->exec("DROP TEMPORARY TABLE IF EXISTS `{$tabla}`");
        }
        $real = $sinError(fn () => $database->query("SELECT COUNT(*) FROM `{$tabla}`")->fetchColumn());
        $check($existia ? $real['ok'] : !$real['ok'], $existia ? 'z1 la tabla real vuelve a verse en esta conexión' : 'z1 no había tabla, y la temporal ya no está', $real['error']);
    }

    return $balance();

})->setDescription('H381: con Documentos apagado (o Formularios), su sembrador no entra en la siembra y contar lo sembrado no toca su tabla (tapada en la sesión por una temporal); las rutas, mirado en el código.')->setEffects([CliActions::EFFECT_DATABASE])->register();
