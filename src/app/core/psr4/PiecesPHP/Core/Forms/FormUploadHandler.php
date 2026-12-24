<?php

/**
 * FormUploadHandler.php
 */

namespace PiecesPHP\Core\Forms;

use PiecesPHP\Core\Database\EntityMapperExtensible;
use PiecesPHP\Core\Statics\ProtectedUploads;

/**
 * FormUploadHandler - La subida de un campo de formulario a la carpeta de su registro (ADR 0068).
 *
 * Valida el archivo, lo guarda en `<subidas del módulo>/<carpeta del registro>` y borra el anterior, pero solo si está
 * dentro de las subidas del módulo. Devuelve la ruta relativa que se guarda, o cadena vacía si no llegó archivo.
 * Cada módulo la usa desde su `handlerUpload()`, que pone su política: el modo, los tipos por omisión y la conversión
 * de FormUploadRejectedException en su SafeException.
 *
 * Con deferred(), nada de lo que había se borra hasta commit(), y revert() lo deja todo como estaba: para un formulario
 * con varios archivos, o cuando guardar la fila puede fallar después de subir. El orden: check() de cada campo y, dentro de
 * store(), la fila bloqueada (FOR UPDATE) y releída, upload() de cada campo y guardar. store() abre la transacción y llama
 * a commit() o a revert().
 *
 * @package     PiecesPHP\Core\Forms
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
final class FormUploadHandler
{
    /**
     * Un archivo por campo, que nace privado (ProtectedUploads::moveUploadedToPrivate).
     */
    const MODE_PRIVATE = 'private';
    /**
     * Un archivo por campo, público (FileUpload::moveTo).
     */
    const MODE_PUBLIC = 'public';
    /**
     * Un archivo por campo, privado, leído con UploadedFileAdapter (admite el campo anidado, `campo[0]`).
     */
    const MODE_PRIVATE_MULTIPLE = 'private-multiple';

    /**
     * @var string
     */
    private $uploadDir;
    /**
     * @var string
     */
    private $uploadDirURL;
    /**
     * @var string
     */
    private $mode;
    /**
     * Lo hecho desde deferred(), que commit() cierra y revert() deshace; null, cada subida es definitiva al momento.
     *
     * `created` son rutas públicas, y se anotan ANTES de mover: lo que falle a medias también se retira.
     *
     * @var array{created: list<string>, aside: list<array{0: string, 1: string}>, replaced: list<string>, directories: list<string>}|null
     */
    private $pending = null;

    /**
     * En qué punto está store(): solo mientras se guarda, antes de confirmar la base, se sabe que hay que deshacer.
     *
     * @var string
     */
    private $phase = self::PHASE_IDLE;
    /**
     * Los que están dentro de store(), el más interno al final: current() da ese. La referencia es fuerte a propósito: con un
     * exit(), el de fuera ya no la tendría en ninguna variable cuando corre el cierre.
     *
     * @var list<self>
     */
    private static $storing = [];
    /**
     * @var bool
     */
    private static $shutdownRegistered = false;

    const PHASE_IDLE = 'idle';
    const PHASE_STORING = 'storing';
    const PHASE_COMMITTING = 'committing';

    const NOTHING_PENDING = ['created' => [], 'aside' => [], 'replaced' => [], 'directories' => []];

    /**
     * @param string $uploadDir Ruta en disco de las subidas del módulo
     * @param string $uploadDirURL Su URL relativa a la base
     * @param string $mode Una de las constantes MODE_*
     * @throws \InvalidArgumentException
     */
    public function __construct(string $uploadDir, string $uploadDirURL, string $mode)
    {
        if (!in_array($mode, [self::MODE_PRIVATE, self::MODE_PUBLIC, self::MODE_PRIVATE_MULTIPLE], true)) {
            throw new \InvalidArgumentException("Modo de subida desconocido: {$mode}");
        }
        $this->uploadDir = $uploadDir;
        $this->uploadDirURL = $uploadDirURL;
        $this->mode = $mode;
    }

    /**
     * Las subidas de un módulo, con su carpeta dentro de `upload_dir`: las mismas rutas que calcula su controlador.
     *
     * @param string $moduleDir La carpeta del módulo (su UPLOAD_DIR)
     * @param string $mode Una de las constantes MODE_*
     * @return static
     * @throws \InvalidArgumentException
     */
    public static function forModule(string $moduleDir, string $mode): self
    {
        return new self(
            append_to_path_system(get_config('upload_dir'), $moduleDir),
            str_replace(base_url(), '', append_to_url(get_config('upload_dir_url'), $moduleDir)),
            $mode
        );
    }

    /**
     * El de las subidas del módulo que está guardando con store(), para que lo que se suba dentro quede en su cuenta; fuera
     * de store(), uno nuevo, que sustituye al momento. Con un store() dentro de otro, solo conoce el más interno.
     *
     * @param string $moduleDir
     * @param string $mode
     * @return self
     * @throws \InvalidArgumentException
     */
    public static function current(string $moduleDir, string $mode): self
    {
        $own = self::forModule($moduleDir, $mode);
        $storing = self::$storing[count(self::$storing) - 1] ?? null;
        return $storing !== null && $storing->uploadDir === $own->uploadDir && $storing->mode === $own->mode ? $storing : $own;
    }

    /**
     * Desde aquí, los archivos anteriores se conservan hasta commit().
     *
     * En modo público, entre mover y confirmar el nuevo ya se puede pedir por su nombre definitivo (nadie lo conoce, salvo
     * si es el del vigente: entonces esa dirección ya da el nuevo, y vuelve a dar el vigente si se revierte).
     *
     * @return static
     */
    public function deferred(): self
    {
        $this->pending ??= self::NOTHING_PENDING;
        return $this;
    }

    /**
     * Guarda la fila y sus archivos: o quedan los dos, o ninguno. Solo aplazado. Lo sustituido se retira tras confirmar.
     *
     * Dentro de una transacción ya abierta no abre otra, y al terminar bien NO confirma los archivos: quien la abrió llama a
     * commit() cuando la confirme, o a revert() si la deshace. Si el proceso muere después de store(), nadie los deshace.
     *
     * Si el COMMIT lanza: con un error del servidor no entró, y se deshace todo. Con la conexión perdida no se puede saber, y
     * no se toca ningún archivo, para que los de la fila estén quede como quede: sus rutas van al registro de errores.
     *
     * @param \PDO|null $connection La del mapper que guarda
     * @param callable(\PDO): bool $store Bloquea la fila, sube los archivos y la guarda; false o una excepción lo deshacen
     * @return bool
     * @throws \LogicException Si no está aplazado
     * @throws \Throwable Lo que lance $store
     */
    public function store(?\PDO $connection, callable $store): bool
    {
        if ($this->pending === null) {
            throw new \LogicException('Guardar los archivos con su fila exige deferred().');
        }
        if ($connection === null) {
            throw new \RuntimeException('No pudo conectarse a la base de datos');
        }
        $ownTransaction = !$connection->inTransaction();
        if ($ownTransaction) {
            $connection->beginTransaction();
        }
        $stored = false;
        $undecided = false;
        self::$storing[] = $this;
        $this->phase = self::PHASE_STORING;
        self::revertOnShutdown();
        try {
            $accepted = $store($connection);
            $this->phase = self::PHASE_COMMITTING;
            try {
                $stored = $accepted && (!$ownTransaction || $connection->commit());
            } catch (\Throwable $e) {
                $undecided = !self::commitWasRefused($e);
                throw $e;
            }
        } finally {
            array_pop(self::$storing);
            $this->phase = self::PHASE_IDLE;
            if ($undecided) {
                $this->leaveUndecided($connection);
            } elseif (!$stored) {
                //Los archivos, antes de soltar el bloqueo: después, otra edición podría estar usando esos nombres.
                try {
                    $this->revert();
                } finally {
                    if ($ownTransaction && $connection->inTransaction()) {
                        $connection->rollBack();
                    }
                }
            }
        }
        if ($stored && $ownTransaction) {
            $this->commit();
        }
        return $stored;
    }

    /**
     * Si el proceso muere guardando (exit, el tiempo o la memoria agotados), los `finally` no corren y la base deshace sola:
     * los archivos se deshacen aquí. Una vez empezado el COMMIT no se sabe si entró, y no se toca nada.
     *
     * @return void
     */
    private static function revertOnShutdown(): void
    {
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                self::revertInterrupted();
            });
        }
    }

    /**
     * @return void
     */
    private static function revertInterrupted(): void
    {
        foreach (array_reverse(self::$storing) as $handler) {
            if ($handler->phase === self::PHASE_STORING) {
                $handler->phase = self::PHASE_IDLE;
                $handler->revert();
            }
        }
    }

    /**
     * Si el servidor contestó que no al COMMIT: su código está en errorInfo. Los del 2000 al 2999 son del cliente (2006 y
     * 2013: conexión perdida), y sin código tampoco se sabe si entró.
     *
     * @param \Throwable $e Lo que lanzó PDO::commit()
     * @return bool
     */
    private static function commitWasRefused(\Throwable $e): bool
    {
        $code = $e instanceof \PDOException ? (int) ($e->errorInfo[1] ?? 0) : 0;
        return $code >= 1000 && ($code < 2000 || $code >= 3000);
    }

    /**
     * No se sabe si la fila quedó: los archivos nuevos y los de antes se quedan donde están, y se registra cuáles son.
     *
     * @param \PDO $connection
     * @return void
     */
    private function leaveUndecided(\PDO $connection): void
    {
        $pending = $this->pending ?? self::NOTHING_PENDING;
        $this->pending = self::NOTHING_PENDING;
        try {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
            //Con la conexión perdida no hay nada que deshacer desde aquí; el motivo es la excepción del COMMIT.
        }
        $paths = array_merge($pending['created'], $pending['replaced'], array_map(fn (array $pair): string => "{$pair[0]} (era {$pair[1]})", $pending['aside']));
        log_exception(new \RuntimeException('No se sabe si la base confirmó: revise la fila y retire a mano lo que no use. Archivos: ' . implode(', ', $paths)));
    }

    /**
     * El archivo que una edición sustituye, para dárselo a upload(). Null si no hay, o si otro idioma u otro campo de la
     * fila usa el mismo: entonces ni se retira ni se pisa.
     *
     * @param EntityMapperExtensible $mapper Releído con la fila bloqueada
     * @param mixed $route Lo guardado en el sitio donde se va a escribir (el campo, o su versión en ese idioma)
     * @param string[] $fileFields Los campos de la fila que guardan un archivo
     * @return string|null
     */
    public static function replaceableRoute(EntityMapperExtensible $mapper, mixed $route, array $fileFields): ?string
    {
        if (!is_string($route) || mb_strlen(trim($route)) < 1) {
            return null;
        }
        $inUse = array_map(fn (string $fileField) => $mapper->$fileField, $fileFields);
        foreach ((array) ($mapper->langData ?? []) as $langVersion) {
            $inUse = array_merge($inUse, array_values(array_intersect_key((array) $langVersion, array_flip($fileFields))));
        }
        return count(array_keys($inUse, $route, true)) > 1 ? null : $route;
    }

    /**
     * Lo que upload() comprueba antes de mover, sin mover nada: con varios campos, todos se comprueban antes del primero.
     *
     * @param string $nameOnFiles El campo en $_FILES
     * @param array $allowedTypes Los mismos que recibirá upload()
     * @return bool Si llegó un archivo
     * @throws FormUploadRejectedException Si el archivo no pasa la validación
     * @throws \Exception
     */
    public function check(string $nameOnFiles, array $allowedTypes): bool
    {
        if ($this->mode === self::MODE_PRIVATE_MULTIPLE) {
            $associativePaths = UploadedFileAdapter::findAssociativePathsByName($nameOnFiles);
            if (count($associativePaths) > 1) {
                throw new FormUploadRejectedException(__(FileValidator::LANG_GROUP, 'Solo se admite un archivo por campo.'));
            }
            $handlers = array_map(fn (array $associativePath): UploadedFileAdapter => new UploadedFileAdapter($associativePath, $allowedTypes), $associativePaths);
        } else {
            $handlers = [new FileUpload($nameOnFiles, $allowedTypes)];
        }
        $received = false;
        foreach ($handlers as $handler) {
            if (!$handler->hasInput() || $handler->getFileInformation()['error'] === \UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if (!$handler->validate()) {
                throw new FormUploadRejectedException(implode('<br>', $handler->getErrorMessages()));
            }
            $received = true;
        }
        return $received;
    }

    /**
     * Si en el campo llegó un archivo, valga o no: para exigir uno obligatorio antes de mover nada.
     *
     * @param string $nameOnFiles El campo en $_FILES
     * @return bool
     */
    public function received(string $nameOnFiles): bool
    {
        if ($this->mode !== self::MODE_PRIVATE_MULTIPLE) {
            return (new FileUpload($nameOnFiles))->hasInput();
        }
        foreach (UploadedFileAdapter::findAssociativePathsByName($nameOnFiles) as $associativePath) {
            $handler = new UploadedFileAdapter($associativePath);
            if ($handler->hasInput() && $handler->getFileInformation()['error'] !== \UPLOAD_ERR_NO_FILE) {
                return true;
            }
        }
        return false;
    }

    /**
     * La fila ya está guardada: se retiran los archivos sustituidos. No lanza: lo que no se pueda borrar se registra.
     *
     * @return void
     */
    public function commit(): void
    {
        $pending = $this->pending ?? self::NOTHING_PENDING;
        $this->pending = $this->pending === null ? null : self::NOTHING_PENDING;
        //Con los dos nombres: otra petición pudo cambiar la visibilidad de la carpeta entretanto.
        $replaced = array_merge(...array_map(fn (string $publicPath): array => self::existingFiles($publicPath), $pending['replaced']));
        foreach ($replaced as $previous) {
            $this->deletePrevious($previous);
        }
        foreach (array_column($pending['aside'], 0) as $aside) {
            self::deleteOwn($aside);
        }
    }

    /**
     * La fila no se guardó: se quita lo subido y vuelve lo de antes. No lanza: lo que no se pueda reponer se registra.
     *
     * @return void
     */
    public function revert(): void
    {
        $pending = $this->pending ?? self::NOTHING_PENDING;
        $this->pending = $this->pending === null ? null : self::NOTHING_PENDING;
        foreach ($pending['created'] as $created) {
            //Con los dos nombres: otra petición pudo cambiar la visibilidad de la carpeta entretanto.
            foreach (self::existingFiles($created) as $file) {
                self::deleteOwn($file);
            }
        }
        foreach ($pending['aside'] as [$aside, $original]) {
            if (!@rename($aside, $original)) {
                log_exception(new \RuntimeException("No se pudo reponer el archivo anterior {$original}: quedó en {$aside}"));
            }
        }
        //De la más profunda a la menos: una con otra dentro no se puede quitar.
        $directories = array_unique($pending['directories']);
        usort($directories, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($directories as $directory) {
            //RETORNO-IGNORADO: solo se retira la carpeta que nació con esta subida, y si quedó vacía.
            @rmdir($directory);
        }
    }

    /**
     * @param string|null $nameOnFiles El campo en $_FILES
     * @param string $folder La carpeta del registro; vacía, se deduce de $currentRoute
     * @param string|null $currentRoute La ruta guardada del archivo anterior, o null si no hay
     * @param array $allowedTypes Tipos de FileValidator
     * @param bool $setNameByInput El nombre sale del archivo subido; si no, de $name
     * @param string|null $name Sin él, `file_<uniqid>`
     * @param string $suffixName Solo en MODE_PRIVATE_MULTIPLE: se añade al nombre como `_<sufijo>`
     * @return string
     * @throws FormUploadRejectedException Si el archivo no pasa la validación
     * @throws \Exception
     */
    public function upload(?string $nameOnFiles, string $folder, ?string $currentRoute, array $allowedTypes, bool $setNameByInput = true, ?string $name = null, string $suffixName = ''): string
    {
        $relativeURL = '';
        $name ??= 'file_' . uniqid();

        if ($this->mode === self::MODE_PRIVATE_MULTIPLE) {
            //Sin nombre en $_FILES no hay rutas, y ninguna vuelta: devuelve vacía.
            $associativePaths = UploadedFileAdapter::findAssociativePathsByName($nameOnFiles);
            //Con varios, la fila apuntaba al último y los demás quedaban en disco sin dueño (DEF-2).
            if (count($associativePaths) > 1) {
                throw new FormUploadRejectedException(__(FileValidator::LANG_GROUP, 'Solo se admite un archivo por campo.'));
            }
            foreach ($associativePaths as $associativePath) {
                $handler = new UploadedFileAdapter($associativePath, $allowedTypes);
                //Un campo sin elegir llega con UPLOAD_ERR_NO_FILE: es «sin archivo», como en FileUpload (DEF-3).
                if ($handler->hasInput() && $handler->getFileInformation()['error'] !== \UPLOAD_ERR_NO_FILE) {
                    try {
                        $valid = $handler->validate();
                        if ($setNameByInput && $valid) {
                            $name = self::nameFromInput((string) $handler->getFileInformation()['name']);
                        }
                        [$uploadDirPath, $uploadDirRelativeURL, $oldFile] = $this->destination($folder, $currentRoute);
                        if (mb_strlen($suffixName) > 0) {
                            $name .= "_{$suffixName}";
                        }
                        if (!$valid) {
                            throw new FormUploadRejectedException(implode('<br>', $handler->getErrorMessages()));
                        }
                        $relativeURL = $this->moveToPrivateOrFail($handler->getFileInformation(), $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile);
                    } catch (FormUploadRejectedException $e) {
                        throw $e;
                    } catch (\Exception $e) {
                        throw new \Exception($e->getMessage());
                    }
                }
            }
            return $relativeURL;
        }

        $handler = new FileUpload($nameOnFiles, $allowedTypes);
        if ($handler->hasInput()) {
            try {
                $valid = $handler->validate();
                if ($setNameByInput && $valid) {
                    $name = self::nameFromInput((string) $handler->getFileInformation()['name']);
                }
                [$uploadDirPath, $uploadDirRelativeURL, $oldFile] = $this->destination($folder, $currentRoute);
                if (!$valid) {
                    throw new FormUploadRejectedException(implode('<br>', $handler->getErrorMessages()));
                }
                $relativeURL = $this->mode === self::MODE_PRIVATE
                    ? $this->moveToPrivateOrFail($handler->getFileInformation(), $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile)
                    : $this->moveToPublic($handler, $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile);
            } catch (FormUploadRejectedException $e) {
                throw $e;
            } catch (\Exception $e) {
                throw new \Exception($e->getMessage());
            }
        }

        return $relativeURL;
    }

    /**
     * Como upload(), con un archivo de un campo anidado (`campo[es]`), y siempre aplazado. Sin archivo, cadena vacía.
     *
     * @param UploadedFileAdapter $file
     * @param string $folder La carpeta del registro; vacía, la del módulo
     * @param string|null $currentRoute
     * @param string $name Sin extensión
     * @return string
     * @throws FormUploadRejectedException Si el archivo no pasa la validación
     * @throws \Exception
     */
    public function uploadAdapter(UploadedFileAdapter $file, string $folder, ?string $currentRoute, string $name): string
    {
        if ($this->pending === null) {
            throw new \LogicException('uploadAdapter() exige deferred().');
        }
        if (!$file->hasInput() || $file->getFileInformation()['error'] === \UPLOAD_ERR_NO_FILE) {
            return '';
        }
        if (!$file->validate()) {
            throw new FormUploadRejectedException(implode('<br>', $file->getErrorMessages()));
        }
        $inRoot = trim($folder) === '';
        [$uploadDirPath, $uploadDirRelativeURL, $oldFile] = $this->destination($folder, $currentRoute);
        if ($inRoot) {
            //Vacía es la carpeta del módulo, no la del anterior, que puede estar en otro sitio.
            [$uploadDirPath, $uploadDirRelativeURL] = [$this->uploadDir, $this->uploadDirURL];
        }
        return $this->moveDeferred($file->getFileInformation(), $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile)
            ?? throw new \Exception("No se pudo guardar el archivo subido en {$uploadDirPath}");
    }

    /**
     * El nombre del archivo subido, sin extensión y apto para disco.
     *
     * @param string $name El que mandó el cliente
     * @return string
     */
    private static function nameFromInput(string $name): string
    {
        $lastPointIndex = mb_strrpos($name, '.');
        if ($lastPointIndex !== false) {
            $name = mb_substr($name, 0, $lastPointIndex);
        }
        $name = safe_upload_name($name);
        return $name;
    }

    /**
     * La carpeta de destino (en disco y su URL) y el archivo anterior en disco, si existe.
     * Con $folder vacía y un anterior, la carpeta es la del anterior: se queda en $folder para las vueltas siguientes.
     *
     * @param string $folder
     * @param string|null $currentRoute
     * @return array{0: string, 1: string, 2: string|null}
     */
    private function destination(string &$folder, ?string $currentRoute): array
    {
        $oldFile = null;
        if ($currentRoute !== null) {
            if ($this->mode === self::MODE_PUBLIC) {
                $oldFile = append_to_url(basepath(), $currentRoute);
                $oldFile = file_exists($oldFile) ? $oldFile : null;
            } else {
                //En disco puede llevar el sufijo de lo privado: resolve() lo encuentra con o sin él.
                [$oldFile] = ProtectedUploads::resolve(append_to_url(basepath(), $currentRoute));
            }
            if (mb_strlen(trim($folder)) < 1) {
                $folder = str_replace($this->uploadDirURL, '', $currentRoute);
                $folder = str_replace(basename($currentRoute), '', $folder);
                $folder = trim($folder, '/');
            }
        }
        return [
            append_to_path_system($this->uploadDir, $folder),
            append_to_url($this->uploadDirURL, $folder),
            $oldFile,
        ];
    }

    /**
     * NACE PRIVADO, y directamente: va a su nombre de disco sin pasar por el público; la ruta que se guarda no lleva el
     * sufijo. Si no se puede mover, devuelve null y no se borra nada.
     *
     * @param array $information La de FileUpload o UploadedFileAdapter
     * @param string $uploadDirPath
     * @param string $uploadDirRelativeURL
     * @param string $name
     * @param string|null $oldFile
     * @return string|null
     */
    private function moveToPrivate(array $information, string $uploadDirPath, string $uploadDirRelativeURL, string $name, ?string $oldFile): ?string
    {
        if ($this->pending !== null) {
            return $this->moveDeferred($information, $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile);
        }
        $oldPlace = $oldFile !== null ? self::place($oldFile) : null;
        $url = ProtectedUploads::moveUploadedToPrivate((string) $information['tmp_name'], $uploadDirPath, $name, pathinfo((string) $information['name'], \PATHINFO_EXTENSION));
        if ($url === '') {
            return null;
        }
        //Si tenía el mismo nombre, el movimiento ya lo sustituyó.
        if ($oldFile !== null && is_file($oldFile) && $oldPlace !== self::place(ProtectedUploads::privatePath($url))) {
            $this->deletePrevious($oldFile);
        }
        return trim(append_to_url($uploadDirRelativeURL, basename($url)), '/');
    }

    /**
     * Mover sin perder nada de lo que había, en cualquier modo: lo que hace falta para deshacerlo queda en $pending.
     *
     * @param array $information
     * @param string $uploadDirPath
     * @param string $uploadDirRelativeURL
     * @param string $name
     * @param string|null $oldFile
     * @return string|null
     * @throws \Exception
     */
    private function moveDeferred(array $information, string $uploadDirPath, string $uploadDirRelativeURL, string $name, ?string $oldFile): ?string
    {
        $this->pending ??= self::NOTHING_PENDING;
        $temporary = (string) $information['tmp_name'];
        $extension = ProtectedUploads::safeExtension($temporary, pathinfo((string) $information['name'], \PATHINFO_EXTENSION));
        $requested = $name;
        $occupied = self::existingFiles(ProtectedUploads::uploadPath($uploadDirPath, $name, $extension)) !== [];
        $name = $this->keepExisting($uploadDirPath, $name, $extension, $oldFile);
        //Si lo quitó de ahí keepExisting(), en su sitio está ya el nuevo: retirar «el anterior» borraría el que se acaba de subir.
        $keptAside = $occupied && $name === $requested;
        //Todas las que falten, de dentro afuera: los adjuntos cuelgan de una carpeta que puede no existir aún.
        for ($missing = $uploadDirPath; !is_dir($missing) && $missing !== dirname($missing); $missing = dirname($missing)) {
            $this->pending['directories'][] = $missing;
        }
        $publicPath = ProtectedUploads::uploadPath($uploadDirPath, $name, $extension);
        $this->pending['created'][] = $publicPath;
        $url = $this->mode === self::MODE_PUBLIC
            ? FileUpload::moveFileTo($uploadDirPath, $temporary, $name, $extension)
            : ProtectedUploads::moveUploadedToPrivate($temporary, $uploadDirPath, $name, $extension);
        if ($url === '') {
            return null;
        }
        if ($oldFile !== null && !$keptAside) {
            $suffix = ProtectedUploads::suffix();
            $this->pending['replaced'][] = str_ends_with($oldFile, $suffix) ? substr($oldFile, 0, -strlen($suffix)) : $oldFile;
        }
        return trim(append_to_url($uploadDirRelativeURL, basename($url)), '/');
    }

    /**
     * Mover SUSTITUYE lo que tenga el mismo nombre: el anterior del propio campo se aparta con otro, y su URL sigue siendo
     * la misma; lo que ocupe ese nombre sin serlo (el archivo de otro campo o de otro idioma) no se toca: se elige otro.
     *
     * @param string $uploadDirPath
     * @param string $name
     * @param string $extension
     * @param string|null $oldFile
     * @return string El nombre, sin extensión, con el que se guarda
     * @throws \Exception
     */
    private function keepExisting(string $uploadDirPath, string $name, string $extension, ?string $oldFile): string
    {
        $publicPath = ProtectedUploads::uploadPath($uploadDirPath, $name, $extension);
        $occupied = self::existingFiles($publicPath);
        if ($occupied === []) {
            return $name;
        }
        $oldFileReal = $oldFile !== null ? realpath($oldFile) : false;
        if ($oldFileReal === false || !in_array($oldFileReal, array_map('realpath', $occupied), true)) {
            for ($number = 2; self::existingFiles(ProtectedUploads::uploadPath($uploadDirPath, "{$name}_{$number}", $extension)) !== []; $number++);
            return "{$name}_{$number}";
        }
        //Lo que puso esta misma operación no es de antes: apartado, volvería al deshacer.
        $ownUpload = in_array($publicPath, $this->pending['created'] ?? [], true);
        foreach ($occupied as $original) {
            if ($ownUpload) {
                if (!@unlink($original)) {
                    throw new \Exception("No se pudo sustituir el archivo recién subido {$original}");
                }
                continue;
            }
            //Con el sufijo de lo privado, que el servidor web niega, y oculto: cambiar la visibilidad de la carpeta no lo toca.
            //Sin el nombre original: uno largo, con lo añadido, pasaría de lo que admite el disco.
            $aside = dirname($original) . \DIRECTORY_SEPARATOR . ProtectedUploads::privatePath('.' . bin2hex(random_bytes(16)));
            if (!@rename($original, $aside)) {
                throw new \Exception("No se pudo apartar el archivo anterior {$original}");
            }
            $this->pending ??= self::NOTHING_PENDING;
            $this->pending['aside'][] = [$aside, $original];
        }
        return $name;
    }

    /**
     * Dónde está un nombre en disco, con los enlaces de su carpeta resueltos: la ruta que sale de la URL y la de las subidas
     * son textos distintos si `statics/uploads`, o una carpeta intermedia, es un enlace.
     *
     * @param string $path
     * @return string
     */
    private static function place(string $path): string
    {
        $directory = realpath(dirname($path));
        return ($directory !== false ? $directory : dirname($path)) . \DIRECTORY_SEPARATOR . basename($path);
    }

    /**
     * Lo que hay en disco de un nombre público: con él, con el sufijo de lo privado, o los dos.
     *
     * @param string $publicPath
     * @return list<string>
     */
    private static function existingFiles(string $publicPath): array
    {
        return array_values(array_filter([$publicPath, ProtectedUploads::privatePath($publicPath)], 'is_file'));
    }

    /**
     * Los dos modos privados: si no se puede mover, es un error, no «sin archivo» (H6 y G1, como DEF-1 en el público).
     *
     * @param array $information
     * @param string $uploadDirPath
     * @param string $uploadDirRelativeURL
     * @param string $name
     * @param string|null $oldFile
     * @return string
     * @throws \Exception
     */
    private function moveToPrivateOrFail(array $information, string $uploadDirPath, string $uploadDirRelativeURL, string $name, ?string $oldFile): string
    {
        return $this->moveToPrivate($information, $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile)
            ?? throw new \Exception("No se pudo guardar el archivo subido en {$uploadDirPath}");
    }

    /**
     * Si mover falla, FileUpload devuelve una ruta vacía: es un error, y no se guarda la URL de la carpeta (DEF-1).
     *
     * @param FileUpload $handler
     * @param string $uploadDirPath
     * @param string $uploadDirRelativeURL
     * @param string $name
     * @param string|null $oldFile
     * @return string
     */
    private function moveToPublic(FileUpload $handler, string $uploadDirPath, string $uploadDirRelativeURL, string $name, ?string $oldFile): string
    {
        if ($this->pending !== null) {
            return $this->moveDeferred($handler->getFileInformation(), $uploadDirPath, $uploadDirRelativeURL, $name, $oldFile)
                ?? throw new \Exception("No se pudo guardar el archivo subido en {$uploadDirPath}");
        }
        $locations = $handler->moveTo($uploadDirPath, $name, null, false, true);
        if (empty($locations)) {
            return '';
        }
        $url = $locations[0];
        if (!is_string($url) || $url === '') {
            throw new \Exception("No se pudo guardar el archivo subido en {$uploadDirPath}");
        }
        $nameCurrent = basename($url);
        if ($oldFile !== null && basename($oldFile) != $nameCurrent) {
            $this->deletePrevious($oldFile);
        }
        foreach ($locations as $file) {
            if ($url != $file && is_string($file) && file_exists($file)) {
                //RETORNO-IGNORADO: con un archivo por campo, moveTo() da una sola ruta y esto no corre; si sobrara uno, solo ocupa disco.
                unlink($file);
            }
        }
        return trim(append_to_url($uploadDirRelativeURL, $nameCurrent), '/');
    }

    /**
     * Lo que puso o apartó esta operación, por su ruta exacta: vale aunque la carpeta del registro sea un enlace a otro sitio.
     *
     * @param string $file
     * @return void
     */
    private static function deleteOwn(string $file): void
    {
        if (is_file($file) && !@unlink($file)) {
            log_exception(new \RuntimeException('No se pudo borrar el archivo: ' . $file));
        }
    }

    /**
     * Solo se borra lo que está dentro de las subidas del módulo: el anterior puede ser una ruta ajena (el logo por
     * omisión de la carga del geovisor es un archivo versionado). Si no se puede borrar, se registra y el guardado sigue.
     *
     * @param string $oldFile
     * @return void
     */
    private function deletePrevious(string $oldFile): void
    {
        $moduleUploadDir = realpath($this->uploadDir);
        $oldFileReal = realpath($oldFile);
        if ($moduleUploadDir === false || $oldFileReal === false || !str_starts_with($oldFileReal, $moduleUploadDir . \DIRECTORY_SEPARATOR)) {
            return;
        }
        if (is_file($oldFile) && (!is_writable(dirname($oldFile)) || !@unlink($oldFile))) {
            log_exception(new \RuntimeException('No se pudo borrar el archivo anterior: ' . $oldFile));
        }
    }

}
