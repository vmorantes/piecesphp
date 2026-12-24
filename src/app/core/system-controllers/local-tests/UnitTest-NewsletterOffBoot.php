<?php

//H381: la temporal tapa la tabla solo en esta conexión; apagar de verdad pide constants.php, así que las rutas se miran en el código.
//@areas src/app/classes/Newsletter/

use Newsletter\Mappers\NewsletterSuscriberMapper;
use Newsletter\NewsletterRoutes;
use Newsletter\Seeds\NewsletterSuscribersSeeder;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Terminal\CliActions;
use Terminal\Seeding\SeedPlanner;

CliActions::make('unit-tests:core/newsletter-off-boot', function ($args) {

    echoTerminal("\e[33m[TEST:newsletter-off-boot] Con el boletín apagado, la siembra no toca su tabla\e[39m");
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

    echoTerminal('[0] El registro de rutas y la suscripción desde el contacto, en el código');
    $check(str_contains($code('app/classes/Newsletter/NewsletterRoutes.php'), 'if (self::ENABLE) { NewsletterController::routes($groupAdministration, $groupPublic, ProjectStart::publicData());'), '0a las rutas del boletín se registran dentro de la condición sobre ENABLE');
    $contacto = $code('app/controller/ContactFormsController.php');
    $guarda = 'if ($sent && NewsletterRoutes::ENABLE && filter_var(trim($email), \\FILTER_VALIDATE_EMAIL) !== false && !NewsletterSuscriberMapper::existByEmail(trim($email))) {';
    $posGuarda = strpos($contacto, $guarda);
    $posMapper = strpos($contacto, 'new NewsletterSuscriberMapper()');
    $check($posGuarda !== false && $posMapper !== false && $posGuarda < $posMapper && substr_count($contacto, 'new NewsletterSuscriberMapper()') === 1, '0b el formulario de contacto solo suscribe (escribe en la tabla) dentro de la condición sobre ENABLE', $posGuarda === false ? 'sin la guarda' : '');
    $check(str_contains($code('app/controller/PublicAreaController.php'), "'addSuscriberURL' => NewsletterController::routeName('add', [], true),"), '0c la zona pública pide la URL del alta en silencio: apagado, la ruta no existe y no falla');
    $check(str_contains($code('app/classes/Newsletter/Seeds/NewsletterSuscribersSeeder.php'), 'public function enabled(): bool { return NewsletterRoutes::enabled(); }'), '0d su sembrador mira NewsletterRoutes::enabled()');

    $database = (new BaseModel())->getDatabase();
    $pdoDelMapper = NewsletterSuscriberMapper::model()->getDatabase();
    if (!$check($database !== null && $pdoDelMapper !== null, 'c1 hay conexión a la base')) {
        return $balance();
    }
    $conexion = fn ($pdo): int => (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    //La temporal solo tapa en su conexión: el mapper y esta prueba tienen que compartirla.
    if (!$check($conexion($database) === $conexion($pdoDelMapper), 'c2 CANARIO: el mapper del boletín y la prueba usan la misma conexión')) {
        return $balance();
    }

    $tabla = NewsletterSuscriberMapper::TABLE;
    //Sin la tabla (el módulo apagado desde el principio), la temporal la crea en vez de taparla: la prueba vale igual.
    $existia = $sinError(fn () => $database->query("SELECT 1 FROM `{$tabla}` LIMIT 1")->fetchAll())['ok'];
    $tapada = false;
    $antes = NewsletterRoutes::swapEnabledForTesting(null);
    try {
        $database->exec("CREATE TEMPORARY TABLE `{$tabla}` (zz_sin_columnas INT)");
        $tapada = true;
        $lectura = $sinError(fn () => $database->query("SELECT id FROM `{$tabla}` LIMIT 1")->fetchAll());
        $check(!$lectura['ok'], 'c3 CANARIO: con la tabla tapada, leerla falla', $lectura['ok'] ? 'no falló' : '');

        echoTerminal('');
        echoTerminal('[1] Encendido');
        if (!NewsletterRoutes::ENABLE) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m 1a-1b: esta instalación tiene el boletín apagado.");
        } else {
            NewsletterRoutes::swapEnabledForTesting(true);
            $check(in_array(NewsletterSuscribersSeeder::class, $sembradores(), true), '1a CANARIO: encendido, su sembrador entra en la siembra');
            $r = $sinError($contarSembrado);
            $check(!$r['ok'], '1b CANARIO: encendido, contar lo sembrado lee la tabla (falla contra la tapada)', $r['ok'] ? 'no falló' : '');
        }

        echoTerminal('');
        echoTerminal('[2] Apagado');
        NewsletterRoutes::swapEnabledForTesting(false);
        $check(!NewsletterRoutes::enabled(), '2a NewsletterRoutes::enabled() dice apagado');
        $check(!(new NewsletterSuscribersSeeder())->enabled(), '2b su sembrador dice apagado');
        $check(!in_array(NewsletterSuscribersSeeder::class, $sembradores(), true), '2c su sembrador no entra en la siembra');
        $r = $sinError($contarSembrado);
        $check($r['ok'], '2d contar lo sembrado (gates, seed) no toca la tabla', $r['error']);
    } catch (\Throwable $e) {
        $check(false, 'c0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        NewsletterRoutes::swapEnabledForTesting($antes);
        if ($tapada) {
            $database->exec("DROP TEMPORARY TABLE IF EXISTS `{$tabla}`");
        }
        $real = $sinError(fn () => $database->query("SELECT COUNT(*) FROM `{$tabla}`")->fetchColumn());
        $check($existia ? $real['ok'] : !$real['ok'], $existia ? 'z1 la tabla real vuelve a verse en esta conexión' : 'z1 no había tabla, y la temporal ya no está', $real['error']);
    }

    return $balance();

})->setDescription('H381: con el boletín apagado, su sembrador no entra en la siembra y contar lo sembrado no toca su tabla (tapada en la sesión por una temporal); las rutas y la suscripción del contacto, mirado en el código.')->setEffects([CliActions::EFFECT_DATABASE])->register();
