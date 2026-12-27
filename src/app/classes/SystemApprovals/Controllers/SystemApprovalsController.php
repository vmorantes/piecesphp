<?php

/**
 * SystemApprovalsController.php
 */

namespace SystemApprovals\Controllers;

use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\AdminPanel\Controllers\AdminPanelController;
use PiecesPHP\AdminPanel\DashboardCard;
use PiecesPHP\AdminPanel\DashboardCardBody;
use PiecesPHP\AdminPanel\DashboardCardRegistry;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\CustomErrorsHandlers\CustomSlimErrorHandler;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItem;
use PiecesPHP\Core\Database\ORM\Statements\Critery\HavingItemGroup;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\HavingSegment;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Mailer;
use PiecesPHP\Core\Route;
use PiecesPHP\Core\RouteGroup;
use PiecesPHP\Core\Routing\ControllerRoutingTrait;
use PiecesPHP\Core\Routing\RequestRoute as Request;
use PiecesPHP\Core\Routing\ResponseRoute as Response;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\Core\Utilities\Helpers\DataTablesHelper;
use PiecesPHP\Core\Utilities\Helpers\RowActions;
use PiecesPHP\Core\Utilities\ReturnTypes\ResultOperations;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\MissingRequiredParameterException;
use PiecesPHP\Core\Validation\Parameters\Exceptions\ParsedValueException;
use PiecesPHP\Core\Validation\Parameters\Parameter;
use PiecesPHP\Core\Validation\Parameters\Parameters;
use PiecesPHP\Core\Validation\Validator;
use PiecesPHP\MailCatalog\Definitions\ApprovalStatusMail;
use PiecesPHP\Notifications\NotificationMessage;
use PiecesPHP\Notifications\Notifications;
use PiecesPHP\RoutingUtils\DefaultAccessControlModules;
use PiecesPHP\UserSystem\ORM\AvatarModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;
use PiecesPHP\UserSystem\UserTypes;
use Publications\Mappers\PublicationMapper;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Exceptions\DuplicateException;
use SystemApprovals\Exceptions\SafeException;
use SystemApprovals\Mappers\SystemApprovalsMapper;
use SystemApprovals\SystemApprovalsLang;
use SystemApprovals\SystemApprovalsRoutes;
use SystemApprovals\Util\SystemApprovalManager;

/**
 * SystemApprovalsController.
 *
 * @package     SystemApprovals\Controllers
 * @author      Vicsen Morantes <sir.vamb@gmail.com>
 * @copyright   Copyright (c) 2025
 */
class SystemApprovalsController extends AdminPanelController
{

    use ControllerRoutingTrait;

    /**
     * @var string
     */
    protected static $URLDirectory = 'system-approval';
    /**
     * @var string
     */
    protected static $baseRouteName = 'system-approval-admin';
    /**
     * @var string
     */
    protected static $title = 'Aprobación';

    /**
     * @var HelperController
     */
    protected $helpController = null;

    const BASE_VIEW_DIR = '';
    const BASE_JS_DIR = 'js';
    const BASE_CSS_DIR = 'css';
    const LANG_GROUP = SystemApprovalsLang::LANG_GROUP;

    const RESPONSE_SOURCE_STATIC_CACHE = 'STATIC_CACHE';
    const RESPONSE_SOURCE_NORMAL_RESULT = 'NORMAL_RESULT';
    const ENABLE_CACHE = true;

    public function __construct()
    {
        parent::__construct();

        $this->model = (new SystemApprovalsMapper())->getModel();

        $this->helpController = new HelperController($this->user, $this->getGlobalVariables());

        $this->setInstanceViewDir(__DIR__ . '/../Views/');

        add_global_asset(SystemApprovalsRoutes::staticRoute('globals-vars.css'), 'css');
        add_global_asset(SystemApprovalsRoutes::staticRoute(self::BASE_CSS_DIR . '/system-approval.css'), 'css');

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function approvalForm(Request $request, Response $response)
    {

        $elementID = $request->getAttribute('id', -1);
        $elementID = Validator::isInteger($elementID) ? (int) $elementID : -1;
        $approvalMapper = new SystemApprovalsMapper($elementID);
        //Sin registro, 404 aquí: más abajo getMapperInstance() recibiría null y daría 500.
        if ($approvalMapper->id === null) {
            throw new NotFoundException($request, $response);
        }
        $referenceMapper = SystemApprovalManager::getInstance()->getMapperInstance($approvalMapper->referenceTable, $approvalMapper->referenceValue);
        $approvalHandler = SystemApprovalManager::getInstance()->getHandler($approvalMapper->referenceTable);
        $currentUser = getLoggedFrameworkUserOrFail();

        $approvalMapperExists = $approvalMapper->id !== null;
        $hasApprovalHandler = $approvalHandler !== null;
        $hasReferenceMapper = $referenceMapper !== null && ($referenceMapper->id ?? null) !== null;
        $isSameUser = self::isOwnApproval($approvalMapper, $currentUser);

        if ($approvalMapperExists && $hasApprovalHandler && $hasReferenceMapper && !$isSameUser && self::canManage($approvalMapper, $currentUser)) {

            set_custom_assets([
                SystemApprovalsRoutes::staticRoute(self::BASE_JS_DIR . '/approval-form.js'),
            ], 'js');

            $action = self::routeName('actions-approval', ['id' => $approvalMapper->id]);
            $backLink = self::routeName('list');

            $title = strReplaceTemplate(__(self::LANG_GROUP, 'Aprobación de %1'), [
                '%1' => $approvalMapper->referenceAliasLangSensitive(),
            ]);
            $description = '';

            set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));

            $data = [];
            $data['action'] = $action;
            $data['langGroup'] = self::LANG_GROUP;
            $data['approvalMapper'] = $approvalMapper;
            $data['title'] = $title;
            $data['description'] = $description;
            $data['breadcrumbs'] = [
                __(self::LANG_GROUP, 'Inicio') => [
                    'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
                ],
                __(self::LANG_GROUP, 'Aprobaciones') => [
                    'url' => $backLink,
                ],
                $title,
            ];
            $formByType = [
                UsersModel::TABLE => 'forms/approval-profile-user',
                OrganizationMapper::TABLE => 'forms/approval-profile-organization',
            ];
            //Con Publicaciones apagado, una aprobación vieja de una publicación no se abre: su mapper leería una tabla que puede no existir (H368).
            if (\Publications\PublicationsRoutes::ENABLE) {
                $formByType[PublicationMapper::TABLE] = 'forms/approval-publications';
            }

            $this->helpController->render('panel/layout/header');
            if (array_key_exists($approvalMapper->referenceTable, $formByType)) {
                $this->render($formByType[$approvalMapper->referenceTable], $data);
            } else {
                echo $approvalMapper->referenceTable;
            }
            $this->helpController->render('panel/layout/footer');
        } else {
            throw new NotFoundException($request, $response);
        }

        return $response;

    }

    /**
     * @param Request $request
     * @param Response $response
     * @return void
     */
    public function listView(Request $request, Response $response)
    {

        $processTableLink = self::routeName('datatables');

        $title = __(self::LANG_GROUP, 'Aprobaciones');
        $description = '';

        set_title($title . (mb_strlen($description) > 0 ? " - {$description}" : ''));
        $referencesAliasesOptions = array_to_html_options(SystemApprovalsMapper::getReferencesAliasesForSelect('', '', true));
        $elapsepDaysOptions = array_to_html_options(SystemApprovalsMapper::getElapsepDaysExistentsForSelect('', '', true));
        $data = [];
        $data['processTableLink'] = $processTableLink;
        $data['referencesAliasesOptions'] = $referencesAliasesOptions;
        $data['elapsepDaysOptions'] = $elapsepDaysOptions;
        $data['langGroup'] = self::LANG_GROUP;
        $data['title'] = $title;
        $data['description'] = $description;
        $data['breadcrumbs'] = [
            __(self::LANG_GROUP, 'Inicio') => [
                'url' => \PiecesPHP\AdminPanel\Controllers\AdminPanelController::routeName(''),
            ],
            $title,
        ];

        set_custom_assets([
            SystemApprovalsRoutes::staticRoute(self::BASE_JS_DIR . '/list.js'),
        ], 'js');

        $this->helpController->render('panel/layout/header');
        $this->render('list', $data);
        $this->helpController->render('panel/layout/footer');

    }

    /**
     * Aprobación/Rechazo
     *
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function approvalAction(Request $request, Response $response)
    {

        //El alcance, ANTES del try: fuera de él, 404 como el formulario, sin escribir ni enviar correo.
        $approvalID = $request->getAttribute('id', null);
        $approvalElement = new SystemApprovalsMapper(Validator::isInteger($approvalID) ? (int) $approvalID : -1);
        //Y lo propio, con la regla del formulario: un rechazado no aprueba su propia fila (pendientes.md 392).
        $currentUser = getLoggedFrameworkUserOrFail();
        if ($approvalElement->id !== null && (!self::canManage($approvalElement, $currentUser) || self::isOwnApproval($approvalElement, $currentUser))) {
            throw new NotFoundException($request, $response);
        }

        //──── Entrada ───────────────────────────────────────────────────────────────────────────

        //Definición de validaciones y procesamiento
        $expectedParameters = new Parameters([
            new Parameter(
                'approvalStatus',
                null,
                function ($value) {
                    $valid = is_string($value) && mb_strlen(trim($value)) > 0;
                    $allowedStatuses = array_keys(SystemApprovalsMapper::statuses());
                    if ($valid) {
                        $valid = in_array($value, $allowedStatuses);
                        if (!$valid) {
                            throw new SafeException(__(self::LANG_GROUP, 'El estado que intenta asignar no es válido.'));
                        }
                    }
                    return $valid;
                },
                true,
                function ($value) {
                    return is_string($value) && mb_strlen(trim($value)) > 0 ? $value : Config::get_default_lang();
                }
            ),
            new Parameter(
                'reason',
                '',
                function ($value) {
                    return is_string($value) || is_null($value);
                },
                true,
                function ($value) {
                    return is_string($value) ? clean_string($value) : '';
                }
            ),
        ]);

        //Obtención de datos
        $inputData = $request->getParsedBody();

        //Asignación de datos para procesar
        $expectedParameters->setInputValues(is_array($inputData) ? $inputData : []);

        //──── Estructura de respuesta ───────────────────────────────────────────────────────────

        $resultOperation = new ResultOperations([], __(self::LANG_GROUP, 'Aprobación'));
        $resultOperation->setSingleOperation(true); //Se define que es de una única operación

        //Valores iniciales de la respuesta
        $resultOperation->setSuccessOnSingleOperation(false);
        $resultOperation->setValue('redirect', false);
        $resultOperation->setValue('redirect_to', null);
        $resultOperation->setValue('reload', false);

        //Mensajes de respuesta
        $notExistsMessage = __(self::LANG_GROUP, 'No existe el elemento que intenta modificar.');
        $successEditMessage = __(self::LANG_GROUP, 'Contenido actualizado');
        $unknowErrorMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido.');
        $mailFailedMessage = __(self::LANG_GROUP, 'Contenido actualizado. El aviso por correo no pudo enviarse; si lo reporta, indique la referencia {REFERENCE}.');
        $unknowErrorWithValuesMessage = __(self::LANG_GROUP, 'Ha ocurrido un error desconocido al procesar los valores ingresados.');

        //──── Acciones ──────────────────────────────────────────────────────────────────────────
        try {

            //Intenta validar, si todo sale bien el código continúa
            $expectedParameters->validate();

            //Información del formulario
            /**
             * @var int $id
             * @var string $approvalStatus
             * @var string $reason
             */
            $id = Validator::isInteger($request->getAttribute('id', null)) ? (int) $request->getAttribute('id', null) : -1;
            $approvalStatus = $expectedParameters->getValue('approvalStatus');
            $reason = $expectedParameters->getValue('reason');

            try {

                $mapper = new SystemApprovalsMapper((int) $id);
                $exists = !is_null($mapper->id);

                if ($exists) {

                    $currentUser = getLoggedFrameworkUserOrFail();
                    $previousStatus = $mapper->status;
                    $contactUser = SystemApprovalManager::getInstance()->getContactUser($mapper);

                    if ($previousStatus != $approvalStatus) {
                        $mapper->approvalBy = $currentUser->id;
                        $mapper->approvalAt = new \DateTime();
                        $mapper->status = $approvalStatus;
                        $mapper->reason = $reason;
                        SystemApprovalManager::getInstance()->updateStatus($mapper);
                    }

                    $updated = $mapper->update();
                    $resultOperation->setSuccessOnSingleOperation($updated);

                    if ($updated) {
                        //El aviso es un efecto, no la condición: la aprobación ya está guardada y
                        //ninguna transacción la deshace, así que su fallo NO puede negarla.
                        $noticeReference = null;
                        //Envío de correo - INICIO
                        //Solo si el estado cambia: un POST repetido no repite el correo.
                        if ($contactUser !== null && $previousStatus != $approvalStatus && self::noticeCanReach($contactUser)) {
                            try {
                                //El asunto y el cuerpo, con su definición del catálogo de correos: la misma que pinta la vista previa.
                                $mailDefinition = new ApprovalStatusMail((string) $mapper->status);
                                $mailData = [
                                    'name' => (string) $contactUser->getFullName(),
                                    'contentName' => __(self::LANG_GROUP, $mapper->referenceAlias),
                                    'reason' => (string) $reason,
                                    'renderer' => $this->helpController,
                                ];
                                $mailer = new Mailer();
                                $mailConfig = new MailConfig;
                                $subject = $mailDefinition->subject($mailData);
                                $mailer->setFrom($mailConfig->user(), $mailConfig->name());
                                $mailer->addAddress($contactUser->email, $contactUser->getFullName());
                                $mailer->isHTML(true);
                                $mailer->Subject = mb_convert_encoding($subject, 'UTF-8');
                                $mailer->Body = $mailDefinition->render($mailData);
                                if (!$mailer->checkSettedSMTP()) {
                                    $mailer->asSystemMailer();
                                }
                                $mailer->send();

                            } catch (\Exception $e) {

                                //La referencia va al registro Y a la pantalla: callarla sería el defecto contrario.
                                $noticeReference = log_exception($e);

                            }
                        }
                        //Envío de correo - FIN
                        //Y en la campana, a la misma persona: sin depender de que su correo llegue. No lanza.
                        if ($contactUser !== null && $previousStatus != $approvalStatus && !UsersModel::isSystemUser($contactUser->id !== null ? (int) $contactUser->id : null)) {
                            //RETORNO-IGNORADO: cuántas se crearon no cambia la respuesta.
                            self::notifyResolution($contactUser, $mapper, (string) $reason);
                        }

                        $resultOperation
                            ->setMessage($noticeReference === null ? $successEditMessage : strReplaceTemplate($mailFailedMessage, [
                                '{REFERENCE}' => $noticeReference,
                            ]))
                            ->setValue('reload', false)
                            ->setValue('redirect', true)
                            ->setValue('redirect_to', self::routeName('list'));

                    } else {

                        $resultOperation->setMessage($unknowErrorMessage);

                    }

                } else {

                    $resultOperation->setMessage($notExistsMessage);

                }

            } catch (SafeException|DuplicateException $e) {

                $resultOperation->setMessage($e->getMessage());

            } catch (\Exception $e) {
                $reference = log_exception($e);

                $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

            }

        } catch (SafeException $e) {

            $resultOperation->setMessage($e->getMessage());

        } catch (ParsedValueException $e) {

            $resultOperation->setMessage($unknowErrorWithValuesMessage);
            log_exception($e);

        } catch (MissingRequiredParameterException|InvalidParameterValueException $e) {

            $resultOperation->setMessage($e->getMessage());
            log_exception($e);

        } catch (\Exception $e) {
            $reference = log_exception($e);

            $resultOperation->setMessage(CustomSlimErrorHandler::genericMessage($reference));

        }

        return $response->withJson($resultOperation);
    }

    /**
     * @param Request $request
     * @param Response $response
     * @return Response
     */
    public function dataTables(Request $request, Response $response)
    {
        //LISTA BLANCA REAL, y sale del CONTRATO de los handlers, no de la base: cada uno declara
        //en `getContentTypes()` todos los textos que puede escribir. Ver T162.
        $referenceAliasFilter = $request->getQueryParam('referenceAlias', null);
        $referenceAliasFilter = is_string($referenceAliasFilter) && mb_strlen(trim($referenceAliasFilter)) > 0 ? trim($referenceAliasFilter) : null;
        $tiposConocidos = SystemApprovalManager::getInstance()->getContentTypes();
        $referenceAliasFilter = in_array($referenceAliasFilter, $tiposConocidos, true) ? $referenceAliasFilter : null;
        //SE VALIDABA COMO CADENA Y SE USABA COMO NÚMERO en `elapsedDays >= {$…}`, sin comillas.
        //Son dos defectos: el de tipo y el de SQL. `isInteger` cierra los dos. Ver T155.
        $elapsedDaysFilter = $request->getQueryParam('elapsedDays', null);
        $elapsedDaysFilter = Validator::isInteger($elapsedDaysFilter) ? (int) $elapsedDaysFilter : null;

        $currentUser = getLoggedFrameworkUserOrFail();
        $currentUserID = $currentUser->id;
        $currentUserType = $currentUser->type;
        $currentOrganizationID = $currentUser->organization;
        $table = SystemApprovalsMapper::TABLE;
        $tableUsers = UsersModel::TABLE;
        $pending = SystemApprovalsMapper::STATUS_PENDING;
        $approved = SystemApprovalsMapper::STATUS_APPROVED;
        $baseOrgID = OrganizationMapper::INITIAL_ID_GLOBAL;
        //POR MARCADOR, con `where_segment`. La lista blanca de arriba cierra el DOMINIO y el
        //marcador cierra el MECANISMO: aquí hacen falta las dos.
        $whereItems = [
            new WhereItem("{$table}.status", WhereItem::EQUAL_OPERATOR, $pending, WhereItem::AND_OPERATOR),
        ];
        //Un grupo por criterio, todos por marcador: HAVING (C1) AND (C2) AND …
        $havingSegment = new HavingSegment();
        //AGRUPADO a propósito: sin paréntesis, el AND de los demás criterios se pegaba solo a `= 1`
        //y un NULL se los saltaba todos. El IS NULL se queda por si el alias llega a poder serlo.
        $havingSegment->addGroup(new HavingItemGroup([
            new HavingItem('referenceIsActive', HavingItem::IS_NULL_OPERATOR, '', HavingItem::OR_OPERATOR),
            new HavingItem('referenceIsActive', HavingItem::EQUAL_OPERATOR, 1, HavingItem::AND_OPERATOR),
        ]));
        //Verifica que exista la referencia
        $havingSegment->addGroup(new HavingItemGroup([
            new HavingItem('referenceCreatedBy', HavingItem::IS_NOT_NULL_OPERATOR, '', HavingItem::AND_OPERATOR),
        ]));
        //Oculta lo propio salvo a CAN_APPROVAL_SELF. El (int) hace falta: la comparación es estricta.
        if (!in_array((int) $currentUserType, SystemApprovalsMapper::CAN_APPROVAL_SELF, true)) {
            $havingSegment->addGroup(new HavingItemGroup([
                new HavingItem('referenceCreatedBy', HavingItem::NOT_EQUAL_OPERATOR, $currentUserID, HavingItem::AND_OPERATOR),
            ]));
        }
        //Oculta los perfiles que sean de organizaciones ya aprobadas, salvo el que espera su propia aprobación
        $havingSegment->addGroup(new HavingItemGroup([
            new HavingItem("{$table}.referenceTable", HavingItem::NOT_EQUAL_OPERATOR, $tableUsers, HavingItem::OR_OPERATOR),
            new HavingItem('referenceOrganization', HavingItem::IS_NULL_OPERATOR, '', HavingItem::OR_OPERATOR),
            new HavingItem('referenceOrganization', HavingItem::EQUAL_OPERATOR, $baseOrgID, HavingItem::OR_OPERATOR),
            new HavingItem('referenceOrtanizationApprovalValue', HavingItem::NOT_EQUAL_OPERATOR, $approved, HavingItem::OR_OPERATOR),
            new HavingItem('referenceAwaitsOwnApproval', HavingItem::EQUAL_OPERATOR, 1, HavingItem::AND_OPERATOR),
        ]));

        //La autoridad sobre el tipo, como canManage(), en LISTA BLANCA: un tipo sin etiqueta en UserTypes no se lista. Un `=` por
        //tipo (IN no va por marcador): (no es un perfil) OR (tipo = a) OR (tipo = b)…
        $actorModel = new UsersModel((int) $currentUserID);
        $authorityItems = [new HavingItem("{$table}.referenceTable", HavingItem::NOT_EQUAL_OPERATOR, $tableUsers, HavingItem::OR_OPERATOR)];
        foreach (UserTypes::codes() as $type) {
            if ($actorModel->hasPriorityOver($type)) {
                $authorityItems[] = new HavingItem('referenceUserType', HavingItem::EQUAL_OPERATOR, $type, HavingItem::OR_OPERATOR);
            }
        }
        //Su organización y que sea su encargado los pone C5, más abajo.
        if (self::resolvesOwnTypeAsManager((int) $currentUserType)) {
            $authorityItems[] = new HavingItem('referenceAwaitsOwnApproval', HavingItem::EQUAL_OPERATOR, 1, HavingItem::OR_OPERATOR);
        }
        //EL ÚLTIMO CIERRA EN AND, como generateHavingGroup(): el grupo se une a lo que le sigue con el operador de su último
        //criterio, y con OR la búsqueda, elapsedDays o C5 anularían todos los filtros de antes.
        $authorityItems[count($authorityItems) - 1]->setAfterOperator(HavingItem::AND_OPERATOR);
        $havingSegment->addGroup(new HavingItemGroup($authorityItems));

        //Verificar permisos sobre organization
        if ($currentUser !== null) {
            $currentOrganizationID ??= -1;
            $canModifyOrganizations = OrganizationMapper::canModifyAnyOrganization($currentUserType);
            $canApprovalAll = in_array($currentUserType, SystemApprovalsMapper::CAN_APPROVAL_ALL);
            //Como canManage(): una organización desactivada no se ofrece a quien no puede modificar organizaciones.
            if (!$canModifyOrganizations) {
                $havingSegment->addGroup(new HavingItemGroup([
                    new HavingItem('referenceOrganizationStatus', HavingItem::IS_NULL_OPERATOR, '', HavingItem::OR_OPERATOR),
                    new HavingItem('referenceOrganizationStatus', HavingItem::NOT_EQUAL_OPERATOR, OrganizationMapper::INACTIVE, HavingItem::AND_OPERATOR),
                ]));
            }
            if (!$canModifyOrganizations && !$canApprovalAll) {
                $havingSegment->addGroup(new HavingItemGroup([
                    new HavingItem('referenceOrganization', HavingItem::EQUAL_OPERATOR, $currentOrganizationID, HavingItem::AND_OPERATOR),
                    new HavingItem('referenceOrganizationAdministrator', HavingItem::EQUAL_OPERATOR, $currentUser->id, HavingItem::AND_OPERATOR),
                ]));
            }
        }

        if ($referenceAliasFilter !== null) {
            $whereItems[] = new WhereItem("{$table}.referenceAlias", WhereItem::EQUAL_OPERATOR, $referenceAliasFilter, WhereItem::AND_OPERATOR);
        }

        if ($elapsedDaysFilter !== null && $elapsedDaysFilter != '-1') {
            $havingSegment->addGroup(new HavingItemGroup([
                new HavingItem('elapsedDays', HavingItem::GREATER_OR_EQUAL_OPERATOR, $elapsedDaysFilter, HavingItem::AND_OPERATOR),
            ]));
        }

        $whereSegment = new WhereSegment($whereItems);

        $selectFields = SystemApprovalsMapper::fieldsToSelect('%Y-%m-%d %h:%i:%s %p');

        $columnsOrder = [
            'elapsedDays',
            'referenceAlias',
            'referenceDateFormat',
            'referenceUserFullName',
        ];

        $customOrder = [
            'referenceDate' => 'ASC',
        ];

        DataTablesHelper::setTablePrefixOnOrder(false);
        DataTablesHelper::setTablePrefixOnSearch(false);

        $result = DataTablesHelper::process([

            'where_segment' => $whereSegment,
            'having_segment' => $havingSegment,
            'select_fields' => $selectFields,
            'columns_order' => $columnsOrder,
            'custom_order' => $customOrder,
            'mapper' => new SystemApprovalsMapper(),
            'request' => $request,
            'on_set_data' => function ($e) {

                $mapper = SystemApprovalsMapper::objectToMapper($e, true);

                $hasApprovalForm = self::allowedRoute('forms-approval', ['id' => $e->id]);
                $buttons = $hasApprovalForm ? RowActions::cell(RowActions::action(__(self::LANG_GROUP, 'Revisar'), self::routeName('forms-approval', ['id' => $e->id]), 'clipboard check')) : '';
                $columns = [];

                $avatar = AvatarModel::getAvatar($e->referenceCreatedBy);
                $avatar ??= baseurl('statics/images/default-avatar.png');
                $avatar = "<img class='ui avatar image' src='" . escape_html($avatar) . "' alt=''>";
                //El nombre lo edita el propio usuario y no se limpia al entrar: se escapa al salir.
                $fullName = htmlspecialchars((string) $e->referenceUserFullName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $userName = "<span class='name'>{$fullName}</span>";

                //El listado selecciona todas las columnas del mapper, así que objectToMapper() no da null aquí.
                $columns[] = $mapper !== null ? $mapper->getTimeTag() : '';
                $columns[] = __(self::LANG_GROUP, $e->referenceAlias);
                $columns[] = $e->referenceDateFormat;
                $columns[] = "<div class='user-info'>{$avatar} {$userName}</div>";
                $columns[] = $buttons;
                return $columns;
            },

        ]);

        return $response->withJson($result->getValues());
    }

    /**
     * Si el usuario de contacto de la fila es el de la sesión, salvo el principal: ni su formulario ni su acción.
     *
     * Sin manejador (una tabla que nadie gestiona) o sin lo aprobado no hay contacto, y da false: canManage() y el 404 del
     * formulario responden por su lado.
     *
     * @param SystemApprovalsMapper $element
     * @param UserDataPackage $user
     * @return bool
     */
    private static function isOwnApproval(SystemApprovalsMapper $element, UserDataPackage $user): bool
    {
        $manager = SystemApprovalManager::getInstance();
        $referenceMapper = $manager->getMapperInstance($element->referenceTable, $element->referenceValue);
        $approvalHandler = $manager->getHandler($element->referenceTable);
        $hasReferenceMapper = $referenceMapper !== null && ($referenceMapper->id ?? null) !== null;
        $contactUser = $approvalHandler !== null && $hasReferenceMapper ? $approvalHandler::getContactUser($referenceMapper) : null;
        return $contactUser !== null && $contactUser->id == $user->id && $user->type != UsersModel::TYPE_USER_ROOT;
    }

    /**
     * Si a quien es de ese tipo se le ofrecen, además, los perfiles de su mismo tipo que esperan su propia aprobación. SOLO
     * aquí: el tipo no tiene autoridad sobre sí mismo (UsersModel::hasPriorityOver()) y así sigue para editar usuarios. Se
     * limita a los que C5 recorta a la organización de la que son el encargado.
     *
     * @param int $userType
     * @return bool
     */
    private static function resolvesOwnTypeAsManager(int $userType): bool
    {
        return $userType === UsersModel::TYPE_USER_ADMIN_ORG
            && !OrganizationMapper::canModifyAnyOrganization($userType)
            && !in_array($userType, SystemApprovalsMapper::CAN_APPROVAL_ALL);
    }

    /**
     * Si el usuario puede ver y resolver el elemento: C3, C5 y la autoridad sobre el tipo del perfil, como el listado,
     * aplicados en PHP; a los limitados por C5, además lo pendiente, C1 y C4.
     *
     * Las rutas dejan entrar a más tipos de los que pueden aprobarlo todo: el alcance lo pone esto.
     *
     * @param SystemApprovalsMapper $element Cargado por id, con los campos de fieldsToSelect()
     * @param UserDataPackage $user
     * @return bool
     */
    public static function canManage(SystemApprovalsMapper $element, UserDataPackage $user): bool
    {
        $record = $element->getExtendedElement();
        if ($record === null) {
            return false;
        }
        //Lo que su manejador excluye cuenta como inexistente para todos los tipos.
        $handler = SystemApprovalManager::getInstance()->getHandler((string) $element->referenceTable);
        if ($handler !== null && SystemApprovalManager::handlerExcludes($handler, (int) $element->referenceValue)) {
            return false;
        }
        $userType = (int) $user->type;
        //Un administrador de organización que espera su propia aprobación: la misma columna que filtra el listado.
        $awaitsOwnApproval = (int) $record->referenceAwaitsOwnApproval === 1;
        //C3: lo propio, solo CAN_APPROVAL_SELF.
        if (!in_array($userType, SystemApprovalsMapper::CAN_APPROVAL_SELF, true) && (string) $record->referenceCreatedBy === (string) $user->id) {
            return false;
        }
        //La fila de un perfil, solo con autoridad sobre su tipo: un institucional no resuelve la del principal ni la de un
        //administrador general, como no puede editarlos.
        if ((string) $element->referenceTable === UsersModel::TABLE) {
            $subject = new UsersModel((int) $element->referenceValue);
            //Lista blanca, como el listado: un tipo sin etiqueta en UserTypes no se resuelve, tampoco por id.
            if ($subject->id === null || !array_key_exists((int) $subject->type, UserTypes::labels())) {
                return false;
            }
            if (!(new UsersModel((int) $user->id))->hasPriorityOver((int) $subject->type) && !($awaitsOwnApproval && self::resolvesOwnTypeAsManager($userType))) {
                return false;
            }
        }
        //Una organización desactivada, solo quien puede modificar organizaciones: aprobarla la reactiva.
        $canModifyOrganizations = OrganizationMapper::canModifyAnyOrganization($userType);
        $organizationStatus = $record->referenceOrganizationStatus ?? null;
        if (!$canModifyOrganizations && $organizationStatus !== null && (int) $organizationStatus === OrganizationMapper::INACTIVE) {
            return false;
        }
        //C5: sin permiso global, la organización del creador es la suya y él es su administrador.
        $canApprovalAll = in_array($userType, SystemApprovalsMapper::CAN_APPROVAL_ALL);
        if (!$canModifyOrganizations && !$canApprovalAll) {
            //Y lo que el listado exige a todos: pendiente, C1 (referencia activa) y C4 (perfiles de organizaciones sin aprobar).
            //Los que lo aprueban todo quedan fuera a propósito: pueden volver a resolver.
            $isPending = $record->status == SystemApprovalsMapper::STATUS_PENDING;
            $isActive = $record->referenceIsActive === null || (int) $record->referenceIsActive === 1;
            $passesC4 = $awaitsOwnApproval
                || $record->referenceTable != UsersModel::TABLE
                || $record->referenceOrganization === null
                || (string) $record->referenceOrganization === (string) OrganizationMapper::INITIAL_ID_GLOBAL
                || ($record->referenceOrtanizationApprovalValue !== null && $record->referenceOrtanizationApprovalValue != SystemApprovalsMapper::STATUS_APPROVED);
            if (!$isPending || !$isActive || !$passesC4) {
                return false;
            }
            //En UserDataPackage, isset() da false aunque haya organización, y `??` sí devuelve el valor (medido):
            //no cambies uno por otro.
            $organizationID = $user->organization;
            $organizationID ??= -1;
            return (string) $record->referenceOrganization === (string) $organizationID
                && (string) $record->referenceOrganizationAdministrator === (string) $user->id;
        }
        return true;
    }

    /**
     * La notificación de una aprobación resuelta (ADR 0073), a la misma persona que el correo y con lo mismo que dice.
     * Sin destino: ningún controlador da el nombre de la ruta de lo aprobado. Nunca lanza.
     *
     * @param UsersModel $contactUser
     * @param SystemApprovalsMapper $approval
     * @param string $reason
     * @return int Cuántas creó
     */
    public static function notifyResolution(UsersModel $contactUser, SystemApprovalsMapper $approval, string $reason): int
    {
        $status = (string) $approval->status;
        $current = getLoggedFrameworkUser();
        $realActorID = \PiecesPHP\UserSystem\Authentication\Impersonation::rootOriginalID() ?? ($current !== null ? (int) $current->id : null);
        //Solo aprobada o rechazada, y nunca a quien resuelve lo suyo.
        if ($contactUser->id === null || !in_array($status, [SystemApprovalsMapper::STATUS_APPROVED, SystemApprovalsMapper::STATUS_REJECTED], true) || (int) $contactUser->id === $realActorID) {
            return 0;
        }
        $params = ['{NAME}' => (string) $contactUser->getFullName(), '{CONTENT_NAME}' => (string) $approval->referenceAlias, '{REASON}' => trim($reason)];
        try {
            //Con argumentos con nombre y claves literales: así las ve bin/censo-claves-huerfanas.
            $message = match (true) {
                $status === SystemApprovalsMapper::STATUS_APPROVED => new NotificationMessage(
                    kind: 'approval-resolved',
                    level: NotificationMessage::LEVEL_SUCCESS,
                    langGroup: self::LANG_GROUP,
                    titleKey: 'Tu contenido fue aprobado',
                    bodyKey: "Sr(a). {NAME}, le informamos que su contenido \"{CONTENT_NAME}\" ha sido aprobado",
                    params: $params,
                ),
                trim($reason) !== '' => new NotificationMessage(
                    kind: 'approval-resolved',
                    level: NotificationMessage::LEVEL_WARNING,
                    langGroup: self::LANG_GROUP,
                    titleKey: 'Tu contenido fue rechazado',
                    bodyKey: "Sr(a). {NAME}, le informamos que su contenido \"{CONTENT_NAME}\" ha sido rechazado. Motivo: {REASON}",
                    params: $params,
                ),
                default => new NotificationMessage(
                    kind: 'approval-resolved',
                    level: NotificationMessage::LEVEL_WARNING,
                    langGroup: self::LANG_GROUP,
                    titleKey: 'Tu contenido fue rechazado',
                    bodyKey: "Sr(a). {NAME}, le informamos que su contenido \"{CONTENT_NAME}\" ha sido rechazado",
                    params: $params,
                ),
            };
            return Notifications::notify((int) $contactUser->id, $message);
        } catch (\Throwable $e) {
            //RETORNO-IGNORADO: la referencia no la necesita nadie; la aprobación ya está guardada.
            log_exception($e);
            return 0;
        }
    }

    /**
     * Si el aviso de una aprobación puede llegarle: ni el usuario de sistema ni una dirección `.invalid` (RFC 2606, que
     * nunca entrega) reciben correo; se omite sin error, y la aprobación sigue guardada.
     *
     * @param UsersModel $user
     * @return bool
     */
    public static function noticeCanReach(UsersModel $user): bool
    {
        return !UsersModel::isSystemUser($user->id !== null ? (int) $user->id : null)
            && !str_ends_with(mb_strtolower(trim((string) $user->email)), '.invalid');
    }

    /**
     * @inheritDoc
     */
    public function render(string $name = "index", array $data = [], bool $mode = true, bool $format = false)
    {
        $name = mb_strlen(self::BASE_VIEW_DIR) > 0 ? self::BASE_VIEW_DIR . '/' . trim($name, '/') : trim($name, '/');
        return parent::render($name, $data, $mode, $format);
    }

    /**
     * Verificar si una ruta es permitida y determinar pasos para permitirla o no
     *
     * Aquí no se compara el `id` con el del usuario: es el de la aprobación. Lo propio lo niega isOwnApproval(), en el
     * formulario y en la acción.
     *
     * @param string $name
     * @param string $route
     * @param array $params
     * @return bool
     */
    protected static function _allowedRoute(string $name, string $route, array $params = [])
    {
        return true;
    }

    /**
     * La tarjeta «Tareas pendientes» del inicio: las aprobaciones que ESTE usuario puede resolver. Las cuenta el propio
     * listado (dataTables()), con una petición interna, para que la autoridad sea exactamente la suya. Sin ninguna, no
     * se ve.
     *
     * @return void
     */
    public static function registerDashboardCard(): void
    {
        DashboardCardRegistry::register(new DashboardCard(
            'pending-tasks',
            __(self::LANG_GROUP, 'Tareas pendientes'),
            'clipboard check',
            self::$baseRouteName . '-list',
            function (UserDataPackage $user): ?DashboardCardBody {
                $columns = [];
                for ($c = 0; $c < 5; $c++) {
                    $columns[] = ['data' => $c, 'name' => '', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']];
                }
                $request = (new Request('GET', (new UriFactory())->createUri('http://localhost/'), new Headers(), [], [], (new StreamFactory())->createStream('')))
                    ->withQueryParams(['draw' => 1, 'start' => 0, 'length' => 1, 'columns' => $columns, 'order' => [['column' => 0, 'dir' => 'asc']], 'search' => ['value' => '', 'regex' => 'false']]);
                $data = (new SystemApprovalsController())->dataTables($request, new Response())->getRawJsonDataInserted();
                $pending = is_array($data) ? (int) ($data['recordsFiltered'] ?? 0) : 0;
                return $pending > 0 ? DashboardCardBody::numbers(
                    [
                        ['value' => $pending, 'concept' => __(self::LANG_GROUP, 'por revisar'), 'icon' => 'clipboard check'],
                    ],
                    __(self::LANG_GROUP, 'Ver las aprobaciones'),
                    self::routeName('list')
                ) : null;
            },
            20,
            help: __(self::LANG_GROUP, 'Las aprobaciones que puedes resolver tú.')
        ));
    }

    /**
     * @param RouteGroup $group
     * @return RouteGroup
     */
    public static function routes(RouteGroup $group)
    {
        $routes = [];

        $groupSegmentURL = $group->getGroupSegment();

        $lastIsBar = last_char($groupSegmentURL) == '/';
        $startRoute = ($lastIsBar ? '' : '/') . self::$URLDirectory;

        $classname = self::class;

        /**
         * @var int[]
         */
        $allRoles = UserTypes::codes();

        //Permisos
        $list = $allRoles;
        //El administrador de organización entra; su alcance lo pone canManage(), no la ruta.
        $approval = [
            UsersModel::TYPE_USER_ROOT,
            UsersModel::TYPE_USER_ADMIN_GRAL,
            UsersModel::TYPE_USER_INSTITUCIONAL,
            UsersModel::TYPE_USER_ADMIN_ORG,
        ];
        $routes = [

            //──── GET ───────────────────────────────────────────────────────────────────────────────
            //HTML
            new Route( //Vista del listado
                "{$startRoute}/list[/]",
                $classname . ':listView',
                self::$baseRouteName . '-list',
                'GET',
                true,
                null,
                $approval
            ),
            new Route( //Formulario de crear
                "{$startRoute}/forms/approval/{id}[/]",
                $classname . ':approvalForm',
                self::$baseRouteName . '-forms-approval',
                'GET',
                true,
                null,
                $approval
            ),

            //JSON
            new Route( //Datos para datatables
                "{$startRoute}/datatables[/]",
                $classname . ':dataTables',
                self::$baseRouteName . '-datatables',
                'GET',
                true,
                null,
                $approval
            ),

            //──── POST ──────────────────────────────────────────────────────────────────────────────

            new Route( //Acción de crear
                "{$startRoute}/action/approval/{id}[/]",
                $classname . ':approvalAction',
                self::$baseRouteName . '-actions-approval',
                'POST',
                true,
                null,
                $approval
            ),

        ];

        $group->register($routes);

        $group->addMiddleware(function (\PiecesPHP\Core\Routing\RequestRoute $request, $handler) {
            return (new DefaultAccessControlModules(self::$baseRouteName . '-', function (string $name, array $params) {
                return self::routeName($name, $params);
            }))->getResponse($request, $handler);
        });

        return $group;
    }
}
