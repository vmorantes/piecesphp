<?php

/**
 * SitePublisher.php
 */

namespace PiecesPHP\PublicSite;

/**
 * SitePublisher - Publica el diseño del sitio activo (ADR 0110): lo que deja el panel en su carpeta y lo que llega por SFTP a la del
 * diseñador, si la hay. La petición web solo deja y lee, y a la del diseñador no se acerca: lo que haya en ella lo sabe por la carpeta
 * de estado. Publica la orden public-site-inbox, con processInbox().
 *
 * El orden de cada elemento: se copia a la carpeta de estado (PublishInbox), se quita de la vigilada, se comprueba con los topes de
 * CheckLimits y se coloca con SiteImporter. De cada paso queda nota en current.json: si la pasada muere, la siguiente sabe qué
 * tenía entre manos y no lo reintenta sin fin.
 *
 * Lo que se guarda de una publicación no es el zip que llegó, sino el sitio tal como quedó: un paquete que solo trae site/ toma
 * lo demás del sitio que hubiera, y volver a él más tarde daría otro sitio.
 *
 * Formas que usa el panel:
 * - Un problema: array{level:'error'|'aviso',file:string,line:int,message:string,fix:string}, como los de SiteImporter, sin
 *   rutas del servidor. Sin escapar: pueden traer nombres del zip.
 * - Un cambio: array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}.
 *   Las listas llevan como mucho 100 nombres (sin escapar); counts, el total de verdad. first: no había sitio colocado.
 *
 * @phpstan-type Problem array{level:string,file:string,line:int,message:string,fix:string}
 * @phpstan-type Changes array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}
 * @phpstan-type Item array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,who:array{id:int,username:string}|null,restores:string|null,path:string,removePages:bool,key:string}
 * @phpstan-type Job array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,who:array{id:int,username:string}|null,restores:string|null,path:string,removePages:bool,key:string,queueID:string,phase:string,fingerprint:string,seen:array<string,int>,started:int,before:string,changes:Changes|null}
 * @phpstan-type Queued array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,running:bool,who:array{id:int,username:string}|null,restores:string|null}
 * @phpstan-type Described array{id:string,kind:string,name:string,origin:string,result:string,changes:array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,moreProblems:int}
 * @phpstan-type Entry array{id:string,date:string,origin:string,kind:string,name:string,who:array{id:int,username:string}|null,restores:string|null,result:string,changes:array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,moreProblems:int,signature:string|null}
 * @phpstan-type Pass array{status:string,ok:bool,message:string,items:array<int,array{id:string,kind:string,name:string,origin:string,result:string,changes:array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,moreProblems:int}>,waiting:array<int,array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,running:bool,who:array{id:int,username:string}|null,restores:string|null}>,notes:PublishNotice[]}
 *
 * @package     PiecesPHP\PublicSite
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class SitePublisher
{

    const KIND_ZIP = 'zip';
    const KIND_MIRROR = 'mirror';
    const KIND_RESTORE = 'restore';

    const ORIGIN_PANEL = 'panel';
    const ORIGIN_FOLDER = 'folder';
    const ORIGIN_RESTORE = 'restore';
    /** Solo en history(): lo que había antes de la primera publicación. Va siempre la última y se puede volver a ella. */
    const ORIGIN_INITIAL = 'initial';

    const RESULT_PUBLISHED = 'published';
    const RESULT_REJECTED = 'rejected';
    const RESULT_UNCHANGED = 'unchanged';

    const STATUS_DISABLED = 'disabled';
    const STATUS_REFUSED = 'refused';
    const STATUS_NO_SITE = 'no-site';
    const STATUS_BUSY = 'busy';
    const STATUS_DONE = 'done';

    /** Sin ninguna pasada en este tiempo, la tarea no corre. */
    const STALE_SECONDS = 300;

    /** Las copias seguidas del espejo que se encuentran con un cambio antes de avisar al diseñador. */
    const RESTLESS_AFTER = 3;

    /** Los nombres de cada lista de cambios y los problemas que se guardan de cada entrada. */
    const LISTED = 100;

    /** Lo que ocupan, juntos, los problemas de una entrada: el panel lee el historial en cada página. */
    const PROBLEM_BYTES = 24576;

    /** El arreglo de una versión guardada que ya no vale. */
    const RESTORE_FIX = 'Esta versión no cumple lo que el proyecto pide hoy. Descárgala, corrígela y súbela como una entrega nueva.';

    const TOO_HEAVY_MESSAGE = 'No se pudo comprobar: el paquete pesa demasiado o tarda demasiado.';

    /** El nombre de la copia que abre check=yes. */
    private const CHECK_PACKAGE = 'pcs-check.zip';

    private const PHASE_COPIED = 'copied';
    private const PHASE_CHECKING = 'checking';
    private const PHASE_PLACING = 'placing';

    /**
     * Con quién corre el proceso, en lugar de lo real. Solo para las suites.
     *
     * @var array{sapi?:string,posix?:bool,user?:int,owner?:int}
     */
    private static $runnerForTesting = [];

    /**
     * Se llama con el nombre de cada paso justo después de darlo. Solo para las suites, que cortan la pasada ahí.
     *
     * @var (\Closure(string): void)|null
     */
    private static ?\Closure $stepForTesting = null;

    /**
     * @var string|null
     */
    private $site;

    /**
     * @var string
     */
    private $viewRoot;

    /**
     * @var string
     */
    private $staticsRoot;

    /**
     * @var PublishInbox
     */
    private $inbox;

    /**
     * La del diseñador; null si no hay, si no vale o si esto no es la terminal.
     *
     * @var PublishInbox|null
     */
    private $folder = null;

    /**
     * Por qué la del diseñador no vale; null si vale, si no hay o si aún no se miró.
     *
     * @var PublishNotice|null
     */
    private $folderProblem = null;

    /**
     * Si en esta pasada se dejó un resultado en la carpeta del diseñador.
     *
     * @var bool
     */
    private $isDelivered = false;

    /**
     * @var PublishState
     */
    private $state;

    /**
     * @var ServerPaths
     */
    private $paths;

    /**
     * @param array{sapi?:string,posix?:bool,user?:int,owner?:int} $runner
     * @return void
     */
    public static function runnerForTesting(array $runner): void
    {
        self::$runnerForTesting = $runner;
    }

    /**
     * @param (callable(string): void)|null $step
     * @return void
     */
    public static function stepForTesting(?callable $step): void
    {
        self::$stepForTesting = $step !== null ? \Closure::fromCallable($step) : null;
    }

    /**
     * Las carpetas de la publicación salen siempre de la configuración (PublishSettings).
     *
     * @param string|null $site null, el activo
     * @param string|null $viewRoot null, app/view
     * @param string|null $staticsRoot null, statics
     * @param string|null $backupRoot null, SiteImporter::BACKUP_DIRECTORY
     * @param string|null $cacheRoot null, app/cache/public-site
     */
    public function __construct(
        ?string $site = null,
        ?string $viewRoot = null,
        ?string $staticsRoot = null,
        private readonly ?string $backupRoot = null,
        private readonly ?string $cacheRoot = null,
    ) {
        $configured = get_config(PublicSite::CONFIG_KEY);
        $site = trim($site ?? (is_string($configured) ? $configured : ''));
        $this->site = PublicSite::isValidName($site) ? $site : null;
        $this->viewRoot = rtrim($viewRoot ?? basepath('app/view'), '/');
        $this->staticsRoot = rtrim($staticsRoot ?? basepath('statics'), '/');
        $this->inbox = new PublishInbox(PublishSettings::inboxDirectory());
        $this->state = new PublishState(PublishSettings::stateDirectory());
        $this->paths = new ServerPaths([PublishSettings::stateDirectory() => 'la carpeta de estado', PublishSettings::inboxDirectory() => 'la carpeta vigilada'] + (PublishSettings::sftpDirectory() !== '' ? [PublishSettings::sftpDirectory() => 'la carpeta del diseñador'] : []));
    }

    /**
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return PublishSettings::isEnabled();
    }

    /**
     * Por qué este proceso no puede publicar (la petición web nunca puede); null si puede.
     *
     * @return string|null
     */
    public static function runnerProblem(): ?string
    {
        if ((self::$runnerForTesting['sapi'] ?? \PHP_SAPI) !== 'cli') {
            return 'El diseño del sitio solo se publica desde la terminal: con la orden public-site-inbox, en el programador de tareas.';
        }
        if (!(self::$runnerForTesting['posix'] ?? function_exists('posix_geteuid'))) {
            return 'Falta la extensión posix de PHP: no se puede saber con qué usuario corre la orden, así que no se publica nada.';
        }
        $user = self::$runnerForTesting['user'] ?? posix_geteuid();
        if ($user === 0) {
            return 'El diseño del sitio no se publica como root. Corre la orden con el usuario dueño de los archivos del sitio.';
        }
        $owner = self::$runnerForTesting['owner'] ?? @fileowner(basepath('app/view'));
        if ($owner !== $user) {
            return 'El diseño del sitio lo publica el dueño de app/view, y esta orden corre con otro usuario. Ponla en el programador de tareas de ese dueño.';
        }
        return null;
    }

    /**
     * Los topes de la configuración, ya validados.
     *
     * @return array{max_files:int,max_bytes:int,max_upload:int,pending:int}
     */
    public static function limits(): array
    {
        return PublishSettings::limits();
    }

    /**
     * La carpeta vigilada, absoluta y sin barra final. Puede no existir aún.
     *
     * @return string
     */
    public function inboxDirectory(): string
    {
        return PublishSettings::inboxDirectory();
    }

    /**
     * La carpeta del diseñador, si la hay y la última pasada la dio por buena; null si no.
     *
     * @return string|null
     */
    public function sftpDirectory(): ?string
    {
        $folder = $this->folderState();
        return $folder !== null && $folder['problem'] === null ? $folder['directory'] : null;
    }

    /**
     * Por qué no se recoge nada de la carpeta del diseñador, según la última pasada, en el idioma del panel; null si se recoge, si no
     * hay o si aún no pasó ninguna.
     *
     * @return string|null
     */
    public function sftpProblem(): ?string
    {
        return ($this->folderState()['problem'] ?? null)?->translated();
    }

    /**
     * Por qué el panel no puede dejar nada en la vigilada, en su idioma; null si puede.
     *
     * @return string|null
     */
    public function inboxProblem(): ?string
    {
        return $this->inboxNotice()?->translated();
    }

    /**
     * @return PublishNotice|null
     */
    private function inboxNotice(): ?PublishNotice
    {
        $problem = PublishSettings::foldersProblem() ?? $this->inbox->writeProblem();
        if ($problem === null) {
            $this->inboxItems(); //RETORNO-IGNORADO: interesa si cupieron todos los nombres
            $problem = $this->inbox->isCrowded() ? PublishNotice::make('crowded') : null;
        }
        return $problem;
    }

    /**
     * Por qué el panel no puede leer el historial, en su idioma; null si puede o si aún no hay ninguno.
     *
     * @return string|null
     */
    public function stateProblem(): ?string
    {
        return $this->state->readProblem()?->translated();
    }

    /**
     * Deja un zip en la cola; lo publica la tarea. Lo copia: quien llama comprueba antes is_uploaded_file(), y PHP borra el suyo.
     *
     * @param string $uploadedFile La ruta en disco (tmp_name)
     * @param int $userID
     * @param string $username
     * @param bool $removePages Quitar las páginas que el paquete no trae
     * @param string $name El nombre que traía, solo para enseñarlo; vacío, el que le pone el servidor
     * @return array{ok:bool,id:string|null,message:string} message, en el idioma del panel
     */
    public function enqueue(string $uploadedFile, int $userID, string $username, bool $removePages = false, string $name = ''): array
    {
        $problem = $this->queueProblem();
        if ($problem !== null) {
            return self::notQueued($problem);
        }
        $limits = self::limits();
        $size = is_file($uploadedFile) ? (int) @filesize($uploadedFile) : 0;
        if ($size === 0) {
            return self::notQueued(PublishNotice::make('no-file'));
        }
        if ($size > $limits['max_upload']) {
            return self::notQueued(PublishNotice::make('too-heavy', PublishInbox::megabytes($limits['max_upload'])));
        }
        if (@file_get_contents($uploadedFile, false, null, 0, 2) !== 'PK') {
            return self::notQueued(PublishNotice::make('not-zip'));
        }
        $id = $this->inbox->putPackage($uploadedFile, $name, ['id' => $userID, 'username' => $username], $removePages, $limits['max_upload']);
        return $id === null ? self::notQueued(PublishNotice::make('not-queued')) : self::inQueue($id);
    }

    /**
     * Pide volver a una versión del historial (restorable: true). El id que devuelve es el de la petición, no el de la versión.
     *
     * @param string $id
     * @param int $userID
     * @param string $username
     * @return array{ok:bool,id:string|null,message:string} message, en el idioma del panel
     */
    public function enqueueRestore(string $id, int $userID, string $username): array
    {
        $problem = $this->queueProblem() ?? ($this->isRestorable($id) ? null : PublishNotice::make('version-gone'));
        if ($problem !== null) {
            return self::notQueued($problem);
        }
        $request = $this->inbox->putRestore($id, ['id' => $userID, 'username' => $username]);
        return $request === null ? self::notQueued(PublishNotice::make('request-not-queued')) : self::inQueue($request);
    }

    /**
     * Lo que avisó la última pasada y no se ve en otro sitio, en el idioma del panel: lanzada por el programador, nadie lee su salida.
     *
     * @return string[]
     */
    public function notes(): array
    {
        $notes = array_unique(array_map(fn (array $note): string => PublishNotice::fromStored($note)->translated(), $this->storedNotes()));
        return array_values(array_diff($notes, [(string) $this->inboxProblem()]));
    }

    /**
     * Los avisos guardados, con su forma. Lo que no se entienda ya sale como el genérico: así se puede volver a guardar.
     *
     * @return array<int,array<string,mixed>>
     */
    private function storedNotes(): array
    {
        $notes = $this->state->read(PublishState::PASS_FILE)['notes'] ?? null;
        return is_array($notes) ? array_map(fn (mixed $note): array => PublishNotice::fromStored($note)->toArray(), array_values($notes)) : [];
    }

    /**
     * @param PublishNotice[] $notices
     * @return void
     */
    private function shareNotes(array $notices): void
    {
        //Los de la carpeta del diseñador tienen su propio sitio en el panel (sftpProblem()).
        $own = $this->folderProblem?->toArray();
        $notes = array_filter(array_map(fn (PublishNotice $notice): array => $notice->toArray(), $notices), fn (array $note): bool => $note !== $own);
        $notes = array_slice(array_values($notes), 0, 20);
        try {
            if ($notes !== $this->storedNotes()) {
                $this->state->write(PublishState::PASS_FILE, ['at' => PublishInbox::now(), 'notes' => $notes]);
            }
        } catch (\Throwable) {
            //Sin sitio donde escribirlo: que quede al menos en el registro de errores.
            PublishSettings::notice('La publicación del diseño no pudo dejar su aviso: ' . implode(' ', array_map(fn (PublishNotice $notice): string => $notice->spanish(), $notices)));
        }
    }

    /**
     * Lo que hay en la cola, por antigüedad, y lo que se está procesando (running), que sigue aquí hasta que su resultado está en
     * history(), con el mismo id. since y readyIn, en segundos (Unix; y los que faltan para recogerse: 0, listo). who, null si no
     * vino del panel. restores, el id de la versión a la que se vuelve, o null.
     *
     * @return array<int,array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,running:bool,who:array{id:int,username:string}|null,restores:string|null}>
     */
    public function pending(): array
    {
        if (!self::isEnabled() || PublishSettings::foldersProblem() !== null) {
            return [];
        }
        $pending = [];
        $current = $this->currentJob();
        if ($current !== null) {
            $pending[] = self::queued($current, true);
        }
        $waiting = array_map(fn (array $item): array => self::queued($item, false), $this->inboxItems());
        foreach ($this->folderState()['waiting'] ?? [] as $item) {
            $waiting[] = $item;
        }
        usort($waiting, fn (array $one, array $other): int => [$one['since'], $one['id']] <=> [$other['since'], $other['id']]);
        foreach ($waiting as $item) {
            if ($current === null || ($item['id'] !== $current['id'] && $item['id'] !== $current['queueID'])) {
                $pending[] = $item;
            }
        }
        return $pending;
    }

    /**
     * Si la tarea no corre: ninguna pasada de verdad en los últimos STALE_SECONDS, haya o no algo en la cola.
     *
     * @return bool
     */
    public function isStale(): bool
    {
        $at = $this->state->read(PublishState::PASS_FILE)['at'] ?? null;
        return !is_int($at) || PublishInbox::now() - $at > self::STALE_SECONDS;
    }

    /**
     * El historial, lo último primero. date, ISO 8601 con zona. changes, null si no llegó a compararse. moreProblems, los que
     * no caben. restorable y downloadable se miran en disco al leer: las versiones guardadas se podan.
     *
     * @return array<int,array{id:string,date:string,origin:string,kind:string,name:string,who:array{id:int,username:string}|null,restores:string|null,result:string,changes:array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,moreProblems:int,signature:string|null,restorable:bool,downloadable:bool}>
     */
    public function history(): array
    {
        $history = [];
        foreach ($this->state->entries() as $entry) {
            $kind = $this->state->kindOf($entry['id']);
            $entry['restorable'] = $entry['result'] === self::RESULT_PUBLISHED && $kind !== null && $kind !== PublishState::REJECTED;
            $entry['downloadable'] = $kind !== null;
            $history[] = $entry;
        }
        return $history;
    }

    /**
     * El id de la entrada cuyo diseño es el que hay instalado ahora: la más nueva con su misma huella. Null si el sitio cambió por otra
     * vía, o si lo publicado es de cuando no se guardaba la huella. Lee las páginas enteras: una vez por pantalla, no en cada consulta.
     *
     * @param array<int,array<string,mixed>> $history El de history()
     * @return string|null
     */
    public function installedID(array $history): ?string
    {
        $signatures = array_column($history, 'signature', 'id');
        $installed = array_filter($signatures) !== [] ? $this->installedSignature() : null;
        $id = $installed !== null ? array_search($installed, $signatures, true) : false;
        return $id !== false ? (string) $id : null;
    }

    /**
     * La huella del diseño instalado: páginas, partes, DESIGN.md, hojas y guiones, por su contenido; de lo demás, que puede pesar cientos
     * de MB, el nombre, el tamaño y lo que dice pcs.json. Sin fechas: un despliegue del mismo diseño las cambia y sigue siendo el mismo.
     *
     * @return string|null null si no hay sitio o no se puede leer
     */
    private function installedSignature(): ?string
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $statics = "{$this->staticsRoot}/{$this->site}";
        try {
            $manifest = $this->site !== null ? self::manifestOf("{$view}/" . PublicSite::MANIFEST) : null;
            if ($manifest === null) {
                return null;
            }
            $files = [];
            foreach (PublicSite::pageFiles("{$view}/" . PublicSite::PAGES_DIRECTORY, false) as $page) {
                $files[PublicSite::PAGES_DIRECTORY . "/{$page['file']}"] = "{$view}/" . PublicSite::PAGES_DIRECTORY . "/{$page['file']}";
            }
            foreach (PublicSite::namesIn("{$view}/" . PublicSite::PARTS_DIRECTORY) as $part) {
                $files[PublicSite::PARTS_DIRECTORY . "/{$part}"] = "{$view}/" . PublicSite::PARTS_DIRECTORY . "/{$part}.html";
            }
            if (is_file("{$view}/" . SiteExporter::DESIGN_FILE)) {
                $files[SiteExporter::DESIGN_FILE] = "{$view}/" . SiteExporter::DESIGN_FILE;
            }
            $hash = hash_init('sha256');
            hash_update($hash, json_encode($manifest['files'] ?? null, \JSON_INVALID_UTF8_SUBSTITUTE) . "\n"); //RETORNO-IGNORADO: hash_update() siempre da true
            foreach (PublicSite::filesIn($statics) as $relative) {
                if (preg_match('/\.(?:css|js|json)$/iD', $relative) === 1) {
                    $files[PublicSite::ASSETS_DIRECTORY . "/{$relative}"] = "{$statics}/{$relative}";
                } elseif (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) !== 1) {
                    hash_update($hash, "{$relative}\0" . filesize("{$statics}/{$relative}") . "\n"); //RETORNO-IGNORADO: hash_update() siempre da true
                }
            }
            foreach ($files as $path => $file) {
                $content = hash_file('sha256', $file);
                if ($content === false) {
                    return null;
                }
                hash_update($hash, "{$path}\0{$content}\n"); //RETORNO-IGNORADO: hash_update() siempre da true
            }
            return hash_final($hash);
        } catch (\Throwable) {
            //La tarea lo está cambiando, o la web no lo lee: no se sabe, y no se señala ninguna.
            return null;
        }
    }

    /**
     * La ruta absoluta del zip guardado de una entrada del historial (publicada, rechazada o la inicial); null si no hay.
     *
     * @param string $id
     * @return string|null
     */
    public function packageOf(string $id): ?string
    {
        $kind = in_array($id, array_column($this->state->entries(), 'id'), true) ? $this->state->kindOf($id) : null;
        return $kind !== null ? $this->state->packagePath($kind, $id) : null;
    }

    /**
     * Una pasada. status: disabled, refused (message dice por qué), no-site, busy (hay otra pasada) o done. ok, false si hubo
     * algún rechazo o no se pudo correr.
     *
     * @param bool $onlyCheck Dice qué haría y no toca nada
     * @return array{status:string,ok:bool,message:string,items:array<int,array{id:string,kind:string,name:string,origin:string,result:string,changes:array{first:bool,added:string[],changed:string[],removed:string[],counts:array{added:int,changed:int,removed:int}}|null,problems:array<int,array{level:string,file:string,line:int,message:string,fix:string}>,moreProblems:int}>,waiting:array<int,array{id:string,kind:string,name:string,origin:string,since:int,readyIn:int,running:bool,who:array{id:int,username:string}|null,restores:string|null}>,notes:string[]}
     */
    public function processInbox(bool $onlyCheck = false): array
    {
        $pass = $this->runPass($onlyCheck);
        return ['notes' => array_values(array_map(fn (PublishNotice $notice): string => $notice->spanish(), $pass['notes']))] + $pass;
    }

    /**
     * @param bool $onlyCheck
     * @return Pass
     */
    private function runPass(bool $onlyCheck): array
    {
        if (!self::isEnabled()) {
            return self::pass(self::STATUS_DISABLED, true, "La publicación del diseño está apagada (\$config['" . PublishSettings::CONFIG_KEY . "']['enabled']): no se ha tocado nada.");
        }
        $problem = self::runnerProblem() ?? PublishSettings::foldersProblem()?->spanish();
        if ($problem !== null) {
            return self::pass(self::STATUS_REFUSED, false, $problem);
        }
        $this->openFolder();
        self::step('folder');
        if ($onlyCheck) {
            return $this->checkInbox();
        }
        $problem = $this->state->writeProblem();
        if ($problem !== null) {
            return self::pass(self::STATUS_REFUSED, false, $problem);
        }
        try {
            if (!$this->state->open()) {
                return self::pass(self::STATUS_BUSY, true, 'Ya hay otra pasada en marcha: esta no hace nada.');
            }
            //Las notas de la anterior se quedan hasta que acabe esta: si muere, siguen siendo lo último que se sabe.
            $this->state->write(PublishState::PASS_FILE, ['at' => PublishInbox::now(), 'notes' => $this->storedNotes()]);
            $refusal = $this->inbox->openProblem() ?? ($this->inbox->ensure() ? null : $this->inbox->writeProblem() ?? PublishNotice::make('inbox-not-created'));
            if ($refusal !== null) {
                //Nada de la cola se retoma ni se limpia: lo que esté a medias espera a la primera pasada buena.
                $this->shareNotes([$refusal]);
                $pass = self::pass(self::STATUS_REFUSED, false, $refusal->spanish());
                $this->noteFolder($pass);
                $this->shareFolder();
                return $pass;
            }
            $pass = $this->processQueue();
            $this->shareNotes($pass['notes']);
            return $pass;
        } catch (\Throwable $e) {
            $notice = PublishNotice::make('pass-stopped', $this->why($e));
            $this->shareNotes([$notice]);
            return self::pass(self::STATUS_REFUSED, false, $notice->spanish());
        } finally {
            $this->state->close();
        }
    }

    /**
     * La cola entera, con el candado tomado.
     *
     * @return Pass
     */
    private function processQueue(): array
    {
        $pass = self::pass(self::STATUS_DONE, true, '');
        $this->isDelivered = false;
        $this->noteFolder($pass);
        $this->shareFolder();
        $broken = $this->state->setAsideBroken();
        if ($broken !== null) {
            $notice = PublishNotice::make('history-broken', $broken);
            $pass['notes'][] = $notice;
            PublishSettings::notice($notice->spanish());
        }
        $current = $this->currentJob();
        $this->state->cleanWork($current['id'] ?? null);
        self::within($this->inbox, fn () => $this->inbox->removeOrphans(), false); //RETORNO-IGNORADO: una carpeta a la que no se entra no tiene nada que limpiar
        if ($current !== null) {
            $this->resume($current, $pass);
        } else {
            //Una nota que no se entiende no se puede retomar.
            $this->state->forget(PublishState::CURRENT_FILE);
        }
        $problem = $this->siteProblem();
        if ($problem !== null) {
            $pass['status'] = self::STATUS_NO_SITE;
            $pass['ok'] = false;
            $pass['message'] = $problem;
            return $pass;
        }
        $seen = [];
        $left = [];
        //Se vuelve a mirar la carpeta antes de cada elemento: el anterior pudo tardar minutos.
        while (true) {
            $next = null;
            $this->shareFolder();
            foreach ($this->items() as $item) {
                if ($item['readyIn'] === 0 && !isset($seen[$item['id']]) && !isset($left[$item['origin'] . $item['path']])) {
                    $next = $item;
                    break;
                }
            }
            if ($next === null) {
                break;
            }
            $seen[$next['id']] = true;
            self::step('seen');
            try {
                $job = self::within($this->boxOf($next['origin']), function () use ($next, &$pass): ?array {
                    return $this->receive($next, $pass);
                });
            } catch (\Throwable $e) {
                //No llegó a salir de la vigilada: se queda en la cola, y no para a los demás.
                $left[$next['origin'] . $next['path']] = true;
                $pass['ok'] = false;
                $pass['notes'][] = PublishNotice::make('not-received', $next['name'], $this->why($e));
                continue;
            }
            if ($job !== null) {
                $this->publish($job, $pass);
            } else {
                //Lo que cambió mientras se copiaba no se reintenta en la misma pasada.
                $left[$next['origin'] . $next['path']] = true;
            }
        }
        foreach ($this->pending() as $item) {
            $pass['waiting'][] = $item;
        }
        $this->noteFolders($pass, true);
        return $pass;
    }

    /**
     * Copia un elemento a la carpeta de trabajo y lo quita de la vigilada.
     *
     * @param Item $item
     * @param Pass $pass
     * @return Job|null El trabajo, listo para publish(); null si ya acabó con él, o si se deja para la siguiente
     * @throws \Throwable
     */
    private function receive(array $item, array &$pass): ?array
    {
        $isTaken = in_array($item['id'], array_column($this->state->entries(), 'id'), true) || $this->state->kindOf($item['id']) !== null;
        $job = $item + ['queueID' => $item['id'], 'phase' => self::PHASE_COPIED, 'fingerprint' => '', 'seen' => [], 'started' => PublishInbox::now(), 'before' => '', 'changes' => null];
        if ($isTaken) {
            $job['id'] = PublishInbox::newId();
        }
        $work = $this->state->workDirectory() . "/{$job['id']}";
        if ($item['kind'] === self::KIND_MIRROR) {
            return $this->receiveMirror($job, $work, $pass);
        }
        if ($item['kind'] === self::KIND_RESTORE) {
            $source = $this->isRestorable((string) $item['restores']) ? $this->packageOf((string) $item['restores']) : null;
            $stat = @lstat($item['path']);
            if ($stat === false) {
                return null;
            }
            $job['seen'] = PublishInbox::identity($stat);
            if ($source !== null && !@copy($source, "{$work}.zip")) {
                throw new PublishFailure('version-not-copied');
            }
            $problem = $source === null ? self::problem('', 'Esa versión no está en el historial, o su .zip ya no se guarda.', 'Elige otra versión en el historial.') : null;
        } else {
            $copy = $this->boxOf($item['origin'])->copyFile($item['path'], "{$work}.zip", self::limits()['max_upload']);
            if ($copy['status'] === PublishInbox::MOVED) {
                return null;
            }
            $job['seen'] = $copy['seen'];
            $problem = $copy['status'] === PublishInbox::COPIED ? null : self::problem($item['name'], $copy['message'], $copy['fix']);
        }
        self::step('copy');
        //La nota, antes de quitar el original: con un corte entre medias, la copia es lo único que queda.
        if ($problem === null) {
            $this->state->write(PublishState::CURRENT_FILE, $job);
            self::step('copied');
        }
        $box = $this->boxOf($item['origin']);
        if (!$box->discard($item['path'], $job['seen'])) {
            $this->state->forget(PublishState::CURRENT_FILE);
            throw new PublishFailure('not-discarded');
        }
        if ($box === $this->inbox) {
            $this->inbox->discardNote($item['id']);
        }
        self::step('discarded');
        if ($problem !== null) {
            $this->archive($job, self::RESULT_REJECTED, null, [$problem], $pass);
            return null;
        }
        return $job;
    }

    /**
     * La foto del espejo, que se queda en la vigilada.
     *
     * @param Job $job
     * @param string $work
     * @param Pass $pass
     * @return Job|null
     * @throws \Throwable
     */
    private function receiveMirror(array $job, string $work, array &$pass): ?array
    {
        $limits = self::limits();
        $last = $this->state->read(PublishState::MIRROR_FILE) ?? [];
        PublishState::ensureWork($work);
        $isKept = false;
        try {
            $copy = $this->boxOf(self::ORIGIN_FOLDER)->copyMirror("{$work}/" . DesignerKit::SITE_DIRECTORY, $job['key'], $limits['max_files'], $limits['max_bytes']);
            if ($copy['status'] === PublishInbox::MOVED) {
                $moved = (is_int($last['moved'] ?? null) ? $last['moved'] : 0) + 1;
                $this->state->write(PublishState::MIRROR_FILE, ['moved' => $moved] + $last);
                if ($moved === self::RESTLESS_AFTER) {
                    $pass['notes'][] = PublishNotice::make('restless', (string) self::RESTLESS_AFTER);
                    $this->boxOf(self::ORIGIN_FOLDER)->putResult(null, "TODAVÍA NO SE HA PUBLICADO\n\nLos archivos de esta carpeta cambian mientras se copian, y van " . self::RESTLESS_AFTER . " intentos seguidos.\nCómo se arregla: espera a que termine la subida, o para el programa que sincroniza la carpeta. Se vuelve a intentar solo.\n"); //RETORNO-IGNORADO: el aviso también sale en la terminal
                }
                return null;
            }
            if ($copy['status'] !== PublishInbox::COPIED) {
                $this->archive($job, self::RESULT_REJECTED, null, [self::problem($copy['file'], $copy['message'], $copy['fix'])], $pass);
                return null;
            }
            $job['fingerprint'] = self::fingerprint("{$work}/" . DesignerKit::SITE_DIRECTORY);
            if ($job['fingerprint'] === ($last['fingerprint'] ?? null)) {
                if (($last['moved'] ?? 0) >= self::RESTLESS_AFTER) {
                    $this->boxOf(self::ORIGIN_FOLDER)->putResult(null, "SIN CAMBIOS: es igual que lo último que se publicó desde esta carpeta\n"); //RETORNO-IGNORADO: quita el aviso de que cambiaba; si no se puede, no se pierde nada
                }
                $this->rememberMirror($job, true);
                return null;
            }
            $this->state->write(PublishState::CURRENT_FILE, $job);
            self::step('copied');
            $isKept = true;
            return $job;
        } finally {
            if (!$isKept) {
                self::removeQuietly($work);
            }
        }
    }

    /**
     * Comprueba un elemento ya copiado y, si vale, lo coloca. Nunca lanza: un fallo lo rechaza y la cola sigue.
     *
     * @param Job $job
     * @param Pass $pass
     * @return void
     * @throws \Throwable Solo si no se pudo dejar constancia
     */
    private function publish(array $job, array &$pass): void
    {
        $limits = self::limits();
        $reader = new PackageReader($this->state->workDirectory(), $limits['max_files'], $limits['max_bytes']);
        $guard = null;
        $changes = null;
        $isPlaced = false;
        try {
            //Con la nota puesta: comprobar puede agotar la memoria o el tiempo, y PHP muere sin excepción.
            $this->state->write(PublishState::CURRENT_FILE, ['phase' => self::PHASE_CHECKING] + $job);
            self::step('checking');
            $guard = new CheckLimits();
            $checked = $this->inspect($reader, $this->workPackage($job), $job['removePages'], $job['kind'] === self::KIND_RESTORE);
            $changes = $checked['changes'];
            self::step('checked');
            //Lo que se coloca ya cupo en los topes.
            $guard->lift();
            if ($checked['importer'] === null || $checked['result'] !== self::RESULT_PUBLISHED) {
                $this->archive($job, $checked['result'], $changes, $checked['problems'], $pass);
                return;
            }
            $problem = $this->keepInitial();
            if ($problem !== null) {
                $this->archive($job, self::RESULT_REJECTED, $changes, [$problem], $pass);
                return;
            }
            $job['changes'] = $changes;
            $job['before'] = $this->signature();
            $this->state->write(PublishState::CURRENT_FILE, ['phase' => self::PHASE_PLACING] + $job);
            self::step('placing');
            $import = $checked['importer']->import($job['removePages']);
            $isPlaced = $import['ok'];
            self::step('placed');
            $this->archive($job, $import['ok'] ? self::RESULT_PUBLISHED : self::RESULT_REJECTED, $changes, SiteImporter::withoutLostPageWarnings($import['problems']), $pass);
        } catch (\Throwable $e) {
            //Colocado y sin constancia: la nota sigue puesta, y la pasada siguiente lo cuenta como lo que es.
            if ($isPlaced || in_array($job['id'], array_column($this->state->entries(), 'id'), true)) {
                throw $e;
            }
            $this->archive($job, self::RESULT_REJECTED, $changes, [self::problem('', 'No se pudo terminar por un fallo inesperado: ' . self::reason($e) . '.', 'Vuelve a subirlo. Si se repite, avisa a quien mantiene el servidor.')], $pass);
        } finally {
            $guard?->restore();
            $reader->close(); //RETORNO-IGNORADO: lo que quede lo borra la pasada siguiente
            self::removeQuietly($this->state->workDirectory() . "/{$job['id']}");
            self::removeQuietly($this->state->workDirectory() . "/{$job['id']}.zip");
        }
    }

    /**
     * Abre el paquete, lo comprueba y dice qué cambiaría, sin tocar el sitio. El nombre del sitio es el activo.
     *
     * @param PackageReader $reader
     * @param string $package
     * @param bool $removePages
     * @param bool $isRestore Una versión guardada, que hizo esta tarea: se pone al día antes de comprobarla
     * @return array{result:string,problems:array<int,Problem>,changes:Changes|null,importer:SiteImporter|null}
     */
    private function inspect(PackageReader $reader, string $package, bool $removePages, bool $isRestore): array
    {
        $problem = $reader->open($package);
        self::step('opened');
        $problem ??= SiteImporter::manifestProblem($reader->folder());
        if ($problem !== null) {
            return ['result' => self::RESULT_REJECTED, 'problems' => [$problem], 'changes' => null, 'importer' => null];
        }
        $folder = $reader->folder();
        $other = $isRestore ? null : $this->otherSiteProblem($folder);
        if ($other !== null) {
            return ['result' => self::RESULT_REJECTED, 'problems' => [$other], 'changes' => null, 'importer' => null];
        }
        if ($isRestore) {
            $this->bringUpToDate($folder);
        }
        $importer = $this->importer($folder);
        $problems = SiteImporter::withoutLostPageWarnings($importer->check());
        if ($isRestore) {
            //Los arreglos de siempre son para el diseñador que entrega, no para quien vuelve atrás.
            $problems = array_map(fn (array $p): array => $p['level'] === 'error' ? ['fix' => self::RESTORE_FIX] + $p : $p, $problems);
        }
        $lost = $importer->lostPages();
        if ($lost !== [] && !$removePages) {
            $files = implode(', ', array_map(fn (string $page): string => DesignerKit::SITE_DIRECTORY . '/' . PublicSite::pagePath($page), $lost));
            array_unshift($problems, self::problem('', "Faltan páginas que están en el sitio: {$files}.", 'Devuélvelas al paquete o, si sobran, súbelo desde el panel con la casilla de quitarlas.'));
        }
        if (self::hasErrors($problems)) {
            return ['result' => self::RESULT_REJECTED, 'problems' => $problems, 'changes' => null, 'importer' => null];
        }
        $changes = SiteUpdater::changes($folder, "{$this->viewRoot}/{$this->site}", "{$this->staticsRoot}/{$this->site}");
        $isSame = $changes['added'] === [] && $changes['changed'] === [] && $changes['removed'] === [] && !$this->bringsProjectFiles($folder);
        return ['result' => $isSame ? self::RESULT_UNCHANGED : self::RESULT_PUBLISHED, 'problems' => $problems, 'changes' => self::summary($changes), 'importer' => $importer];
    }

    /**
     * El error de un paquete cuyo pcs.json es de otro sitio; null si es de este o si no lo dice.
     *
     * @param string $folder
     * @return Problem|null
     */
    private function otherSiteProblem(string $folder): ?array
    {
        $name = self::manifestOf("{$folder}/" . PublicSite::MANIFEST)['name'] ?? null;
        return is_string($name) && $name !== '' && $name !== $this->site
            ? self::problem(PublicSite::MANIFEST, 'Este paquete es de otro sitio, «' . PublishInbox::shown($name) . '».', 'Si es el diseño de este, que el diseñador devuelva solo site/ (y DESIGN.md).')
            : null;
    }

    /**
     * @param string $file
     * @return array<mixed>|null null si no está o no se entiende
     */
    private static function manifestOf(string $file): ?array
    {
        $manifest = is_file($file) && !is_link($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($manifest) ? $manifest : null;
    }

    /**
     * Pone al día la copia abierta de una versión guardada con lo que es del proyecto y no del diseño: el contrato de pcs.json y
     * los archivos del proyecto, los de hoy. El zip guardado no se toca, y lo que se compara al importar sigue igual para todos.
     *
     * @param string $folder
     * @return void
     */
    private function bringUpToDate(string $folder): void
    {
        $file = "{$folder}/" . PublicSite::MANIFEST;
        $manifest = self::manifestOf($file);
        $version = $manifest['formatVersion'] ?? null;
        //De un formato que no se conoce no se reescribe nada: lo rechaza la comprobación.
        if ($manifest === null || !is_int($version) || $version > MarkRules::formatVersion()) {
            return;
        }
        $manifest['name'] = (string) $this->site;
        $manifest['formatVersion'] = MarkRules::formatVersion();
        $installed = self::manifestOf("{$this->viewRoot}/{$this->site}/" . PublicSite::MANIFEST);
        if ($installed !== null) {
            $manifest = array_intersect_key($installed, ['served' => 0, 'protected' => 0]) + array_diff_key($manifest, ['served' => 0, 'protected' => 0]);
        }
        SiteImporter::write($file, json_encode($manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n");
        foreach (SiteContract::projectFiles() as $path => $source) {
            if (is_file($source)) {
                SiteImporter::copyFile($source, "{$folder}/" . DesignerKit::SITE_DIRECTORY . "/{$path}");
            }
        }
    }

    /**
     * Si el paquete trae un archivo del proyecto distinto del instalado: SiteUpdater::changes() no los cuenta.
     *
     * @param string $folder
     * @return bool
     */
    private function bringsProjectFiles(string $folder): bool
    {
        $assets = PublicSite::ASSETS_DIRECTORY . '/';
        foreach (array_keys(SiteContract::projectFiles()) as $path) {
            $file = "{$folder}/" . DesignerKit::SITE_DIRECTORY . "/{$path}";
            $installed = str_starts_with($path, $assets) ? "{$this->staticsRoot}/{$this->site}/" . substr($path, strlen($assets)) : '';
            if ($installed !== '' && is_file($file) && (!is_file($installed) || hash_file('sha256', $file) !== hash_file('sha256', $installed))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Guarda el sitio de antes de la primera publicación, si aún no está.
     *
     * @return Problem|null Por qué no se pudo
     */
    private function keepInitial(): ?array
    {
        $kept = $this->state->initialID();
        if ($kept !== null && $this->state->hasPublished()) {
            return null;
        }
        try {
            //Si aún no se publicó nada, el guardado es de un intento que falló: el sitio pudo cambiar después.
            $this->keepInstalled(PublishState::INITIAL, PublishInbox::newId());
            if ($kept !== null) {
                self::removeQuietly($this->state->packagePath(PublishState::INITIAL, $kept));
            }
            return null;
        } catch (\Throwable $e) {
            return self::problem('', 'No se pudo guardar el sitio de ahora, y sin él no se podría volver atrás: no se publica. ' . ucfirst(self::reason($e)) . '.', 'Avisa a quien mantiene el servidor: hay que mirar el espacio libre y los permisos de la carpeta de estado. Después, súbelo otra vez.');
        }
    }

    /**
     * Guarda el sitio instalado como un paquete que SiteImporter acepta y deja igual. SiteExporter no sirve aquí: exige el
     * repositorio y files/design/, que en un servidor no están.
     *
     * @param string $kind
     * @param string $id
     * @return void
     * @throws \Throwable
     */
    private function keepInstalled(string $kind, string $id): void
    {
        $view = "{$this->viewRoot}/{$this->site}";
        $statics = "{$this->staticsRoot}/{$this->site}";
        $site = DesignerKit::SITE_DIRECTORY . '/';
        $files = [PublicSite::MANIFEST => "{$view}/" . PublicSite::MANIFEST];
        if (is_file("{$view}/" . SiteExporter::DESIGN_FILE) && !is_link("{$view}/" . SiteExporter::DESIGN_FILE)) {
            $files[SiteExporter::DESIGN_FILE] = "{$view}/" . SiteExporter::DESIGN_FILE;
        }
        foreach (PublicSite::pageFiles("{$view}/" . PublicSite::PAGES_DIRECTORY, false) as $page) {
            $files[$site . PublicSite::pagePath($page['name'])] = "{$view}/" . PublicSite::PAGES_DIRECTORY . "/{$page['file']}";
        }
        foreach (PublicSite::namesIn("{$view}/" . PublicSite::PARTS_DIRECTORY) as $part) {
            $files[$site . PublicSite::PARTS_DIRECTORY . "/{$part}.html"] = "{$view}/" . PublicSite::PARTS_DIRECTORY . "/{$part}.html";
        }
        foreach (PublicSite::filesIn($statics) as $relative) {
            if (preg_match(DesignerKit::HIDDEN_PATTERN, $relative) !== 1) {
                $files[$site . PublicSite::ASSETS_DIRECTORY . "/{$relative}"] = "{$statics}/{$relative}";
            }
        }
        $target = $this->state->workDirectory() . '/' . PublishInbox::newId() . '.zip';
        try {
            $zip = new \ZipArchive();
            if ($zip->open($target, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('no se pudo crear el .zip');
            }
            foreach ($files as $path => $file) {
                if (!$zip->addFile($file, (string) $path)) {
                    $zip->unchangeAll(); //RETORNO-IGNORADO: el zip a medias se borra abajo
                    throw new \RuntimeException("no se pudo añadir {$path} al .zip");
                }
            }
            if (!$zip->close()) {
                throw new \RuntimeException('no se pudo escribir el .zip');
            }
            $this->state->keep($target, $kind, $id);
        } finally {
            self::removeQuietly($target);
        }
    }

    /**
     * Lo que tenía entre manos una pasada que murió.
     *
     * @param Job $job
     * @param Pass $pass
     * @return void
     * @throws \Throwable
     */
    private function resume(array $job, array &$pass): void
    {
        $known = array_values(array_filter($this->state->entries(), fn (array $entry): bool => $entry['id'] === $job['id']));
        if ($known !== []) {
            $this->state->forget(PublishState::CURRENT_FILE);
            $this->state->cleanWork(null);
            $this->leaveResult($job, $known[0], $pass);
            return;
        }
        if ($job['phase'] === self::PHASE_COPIED) {
            //El espejo sigue en la vigilada: se vuelve a fotografiar. De un zip puede no quedar más que la copia.
            if ($job['kind'] !== self::KIND_MIRROR && !is_file($this->workPackage($job)) && $this->state->kindOf($job['id']) !== null) {
                //Se guardó como rechazado y no quedó constancia: un disco lleno, por ejemplo.
                $this->archive($job, self::RESULT_REJECTED, null, [self::problem('', 'No se pudo terminar por un fallo del servidor.', 'Vuelve a subirlo. Si se repite, avisa a quien mantiene el servidor.')], $pass);
                return;
            }
            if ($job['kind'] === self::KIND_MIRROR || !is_file($this->workPackage($job))) {
                $this->state->forget(PublishState::CURRENT_FILE);
                $this->state->cleanWork(null);
                return;
            }
            //Sin sitio espera donde está, como la cola.
            if ($this->siteProblem() !== null) {
                return;
            }
            //La del diseñador pudo dejar de valer: entonces no hay nada que quitar.
            $box = $job['origin'] === self::ORIGIN_FOLDER ? $this->folder : $this->inbox;
            if ($box === null || self::within($box, fn (): bool => $box->discard($job['path'], $job['seen']), false)) {
                if ($box === $this->inbox) {
                    self::within($box, fn () => $box->discardNote($job['queueID']), false); //RETORNO-IGNORADO: sin su ficha no pasa nada: removeOrphans() la quita
                }
                $this->publish($job, $pass);
            }
            return;
        }
        if ($job['phase'] === self::PHASE_CHECKING) {
            $this->archive($job, self::RESULT_REJECTED, null, [self::problem('', self::TOO_HEAVY_MESSAGE, 'Que el diseñador lo aligere: imágenes y vídeos más ligeros, y ninguna página enorme. Después, súbelo otra vez.')], $pass);
        } elseif ($this->isInstalledWhole() && $this->signature() !== $job['before']) {
            $this->archive($job, self::RESULT_PUBLISHED, $job['changes'], [], $pass);
        } else {
            $this->archive($job, self::RESULT_REJECTED, $job['changes'], $this->cutProblems($job['before']), $pass);
        }
        self::removeQuietly($this->state->workDirectory() . "/{$job['id']}");
        self::removeQuietly($this->state->workDirectory() . "/{$job['id']}.zip");
    }

    /**
     * Cómo quedó el sitio tras una publicación cortada que no llegó a terminar.
     *
     * @param string $before
     * @return array<int,Problem>
     */
    private function cutProblems(string $before): array
    {
        $missing = $this->missingSiteProblems();
        if ($missing !== []) {
            return $missing;
        }
        return [$this->signature() === $before && $this->isInstalledWhole()
            ? self::problem('', 'La publicación se cortó antes de colocar nada: el sitio sigue como estaba.', 'Súbelo otra vez.')
            : self::problem('', 'La publicación se cortó a mitad y el sitio quedó incompleto.', 'Publica otra vez el mismo diseño, o vuelve a una versión anterior.')];
    }

    /**
     * Lo que dice SiteImporter de un sitio que falta, con cómo devolverlo; vacío si no falta.
     *
     * @return array<int,Problem>
     */
    private function missingSiteProblems(): array
    {
        if ($this->site === null || is_dir("{$this->viewRoot}/{$this->site}")) {
            return [];
        }
        try {
            $folder = PackageReader::temporaryDirectory();
        } catch (\Exception) {
            throw new PublishFailure('temporary-not-ready');
        }
        try {
            SiteImporter::ensureDirectory("{$folder}/" . DesignerKit::SITE_DIRECTORY);
            $found = array_values(array_filter($this->importer($folder)->check(), fn (array $p): bool => str_starts_with($p['message'], 'Falta el sitio instalado ')));
        } finally {
            PackageReader::removeTemporary($folder); //RETORNO-IGNORADO: vuelve a intentarse al salir
        }
        return $found !== [] ? $found : [self::problem('', "Falta el sitio instalado «{$this->site}», y no hay un respaldo suyo.", 'Avisa a quien mantiene el servidor: hay que volver a colocarlo.')];
    }

    /**
     * Por qué no hay un sitio en el que publicar; null si lo hay.
     *
     * @return string|null
     */
    private function siteProblem(): ?string
    {
        if ($this->site === null) {
            return "Falta activar un sitio: pon su nombre en \$config['" . PublicSite::CONFIG_KEY . "'], en app/config/config.php. La cola se queda como está.";
        }
        if (is_file("{$this->viewRoot}/{$this->site}/" . PublicSite::MANIFEST)) {
            return null;
        }
        $missing = $this->missingSiteProblems()[0] ?? self::problem('', "El sitio activo, «{$this->site}», no es un sitio importado.", 'Impórtalo con public-site-import.');
        return "{$missing['message']}\n{$missing['fix']}\nLa cola se queda como está.";
    }

    /**
     * Deja constancia de un elemento: su zip, el historial y el resultado junto a lo que subió el diseñador.
     *
     * @param Job $job
     * @param string $result
     * @param Changes|null $changes
     * @param array<int,Problem> $problems
     * @param Pass $pass
     * @return void
     * @throws \Throwable
     */
    private function archive(array $job, string $result, ?array $changes, array $problems, array &$pass): void
    {
        try {
            if ($result === self::RESULT_PUBLISHED) {
                $this->keepInstalled(PublishState::PUBLISHED, $job['id']);
            } elseif ($result === self::RESULT_REJECTED && $job['kind'] === self::KIND_ZIP && is_file($this->workPackage($job))) {
                $this->state->keep($this->workPackage($job), PublishState::REJECTED, $job['id']);
            }
        } catch (\Throwable $e) {
            $problems[] = ['level' => 'aviso'] + self::problem('', ($result === self::RESULT_PUBLISHED ? 'El sitio se publicó, pero esta versión no se pudo guardar: no se podrá volver a ella. ' : 'El .zip rechazado no se pudo guardar. ') . ucfirst(self::reason($e)) . '.', 'Mira el espacio libre del servidor y los permisos de la carpeta de estado.');
        }
        self::step('stored');
        $described = $this->described($job, $result, $changes, $problems);
        $entry = ['id' => $job['id'], 'date' => date('c')] + $described + ['who' => $job['who'], 'restores' => $job['restores'], 'signature' => $result === self::RESULT_PUBLISHED ? $this->installedSignature() : null];
        if ($job['kind'] === self::KIND_MIRROR) {
            //Antes que el historial: si lo de abajo falla, el mismo espejo no se vuelve a procesar cada minuto.
            $this->rememberMirror($job, $result !== self::RESULT_REJECTED);
        }
        $pass['items'][] = $described;
        $pass['ok'] = $pass['ok'] && $result !== self::RESULT_REJECTED;
        $this->state->add($entry);
        self::step('archived');
        $this->state->forget(PublishState::CURRENT_FILE);
        $this->leaveResult($job, $entry, $pass);
    }

    /**
     * El resultado, junto a lo que subió el diseñador; lo del panel se lee en el panel.
     *
     * @param Job $job
     * @param Entry $entry
     * @param Pass $pass
     * @return void
     */
    private function leaveResult(array $job, array $entry, array &$pass): void
    {
        $folder = $job['origin'] === self::ORIGIN_FOLDER ? $this->folder : null;
        $this->isDelivered = $this->isDelivered || $folder !== null;
        if ($folder !== null && !self::within($folder, fn (): bool => $folder->putResult($job['kind'] === self::KIND_ZIP ? basename($job['path']) : null, self::resultText($entry)), false)) {
            $pass['notes'][] = PublishNotice::make('result-not-left', $job['name']);
        }
    }

    /**
     * Lo que se dice de un elemento, igual en el historial, en la terminal y en el resultado: sin rutas del servidor y con tope.
     *
     * @param Job|Item $job
     * @param string $result
     * @param Changes|null $changes
     * @param array<int,Problem> $problems
     * @return Described
     */
    private function described(array $job, string $result, ?array $changes, array $problems): array
    {
        //En el espejo pcs.json y DESIGN.md no se pueden traer, y las páginas quitadas ya van en los cambios: avisarlo es ruido.
        $problems = array_values(array_filter($problems, fn (array $p): bool => $p['level'] === 'error' || !(($job['kind'] === self::KIND_MIRROR && str_starts_with($p['message'], 'El paquete no trae ')) || str_contains($p['message'], '(remove-pages=yes)'))));
        //Los errores, primero: si no caben todos, los que faltan son avisos.
        usort($problems, fn (array $one, array $other): int => ($one['level'] === 'error' ? 0 : 1) <=> ($other['level'] === 'error' ? 0 : 1));
        $shown = array_map(function (array $problem) use ($job): array {
            $problem = $this->paths->cleanProblem($problem);
            if (in_array($problem['file'], ["{$job['id']}.zip", self::CHECK_PACKAGE], true)) {
                //Se abrió la copia: quien lo subió conoce su nombre, no el nuestro.
                $problem['file'] = $job['name'];
            }
            foreach (['file' => 300, 'message' => 1000, 'fix' => 2000] as $field => $length) {
                $problem[$field] = mb_substr($problem[$field], 0, $length);
            }
            return $problem;
        }, array_slice($problems, 0, self::LISTED));
        $bytes = 0;
        foreach ($shown as $index => $problem) {
            $bytes += strlen($problem['file'] . $problem['message'] . $problem['fix']);
            if ($index > 0 && $bytes > self::PROBLEM_BYTES) {
                $shown = array_slice($shown, 0, $index);
                break;
            }
        }
        return ['id' => $job['id'], 'kind' => $job['kind'], 'name' => $job['name'], 'origin' => $job['origin'], 'result' => $result, 'changes' => $changes, 'problems' => $shown, 'moreProblems' => count($problems) - count($shown)];
    }

    /**
     * El resultado para el diseñador.
     *
     * @param Entry $entry
     * @return string
     */
    private static function resultText(array $entry): string
    {
        $lines = [match ($entry['result']) {
            self::RESULT_PUBLISHED => 'PUBLICADO',
            self::RESULT_UNCHANGED => 'SIN CAMBIOS: es igual que el sitio publicado',
            default => 'NO SE HA PUBLICADO',
        }, '', "Qué se recibió: {$entry['name']}", 'Cuándo: ' . date('d/m/Y H:i:s', (int) strtotime($entry['date']))];
        $changes = $entry['changes'];
        if ($changes !== null && array_sum($changes['counts']) > 0) {
            $lines[] = '';
            $lines[] = $entry['result'] === self::RESULT_PUBLISHED ? 'Qué cambió' : 'Qué habría cambiado';
            foreach (['added' => 'Nuevos', 'changed' => 'Cambiados', 'removed' => 'Quitados'] as $list => $title) {
                if ($changes['counts'][$list] > 0) {
                    $lines[] = "  {$title} ({$changes['counts'][$list]}):";
                    foreach ($changes[$list] as $file) {
                        $lines[] = "    {$file}";
                    }
                    if ($changes['counts'][$list] > count($changes[$list])) {
                        $lines[] = '    … y ' . ($changes['counts'][$list] - count($changes[$list])) . ' más';
                    }
                }
            }
        }
        foreach (['error' => 'Qué hay que arreglar', 'aviso' => 'Avisos (no impiden publicar)'] as $level => $title) {
            $problems = array_values(array_filter($entry['problems'], fn (array $p): bool => $p['level'] === $level));
            if ($problems === []) {
                continue;
            }
            $lines[] = '';
            $lines[] = $title;
            foreach ($problems as $index => $problem) {
                $where = $problem['file'] . ($problem['line'] > 0 ? ", línea {$problem['line']}" : '');
                $lines[] = '  ' . ($index + 1) . '. ' . ($where !== '' ? "{$where}: " : '') . $problem['message'];
                if ($problem['fix'] !== '') {
                    $lines[] = '     Cómo se arregla: ' . str_replace("\n", "\n     ", $problem['fix']);
                }
            }
        }
        if ($entry['moreProblems'] > 0) {
            $lines[] = '';
            $lines[] = "Y {$entry['moreProblems']} más: arregla estos y vuelve a subirlo.";
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * check=yes: lo que haría con cada elemento. Trabaja en la carpeta temporal del sistema: ni crea ni toca nada de la publicación.
     *
     * @return Pass
     */
    private function checkInbox(): array
    {
        $pass = self::pass(self::STATUS_DONE, true, '');
        $cannotWrite = $this->state->writeProblem();
        $refusal = $this->inbox->writeProblem() ?? $this->inbox->openProblem();
        $pass['notes'] = array_values(array_filter([$cannotWrite !== null ? PublishNotice::make('text', $cannotWrite) : null, $refusal, $this->folderProblem]));
        if ($pass['notes'] !== []) {
            $pass['ok'] = false;
        }
        if ($cannotWrite !== null || $refusal !== null) {
            //La pasada no llegaría a la cola: decir «se publicaría» de algo sería mentira.
            return $pass;
        }
        $problem = $this->siteProblem();
        if ($problem !== null) {
            return ['status' => self::STATUS_NO_SITE, 'ok' => false, 'message' => $problem] + $pass;
        }
        $current = $this->currentJob();
        if ($current !== null) {
            $pass['notes'][] = PublishNotice::make('text', "Una pasada tiene «{$current['name']}» entre manos, o murió con él: la siguiente lo resuelve.");
        }
        $limits = self::limits();
        foreach ($this->items() as $item) {
            if ($item['readyIn'] > 0) {
                $pass['waiting'][] = self::queued($item, false);
                continue;
            }
            $work = PackageReader::temporaryDirectory();
            $reader = new PackageReader(null, $limits['max_files'], $limits['max_bytes']);
            $guard = null;
            try {
                $package = $work;
                $problem = null;
                if ($item['kind'] === self::KIND_MIRROR) {
                    $box = $this->boxOf($item['origin']);
                    $copy = self::within($box, fn (): array => $box->copyMirror("{$work}/" . DesignerKit::SITE_DIRECTORY, $item['key'], $limits['max_files'], $limits['max_bytes']));
                    $problem = $copy['status'] === '' ? self::problem($copy['file'], $copy['message'], $copy['fix']) : null;
                } elseif ($item['kind'] === self::KIND_RESTORE) {
                    $source = $this->isRestorable((string) $item['restores']) ? $this->packageOf((string) $item['restores']) : null;
                    $package = (string) $source;
                    $copy = ['status' => PublishInbox::COPIED];
                    $problem = $source === null ? self::problem('', 'Esa versión no está en el historial, o su .zip ya no se guarda.', 'Elige otra versión en el historial.') : null;
                } else {
                    $package = "{$work}/" . self::CHECK_PACKAGE;
                    $box = $this->boxOf($item['origin']);
                    $copy = self::within($box, fn (): array => $box->copyFile($item['path'], $package, $limits['max_upload']));
                    $problem = $copy['status'] === '' ? self::problem($item['name'], $copy['message'], $copy['fix']) : null;
                }
                if ($copy['status'] === PublishInbox::MOVED) {
                    $pass['waiting'][] = self::queued($item, false);
                    continue;
                }
                $guard = new CheckLimits();
                $checked = $problem === null ? $this->inspect($reader, $package, $item['removePages'], $item['kind'] === self::KIND_RESTORE) : ['result' => self::RESULT_REJECTED, 'problems' => [$problem], 'changes' => null];
                $pass['items'][] = $this->described($item, $checked['result'], $checked['changes'], $checked['problems']);
                $pass['ok'] = $pass['ok'] && $checked['result'] !== self::RESULT_REJECTED;
                unset($checked);
            } catch (\Throwable $e) {
                $pass['items'][] = $this->described($item, self::RESULT_REJECTED, null, [self::problem('', 'No se pudo comprobar: ' . self::reason($e) . '.', '')]);
                $pass['ok'] = false;
            } finally {
                //lift() suelta también la memoria del analizador antes del siguiente.
                $guard?->lift();
                $guard?->restore();
                $reader->close(); //RETORNO-IGNORADO: vuelve a intentarse al salir
                PackageReader::removeTemporary($work); //RETORNO-IGNORADO: ídem
            }
        }
        $this->noteFolders($pass, false);
        return $pass;
    }

    /**
     * Lo que espera en las dos carpetas, por antigüedad. Solo en la terminal.
     *
     * @return array<int,Item>
     */
    private function items(): array
    {
        $items = [...$this->inboxItems(), ...$this->folderItems()];
        usort($items, fn (array $one, array $other): int => [$one['since'], $one['id']] <=> [$other['since'], $other['id']]);
        return $items;
    }

    /**
     * @return array<int,Item>
     */
    private function inboxItems(): array
    {
        return self::within($this->inbox, fn (): array => $this->inbox->items(self::limits()['max_files'], null), []);
    }

    /**
     * @return array<int,Item>
     */
    private function folderItems(): array
    {
        $folder = $this->folder;
        if ($folder === null) {
            return [];
        }
        //Que no se pueda entrar no es una cola vacía: se dice.
        if (!$folder->enter()) {
            $this->folder = null;
            $this->folderProblem = PublishNotice::make('folder-changed', PublishSettings::sftpDirectory());
            return [];
        }
        try {
            $done = $this->state->read(PublishState::MIRROR_FILE)['key'] ?? null;
            return $folder->items(self::limits()['max_files'], is_string($done) ? $done : null);
        } finally {
            $folder->leave();
        }
    }

    /**
     * Hace algo dentro de una carpeta (PublishInbox::enter()). La web no cambia de carpeta: solo mira la suya.
     *
     * @template T
     * @param PublishInbox $box
     * @param callable(): T $do
     * @param T|null $otherwise Lo que vale si no se puede entrar; sin él, es un error
     * @return T
     * @throws \RuntimeException
     */
    private static function within(PublishInbox $box, callable $do, mixed $otherwise = null): mixed
    {
        if (\PHP_SAPI !== 'cli') {
            return $do(); //@pcsphp-llama \PiecesPHP\PublicSite\PublishInbox::items, \PiecesPHP\PublicSite\PublishInbox::ignored, \PiecesPHP\PublicSite\PublishInbox::copyMirror, \PiecesPHP\PublicSite\PublishInbox::copyFile, \PiecesPHP\PublicSite\PublishInbox::discard, \PiecesPHP\PublicSite\PublishInbox::discardNote, \PiecesPHP\PublicSite\PublishInbox::putResult, \PiecesPHP\PublicSite\PublishInbox::putNotice, \PiecesPHP\PublicSite\PublishInbox::discardNotice, \PiecesPHP\PublicSite\PublishInbox::removeOrphans, \PiecesPHP\PublicSite\SitePublisher::receive
        }
        if (!$box->enter()) {
            return $otherwise ?? throw new PublishFailure('not-entered');
        }
        try {
            return $do(); //@pcsphp-llama \PiecesPHP\PublicSite\PublishInbox::items, \PiecesPHP\PublicSite\PublishInbox::ignored, \PiecesPHP\PublicSite\PublishInbox::copyMirror, \PiecesPHP\PublicSite\PublishInbox::copyFile, \PiecesPHP\PublicSite\PublishInbox::discard, \PiecesPHP\PublicSite\PublishInbox::discardNote, \PiecesPHP\PublicSite\PublishInbox::putResult, \PiecesPHP\PublicSite\PublishInbox::putNotice, \PiecesPHP\PublicSite\PublishInbox::discardNotice, \PiecesPHP\PublicSite\PublishInbox::removeOrphans, \PiecesPHP\PublicSite\SitePublisher::receive
        } finally {
            $box->leave();
        }
    }

    /**
     * La carpeta de la que vino un elemento.
     *
     * @param string $origin
     * @return PublishInbox
     * @throws \RuntimeException
     */
    private function boxOf(string $origin): PublishInbox
    {
        return $origin === self::ORIGIN_FOLDER ? ($this->folder ?? throw new PublishFailure('folder-lost')) : $this->inbox;
    }

    /**
     * Mira si la carpeta del diseñador vale. Solo en la terminal: puede quedar fuera de lo que alcanza la web.
     *
     * @return void
     */
    private function openFolder(): void
    {
        $this->folder = null;
        $this->folderProblem = PublishSettings::sftpProblem();
        $directory = PublishSettings::sftpDirectory();
        if ($directory === '' || $this->folderProblem !== null) {
            return;
        }
        $folder = new PublishInbox($directory, true);
        $this->folderProblem = $folder->writeProblem() ?? $folder->openProblem();
        $this->folder = $this->folderProblem === null ? $folder : null;
    }

    /**
     * @param Pass $pass
     * @return void
     */
    private function noteFolder(array &$pass): void
    {
        if ($this->folderProblem !== null && !in_array($this->folderProblem->toArray(), array_map(fn (PublishNotice $notice): array => $notice->toArray(), $pass['notes']), true)) {
            $pass['ok'] = false;
            $pass['notes'][] = $this->folderProblem;
        }
    }

    /**
     * Lo que se vio al mirar las dos carpetas y no es un elemento de la cola. Igual en la pasada y en check=yes.
     *
     * @param Pass $pass
     * @param bool $isTold Si se le puede dejar dicho al diseñador
     * @return void
     * @throws \RuntimeException
     */
    private function noteFolders(array &$pass, bool $isTold): void
    {
        $this->noteFolder($pass);
        $this->noteIgnored($pass, $isTold);
        if ($this->inbox->strays() > 0) {
            $pass['notes'][] = PublishNotice::make('strays', (string) $this->inbox->strays());
        }
        if ($this->inbox->isCrowded() || $this->folder?->isCrowded() === true) {
            $pass['ok'] = false;
            $pass['notes'][] = PublishNotice::make('crowded');
        }
    }

    /**
     * Lo que subió el diseñador y no se recoge. Se le dice una vez por cambio, y al panel mientras siga ahí. Si de su carpeta se acaba de
     * recoger algo, lo que queda es lo que acompañaba a la entrega: el aviso se quita y no se dice en ningún sitio, hasta que cambie.
     *
     * @param Pass $pass
     * @param bool $isTold Si se le puede dejar dicho: no con check=yes
     * @return void
     * @throws \RuntimeException
     */
    private function noteIgnored(array &$pass, bool $isTold): void
    {
        $folder = $this->folder;
        if ($folder === null) {
            return;
        }
        $ignored = self::within($folder, fn (): array => $folder->ignored(self::limits()['max_files']) ?? [], []);
        $told = $this->told();
        if ($ignored === [] || $this->isDelivered) {
            if ($isTold) {
                $this->remember($folder, $told['notice'], $ignored['key'] ?? '', null);
            }
            return;
        }
        $isNew = $ignored['key'] !== $told['key'];
        //Dejar el aviso mueve la fecha de la carpeta: lo ya dicho no vuelve a esperar su minuto.
        if ($isNew ? $ignored['readyIn'] > 0 : $told['notice'] === null) {
            return;
        }
        $names = implode(', ', $ignored['names']);
        $pass['notes'][] = $ignored['hasSite'] ? PublishNotice::make('ignored-site') : PublishNotice::make('ignored', $ignored['more'] > 0 ? PublishNotice::make('and-more', $names, (string) $ignored['more']) : $names);
        if (!$isNew || !$isTold) {
            return;
        }
        $text = "ESTO NO SE HA RECOGIDO\n\nQué hay: {$names}" . ($ignored['more'] > 0 ? " y {$ignored['more']} más" : '') . "\nPor qué: de esta carpeta se recogen los .zip, y las páginas .html sueltas con sus carpetas. Aquí no hay ni lo uno ni lo otro.\nCuándo: " . date('d/m/Y H:i:s') . "\n\nCómo se arregla: " . ($ignored['hasSite'] ? 'Sube el contenido de site/, no la carpeta.' : 'Sube el .zip del paquete, o el contenido de tu carpeta site/ (index.html, parts/, assets/…) directamente aquí.') . "\n";
        $notice = self::within($folder, fn (): array => $folder->putNotice($text) ?? [], []);
        if ($notice === []) {
            $pass['notes'][] = PublishNotice::make('ignored-not-told');
            return;
        }
        $this->remember($folder, null, $ignored['key'], $notice);
    }

    /**
     * Anota lo que ya se le dijo al diseñador, y quita antes el aviso que se le dejó. Solo escribe si cambió.
     *
     * @param PublishInbox $folder
     * @param array<string,int>|null $old El aviso que se quita
     * @param string $key
     * @param array<string,int>|null $notice El que queda
     * @return void
     * @throws \RuntimeException
     */
    private function remember(PublishInbox $folder, ?array $old, string $key, ?array $notice): void
    {
        //El que no se deja quitar se sigue recordando: se intenta en la pasada siguiente.
        $kept = $old !== null && !self::within($folder, fn (): bool => $folder->discardNotice($old), false) ? $old : $notice;
        $last = $this->state->read(PublishState::FOLDER_FILE) ?? [];
        $data = ['told' => ['key' => $key, 'notice' => $kept]] + $last;
        if ($data !== $last) {
            $this->state->write(PublishState::FOLDER_FILE, $data);
        }
    }

    /**
     * Lo último que se le dijo al diseñador que no se recoge: la clave de lo que había y la identidad del aviso que se le dejó, null si
     * ninguno. Lo de otra carpeta no cuenta: con su identidad se podría borrar aquí un archivo ajeno.
     *
     * @return array{key:string,notice:array<string,int>|null}
     */
    private function told(): array
    {
        $last = $this->state->read(PublishState::FOLDER_FILE);
        $told = ($last['directory'] ?? null) === PublishSettings::sftpDirectory() ? ($last['told'] ?? null) : null;
        if (!is_array($told) || !is_string($told['key'] ?? null)) {
            return ['key' => '', 'notice' => null];
        }
        $notice = [];
        foreach (is_array($told['notice'] ?? null) ? $told['notice'] : [] as $field => $value) {
            if (is_int($value)) {
                $notice[(string) $field] = $value;
            }
        }
        return ['key' => $told['key'], 'notice' => $notice !== [] ? $notice : null];
    }

    /**
     * Deja en la carpeta de estado lo que espera en la del diseñador, para el panel. Solo escribe si cambió.
     *
     * @return void
     * @throws \RuntimeException
     */
    private function shareFolder(): void
    {
        $directory = PublishSettings::sftpDirectory();
        $waiting = array_map(fn (array $item): array => array_intersect_key($item, ['id' => 0, 'kind' => 0, 'name' => 0, 'since' => 0]), $this->folderItems());
        $problem = $this->folderProblem ?? ($this->folder?->isCrowded() === true ? PublishNotice::make('crowded') : null);
        $data = ['told' => $this->told(), 'directory' => $directory, 'problem' => $problem?->toArray(), 'waiting' => $waiting];
        $last = $this->state->read(PublishState::FOLDER_FILE);
        if ($directory === '') {
            if ($last !== null) {
                $this->state->forget(PublishState::FOLDER_FILE);
            }
        } elseif ($last !== $data) {
            $this->state->write(PublishState::FOLDER_FILE, $data);
        }
    }

    /**
     * Lo que dejó shareFolder(), si es de la carpeta configurada ahora.
     *
     * @return array{directory:string,problem:PublishNotice|null,waiting:array<int,Queued>}|null
     */
    private function folderState(): ?array
    {
        $directory = PublishSettings::sftpDirectory();
        $data = $directory !== '' ? $this->state->read(PublishState::FOLDER_FILE) : null;
        if ($data === null || ($data['directory'] ?? null) !== $directory || !is_array($data['waiting'] ?? null)) {
            return null;
        }
        $waiting = [];
        foreach ($data['waiting'] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && is_string($item['kind'] ?? null) && is_string($item['name'] ?? null) && is_int($item['since'] ?? null)) {
                $left = PublishInbox::STABLE_SECONDS - (PublishInbox::now() - $item['since']);
                $waiting[] = ['id' => $item['id'], 'kind' => $item['kind'], 'name' => $item['name'], 'origin' => self::ORIGIN_FOLDER, 'since' => $item['since'], 'readyIn' => min(PublishInbox::STABLE_SECONDS, max(0, $left)), 'running' => false, 'who' => null, 'restores' => null];
            }
        }
        return ['directory' => $directory, 'problem' => isset($data['problem']) ? PublishNotice::fromStored($data['problem']) : null, 'waiting' => $waiting];
    }

    /**
     * La nota de lo que está en curso; null si no hay o no tiene su forma.
     *
     * @return Job|null
     */
    private function currentJob(): ?array
    {
        $raw = $this->state->read(PublishState::CURRENT_FILE);
        if ($raw === null) {
            return null;
        }
        $texts = [];
        foreach (['id', 'queueID', 'kind', 'name', 'origin', 'path', 'phase', 'key', 'fingerprint', 'before'] as $field) {
            if (!is_string($raw[$field] ?? null)) {
                return null;
            }
            $texts[$field] = $raw[$field];
        }
        //Los dos van en rutas que se borran.
        if (preg_match(PublishInbox::ID_PATTERN, $texts['id']) !== 1 || preg_match(PublishInbox::ID_PATTERN, $texts['queueID']) !== 1 || !is_int($raw['since'] ?? null) || !is_int($raw['started'] ?? null) || !is_array($raw['seen'] ?? null)) {
            return null;
        }
        $seen = [];
        foreach ($raw['seen'] as $field => $value) {
            $seen[(string) $field] = is_int($value) ? $value : 0;
        }
        return ['id' => $texts['id'], 'kind' => $texts['kind'], 'name' => $texts['name'], 'origin' => $texts['origin'], 'since' => $raw['since'], 'readyIn' => 0, 'who' => PublishState::validWho($raw['who'] ?? null), 'restores' => is_string($raw['restores'] ?? null) ? $raw['restores'] : null, 'path' => $texts['path'], 'removePages' => ($raw['removePages'] ?? false) === true, 'key' => $texts['key'], 'queueID' => $texts['queueID'], 'phase' => $texts['phase'], 'fingerprint' => $texts['fingerprint'], 'seen' => $seen, 'started' => $raw['started'], 'before' => $texts['before'], 'changes' => PublishState::validChanges($raw['changes'] ?? null)];
    }

    /**
     * @param Item|Job $item
     * @param bool $isRunning
     * @return Queued
     */
    private static function queued(array $item, bool $isRunning): array
    {
        return ['id' => $item['id'], 'kind' => $item['kind'], 'name' => $item['name'], 'origin' => $item['origin'], 'since' => $isRunning ? ($item['started'] ?? $item['since']) : $item['since'], 'readyIn' => $isRunning ? 0 : $item['readyIn'], 'running' => $isRunning, 'who' => $item['who'], 'restores' => $item['restores']];
    }

    /**
     * @param string $id
     * @return bool
     */
    private function isRestorable(string $id): bool
    {
        foreach ($this->history() as $entry) {
            if ($entry['id'] === $id) {
                return $entry['restorable'];
            }
        }
        return false;
    }

    /**
     * Por qué no se puede dejar nada más en la cola; null si se puede. Crea la vigilada si falta.
     *
     * @return PublishNotice|null
     */
    private function queueProblem(): ?PublishNotice
    {
        if (!self::isEnabled()) {
            return PublishNotice::make('off');
        }
        $problem = $this->inboxNotice();
        if ($problem !== null) {
            return $problem;
        }
        if (!$this->inbox->ensure()) {
            return PublishNotice::make('inbox-not-created');
        }
        return count($this->pending()) >= self::limits()['pending'] ? PublishNotice::make('queue-full') : null;
    }

    /**
     * @param PublishNotice $problem
     * @return array{ok:bool,id:string|null,message:string}
     */
    private static function notQueued(PublishNotice $problem): array
    {
        return ['ok' => false, 'id' => null, 'message' => $problem->translated()];
    }

    /**
     * @param string $id
     * @return array{ok:bool,id:string|null,message:string}
     */
    private static function inQueue(string $id): array
    {
        return ['ok' => true, 'id' => $id, 'message' => PublishNotice::make('queued')->translated()];
    }

    /**
     * El motivo de un fallo, para meterlo en un aviso: el nuestro se traduce; el de otra pieza va citado, sin rutas del servidor.
     *
     * @param \Throwable $e
     * @return PublishNotice
     */
    private function why(\Throwable $e): PublishNotice
    {
        return $e instanceof PublishFailure ? $e->notice : PublishNotice::make('unexpected', $this->paths->clean(self::reason($e)));
    }

    /**
     * @param string $status
     * @param bool $ok
     * @param string $message
     * @return Pass
     */
    private static function pass(string $status, bool $ok, string $message): array
    {
        return ['status' => $status, 'ok' => $ok, 'message' => $message, 'items' => [], 'waiting' => [], 'notes' => []];
    }

    /**
     * @param Job $job
     * @return string El .zip o la carpeta de un elemento en la de trabajo
     */
    private function workPackage(array $job): string
    {
        return $this->state->workDirectory() . "/{$job['id']}" . ($job['kind'] === self::KIND_MIRROR ? '' : '.zip');
    }

    /**
     * @param string $folder
     * @return SiteImporter
     */
    private function importer(string $folder): SiteImporter
    {
        return new SiteImporter($folder, (string) $this->site, $this->viewRoot, $this->staticsRoot, $this->backupRoot, null, $this->cacheRoot);
    }

    /**
     * Anota el espejo ya procesado. Uno rechazado se guarda sin huella: subirlo otra vez igual, que es lo que pide un fallo del
     * servidor, lo vuelve a comprobar; mientras nadie lo toque, la clave impide rechazarlo cada minuto.
     *
     * @param Job $job
     * @param bool $isGood
     * @return void
     * @throws \RuntimeException
     */
    private function rememberMirror(array $job, bool $isGood): void
    {
        $this->state->write(PublishState::MIRROR_FILE, ['key' => $job['key'], 'fingerprint' => $isGood ? $job['fingerprint'] : '', 'moved' => 0]);
    }

    /**
     * Qué sitio hay instalado: cambia con cualquier colocación que cambie algo.
     *
     * @return string
     */
    private function signature(): string
    {
        $signature = '';
        foreach ([PublicSite::MANIFEST, SiteExporter::DESIGN_FILE] as $name) {
            $file = "{$this->viewRoot}/{$this->site}/{$name}";
            $signature .= is_file($file) ? hash_file('sha256', $file) : '-';
        }
        return $signature;
    }

    /**
     * Si los estáticos instalados son los de su pcs.json: las páginas y los estáticos se colocan con dos cambios de nombre.
     *
     * @return bool
     */
    private function isInstalledWhole(): bool
    {
        $file = "{$this->viewRoot}/{$this->site}/" . PublicSite::MANIFEST;
        $manifest = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
            return false;
        }
        $assets = DesignerKit::SITE_DIRECTORY . '/' . PublicSite::ASSETS_DIRECTORY . '/';
        foreach ($manifest['files'] as $path => $hash) {
            $installed = "{$this->staticsRoot}/{$this->site}/" . substr((string) $path, strlen($assets));
            if (str_starts_with((string) $path, $assets) && (!is_file($installed) || hash_file('sha256', $installed) !== $hash)) {
                return false;
            }
        }
        return true;
    }

    /**
     * La huella de una carpeta propia: sus rutas y sus contenidos.
     *
     * @param string $directory
     * @return string
     */
    private static function fingerprint(string $directory): string
    {
        $hash = hash_init('sha256');
        foreach (PublicSite::filesIn($directory) as $relative) {
            hash_update($hash, "{$relative}\0" . hash_file('sha256', "{$directory}/{$relative}") . "\n"); //RETORNO-IGNORADO: siempre true
        }
        return hash_final($hash);
    }

    /**
     * @param array{first:bool,added:string[],changed:string[],removed:string[],pages:string[],allPages:bool,total:int} $changes
     * @return Changes
     */
    private static function summary(array $changes): array
    {
        return ['first' => $changes['first'], 'added' => self::listed($changes['added']), 'changed' => self::listed($changes['changed']), 'removed' => self::listed($changes['removed']), 'counts' => ['added' => count($changes['added']), 'changed' => count($changes['changed']), 'removed' => count($changes['removed'])]];
    }

    /**
     * @param string[] $files
     * @return string[]
     */
    private static function listed(array $files): array
    {
        return array_map(MarkRules::printable(...), array_slice($files, 0, self::LISTED));
    }

    /**
     * @param \Throwable $e
     * @return string
     */
    private static function reason(\Throwable $e): string
    {
        return rtrim(MarkRules::printable($e->getMessage()), '.');
    }

    /**
     * @param array<int,Problem> $problems
     * @return bool
     */
    private static function hasErrors(array $problems): bool
    {
        return in_array('error', array_column($problems, 'level'), true);
    }

    /**
     * @param string $file
     * @param string $message
     * @param string $fix
     * @return Problem
     */
    private static function problem(string $file, string $message, string $fix): array
    {
        return ['level' => 'error', 'file' => $file, 'line' => 0, 'message' => MarkRules::printable($message), 'fix' => $fix];
    }

    /**
     * @param string $step
     * @return void
     */
    private static function step(string $step): void
    {
        self::$stepForTesting?->__invoke($step);
    }

    /**
     * Borra algo de la carpeta de trabajo: lo que se resista lo borra la pasada siguiente.
     *
     * @param string $path
     * @return void
     */
    private static function removeQuietly(string $path): void
    {
        try {
            if (is_dir($path) && !is_link($path)) {
                SiteImporter::removeTree($path); //RETORNO-IGNORADO: ídem
            } elseif (is_file($path) || is_link($path)) {
                //RETORNO-IGNORADO: lo que quede lo borra la pasada siguiente
                unlink($path);
            }
        } catch (\Throwable) {
            return;
        }
    }
}
