<?php

//El sembrador descubre los seeders, los ordena y sin pedirlo solo simula. Todo en memoria: el autor de
//las organizaciones, que en la tarea se lee de la base, aquí lo pone un contexto de prueba.

use Newsletter\Mappers\NewsletterSuscriberMapper;
use News\Mappers\NewsMapper;
use Organizations\Mappers\OrganizationMapper;
use Organizations\OrganizationsRoutes;
use PiecesPHP\App\Locations\Mappers\CityMapper;
use PiecesPHP\App\Locations\Mappers\CountryMapper;
use PiecesPHP\App\Locations\Mappers\PointMapper;
use PiecesPHP\App\Locations\Mappers\StateMapper;
use PiecesPHP\Core\BaseEntityMapper;
use PiecesPHP\Core\Database\EntityMapper;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Seeds\UsersSeeder;
use Terminal\Distribution;
use Terminal\Seeding\ModuleSeeder;
use Terminal\Seeding\SeedContext;
use Terminal\Seeding\SeedPlanner;
use Terminal\Tasks\SeedTask;

CliActions::make('unit-tests:core/seed-planner', function ($args) {

    echoTerminal("\e[33m[TEST:SeedPlanner] La siembra respeta las dependencias, detecta los ciclos y sin pedirlo solo simula\e[39m");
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
    $error = function (callable $run): string {
        try {
            $run();
            return '';
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    };
    //Un seeder de prueba: el mapper y sus dependencias, sin filas.
    $factory = new class {
        /**
         * @param class-string<EntityMapper> $mapper
         * @param array<class-string<EntityMapper>> $dependencies
         * @return ModuleSeeder
         */
        public function make(string $mapper, array $dependencies): ModuleSeeder
        {
            return new class ($mapper, $dependencies) extends ModuleSeeder {
                /**
                 * @param class-string<EntityMapper> $target
                 * @param array<class-string<EntityMapper>> $dependencies
                 */
                public function __construct(private string $target, private array $dependencies)
                {
                }
                public function mapper(): string
                {
                    return $this->target;
                }
                public function markerColumn(): string
                {
                    return 'id';
                }
                public function dependsOn(): array
                {
                    return $this->dependencies;
                }
                public function row(int $index, SeedContext $context): array
                {
                    return [];
                }
            };
        }
    };

    $seeders = SeedPlanner::discover('all');
    $classes = array_map('get_class', $seeders);
    //La lista exacta: un seeder nuevo se añade aquí a propósito, y uno que se cuele la rompe.
    $expected = [
        'Documents\Seeds\DocumentsSeeder',
        'Forms\Seeds\DocumentTypesSeeder',
        'Forms\Seeds\FormCategoriesSeeder',
        'News\Seeds\NewsCategoriesSeeder',
        'News\Seeds\NewsSeeder',
        'Newsletter\Seeds\NewsletterSuscribersSeeder',
        'Organizations\Seeds\OrganizationsSeeder',
        'PiecesPHP\App\Locations\Seeds\CitiesSeeder',
        'PiecesPHP\App\Locations\Seeds\CountriesSeeder',
        'PiecesPHP\App\Locations\Seeds\PointsSeeder',
        'PiecesPHP\App\Locations\Seeds\StatesSeeder',
        'PiecesPHP\BuiltIn\Banner\Seeds\BuiltInBannersSeeder',
        'PiecesPHP\SystemStatus\Seeds\MailLogSeeder',
        'PiecesPHP\UserSystem\Seeds\LoginAttemptsSeeder',
        'PiecesPHP\UserSystem\Seeds\OTPSecretsSeeder',
        'PiecesPHP\UserSystem\Seeds\RecoveryPasswordSeeder',
        'PiecesPHP\UserSystem\Seeds\UserProblemsSeeder',
        'PiecesPHP\UserSystem\Seeds\UserProfilesSeeder',
        'PiecesPHP\UserSystem\Seeds\UserSessionsSeeder',
        'PiecesPHP\UserSystem\Seeds\UsersSeeder',
        'Publications\Seeds\PublicationAttachmentsSeeder',
        'Publications\Seeds\PublicationCategoriesSeeder',
        'Publications\Seeds\PublicationsSeeder',
        'Terminal\Seeds\TaskRunsSeeder',
    ];
    //Los dos de referencia, para las pruebas de orden que no deben depender de cuántos seeders haya, con la cadena de
    //ubicaciones de la que depende la organización (su ciudad): sin ella, el orden para por una dependencia sin seeder.
    $reference = array_values(array_filter($seeders, static fn (ModuleSeeder $s): bool => in_array($s->mapper(), [OrganizationMapper::class, UsersModel::class, CountryMapper::class, StateMapper::class, CityMapper::class], true)));

    //En un clon, lo descubierto que no está en la lista es del proyecto y no falla; aquí, la lista es exacta (H717).
    //Una clase de la lista que falta rompe c1 en los dos: solo se descuenta lo que existe y está apagado (H584).
    $classify = static function (array $discovered, array $expected, bool $distribution): array {
        $missing = array_values(array_filter($expected, static fn (string $c): bool => !class_exists($c)));
        $enabled = array_values(array_filter($expected, static fn (string $c): bool => class_exists($c) && ($s = new $c()) instanceof ModuleSeeder && $s->enabled()));
        $project = $distribution ? array_values(array_diff($discovered, $expected)) : [];
        $framework = array_values(array_diff($discovered, $project));
        return ['ok' => $missing === [] && $framework === $enabled, 'missing' => $missing, 'enabled' => $enabled, 'project' => $project];
    };

    echoTerminal('[canario] El instrumento ve');
    $isDistribution = Distribution::isDistribution();
    $c1 = $classify($classes, $expected, $isDistribution);
    $discounted = count($expected) - count($c1['enabled']) - count($c1['missing']);
    $check(
        $c1['ok'],
        'c1 el descubrimiento encuentra los ' . count($c1['enabled']) . ' seeders esperados de ' . count($expected) . ' (' . $discounted . ' descontado(s) por módulo apagado), y '
            . ($isDistribution ? 'lista aparte los del proyecto' : 'solo esos'),
        ($c1['missing'] !== [] ? 'no existe(n): ' . implode(', ', $c1['missing']) . ' · descubiertos: ' : '') . (implode(', ', $classes) ?: 'ninguno')
    );
    foreach ($c1['project'] as $projectSeeder) {
        echoTerminal("      del proyecto: {$projectSeeder}");
    }
    $check(SeedPlanner::canary($seeders) === null, 'c2 el canario del propio sembrador pasa');
    echoTerminal(' ');

    //1a, 3b, 3d y 3e cuentan con el seeder de organizaciones: se omiten con la misma fuente que decide su descubrimiento.
    $withoutOrganizations = OrganizationsRoutes::enabled() ? null : 'esta instalación tiene el módulo de organizaciones apagado (OrganizationsRoutes::enabled())';

    echoTerminal('[1] El orden respeta las dependencias');
    $order = array_values(array_filter(array_map(static fn (ModuleSeeder $s): string => $s->mapper(), SeedPlanner::order(array_reverse($reference))), static fn (string $mapper): bool => in_array($mapper, [OrganizationMapper::class, UsersModel::class], true)));
    if ($withoutOrganizations !== null) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m 1a: {$withoutOrganizations}.");
    } else {
        $check($order === [OrganizationMapper::class, UsersModel::class], '1a las organizaciones van antes que los usuarios, aunque se pasen al revés', implode(' -> ', $order));
    }
    $locations = array_values(array_filter($seeders, static fn (ModuleSeeder $s): bool => in_array($s->mapper(), [CountryMapper::class, StateMapper::class, CityMapper::class, PointMapper::class], true)));
    $chain = array_map(static fn (ModuleSeeder $s): string => $s->mapper(), SeedPlanner::order(array_reverse($locations)));
    $check($chain === [CountryMapper::class, StateMapper::class, CityMapper::class, PointMapper::class], '1b país -> región -> ciudad -> punto, aunque se pasen al revés', implode(' -> ', $chain));
    echoTerminal(' ');

    echoTerminal('[2] Lo que no se puede ordenar se para');
    $self = $error(fn () => SeedPlanner::order([$factory->make(NewsMapper::class, [NewsMapper::class])]));
    $check(str_starts_with($self, 'PARA: hay un ciclo'), '2a un seeder que depende de sí mismo es un ciclo', $self ?: 'no se detectó');
    $pair = $error(fn () => SeedPlanner::order([$factory->make(NewsMapper::class, [NewsletterSuscriberMapper::class]), $factory->make(NewsletterSuscriberMapper::class, [NewsMapper::class])]));
    $check(str_starts_with($pair, 'PARA: hay un ciclo'), '2b dos seeders que dependen el uno del otro son un ciclo', $pair ?: 'no se detectó');
    $orphan = $error(fn () => SeedPlanner::order([$factory->make(NewsMapper::class, [NewsletterSuscriberMapper::class])]));
    $check(str_contains($orphan, 'no tiene seeder'), '2c una dependencia sobre un mapper sin seeder se detecta, en vez de inventar la referencia', $orphan ?: 'no se detectó');
    echoTerminal(' ');

    echoTerminal('[3] Lo que genera');
    $context = new class extends SeedContext {
        public function existingUserId(int $type): ?int
        {
            return 1;
        }
    };
    $empty = SeedPlanner::simulate(SeedPlanner::order($seeders), 0, new SeedContext());
    $check(array_sum(array_map('count', $empty)) === 0, '3a con cantidad=0 no genera ninguna fila');
    $rows = SeedPlanner::simulate(SeedPlanner::order($seeders), 2, $context);
    $users = $rows[UsersModel::class] ?? [];
    if ($withoutOrganizations !== null) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m 3b: {$withoutOrganizations}.");
    } else {
        $check(count($rows[OrganizationMapper::class] ?? []) === 2 && count($users) === 2, '3b con cantidad=2 genera dos filas por tabla');
    }
    $check(($users[0]['password'] ?? null) === '<hash>', '3c la contraseña es el marcador <hash>, nunca un valor');
    if ($withoutOrganizations !== null) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m 3d y 3e: {$withoutOrganizations}.");
    } else {
        $prefixed = array_filter([$users[0]['username'] ?? '', $users[0]['firstname'] ?? '', $rows[OrganizationMapper::class][0]['name'] ?? ''], static fn ($v): bool => str_starts_with((string) $v, ModuleSeeder::PREFIX));
        $check(count($prefixed) === 3, '3d los textos llevan el prefijo ' . ModuleSeeder::PREFIX);
        $check(($users[1]['organization'] ?? null) === '<id de ' . OrganizationMapper::class . ' #2>', '3e la referencia a la organización es un marcador de una fila sembrada, no un id inventado', var_export($users[1]['organization'] ?? null, true));
    }
    //Una organización sin `nit`: el ORM no la guardaría, así que la simulación tiene que pararla.
    $withoutNit = new class extends ModuleSeeder {
        public function mapper(): string
        {
            return OrganizationMapper::class;
        }
        public function markerColumn(): string
        {
            return 'name';
        }
        public function row(int $index, SeedContext $context): array
        {
            return ['name' => $this->text('organizacion', $index), 'folder' => $this->text('organizacion', $index), 'createdBy' => 1];
        }
    };
    $missing = $error(fn () => SeedPlanner::simulate([$withoutNit], 1, $context));
    $check(str_contains($missing, 'no genera campos obligatorios') && preg_match('/:.*\bnit\b/', $missing) === 1, '3f una fila que no cubre un campo obligatorio se para, y nombra el campo', $missing ?: 'no se paró');
    echoTerminal(' ');

    echoTerminal('[4] Sin pedirlo, simula');
    $check(SeedTask::mode('', '') === SeedTask::MODE_SIMULATE, '4a sin escribir=yes ni limpiar=yes, el modo es simular');
    $check(SeedTask::mode('yes', '') === SeedTask::MODE_WRITE && SeedTask::mode('', 'yes') === SeedTask::MODE_CLEAN, '4b escribir=yes escribe y limpiar=yes limpia');
    $check(SeedTask::mode('yes', 'yes') === null, '4c los dos a la vez no son un modo');
    echoTerminal(' ');

    echoTerminal('[5] El limpiado de carpetas se niega fuera de lo sembrado (en un temporal propio)');
    $root = sys_get_temp_dir() . '/zz-seed-planner-' . bin2hex(random_bytes(6));
    $uploads = $root . '/statics/uploads/x';
    $mounted = mkdir($uploads . '/zz-siembra-ok', 0755, true)
        && mkdir($uploads . '/victima', 0755, true)
        && mkdir($root . '/fuera', 0755, true)
        && mkdir($uploads . '/zz-siembra-con-enlace', 0755, true)
        && file_put_contents($uploads . '/zz-siembra-ok/a.png', 'a') !== false
        && file_put_contents($uploads . '/victima/b.png', 'b') !== false
        && file_put_contents($root . '/fuera/c.png', 'c') !== false
        && symlink($root . '/fuera', $uploads . '/zz-siembra-con-enlace/salida')
    //Apunta DENTRO de la base, a la carpeta ajena: solo la guarda de enlaces lo para.
        && symlink($uploads . '/victima', $uploads . '/zz-siembra-enlace');
    $check($mounted, '5· el temporal de la prueba se monta', $root);
    $refused = [
        '5a un nombre sin el prefijo' => ['statics/uploads/x', 'victima'],
        '5b un nombre con «..»' => ['statics/uploads/x', 'zz-siembra-..'],
        '5c un nombre con barra' => ['statics/uploads/x', 'zz-siembra-ok/../victima'],
        '5d una base fuera de statics/uploads/' => ['fuera', 'zz-siembra-ok'],
        '5e una base que sube con «..»' => ['statics/uploads/../../fuera', 'zz-siembra-ok'],
        '5f una carpeta que es un enlace simbólico' => ['statics/uploads/x', 'zz-siembra-enlace'],
        '5g una carpeta con un enlace simbólico dentro' => ['statics/uploads/x', 'zz-siembra-con-enlace'],
    ];
    foreach ($refused as $name => [$base, $value]) {
        $message = $error(fn () => SeedPlanner::ownedFolderPath($base, $value, $root));
        $check(str_starts_with($message, 'PARA'), "{$name} se para", $message ?: 'no se paró');
    }
    $check(is_file($uploads . '/victima/b.png') && is_file($root . '/fuera/c.png') && is_file($uploads . '/zz-siembra-con-enlace/salida/c.png'), '5h tras las negativas no se borró nada');
    $okPath = $error(fn () => SeedPlanner::ownedFolderPath('statics/uploads/x', 'zz-siembra-ok', $root));
    $check($okPath === '', '5i una carpeta sembrada de verdad pasa las guardas', $okPath);
    $check(SeedPlanner::removeFolder(SeedPlanner::ownedFolderPath('statics/uploads/x', 'zz-siembra-ok', $root)) && !file_exists($uploads . '/zz-siembra-ok') && is_file($uploads . '/victima/b.png'), '5j y se borra entera, sin tocar la de al lado');
    //removeFolder() borra los enlaces sin seguirlos: el destino de «salida» está en el mismo temporal.
    $check(SeedPlanner::removeFolder($root), '5k el temporal de la prueba se retira entero', $root);
    echoTerminal(' ');

    echoTerminal('[6] Copiar a subidas tiene las mismas guardas, y simulando no escribe');
    $simulation = new SeedContext();
    $copyRefused = [
        '6a un origen fuera de statics/images/' => ['app/config/database.php', 'statics/uploads/publications', 'zz-siembra-x', 'a.png'],
        '6b una carpeta sin el prefijo' => ['statics/images/generic-image-placeholder.png', 'statics/uploads/publications', 'otra', 'a.png'],
        '6c una subcarpeta con «..»' => ['statics/images/generic-image-placeholder.png', 'statics/uploads/publications', 'zz-siembra-x/..', 'a.png'],
        '6d un nombre con barra' => ['statics/images/generic-image-placeholder.png', 'statics/uploads/publications', 'zz-siembra-x', '../a.png'],
        '6e una base fuera de statics/uploads/' => ['statics/images/generic-image-placeholder.png', 'statics/images', 'zz-siembra-x', 'a.png'],
    ];
    foreach ($copyRefused as $name => [$source, $base, $folder, $file]) {
        $message = $error(fn () => $simulation->copyToUploads($source, $base, $folder, $file, true));
        $check(str_starts_with($message, 'PARA'), "{$name} se para", $message ?: 'no se paró');
    }
    $simulated = $simulation->copyToUploads('statics/images/generic-image-placeholder.png', 'statics/uploads/publications', 'zz-siembra-simulada/attachments', 'a.png', true);
    $check($simulated === 'statics/uploads/publications/zz-siembra-simulada/attachments/a.png' && !file_exists(basepath('statics/uploads/publications/zz-siembra-simulada')), '6f simulando devuelve la ruta de la columna y no crea nada', $simulated);
    echoTerminal(' ');

    echoTerminal('[7] c1 distingue el clon del framework por su marca (en un temporal propio)');
    $markRoot = sys_get_temp_dir() . '/zz-seed-planner-' . bin2hex(random_bytes(6));
    $markFile = $markRoot . '/' . Distribution::MARK_FILE;
    try {
        $markMounted = mkdir($markRoot, 0755, true) && file_put_contents($markFile, "zz-prueba\n") !== false;
        $check($markMounted, '7· el temporal con la marca se monta', $markRoot);
        $withMark = Distribution::isDistribution($markRoot);
        $withoutMark = Distribution::isDistribution($markRoot . '-sin-marca');
        $check($withMark && !$withoutMark, '7a la marca en la raíz dice clon, y sin ella no');
        $enabledNow = $classify([], $expected, false)['enabled'];
        $withProject = array_merge($enabledNow, ['ZzProyecto\Seeds\ZzSeeder']);
        $asClone = $classify($withProject, $expected, $withMark);
        $check($asClone['ok'] && $asClone['project'] === ['ZzProyecto\Seeds\ZzSeeder'], '7b en el clon, un sembrador de más no falla y se lista como del proyecto', implode(', ', $asClone['project']) ?: 'ninguno');
        $check(!$classify($withProject, $expected, $withoutMark)['ok'], '7c sin la marca, el mismo sembrador de más rompe c1');
        $check(!$classify(array_slice($enabledNow, 1), $expected, $withMark)['ok'], '7d en el clon, uno del framework que falta sigue rompiendo c1');
    } finally {
        if (is_file($markFile) && !unlink($markFile)) {
            echoTerminal("   \e[31m[AVISO]\e[39m no se pudo borrar {$markFile}");
        }
        if (is_dir($markRoot) && !rmdir($markRoot)) {
            echoTerminal("   \e[31m[AVISO]\e[39m no se pudo borrar {$markRoot}");
        }
    }
    $check(!file_exists($markRoot), '7e el temporal de la marca se retira', $markRoot);
    echoTerminal(' ');

    echoTerminal('[8] Un sembrador sin su tabla cuenta como nada sembrado, y se nombra (H718)');
    $missingMapper = new class extends BaseEntityMapper {
        public function __construct()
        {
            $this->table = 'zz_seed_planner_sin_tabla';
            $this->fields = [
                'id' => ['type' => 'int', 'primary_key' => true],
                'name' => ['type' => 'varchar'],
            ];
            parent::__construct();
        }
    };
    $missingSeeder = new class (get_class($missingMapper)) extends ModuleSeeder {
        /**
         * @param class-string<EntityMapper> $target
         */
        public function __construct(private string $target)
        {
        }
        public function mapper(): string
        {
            return $this->target;
        }
        public function markerColumn(): string
        {
            return 'name';
        }
        public function row(int $index, SeedContext $context): array
        {
            return [];
        }
    };
    $usersSeeder = new UsersSeeder();
    $check(!SeedPlanner::tableExists('zz_seed_planner_sin_tabla') && SeedPlanner::tableExists(UsersModel::TABLE), '8a la tabla de juguete no existe y la de usuarios sí: el instrumento ve las dos');
    $missingTables = null;
    $thrown = '';
    $ids = [];
    try {
        $ids = SeedPlanner::seededIds([$usersSeeder, $missingSeeder], $missingTables);
    } catch (\Throwable $e) {
        $thrown = get_class($e) . ': ' . $e->getMessage();
    }
    $check($thrown === '' && ($ids['zz_seed_planner_sin_tabla'] ?? null) === [], '8b seededIds() no lanza y da cero filas de la tabla que falta', $thrown ?: var_export($ids['zz_seed_planner_sin_tabla'] ?? null, true));
    $check($missingTables === [get_class($missingSeeder) => 'zz_seed_planner_sin_tabla'], '8c la devuelve con su sembrador, y solo a ella', var_export($missingTables, true));
    $check(array_key_exists(UsersModel::TABLE, $ids), '8d el sembrador con tabla se sigue mirando');
    echoTerminal(' ');

    echoTerminal('[9] Varios sembradores del mismo mapper corren todos (H768)');
    $first = $factory->make(NewsMapper::class, []);
    $second = $factory->make(NewsMapper::class, []);
    $dependent = $factory->make(NewsletterSuscriberMapper::class, [NewsMapper::class]);
    $sameMapper = SeedPlanner::order([$first, $second]);
    $reversed = SeedPlanner::order([$second, $first]);
    $check(count($sameMapper) === 2 && $sameMapper[0] === $first && $sameMapper[1] === $second && $reversed[0] === $second && $reversed[1] === $first, '9a dos del mismo mapper corren los dos, en el orden de registro', count($sameMapper) . ' sembrador(es)');
    $withDependent = SeedPlanner::order([$dependent, $first, $second]);
    $check($withDependent === [$first, $second, $dependent], '9b el que depende de ese mapper corre después de los dos', count($withDependent) . ' sembrador(es)');
    $sharedCycle = $error(fn () => SeedPlanner::order([$factory->make(NewsMapper::class, [NewsletterSuscriberMapper::class]), $first, $dependent]));
    $check(str_starts_with($sharedCycle, 'PARA: hay un ciclo'), '9c un ciclo por el primer sembrador del mapper, no el último, sigue parando', $sharedCycle ?: 'no se detectó');
    //Sobre el mapper de juguete de [8]: su único obligatorio es `name`, y simular no toca la base.
    $labelled = static fn (string $label): ModuleSeeder => new class (get_class($missingMapper), $label) extends ModuleSeeder {
        /**
         * @param class-string<EntityMapper> $target
         */
        public function __construct(private string $target, private string $label)
        {
        }
        public function mapper(): string
        {
            return $this->target;
        }
        public function markerColumn(): string
        {
            return 'name';
        }
        public function row(int $index, SeedContext $context): array
        {
            return ['name' => $this->text($this->label, $index)];
        }
    };
    $simulatedRows = SeedPlanner::simulate(SeedPlanner::order([$labelled('uno'), $labelled('dos')]), 1, new SeedContext());
    $names = array_column($simulatedRows[get_class($missingMapper)] ?? [], 'name');
    $check(count($names) === 2 && str_contains((string) $names[0], 'uno') && str_contains((string) $names[1], 'dos'), '9d la simulación suma las filas de los dos, sin pisar las del primero', implode(', ', array_map('strval', $names)) ?: 'ninguna');
    echoTerminal(' ');

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El sembrador descubre los seeders, los ordena por sus dependencias, detecta ciclos y dependencias sin seeder, y sin pedirlo solo simula.')->setEffects([CliActions::EFFECT_NONE])->register();
