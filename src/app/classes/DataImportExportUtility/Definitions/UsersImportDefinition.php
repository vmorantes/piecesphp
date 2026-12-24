<?php

/**
 * UsersImportDefinition.php
 */

namespace DataImportExportUtility\Definitions;

use DataImportExportUtility\DataImportExportUtilityLang;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\DataTransfer\Import\Column;
use PiecesPHP\Core\DataTransfer\Import\ImportArtifacts;
use PiecesPHP\Core\DataTransfer\Import\ImportDefinition;
use PiecesPHP\Core\DataTransfer\Import\ImportPersistException;
use PiecesPHP\Core\DataTransfer\Import\ParsedRow;
use PiecesPHP\UserSystem\Controllers\UsersController;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserIdentity;
use PiecesPHP\UserSystem\UserTypes;

/**
 * UsersImportDefinition - Importación de usuarios: todo el archivo en una transacción y credenciales de entrega única.
 *
 * @package     DataImportExportUtility\Definitions
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2026
 */
class UsersImportDefinition extends ImportDefinition
{

    //Añade aquí los tipos que se pueden importar; nunca administradores.
    const IMPORTABLE_TYPES = [
        UsersModel::TYPE_USER_GENERAL,
    ];

    //Fichas de credenciales por página impresa.
    const CARDS_PER_PAGE = 6;

    const LANG_GROUP = DataImportExportUtilityLang::LANG_GROUP;

    /**
     * @var UsersModel|null
     */
    private ?UsersModel $importerModel = null;

    /**
     * @return string
     */
    public function key(): string
    {
        return 'users';
    }

    /**
     * @return string
     */
    public function title(): string
    {
        return __(self::LANG_GROUP, 'Usuarios');
    }

    /**
     * @return string
     */
    public function description(): string
    {
        return __(self::LANG_GROUP, 'Crea usuarios nuevos; las contraseñas que se generan se entregan una sola vez.');
    }

    /**
     * Además de XLSX, CSV: un módulo añade el formato que necesita (P47).
     *
     * @return string[]
     */
    public function acceptedExtensions(): array
    {
        return ['xlsx', 'csv'];
    }

    /**
     * @return int[]
     */
    public function allowedUserTypes(): array
    {
        return [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
        ];
    }

    /**
     * Las filas sin contraseña generan una, que solo sale en el artefacto.
     *
     * @return bool
     */
    public function mayProduceArtifacts(): bool
    {
        return true;
    }

    /**
     * @return Column[]
     */
    public function columns(): array
    {
        $columns = [
            //La regla del alta (UserIdentity): se pintan en avisos, listados y correos. Validator::isEmail() consultaría el MX.
            new Column('username', __(self::LANG_GROUP, 'Usuario'), true, ['user', 'nombre de usuario'], function (?string $value) {
                return UserIdentity::usernameIsValid((string) $value) ? null : sprintf(__(self::LANG_GROUP, 'Usuario: «%s» solo admite letras sin tildes, números y los signos . _ @ + -, de 3 a 255 caracteres.'), $value);
            }),
            new Column('email', __(self::LANG_GROUP, 'Correo'), true, ['correo electrónico', 'e-mail'], function (?string $value) {
                return UserIdentity::emailIsValid((string) $value) ? null : sprintf(__(self::LANG_GROUP, 'Correo: «%s» no es válido: sin comillas, espacios ni los signos < y >.'), $value);
            }),
            new Column('firstname', __(self::LANG_GROUP, 'Primer nombre'), true, ['nombre']),
            new Column('secondname', __(self::LANG_GROUP, 'Segundo nombre')),
            new Column('first_lastname', __(self::LANG_GROUP, 'Primer apellido'), true, ['apellido']),
            new Column('second_lastname', __(self::LANG_GROUP, 'Segundo apellido')),
            new Column('password', __(self::LANG_GROUP, 'Contraseña'), false, [], function (?string $value) {
                //Las reglas del alta: con un byte nulo password_hash() lanzaría, y bcrypt ignora lo que pasa de 72 bytes.
                if (UsersController::passwordHasInvalidCharacter($value)) {
                    return __(self::LANG_GROUP, 'Contraseña: tiene un carácter no válido.');
                }
                return UsersController::passwordTooLong($value) ? __(self::LANG_GROUP, 'Contraseña: es demasiado larga: como mucho 72 caracteres, menos si lleva tildes o emojis.') : null;
            }),
            new Column('type', __(self::LANG_GROUP, 'Tipo'), false, [], function (?string $value) {
                return $this->typeError($value);
            }),
            new Column('organization', __(self::LANG_GROUP, 'Organización'), false, ['código de organización', 'codigo de organizacion'], function (?string $value, ParsedRow $row) {
                //Que FALTE no se juzga aquí: depende del tipo de la fila y de quien importa. Eso va en validateAll().
                if ($value === null) {
                    return null;
                }
                return self::organizationID($value) !== null ? null : sprintf(__(self::LANG_GROUP, 'Organización: «%s» no es el código ni el id de ninguna organización.'), $value);
            }),
        ];
        //Con Organizaciones apagado no hay columna de organización (la que traiga el archivo se ignora): todos van a la
        //global, como en el alta (P384 a, H381). La exportación sale de estas mismas columnas.
        return \Organizations\OrganizationsRoutes::enabled() ? $columns : array_values(array_filter($columns, fn(Column $column): bool => $column->key() !== 'organization'));
    }

    /**
     * Duplicados en la base y dentro del archivo, sin distinguir mayúsculas.
     *
     * @param ParsedRow[] $rows
     * @return array<int,string[]>
     */
    public function validateAll(array $rows): array
    {
        $errors = [];
        $seenUsernames = [];
        $seenEmails = [];
        $importerOrganization = \Organizations\OrganizationsRoutes::enabled() ? self::importerOrganizationID() : OrganizationMapper::INITIAL_ID_GLOBAL;
        foreach ($rows as $row) {
            $position = $row->position();
            //La fila que se CITA es la del archivo (la 1 son los títulos); position cuenta las de datos.
            $fileRow = $position + 1;

            //P62: encendido no se cae en la global; la fila la trae, la hereda de quien importa, o falla. Apagado, la global.
            $type = $this->resolveType($row->get('type')) ?? UsersModel::TYPE_USER_GENERAL;
            //Sin tipo en la fila, el de omisión: la columna no lo juzga (su validador no ve celdas vacías) y aquí sí.
            if ($row->get('type') === null) {
                $typeError = $this->creationError($type, UsersModel::getTypesUser()[$type] ?? UserTypes::labels()[$type] ?? (string) $type);
                if ($typeError !== null) {
                    $errors[$position][] = $typeError;
                }
            }
            if (
                UserTypes::requiresOrganization((int) $type)
                    && $row->get('organization') === null
                    && $importerOrganization === null
            ) {
                $errors[$position][] = __(self::LANG_GROUP, 'Organización: no trae ninguna y hay que poner su código, porque quien importa no tiene una que heredar.');
            }
            $username = (string) $row->get('username');
            $email = mb_strtolower((string) $row->get('email'));
            $usernameKey = mb_strtolower($username);

            if ($username !== '' && UserIdentity::identifierTaken($usernameKey)) {
                $errors[$position][] = sprintf(__(self::LANG_GROUP, 'Usuario: «%s» ya existe.'), $username);
            }
            if ($email !== '' && UserIdentity::identifierTaken($email)) {
                $errors[$position][] = sprintf(__(self::LANG_GROUP, 'Correo: «%s» ya existe.'), $email);
            }
            //Usuarios y correos comparten un solo espacio de nombres: el acceso acepta cualquiera de los dos.
            $usernameSeenAt = $seenUsernames[$usernameKey] ?? $seenEmails[$usernameKey] ?? null;
            if ($username !== '' && $usernameSeenAt !== null) {
                $errors[$position][] = sprintf(__(self::LANG_GROUP, 'Usuario: «%s» se repite en la fila %d.'), $username, $usernameSeenAt);
            } else {
                $seenUsernames[$usernameKey] = $fileRow;
            }
            $emailSeenAt = $seenEmails[$email] ?? (isset($seenUsernames[$email]) && $seenUsernames[$email] !== $fileRow ? $seenUsernames[$email] : null);
            if ($email !== '' && $emailSeenAt !== null) {
                $errors[$position][] = sprintf(__(self::LANG_GROUP, 'Correo: «%s» se repite en la fila %d.'), $email, $emailSeenAt);
            } else {
                $seenEmails[$email] = $fileRow;
            }
        }
        return $errors;
    }

    /**
     * @param ParsedRow[] $rows
     * @return ImportArtifacts|null
     * @throws ImportPersistException
     */
    public function persist(array $rows): ?ImportArtifacts
    {
        $importerOrganization = \Organizations\OrganizationsRoutes::enabled() ? self::importerOrganizationID() : OrganizationMapper::INITIAL_ID_GLOBAL;

        $pdo = UsersModel::model()::getDb(Config::app_db('default')['db']);
        if ($pdo === null) {
            throw new ImportPersistException(__(self::LANG_GROUP, 'No se pudo guardar la importación; no se guardó ningún usuario.'));
        }

        //Las contraseñas generadas viven solo aquí y en el artefacto: a la base va el hash.
        $generated = [];

        try {
            $pdo->beginTransaction();

            foreach ($rows as $row) {
                $type = $this->resolveType($row->get('type')) ?? UsersModel::TYPE_USER_GENERAL;
                $givenPassword = $row->get('password');
                $password = $givenPassword ?? generate_pass(12)['password'];

                $user = new UsersModel();
                $user->username = mb_strtolower((string) $row->get('username'));
                $user->email = mb_strtolower((string) $row->get('email'));
                $user->password = password_hash($password, \PASSWORD_DEFAULT);
                $user->firstname = UsersController::uppercaseInitials((string) $row->get('firstname'));
                $user->secondname = UsersController::uppercaseInitials((string) $row->get('secondname'));
                $user->firstLastname = UsersController::uppercaseInitials((string) $row->get('first_lastname'));
                $user->secondLastname = UsersController::uppercaseInitials((string) $row->get('second_lastname'));
                $user->type = $type;
                $user->status = UsersModel::STATUS_USER_ACTIVE;
                $user->failedAttempts = 0;
                $user->createdAt = new \DateTime();
                $user->modifiedAt = $user->createdAt;

                //Misma regla que el alta por formulario: apagado, la global (P384 a); encendido, sin caer en ella (P62): la fila
                //trae su código, o hereda la de quien importa, o no se guarda.
                if (UserTypes::requiresOrganization((int) $type) && !\Organizations\OrganizationsRoutes::enabled()) {
                    $user->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
                } elseif (UserTypes::requiresOrganization((int) $type)) {
                    $cell = $row->get('organization');
                    $given = self::organizationID($cell);
                    //Lo que la fila TRAE no se sustituye por lo heredado: si no resuelve, es un dato malo, no una falta.
                    if ($given === null && $cell !== null && trim($cell) !== '') {
                        throw new \RuntimeException('La fila ' . $row->position() . ' trae una organización que no existe: «' . $cell . '».');
                    }
                    $organization = $given ?? ($importerOrganization !== null ? (int) $importerOrganization : null);
                    if ($organization === null) {
                        throw new \RuntimeException('La fila ' . $row->position() . ' no tiene organización: ni la trae ni la hereda de quien importa.');
                    }
                    $user->organization = $organization;
                }

                //save() no rellena el id: se lee de la misma conexión, dentro de la transacción.
                if (!$user->save()) {
                    throw new \RuntimeException('No se guardó el usuario de la fila ' . $row->position() . '.');
                }
                $userID = (int) $user->getLastInsertID();
                if ($userID <= 0 || !UserProfileMapper::ensureFor($userID)) {
                    throw new \RuntimeException('No se creó el perfil del usuario de la fila ' . $row->position() . '.');
                }

                if ($givenPassword === null) {
                    $generated[] = [
                        'name' => trim(implode(' ', array_filter([$user->firstname, $user->secondname, $user->firstLastname, $user->secondLastname], fn($p) => is_string($p) && $p !== ''))),
                        'username' => $user->username,
                        'password' => $password,
                    ];
                }
            }

            $pdo->commit();

        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            log_exception($e);
            throw new ImportPersistException(__(self::LANG_GROUP, 'No se pudo guardar la importación; no se guardó ningún usuario.'));
        }

        if (count($generated) === 0) {
            return null;
        }

        return new ImportArtifacts(
            'credenciales-usuarios-' . date('Ymd-His') . '.html',
            'text/html',
            self::credentialsSheet($generated)
        );
    }

    /**
     * La organización que hereda una fila sin la suya: la de quien importa, o null si no tiene o está eliminada (P380).
     *
     * @return int|null
     */
    protected static function importerOrganizationID(): ?int
    {
        $importer = getLoggedFrameworkUser();
        $organization = $importer !== null && $importer->organization !== null ? (int) $importer->organization : null;
        return $organization !== null && OrganizationMapper::existsNotDeletedByID($organization) ? $organization : null;
    }

    /**
     * El id de la organización que nombra la celda, o null si no nombra ninguna que exista.
     *
     * Acepta el CÓDIGO público (`ORG` + 7 dígitos), que es lo que enseñan la plantilla y la documentación, y también
     * el id interno, por las plantillas que ya están repartidas.
     *
     * @param string|null $value
     * @return int|null
     */
    protected static function organizationID(?string $value): ?int
    {
        $value = $value === null ? '' : trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^-?\d+$/', $value) === 1) {
            return OrganizationMapper::existsNotDeletedByID((int) $value) ? (int) $value : null;
        }

        $code = mb_strtoupper($value);
        //Una eliminada, como una que no existe (P380), también por su código.
        $id = OrganizationMapper::codeIsWellFormed($code) ? OrganizationMapper::idByCode($code) : null;

        return $id !== null && OrganizationMapper::existsNotDeletedByID($id) ? $id : null;
    }

    /**
     * @param string|null $value
     * @return string|null
     */
    private function typeError(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $type = $this->resolveType($value);
        if ($type === null || !in_array($type, self::IMPORTABLE_TYPES, true)) {
            return sprintf(__(self::LANG_GROUP, 'Tipo: «%s» no se puede importar.'), $value);
        }
        //Nadie importa un tipo con tanta o más prioridad que la suya.
        $importer = getLoggedFrameworkUser();
        $importerPriority = $importer !== null ? UserTypes::priority((int) $importer->type) : null;
        if ($importerPriority === null || UserTypes::priority($type) >= $importerPriority) {
            return sprintf(__(self::LANG_GROUP, 'Tipo: no tienes permiso para importar usuarios de tipo «%s».'), $value);
        }
        return $this->creationError($type, $value);
    }

    /**
     * Lo que no ofrecería «Agregar usuario» tampoco se importa (H797): la regla es la suya, no una copia.
     *
     * @param int $type
     * @param string $shown Lo que se cita en el error: la celda, o la etiqueta del tipo por omisión.
     * @return string|null
     */
    private function creationError(int $type, string $shown): ?string
    {
        $importer = getLoggedFrameworkUser();
        if ($importer !== null && $this->importerModel?->id !== $importer->id) {
            //Una consulta por importación, no por fila.
            $this->importerModel = new UsersModel($importer->id);
        }
        if ($importer !== null && $this->importerModel !== null && UsersController::offersTypeToCreate($this->importerModel, $type)) {
            return null;
        }
        if (!UserTypes::isCreatable($type)) {
            return sprintf(__(self::LANG_GROUP, 'Tipo: «%s» no se puede crear en esta instalación.'), $shown);
        }
        return sprintf(__(self::LANG_GROUP, 'Tipo: no tienes permiso para importar usuarios de tipo «%s».'), $shown);
    }

    /**
     * Código numérico o etiqueta de UserTypes::labels(), sin mayúsculas; solo los que se pueden asignar en esta
     * instalación (UserTypes::assignableCodes()).
     *
     * @param string|null $value
     * @return int|null
     */
    private function resolveType(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $labels = array_intersect_key(UserTypes::labels(), array_flip(UserTypes::assignableCodes()));
        if (ctype_digit($value)) {
            return array_key_exists((int) $value, $labels) ? (int) $value : null;
        }
        foreach ($labels as $code => $name) {
            if (mb_strtolower($name) === mb_strtolower(trim($value))) {
                return (int) $code;
            }
        }
        return null;
    }

    /**
     * HTML autónomo, sin recursos externos: se descarga una vez y se imprime.
     *
     * @param array<int,array{name:string,username:string,password:string}> $cards
     * @return string
     */
    public static function credentialsSheet(array $cards): string
    {
        $e = fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $loginURL = (string) \PiecesPHP\UserSystem\Controllers\UsersController::routeName('form-login', [], true);
        $title = __(self::LANG_GROUP, 'Credenciales de acceso');

        $html = [];
        $html[] = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . $e($title) . '</title><style>';
        $html[] = 'body{font-family:sans-serif;margin:0;padding:1cm}.page{display:grid;grid-template-columns:1fr 1fr;gap:.5cm}';
        $html[] = '.card{border:1px dashed #555;padding:.5cm;break-inside:avoid}.card dt{font-weight:bold;margin-top:.2cm}.card dd{margin:0;font-family:monospace;font-size:14pt}';
        $html[] = '@media print{.page{break-after:page}.page:last-child{break-after:auto}}';
        $html[] = '</style></head><body>';
        foreach (array_chunk($cards, self::CARDS_PER_PAGE) as $page) {
            $html[] = '<section class="page">';
            foreach ($page as $card) {
                $html[] = '<div class="card"><dl>'
                    . '<dt>' . $e(__(self::LANG_GROUP, 'Nombre')) . '</dt><dd>' . $e($card['name']) . '</dd>'
                    . '<dt>' . $e(__(self::LANG_GROUP, 'Usuario')) . '</dt><dd>' . $e($card['username']) . '</dd>'
                    . '<dt>' . $e(__(self::LANG_GROUP, 'Contraseña')) . '</dt><dd>' . $e($card['password']) . '</dd>'
                    . '<dt>' . $e(__(self::LANG_GROUP, 'Inicio de sesión')) . '</dt><dd>' . $e($loginURL) . '</dd>'
                    . '</dl></div>';
            }
            $html[] = '</section>';
        }
        $html[] = '</body></html>';

        return implode("\n", $html);
    }
}
