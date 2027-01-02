<?php

/**
 * GatesTask.php
 */

namespace Terminal\Tasks;

use PiecesPHP\Core\AppEnvironment;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\DataStructures\IntegerArray;
use PiecesPHP\Core\DataStructures\StringArray;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\Terminal\LoadFailures;
use PiecesPHP\Terminal\Tasks\Abstracts\TerminalTaskAbstract;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Terminal\ConfigConditions;
use Terminal\Distribution;
use Terminal\FormActionFields;
use Terminal\GatesRun;
use Terminal\JsRequestFields;
use Terminal\LaneObserver;
use Terminal\Shell;
use Terminal\TestLeftovers;

/**
 * GatesTask.
 *
 * Corre TODAS las suites y termina en fallo si alguna NO CORRIÓ.
 *
 * Existe por la LEY 13: `scheme-sql-round-trip` se omitió a sí misma durante un día entero
 * —el paquete instalado no traía `createScript()`— y su omisión se reportó dos veces como
 * «8/8» leyendo el número esperado en vez del impreso. Una suite omitida no es un dato
 * neutro: es una puerta que no se abrió. Ver T74.
 *
 * DOS COSAS SE DERIVAN, NINGUNA SE ENUMERA (LEY 11):
 *
 *   - QUÉ SUITES HAY: toda acción declarada bajo `local-tests/` (ver el comentario de la enumeración, más abajo). Una suite nueva entra sola. Hasta el 2026-08-26
 *     fue un prefijo, `unit-tests:core/`, que dejó fuera `functions/systemOutFormatted`. Ver bloque S.
 *   - SI CORRIÓ: se exige la línea de balance que toda suite imprime al terminar. Sin
 *     balance, la suite no llegó al final, y da igual el motivo. No se buscan mensajes de
 *     omisión concretos: eso sería otra lista a mano.
 *
 * @package     Terminal\Tasks
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class GatesTask extends TerminalTaskAbstract
{

    /** Directorio donde viven las suites. QUÉ SUITES HAY sale de aquí, no de una lista. */
    const SUITES_DIRECTORY = 'app/core/system-controllers/local-tests';

    /**
     * Las suites que necesitan algo que NO viaja (ADR 0049), relativo a la raíz. En la distribución, sin eso, dicen
     * `[NO APLICA EN LA DISTRIBUCIÓN]` y no corren; aquí corren y lo que falte es su fallo. Una suite así se añade aquí.
     */
    const SUITE_DISTRIBUTION_REQUIREMENTS = [
        'unit-tests:core/access-without-session' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/backups-screen' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/cors' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/http-client' => ['bin/tools/sumidero-http/router.php'],
        'unit-tests:core/retire-agents' => ['bin/tools/retirar-usuarios.php'],
        'unit-tests:core/clonar-proyecto' => ['bin/clonar-proyecto'],
        'unit-tests:core/lang-missing-english' => ['bin/tools/i18n/llamadas-i18n.js'],
        'unit-tests:core/injected-scripts' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/mail-log-screen' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/logs-viewer' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/actions-log-organization' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/user-sessions' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/logs-hierarchy' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/soft-errors' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/app-key-crypto' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/publications-true-url' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/approval-forms' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/publications-incomplete' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/banners-incomplete' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/login-attempts-organization' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/news-incomplete' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/organizations-incomplete' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/forms-incomplete' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/publications-without-organization' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/users-post-authority' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/other-doors' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/restricted-users' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/auto-approval-status' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/my-organization-profile' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/mcp-external-server' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/mcp-panel-server' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/publications-mcp-tools' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/public-menu-categories' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/route-inventory' => ['files/dev/route-inventory.json'],
        'unit-tests:core/seo-metadata' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/session-revocation' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/site-files' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/sitemap' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/sql-placeholders' => ['bin/censo-sql-concatenado', 'files/dev/sql-concat-declared.json'],
        'unit-tests:core/static-cache' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/static-versions' => [self::PERMISSIONS_MATRIX],
        'unit-tests:core/verify-starts-clean' => [TestLeftovers::BASELINE_FILE],
        //PhpParser solo está en bin/tools/vendor (scan-missing-lang lo usa).
        'unit-tests:core/bundle-and-missing-lang' => ['bin/tools/vendor/autoload.php'],
        'unit-tests:core/fatal-candidates-modules' => ['bin/tools/vendor/autoload.php'],
        'unit-tests:core/scan-missing-lang-options' => ['bin/tools/vendor/autoload.php'],
        //Instrumentos y líneas base de files/dev/ y bin/ que no viajan.
        'unit-tests:core/artefactos' => ['bin/artefactos'],
        'unit-tests:core/form-action-fields' => [FormActionFields::DECLARED_RELATIVE_PATH],
        'unit-tests:core/js-request-fields' => [JsRequestFields::DECLARED_RELATIVE_PATH],
        'unit-tests:core/panel-page-titles' => ['files/dev/forbidden-routes.json'],
        'unit-tests:core/scss-census-ratchet' => ['files/dev/scss-census-baseline.json'],
        'unit-tests:core/session-contract' => ['files/dev/login-user-data-declared.json'],
        'unit-tests:core/traer-tema-check' => ['bin/traer-tema'],
        'unit-tests:core/unstyled-classes' => [VerifyIntegrityTask::UNSTYLED_CLASSES_RELATIVE_PATH],
        'unit-tests:core/without-processes' => [FormActionFields::DECLARED_RELATIVE_PATH],
    ];

    /**
     * Las suites que miran la portada del framework (ADR 0085 §5): en un clon o en la distribución con un sitio propio
     * activo (`$config['public_site']`) no aplican, porque la portada que sirve el proyecto es la suya.
     */
    const SUITES_FRAMEWORK_HOME = ['unit-tests:core/seo-metadata', 'unit-tests:core/injected-scripts', 'unit-tests:core/public-menu-categories'];

    /**
     * Las suites que piden una etiqueta del framework en la historia de git (ADR 0085 §5): un clon no la guarda.
     */
    const SUITES_FRAMEWORK_TAGS = ['unit-tests:core/clone-compare' => 'v10.6.0'];

    /** De dónde sacan la base HTTP las suites que piden por la red, y la variable que la sustituye. */
    /**
     * Las carpetas de módulo (ADR 0062 §2): un cambio dentro de una solo elige las suites de su área. Lista POSITIVA: lo
     * que no está aquí es núcleo y fuerza todas, también un módulo nuevo hasta que alguien lo añada.
     */
    const AREA_MODULES = [
        'src/app/classes/API/',
        'src/app/classes/DataImportExportUtility/',
        'src/app/classes/Directory/',
        'src/app/classes/Documents/',
        'src/app/classes/EventsLog/',
        'src/app/classes/Forms/',
        'src/app/classes/MySpace/',
        'src/app/classes/News/',
        'src/app/classes/Newsletter/',
        'src/app/classes/Organizations/',
        'src/app/classes/Publications/',
        'src/app/classes/ReportsManage/',
        'src/app/classes/SystemApprovals/',
        'src/app/classes/PiecesPHP/BuiltIn/',
        'src/app/classes/PiecesPHP/FileManager/',
        'src/app/classes/PiecesPHP/GoogleReCaptchaV3/',
        'src/app/classes/PiecesPHP/LocalizationSystem/',
        'src/app/classes/PiecesPHP/Logs/',
        'src/app/classes/PiecesPHP/Mcp/',
        'src/app/classes/PiecesPHP/Notifications/',
        'src/app/classes/PiecesPHP/Settings/',
        'src/app/classes/PiecesPHP/SystemStatus/',
        'src/app/classes/PiecesPHP/Tokens/',
    ];

    /** «@areas nucleo»: la suite depende solo del núcleo y no corre con un cambio solo de módulos (ADR 0066). */
    const AREA_CORE = 'nucleo';

    /** La documentación no elige ninguna suite (ADR 0062 §2), y tampoco un `.md` de la raíz. */
    const AREA_DOCUMENTATION = ['.agents/', '.claude/', 'source-docs/'];

    /** Los carriles de lanes=yes: uno en serie para la base, LANES_FREE a la vez para lo que no la toca, y las que van solas. */
    const LANE_BASE = 'base';
    const LANE_FREE = 'libre';
    const LANE_ALONE = 'sola';
    const LANES_FREE = 2;

    /** Lo que se puede escribir en //@lane, y el carril al que lleva. */
    const LANE_MARKS = ['alone' => self::LANE_ALONE, 'base' => self::LANE_BASE];

    /** Tras la primera señal, lo que se espera a que las suites vivas acaben: cortarlas deja sus filas en la base. */
    const LANES_GRACE_SECONDS = 90.0;

    /** @var array<string,int> El proceso vivo de cada carril, para pararlo si gates muere a mitad */
    private static array $laneLeaders = [];

    /** Con menos memoria disponible que esta, lanes=yes corre en serie. */
    const LANES_MIN_MEMORY_KIB = 4 * 1024 * 1024;

    const PERMISSIONS_MATRIX = 'files/dev/permissions-matrix.json';
    const BASE_URL_VARIABLE = 'PCSPHP_WALK_BASE';

    /**
     * Todos los argumentos que lee esta tarea. Uno que no esté aquí no corre nada (H846): sin su entrada, un
     * argumento nuevo se rechaza. core/gates-arguments la compara con los que lee el código.
     */
    const ARGUMENTS = ['only', 'with', 'changed-since', 'areas', 'unchanged', 'leftovers', 'motivo', 'lanes', 'help'];

    /** Las otras formas de pedir la ayuda: la terminal entrega el argumento tal cual se escribió, con sus guiones. */
    const HELP_ALIASES = ['help', '--help', '-h'];

    /**
     * La ayuda: la lista de `help` y la que imprime `gates help` sin correr nada (H207).
     */
    const HELP_LINES = [
        "Corre todas las suites y FALLA si alguna no corrió.\r\n",
        "\tParámetros:\r\n",
        "\t  only=<trozo>   corre solo las suites cuyo nombre lo contenga. Por defecto: todas\r\n",
        "\t  with=external  incluye las que declaran salida a la red o envío de correo\r\n",
        "\t  changed-since=<commit>  solo las suites del área tocada desde ese commit (ADR 0062)\r\n",
        "\t  areas changed-since=<commit>  no corre nada: imprime un JSON con el núcleo tocado, los módulos tocados y el módulo de cada ruta\r\n",
        "\t    unchanged=<json>  (con areas) {archivo: hash de git hash-object o null}: lo que sigue igual no cuenta como cambio\r\n",
        "\t  leftovers=rebase motivo=\"...\"  reescribe la línea base de los restos de prueba\r\n",
        "\t  lanes=yes  corre a la vez las suites que no se estorban: un carril para las que tocan la base, dos para las demás y, al\r\n",
        "\t    final y de una en una, las que van solas (//@lane alone). Por defecto, todas en serie\r\n",
        "\t  help, --help, -h  imprime esta ayuda y no corre nada\r\n",
        "\t  Con un argumento que no sea uno de estos, o con un valor que no le valga, no corre nada y sale con 2\r\n",
    ];

    public function __construct(string $startRoute = '', ?string $namePrefix = null)
    {
        $lastIsBar = last_char($startRoute) == '/';
        if ($startRoute == '/') {
            $startRoute = '';
        } elseif ($lastIsBar) {
            $startRoute = mb_substr($startRoute, 0, mb_strlen($startRoute) - 1);
        }

        $this->description = new StringArray(self::HELP_LINES);
        $this->route = "{$startRoute}/gates[/]";
        $this->controller = self::class . '::main';
        $this->name = ($namePrefix !== null ? $namePrefix . '-' : '') . 'gates';
        $this->alias = null;
        $this->method = 'GET';
        $this->requireLogin = true;
        $this->rolesAllowed = new IntegerArray([UsersModel::TYPE_USER_ROOT]);
        $this->defaultParamsValues = [];
        $this->middlewares = [];
    }

    public static function main(?RequestRoute $requestRoute = null, ?ResponseRoute $responseRoute = null, ?array $parameters = []): void
    {
        $arguments = \PiecesPHP\TerminalData::instance()->arguments();
        $arguments = is_array($arguments) ? $arguments : [];
        $help = rtrim(str_replace("\r\n", "\n", implode('', self::HELP_LINES)));
        if (array_intersect(array_map('strval', array_keys($arguments)), self::HELP_ALIASES) !== []) {
            echoTerminal($help);
            exit(0);
        }
        //Lo primero: un argumento mal escrito no puede arrancar la batería entera sobre esta base (H846).
        $unknown = self::unknownArguments($arguments);
        $problems = [...($unknown !== [] ? ['no se entiende «' . implode('», «', $unknown) . '»'] : []), ...self::invalidValues($arguments)];
        if ($problems !== []) {
            //RETORNO-IGNORADO: el mensaje va a la salida de error y el código de salida es el que cuenta.
            fwrite(STDERR, 'gates: ' . implode('; ', $problems) . ". No se ha corrido ninguna suite.\n{$help}\n");
            exit(2);
        }
        //`areas` no corre ninguna suite ni escribe: su salida es SOLO el JSON, y por eso va antes del título.
        if (array_key_exists('areas', $arguments)) {
            exit(self::printAreas());
        }

        $titleTask = 'Corredor de puertas';
        echoTerminal("\e[32m*** {$titleTask} ***\e[39m");

        //Antes de atender ningún argumento: las suites escriben en la base de ESTA instalación.
        $entorno = self::localOnly();
        echoTerminal('   ' . $entorno['line']);
        if (!$entorno['ok']) {
            echoTerminal("\e[31m*** {$titleTask}, NO SE CORRE NINGUNA SUITE ***\e[39m");
            exit(2);
        }

        //Una extensión de core/session-header-name de una corrida muerta para gates (H426); la de una viva es de otra verificación.
        $sessionLeftovers = self::sessionExtensionLeftovers(basepath('app/config/extensions'));
        $deadLeftovers = array_filter($sessionLeftovers, fn(array $leftover) => !$leftover['alive']);
        foreach (array_filter($sessionLeftovers, fn(array $leftover) => $leftover['alive']) as $leftover) {
            echoTerminal("   extensión de prueba {$leftover['name']}: su corrida {$leftover['run']} sigue viva (otra verificación a mitad de core/session-header-name); se sigue");
        }
        if ($deadLeftovers !== []) {
            echoTerminal("\e[31mERROR:\e[39m quedan extensiones de prueba de core/session-header-name en src/app/config/extensions/; bórralas"
                . ' antes de correr gates (su corrida murió a mitad, o no se lee):');
            foreach ($deadLeftovers as $leftover) {
                echoTerminal('      ' . $leftover['name'] . ($leftover['run'] !== null ? " (corrida {$leftover['run']})" : ' (sin corrida legible)'));
            }
            exit(1);
        }

        $only = \PiecesPHP\TerminalData::instance()->getArgument('only', '');
        $only = is_string($only) ? trim($only) : '';

        $withExternal = \PiecesPHP\TerminalData::instance()->getArgument('with', '') === 'external';

        //Reescribir la línea base vuelve «limpia» una base sucia de un plumazo: pide motivo y lo grita.
        $leftovers = \PiecesPHP\TerminalData::instance()->getArgument('leftovers', '');
        if (is_string($leftovers) && $leftovers === 'rebase') {
            $motivo = \PiecesPHP\TerminalData::instance()->getArgument('motivo', '');
            $motivo = is_string($motivo) ? trim($motivo) : '';
            if ($motivo === '') {
                echoTerminal("\e[31mERROR:\e[39m reescribir la línea base de los restos exige decir por qué:"
                    . ' bin/cli gates leftovers=rebase motivo="..."');
                exit(1);
            }
            $antesDeRebase = TestLeftovers::sweep();
            $comparacion = TestLeftovers::compareToBaseline($antesDeRebase['pares']);
            echoTerminal("\e[33mATENCIÓN: se está reescribiendo la línea base de los restos de prueba.\e[39m");
            echoTerminal('   Lo que había de más: ' . (count($comparacion['sobran']) > 0 ? TestLeftovers::describe($comparacion['sobran']) : 'nada'));
            echoTerminal('   Lo que había de menos: ' . (count($comparacion['faltan']) > 0 ? TestLeftovers::describe($comparacion['faltan']) : 'nada'));
            echoTerminal('   Motivo: ' . $motivo);
            if (!TestLeftovers::rebaseline($motivo)) {
                echoTerminal("\e[31mERROR:\e[39m no se pudo escribir " . TestLeftovers::BASELINE_FILE);
                exit(1);
            }
            echoTerminal("\e[32mLínea base reescrita:\e[39m " . TestLeftovers::BASELINE_FILE . '. El diff de git la enseña.');
            exit(0);
        }

        //UNA SUITE ES UNA ACCIÓN DECLARADA BAJO `local-tests/`. Nada de prefijos: el prefijo
        //ERA una lista de un elemento y se quedó corta —dejaba fuera `functions/` y `tests:`—.
        $suitesDirectory = rtrim(str_replace('\\', '/', basepath('')), '/') . '/' . self::SUITES_DIRECTORY . '/';
        $suites = [];
        $suiteAreas = [];
        $suiteModules = [];
        $suiteConfig = [];
        $suiteFiles = [];
        $suiteLanes = [];
        $repoRoot = rtrim(str_replace('\\', '/', basepath('..')), '/');
        foreach (CliActions::listActionNames() as $name) {
            $action = CliActions::get($name);
            if ($action === null || !str_starts_with($action->definedIn(), $suitesDirectory)) {
                continue;
            }
            if ($only !== '' && mb_strpos($name, $only) === false) {
                continue;
            }
            $suites[] = $name;
            $suiteAreas[$name] = self::areasOf($action->definedIn());
            $suiteModules[$name] = self::requiredModulesOf($action->definedIn());
            $suiteConfig[$name] = ConfigConditions::declaredBy($action->definedIn());
            $suiteLanes[$name] = self::laneMarksOf((string) @file_get_contents($action->definedIn()));
            $suiteFiles[$name] = ltrim(str_replace($repoRoot, '', str_replace('\\', '/', $action->definedIn())), '/');
        }
        sort($suites);

        //─── SELECCIÓN POR ÁREA (ADR 0062): solo con changed-since; sin él, gates es el de siempre ───
        $changedSince = \PiecesPHP\TerminalData::instance()->getArgument('changed-since', '');
        $changedSince = is_string($changedSince) ? trim($changedSince) : '';
        //Sin exec() no corre ninguna suite (cada una es un proceso): elegir por área no cambia nada (H508).
        if ($changedSince !== '' && !Shell::processes()) {
            echoTerminal("\e[33m" . Shell::NOT_APPLICABLE . ' changed-since: ' . Shell::processesReason() . "\e[39m");
            $changedSince = '';
        }
        if ($changedSince !== '') {
            $changed = self::changedFiles($repoRoot, $changedSince);
            if ($changed === null) {
                echoTerminal("\e[31mERROR:\e[39m changed-since=" . $changedSince . ' no es un commit de este repositorio: no se elige «todas» ni'
                    . ' «ninguna» en silencio.');
                exit(1);
            }
            $changedArtifacts = array_values(array_filter($changed['files'], [self::class, 'isInstrumentArtifact']));
            $reads = self::suiteArtifactReads($suiteFiles, $repoRoot, $changedArtifacts);
            $selected = self::selectByArea($suiteAreas, $suiteFiles, $changed['files'], $reads);
            $byReason = ['area' => 0, 'sin-area' => 0, 'su-archivo' => 0, 'nucleo' => 0, 'artefacto' => 0];
            foreach ($selected as $reason) {
                $byReason[str_starts_with($reason, 'artefacto ') ? 'artefacto' : $reason]++;
            }
            $forcing = self::firstCoreChange($suiteFiles, $changed['files']);
            echoTerminal('   SELECCIÓN POR ÁREA desde ' . $changed['short'] . ': ' . count($changed['files']) . ' archivo(s) cambiado(s); corren '
                . count($selected) . ' (área ' . $byReason['area'] . ', sin área ' . $byReason['sin-area'] . ', su archivo '
                . $byReason['su-archivo'] . ', artefacto ' . $byReason['artefacto'] . ', núcleo ' . $byReason['nucleo'] . '); fuera '
                . (count($suites) - count($selected))
                . ($forcing !== null ? '. Las fuerza todas: ' . $forcing . ' no es documentación ni de un módulo de la lista' : '') . '.');
            foreach ($selected as $suite => $reason) {
                if (str_starts_with($reason, 'artefacto ')) {
                    echoTerminal('      ' . $suite . ': ' . $reason);
                }
            }
            $suites = array_values(array_filter($suites, static fn (string $suite): bool => isset($selected[$suite])));
        }

        if (count($suites) === 0) {
            echoTerminal("\e[31mERROR:\e[39m ninguna suite declarada bajo " . self::SUITES_DIRECTORY . ".");
            exit(1);
        }

        //Con la base sembrada, core/seed-round-trip c3 y core/geo-viewer e0 caen sin defecto que arreglar: se para antes de
        //correr nada y se dice la receta (G18-9).
        if (array_intersect($suites, ['unit-tests:core/seed-round-trip', 'unit-tests:core/geo-viewer']) !== []) {
            $missingTables = [];
            $sembradas = array_sum(array_map('count', \Terminal\Seeding\SeedPlanner::seededIds(\Terminal\Seeding\SeedPlanner::order(\Terminal\Seeding\SeedPlanner::discover('all')), $missingTables)));
            foreach ($missingTables as $seeder => $table) {
                echoTerminal("\e[33mSIN TABLA:\e[39m el sembrador {$seeder} no tiene su tabla «{$table}» en esta base: cuenta como nada sembrado.");
            }
            $cargadas = GeoLoadFixtureTask::existingCount();
            if ($sembradas > 0 || $cargadas > 0) {
                echoTerminal("\e[31mBASE SEMBRADA:\e[39m aplica la receta 13 (.agents/context/13-recetas.md) antes de verificar"
                    . " ({$sembradas} fila(s) de la siembra y {$cargadas} de la carga del geovisor).");
                exit(1);
            }
        }

        $root = rtrim(str_replace('\\', '/', basepath('..')), '/');
        //Cada suite corre en su proceso y hereda la corrida por el entorno: lo que escriban en el registro de errores
        //lleva su marca y se poda al terminar (ADR 0063).
        $testRun = GenericHandler::startTestRun();

        $restosPrevios = [];
        $culpables = [];
        $medirRestos = function (GatesRun $run) use (&$restosPrevios, &$culpables): void {
            if ($run->lastRun === null) {
                return;
            }
            $ahora = TestLeftovers::sweep();
            $crecio = TestLeftovers::growth($restosPrevios, $ahora['pares']);
            if (count($crecio) > 0) {
                $culpables[$run->lastRun] = $crecio;
            }
            $restosPrevios = $ahora['pares'];
            $run->lastRun = null;
        };
        $run = new GatesRun($root, $withExternal, $suiteModules, $suiteConfig, $suiteLanes, $medirRestos);

        //UNA SUITE QUE NO CARGÓ NO REGISTRÓ SU ACCIÓN: la enumeración de arriba no la ve. Sin esto
        //desaparecería en silencio y el total saldría verde. Cuenta como fallo, nunca como omitida.
        foreach (LoadFailures::all(LoadFailures::TYPE_SUITE) as $loadFailure) {
            $run->failed[] = $loadFailure['file'];
            echoTerminal("   \e[31m[NO CARGÓ]\e[39m     " . LoadFailures::describe($loadFailure));
        }

        //Se imprime SIEMPRE: sin esta línea, «no había restos» y «no se miró» se leen igual (LEY 18).
        //Y no limpia nada, porque la base no es nuestra para vaciarla (ADR 0047 §1).
        $partida = TestLeftovers::sweep();
        $baseDeclarada = TestLeftovers::baseline();
        $comparacionInicial = TestLeftovers::compareToBaseline($partida['pares']);
        //En la distribución la línea base de restos no viaja: sin ella no hay con qué comparar, y no es culpa del clon.
        $partidaNoAplica = $partida['error'] === null && !$baseDeclarada['existe'] && Distribution::isDistribution();
        $partidaSucia = !$partidaNoAplica && (!$comparacionInicial['limpio'] || $partida['error'] !== null || !$baseDeclarada['existe']);

        echoTerminal('');
        echoTerminal('   RESTOS DE PRUEBA: ' . $partida['columnas'] . ' columna(s) de texto de '
            . $partida['tablas'] . ' tabla(s) barridas buscando «' . TestLeftovers::MARK . '» y «' . TestLeftovers::MARK_UNDERSCORE . '», '
            . $partida['omitidas'] . ' omitida(s) por poder guardar un secreto. No ve un registro sin la marca'
            . ', ni nada fuera de la base.');

        if ($partida['error'] !== null) {
            echoTerminal("   \e[31mPUNTO DE PARTIDA: SUCIO\e[39m — no se pudo contar: " . $partida['error']);
        } elseif ($partidaNoAplica) {
            echoTerminal("   \e[33m" . Distribution::notApplicableLine('punto de partida', [TestLeftovers::BASELINE_FILE]) . "\e[39m");
        } elseif (!$baseDeclarada['existe']) {
            echoTerminal("   \e[31mPUNTO DE PARTIDA: SUCIO\e[39m — falta " . TestLeftovers::BASELINE_FILE
                . ', así que no hay con qué comparar. Se crea con: bin/cli gates leftovers=rebase motivo="..."');
        } elseif ($comparacionInicial['limpio']) {
            //Sin procesos no se emite la palabra LIMPIO: bin/verify la busca para calificar la corrida.
            echoTerminal(Shell::processes()
                ? "   \e[32mPUNTO DE PARTIDA: LIMPIO\e[39m — los restos son exactamente los de la línea base. Esta corrida SÍ vale para avalar una etiqueta."
                : "   \e[33mPUNTO DE PARTIDA: NO APLICA\e[39m — sin procesos no correrá ninguna suite: esta corrida NO vale para avalar una etiqueta.");
        } else {
            echoTerminal("   \e[31mPUNTO DE PARTIDA: SUCIO\e[39m — esta corrida NO vale para avalar una etiqueta.");
            if (count($comparacionInicial['sobran']) > 0) {
                echoTerminal('      sobran:  ' . TestLeftovers::describe($comparacionInicial['sobran']));
            }
            if (count($comparacionInicial['faltan']) > 0) {
                echoTerminal('      faltan:  ' . TestLeftovers::describe($comparacionInicial['faltan'])
                    . '  (algo se llevó parte del banco de pruebas)');
            }
        }
        echoTerminal('');

        $restosPrevios = $partida['pares'];

        $lanes = \PiecesPHP\TerminalData::instance()->getArgument('lanes', '') === 'yes';
        $serialReason = $lanes ? self::lanesUnavailable() : null;
        if ($serialReason !== null) {
            echoTerminal("   \e[33mCARRILES: NO\e[39m — {$serialReason}: todas las suites en serie.");
            $lanes = false;
        }
        $interrupted = null;

        if ($lanes) {
            $jobs = [];
            foreach ($suites as $suite) {
                if ($run->decide($suite)) {
                    $jobs[] = ['suite' => $suite, 'lane' => self::laneFor(CliActions::get($suite)?->getEffects() ?? [], $suiteLanes[$suite]), 'shares' => $suiteLanes[$suite]['shares']];
                }
            }
            $perLane = array_count_values(array_column($jobs, 'lane'));
            [$inBase, $inFree, $inAlone] = [$perLane[self::LANE_BASE] ?? 0, $perLane[self::LANE_FREE] ?? 0, $perLane[self::LANE_ALONE] ?? 0];
            echoTerminal('   CARRILES: base ' . $inBase . ', libre ' . $inFree . ' (' . self::LANES_FREE . ' a la vez), sola ' . $inAlone . '; suman '
                . ($inBase + $inFree + $inAlone) . ' de ' . count($jobs) . ' suite(s) que corren.');
            if ($inBase + $inFree + $inAlone !== count($jobs)) {
                $run->failed[] = 'carriles';
                echoTerminal("   \e[31m[FALLÓ]\e[39m        el reparto en carriles no suma: hay suites sin carril");
            }
            $startedLanes = hrtime(true);
            $run->catchSignals();
            $outcome = self::runInLanes($jobs, $run);
            //Nadie puede faltar en silencio: lo que no dio veredicto es un fallo (LEY 13).
            foreach ($outcome['notRun'] as $suite) {
                $run->failed[] = $suite;
                echoTerminal("   \e[31m[SIN VEREDICTO]\e[39m " . str_pad(str_replace('unit-tests:', '', $suite), 24) . (in_array($suite, $outcome['cut'], true) ? ' se cortó a mitad: puede haber dejado restos' : ' no llegó a correr' . ($outcome['interrupted'] ? ': la corrida se interrumpió' : '')));
            }
            if ($outcome['cut'] !== []) {
                echoTerminal("   \e[31mCORTADAS A MITAD:\e[39m " . implode(', ', $run->shortNames($outcome['cut'])) . '. No llegaron a limpiar: revisa sus restos antes de otra corrida.');
            }
            //Si solo corrieron libres nadie apuntó una última: sin esto no se mediría nada y saldría verde.
            $run->lastRun ??= $jobs !== [] ? 'carril libre' : null;
            ksort($run->laneSeconds);
            echoTerminal('');
            foreach ($run->laneSeconds as $slot => $lane) {
                echoTerminal("   carril {$slot}: {$lane['suites']} suite(s), " . number_format($lane['seconds'], 1, ',', '') . ' s');
            }
            echoTerminal('   carriles, de principio a fin: ' . number_format((hrtime(true) - $startedLanes) / 1e9, 1, ',', '') . ' s');
        } else {
            foreach ($suites as $suite) {
                if (!$run->decide($suite)) {
                    continue;
                }
                $run->beforeSerial($suite);
                $startedAt = hrtime(true);
                $result = self::runSuite($root, $suite);
                $run->report($suite, $result, (hrtime(true) - $startedAt) / 1e9);
            }
        }

        //La última suite también se mide: su vuelta no tiene siguiente que lo haga.
        $medirRestos($run);

        //Se imprime SIEMPRE, también con cero (LEY 18). Una corrida abierta por otro (una gates dentro de otra) no se poda aquí.
        if ($testRun['created']) {
            $pruned = GenericHandler::pruneTestRun($testRun['run']);
            echoTerminal('');
            echoTerminal('   errores de prueba podados: ' . $pruned['entries'] . ' (trazas ' . $pruned['traces'] . ', contadores de suaves '
                . $pruned['soft'] . '; líneas del plano ' . $pruned['plain'] . ', bloques del único ' . $pruned['unique'] . ')'
                . ($pruned['error'] !== null ? " \e[31m— {$pruned['error']}\e[39m" : ''));
        }

        echoTerminal('');
        echoTerminal('   ' . (count($suites) + count(LoadFailures::all(LoadFailures::TYPE_SUITE))) . ' suite(s), ' . count($run->failed) . ' sin veredicto o con fallos, '
            . count($run->skipped) . ' no corridas por declarar efectos externos'
            . (count($run->moduleOff) > 0 ? ', ' . count($run->moduleOff) . ' omitidas por un módulo apagado' : '')
            . (count($run->configOff) > 0 ? ', ' . count($run->configOff) . ' que no aplican a la configuración de esta instalación' : '')
            . ($run->omittedTotal > 0 ? ", {$run->omittedTotal} omisión(es) dentro de suites que pasaron" : '')
            . (count($run->notApplicable) > 0 ? ', ' . count($run->notApplicable) . ' que no aplican en la distribución' : '')
            . (count($run->withoutShell) > 0 ? ', ' . count($run->withoutShell) . ' sin correr porque este PHP no deja lanzar procesos (exec())' : '') . '.');

        //─── QUIÉN DEJÓ ALGO (ADR 0047 §4) ──────────────────────────────────────────────────────
        if (count($culpables) > 0) {
            echoTerminal('');
            echoTerminal("   \e[31mRESTOS NUEVOS: " . count($culpables) . " suite(s) dejaron algo suyo en la base.\e[39m");
            foreach ($culpables as $suiteCulpable => $crecio) {
                echoTerminal("      \e[31m{$suiteCulpable}\e[39m — " . TestLeftovers::describe($crecio));
                $run->failed[] = $suiteCulpable;
            }
            //Aproximada mientras las 30 suites que no declaran sus restos no lo hagan, y se dice.
            echoTerminal('      La atribución es por ORDEN DE EJECUCIÓN, aproximada: se nombra a la suite que corrió'
                . ' justo antes de que la cuenta subiera. Será exacta cuando todas declaren sus restos al terminar.');
            if ($lanes) {
                echoTerminal('      Con lanes=yes también pudo dejarlo una suite del carril libre, que corría a la vez: se confirma corriendo en serie (sin lanes=yes).');
            }
        }

        if ($lanes) {
            //También la que llegó tras la última suite, mientras se medía o se podaba.
            $interrupted = $run->interruptions() > 0 ? $run->signal : null;
            $run->releaseSignals();
        }
        if ($interrupted !== null) {
            echoTerminal('');
            echoTerminal("\e[31m*** {$titleTask}, INTERRUMPIDA por la señal {$interrupted}: no vale para avalar nada ***\e[39m");
            exit(128 + $interrupted);
        }

        //Repetida aquí, pegada al veredicto: es la línea que `bin/verify` lee para calificar la suya.
        echoTerminal('');
        if ($run->withoutShell !== []) {
            //Una suite que no corre no avala nada (LEY 13): sin exec(), la corrida no vale para una etiqueta.
            echoTerminal("   \e[33mPUNTO DE PARTIDA: NO APLICA\e[39m — sin exec() no corrió ninguna suite: esta corrida NO vale para avalar una etiqueta.");
        } elseif ($partidaNoAplica) {
            echoTerminal("   \e[33mPUNTO DE PARTIDA: NO APLICA EN LA DISTRIBUCIÓN\e[39m — sin la línea base de restos, que no viaja.");
        } else {
            echoTerminal($partidaSucia
                ? "   \e[31mPUNTO DE PARTIDA: SUCIO\e[39m — esta corrida NO vale para avalar una etiqueta."
                : "   \e[32mPUNTO DE PARTIDA: LIMPIO\e[39m — esta corrida SÍ vale para avalar una etiqueta.");
        }

        if (count($run->failed) > 0) {
            echoTerminal("\e[31m*** {$titleTask}, tarea finalizada CON FALLOS ***\e[39m");
            exit(1);
        }
        if ($run->withoutShell !== []) {
            echoTerminal("\e[33m*** {$titleTask}, tarea finalizada SIN CORRER " . count($run->withoutShell) . " SUITE(S): " . Shell::processesReason() . " ***\e[39m");
            exit(1);
        }

        echoTerminal("\e[32m*** {$titleTask}, tarea finalizada ***\e[39m");
        exit(0);
    }

    /**
     * Los argumentos que gates no conoce, como se escribieron. `--local` y `--as-root` no llegan: los retira el arranque.
     *
     * @param array<int|string,mixed> $arguments Los de TerminalData, por nombre
     * @return string[]
     */
    public static function unknownArguments(array $arguments): array
    {
        return array_values(array_diff(array_map('strval', array_keys($arguments)), self::ARGUMENTS, self::HELP_ALIASES));
    }

    /**
     * Qué está mal en los argumentos conocidos: un valor que no vale, o uno que solo cuenta con otro que falta. Ignorarlos
     * correría otras suites que las pedidas. El motivo de `leftovers=rebase` y el commit de `areas` los piden ellos mismos.
     *
     * @param array<int|string,mixed> $arguments Los de TerminalData, por nombre; uno sin «=» llega como true
     * @return string[] Una frase por problema
     */
    public static function invalidValues(array $arguments): array
    {
        $problems = [];
        foreach (['only' => 'only=<trozo>', 'changed-since' => 'changed-since=<commit>', 'unchanged' => 'unchanged=<json>'] as $name => $usage) {
            if (array_key_exists($name, $arguments) && (!is_string($arguments[$name]) || trim($arguments[$name]) === '')) {
                $problems[] = "«{$name}» pide un valor: {$usage}";
            }
        }
        foreach (['with' => 'external', 'leftovers' => 'rebase', 'lanes' => 'yes'] as $name => $accepted) {
            if (array_key_exists($name, $arguments) && $arguments[$name] !== $accepted) {
                $problems[] = "«{$name}» solo admite un valor: {$name}={$accepted}";
            }
        }
        foreach (['unchanged' => 'areas', 'motivo' => 'leftovers'] as $name => $companion) {
            if (array_key_exists($name, $arguments) && !array_key_exists($companion, $arguments)) {
                $problems[] = "«{$name}» solo vale con «{$companion}»";
            }
        }
        return $problems;
    }

    /**
     * Qué suites corren por lo que cambió (ADR 0062 §2 y 0065), sin tocar git ni la base. En este orden: si algún cambio
     * no es documentación, ni cae en una carpeta de AREA_MODULES, ni es el archivo de una suite, ni es un artefacto de
     * instrumento, todas («nucleo»); si no, las cuyo archivo cambió («su-archivo»), las que no declaran área
     * («sin-area»), las que tienen un área que casa («area»: una carpeta, terminada en `/`, casa por prefijo; un archivo,
     * por igualdad; «nucleo» no casa con ningún cambio de módulo, ADR 0066) y las que leen un artefacto cambiado («artefacto <archivo>»): lo nombran, nombran files/dev sin
     * nombre de archivo y el cambio es de files/dev/, o lo declaran en SUITE_DISTRIBUTION_REQUIREMENTS. Lo que lee cada
     * suite llega calculado (suiteArtifactReads()), para que esto siga sin leer disco.
     *
     * @param array<string,string[]> $suiteAreas Suite => sus áreas (vacía: sin @areas)
     * @param array<string,string> $suiteFiles Suite => su archivo, relativo al repositorio
     * @param string[] $changedFiles Relativos al repositorio
     * @param array<string,array{names:string[],devUnnamed:bool}> $suiteArtifactReads Suite => los nombres de artefacto
     *        que su archivo cita y si cita files/dev sin ninguno; la que falta no lee ninguno
     * @return array<string,string> Suite => motivo, solo las que corren
     */
    public static function selectByArea(array $suiteAreas, array $suiteFiles, array $changedFiles, array $suiteArtifactReads = []): array
    {
        $selected = [];
        if (self::firstCoreChange($suiteFiles, $changedFiles) !== null) {
            foreach (array_keys($suiteAreas) as $suite) {
                $selected[$suite] = 'nucleo';
            }
            return $selected;
        }
        foreach ($suiteAreas as $suite => $areas) {
            if (in_array($suiteFiles[$suite] ?? null, $changedFiles, true)) {
                $selected[$suite] = 'su-archivo';
                continue;
            }
            if ($areas === []) {
                $selected[$suite] = 'sin-area';
                continue;
            }
            foreach (array_diff($areas, [self::AREA_CORE]) as $area) {
                foreach ($changedFiles as $file) {
                    if (str_ends_with($area, '/') ? str_starts_with($file, $area) : $file === $area) {
                        $selected[$suite] = 'area';
                        continue 3;
                    }
                }
            }
            $reads = $suiteArtifactReads[$suite] ?? ['names' => [], 'devUnnamed' => false];
            foreach ($changedFiles as $file) {
                if (!self::isInstrumentArtifact($file)) {
                    continue;
                }
                if (in_array(basename($file), $reads['names'], true)
                    || ($reads['devUnnamed'] && str_starts_with($file, 'files/dev/'))
                    || in_array($file, self::SUITE_DISTRIBUTION_REQUIREMENTS[$suite] ?? [], true)) {
                    $selected[$suite] = 'artefacto ' . $file;
                    continue 2;
                }
            }
        }
        return $selected;
    }

    /**
     * Un artefacto de instrumento (ADR 0065): todo lo de files/dev/ y los PHPStanResult.* de la raíz. Una sola definición
     * para las suites (selectByArea()) y para las capturas (pageAffectingFiles()).
     *
     * @param string $file Relativo al repositorio
     * @return bool
     */
    public static function isInstrumentArtifact(string $file): bool
    {
        return str_starts_with($file, 'files/dev/') || (!str_contains($file, '/') && str_starts_with($file, 'PHPStanResult.'));
    }

    /**
     * Qué artefactos lee cada suite, leyendo su archivo: los nombres base que cita literalmente (de los artefactos que
     * existen y de los que cambiaron), y si cita files/dev sin ninguno de los suyos. Un nombre armado en tiempo de
     * ejecución no se ve (ADR 0065, riesgo aceptado); la verificación entera lo cubre.
     *
     * @param array<string,string> $suiteFiles Suite => su archivo, relativo al repositorio
     * @param string $repoRoot
     * @param string[] $changedArtifacts Relativos al repositorio
     * @return array<string,array{names:string[],devUnnamed:bool}>
     */
    public static function suiteArtifactReads(array $suiteFiles, string $repoRoot, array $changedArtifacts = []): array
    {
        $devNames = [];
        $rootNames = [];
        $devFolder = $repoRoot . '/files/dev';
        if (is_dir($devFolder)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($devFolder, \FilesystemIterator::SKIP_DOTS)) as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->isFile() && !str_starts_with($entry->getFilename(), '.')) {
                    $devNames[] = $entry->getFilename();
                }
            }
        }
        foreach (glob($repoRoot . '/PHPStanResult.*') ?: [] as $path) {
            $rootNames[] = basename($path);
        }
        foreach ($changedArtifacts as $file) {
            if (str_starts_with($file, 'files/dev/')) {
                $devNames[] = basename($file);
            } else {
                $rootNames[] = basename($file);
            }
        }
        $devNames = array_values(array_unique($devNames));
        $names = array_values(array_unique([...$devNames, ...$rootNames]));
        $reads = [];
        foreach ($suiteFiles as $suite => $file) {
            $content = (string) @file_get_contents($repoRoot . '/' . $file);
            $cited = array_values(array_filter($names, static fn (string $name): bool => str_contains($content, $name)));
            $citesDevName = count(array_intersect($cited, $devNames)) > 0;
            $reads[$suite] = ['names' => $cited, 'devUnnamed' => str_contains($content, 'files/dev') && !$citesDevName];
        }
        return $reads;
    }

    /**
     * El primer cambio que fuerza todas las suites: ni documentación, ni de un módulo de la lista, ni el archivo de una
     * suite, ni un artefacto de instrumento (ADR 0065). Null si no hay ninguno.
     *
     * @param array<string,string> $suiteFiles
     * @param string[] $changedFiles
     * @return string|null
     */
    public static function firstCoreChange(array $suiteFiles, array $changedFiles): ?string
    {
        foreach ($changedFiles as $file) {
            $isDocumentation = (!str_contains($file, '/') && str_ends_with(strtolower($file), '.md'))
                || count(array_filter(self::AREA_DOCUMENTATION, static fn (string $folder): bool => str_starts_with($file, $folder))) > 0;
            $inModule = count(array_filter(self::AREA_MODULES, static fn (string $folder): bool => str_starts_with($file, $folder))) > 0;
            if (!$isDocumentation && !$inModule && !in_array($file, $suiteFiles, true) && !self::isInstrumentArtifact($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Aparta los artefactos de instrumentos (isInstrumentArtifact()), que no pueden cambiar una pantalla. Lo usa
     * `gates areas` (las capturas de bin/navegador): cambian en cada ronda que verifica y forzaban a recapturarlo todo.
     * La selección de suites no lo usa: allí un artefacto elige las suites que lo leen (selectByArea(), ADR 0065).
     *
     * @param string[] $files Relativos al repositorio
     * @return array{kept:string[],ignored:string[]}
     */
    public static function pageAffectingFiles(array $files): array
    {
        $kept = [];
        $ignored = [];
        foreach ($files as $file) {
            if (self::isInstrumentArtifact($file)) {
                $ignored[] = $file;
            } else {
                $kept[] = $file;
            }
        }
        return ['kept' => $kept, 'ignored' => $ignored];
    }

    /**
     * Qué tocó un cambio: el primer archivo de núcleo (ni documentación, ni de un módulo, ni de una suite) y las carpetas
     * de AREA_MODULES con algún archivo cambiado.
     *
     * @param string[] $changedFiles Relativos al repositorio
     * @param string[] $suiteFiles Los archivos de las suites, relativos al repositorio
     * @return array{core:?string,modules:string[]}
     */
    public static function areasFor(array $changedFiles, array $suiteFiles = []): array
    {
        $modules = array_values(array_filter(self::AREA_MODULES, static function (string $folder) use ($changedFiles): bool {
            return count(array_filter($changedFiles, static fn (string $file): bool => str_starts_with($file, $folder))) > 0;
        }));
        return ['core' => self::firstCoreChange(array_combine($suiteFiles, $suiteFiles) ?: [], $changedFiles), 'modules' => $modules];
    }

    /**
     * La carpeta de AREA_MODULES de cada ruta, por el archivo de la clase de su controlador. Null si no tiene controlador
     * de clase o si su archivo no cae en ninguna.
     *
     * @param array<string|int,array<string,mixed>> $routes Las de get_routes()
     * @param string $repoRoot
     * @return array<string,?string> Nombre de ruta => carpeta
     */
    public static function routeModules(array $routes, string $repoRoot): array
    {
        $modules = [];
        foreach ($routes as $route) {
            $name = $route['name'] ?? null;
            if (!is_string($name)) {
                continue;
            }
            $controller = $route['controller'] ?? null;
            $class = is_string($controller) ? explode(':', $controller)[0] : '';
            $file = $class !== '' && class_exists($class) ? (new \ReflectionClass($class))->getFileName() : false;
            $relative = is_string($file) ? ltrim(str_replace($repoRoot, '', str_replace('\\', '/', $file)), '/') : '';
            $folder = null;
            foreach (self::AREA_MODULES as $module) {
                if ($relative !== '' && str_starts_with($relative, $module)) {
                    $folder = $module;
                    break;
                }
            }
            $modules[$name] = $folder;
        }
        ksort($modules);
        return $modules;
    }

    /**
     * `gates areas changed-since=<commit>`: el JSON para quien recaptura solo lo tocado (bin/navegador).
     *
     * @return int El código de salida
     */
    protected static function printAreas(): int
    {
        $repoRoot = rtrim(str_replace('\\', '/', basepath('..')), '/');
        $since = \PiecesPHP\TerminalData::instance()->getArgument('changed-since', '');
        $since = is_string($since) ? trim($since) : '';
        $changed = $since !== '' ? self::changedFiles($repoRoot, $since) : null;
        if ($changed === null) {
            //RETORNO-IGNORADO: el error va a la salida de error y el código de salida es el que cuenta.
            fwrite(STDERR, 'ERROR: gates areas pide changed-since=<commit> de este repositorio' . ($since !== '' ? ', y ' . $since . ' no lo es' : '') . ".\n");
            return 1;
        }
        $suitesDirectory = rtrim(str_replace('\\', '/', basepath('')), '/') . '/' . self::SUITES_DIRECTORY . '/';
        $suiteFiles = [];
        foreach (CliActions::listActionNames() as $name) {
            $action = CliActions::get($name);
            if ($action !== null && str_starts_with($action->definedIn(), $suitesDirectory)) {
                $suiteFiles[] = ltrim(str_replace($repoRoot, '', str_replace('\\', '/', $action->definedIn())), '/');
            }
        }
        //Lo que ya estaba sucio al capturar y no ha cambiado desde entonces no es un cambio (bin/navegador lo guarda).
        $unchangedFile = \PiecesPHP\TerminalData::instance()->getArgument('unchanged', '');
        if (is_string($unchangedFile) && $unchangedFile !== '') {
            $unchanged = json_decode((string) @file_get_contents($unchangedFile), true);
            if (!is_array($unchanged)) {
                //RETORNO-IGNORADO: el error va a la salida de error y el código de salida es el que cuenta.
                fwrite(STDERR, 'ERROR: unchanged=' . $unchangedFile . " no es un JSON {archivo: hash}.\n");
                return 1;
            }
            $changed['files'] = array_values(array_filter($changed['files'], static fn (string $file): bool => !array_key_exists($file, $unchanged) || self::blobHash($repoRoot, $file) !== $unchanged[$file]));
        }
        $pageFiles = self::pageAffectingFiles($changed['files']);
        $areas = self::areasFor($pageFiles['kept'], $suiteFiles);
        $routes = get_routes();
        echo json_encode([
            'since' => $changed['short'],
            'core' => $areas['core'],
            'modules' => $areas['modules'],
            'routes' => self::routeModules(is_array($routes) ? $routes : [], $repoRoot),
            'ignored' => $pageFiles['ignored'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        return 0;
    }

    /**
     * El hash de git (sin escribir nada en el repositorio) del contenido actual de un archivo; null si no existe.
     *
     * @param string $repoRoot
     * @param string $file Relativo al repositorio
     * @return string|null
     */
    public static function blobHash(string $repoRoot, string $file): ?string
    {
        if (!Shell::processes()) {
            return null;
        }
        if (!is_file($repoRoot . '/' . $file)) {
            return null;
        }
        $output = [];
        //RETORNO-IGNORADO: lo que cuenta es la primera línea, y se comprueba.
        exec('git -C ' . escapeshellarg($repoRoot) . ' hash-object -- ' . escapeshellarg($file) . ' 2>/dev/null', $output);
        return isset($output[0]) ? trim($output[0]) : null;
    }

    /**
     * Los módulos que pide una suite: las líneas `//@requires-module <Clase *Routes>` de su cabecera, antes de
     * CliActions::make, con la clase entera y sin la barra inicial.
     *
     * @param string $file La ruta absoluta del archivo de la suite
     * @return string[]
     */
    public static function requiredModulesOf(string $file): array
    {
        $source = (string) @file_get_contents($file);
        $head = strstr($source, 'CliActions::make', true);
        $head = $head !== false ? $head : $source;
        //RETORNO-IGNORADO: lo que cuenta son las coincidencias; sin ninguna, la suite no pide módulo.
        preg_match_all('/^\s*\/\/@requires-module\s+\\\\?(\S+)\s*$/m', $head, $matches);
        return array_values(array_unique($matches[1]));
    }

    /**
     * Por qué una suite no aplica en un clon por lo que el clon ES, no por lo que le falta (ADR 0085 §5), o null. Solo se
     * llama con la marca de la distribución: aquí, en el repositorio de desarrollo, todas corren.
     *
     * @param string $suite
     * @param string $root La raíz del repositorio
     * @return string|null
     */
    public static function cloneNotApplicable(string $suite, string $root): ?string
    {
        $site = in_array($suite, self::SUITES_FRAMEWORK_HOME, true) ? \PiecesPHP\PublicSite\PublicSite::activeSite() : null;
        if ($site !== null) {
            return "mira la portada del framework, y este proyecto sirve su sitio propio («{$site}», \$config['public_site'])";
        }
        $tag = self::SUITES_FRAMEWORK_TAGS[$suite] ?? null;
        if ($tag !== null && !Shell::processes()) {
            return Shell::processesReason();
        }
        if ($tag !== null) {
            $corrio = exec('git --no-optional-locks -C ' . escapeshellarg($root) . ' rev-parse --verify -q ' . escapeshellarg("refs/tags/{$tag}") . ' 2>/dev/null', $salida, $estado) !== false;
            if (!$corrio || $estado !== 0) {
                return "pide la etiqueta {$tag} del framework en la historia de git, que un clon no guarda";
            }
        }
        return null;
    }

    /**
     * Cuáles de esos módulos están apagados (su `ENABLE` en false) y cuáles no son una clase con `ENABLE`.
     *
     * @param string[] $classes
     * @return array{off:string[],invalid:string[]}
     */
    public static function moduleStates(array $classes): array
    {
        $states = ['off' => [], 'invalid' => []];
        foreach ($classes as $class) {
            if (!class_exists($class) || !defined("{$class}::ENABLE")) {
                $states['invalid'][] = $class;
            } elseif (constant("{$class}::ENABLE") === false) {
                $states['off'][] = $class;
            }
        }
        return $states;
    }

    /**
     * Las áreas que declara una suite: las líneas `//@areas <ruta>` de su cabecera, antes de CliActions::make.
     *
     * @param string $file La ruta absoluta del archivo de la suite
     * @return string[]
     */
    public static function areasOf(string $file): array
    {
        $source = (string) @file_get_contents($file);
        $head = strstr($source, 'CliActions::make', true);
        $head = $head !== false ? $head : $source;
        //RETORNO-IGNORADO: lo que cuenta son las coincidencias; sin ninguna, la suite no declara área.
        preg_match_all('/^\s*\/\/@areas\s+(\S+)\s*$/m', $head, $matches);
        return array_values(array_unique($matches[1]));
    }

    /**
     * Lo que cambió desde un commit: lo commiteado después (contra el árbol) y lo nuevo sin seguimiento. Null si el commit
     * no existe.
     *
     * @param string $repoRoot
     * @param string $commit
     * @return array{short:string,files:string[]}|null
     */
    protected static function changedFiles(string $repoRoot, string $commit): ?array
    {
        if (!Shell::processes()) {
            return null;
        }
        //core.quotePath=false: un nombre no ASCII sale tal cual, no entre comillas y en octal, y casa con su área (H41).
        $git = 'git -C ' . escapeshellarg($repoRoot) . ' -c core.quotePath=false ';
        $output = [];
        $status = 0;
        //RETORNO-IGNORADO: lo que cuenta es el código de salida y la primera línea, y se comprueban.
        exec($git . 'rev-parse --verify --quiet ' . escapeshellarg($commit . '^{commit}') . ' 2>/dev/null', $output, $status);
        if ($status !== 0 || !isset($output[0])) {
            return null;
        }
        $hash = trim($output[0]);
        $diff = [];
        //RETORNO-IGNORADO: lo que cuenta es el código de salida y las líneas, y se comprueban.
        exec($git . 'diff --name-only ' . escapeshellarg($hash) . ' 2>/dev/null', $diff, $status);
        if ($status !== 0) {
            return null;
        }
        $untracked = [];
        //RETORNO-IGNORADO: las líneas son lo que cuenta; sin ninguna, no hay archivos nuevos.
        exec($git . 'ls-files --others --exclude-standard 2>/dev/null', $untracked);
        $files = array_values(array_unique(array_filter(array_map('trim', array_merge($diff, $untracked)), static fn (string $f): bool => $f !== '')));
        sort($files);
        return ['short' => substr($hash, 0, 8), 'files' => $files];
    }

    /**
     * Si esta instalación permite correr las suites, con la línea que lo dice.
     *
     * **Solo en `local`**, y sin interruptor para saltárselo: las suites crean y borran filas, cambian
     * la configuración del correo y escriben en disco, todo sobre la base de la instalación donde se
     * corren. `bin/cli` viaja a cada clon, así que un `bin/verify` lanzado en un servidor lo haría
     * sobre datos reales. Un «forzar» es justo lo que alguien escribe con prisa en el servidor
     * equivocado. **Sin `environment.php` cuenta como producción**: `AppEnvironment` ya falla cerrado.
     *
     * @return array{ok:bool,line:string}
     */
    public static function localOnly(): array
    {
        if (AppEnvironment::isConfigured() && AppEnvironment::get() === AppEnvironment::LOCAL) {
            return ['ok' => true, 'line' => 'entorno: local. Las suites pueden escribir en la base de esta instalación.'];
        }
        $motivo = AppEnvironment::isConfigured()
            ? 'esta instalación se declara «' . AppEnvironment::get() . '»'
            : 'esta instalación no tiene ' . AppEnvironment::FILE_RELATIVE_PATH . ', así que cuenta como producción';
        return [
            'ok' => false,
            'line' => "\e[31mentorno: NO local\e[39m — {$motivo}. Las suites crean, cambian y borran datos en la base"
                . ' de la instalación donde corren, así que aquí no corre ninguna. En una instalación de DESARROLLO,'
                . ' declara `return \'local\';` en src/' . AppEnvironment::FILE_RELATIVE_PATH . '.',
        ];
    }

    /**
     * Las extensiones de prueba de core/session-header-name (`zz-prueba-sesion-*.php`) que quedan en esa carpeta, con la
     * corrida que llevan dentro y si su proceso vive. El temporal con el que la suite la escribe (`.tmp`) no casa.
     *
     * Viva, con el mismo criterio que GenericHandler::isPrunable(): el pid de `t<pid>-…` responde a posix_kill($pid, 0)
     * (o EPERM), o existe /proc/<pid>. Sin corrida legible cuenta como muerta: es de antes de la marca.
     *
     * @param string $directory
     * @return array<int,array{name:string,run:string|null,alive:bool}> Ordenadas por nombre
     */
    public static function sessionExtensionLeftovers(string $directory): array
    {
        $found = glob(rtrim($directory, '/') . '/zz-prueba-sesion-*.php');
        $found = is_array($found) ? $found : [];
        sort($found);
        $leftovers = [];
        foreach ($found as $path) {
            $content = @file_get_contents($path);
            $run = is_string($content) && preg_match("/=== '(t([0-9]+)-[0-9a-f]{12})'/", $content, $matched) === 1 ? $matched[1] : null;
            $alive = false;
            if ($run !== null) {
                $pid = (int) $matched[2];
                $alive = $pid > 0 && (function_exists('posix_kill') ? (posix_kill($pid, 0) || posix_get_last_error() === 1) : is_dir('/proc/' . $pid));
            }
            $leftovers[] = ['name' => basename($path), 'run' => $run, 'alive' => $alive];
        }
        return $leftovers;
    }

    /**
     * Corre una suite en su propio proceso y dice si LLEGÓ AL FINAL.
     *
     * En proceso aparte a propósito: una suite que llame a `exit()` se llevaría por delante al
     * corredor, y varias tocan la base —`db-restore` la restaura entera—.
     *
     * @return array{ran: bool, reason: string, balance: string, failures: int, exit: int, failedCases: string[]}
     */
    protected static function runSuite(string $root, string $suite): array
    {
        $binary = (string) getenv('PCSPHP_PHP_BIN');
        $command = escapeshellcmd($root . '/bin/cli') . ' ' . escapeshellarg($suite) . ' 2>&1';
        if ($binary !== '') {
            $command = 'PCSPHP_PHP_BIN=' . escapeshellarg($binary) . ' ' . $command;
        }

        $output = [];
        $status = 0;
        exec($command, $output, $status);

        return self::verdictOf(implode("\n", $output), $status);
    }

    /**
     * El veredicto de una suite por lo que imprimió y su código de salida: el mismo en serie y en carriles.
     *
     * @param string $output La salida entera, con sus colores
     * @param int $status
     * @return array{ran: bool, reason: string, balance: string, failures: int, exit: int, failedCases: string[], omitted?: int|false}
     */
    public static function verdictOf(string $output, int $status): array
    {
        $plain = preg_replace('/\e\[[0-9;]*m/', '', $output);
        $plain = is_string($plain) ? $plain : '';

        //LA PRUEBA DE QUE CORRIÓ ES SU BALANCE. Sin él no llegó al final, y el motivo da igual.
        $parsed = self::parseBalance($plain);
        $failures = $parsed['failures'] ?? null;
        $balance = $parsed['balance'] ?? '';

        if ($failures === null) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $plain)), static fn (string $l): bool => $l !== ''));
            $last = count($lines) > 0 ? (string) end($lines) : 'sin salida';
            return [
                'ran' => false,
                'reason' => 'no dice si pasó: no imprimió balance. Última línea: «' . mb_substr($last, 0, 90) . '»',
                'balance' => '',
                'failures' => 0,
                'exit' => $status,
                'failedCases' => [],
            ];
        }

        return [
            'ran' => true,
            'reason' => '',
            'balance' => $balance,
            'failures' => $failures,
            'exit' => $status,
            'failedCases' => self::failedCases($plain),
            //Los casos que la suite se saltó dentro: su balance no los cuenta, y una suite verde no puede callarlos (H563).
            'omitted' => preg_match_all('/\[OMITID[AO]\]/i', $plain),
        ];
    }

    /**
     * Las marcas de carril de una suite: las líneas `//@lane <alone|base> <motivo>` y `//@shares <nombre>` de su cabecera,
     * antes de CliActions::make, como @areas. `invalid` dice qué está mal escrito.
     *
     * @param string $source El archivo de la suite
     * @return array{lane:string|null,shares:string[],invalid:string[]}
     */
    public static function laneMarksOf(string $source): array
    {
        $head = strstr($source, 'CliActions::make', true);
        $head = $head !== false ? $head : $source;
        $marks = ['lane' => null, 'shares' => [], 'invalid' => []];
        //RETORNO-IGNORADO: lo que cuenta son las coincidencias; sin ninguna, la suite no lleva marcas.
        preg_match_all('/^[ \t]*\/\/[ \t]*@(lanes?|shares?)\b[ \t]*(.*?)[ \t]*\r?$/mi', $head, $matches, \PREG_SET_ORDER);
        foreach ($matches as [$line, $name, $rest]) {
            $words = preg_split('/\s+/', $rest, 2, \PREG_SPLIT_NO_EMPTY);
            $words = is_array($words) ? $words : [];
            if ($name === 'shares' && count($words) === 1) {
                $marks['shares'][] = $words[0];
            } elseif ($name === 'lane' && count($words) === 2 && isset(self::LANE_MARKS[$words[0]]) && $marks['lane'] === null) {
                $marks['lane'] = self::LANE_MARKS[$words[0]];
            } else {
                $marks['invalid'][] = '«' . trim($line) . '» no vale: es //@lane alone <motivo> o //@lane base <motivo>, una sola vez, y //@shares <nombre>';
            }
        }
        $marks['shares'] = array_values(array_unique($marks['shares']));
        return $marks;
    }

    /**
     * El carril de una suite: el de su marca o, sin ella, el de sus efectos. Solo «ninguno» o «archivos» va libre: un
     * efecto que esta función no conozca va con la base.
     *
     * @param string[] $effects
     * @param array{lane:string|null,shares:string[],invalid:string[]} $marks
     * @return string
     */
    public static function laneFor(array $effects, array $marks): string
    {
        if ($marks['lane'] !== null) {
            return $marks['lane'];
        }
        return $effects !== [] && array_diff($effects, [CliActions::EFFECT_NONE, CliActions::EFFECT_FILES]) === [] ? self::LANE_FREE : self::LANE_BASE;
    }

    /**
     * Por qué lanes=yes no se puede usar aquí, o null.
     *
     * @return string|null
     */
    public static function lanesUnavailable(): ?string
    {
        if (!Shell::processes()) {
            return Shell::processesReason();
        }
        if (Distribution::isDistribution()) {
            return 'en la distribución no se usan carriles';
        }
        if (!function_exists('pcntl_signal') || !function_exists('posix_kill') || self::setsid() === null) {
            return 'faltan pcntl, posix o la orden setsid, y sin ellas una interrupción dejaría suites huérfanas';
        }
        $available = preg_match('/^MemAvailable:\s+(\d+) kB/m', (string) @file_get_contents('/proc/meminfo'), $matched) === 1 ? (int) $matched[1] : null;
        if ($available === null) {
            return 'no se pudo leer la memoria disponible (/proc/meminfo)';
        }
        return $available < self::LANES_MIN_MEMORY_KIB ? 'hay ' . intdiv($available, 1024) . ' MiB disponibles, menos de ' . intdiv(self::LANES_MIN_MEMORY_KIB, 1024) : null;
    }

    /**
     * La ruta de setsid: cada orden en su grupo, para poder parar también lo que ella lance (bin/cli no hace exec de PHP).
     */
    protected static function setsid(): ?string
    {
        foreach (['/usr/bin/setsid', '/bin/setsid'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        return null;
    }

    /**
     * Corre los trabajos en carriles: «base» de uno en uno y en orden, a la vez que LANES_FREE «libre» (nunca dos con un
     * mismo `shares`), y al final los «sola», de uno en uno y sin nadie más vivo.
     *
     * La salida de cada uno va a un archivo, no a una tubería: una que se llenara lo dejaría parado.
     *
     * @param array<int,array{suite:string,lane:string,shares:string[]}> $jobs
     * Al pedir parar no empieza nadie más y se espera a los vivos hasta $grace segundos; si no acaban, o se pide otra vez, se
     * cortan (`cut`).
     *
     * @param LaneObserver $observer
     * @param float $grace
     * @return array{notRun:string[],cut:string[],interrupted:bool}
     */
    public static function runInLanes(array $jobs, LaneObserver $observer, float $grace = self::LANES_GRACE_SECONDS): array
    {
        $queues = [self::LANE_BASE => [], self::LANE_FREE => [], self::LANE_ALONE => []];
        $pending = [];
        foreach ($jobs as $job) {
            $queues[$job['lane']][] = $job;
            $pending[$job['suite']] = true;
        }
        $setsid = self::setsid();
        $folder = sys_get_temp_dir() . '/gates-carriles-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if ($setsid === null || !@mkdir($folder, 0700)) {
            return ['notRun' => array_map('strval', array_keys($pending)), 'cut' => [], 'interrupted' => false];
        }
        $alive = [];
        $next = [];
        //Un error fatal no pasa por el finally de abajo.
        register_shutdown_function(static function (): void {
            self::stopGroups(self::$laneLeaders);
        });
        $cut = [];
        $deadline = null;
        try {
            while (true) {
                foreach ($alive as $slot => $running) {
                    $state = proc_get_status($running['process']);
                    if ($state['running']) {
                        continue;
                    }
                    unset($alive[$slot], self::$laneLeaders[$slot]);
                    //RETORNO-IGNORADO: el código ya salió de proc_get_status(); aquí solo se libera el proceso.
                    proc_close($running['process']);
                    $output = (string) @file_get_contents($running['file']);
                    //RETORNO-IGNORADO: el temporal se borra entero al terminar.
                    @unlink($running['file']);
                    unset($pending[$running['job']['suite']]);
                    $observer->finished($running['job'], $output, $state['signaled'] ? 128 + $state['termsig'] : $state['exitcode'], (hrtime(true) - $running['startedAt']) / 1e9, $slot);
                }
                $interruptions = $observer->interruptions();
                if ($interruptions > 0) {
                    $living = array_column(array_column($alive, 'job'), 'suite');
                    if ($deadline === null) {
                        $deadline = hrtime(true) + (int) ($grace * 1e9);
                        if ($living !== [] && $interruptions === 1) {
                            $observer->waiting($living, $grace);
                        }
                    }
                    if ($living === [] || $interruptions > 1 || hrtime(true) > $deadline) {
                        $cut = $living;
                        break;
                    }
                    usleep(100000);
                    continue;
                }
                if ($queues[self::LANE_BASE] !== [] && !isset($alive[self::LANE_BASE])) {
                    $next[self::LANE_BASE] = array_shift($queues[self::LANE_BASE]);
                }
                for ($i = 1; $i <= self::LANES_FREE; $i++) {
                    $slot = self::LANE_FREE . " {$i}";
                    if (isset($alive[$slot])) {
                        continue;
                    }
                    $busy = [];
                    foreach ([...array_column($alive, 'job'), ...array_values($next)] as $other) {
                        $busy = $other['lane'] === self::LANE_FREE ? [...$busy, ...$other['shares']] : $busy;
                    }
                    foreach ($queues[self::LANE_FREE] as $index => $job) {
                        if (array_intersect($job['shares'], $busy) === []) {
                            unset($queues[self::LANE_FREE][$index]);
                            $next[$slot] = $job;
                            break;
                        }
                    }
                }
                if ($alive === [] && $next === []) {
                    if ($queues[self::LANE_ALONE] === []) {
                        break;
                    }
                    $next[self::LANE_ALONE] = array_shift($queues[self::LANE_ALONE]);
                }
                foreach ($next as $slot => $job) {
                    if ($job['lane'] !== self::LANE_FREE) {
                        $observer->beforeSerial($job['suite']);
                    }
                    $launched = self::launch([$setsid, ...array_values($observer->commandOf($job['suite']))], $folder . '/' . str_replace(' ', '-', $slot) . '.txt');
                    if ($launched === null) {
                        unset($pending[$job['suite']]);
                        $observer->finished($job, 'no se pudo lanzar el proceso', 127, 0.0, $slot);
                    } else {
                        $alive[$slot] = $launched + ['job' => $job];
                        self::$laneLeaders[$slot] = $launched['pid'];
                    }
                }
                $next = [];
                usleep(100000);
            }
        } finally {
            //También si algo lanza a mitad: ninguna suite queda viva sin quien la espere.
            self::stopGroups(array_column($alive, 'pid'));
            self::$laneLeaders = [];
            foreach ($alive as $running) {
                //RETORNO-IGNORADO: el proceso ya está parado; solo se libera.
                proc_close($running['process']);
            }
            foreach (glob($folder . '/*.txt') ?: [] as $file) {
                //RETORNO-IGNORADO: el temporal es propio; si algo quedara, rmdir() no lo borra.
                @unlink($file);
            }
            //RETORNO-IGNORADO: como la anterior.
            @rmdir($folder);
        }
        return ['notRun' => array_map('strval', array_keys($pending)), 'cut' => $cut, 'interrupted' => $deadline !== null];
    }

    /**
     * Lanza una orden con su salida a un archivo; null si no se pudo.
     *
     * @param list<string> $command
     * @param string $file
     * @return array{process:resource,pid:int,file:string,startedAt:int}|null
     */
    protected static function launch(array $command, string $file): ?array
    {
        $pipes = [];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $file, 'a'], 2 => ['file', $file, 'a']], $pipes);
        return is_resource($process) ? ['process' => $process, 'pid' => proc_get_status($process)['pid'], 'file' => $file, 'startedAt' => (int) hrtime(true)] : null;
    }

    /**
     * Para esos grupos de procesos y lo que cuelgue de ellos: SIGTERM, hasta $grace segundos de espera, y SIGKILL a lo que
     * quede. Un descendiente que se fue a otro grupo se busca por su padre antes de matar a nadie: después no tendría rastro.
     *
     * @param array<int|string,int> $leaders Los que encabezan su grupo (setsid)
     * @param float $grace
     */
    protected static function stopGroups(array $leaders, float $grace = 10.0): void
    {
        if ($leaders === []) {
            return;
        }
        $family = self::descendants($leaders);
        foreach ([\SIGTERM, \SIGKILL] as $signal) {
            foreach ($leaders as $leader) {
                //RETORNO-IGNORADO: un grupo que ya acabó no recibe nada; lo que cuenta es quién sigue vivo.
                posix_kill(-$leader, $signal);
            }
            foreach (self::living($family, $leaders) as $pid) {
                //RETORNO-IGNORADO: como la anterior.
                posix_kill($pid, $signal);
            }
            $until = hrtime(true) + (int) (($signal === \SIGTERM ? $grace : 2.0) * 1e9);
            while (self::living($family, $leaders) !== [] && hrtime(true) < $until) {
                usleep(50000);
            }
            if (self::living($family, $leaders) === []) {
                break;
            }
        }
    }

    /**
     * Los de esa familia que siguen vivos, y los que hayan nacido de ella después.
     *
     * @param array<int,string> $family Pid => el instante en que arrancó
     * @param int[] $leaders
     * @return int[]
     */
    protected static function living(array $family, array $leaders): array
    {
        $living = [];
        foreach ($family + self::descendants($leaders) as $pid => $startedAt) {
            $stat = self::processStat($pid);
            if ($stat !== null && $stat['startedAt'] === $startedAt && $stat['state'] !== 'Z') {
                $living[] = $pid;
            }
        }
        return $living;
    }

    /**
     * Esos procesos y todos sus descendientes vivos, con el instante en que arrancó cada uno (un pid se reutiliza).
     *
     * @param int[] $roots
     * @return array<int,string>
     */
    protected static function descendants(array $roots): array
    {
        $children = [];
        $startedAt = [];
        foreach (glob('/proc/[0-9]*', \GLOB_ONLYDIR) ?: [] as $folder) {
            $pid = (int) basename($folder);
            $stat = self::processStat($pid);
            if ($stat !== null) {
                $children[$stat['parent']][] = $pid;
                $startedAt[$pid] = $stat['startedAt'];
            }
        }
        $found = [];
        $next = $roots;
        while ($next !== []) {
            $pid = array_pop($next);
            if (isset($startedAt[$pid]) && !isset($found[$pid])) {
                $found[$pid] = $startedAt[$pid];
                $next = [...$next, ...($children[$pid] ?? [])];
            }
        }
        return $found;
    }

    /**
     * @return array{state:string,parent:int,startedAt:string}|null
     */
    protected static function processStat(int $pid): ?array
    {
        $stat = (string) @file_get_contents("/proc/{$pid}/stat");
        //El nombre va entre paréntesis y puede llevar espacios: se cuenta desde el último paréntesis.
        $fields = explode(' ', trim((string) substr($stat, (int) strrpos($stat, ')') + 1)));
        return isset($fields[19]) ? ['state' => $fields[0], 'parent' => (int) $fields[1], 'startedAt' => $fields[19]] : null;
    }

    /**
     * El balance de la salida plana de una suite: la frase entera, con sus «, N FALLIDAS» y «, N OMITIDAS», y los fallos,
     * que salen de N/M (o de «Fallaron»), no de esas coletillas. Null si no imprimió balance.
     *
     * @param string $plain
     * @return array{balance:string,failures:int}|null
     */
    public static function parseBalance(string $plain): ?array
    {
        if (preg_match('/BALANCE FINAL:\s*(\d+)\/(\d+)\s*PASADAS(?:,\s*\d+\s*(?:FALLIDAS|OMITIDAS))*/u', $plain, $matched) === 1) {
            return ['balance' => trim($matched[0]), 'failures' => (int) $matched[2] - (int) $matched[1]];
        }
        if (preg_match('/Total:\s*(\d+)\s*\|\s*Pasaron:\s*(\d+)\s*\|\s*Fallaron:\s*(\d+)/u', $plain, $matched) === 1) {
            return ['balance' => trim($matched[0]), 'failures' => (int) $matched[3]];
        }
        return null;
    }

    /**
     * Los casos que cayeron, de la salida plana (sin colores) de una suite: cada línea con «[FALLÓ]» y, si la sigue, su
     * línea de detalle («- …»), en orden. Como mucho $max casos; si hay más, una última línea «… y N más».
     *
     * @param string $plain
     * @param int $max
     * @return string[]
     */
    public static function failedCases(string $plain, int $max = 10): array
    {
        $lines = explode("\n", str_replace("\r", '', $plain));
        $cases = [];
        $count = 0;
        foreach ($lines as $index => $line) {
            if (!str_contains($line, '[FALLÓ]')) {
                continue;
            }
            $count++;
            if ($count > $max) {
                continue;
            }
            $cases[] = trim($line);
            $next = trim($lines[$index + 1] ?? '');
            if (str_starts_with($next, '- ')) {
                $cases[] = '  ' . $next;
            }
        }
        if ($count > $max) {
            $cases[] = '… y ' . ($count - $max) . ' más';
        }
        return $cases;
    }

    public static function route(string $startRoute = '', ?string $namePrefix = null): Route
    {
        $instance = new GatesTask($startRoute, $namePrefix);
        return new Route(
            $instance->route,
            $instance->controller,
            $instance->name,
            $instance->method,
            $instance->requireLogin,
            null,
            $instance->rolesAllowed->getArrayCopy(),
            $instance->defaultParamsValues,
            $instance->middlewares
        );
    }

}
