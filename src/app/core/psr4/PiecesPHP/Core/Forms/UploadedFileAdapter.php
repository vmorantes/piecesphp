<?php

/**
 * UploadedFileAdapter.php
 */
namespace PiecesPHP\Core\Forms;

use PiecesPHP\Core\Helpers\Directories\InheritedDirectory;
use PiecesPHP\Core\Statics\ProtectedUploads;

/**
 * UploadedFileAdapter.
 *
 * Representa un archivo subido por formulario
 *
 * @package     PiecesPHP\Core\Forms
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class UploadedFileAdapter
{
    /**
     * @var FileValidator
     */
    protected $validator;
    /**
     * @var array
     */
    protected $fileInformation;
    /**
     * @var string[]
     */
    protected $associativePath = [];
    /**
     * @var string[]
     */
    protected $errorMessages = [];
    /**
     * @var string
     */
    protected $directoryMove = null;
    /**
     * @var string
     */
    protected $nameOnMove = null;
    /**
     * @var string
     */
    protected $extensionOnMove = null;
    /**
     * @var array
     */
    protected $uploadedFiles = [];

    const NOT_UPLOAD_FAKE_NAME = 'NOT_FILE';
    const NOT_UPLOAD_FAKE_TYPE = 'mimetype/unexists';
    const NOT_UPLOAD_FAKE_SIZE = 100 * 100 * 100 * 100;
    const NOT_UPLOAD_FAKE_TMP_NAME = UploadedFileValidation::NOT_UPLOAD_FAKE_TMP_NAME;
    const NOT_UPLOAD_FAKE_ERROR = UploadedFileValidation::NOT_UPLOAD_FAKE_ERROR;

    const LANG_GROUP = 'UploadedFileAdapter';

    /**
     * @param string[] $associativePath Arreglo que representa el camino deseado, por ejemplo, para files['groupOne']['name']['fileOne'] sería
     * ['groupOne', 'fileOne'] (name se omite porque forma parte del contenido estándar de $_FILES)
     * @param array $types
     * @param int $maxSizeMB
     * @param array|null $uploadedFiles Si se especifíca este valor, se usará en lugar de $_FILES. Se espera la misma estructura que $_FILES
     * @return static
     * @throws \Exception
     */
    public function __construct(array $associativePath, array $types = [], ?int $maxSizeMB = null, ?array $uploadedFiles = null)
    {

        $associativePath = array_filter($associativePath, function ($e) {
            return is_scalar($e);
        });
        $this->associativePath = $associativePath;
        $this->validator = new FileValidator($types, $maxSizeMB);
        $defaultInformation = [
            'name' => self::NOT_UPLOAD_FAKE_NAME,
            'type' => self::NOT_UPLOAD_FAKE_TYPE,
            'size' => self::NOT_UPLOAD_FAKE_SIZE,
            'tmp_name' => self::NOT_UPLOAD_FAKE_TMP_NAME,
            'error' => self::NOT_UPLOAD_FAKE_ERROR,
            'full_path' => null,
        ];
        $this->fileInformation = $defaultInformation;

        $this->uploadedFiles = $uploadedFiles ?? $_FILES;
        $files = $this->uploadedFiles;
        $notFoundUploadedFileMessage = __(self::LANG_GROUP, "No se encontró ningún archivo cargado.");
        $generalErrorMessage = __(self::LANG_GROUP, "Los archivos no han sido cargados correctamente.");
        $shouldBeUniqueFileMessage = __(self::LANG_GROUP, "Debe ser un solo archivo por manejador.");

        if (!empty($associativePath)) {

            $nameOnFiles = $associativePath[0];
            $exists = array_key_exists($nameOnFiles, $files);
            if ($exists) {

                unset($associativePath[0]);
                $filesByName = $files[$nameOnFiles];
                $fileData = $defaultInformation;
                $fileInformationNames = [
                    'name',
                    'type',
                    'size',
                    'tmp_name',
                    'error',
                    'full_path',
                ];
                $optionalsInformation = [
                    'full_path',
                ];

                if (empty($associativePath)) {

                    foreach ($fileInformationNames as $informationName) {

                        $isOptionalInformation = in_array($informationName, $optionalsInformation);

                        if (array_key_exists($informationName, $filesByName)) {

                            $informationValue = $filesByName[$informationName];
                            $isNotArray = !is_array($informationValue);

                            if ($isNotArray) {
                                $fileData[$informationName] = $informationValue;
                            } else {
                                throw new \Exception($generalErrorMessage);
                            }

                        } else if (!$isOptionalInformation) {
                            throw new \Exception($generalErrorMessage);
                        }

                    }

                } else {

                    $getScalar = function ($element, $callback, $path) {
                        $elementIsArray = is_array($element);
                        $path = array_values($path);
                        $pathNext = $path;
                        $finalValue = null;
                        if (!empty($pathNext)) {
                            unset($pathNext[0]);
                        }
                        foreach ($path as $pathElement) {
                            if ($elementIsArray && array_key_exists($pathElement, $element)) {
                                $value = $element[$pathElement];
                                if (!is_scalar($value)) {
                                    $finalValue = ($callback)($value, $callback, $pathNext);
                                    if (empty($pathNext)) {
                                        if ($finalValue === null) {
                                            $finalValue = $value;
                                        }
                                    }
                                } else {
                                    $finalValue = $value;
                                }
                            }
                        }
                        return $finalValue;
                    };
                    if (is_array($filesByName['name'])) {

                        foreach ($fileInformationNames as $informationName) {

                            $isOptionalInformation = in_array($informationName, $optionalsInformation);

                            if (array_key_exists($informationName, $filesByName)) {

                                $informationValue = ($getScalar)($filesByName[$informationName], $getScalar, $associativePath);
                                $isNotArray = !is_array($informationValue);

                                if ($isNotArray) {
                                    $fileData[$informationName] = $informationValue;
                                } else {
                                    throw new \Exception($shouldBeUniqueFileMessage);
                                }

                            } else if (!$isOptionalInformation) {
                                throw new \Exception($generalErrorMessage);
                            }

                        }
                    }
                }

                $this->fileInformation = $fileData['name'] !== null ? $fileData : $defaultInformation;

            }

        } else {
            throw new \Exception($notFoundUploadedFileMessage);
        }

    }

    /**
     * @param bool $ignorePOSTUploaded
     * @return bool
     * @throws \Exception en caso de no ser un archivo subido mediante formulario
     */
    public function validate(bool $ignorePOSTUploaded = false)
    {
        $this->errorMessages = UploadedFileValidation::errors($this->fileInformation, $this->validator, $ignorePOSTUploaded, function (string $text): string {
            return __(self::LANG_GROUP, $text);
        });
        return count($this->errorMessages) === 0;
    }

    /**
     * @return bool
     */
    public function hasInput()
    {
        $has = true;
        if ($this->fileInformation['error'] === self::NOT_UPLOAD_FAKE_ERROR) {
            $has = false;
        }
        return $has;
    }

    /**
     * @param string $name
     * @return static
     */
    public function setNameOnMove(string $name)
    {
        $this->nameOnMove = $name;
        return $this;
    }

    /**
     * @param string $extension
     * @return static
     */
    public function setExtensionOnMove(string $extension)
    {
        $this->extensionOnMove = $extension;
        return $this;
    }

    /**
     * @param string $directory
     * @return static
     */
    public function setDirectoryMove(string $directory)
    {
        $this->directoryMove = $directory;
        return $this;
    }

    /**
     * @return array
     */
    public function getErrorMessages()
    {
        return $this->errorMessages;
    }

    /**
     * @return array{name:string,type:string,size:int,tmp_name:string,error:int,full_path:string,associativePath:string[]|null}
     */
    public function getFileInformation()
    {
        $fileInformation = $this->fileInformation;
        $fileInformation['associativePath'] = $this->associativePath;
        return $fileInformation;
    }

    /**
     * @return array Representa el array $_FILES
     */
    public function getUploadedFiles()
    {
        return $this->uploadedFiles;
    }

    /**
     * @param string $directory
     * @param string $name
     * @param string $extension
     * @param bool $validate
     * @param bool $overwrite
     * @param bool $ignorePOSTUploaded
     * @return string Ruta del fichero movido, si no fue movido quedará vacía
     * @throws \Exception Si no hay directorio de destino definido
     */
    public function moveTo(?string $directory = null, ?string $name = null, ?string $extension = null, bool $validate = true, bool $overwrite = true, bool $ignorePOSTUploaded = false)
    {

        $file = $this->fileInformation;
        $output = '';

        $move = $validate ? $this->validate($ignorePOSTUploaded) : true;

        if (is_null($directory)) {
            if (!is_null($this->directoryMove)) {
                $directory = $this->directoryMove;
            } else {
                throw new \Exception(__(self::LANG_GROUP, "No hay ningún directorio de destino definido"));
            }
        }

        $directory ??= $this->directoryMove;
        $name ??= $this->nameOnMove;
        $extension ??= $this->extensionOnMove;

        if ($move) {
            $newName = $name;
            $newExtension = $extension;
            $tmp = $file['tmp_name'];
            //Si el llamador no la fija, sale del contenido: la que fija (Settings) se respeta.
            if (is_null($extension)) {
                $newExtension = ProtectedUploads::safeExtension((string) $tmp, pathinfo($file['name'], \PATHINFO_EXTENSION));
            }
            $output = self::moveFileTo($directory, $tmp, $newName, $newExtension, $overwrite);
        }

        return $output;

    }

    /**
     * @param string $directory
     * @param string $name
     * @param string $extension
     * @param bool $validate
     * @param bool $overwrite
     * @param bool $removeOriginal
     * @param bool $ignorePOSTUploaded
     * @return string Ruta del fichero copiado, si no fue copiado quedará vacía
     * @throws \Exception Si no hay directorio de destino definido
     */
    public function copyTo(?string $directory = null, ?string $name = null, ?string $extension = null, bool $validate = true, bool $overwrite = true, bool $removeOriginal = false, bool $ignorePOSTUploaded = false)
    {
        $file = $this->fileInformation;
        $output = '';

        $move = $validate ? $this->validate($ignorePOSTUploaded) : true;

        if (is_null($directory)) {
            if (!is_null($this->directoryMove)) {
                $directory = $this->directoryMove;
            } else {
                throw new \Exception(__(self::LANG_GROUP, "No hay ningún directorio de destino definido"));
            }
        }

        $directory ??= $this->directoryMove;
        $name ??= $this->nameOnMove;
        $extension ??= $this->extensionOnMove;

        if ($move) {
            $newName = $name;
            $newExtension = $extension;
            $tmp = $file['tmp_name'];
            //Si el llamador no la fija, sale del contenido: la que fija (Settings) se respeta.
            if (is_null($extension)) {
                $newExtension = ProtectedUploads::safeExtension((string) $tmp, pathinfo($file['name'], \PATHINFO_EXTENSION));
            }
            $output = self::copyFileTo($directory, $tmp, $newName, $newExtension, $overwrite, $removeOriginal);
        }

        return $output;

    }

    /**
     * @param string $directory
     * @param string $file
     * @param string $basename
     * @param string $extension
     * @param bool $overwrite
     * @return string La ruta a la que fue movido (string vacío si no fue movido)
     */
    public static function moveFileTo(string $directory, string $file, ?string $basename = null, ?string $extension = null, bool $overwrite = true)
    {
        if (!file_exists($directory)) {
            //RETORNO-IGNORADO: si no se pudo, avisa, y mover el archivo falla abajo.
            InheritedDirectory::createOrWarn($directory);
        }

        if (is_null($extension)) {
            $extension = pathinfo($file, \PATHINFO_EXTENSION);
        }

        if (is_null($basename)) {
            $basename = bin2hex(random_bytes(8)); // see http://php.net/manual/en/function.random-bytes.php
        }

        $filename = sprintf('%s.%0.8s', $basename, $extension);
        $filepath = $directory . DIRECTORY_SEPARATOR . $filename;
        $filepath = str_replace(['//', '\\\\'], ['/', '\\'], $filepath);

        $exists = file_exists($filepath);
        $uploaded = false;

        if ($exists) {
            if ($overwrite) {
                unlink($filepath);
                $uploaded = move_uploaded_file($file, $filepath);
            }
        } else {
            $uploaded = move_uploaded_file($file, $filepath);
        }

        return $uploaded ? $filepath : '';
    }

    /**
     * @param string $directory
     * @param string $file
     * @param string $basename
     * @param string $extension
     * @param bool $overwrite
     * @param bool $removeOriginal
     * @return string La ruta a la que fue movido (string vacío si no fue movido)
     */
    public static function copyFileTo(string $directory, string $file, ?string $basename = null, ?string $extension = null, bool $overwrite = true, bool $removeOriginal = false)
    {
        if (!file_exists($directory)) {
            //RETORNO-IGNORADO: si no se pudo, avisa, y mover el archivo falla abajo.
            InheritedDirectory::createOrWarn($directory);
        }

        if (is_null($extension)) {
            $extension = pathinfo($file, \PATHINFO_EXTENSION);
        }

        if (is_null($basename)) {
            $basename = bin2hex(random_bytes(8)); // see http://php.net/manual/en/function.random-bytes.php
        }

        $filename = sprintf('%s.%0.8s', $basename, $extension);
        $filepath = $directory . DIRECTORY_SEPARATOR . $filename;
        $filepath = str_replace(['//', '\\\\'], ['/', '\\'], $filepath);

        $exists = file_exists($filepath);
        $copied = false;

        if ($exists) {
            if ($overwrite) {
                unlink($filepath);
                $copied = copy($file, $filepath);
            }
        } else {
            $copied = copy($file, $filepath);
        }

        if ($copied) {
            if ($removeOriginal) {
                @unlink($file);
            }
        }

        return $copied ? $filepath : '';
    }

    /**
     * Devuelve todos los conjuntos de índices que corresponden a un archivo único
     * @param string $name
     * @param array|null $uploadedFiles Si se especifíca este valor, se usará en lugar de $_FILES. Se espera la misma estructura que $_FILES
     * @return array<string[]>
     */
    public static function findAssociativePathsByName(string $name, ?array $uploadedFiles = null)
    {
        $files = $uploadedFiles ?? $_FILES;
        $filesByName = $files[$name] ?? null;
        $associativePaths = [];
        if ($filesByName !== null) {
            $fileTmpNames = array_key_exists('name', $filesByName) ? $filesByName['tmp_name'] : null;
            if ($fileTmpNames !== null && is_array($fileTmpNames)) {
                $associativePaths = self::getFilePathsOnUpload($fileTmpNames, [$name]);
            } else {
                $associativePaths[] = [$name];
            }
        }
        return $associativePaths;
    }

    /**
     * @param array<string|int|array> $filesDataOnTmpName
     * @param array<string|int> $currentPath
     * @return array<string[]>
     */
    public static function getFilePathsOnUpload(array $filesDataOnTmpName, array $currentPath = [])
    {
        $paths = [];
        foreach ($filesDataOnTmpName as $key => $value) {
            $newPath = array_merge($currentPath, [$key]);
            if (is_array($value)) {
                $paths = array_merge($paths, self::getFilePathsOnUpload($value, $newPath));
            } else {
                if (!empty($value)) {
                    $paths[] = $newPath;
                }
            }
        }
        return $paths;
    }

}
