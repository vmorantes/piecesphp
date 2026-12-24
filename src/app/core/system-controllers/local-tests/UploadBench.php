<?php

/**
 * UploadBench.php
 */

use EventsLog\Mappers\LogsMapper;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Core\SessionToken;
use PiecesPHP\Core\Statics\ProtectedUploads;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\UserSystem\Authentication\UserSessions;
use PiecesPHP\UserSystem\ORM\UserSessionsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use Terminal\TestRun;

/**
 * UploadBench - El banco de las suites que guardan una fila con sus archivos: un usuario y un servidor propios, muestras
 * reconocibles por su huella, y los casos comunes (qué queda en disco, qué dice la fila y qué se sirve).
 *
 * Vive aquí y no en src/app/classes porque solo lo usan las suites: se incluye con ellas, al arrancar la terminal.
 * Todo lo que crea lleva el prefijo de la suite, y close() retira solo eso.
 *
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class UploadBench
{
    /**
     * Más de lo que cabe en una columna `text`: la base rechaza la escritura cuando los archivos ya se subieron.
     */
    const TOO_LONG = 70000;

    /**
     * @var int
     */
    public int $passed = 0;
    /**
     * @var int
     */
    public int $failed = 0;
    /**
     * @var string
     */
    public string $prefix;
    /**
     * @var \PDO
     */
    public \PDO $database;
    /**
     * @var int
     */
    public int $userID = 0;
    /**
     * Lo que sube el módulo es público: lo sirve el servidor web directamente.
     *
     * @var bool
     */
    public bool $publicServing = false;
    /**
     * El servidor propio guarda las subidas en `statics/uploads/<prefijo>/`: para un módulo con una sola carpeta fija, que
     * no puede compartir con la real.
     *
     * @var bool
     */
    public bool $ownUploads = false;
    /**
     * Clases que el servidor propio carga con cambios, desde el temporal: [clase => [[busca, pone], …]]. En lo que se pone,
     * `@MARCA(nombre)` es cierto mientras la prueba tenga puesta esa marca con mark(). Exige $ownUploads.
     *
     * @var array<class-string,list<array{0:string,1:string}>>
     */
    public array $overrides = [];
    /**
     * Las opciones prestadas con borrowSetting(): nombre => valor en crudo, o null si no tenía fila.
     *
     * @var array<string,string|null>
     */
    private array $settings = [];
    /**
     * @var string
     */
    private string $family;
    /**
     * @var string
     */
    private string $temporary;
    /**
     * @var string
     */
    private string $token = '';
    /**
     * @var int
     */
    private int $port = 0;
    /**
     * @var resource|null
     */
    private $process = null;
    /**
     * @var array<string,string>
     */
    private array $samples = [];
    /**
     * @var array<string,string>
     */
    private array $hashes = [];
    /**
     * @var array<string,list<array{0:string,1:string}>> Tabla => [columna del nombre, columna de la carpeta o '']
     */
    private array $tables = [];
    /**
     * @var string[]
     */
    private array $directories = [];
    /**
     * @var string[]
     */
    private array $roots = [];
    /**
     * @var int
     */
    private int $lastLog = 0;

    /**
     * @param string $family Empieza por zz-agente- y acaba en guion
     */
    public function __construct(string $family)
    {
        $this->family = $family;
        $this->prefix = $family . bin2hex(random_bytes(3));
        $this->temporary = sys_get_temp_dir() . '/' . $this->prefix;
    }

    /**
     * @param bool $condition
     * @param string $name
     * @param string $detail
     * @return bool
     */
    public function check(bool $condition, string $name, string $detail = ''): bool
    {
        if ($condition) {
            $this->passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $this->failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}" . ($detail !== '' ? " — {$detail}" : ''));
        }
        return $condition;
    }

    /**
     * @return array{success:bool,message:string}
     */
    public function balance(): array
    {
        $total = $this->passed + $this->failed;
        echoTerminal(' ');
        echoTerminal($this->failed === 0
            ? "\e[32m BALANCE FINAL: {$this->passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$this->passed}/{$total} PASADAS, {$this->failed} FALLIDAS \e[39m");
        return ['success' => $this->failed === 0 && $total > 0, 'message' => "{$this->passed}/{$total}"];
    }

    /**
     * El usuario de la prueba, las muestras y el servidor propio.
     *
     * @param int $userType
     * @return void
     * @throws \RuntimeException
     */
    public function open(int $userType = UsersModel::TYPE_USER_ROOT): void
    {
        $database = (new BaseModel())->getDatabase();
        if ($database === null) {
            throw new \RuntimeException('No hay conexión a la base.');
        }
        $this->database = $database;
        $this->lastLog = (int) $this->value('SELECT COALESCE(MAX(id), 0) FROM `' . LogsMapper::TABLE . '`');
        if (!InheritedDirectory::create("{$this->temporary}/sesiones")) {
            throw new \RuntimeException('No se pudo crear el temporal.');
        }
        foreach (['uno' => 10, 'dos' => 90, 'tres' => 170, 'cuatro' => 240] as $name => $tone) {
            $canvas = imagecreatetruecolor(16, 16);
            $color = $canvas !== false ? imagecolorallocate($canvas, $tone, $tone, $tone) : false;
            $file = "{$this->temporary}/{$name}";
            if ($canvas === false || $color === false || !imagefill($canvas, 0, 0, $color) || !imagejpeg($canvas, $file)) {
                throw new \RuntimeException("No se pudo dibujar {$name}.");
            }
            $this->samples[$name] = $file;
        }
        $this->samples['mala'] = "{$this->temporary}/mala";
        if (file_put_contents($this->samples['mala'], '<html><body>zz</body></html>') === false) {
            throw new \RuntimeException('No se pudo escribir la mala.');
        }
        $this->hashes = array_map(fn (string $file): string => (string) md5_file($file), $this->samples);
        $this->check(count(array_unique($this->hashes)) === count($this->samples), 'c1 CANARIO: cada muestra tiene su propia huella');

        $user = new UsersModel();
        $user->username = "{$this->prefix}-usuario";
        $user->email = "{$this->prefix}-usuario@example.com";
        //Nadie entra con contraseña: el token lo fabrica la prueba.
        $user->password = password_hash(bin2hex(random_bytes(16)), \PASSWORD_DEFAULT);
        $user->firstname = 'Zz';
        $user->secondname = '';
        $user->firstLastname = 'Subidas';
        $user->secondLastname = '';
        $user->type = $userType;
        $user->status = UsersModel::STATUS_USER_ACTIVE;
        $user->failedAttempts = 0;
        $user->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $user->createdAt = new \DateTime();
        $user->modifiedAt = $user->createdAt;
        $user->save();
        $this->userID = (int) $user->id;
        $this->startServer();
        set_config('current_user', (object) ['id' => $this->userID]);
        set_config('pcsphp_current_user_stored', null);
        //RETORNO-IGNORADO: fija el usuario de la prueba, el que da permiso a routeName().
        getLoggedFrameworkUser(true);
        $this->token = UserSessions::issueToken($this->userID);
    }

    /**
     * @return void
     * @throws \RuntimeException
     */
    private function startServer(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new \RuntimeException('Sin puerto libre.');
        }
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        //RETORNO-IGNORADO: la sonda solo servía para que el sistema diera un puerto.
        fclose($probe);
        $root = rtrim(str_replace('\\', '/', basepath('')), '/');
        //Con un nombre con punto, el servidor de PHP da la URL como SCRIPT_NAME y la aplicación deduce mal su base: se le corrige.
        if (file_put_contents("{$this->temporary}/router.php", "<?php\n\$_SERVER['SCRIPT_NAME'] = \$_SERVER['PHP_SELF'] = '/index.php';\n" . ($this->ownUploads ? $this->withOwnUploads($root) : 'require ' . var_export("{$root}/index.php", true) . ';') . "\n") === false) {
            throw new \RuntimeException('No se pudo escribir el enrutador.');
        }
        //Con ARRAY, sin shell intermedio: proc_terminate() mata al servidor. Las subidas quedan de este usuario.
        $process = proc_open([PHP_BINARY, '-d', "session.save_path={$this->temporary}/sesiones", '-S', "127.0.0.1:{$this->port}", '-t', $root, "{$this->temporary}/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->process = $process !== false ? $process : null;
        $alive = false;
        for ($wait = 0; $wait < 100 && !$alive; $wait++) {
            $connection = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            $alive = $connection !== false;
            if ($connection === false) {
                usleep(50000);
            } else {
                //RETORNO-IGNORADO: solo se preguntaba si el puerto responde.
                fclose($connection);
            }
        }
        if (!$this->check($alive, 'c2 CANARIO: el servidor propio escucha')) {
            throw new \RuntimeException('Sin servidor propio no hay subida real.');
        }
    }

    /**
     * El arranque de la aplicación con las subidas en la carpeta de la prueba.
     *
     * @param string $root
     * @return string
     * @throws \RuntimeException
     */
    private function withOwnUploads(string $root): string
    {
        $index = str_replace('__DIR__', var_export($root, true), (string) file_get_contents("{$root}/index.php"), $directories);
        $index = str_replace("'statics/uploads'", var_export("statics/uploads/{$this->prefix}", true), $index, $uploads);
        if ($this->overrides !== []) {
            $boot = "require " . var_export($root, true) . " . '/app/core/bootstrap.php';";
            $loads = implode('', array_map(fn (string $class): string => ' require_once ' . var_export($this->overridden($class, $this->overrides[$class]), true) . ';', array_keys($this->overrides)));
            $index = str_replace($boot, $boot . $loads, $index, $boots);
            if ($boots !== 1) {
                throw new \RuntimeException('El arranque no es el esperado: los dobles no se cargarían.');
            }
        }
        $directory = append_to_path_system((string) get_config('upload_dir'), $this->prefix);
        if ($uploads !== 2 || !InheritedDirectory::create($directory) || file_put_contents("{$this->temporary}/index.php", $index) === false) {
            throw new \RuntimeException('No se pudieron apartar las subidas de la prueba.');
        }
        $this->track($directory);
        return 'require ' . var_export("{$this->temporary}/index.php", true) . ';';
    }

    /**
     * Una copia de la clase, en el temporal, con esos cambios. Lanza si alguno no casa: un doble igual al original no probaría nada.
     *
     * @param class-string $class
     * @param array<array{0:string,1:string}> $changes
     * @param string|null $rename Otro nombre de clase, para tenerla junto a la original en el mismo proceso
     * @return string La ruta de la copia
     * @throws \RuntimeException
     */
    public function overridden(string $class, array $changes, ?string $rename = null): string
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass($class))->getFileName());
        foreach ($changes as [$search, $replace]) {
            $replace = (string) preg_replace_callback('/@MARCA\(([a-z-]+)\)/', fn (array $m): string => 'is_file(' . var_export($this->markFile($m[1]), true) . ')', $replace);
            $source = str_replace($search, $replace, $source, $times);
            if ($times < 1) {
                throw new \RuntimeException("El doble de {$class} no encuentra: {$search}");
            }
        }
        $short = basename(str_replace('\\', '/', $class));
        if ($rename !== null) {
            $source = (string) preg_replace('/^((?:final )?class )' . $short . '\b/m', '${1}' . $rename, $source, 1);
        }
        $file = "{$this->temporary}/" . ($rename ?? $short) . '.php';
        if (!InheritedDirectory::create($this->temporary) || file_put_contents($file, $source) === false) {
            throw new \RuntimeException("No se pudo escribir el doble de {$class}.");
        }
        return $file;
    }

    /**
     * @param string $name
     * @return string
     */
    private function markFile(string $name): string
    {
        return "{$this->temporary}/marca-{$name}";
    }

    /**
     * @param string ...$names Las marcas puestas desde ahora; sin ninguna, el código tal como es
     * @return void
     */
    public function mark(string ...$names): void
    {
        foreach (glob($this->markFile('*')) ?: [] as $file) {
            //RETORNO-IGNORADO: el temporal es de la prueba.
            unlink($file);
        }
        foreach ($names as $name) {
            if (file_put_contents($this->markFile($name), '1') === false) {
                throw new \RuntimeException("No se pudo poner la marca {$name}.");
            }
        }
    }

    /**
     * Una opción de la instalación que la prueba va a cambiar: close() la repone. Su valor queda también en un archivo, y si
     * matan la prueba lo repone la corrida siguiente, que lo dice.
     *
     * @param string $name
     * @return void
     * @throws \RuntimeException
     */
    public function borrowSetting(string $name): void
    {
        $file = $this->settingFile($name);
        $current = 'SELECT value FROM `' . $this->settingsTable() . '` WHERE name = ' . $this->database->quote($name);
        if (is_file($file)) {
            $left = json_decode((string) file_get_contents($file), true);
            if (!is_array($left) || !array_key_exists('value', $left)) {
                throw new \RuntimeException("PARA: {$file} guarda la opción que dejó cambiada una corrida cortada, y no se lee.");
            }
            //Solo si lo que hay es de una prueba, de esta suite o de otra: si alguien la cambió después, manda lo suyo.
            $now = $this->value($current);
            $isOurs = is_string($now) && str_contains($now, 'zz-agente-');
            if ($isOurs) {
                $this->writeSetting($name, is_string($left['value']) ? $left['value'] : null);
            }
            echoTerminal("   \e[33m[AVISO]\e[39m una corrida anterior se cortó con la opción prestada: " . ($isOurs ? 'repuesta.' : 'la que hay no es de la prueba, y se queda.'));
        }
        $value = $this->value($current);
        $this->settings[$name] = is_string($value) ? $value : null;
        if (file_put_contents($file, json_encode(['value' => $this->settings[$name]])) === false) {
            throw new \RuntimeException('No se pudo guardar el valor de la opción: la prueba no la toca.');
        }
    }

    /**
     * @param string $name
     * @return string
     */
    private function settingFile(string $name): string
    {
        //Con la ruta de la instalación: en la misma máquina, otro clon tiene su propia opción.
        return sys_get_temp_dir() . '/' . $this->family . 'opcion-' . sha1(basepath() . '|' . $name) . '.json';
    }

    /**
     * @return string
     */
    private function settingsTable(): string
    {
        return (new SettingsModel())->getModel()->getTable();
    }

    /**
     * @param string $name
     * @param string|null $value En crudo; null, sin fila
     * @return void
     */
    private function writeSetting(string $name, ?string $value): void
    {
        $table = $this->settingsTable();
        if ($value === null) {
            $this->database->prepare("DELETE FROM `{$table}` WHERE name = ?")->execute([$name]);
            return;
        }
        $this->database->prepare("INSERT INTO `{$table}` (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([$name, $value]);
    }

    /**
     * Una carpeta de la prueba, que cuelga directamente de una raíz de subidas: close() la retira.
     *
     * @param string $directory
     * @return void
     */
    public function track(string $directory): void
    {
        $this->directories[] = $directory;
        $this->roots[] = dirname($directory);
    }

    /**
     * Una tabla en la que la prueba crea filas: close() retira las del prefijo y la carpeta de cada una.
     *
     * @param string $table
     * @param string $nameColumn
     * @param string $root La carpeta de subidas del módulo, o '' si no tiene
     * @return void
     */
    public function owns(string $table, string $nameColumn, string $root = ''): void
    {
        $this->tables[$table] = [[$nameColumn, $root]];
        if ($root !== '') {
            $this->roots[] = $root;
        }
    }

    /**
     * @param string $sql Lectura
     * @return mixed
     */
    public function value(string $sql): mixed
    {
        $statement = $this->database->query($sql);
        return $statement !== false ? $statement->fetchColumn() : false;
    }

    /**
     * @param string $table
     * @param int $id
     * @return array<string,mixed>
     */
    public function row(string $table, int $id): array
    {
        $statement = $this->database->query("SELECT * FROM `{$table}` WHERE id = {$id}");
        $row = $statement !== false ? $statement->fetch(\PDO::FETCH_ASSOC) : false;
        return is_array($row) ? $row : [];
    }

    /**
     * @param string $sample uno, dos, tres, cuatro (JPEG) o mala (HTML)
     * @param string $name El nombre con el que se sube
     * @return \CURLFile
     */
    public function file(string $sample, string $name): \CURLFile
    {
        return new \CURLFile($this->samples[$sample], 'application/octet-stream', $name);
    }

    /**
     * @param string $sample
     * @return string La ruta en disco de la muestra
     */
    public function sample(string $sample): string
    {
        return $this->samples[$sample];
    }

    /**
     * @param string $hash
     * @return string Qué muestra es, o «?»
     */
    public function which(string $hash): string
    {
        return (string) (array_search($hash, $this->hashes, true) ?: '?');
    }

    /**
     * @param string $url
     * @param array<string,mixed>|null $fields
     * @param string|null $base Otra instalación servida (Apache); null, el servidor propio
     * @param bool $session
     * @return \CurlHandle
     */
    private function prepare(string $url, ?array $fields, ?string $base = null, bool $session = true): \CurlHandle
    {
        $cliPrefix = rtrim((string) parse_url(baseurl(), \PHP_URL_PATH), '/');
        $path = (string) parse_url($url, \PHP_URL_PATH);
        $path = '/' . ltrim($cliPrefix !== '' && str_starts_with($path, $cliPrefix) ? substr($path, strlen($cliPrefix)) : $path, '/');
        $headers = $session ? [SessionToken::headerName() . ": {$this->token}"] : [];
        if ($fields !== null) {
            $headers[] = 'X-Requested-With: XMLHttpRequest';
        }
        $handle = TestRun::curlInit();
        TestRun::curlSetoptArray($handle, [
            CURLOPT_URL => ($base ?? "http://127.0.0.1:{$this->port}") . $path,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER => $headers,
        ] + ($fields !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields] : []));
        return $handle;
    }

    /**
     * @param \CurlHandle $handle
     * @param string $body
     * @return array{status:int,body:string,success:mixed,message:string}
     */
    private function read(\CurlHandle $handle, string $body): array
    {
        $json = json_decode($body, true);
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'success' => is_array($json) ? ($json['success'] ?? null) : null, 'message' => is_array($json) ? (string) ($json['message'] ?? '') : ''];
    }

    /**
     * @param string $url
     * @param array<string,mixed>|null $fields Con ellos es un POST multipart
     * @param string|null $base
     * @param bool $session
     * @return array{status:int,body:string,success:mixed,message:string}
     */
    public function request(string $url, ?array $fields = null, ?string $base = null, bool $session = true): array
    {
        $handle = $this->prepare($url, $fields, $base, $session);
        $body = curl_exec($handle);
        return $this->read($handle, is_string($body) ? $body : '');
    }

    /**
     * La instalación servida por Apache, como la pantalla de respaldos: '' si no se sabe.
     *
     * @return string
     */
    public static function servedBase(): string
    {
        $base = (string) (getenv('PCSPHP_WALK_BASE') ?: '');
        if ($base === '') {
            $file = dirname(rtrim(str_replace('\\', '/', basepath('')), '/')) . '/files/dev/permissions-matrix.json';
            $matrix = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $base = is_array($matrix) && is_array($matrix['medido'] ?? null) ? (string) ($matrix['medido']['base'] ?? '') : '';
        }
        return rtrim($base, '/');
    }

    /**
     * Lanza la petición mientras la prueba retiene filas, y las suelta con la petición aún esperando.
     *
     * @param string $url
     * @param array<string,mixed> $fields
     * @param \Closure $hold Corre dentro de la transacción de la prueba, antes de pedir
     * @param \Closure|null $during Corre con la petición detenida
     * @return array{0:bool,1:array{status:int,body:string,success:mixed,message:string}} Si esperaba, y la respuesta
     */
    public function requestWhile(string $url, array $fields, \Closure $hold, ?\Closure $during = null): array
    {
        $handle = $this->prepare($url, $fields);
        $multi = curl_multi_init();
        $running = 0;
        $this->database->beginTransaction();
        try {
            $hold();
            //RETORNO-IGNORADO: si no entrara, no esperaría.
            curl_multi_add_handle($multi, $handle);
            $limit = microtime(true) + 3;
            do {
                //RETORNO-IGNORADO: el fallo se ve en la respuesta.
                curl_multi_exec($multi, $running);
                usleep(20000);
            } while ($running > 0 && microtime(true) < $limit);
            $waiting = $running > 0;
            if ($during !== null) {
                $during();
            }
        } finally {
            $this->database->commit();
        }
        while ($running > 0) {
            //RETORNO-IGNORADO: el fallo se ve en la respuesta.
            curl_multi_exec($multi, $running);
            usleep(20000);
        }
        $response = $this->read($handle, (string) curl_multi_getcontent($handle));
        curl_multi_remove_handle($multi, $handle);
        return [$waiting, $response];
    }

    /**
     * Lo que hay en una carpeta y sus subcarpetas, también lo oculto: nombre público => qué muestra es.
     *
     * @param string $directory
     * @return array<string,string>
     */
    public function onDisk(string $directory): array
    {
        $files = [];
        clearstatcache();
        if (is_dir($directory)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getFilename() !== '.htaccess') {
                    $name = substr($file->getPathname(), strlen($directory) + 1);
                    $suffix = ProtectedUploads::suffix();
                    $files[str_ends_with($name, $suffix) ? substr($name, 0, -strlen($suffix)) : $name] = $this->which((string) md5_file($file->getPathname()));
                }
            }
        }
        ksort($files);
        return $files;
    }

    /**
     * Qué muestra se sirve en una ruta guardada: su nombre, «HTTP n» o '' sin ruta.
     *
     * @param string $route
     * @return string
     */
    public function served(string $route): string
    {
        if ($route === '') {
            return '';
        }
        //Lo público se pide al servidor web y sin sesión: PHP lo delega en él y dejaría un enlace por archivo.
        $response = $this->publicServing ? $this->request($route, null, self::servedBase(), false) : $this->request($route);
        return $response['status'] === 200 ? $this->which(md5($response['body'])) : "HTTP {$response['status']}";
    }

    /**
     * Los casos comunes de una entidad con dos campos de imagen. `fields($nombre, $extra)` da el cuerpo completo del
     * formulario; `tooLong` es el campo cuya longitud rechaza la base; `extra` son los obligatorios que no se prueban.
     *
     * @param array{table:string,nameColumn:string,root:string,first:string,second:string,add:string,edit:string,fields:\Closure,tooLong:string,required:bool,requiredExtra:array<string,\Closure>,inactive:int,notFound:int} $m
     * @return void
     */
    public function twoFieldCases(array $m): void
    {
        $this->owns($m['table'], $m['nameColumn'], $m['root']);
        $tooLong = [$m['tooLong'] => str_repeat('z', self::TOO_LONG)];
        $both = fn (string $a, string $aName, string $b, string $bName): array => [$m['first'] => $this->file($a, $aName), $m['second'] => $this->file($b, $bName)];
        $extra = fn (): array => array_map(fn (\Closure $file): \CURLFile => $file(), $m['requiredExtra']);
        $extraDisk = array_map(fn (\Closure $file): string => $this->which((string) md5_file($file()->getFilename())), array_combine(array_map(fn (\Closure $file): string => $file()->getPostFilename(), $m['requiredExtra']), $m['requiredExtra']) ?: []);
        $disk = function (array $files) use ($extraDisk): array {
            $files += $extraDisk;
            ksort($files);
            return $files;
        };
        $idOf = fn (string $name): int => (int) $this->value("SELECT id FROM `{$m['table']}` WHERE `{$m['nameColumn']}` = " . $this->database->quote("{$this->prefix}-{$name}"));
        $photo = function (int $id) use ($m): array {
            $row = $this->row($m['table'], $id);
            $folder = (string) ($row['folder'] ?? '');
            return ['row' => $row, 'disk' => $folder !== '' ? $this->onDisk("{$m['root']}/{$folder}") : [], 'served' => [$this->served((string) ($row[$m['first']] ?? '')), $this->served((string) ($row[$m['second']] ?? ''))]];
        };
        $says = fn (array $photo): string => (string) json_encode(['disco' => $photo['disk'], 'fila' => [basename((string) ($photo['row'][$m['first']] ?? '')), basename((string) ($photo['row'][$m['second']] ?? ''))], 'servido' => $photo['served']], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
        $tell = fn (array $r): string => "HTTP {$r['status']} " . mb_substr($r['message'] !== '' ? $r['message'] : strip_tags($r['body']), 0, 200);
        $create = function (string $name) use ($m, $both, $extra, $idOf, $photo): array {
            $r = $this->request($m['add'], $m['fields']($name, $both('uno', 'uno.jpg', 'dos', 'dos.jpg') + $extra()));
            $id = $idOf($name);
            if ($r['success'] !== true || $id < 1) {
                throw new \RuntimeException("El alta de {$name} falló: HTTP {$r['status']} " . mb_substr(strip_tags($r['body']), 0, 300));
            }
            return [$id, $photo($id)];
        };
        $intact = function (string $case, int $id, array $before, array $r) use ($photo, $says, $tell): void {
            $after = $photo($id);
            echoTerminal("   [MEDIDA] {$says($after)}");
            $this->check($r['success'] === false, "{$case}: se rechaza", $tell($r));
            $this->check($after['disk'] === $before['disk'], "{$case}: en disco, lo de antes y nada más", $says($after));
            $this->check($after['row'] === $before['row'], "{$case}: la fila no cambia", $says($after));
            $this->check($after['served'] === ['uno', 'dos'], "{$case}: se sirve lo que dice la fila", $says($after));
        };
        $ends = function (string $case, int $id, array $r, array $files, array $served) use ($photo, $says, $tell, $disk): void {
            $after = $photo($id);
            echoTerminal("   [MEDIDA] {$says($after)}");
            $this->check($r['success'] === true, "{$case}: se guarda", $tell($r));
            $this->check($after['disk'] === $disk($files), "{$case}: en disco, lo esperado y nada más", $says($after));
            $this->check($after['served'] === $served, "{$case}: se sirve lo que dice la fila", $says($after));
        };

        echoTerminal('[a] El alta: con su fila, o ni archivo ni carpeta');
        [$id, $initial] = $create('alta');
        $this->check($initial['disk'] === $disk(['uno.jpg' => 'uno', 'dos.jpg' => 'dos']) && $initial['served'] === ['uno', 'dos'], 'a1 CANARIO: las dos buenas quedan en disco, en la fila y se sirven', $says($initial));
        $wrong = [
            'a2 la segunda mala' => $both('uno', 'uno.jpg', 'mala', 'dos.jpg') + $extra(),
            'a3 la primera mala' => $both('mala', 'uno.jpg', 'dos', 'dos.jpg') + $extra(),
            'a5 las dos buenas y la base falla al guardar' => $tooLong + $both('uno', 'uno.jpg', 'dos', 'dos.jpg') + $extra(),
        ];
        if ($m['required']) {
            $wrong['a4 sin la primera, que es obligatoria'] = [$m['second'] => $this->file('dos', 'dos.jpg')] + $extra();
        }
        foreach ($wrong as $case => $fields) {
            $folders = glob("{$m['root']}/*", \GLOB_ONLYDIR) ?: [];
            $r = $this->request($m['add'], $m['fields']('alta-mala', $fields));
            $new = array_values(array_diff(glob("{$m['root']}/*", \GLOB_ONLYDIR) ?: [], $folders));
            $this->directories = array_merge($this->directories, $new);
            $left = array_merge(...array_map(fn (string $folder): array => array_keys($this->onDisk($folder)), $new));
            echoTerminal('   [MEDIDA] carpetas nuevas ' . count($new) . ', archivos ' . json_encode($left) . ', filas ' . ($idOf('alta-mala') > 0 ? 1 : 0));
            $this->check($r['success'] === false && $idOf('alta-mala') === 0, "{$case}: se rechaza y no hay fila", $tell($r));
            $this->check($new === [], "{$case}: ni archivo ni carpeta", (string) json_encode($left));
        }
        $r = $this->request($m['add'], $m['fields']('alta-iguales', $both('uno', 'igual.jpg', 'dos', 'igual.jpg') + $extra()));
        $ends('a6 las dos con el mismo nombre', $idOf('alta-iguales'), $r, ['igual.jpg' => 'uno', 'igual_2.jpg' => 'dos'], ['uno', 'dos']);
        echoTerminal('');

        echoTerminal('[b] La edición que no se guarda deja todo como estaba');
        [$id, $before] = $create('edita');
        $edit = fn (array $fields): array => $this->request($m['edit'], $m['fields']('edita', $fields + ['id' => $id]));
        $folder = "{$m['root']}/{$before['row']['folder']}";
        //La fecha de la carpeta cambia con solo mover y quitar un archivo: así se ve que ni se llegó a mover.
        $dated = (int) mktime(0, 0, 0, 1, 1, 2020);
        $this->check(touch($folder, $dated), 'b0 CANARIO: la carpeta queda con una fecha conocida');
        $date = function () use ($folder): int {
            clearstatcache(true, $folder);
            return (int) filemtime($folder);
        };
        $intact('b1 la segunda mala', $id, $before, $edit($both('tres', 'nueva.jpg', 'mala', 'otra.jpg')));
        $this->check($date() === $dated, 'b1 la segunda mala: no se llegó a mover nada', date('Y-m-d H:i:s', $date()));
        $intact('b2 la primera mala', $id, $before, $edit($both('mala', 'nueva.jpg', 'cuatro', 'otra.jpg')));
        $intact('b3 las dos buenas y la base falla al guardar', $id, $before, $edit($tooLong + $both('tres', 'nueva.jpg', 'cuatro', 'otra.jpg')));
        $this->check($date() !== $dated, 'b3 CANARIO: aquí sí se movió, y la fecha lo dice');
        $intact('b4 los nombres vigentes y la base falla', $id, $before, $edit($tooLong + $both('tres', 'uno.jpg', 'cuatro', 'dos.jpg')));
        $intact('b5 el nombre vigente y la segunda mala', $id, $before, $edit($both('tres', 'uno.jpg', 'mala', 'dos.jpg')));
        //Una carpeta con el nombre en disco de la segunda: su movimiento falla con el de la primera ya hecho.
        $isPrivate = is_file("{$folder}/uno.jpg" . ProtectedUploads::suffix());
        $obstacle = "{$folder}/estorbo.jpg" . ($isPrivate ? ProtectedUploads::suffix() : '');
        if (!InheritedDirectory::create($obstacle)) {
            throw new \RuntimeException('No se pudo crear el estorbo.');
        }
        $r = $edit($both('tres', 'uno.jpg', 'cuatro', 'estorbo.jpg'));
        $this->check(@rmdir($obstacle), 'b6 CANARIO: el estorbo seguía ahí, así que la segunda no se pudo mover');
        $intact('b6 mover la segunda falla', $id, $before, $r);
        echoTerminal('');

        echoTerminal('[c] La edición que se guarda retira lo sustituido, y solo eso');
        [$id, $before] = $create('guarda');
        $edit = fn (array $fields): array => $this->request($m['edit'], $m['fields']('guarda', $fields + ['id' => $id]));
        $ends('c1 las dos buenas', $id, $edit($both('tres', 'nueva.jpg', 'cuatro', 'otra.jpg')), ['nueva.jpg' => 'tres', 'otra.jpg' => 'cuatro'], ['tres', 'cuatro']);
        $route = $this->row($m['table'], $id)[$m['first']] ?? null;
        $ends('c2 el nombre vigente', $id, $edit([$m['first'] => $this->file('uno', 'nueva.jpg')]), ['nueva.jpg' => 'uno', 'otra.jpg' => 'cuatro'], ['uno', 'cuatro']);
        $this->check(($this->row($m['table'], $id)[$m['first']] ?? null) === $route, 'c2 el nombre vigente: la dirección es la misma');
        $ends('c3 sin archivos', $id, $edit([]), ['nueva.jpg' => 'uno', 'otra.jpg' => 'cuatro'], ['uno', 'cuatro']);
        $ends('c4 la primera con el nombre de la segunda', $id, $edit([$m['first'] => $this->file('dos', 'otra.jpg')]), ['otra.jpg' => 'cuatro', 'otra_2.jpg' => 'dos'], ['dos', 'cuatro']);
        echoTerminal('');

        echoTerminal('[e] Otra persona cambia la fila entretanto');
        [$id, $before] = $create('entretanto');
        [$waiting, $r] = $this->requestWhile($m['edit'], $m['fields']('entretanto', $both('tres', 'uno.jpg', 'cuatro', 'nueva.jpg') + ['id' => $id]), function () use ($m, $id): void {
            $this->database->exec("UPDATE `{$m['table']}` SET status = {$m['inactive']} WHERE id = {$id}");
        });
        $after = $photo($id);
        echoTerminal("   [MEDIDA] {$says($after)}");
        $this->check($waiting, 'e1 CANARIO: la edición esperaba a la fila cuando se eliminó');
        $this->check($r['status'] === $m['notFound'] && $r['success'] === false, "e1 eliminada entretanto: responde {$m['notFound']}", $tell($r));
        $this->check($after['disk'] === $before['disk'], 'e1 eliminada entretanto: sus archivos, como estaban', $says($after));
        $this->check((int) ($after['row']['status'] ?? -1) === $m['inactive'] && $after['row'][$m['first']] === $before['row'][$m['first']], 'e1 eliminada entretanto: y la fila, eliminada y sin tocar');

        [$id, $before] = $create('entretanto-otra');
        [$waiting, $r] = $this->requestWhile($m['edit'], $m['fields']('entretanto-otra', [$m['first'] => $this->file('cuatro', 'mia.jpg'), 'id' => $id]), function () use ($m, $id, $before, $isPrivate): void {
            $folder = "{$m['root']}/{$before['row']['folder']}";
            $suffix = $isPrivate ? ProtectedUploads::suffix() : '';
            if (!copy($this->sample('tres'), "{$folder}/suya.jpg{$suffix}") || !unlink("{$folder}/uno.jpg{$suffix}")) {
                throw new \RuntimeException('No se pudo cambiar el archivo entretanto.');
            }
            $this->database->prepare("UPDATE `{$m['table']}` SET `{$m['first']}` = ? WHERE id = ?")->execute([str_replace('uno.jpg', 'suya.jpg', (string) $before['row'][$m['first']]), $id]);
        });
        $this->check($waiting, 'e2 CANARIO: la edición esperaba a la fila cuando cambió su imagen');
        $ends('e2 otra persona cambió la imagen entretanto', $id, $r, ['mia.jpg' => 'cuatro', 'dos.jpg' => 'dos'], ['cuatro', 'dos']);
        echoTerminal('');
    }

    /**
     * Lo que se ve de una edición en marcha, entre mover y confirmar: la prueba retiene la fila de su usuario, a la que
     * apunta `modifiedBy`, y el guardado espera con los archivos ya movidos.
     *
     * @param string $url
     * @param array<string,mixed> $fields
     * @param \Closure $look
     * @return array{0:bool,1:array{status:int,body:string,success:mixed,message:string}}
     */
    public function requestBeforeCommit(string $url, array $fields, \Closure $look): array
    {
        return $this->requestWhile($url, $fields, function (): void {
            //RETORNO-IGNORADO: lo que importa es el bloqueo.
            $this->value('SELECT id FROM `' . UsersModel::TABLE . "` WHERE id = {$this->userID} FOR UPDATE");
        }, $look);
    }

    /**
     * Retira lo de la prueba y comprueba que no queda nada.
     *
     * @return void
     */
    public function close(): void
    {
        echoTerminal('[z] Limpieza');
        if (is_resource($this->process)) {
            //RETORNO-IGNORADO: si no muere, z2 lo delata con el temporal ocupado.
            proc_terminate($this->process);
            //RETORNO-IGNORADO: tras proc_terminate() el código de salida es el de la señal.
            proc_close($this->process);
        }
        set_config('current_user', false);
        set_config('pcsphp_current_user_stored', null);
        if (!isset($this->database)) {
            return;
        }
        foreach ($this->settings as $setting => $value) {
            $this->writeSetting($setting, $value);
            $now = $this->value('SELECT value FROM `' . $this->settingsTable() . '` WHERE name = ' . $this->database->quote($setting));
            if ($this->check($now === ($value ?? false), 'z0 la opción de la instalación está como estaba')) {
                //RETORNO-IGNORADO: si quedara, la corrida siguiente repone el mismo valor.
                unlink($this->settingFile($setting));
            }
        }
        $pattern = $this->database->quote("{$this->family}%");
        $folders = $this->directories;
        $approvals = $this->database->prepare('DELETE FROM `' . SystemApprovalsMapper::TABLE . '` WHERE referenceTable = ? AND referenceValue = ?');
        foreach (array_reverse($this->tables, true) as $table => $columns) {
            foreach ($columns as [$nameColumn, $root]) {
                $statement = $this->database->query("SELECT * FROM `{$table}` WHERE `{$nameColumn}` LIKE {$pattern}");
                foreach ($statement !== false ? $statement->fetchAll(\PDO::FETCH_ASSOC) : [] as $row) {
                    $folder = (string) ($row['folder'] ?? '');
                    if ($root !== '' && preg_match('/^[a-z0-9]+$/', $folder) === 1) {
                        $folders[] = "{$root}/{$folder}";
                    }
                    $approvals->execute([$table, (string) $row['id']]);
                    $this->database->prepare("DELETE FROM `{$table}` WHERE id = ?")->execute([(int) $row['id']]);
                }
            }
        }
        //Por familia, como las filas: también el usuario, las carpetas y los temporales de una corrida cortada.
        $users = $this->database->query('SELECT id FROM `' . UsersModel::TABLE . "` WHERE username LIKE {$pattern}");
        foreach ($users !== false ? $users->fetchAll(\PDO::FETCH_COLUMN) : [] as $userID) {
            $this->database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE createdBy = ?')->execute([$userID]);
            $approvals->execute([UsersModel::TABLE, (string) $userID]);
            $this->database->prepare('DELETE FROM `' . UserSessionsModel::TABLE . '` WHERE userID = ?')->execute([$userID]);
            $this->database->prepare('DELETE FROM `' . UserProfileMapper::TABLE . '` WHERE belongsTo = ?')->execute([$userID]);
            $this->database->prepare('DELETE FROM `' . UsersModel::TABLE . '` WHERE id = ?')->execute([$userID]);
        }
        if ($this->userID > 0) {
            $this->database->prepare('DELETE FROM `' . LogsMapper::TABLE . '` WHERE id > ? AND textMessageVariables LIKE ?')->execute([$this->lastLog, "%{$this->prefix}%"]);
        }
        $uploads = (string) get_config('upload_dir');
        $this->roots[] = $uploads;
        $folders = array_merge($folders, glob("{$uploads}/{$this->family}*", \GLOB_ONLYDIR) ?: []);
        $temporaries = array_unique(array_merge([$this->temporary], glob(sys_get_temp_dir() . "/{$this->family}*", \GLOB_ONLYDIR) ?: []));
        foreach (array_merge(array_unique($folders), $temporaries) as $folder) {
            $this->removeDirectory($folder);
        }
        $left = (int) $this->value('SELECT COUNT(*) FROM `' . UsersModel::TABLE . '` WHERE username LIKE ' . $pattern);
        foreach ($this->tables as $table => $columns) {
            foreach ($columns as [$nameColumn]) {
                $left += (int) $this->value("SELECT COUNT(*) FROM `{$table}` WHERE `{$nameColumn}` LIKE {$pattern}");
            }
        }
        $this->check($left === 0, 'z1 no queda ninguna fila de la prueba', "quedan {$left}");
        clearstatcache();
        $this->check(array_filter(array_merge($folders, $temporaries), 'file_exists') === [], 'z2 ni sus carpetas ni el temporal');
    }

    /**
     * Solo una carpeta de la prueba: el temporal, o una que cuelga directamente de una raíz declarada y sin fila ajena.
     *
     * @param string $directory
     * @return void
     */
    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory) || (!$this->isTemporary($directory) && !in_array(dirname($directory), $this->roots, true))) {
            return;
        }
        if (!$this->isTemporary($directory)) {
            foreach (array_keys($this->tables) as $table) {
                if (in_array('folder', $this->columnsOf($table), true) && (int) $this->value("SELECT COUNT(*) FROM `{$table}` WHERE folder = " . $this->database->quote(basename($directory))) > 0) {
                    return;
                }
            }
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof \SplFileInfo) {
                //RETORNO-IGNORADO: lo comprueba z2.
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
        }
        //RETORNO-IGNORADO: lo comprueba z2.
        @rmdir($directory);
    }

    /**
     * @param string $directory
     * @return bool Si es un temporal de esta suite, de esta corrida o de otra
     */
    private function isTemporary(string $directory): bool
    {
        return dirname($directory) === sys_get_temp_dir() && str_starts_with(basename($directory), $this->family);
    }

    /**
     * @param string $table
     * @return string[]
     */
    private function columnsOf(string $table): array
    {
        $statement = $this->database->query("SHOW COLUMNS FROM `{$table}`");
        return $statement !== false ? array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN)) : [];
    }
}
