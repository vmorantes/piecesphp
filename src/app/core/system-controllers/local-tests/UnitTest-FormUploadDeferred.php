<?php

//Lo aplazado de FormUploadHandler, guarda a guarda: cada caso corre con la clase tal como es y con un doble de la suite al que se
//le quitó esa guarda, y el doble tiene que caer. Sobre statics/uploads/zz-agente-fud-* y el temporal; no toca la base.

use PiecesPHP\Core\Forms\FileValidator;
use PiecesPHP\Core\Forms\FormUploadHandler;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/form-upload-deferred', function ($args) {

    echoTerminal("\e[33m[TEST:FormUploadDeferred] Los archivos aplazados, guarda a guarda\e[39m");
    echoTerminal('');
    $bench = new UploadBench('zz-agente-fud-');
    $temporal = sys_get_temp_dir() . '/' . $bench->prefix;
    $enlace = append_to_path_system((string) get_config('upload_dir'), $bench->prefix);
    $url = trim(str_replace(base_url(), '', append_to_url((string) get_config('upload_dir_url'), $bench->prefix)), '/');
    $archivosAntes = $_FILES;
    $sufijo = ProtectedUploads::suffix();

    //Vacía el árbol de la prueba, sin seguir enlaces.
    $vacia = function (string $carpeta) use (&$vacia): void {
        foreach (is_dir($carpeta) ? (scandir($carpeta) ?: []) : [] as $nombre) {
            if ($nombre === '.' || $nombre === '..') {
                continue;
            }
            $ruta = "{$carpeta}/{$nombre}";
            if (is_dir($ruta) && !is_link($ruta)) {
                $vacia($ruta);
                //RETORNO-IGNORADO: lo comprueba z1.
                rmdir($ruta);
            } else {
                //RETORNO-IGNORADO: lo comprueba z1.
                unlink($ruta);
            }
        }
    };

    try {
        if (!mkdir("{$temporal}/real", 0700, true)) {
            throw new \RuntimeException('No se pudo crear el temporal.');
        }
        //En la terminal no hay subidas de verdad: estas funciones, solo en este proceso, dan por subido lo que haya en el temporal.
        $sustitutas = '';
        foreach (['PiecesPHP\\Core\\Forms', 'PiecesPHP\\Core\\Statics'] as $espacio) {
            $sustitutas .= "namespace {$espacio} {\n    function is_uploaded_file(string \$f): bool { return is_file(\$f) && str_starts_with(\$f, " . var_export("{$temporal}/", true) . "); }\n    function move_uploaded_file(string \$a, string \$b): bool { return is_uploaded_file(\$a) && @rename(\$a, \$b); }\n}\n";
        }
        if (file_put_contents("{$temporal}/subidas.php", "<?php\n{$sustitutas}") === false) {
            throw new \RuntimeException('No se pudieron escribir las sustitutas.');
        }
        require "{$temporal}/subidas.php";

        $numero = 0;
        //Una subida de texto en $_FILES: su contenido dice cuál es.
        $sube = function (string $campo, string $contenido, string $nombre, bool $anidado = false) use ($temporal, &$numero): void {
            $archivo = "{$temporal}/subida-" . $numero++;
            if (file_put_contents($archivo, $contenido) === false) {
                throw new \RuntimeException('No se pudo escribir la subida.');
            }
            $datos = ['name' => $nombre, 'type' => 'text/plain', 'tmp_name' => $archivo, 'error' => \UPLOAD_ERR_OK, 'size' => strlen($contenido)];
            $_FILES[$campo] = $anidado ? array_map(fn (mixed $dato): array => [$dato], $datos) : $datos;
        };
        //La base de la prueba: solo cuenta si hay transacción, y deja mirar el disco en cada paso.
        $base = fn (bool $abierta = false, ?\Closure $alConfirmar = null, ?\Closure $alDeshacer = null): \PDO => new class ($abierta, $alConfirmar, $alDeshacer) extends \PDO {
            public function __construct(private bool $open, private ?\Closure $onCommit, private ?\Closure $onRollBack)
            {
            }
            public function beginTransaction(): bool
            {
                return $this->open = true;
            }
            public function inTransaction(): bool
            {
                return $this->open;
            }
            public function commit(): bool
            {
                $done = $this->onCommit === null || ($this->onCommit)() !== false;
                $this->open = !$done;
                return $done;
            }
            public function rollBack(): bool
            {
                if ($this->onRollBack !== null) {
                    ($this->onRollBack)();
                }
                $this->open = false;
                return true;
            }
        };
        $tipos = [FileValidator::TYPE_ANY];
        //Lo que hay en disco, con su nombre real y lo oculto: nombre => contenido.
        $disco = function () use ($enlace): array {
            $hay = [];
            clearstatcache();
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) realpath($enlace), \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $archivo) {
                if ($archivo instanceof \SplFileInfo) {
                    $nombre = substr($archivo->getPathname(), strlen((string) realpath($enlace)) + 1);
                    $hay[$nombre] = $archivo->isDir() ? '(carpeta)' : (string) file_get_contents($archivo->getPathname());
                }
            }
            ksort($hay);
            return $hay;
        };
        //Cada caso empieza con la carpeta de subidas recién hecha: normal, o un enlace a otro sitio.
        $prepara = function (array $contenido, bool $enlazada = false) use ($enlace, $temporal, $vacia): void {
            $_FILES = [];
            $vacia($enlace);
            $vacia("{$temporal}/real");
            if (is_link($enlace)) {
                //RETORNO-IGNORADO: si siguiera, symlink() o mkdir() fallan aquí abajo.
                unlink($enlace);
            } elseif (is_dir($enlace)) {
                //RETORNO-IGNORADO: si siguiera, symlink() falla aquí abajo.
                rmdir($enlace);
            }
            if (!($enlazada ? symlink("{$temporal}/real", $enlace) : mkdir($enlace, 0775))) {
                throw new \RuntimeException('No se pudo preparar la carpeta del caso.');
            }
            foreach ($contenido as $nombre => $texto) {
                if (file_put_contents("{$enlace}/{$nombre}", $texto) === false) {
                    throw new \RuntimeException("No se pudo sembrar {$nombre}.");
                }
            }
        };
        //Como forModule(): la carpeta, con los enlaces ya resueltos por basepath().
        /** @var \Closure(string, string): FormUploadHandler $nuevo */
        $nuevo = fn (string $clase, string $modo): object => new $clase((string) realpath($enlace), $url, $modo);
        $invoca = fn (object $objeto, string $metodo): mixed => (new \ReflectionMethod($objeto, $metodo))->invoke($objeto);
        $clase = FormUploadHandler::class;
        $dobles = 0;
        //El caso, con la clase tal como es y con el doble: `true` si se comporta como se espera.
        $guarda = function (string $nombre, \Closure $caso, array $cambios) use ($bench, $clase, &$dobles): void {
            $corre = function (string $cual) use ($caso): array {
                try {
                    [$bien, $detalle] = $caso($cual);
                    return [$bien, json_encode($detalle, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES)];
                } catch (\Throwable $e) {
                    return [false, get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 160)];
                }
            };
            [$bien, $detalle] = $corre($clase);
            $bench->check($bien, $nombre, (string) $detalle);
            if ($cambios === []) {
                return;
            }
            $doble = 'FormUploadHandlerZz' . ++$dobles;
            require $bench->overridden($clase, $cambios, $doble);
            [$bien, $detalle] = $corre("PiecesPHP\\Core\\Forms\\{$doble}");
            $bench->check(!$bien, "{$nombre} — y sin su guarda CAE", (string) $detalle);
            echoTerminal('      [DOBLE] ' . mb_substr((string) $detalle, 0, 220));
        };
        $privado = FormUploadHandler::MODE_PRIVATE;
        $publico = FormUploadHandler::MODE_PUBLIC;

        echoTerminal('[a] La carpeta de subidas es un enlace: sustituir por otro del mismo nombre deja el nuevo');
        foreach (['privado' => [$privado, $sufijo], 'público' => [$publico, '']] as $modo => [$cual, $extra]) {
            foreach (['aplazado' => true, 'inmediato' => false] as $camino => $aplazado) {
                $guarda("a {$modo}, {$camino}", function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $url, $cual, $extra, $aplazado): array {
                    $prepara(["a.txt{$extra}" => 'viejo'], true);
                    $sube('uno', 'nuevo', 'a.txt');
                    $h = $nuevo($c, $cual);
                    $aplazado ? $h->deferred()->store($base(), fn (): bool => $h->upload('uno', '', "{$url}/a.txt", $tipos) !== '') : $h->upload('uno', '', "{$url}/a.txt", $tipos);
                    return [$disco() === ["a.txt{$extra}" => 'nuevo'], $disco()];
                }, $aplazado ? [['if ($oldFile !== null && !$keptAside) {', 'if ($oldFile !== null) {']] : ($cual === $privado ? [['$oldPlace !== self::place(ProtectedUploads::privatePath($url))', '$oldFile !== ProtectedUploads::privatePath($url)']] : []));
            }
        }
        echoTerminal('');

        echoTerminal('[b] El orden con la base');
        $sustituye = function (string $c, \PDO $pdo, bool $guarda = true) use ($prepara, $nuevo, $sube, $tipos, $url, $privado, $sufijo): array {
            $prepara(["a.txt{$sufijo}" => 'viejo']);
            $sube('uno', 'nuevo', 'b.txt');
            $h = $nuevo($c, $privado)->deferred();
            return [$h, $h->store($pdo, fn (): bool => $h->upload('uno', '', "{$url}/a.txt", $tipos) !== '' && $guarda)];
        };
        $viejo = ["a.txt{$sufijo}" => 'viejo'];
        $guarda('b1 si el COMMIT devuelve false, el vigente sigue: se retira solo después de confirmar', function (string $c) use ($sustituye, $base, $disco, $viejo): array {
            [, $guardado] = $sustituye($c, $base(false, fn (): bool => false));
            return [!$guardado && $disco() === $viejo, $disco()];
        }, [['$stored = $accepted && (!$ownTransaction || $connection->commit());', 'if ($accepted) { $this->commit(); } $stored = $accepted && (!$ownTransaction || $connection->commit());']]);
        //Como falla PDO de verdad: lanza, con el código del servidor o del cliente en errorInfo.
        $lanza = fn (string $estado, ?int $codigo): \Closure => function () use ($estado, $codigo): bool {
            $e = new \PDOException('zz: el COMMIT falla');
            $e->errorInfo = $codigo !== null ? [$estado, $codigo, 'zz'] : null;
            throw $e;
        };
        $alLanzar = function (string $c, \Closure $commit, string $nombre) use ($prepara, $nuevo, $sube, $tipos, $url, $privado, $viejo, $base, $disco): array {
            $prepara($viejo);
            $sube('uno', 'nuevo', $nombre);
            $h = $nuevo($c, $privado)->deferred();
            $deshecha = false;
            $llego = false;
            try {
                $h->store($base(false, $commit, function () use (&$deshecha): void {
                    $deshecha = true;
                }), fn (): bool => $h->upload('uno', '', "{$url}/a.txt", $tipos) !== '');
            } catch (\PDOException) {
                $llego = true;
            }
            return [$llego && $deshecha, $disco()];
        };
        $guarda('b1b si el COMMIT lanza un error del servidor, no entró: se deshacen los archivos y la base', function (string $c) use ($alLanzar, $lanza, $viejo): array {
            [$bien, $queda] = $alLanzar($c, $lanza('40001', 1213), 'b.txt');
            return [$bien && $queda === $viejo, $queda];
        }, [['} elseif (!$stored) {', '} elseif (false) {']]);
        foreach (['b1c con la conexión perdida' => ['HY000', 2006], 'b1d sin código' => ['', null]] as $caso => [$estado, $codigo]) {
            $guarda("{$caso} no se sabe si entró: ni el vigente ni el nuevo se tocan", function (string $c) use ($alLanzar, $lanza, $viejo, $sufijo, $estado, $codigo): array {
                [$bien, $queda] = $alLanzar($c, $lanza($estado, $codigo), 'b.txt');
                [$bienIgual, $igual] = $alLanzar($c, $lanza($estado, $codigo), 'a.txt');
                $apartados = array_filter($igual, fn (string $nombre): bool => str_starts_with($nombre, '.'), \ARRAY_FILTER_USE_KEY);
                return [$bien && $queda === $viejo + ["b.txt{$sufijo}" => 'nuevo'] && $bienIgual && $igual["a.txt{$sufijo}"] === 'nuevo' && array_values($apartados) === ['viejo'], [$queda, array_values($igual)]];
            }, [['$undecided = !self::commitWasRefused($e);', '$undecided = false;']]);
        }
        $guarda('b2 los archivos vuelven ANTES de soltar el bloqueo de la fila', function (string $c) use ($sustituye, $base, $disco, $viejo): array {
            $visto = null;
            $sustituye($c, $base(false, null, function () use (&$visto, $disco): void {
                $visto = $disco();
            }), false);
            return [$visto === $viejo && $disco() === $viejo, ['al deshacer la base' => $visto]];
        }, [["                    \$this->revert();\n                } finally {", "                    if (\$connection->inTransaction()) { \$connection->rollBack(); } \$this->revert();\n                } finally {"]]);
        $guarda('b3 dentro de una transacción ajena no retira nada: lo decide quien la abrió', function (string $c) use ($sustituye, $base, $disco, $viejo): array {
            $pdo = $base(true);
            [$h, $guardado] = $sustituye($c, $pdo);
            $trasGuardar = $disco();
            $h->revert();
            return [$guardado && $pdo->inTransaction() && $trasGuardar === $viejo + ['b.txt' . \PiecesPHP\Core\Statics\ProtectedUploads::suffix() => 'nuevo'] && $disco() === $viejo, [$trasGuardar, $disco()]];
        }, [['if ($stored && $ownTransaction) {', 'if ($stored) {']]);
        echoTerminal('');

        echoTerminal('[c] Si el proceso muere guardando');
        $guarda('c1 antes de confirmar la base se deshace, y con el COMMIT en marcha no se toca nada', function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $url, $privado, $viejo, $invoca, $sufijo): array {
            $vistos = [];
            foreach (['guardando', 'confirmando'] as $momento) {
                $prepara($viejo);
                $sube('uno', 'nuevo', 'b.txt');
                $h = $nuevo($c, $privado)->deferred();
                $muere = function () use ($h, $invoca, $disco, &$vistos, $momento): void {
                    $invoca($h, 'revertInterrupted');
                    $vistos[$momento] = $disco();
                };
                $h->store($base(false, $momento === 'confirmando' ? $muere : null), function () use ($h, $url, $tipos, $muere, $momento): bool {
                    $subido = $h->upload('uno', '', "{$url}/a.txt", $tipos) !== '';
                    if ($momento === 'guardando') {
                        $muere();
                    }
                    return $subido;
                });
            }
            return [$vistos === ['guardando' => $viejo, 'confirmando' => $viejo + ["b.txt{$sufijo}" => 'nuevo']], $vistos];
        }, [['if ($handler->phase === self::PHASE_STORING) {', 'if (true) {']]);
        $guarda('c1b con un store() dentro de otro y un exit(), se deshacen los dos', function (string $c) use ($prepara, $disco, $enlace, $temporal, $viejo): array {
            $prepara($viejo + ['fuera.txt' => 'nuevo', 'dentro.txt' => 'nuevo']);
            $guion = "{$temporal}/hijo.php";
            /** @var class-string $c */
            $clases = [(new \ReflectionClass(ProtectedUploads::class))->getFileName(), (new \ReflectionClass($c))->getFileName()];
            $codigo = 'function get_config($n) { return false; } function log_exception($e) { echo $e->getMessage(); }'
                . 'require ' . var_export($clases[0], true) . '; require ' . var_export($clases[1], true) . ';'
                . '$pdo = new class extends PDO { public $abierta = false; public function __construct() {} public function inTransaction(): bool { return $this->abierta; } public function beginTransaction(): bool { return $this->abierta = true; } };'
                . 'function guarda($pdo, $nombre, $sigue) { $h = (new \\' . $c . '(' . var_export((string) realpath($enlace), true) . ', "zz", "private"))->deferred();'
                . ' $h->store($pdo, function () use ($h, $nombre, $sigue) { $p = new ReflectionProperty($h, "pending"); $p->setValue($h, ["created" => [' . var_export((string) realpath($enlace), true) . ' . "/{$nombre}"], "aside" => [], "replaced" => [], "directories" => []]); return $sigue(); }); }'
                . 'guarda($pdo, "fuera.txt", fn () => guarda($pdo, "dentro.txt", fn () => exit(0)));';
            $salida = [];
            if (file_put_contents($guion, "<?php\n{$codigo}\n") === false) {
                throw new \RuntimeException('No se pudo escribir el proceso hijo.');
            }
            //RETORNO-IGNORADO: lo que cuenta es el disco; la salida va en el detalle.
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($guion) . ' 2>&1', $salida);
            return [$disco() === $viejo, [$disco(), implode(' ', $salida)]];
        }, [['foreach (array_reverse(self::$storing) as $handler) {', 'foreach (array_slice(self::$storing, -1) as $handler) {']]);
        echoTerminal('');

        echoTerminal('[d] Lo que se deshace');
        foreach (['privado' => $sufijo, 'público' => ''] as $comoEsta => $extra) {
            $guarda("d1 dos sustituciones seguidas del mismo nombre, con el vigente {$comoEsta}: vuelve solo el vigente", function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $url, $privado, $extra): array {
                $prepara(["a.txt{$extra}" => 'viejo']);
                $sube('uno', 'nuevo-1', 'a.txt');
                $sube('dos', 'nuevo-2', 'a.txt');
                $h = $nuevo($c, $privado)->deferred();
                $h->store($base(), fn (): bool => $h->upload('uno', '', "{$url}/a.txt", $tipos) === $h->upload('dos', '', "{$url}/a.txt", $tipos) && false);
                return [$disco() === ["a.txt{$extra}" => 'viejo'], $disco()];
            }, [['$ownUpload = in_array($publicPath, $this->pending[\'created\'] ?? [], true);', '$ownUpload = false;']]);
        }
        $guarda('d4 con la carpeta del registro enlazada fuera del módulo, se retira igual lo que puso la operación', function (string $c) use ($prepara, $nuevo, $sube, $base, $tipos, $url, $privado, $sufijo, $enlace, $temporal, $vacia): array {
            $vistos = [];
            foreach ([false, true] as $guardada) {
                $prepara([]);
                $fuera = "{$temporal}/fuera";
                $vacia($fuera);
                if ((!is_dir($fuera) && !mkdir($fuera, 0700)) || !symlink($fuera, "{$enlace}/registro") || file_put_contents("{$fuera}/a.txt{$sufijo}", 'viejo') === false) {
                    throw new \RuntimeException('No se pudo enlazar la carpeta del registro.');
                }
                $sube('uno', 'nuevo', 'a.txt');
                $h = $nuevo($c, $privado)->deferred();
                $h->store($base(), fn (): bool => $h->upload('uno', 'registro', "{$url}/registro/a.txt", $tipos) !== '' && $guardada);
                $vistos[] = array_map(fn (string $nombre): string => (string) file_get_contents("{$fuera}/{$nombre}"), array_values(array_diff(scandir($fuera) ?: [], ['.', '..'])));
            }
            return [$vistos === [['viejo'], ['nuevo']], $vistos];
        }, [['            self::deleteOwn($aside);', '            $this->deletePrevious($aside);']]);
        $guarda('d2 las carpetas que nacieron, de dentro afuera', function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $privado): array {
            $prepara([]);
            $sube('uno', 'nuevo-1', 'a.txt');
            $sube('dos', 'nuevo-2', 'b.txt');
            $h = $nuevo($c, $privado)->deferred();
            $h->store($base(), fn (): bool => ($h->upload('uno', 'zz', null, $tipos) . $h->upload('dos', 'zz/dentro', null, $tipos)) === '');
            return [$disco() === [], $disco()];
        }, [['usort($directories, fn (string $a, string $b): int => strlen($b) <=> strlen($a));', '']]);
        $largo = str_repeat('n', 238);
        $guarda('d3 un nombre que casi agota lo que admite el disco también se aparta', function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $url, $privado, $sufijo, $largo): array {
            $prepara(["{$largo}.txt{$sufijo}" => 'viejo']);
            $sube('uno', 'nuevo', 'a.txt');
            $h = $nuevo($c, $privado)->deferred();
            $guardado = $h->store($base(), fn (): bool => $h->upload('uno', '', "{$url}/{$largo}.txt", $tipos, false, $largo) !== '');
            return [$guardado && $disco() === ["{$largo}.txt{$sufijo}" => 'nuevo'], array_values($disco())];
        }, [["privatePath('.' . bin2hex(random_bytes(16)))", "privatePath('.' . basename(\$original) . '.' . bin2hex(random_bytes(8)))"]]);
        echoTerminal('');

        echoTerminal('[h] La visibilidad de la carpeta cambia entretanto');
        $guarda('h1 el sustituido se retira aunque ya sea público', function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $url, $privado, $viejo, $enlace): array {
            $prepara($viejo);
            $sube('uno', 'nuevo', 'b.txt');
            $h = $nuevo($c, $privado)->deferred();
            $h->store($base(), function () use ($h, $url, $tipos, $enlace): bool {
                $subido = $h->upload('uno', '', "{$url}/a.txt", $tipos) !== '';
                ProtectedUploads::setFolderVisibility((string) realpath($enlace), true);
                return $subido;
            });
            return [$disco() === ['b.txt' => 'nuevo'], $disco()];
        }, [['array_map(fn (string $publicPath): array => self::existingFiles($publicPath), $pending[\'replaced\'])', 'array_map(fn (string $publicPath): array => [ProtectedUploads::privatePath($publicPath)], $pending[\'replaced\'])']]);
        $falla = function (string $c) use ($prepara, $nuevo, $sube, $base, $disco, $tipos, $url, $privado, $viejo, $enlace): array {
            $prepara($viejo);
            $sube('uno', 'nuevo', 'a.txt');
            $h = $nuevo($c, $privado)->deferred();
            $h->store($base(), function () use ($h, $url, $tipos, $enlace): bool {
                $h->upload('uno', '', "{$url}/a.txt", $tipos);
                ProtectedUploads::setFolderVisibility((string) realpath($enlace), true);
                return false;
            });
            return [$disco() === $viejo, $disco()];
        };
        $guarda('h2 si no se guarda, vuelve el vigente: lo apartado está oculto y no cambia de nombre', $falla, [["privatePath('.' . bin2hex(random_bytes(16)))", "privatePath('x' . bin2hex(random_bytes(16)))"]]);
        $guarda('h3 y el nuevo se quita con el nombre que tenga', $falla, [['foreach (self::existingFiles($created) as $file) {', 'foreach ([ProtectedUploads::privatePath($created)] as $file) {']]);
        echoTerminal('');

        echoTerminal('[n] Lo demás de la pieza');
        $guarda('n1 un campo anidado toma el nombre del archivo que llegó', function (string $c) use ($prepara, $nuevo, $sube, $disco, $tipos, $sufijo): array {
            $prepara([]);
            $sube('uno', 'nuevo', 'a.txt', true);
            $h = $nuevo($c, FormUploadHandler::MODE_PRIVATE_MULTIPLE);
            $recibido = $h->received('uno') && !$h->received('otro');
            $h->upload('uno', '', null, $tipos);
            return [$recibido && $disco() === ["a.txt{$sufijo}" => 'nuevo'], $disco()];
        }, [["self::nameFromInput((string) \$handler->getFileInformation()['name'])", "self::nameFromInput(\$_FILES[\$nameOnFiles]['name'])"]]);
        $prepara($viejo);
        $modulo = $bench->prefix;
        $fuera = FormUploadHandler::current($modulo, $privado);
        $h = FormUploadHandler::forModule($modulo, $privado)->deferred();
        $dentro = [];
        $h->store($base(), function () use (&$dentro, $modulo, $privado, $publico): bool {
            $dentro = [FormUploadHandler::current($modulo, $privado), FormUploadHandler::current($modulo, $publico), FormUploadHandler::current('zz-otro', $privado)];
            return true;
        });
        $bench->check($fuera !== $h && $dentro[0] === $h && $dentro[1] !== $h && $dentro[2] !== $h && FormUploadHandler::current($modulo, $privado) !== $h, 'n2 current() da el que está guardando solo dentro de store(), y solo para su módulo y su modo');
        try {
            $h->store($base(), fn (): bool => throw new \RuntimeException('zz'));
        } catch (\RuntimeException) {
        }
        $bench->check(FormUploadHandler::current($modulo, $privado) !== $h, 'n3 y tras una excepción, tampoco');
        echoTerminal('');
    } catch (\Throwable $e) {
        $bench->check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        echoTerminal('[z] Limpieza');
        $_FILES = $archivosAntes;
        $vacia($enlace);
        if (is_link($enlace)) {
            //RETORNO-IGNORADO: lo comprueba z1.
            unlink($enlace);
        } elseif (is_dir($enlace)) {
            //RETORNO-IGNORADO: lo comprueba z1.
            rmdir($enlace);
        }
        $vacia($temporal);
        //RETORNO-IGNORADO: lo comprueba z1.
        @rmdir($temporal);
        clearstatcache();
        $bench->check(!file_exists($enlace) && !is_link($enlace) && !file_exists($temporal), 'z1 no queda la carpeta de la prueba ni el temporal');
    }

    return $bench->balance();

})->setDescription('Las subidas aplazadas de FormUploadHandler, guarda a guarda: el orden con la base, una transacción ajena, la carpeta enlazada, el cambio de visibilidad entretanto, lo que se deshace y el proceso que muere; cada una, con un doble sin la guarda que tiene que caer.')->setEffects([CliActions::EFFECT_FILES])->register();
