<?php

//Volcado de traducciones dinámicas al JSON (también en el mismo segundo) y la fila con la errata DYNAMIC_TRANSCALTIONS.
//Respalda y repone la carpeta entera (sus volcados podan copias fechadas) y las tres filas de configuración, en crudo.
//@areas src/app/classes/PiecesPHP/BuiltIn/
//@areas src/app/classes/PiecesPHP/LocalizationSystem/
//@lane alone deja traducciones pendientes, y el arranque de otra orden las vuelca y las vacía

use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\LocalizationSystem\Packages\JSONTranslationsPackage;
use PiecesPHP\LocalizationSystem\Util\DynamicTranslationsHelper;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/dynamic-translations-sync', function ($args) {

    echoTerminal("\e[33m[TEST:DynamicTranslationsSync] Volcado de traducciones dinámicas de la base al JSON\e[39m");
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

    $config = get_config('DYNAMIC_TRANSLATIONS');
    $dataConfigName = $config['dataConfigName'];
    $lastDateConfigName = $config['lastDateConfigName'];
    $directorio = basepath("app/lang/{$config['folderName']}");
    $jsonActual = "{$directorio}/current-translations.json";
    $logs = fn() => glob("{$directorio}/{$config['filePrefix']}*.json") ?: [];

    $jsonOriginal = is_file($jsonActual) ? file_get_contents($jsonActual) : false;
    $datosOriginales = GenericContentPseudoMapper::getContentData($dataConfigName);
    $fechaOriginal = GenericContentPseudoMapper::getContentData($lastDateConfigName);
    $logsAntes = $logs();

    //Ruta relativa → sha1 de cada archivo de la carpeta, subcarpetas incluidas.
    $carpetaTraducciones = rtrim($directorio, '/');
    $huellaCarpeta = function (string $raiz): array {
        $mapa = [];
        if (is_dir($raiz)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS)) as $archivo) {
                $mapa[substr($archivo->getPathname(), strlen($raiz) + 1)] = (string) sha1_file($archivo->getPathname());
            }
        }
        ksort($mapa, \SORT_STRING);
        return $mapa;
    };
    $copiarArchivos = function (string $desde, string $hacia, array $rutas): bool {
        $bien = true;
        foreach ($rutas as $ruta) {
            $destino = dirname("{$hacia}/{$ruta}");
            $bien = (is_dir($destino) || mkdir($destino, 0775, true)) && copy("{$desde}/{$ruta}", "{$hacia}/{$ruta}") && $bien;
        }
        return $bien;
    };
    $huellaCarpetaAntes = $huellaCarpeta($carpetaTraducciones);
    $database = (new \PiecesPHP\Core\BaseModel())->getDatabase();
    if ($database === null) {
        $check(false, 'b0 hay conexión a la base');
        return ['success' => false, 'message' => 'Sin conexión a la base.'];
    }
    $respaldoCarpeta = sys_get_temp_dir() . '/zz-sync-traducciones-' . bin2hex(random_bytes(4));
    $respaldada = mkdir($respaldoCarpeta, 0700) && $copiarArchivos($carpetaTraducciones, $respaldoCarpeta, array_keys($huellaCarpetaAntes)) && $huellaCarpeta($respaldoCarpeta) === $huellaCarpetaAntes;

    //Las dos filas de lo pendiente, la buena y la de la errata, en crudo: se reponen tal cual, también si no existían.
    $tabla = (new SettingsModel())->getModel()->getTable();
    $prefijoFila = sha1(GenericContentPseudoMapper::class) . '|';
    $filaNueva = $prefijoFila . GenericContentPseudoMapper::CONTENT_DYNAMIC_TRANSLATIONS;
    $filaVieja = $prefijoFila . GenericContentPseudoMapper::LEGACY_CONTENT_DYNAMIC_TRANSLATIONS;
    $crudo = function (string $nombre) use ($database, $tabla): ?string {
        $consulta = $database->prepare("SELECT value FROM `{$tabla}` WHERE name = ?");
        $consulta->execute([$nombre]);
        $valor = $consulta->fetchColumn();
        return $valor === false ? null : (string) $valor;
    };
    //La huella de una fila (id y valor), nunca el valor: las negativas de restore no pueden tocar otras filas.
    $huellaFila = function (string $nombre) use ($database, $tabla): ?string {
        $consulta = $database->prepare("SELECT id, value FROM `{$tabla}` WHERE name = ?");
        $consulta->execute([$nombre]);
        $fila = $consulta->fetch(\PDO::FETCH_ASSOC);
        return is_array($fila) ? sha1((string) json_encode([(int) $fila['id'], $fila['value']])) : null;
    };
    $crudosAntes = [$filaNueva => $crudo($filaNueva), $filaVieja => $crudo($filaVieja)];
    $idsAntes = [];
    foreach (array_keys($crudosAntes) as $nombre) {
        $consulta = $database->prepare("SELECT id FROM `{$tabla}` WHERE name = ?");
        $consulta->execute([$nombre]);
        $idsAntes[$nombre] = $consulta->fetchColumn();
    }
    $migracion = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/databases/actualizaciones/2026-10-26-errata-traducciones-dinamicas.sql';
    $migrar = function () use ($database, $migracion): void {
        $sentencias = preg_split('/;\s*\n/', (string) preg_replace('/^--.*$/m', '', (string) file_get_contents($migracion)));
        foreach (array_filter(array_map('trim', $sentencias ?: [])) as $sentencia) {
            $database->exec($sentencia);
        }
    };
    $ponerVieja = function (array $pendiente) use ($database, $tabla, $filaVieja): void {
        $valor = json_encode([GenericContentPseudoMapper::LEGACY_CONTENT_DYNAMIC_TRANSLATIONS => json_encode($pendiente), 'langData' => new \stdClass()]);
        $database->prepare("INSERT INTO `{$tabla}` (name, value) VALUES (?, ?)")->execute([$filaVieja, $valor]);
    };

    $sincronizar = get_config('add_dynamic_translations');
    $grupo = 'zz-prueba-sync-' . bin2hex(random_bytes(3));
    $clave = 'zz clave de prueba';

    //Prepara el JSON con fecha $json y la base con fecha $base y una traducción pendiente; devuelve [volcada, fecha de la base tras sincronizar].
    $escenario = function (\DateTime $json, \DateTime $base) use ($sincronizar, $grupo, $clave, $dataConfigName, $lastDateConfigName): array {
        $paquete = DynamicTranslationsHelper::getCurrentDynamicTranslationsJSON();
        //RETORNO-IGNORADO: si no se escribiera, «volcada» saldría false y el caso lo diría.
        DynamicTranslationsHelper::saveCurrentDynamicTranslationsJSON(new JSONTranslationsPackage($json, $paquete->getData()));
        GenericContentPseudoMapper::setContentData($dataConfigName, ['es' => [$grupo => [$clave => 'zz valor']]]);
        GenericContentPseudoMapper::setContentData($lastDateConfigName, $base);
        ($sincronizar)();
        $volcada = (DynamicTranslationsHelper::getCurrentDynamicTranslationsJSON()->getData()['es'][$grupo][$clave] ?? null) === 'zz valor';
        $fecha = GenericContentPseudoMapper::getContentData($lastDateConfigName);
        return [$volcada, $fecha instanceof \DateTime ? $fecha->format('Y-m-d H:i:s') : var_export($fecha, true)];
    };

    try {
        if (!$check($respaldada && isset($huellaCarpetaAntes['current-translations.json']), 'banco: la carpeta de traducciones, respaldada entera y con la misma huella', $respaldoCarpeta)) {
            throw new \RuntimeException('sin respaldo de la carpeta no se escribe nada');
        }
        $check(is_callable($sincronizar) && $jsonOriginal !== false, 'banco: la lógica del include está en add_dynamic_translations y el JSON existe');

        echoTerminal('[1/3] Mismo segundo');
        $instante = new \DateTime('2026-09-17 10:00:00');
        [$volcada, $fecha] = $escenario($instante, clone $instante);
        $check($volcada && $fecha === '1990-01-01 00:00:00', 's1 la base con la MISMA fecha que el JSON se vuelca y su fecha vuelve a 1990', "volcada " . var_export($volcada, true) . ", fecha {$fecha}");
        echoTerminal(' ');

        echoTerminal('[2/3] Base anterior al JSON');
        $check(file_put_contents($jsonActual, (string) $jsonOriginal) !== false, 'banco: JSON restaurado entre escenarios');
        [$volcada, $fecha] = $escenario(new \DateTime('2026-09-17 10:00:01'), new \DateTime('2026-09-17 10:00:00'));
        $check(!$volcada && $fecha === '2026-09-17 10:00:00', 'a1 la base anterior al JSON no se vuelca y su fecha no cambia', "volcada " . var_export($volcada, true) . ", fecha {$fecha}");
        echoTerminal(' ');

        echoTerminal('[3/4] La fila con la errata DYNAMIC_TRANSCALTIONS');
        $check($tabla === 'pcsphp_app_config' && is_file($migracion), 'banco: la migración existe y nombra la tabla de esta instalación', $tabla);
        $pendiente = ['es' => [$grupo => [$clave => 'zz valor de la fila vieja']]];
        $database->prepare("DELETE FROM `{$tabla}` WHERE name IN (?, ?)")->execute([$filaNueva, $filaVieja]);
        $ponerVieja($pendiente);
        $check(GenericContentPseudoMapper::getContentData($dataConfigName) === $pendiente, 'e1 sin la fila nueva, lo pendiente se lee de la fila con la errata');
        $check($crudo($filaNueva) === null && $crudo($filaVieja) !== null, 'e2 y leer no escribe: ni crea la nueva ni toca la vieja');
        $migrar();
        $check($crudo($filaVieja) === null && GenericContentPseudoMapper::getContentData($dataConfigName) === $pendiente, 'e3 tras la migración solo queda la fila nueva, con lo pendiente');
        //El código nuevo desplegado antes de migrar: su primer guardado deja la fila nueva vacía junto a la vieja.
        $database->prepare("DELETE FROM `{$tabla}` WHERE name IN (?, ?)")->execute([$filaNueva, $filaVieja]);
        $ponerVieja($pendiente);
        GenericContentPseudoMapper::setContentData($dataConfigName, []);
        $migrar();
        $check($crudo($filaVieja) === null && GenericContentPseudoMapper::getContentData($dataConfigName) === $pendiente, 'e4 con la nueva ya creada y vacía, la migración la sustituye por la vieja');
        echoTerminal(' ');

        echoTerminal('[4/4] Si el JSON no se puede escribir, lo pendiente sigue en la base (G7-17)');
        //Una carpeta propia de solo lectura como carpeta de las traducciones: escribir en ella es imposible.
        $carpeta = 'zz-prueba-solo-lectura-' . bin2hex(random_bytes(3));
        $rutaCarpeta = basepath("app/lang/{$carpeta}");
        $configuracionOriginal = $config;
        try {
            $check(mkdir($rutaCarpeta, 0775) && chmod($rutaCarpeta, 0555) && !is_writable($rutaCarpeta), 'banco: una carpeta propia sin escritura', $rutaCarpeta);
            set_config('DYNAMIC_TRANSLATIONS', ['folderName' => $carpeta] + $config);
            $pendiente = ['es' => [$grupo => [$clave => 'zz valor que no se pudo volcar']]];
            GenericContentPseudoMapper::setContentData($dataConfigName, $pendiente);
            GenericContentPseudoMapper::setContentData($lastDateConfigName, new \DateTime());
            ($sincronizar)();
            clearstatcache();
            $check(GenericContentPseudoMapper::getContentData($dataConfigName) === $pendiente, 'w1 la escritura falla y la base NO se vacía');
            $check(glob("{$rutaCarpeta}/*") === [], 'w2 y no queda nada a medias en la carpeta', (string) json_encode(glob("{$rutaCarpeta}/*")));
        } finally {
            set_config('DYNAMIC_TRANSLATIONS', $configuracionOriginal);
            if (is_dir($rutaCarpeta)) {
                //RETORNO-IGNORADO: se abre para poder quitarla; si no se pudiera, la comprobación de abajo lo diría.
                chmod($rutaCarpeta, 0775);
                //RETORNO-IGNORADO: lo comprueba w3.
                rmdir($rutaCarpeta);
            }
            $check(!is_dir($rutaCarpeta), 'w3 la carpeta de la prueba no queda');
        }
        echoTerminal(' ');

        echoTerminal('[5/5] El recorrido (recorridos-datos): copia, volcado que poda, y restore que repone lo podado');
        if (!class_exists('WalkthroughData')) {
            echoTerminal('   [OMITIDO] no está src/app/core/extensions/recorridos-datos.php, que no viaja en la distribución');
        } else {
            $patron = \WalkthroughData::translationsLogPattern((string) $config['filePrefix']);
            $fechadas = function () use ($carpetaTraducciones, $patron): array {
                $nombres = array_values(array_filter(scandir($carpetaTraducciones) ?: [], fn(string $n): bool => preg_match($patron, $n) === 1));
                sort($nombres, \SORT_STRING);
                return $nombres;
            };
            //Copias «reales» simuladas, más viejas que cualquiera: con ellas hay 21 y el volcado, que pone la 22, poda.
            $simuladas = [];
            for ($i = 0, $n = max(1, 21 - count($fechadas())); $i < $n; $i++) {
                $nombre = $config['filePrefix'] . sprintf('2000-01-02 00:00:%02d', $i) . '.json';
                $contenido = (string) json_encode(['data' => [], 'zz-sync-simulada' => $i]);
                if (file_put_contents("{$carpetaTraducciones}/{$nombre}", $contenido) === strlen($contenido)) {
                    $simuladas[$nombre] = sha1($contenido);
                }
            }
            $antes = $fechadas();
            $podable = (string) array_key_first($simuladas);
            $check(count($simuladas) === $n && count($antes) >= 21 && $antes[0] === $podable, 'r1 CANARIO: 21 copias fechadas o más, la más vieja simulada', count($antes) . ' copias; la más vieja ' . ($antes[0] ?? 'ninguna'));
            $carpetasCopia = [sys_get_temp_dir() . '/pcsphp-recorridos-trad-' . bin2hex(random_bytes(4)), sys_get_temp_dir() . '/pcsphp-recorridos-trad-' . bin2hex(random_bytes(4))];
            $copia = "{$carpetasCopia[0]}/copia.json";
            $manipulada = "{$carpetasCopia[1]}/copia.json";
            try {
                $check(mkdir($carpetasCopia[0], 0700) && mkdir($carpetasCopia[1], 0700), 'banco: las dos carpetas de copia del recorrido');
                $guardado = \WalkthroughData::translationsSave($database, $copia);
                $check($guardado['ok'], 'r2 translations-save copia las filas, el JSON y la carpeta con sus copias fechadas', implode(' ', $guardado['lines']));
                //Lo que deja el recorrido: un texto del grupo pendiente y el volcado de la petición siguiente. En otro
                //segundo que el volcado de s1: la copia fechada lleva la hora en el nombre.
                sleep(1);
                GenericContentPseudoMapper::setContentData($dataConfigName, ['es' => [\WalkthroughData::TRANSLATIONS_GROUP => ['zz-sync-poda' => 'zz-sync-poda']]]);
                GenericContentPseudoMapper::setContentData($lastDateConfigName, new \DateTime());
                ($sincronizar)();
                clearstatcache();
                $despues = $fechadas();
                $nuevas = array_values(array_diff($despues, $antes));
                $check(!in_array($podable, $despues, true) && count($nuevas) === 1 && count($despues) === 20, 'r3 CANARIO: el volcado deja su copia y la poda se lleva la simulada más vieja', count($despues) . ' quedan; nueva ' . json_encode($nuevas));
                $repuesto = \WalkthroughData::translationsRestoreOrCheck($database, $copia, true);
                clearstatcache();
                $check($repuesto['ok'], 'r4 translations-restore: filas, JSON y carpeta entera con la huella de la copia', implode(' | ', $repuesto['lines']));
                $check(is_file("{$carpetaTraducciones}/{$podable}") && sha1_file("{$carpetaTraducciones}/{$podable}") === $simuladas[$podable], 'r5 la copia que se llevó la poda vuelve byte a byte', $podable);
                $check(count($nuevas) === 1 && !is_file("{$carpetaTraducciones}/{$nuevas[0]}"), 'r6 la copia nueva del recorrido no queda');

                //Las negativas: ninguna escribe, y la fila mail no cambia. La fila entera se guarda antes y se repone si cambió.
                $consulta = $database->prepare("SELECT * FROM `{$tabla}` WHERE name = ?");
                $consulta->execute(['mail']);
                $filaMail = $consulta->fetch(\PDO::FETCH_ASSOC);
                $huellaMail = $huellaFila('mail');
                $idMail = is_array($filaMail) ? (int) $filaMail['id'] : false;
                $leida = json_decode((string) file_get_contents($copia), true);
                if (!is_array($filaMail) || $huellaMail === null || !is_array($leida)) {
                    echoTerminal('   [OMITIDO] n0-n5: sin fila mail en esta instalación, o la copia no se lee');
                } else {
                    try {
                        $vieja = $leida;
                        $vieja['savedAt'] = time() - 31 * 60;
                        $ajena = $leida;
                        $ajena['rows']['mail'] = ['id' => (int) $idMail, 'value' => 'zz-sync-falsa'];
                        $idAjeno = $leida;
                        $idAjeno['rows'][\WalkthroughData::translationsRowNames()[0]] = ['id' => (int) $idMail, 'value' => 'zz-sync-falsa'];
                        $negativas = [
                            'n1 restore se niega con una copia de hace 31 minutos' => [$vieja, 'de hace 31 min'],
                            'n2 restore se niega con una copia que trae la fila mail' => [$ajena, '1 ajena(s): mail'],
                            'n3 restore se niega con una copia que pone a una de sus filas el id de la fila mail' => [$idAjeno, 'lo lleva hoy otra fila'],
                        ];
                        foreach ($negativas as $nombre => [$contenido, $motivo]) {
                            $escrita = file_put_contents($manipulada, (string) json_encode($contenido)) !== false;
                            $negativa = \WalkthroughData::translationsRestoreOrCheck($database, $manipulada, true);
                            $check($escrita && !$negativa['ok'] && str_contains($negativa['lines'][0] ?? '', $motivo), $nombre, implode(' | ', $negativa['lines']));
                        }
                        $check($huellaFila('mail') === $huellaMail, 'n4 la fila mail, igual antes y después de las negativas');
                        $comprobado = \WalkthroughData::translationsRestoreOrCheck($database, $copia, false);
                        $check($comprobado['ok'], 'n5 y lo del recorrido, igual a la copia: las negativas no escribieron nada', implode(' | ', $comprobado['lines']));
                    } finally {
                        if ($huellaFila('mail') !== $huellaMail) {
                            $database->prepare("DELETE FROM `{$tabla}` WHERE name = ? OR id = ?")->execute(['mail', $idMail]);
                            $columnas = implode('`, `', array_keys($filaMail));
                            $marcas = implode(', ', array_fill(0, count($filaMail), '?'));
                            $database->prepare("INSERT INTO `{$tabla}` (`{$columnas}`) VALUES ({$marcas})")->execute(array_values($filaMail));
                            \PiecesPHP\Settings\ORM\SettingsModel::forgetCache();
                        }
                        $check($huellaFila('mail') === $huellaMail, 'n6 la fila mail queda como estaba');
                    }
                }

                //El modo y el JSON de la copia se validan antes de escribir nada en current-translations.json.
                if (is_array($leida) && is_string($leida['json'] ?? null)) {
                    $antesDeLasNegativas = \WalkthroughData::translationsRestoreOrCheck($database, $copia, false);
                    $check($antesDeLasNegativas['ok'], 'm0 CANARIO: antes de las negativas del modo y del JSON, todo igual a la copia', implode(' | ', $antesDeLasNegativas['lines']));
                    $conModo = function (mixed $modo) use ($leida): array {
                        $copiaMala = $leida;
                        $copiaMala['mode'] = $modo;
                        return $copiaMala;
                    };
                    $conJson = function (string $json) use ($leida): array {
                        $copiaMala = $leida;
                        $copiaMala['json'] = $json;
                        return $copiaMala;
                    };
                    $negativasDeForma = [
                        'm1 restore se niega con un modo con setuid (0777|04000)' => [$conModo(0777 | 04000), 'no es un entero entre 0 y 0777'],
                        'm2 restore se niega con un modo con sticky (01777)' => [$conModo(01777), 'no es un entero entre 0 y 0777'],
                        'm3 restore se niega con un modo negativo' => [$conModo(-1), 'no es un entero entre 0 y 0777'],
                        'm4 restore se niega con un modo que no es entero' => [$conModo('0664'), 'no es un entero entre 0 y 0777'],
                        'j1 restore se niega con un JSON cuya traducción no es texto' => [$conJson('{"data":{"es":{"zz-sync":{"clave":123}}},"updated":"2026-01-01 00:00:00"}'), 'una traducción no es un texto'],
                        'j2 restore se niega con un JSON sin updated' => [$conJson('{"data":{"es":{"zz-sync":{"clave":"valor"}}}}'), 'sus claves tienen que ser data y updated'],
                        'j3 restore se niega con un JSON con una fecha que no es Y-m-d H:i:s' => [$conJson('{"data":[],"updated":"ayer"}'), 'updated no es una fecha'],
                        'j4 restore se niega con algo que no es un objeto JSON' => [$conJson('"zz-sync"'), 'no es un objeto JSON'],
                    ];
                    foreach ($negativasDeForma as $nombre => [$contenido, $motivo]) {
                        $escrita = file_put_contents($manipulada, (string) json_encode($contenido)) !== false;
                        $negativa = \WalkthroughData::translationsRestoreOrCheck($database, $manipulada, true);
                        $check($escrita && !$negativa['ok'] && str_contains($negativa['lines'][0] ?? '', $motivo), $nombre, implode(' | ', $negativa['lines']));
                    }
                    $trasLasNegativas = \WalkthroughData::translationsRestoreOrCheck($database, $copia, false);
                    $check($trasLasNegativas['ok'], 'm5 y tras ellas, todo igual a la copia: ninguna escribió', implode(' | ', $trasLasNegativas['lines']));
                    //Un modo 0666 vale, pero el archivo repuesto queda sin escritura para otros (0664). La carpeta está respaldada.
                    $alterado = file_put_contents($jsonActual, $leida['json'] . ' ') !== false;
                    $escrita = file_put_contents($manipulada, (string) json_encode($conModo(0666))) !== false;
                    $repuesto0666 = \WalkthroughData::translationsRestoreOrCheck($database, $manipulada, true);
                    clearstatcache();
                    $modoFinal = is_file($jsonActual) ? (fileperms($jsonActual) & 0777) : null;
                    $check($alterado && $escrita && $repuesto0666['ok'] && $modoFinal === 0664, 'm6 una copia con modo 0666 se repone, y current-translations.json queda en 0664', 'modo ' . ($modoFinal === null ? 'sin archivo' : decoct($modoFinal)) . ' · ' . implode(' | ', $repuesto0666['lines']));
                }
            } finally {
                foreach ([$copia, $manipulada] as $archivoCopia) {
                    if (is_file($archivoCopia)) {
                        //RETORNO-IGNORADO: lo comprueba r7.
                        unlink($archivoCopia);
                    }
                }
                foreach ($carpetasCopia as $carpetaCopia) {
                    if (is_dir($carpetaCopia)) {
                        //RETORNO-IGNORADO: lo comprueba r7.
                        rmdir($carpetaCopia);
                    }
                }
                $check(!is_dir($carpetasCopia[0]) && !is_dir($carpetasCopia[1]), 'r7 las copias del recorrido no quedan en el temporal');
            }
        }

    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        if ($jsonOriginal !== false) {
            $restaurado = file_put_contents($jsonActual, $jsonOriginal);
            $check($restaurado !== false && file_get_contents($jsonActual) === $jsonOriginal, 'z1 current-translations.json restaurado byte a byte');
        }
        GenericContentPseudoMapper::setContentData($dataConfigName, $datosOriginales);
        GenericContentPseudoMapper::setContentData($lastDateConfigName, $fechaOriginal);
        foreach ($crudosAntes as $nombre => $valor) {
            $database->prepare("DELETE FROM `{$tabla}` WHERE name = ?")->execute([$nombre]);
            if ($valor !== null) {
                $database->prepare("INSERT INTO `{$tabla}` (id, name, value) VALUES (?, ?, ?)")->execute([$idsAntes[$nombre], $nombre, $valor]);
            }
        }
        $idsDespues = [];
        foreach (array_keys($crudosAntes) as $nombre) {
            $consulta = $database->prepare("SELECT id FROM `{$tabla}` WHERE name = ?");
            $consulta->execute([$nombre]);
            $idsDespues[$nombre] = $consulta->fetchColumn();
        }
        $check($crudo($filaNueva) === $crudosAntes[$filaNueva] && $crudo($filaVieja) === $crudosAntes[$filaVieja] && $idsDespues === $idsAntes, 'z3 las dos filas de lo pendiente, como estaban (valor en crudo e id)');
        foreach (array_diff($logs(), $logsAntes) as $nuevo) {
            //RETORNO-IGNORADO: log de volcado creado por la prueba; se comprueba abajo que no queda.
            unlink($nuevo);
        }
        $check(count(array_diff($logs(), $logsAntes)) === 0, 'z2 sin logs de volcado de la prueba');
        if (is_dir($respaldoCarpeta) && !$respaldada) {
            $check(false, 'z4 el respaldo de la carpeta salió a medias: la carpeta no se toca (repasarla a mano)');
        }
        if (is_dir($respaldoCarpeta)) {
            if ($respaldada) {
                $repuesta = true;
                $respaldadas = $huellaCarpeta($respaldoCarpeta);
                foreach (array_keys(array_diff_key($huellaCarpeta($carpetaTraducciones), $respaldadas)) as $sobrante) {
                    $repuesta = unlink("{$carpetaTraducciones}/{$sobrante}") && $repuesta;
                }
                $repuesta = $copiarArchivos($respaldoCarpeta, $carpetaTraducciones, array_keys(array_diff_assoc($respaldadas, $huellaCarpeta($carpetaTraducciones)))) && $repuesta;
                clearstatcache();
                $check($repuesta && $huellaCarpeta($carpetaTraducciones) === $huellaCarpetaAntes, 'z4 la carpeta de traducciones queda como estaba: mismos archivos y misma huella');
            }
            $limpio = true;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($respaldoCarpeta, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entrada) {
                $limpio = ($entrada->isDir() ? rmdir($entrada->getPathname()) : unlink($entrada->getPathname())) && $limpio;
            }
            $check(rmdir($respaldoCarpeta) && $limpio, 'z5 el respaldo temporal de la carpeta no queda');
        }
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El volcado de traducciones dinámicas incluye lo guardado en el mismo segundo que el último volcado.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
