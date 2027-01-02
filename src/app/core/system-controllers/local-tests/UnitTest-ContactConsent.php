<?php

//Las acciones de verdad, en proceso y dentro de una transacción que se deshace. Ningún correo sale: va retenido, al buzón en disco.
//@areas src/app/classes/Newsletter/
//@requires-module Newsletter\NewsletterRoutes
//Necesita ext-intl (los dominios con eñe): sin ella no corre, y lo dice.

use App\Controller\ContactFormsController;
use Newsletter\Controllers\NewsletterController;
use Newsletter\Mappers\NewsletterSuscriberMapper;
use Newsletter\NewsletterRoutes;
use Newsletter\Seeds\NewsletterSuscribersSeeder;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\ConfigHelpers\MailConfig;
use PiecesPHP\Core\CustomErrorsHandlers\GenericHandler;
use PiecesPHP\Core\Email\MailDelivery;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\GoogleReCaptchaV3\Controllers\GoogleReCaptchaV3Controller;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\SystemStatus\Mappers\MailLogMapper;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Authentication\OTPRateLimiter;
use PiecesPHP\UserSystem\ORM\LoginAttemptsModel;
use PiecesPHP\UserSystem\ORM\UsersModel;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Terminal\Seeding\SeedContext;

CliActions::make('unit-tests:core/contact-consent', function ($args) {

    echoTerminal("\e[33m[TEST:ContactConsent] Quien escribe o se suscribe queda registrado con su decisión y su historial\e[39m");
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
    $balance = function () use (&$passed, &$failed): array {
        $total = $passed + $failed;
        echoTerminal(' ');
        echoTerminal($failed === 0
            ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
            : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
        return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];
    };
    if (!extension_loaded('intl')) {
        echoTerminal("   \e[33m[OMITIDA]\e[39m toda la suite: a este PHP le falta la extensión intl, y sin ella un dominio con eñe no se convierte.");
        $balance(); //RETORNO-IGNORADO: 0/0, para que gates sepa que llegó al final
        return ['success' => true, 'message' => '0/0'];
    }
    $json = fn ($value): string => (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);

    $database = (new BaseModel())->getDatabase();
    $moduleDatabase = NewsletterSuscriberMapper::model()->getDatabase();
    $settingsDatabase = (new SettingsModel())->getModel()->getDatabase();
    $mailLogDatabase = MailLogMapper::model()->getDatabase();
    $attemptsDatabase = (new LoginAttemptsModel())->getModel()->getDatabase();
    //La transacción solo deshace lo de su conexión.
    if (!$check($database !== null && $database === $moduleDatabase && $database === $settingsDatabase && $database === $mailLogDatabase && $database === $attemptsDatabase, 'p1 CANARIO: los contactos, los ajustes, los registros de correo y de accesos y la prueba comparten conexión')) {
        return $balance();
    }

    $table = NewsletterSuscriberMapper::TABLE;
    $mark = 'zz-prueba-consentimiento-' . bin2hex(random_bytes(3));
    $recipient = "{$mark}-destino@mailinator.com";
    $configNames = ['mail', MailDelivery::CONFIG_NAME, 'contact_form_recipients', 'GoogleReCaptchaV3SecretKey', 'GoogleReCaptchaV3TestSecretKey', 'title', 'current_user', 'pcsphp_current_user_stored'];
    $previousConfig = [];
    foreach ($configNames as $configName) {
        $previousConfig[$configName] = get_config($configName);
    }
    $previousSwitch = NewsletterRoutes::swapEnabledForTesting(true);

    $row = function (string $email) use ($database, $table): ?array {
        $statement = $database->prepare("SELECT * FROM `{$table}` WHERE email = ?");
        $statement->execute([$email]);
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    };
    $countRows = fn (): int => (int) $database->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    $insert = function (string $email, int $accepts, ?string $meta, string $name = 'zz-de-antes') use ($database, $table): int {
        $database->prepare("INSERT INTO `{$table}` (name, email, acceptUpdates, createdAt, meta) VALUES (?, ?, ?, NOW(), ?)")->execute([$name, $email, $accepts, $meta]);
        return (int) $database->lastInsertId();
    };
    //La decisión y el historial, de la más nueva a la más vieja: «1 contact:1 panel:0».
    $summary = function (string $email) use ($row): string {
        $found = $row($email);
        if ($found === null) {
            return 'sin fila única';
        }
        $history = (new NewsletterSuscriberMapper((int) $found['id']))->consentHistory();
        return implode(' ', array_merge([(string) $found['acceptUpdates']], array_map(fn (array $c): string => $c['origin'] . ':' . (int) $c['accepts'], $history)));
    };
    $request = fn (array $body): RequestRoute => (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($body);
    $contact = function (string $email, bool $accepts, string $name = 'zz-visitante') use ($request, $mark): array {
        $token = 'zz-captcha-' . bin2hex(random_bytes(8));
        $settings = new SettingsModel(GoogleReCaptchaV3Controller::CONFIG_NAME);
        $exists = $settings->id !== null;
        $settings->name = GoogleReCaptchaV3Controller::CONFIG_NAME;
        $settings->value = array_merge($exists ? array_values((array) $settings->value) : [], [['date' => date('Y-m-d H:i:s'), 'token' => $token]]);
        if ($exists) {
            $settings->update();
        } else {
            $settings->save();
        }
        $body = ['from' => 'zz-prueba', 'name' => $name, 'email' => $email, 'subject' => $mark, 'message' => 'zz mensaje', 'tokenCaptcha' => $token];
        $response = (new ContactFormsController())->contactMessage($request($body + ($accepts ? ['updates' => 'yes'] : [])), new ResponseRoute());
        return (array) json_decode((string) $response->getBody(), true);
    };
    //Cada petición, desde otro visitante: el tope por hora se prueba aparte, con una dirección fija.
    $previousAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    $visitor = 0;
    $answerOf = function (string $email, ?string $address = null) use ($request, &$visitor): ResponseRoute {
        $_SERVER['REMOTE_ADDR'] = $address ?? '198.51.100.' . (++$visitor % 250 + 1);
        return (new NewsletterController())->addSuscriber($request(['email' => $email]), new ResponseRoute());
    };
    $subscribe = fn (string $email, ?string $address = null): array => (array) json_decode((string) $answerOf($email, $address)->getBody(), true);
    $sent = fn (array $answer): bool => ($answer['success'] ?? null) === true && ($answer['message'] ?? null) === __(LANG_GROUP, 'El mensaje ha sido enviado.');
    $added = fn (array $answer): bool => ($answer['success'] ?? null) === true && ($answer['message'] ?? null) === __(NewsletterSuscriberMapper::LANG_GROUP, 'Ha sido añadido satisfactoriamente.');
    $editView = function (int $id): string {
        $html = NewsletterController::view('forms/edit', [
            'element' => new NewsletterSuscriberMapper($id),
            'action' => '', 'deleteRoute' => '', 'allowDelete' => false,
            'langGroup' => NewsletterSuscriberMapper::LANG_GROUP, 'title' => 'zz', 'description' => '', 'breadcrumbs' => ['zz'],
        ], false, false);
        return is_string($html) ? $html : '';
    };
    $yes = NewsletterSuscriberMapper::ACCEPT_UPDATES_YES;
    $no = NewsletterSuscriberMapper::ACCEPT_UPDATES_NO;
    $rowsBefore = $countRows();

    $database->beginTransaction();
    try {
        $mail = new MailConfig();
        $mail->isSmtp(true);
        $mail->user('zz-prueba-remitente@mailinator.com');
        //Retenido y con un sumidero donde no escucha nadie: el mensaje se guarda en el buzón y cuenta como enviado.
        $mail->testHost('127.0.0.1');
        $mail->testPort(1);
        set_config(MailDelivery::CONFIG_NAME, MailDelivery::SINK);
        set_config('mail', $mail->toSave());
        set_config('contact_form_recipients', [$recipient]);
        set_config('GoogleReCaptchaV3SecretKey', 'zz-secreta-de-prueba');
        set_config('current_user', (object) ['id' => 1]);
        getLoggedFrameworkUser(true);

        echoTerminal('[a] El formulario de contacto');
        $email = "{$mark}-a@mailinator.com";
        $check($sent($contact($email, false, 'zz-primero')) && $summary($email) === "{$no} contact:0", 'a1 no existía y no acepta: queda en «No», con su primera anotación', $summary($email));
        $check(($row($email)['name'] ?? null) === 'zz-primero', 'a2 con el nombre que escribió', $json($row($email)));
        $contact($email, false, 'zz-segundo');
        $check($summary($email) === "{$no} contact:0", 'a3 otra vez sin aceptar: nada cambia', $summary($email));
        $check($sent($contact($email, true, 'zz-segundo')) && $summary($email) === "{$yes} contact:1 contact:0", 'a4 en «No» y acepta: pasa a «Sí» y se anota, la más nueva primero', $summary($email));
        $check(($row($email)['name'] ?? null) === 'zz-primero', 'a5 su nombre no se toca', $json($row($email)['name'] ?? null));
        $rowBefore = $row($email);
        $answer = $contact($email, false);
        $check($sent($answer) && $row($email) === $rowBefore, 'a6 GUARDA: en «Sí» y sin marcar sigue en «Sí», sin anotación y con la fila idéntica', $summary($email) . ' ' . $json($answer));
        $email = "{$mark}-b@mailinator.com";
        $contact($email, true);
        $check($summary($email) === "{$yes} contact:1", 'a7 no existía y acepta: queda en «Sí» con su anotación', $summary($email));
        $date = (new NewsletterSuscriberMapper((int) ($row($email)['id'] ?? 0)))->consentHistory()[0]['date'] ?? '';
        $check(abs(strtotime($date) - time()) < 120, 'a8 la anotación lleva la fecha de ahora, con el formato de las del módulo', $date);

        echoTerminal('');
        echoTerminal('[b] La suscripción pública');
        $email = "{$mark}-c@mailinator.com";
        $answer = $subscribe($email);
        $check($added($answer) && $summary($email) === "{$yes} subscription:1" && ($row($email)['name'] ?? null) === NewsletterSuscriberMapper::UNSPECIFIED_VALUE, 'b1 no existía: alta en «Sí», anotada', $summary($email) . ' ' . $json($answer));
        $rowBefore = $row($email);
        $again = $subscribe($email);
        $check(($again['success'] ?? null) === false && ($again['message'] ?? '') !== '' && array_keys($again) === array_keys($answer) && ($again['values'] ?? null) === ['redirect' => false, 'redirect_to' => null, 'reload' => false] && $row($email) === $rowBefore, 'b2 GUARDA: ya en «Sí» responde el error de siempre, con la misma forma, y no toca la fila', $json($again));
        $email = "{$mark}-d@mailinator.com";
        $contact($email, false);
        $answer = $subscribe($email);
        $check($added($answer) && $summary($email) === "{$yes} subscription:1 contact:0", 'b3 estaba en «No»: pasa a «Sí» y responde como un alta', $summary($email) . ' ' . $json($answer));

        echoTerminal('');
        echoTerminal('[c] El panel y el historial');
        $action = function (string $suffix, array $body) use ($request): array {
            $route = new class ("newsletter-admin-actions-{$suffix}") {
                public function __construct(private string $name)
                {
                }
                public function getName(): string
                {
                    return $this->name;
                }
                /** @return mixed[] */
                public function getArguments(): array
                {
                    return [];
                }
            };
            $response = (new NewsletterController())->action($request($body)->withAttribute('route', $route), new ResponseRoute());
            return (array) json_decode((string) $response->getBody(), true);
        };
        $email = "{$mark}-e@mailinator.com";
        $answer = $action('add', ['name' => 'zz-panel', 'email' => $email]);
        $id = (int) ($row($email)['id'] ?? 0);
        $check(($answer['success'] ?? null) === true && $summary($email) === "{$no} panel:0", 'c1 el alta del panel anota su primera decisión', $summary($email) . ' ' . $json($answer));
        $answer = $action('edit', ['id' => (string) $id, 'name' => 'zz-panel-2', 'email' => $email]);
        $check(($answer['success'] ?? null) === true && $summary($email) === "{$no} panel:0" && ($row($email)['name'] ?? null) === 'zz-panel-2', 'c2 GUARDA: guardar sin cambiar la decisión no anota', $summary($email) . ' ' . $json($answer));
        $action('edit', ['id' => (string) $id, 'name' => 'zz-panel-2', 'email' => $email, 'acceptUpdates' => (string) $yes]);
        $action('edit', ['id' => (string) $id, 'name' => 'zz-panel-2', 'email' => $email]);
        $check($summary($email) === "{$no} panel:0 panel:1 panel:0", 'c3 el panel sí puede pasar a «No», y cada cambio se anota', $summary($email));

        echoTerminal('');
        echoTerminal('[c2] Una baja hecha en el panel solo se cambia en el panel');
        $panel = fn (int $id, string $email, bool $accepts): array => $action('edit', ['id' => (string) $id, 'name' => 'zz-panel', 'email' => $email] + ($accepts ? ['acceptUpdates' => (string) $yes] : []));
        $rowBefore = $row($email);
        $answers = [$subscribe($email), $subscribe($email)];
        $sentAnswer = $contact($email, true);
        $check($row($email) === $rowBefore && $sent($sentAnswer), 'c2a GUARDA: ni la suscripción ni Contacto la deshacen, y el mensaje se envía', $summary($email) . ' ' . $json([$answers, $sentAnswer]));
        $masked = fn (array $answer): string => (string) preg_replace('/ERR-\d{8}-[0-9A-F]{6}/', 'ERR', $json($answer));
        $accepted = "{$mark}-e-si@mailinator.com";
        $subscribe($accepted);
        $check(array_unique(array_map($masked, $answers)) === [$masked($subscribe($accepted))], 'c2b GUARDA: desde fuera se contesta lo mismo que a quien ya acepta', $json($answers));
        $panel($id, $email, true);
        $contact($email, false);
        $check($summary($email) === "{$yes} panel:1 panel:0 panel:1 panel:0", 'c2c el panel sí la deshace', $summary($email));
        $email = "{$mark}-e-alta@mailinator.com";
        $action('add', ['name' => 'zz-panel', 'email' => $email]);
        $check($added($subscribe($email)) && $summary($email) === "{$yes} subscription:1 panel:0", 'c2d a quien el equipo creó sin la casilla no se le dio de baja: se suscribe', $summary($email));
        $old = $insert("{$mark}-e-antes@mailinator.com", $yes, null);
        $never = $insert("{$mark}-e-nunca@mailinator.com", $no, null);
        $database->exec("UPDATE `{$table}` SET createdAt = '2024-01-01 10:00:00' WHERE id IN ({$old}, {$never})");
        $panel($old, "{$mark}-e-antes@mailinator.com", false);
        $subscribe("{$mark}-e-antes@mailinator.com");
        $check($summary("{$mark}-e-antes@mailinator.com") === "{$no} panel:0", 'c2e GUARDA: un contacto de antes del historial, dado de baja ahora, tampoco', $summary("{$mark}-e-antes@mailinator.com"));
        $broken = $insert("{$mark}-e-rota@mailinator.com", $no, '{"consentHistory":[{"zz":1},"zz"]}');
        $rowsBefore2 = [$row("{$mark}-e-nunca@mailinator.com"), $row("{$mark}-e-rota@mailinator.com")];
        $answers = [$subscribe("{$mark}-e-nunca@mailinator.com")['success'] ?? null, $subscribe("{$mark}-e-rota@mailinator.com")['success'] ?? null];
        $check($sent($contact("{$mark}-e-nunca@mailinator.com", true)) && $answers === [false, false] && [$row("{$mark}-e-nunca@mailinator.com"), $row("{$mark}-e-rota@mailinator.com")] === $rowsBefore2, 'c2f GUARDA: un «No» sin historial, o con uno que no se puede leer, no se sabe de quién es: tampoco', $json($answers) . ' ' . $broken);
        $database->exec("UPDATE `{$table}` SET createdAt = '2099-01-01 10:00:00' WHERE id = {$old}");
        $subscribe("{$mark}-e-antes@mailinator.com");
        $check($summary("{$mark}-e-antes@mailinator.com") === "{$no} panel:0", 'c2h GUARDA: con una fecha de alta que no cuadra, el «No» se respeta', $summary("{$mark}-e-antes@mailinator.com"));
        $panel($never, "{$mark}-e-nunca@mailinator.com", true);
        $panel($never, "{$mark}-e-nunca@mailinator.com", false);
        $panel($never, "{$mark}-e-nunca@mailinator.com", true);
        $check(($subscribe("{$mark}-e-nunca@mailinator.com")['success'] ?? null) === false && $contact("{$mark}-e-nunca@mailinator.com", true)['success'] === true && $summary("{$mark}-e-nunca@mailinator.com") === "{$yes} panel:1 panel:0 panel:1", 'c2g y después de volver a «Sí», la vía pública contesta como siempre', $summary("{$mark}-e-nunca@mailinator.com"));
        $email = "{$mark}-e@mailinator.com";

        $limit = NewsletterSuscriberMapper::CONSENT_HISTORY_LIMIT;
        $email = "{$mark}-f@mailinator.com";
        $element = new NewsletterSuscriberMapper();
        $element->name = 'zz-limite';
        $element->email = $email;
        $element->setConsent(false, NewsletterSuscriberMapper::CONSENT_ORIGIN_SUBSCRIPTION);
        for ($i = 1; $i < $limit; $i++) {
            $element->setConsent($i % 2 === 1, NewsletterSuscriberMapper::CONSENT_ORIGIN_PANEL);
        }
        $element->save();
        $element = new NewsletterSuscriberMapper((int) ($row($email)['id'] ?? 0));
        $history = $element->consentHistory();
        $check(count($history) === $limit && end($history)['origin'] === NewsletterSuscriberMapper::CONSENT_ORIGIN_SUBSCRIPTION, "c4 caben {$limit}, y la más vieja sigue ahí", (string) count($history));
        $element->setConsent(!$element->acceptUpdates(), NewsletterSuscriberMapper::CONSENT_ORIGIN_CONTACT);
        $element->update();
        $history = (new NewsletterSuscriberMapper((int) $element->id))->consentHistory();
        $check(count($history) === $limit && $history[0]['origin'] === NewsletterSuscriberMapper::CONSENT_ORIGIN_CONTACT && !in_array(NewsletterSuscriberMapper::CONSENT_ORIGIN_SUBSCRIPTION, array_column($history, 'origin'), true), 'c5 GUARDA: una más echa a la más vieja', count($history) . ' ' . $json(array_column($history, 'origin')));
        $new = new NewsletterSuscriberMapper();
        $answers = array_map(fn (bool $accepts): bool => $new->setConsent($accepts, NewsletterSuscriberMapper::CONSENT_ORIGIN_PANEL), [false, false, true]);
        $check($answers === [true, false, true] && count($new->consentHistory()) === 2, 'c6 setConsent() dice si cambió, y la primera de un registro nuevo cuenta');
        $thrown = [];
        foreach (['setConsent' => fn () => $new->setConsent(true, 'zz-otro'), 'register' => fn () => NewsletterSuscriberMapper::register('zz', "{$mark}-g@mailinator.com", true, 'zz-otro')] as $method => $call) {
            try {
                $call();
            } catch (\InvalidArgumentException $e) {
                $thrown[] = $method;
            }
        }
        $check($thrown === ['setConsent', 'register'] && $row("{$mark}-g@mailinator.com") === null, 'c7 GUARDA: un origen desconocido es una excepción y no escribe', $json($thrown));

        echoTerminal('');
        echoTerminal('[d] Registros de antes, y lo que haya en `meta`');
        $email = "{$mark}-h@mailinator.com";
        $id = $insert($email, $yes, null);
        $check(str_contains($editView($id), __(NewsletterSuscriberMapper::LANG_GROUP, 'Todavía no hay cambios registrados.')) && $summary($email) === (string) $yes, 'd1 uno de antes no tiene historial, y la ficha lo dice');
        $action('edit', ['id' => (string) $id, 'name' => 'zz-de-antes', 'email' => $email]);
        $check($summary($email) === "{$no} panel:0", 'd2 empieza con su próximo cambio, sin inventar el anterior', $summary($email));

        $foreign = ['zzAjeno' => ['a' => [1, 2], 'b' => null], 'zzTexto' => 'ñ'];
        $email = "{$mark}-i@mailinator.com";
        //Un «No» que puso él, con su historial: el que una vía pública sí cambia.
        $ownNo = ['consentHistory' => [['date' => '2026-12-30 10:00:00', 'accepts' => false, 'origin' => NewsletterSuscriberMapper::CONSENT_ORIGIN_CONTACT]]];
        $id = $insert($email, $no, $json($foreign + $ownNo));
        $contact($email, true);
        $meta = (array) json_decode((string) ($row($email)['meta'] ?? ''), true);
        $check(array_intersect_key($meta, $foreign) === $foreign && $summary($email) === "{$yes} contact:1 contact:0", 'd3 GUARDA: lo ajeno de `meta` se conserva al anotar', $json($meta));
        $mapped = NewsletterSuscriberMapper::objectToMapper((object) $row($email));
        if ($mapped !== null) {
            $mapped->setConsent(false, NewsletterSuscriberMapper::CONSENT_ORIGIN_PANEL);
            $mapped->update();
        }
        $meta = (array) json_decode((string) ($row($email)['meta'] ?? ''), true);
        $check(array_intersect_key($meta, $foreign) === $foreign && $summary($email) === "{$no} panel:0 contact:1 contact:0", 'd4 GUARDA: y también si el registro viene de objectToMapper()', $summary($email) . ' ' . $json($meta));

        $entry = ['date' => '2026-01-02 03:04:05', 'accepts' => true, 'origin' => 'panel'];
        $broken = [
            'cortado' => '{"consentHistory":[', 'texto' => 'zz', 'lista' => '[1,2]', 'número' => '7', 'vacío' => '',
            'historial de texto' => '{"consentHistory":"zz"}', 'historial objeto' => '{"consentHistory":{"date":"zz"}}',
            'entradas malas' => $json(['consentHistory' => [null, 3, 'zz', [], ['date' => 'zz'] + $entry, ['date' => ['x']] + $entry, ['accepts' => 'sí'] + $entry, ['origin' => null] + $entry, ['date' => "2026-01-02 03:04:05\n"] + $entry, ['date' => '2026-99-99 99:99:99'] + $entry]]),
        ];
        $errors = [];
        foreach ($broken as $case => $meta) {
            try {
                $email = "{$mark}-roto-" . count($errors) . md5($case) . '@mailinator.com';
                $id = $insert($email, $no, $meta);
                $view = $editView($id);
                $listed = NewsletterSuscriberMapper::objectToMapper((object) $row($email));
                $answer = $action('edit', ['id' => (string) $id, 'name' => 'zz-roto', 'email' => $email, 'acceptUpdates' => (string) $yes]);
                $history = (new NewsletterSuscriberMapper($id))->consentHistory();
                if (!str_contains($view, 'consent-history-label') || $listed === null || ($answer['success'] ?? null) !== true || ($history[0]['origin'] ?? null) !== 'panel' || ($history[0]['date'] ?? '') < '2026-12') {
                    $errors[$case] = [$answer, $history];
                }
            } catch (\Throwable $e) {
                $errors[$case] = get_class($e) . ': ' . $e->getMessage();
            }
        }
        $check($errors === [], 'd5 GUARDA: con ' . count($broken) . ' formas rotas de `meta`, la ficha se pinta, la tabla lo lista y guardar anota', $json($errors));

        echoTerminal('');
        echoTerminal('[e] Con el módulo apagado, y cuando registrar falla');
        NewsletterRoutes::swapEnabledForTesting(false);
        $rowsNow = $countRows();
        $email = "{$mark}-j@mailinator.com";
        $answer = $contact($email, true);
        $check($sent($answer) && $countRows() === $rowsNow && $row($email) === null, 'e1 GUARDA: apagado, el mensaje se envía y la tabla no se toca', $json($answer));
        NewsletterRoutes::swapEnabledForTesting(true);
        //La temporal tapa la tabla solo en esta conexión, y crearla no confirma la transacción.
        $database->exec("CREATE TEMPORARY TABLE `{$table}` (zz_sin_columnas INT)");
        try {
            $answer = $contact($email, true);
        } finally {
            $database->exec("DROP TEMPORARY TABLE `{$table}`");
        }
        $check($sent($answer) && $database->inTransaction() && $row($email) === null, 'e2 GUARDA: si registrar falla, quien escribe ve «enviado» igual', $json($answer));

        echoTerminal('');
        echoTerminal('[f] Lo que escribe el visitante sale como texto');
        $script = '<script>zzRun("1")</script>';
        $email = "{$mark}-k@mailinator.com";
        $contact($email, true, $script);
        $id = (int) ($row($email)['id'] ?? 0);
        $view = $editView($id);
        $check(($row($email)['name'] ?? null) === $script && !str_contains($view, '<script>zzRun') && str_contains($view, 'value="' . escape_html($script) . '"'), 'f1 GUARDA: el nombre, en la ficha');
        $listing = (new NewsletterController())->dataTables((new RequestRoute('GET', (new UriFactory())->createUri('http://localhost/datatables'), new Headers(['X-Requested-With' => 'XMLHttpRequest']), [], [], (new StreamFactory())->createStream('')))->withQueryParams(['draw' => 1, 'start' => 0, 'length' => 5000]), new ResponseRoute());
        $rows = (array) (((array) json_decode((string) $listing->getBody(), true))['data'] ?? []);
        $cells = implode(' ', array_map(fn ($cells): string => implode(' ', array_filter((array) $cells, 'is_scalar')), $rows));
        $check(!str_contains($cells, '<script>zzRun') && str_contains($cells, escape_html($script)), 'f2 GUARDA: y en la tabla');
        $check(str_contains($cells, "{$mark}-h@mailinator.com") && count($rows) === $countRows(), 'f3 GUARDA: la tabla lista todos, con y sin historial', count($rows) . ' de ' . $countRows());
        $line = '<strong>' . escape_html(__(NewsletterSuscriberMapper::LANG_GROUP, 'Sí')) . '</strong> · ' . escape_html(__(NewsletterSuscriberMapper::LANG_GROUP, 'Formulario de contacto'));
        $check(str_contains($view, $line) && str_contains($view, date('d-m-Y ')), 'f4 la ficha pinta la línea del historial: fecha, «Sí» y de dónde vino');
        $id = $insert("{$mark}-l@mailinator.com", $yes, $json(['consentHistory' => [['origin' => $script] + $entry]]));
        $view = $editView($id);
        $check(!str_contains($view, '<script>zzRun') && str_contains($view, escape_html($script)), 'f5 GUARDA: un origen que no conocemos sale escapado');

        echoTerminal('');
        echoTerminal('[g] El mismo correo, escrito de otra forma');
        $domain = "{$mark}-ñandú.es";
        $ascii = ContactFormsController::asciiEmail("ana@{$domain}");
        $answer = $contact("ana@{$domain}", false);
        $check($sent($answer) && $summary("ana@{$domain}") === "{$no} contact:0" && is_string($ascii) && str_contains($ascii, '@xn--'), 'g1 GUARDA: con eñe en el dominio, el contacto se registra', $json([$answer, $ascii]));
        $rowsNow = $countRows();
        $answer = $subscribe((string) $ascii);
        $check($added($answer) && $countRows() === $rowsNow && $summary("ana@{$domain}") === "{$yes} subscription:1 contact:0", 'g2 GUARDA: el dominio en su forma «xn--» es el mismo contacto', $summary("ana@{$domain}"));
        $answers = [];
        foreach (["Ana@{$domain}", " ana@{$domain}\u{00A0}", 'ANA@' . mb_strtoupper($domain)] as $variant) {
            $answers[] = $subscribe($variant)['success'] ?? null;
        }
        $check($answers === [false, false, false] && $countRows() === $rowsNow, 'g3 GUARDA: con otras mayúsculas o con espacios, también', $json($answers));
        $email = "{$mark}-m@xn--zz-6ja.es";
        $check($added($subscribe($email)) && ($subscribe((string) preg_replace('/@.*/', '@' . idn_to_utf8('xn--zz-6ja.es', \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46), $email))['success'] ?? null) === false, 'g4 y al revés: guardado en «xn--» y escrito con eñe');
        $rowsNow = $countRows();
        $answers = [];
        foreach (["josé@{$mark}.es", 'zz-no-es-correo', "zz@-ñ-.es"] as $invalid) {
            $answers[] = $subscribe($invalid)['success'] ?? null;
        }
        $check($answers === [false, false, false] && $countRows() === $rowsNow, 'g5 lo que el contacto no acepta, la suscripción tampoco', $json($answers));
        $check($added($subscribe("{$mark}-n@mailinator.com")) && $added($subscribe("{$mark}.n@mailinator.com")), 'g6 CONTROL: dos correos parecidos siguen siendo dos contactos');
        //La base pasa la «İ» turca a «i»; en un dominio es otra letra.
        $answers = [$added($subscribe("{$mark}-p@{$mark}-gmaİl.com")), $added($subscribe("{$mark}-p@{$mark}-gmail.com"))];
        $check($answers === [true, true] && $summary("{$mark}-p@{$mark}-gmail.com") === "{$yes} subscription:1", 'g7 GUARDA: un dominio que la base confundiría con otro no ocupa el sitio de nadie', $json($answers));
        $older = $insert("ANA-{$mark}@mailinator.com", $no, $json($ownNo));
        $newer = $insert("ana-{$mark}@mailinator.com", $no, $json($ownNo));
        $contact("ana-{$mark}@mailinator.com", true);
        $check(NewsletterSuscriberMapper::getBy($newer)?->acceptUpdates == $yes && NewsletterSuscriberMapper::getBy($older)?->acceptUpdates == $no, 'g8 GUARDA: con dos filas de antes, cambia la escrita igual');
        $rowsNow = $countRows();
        $message = strReplaceTemplate(__(NewsletterSuscriberMapper::LANG_GROUP, 'El email "{EMAIL}" ya existe'), ['{EMAIL}' => "ANA-{$mark}-Q@mailinator.com"]);
        $insert("ana-{$mark}-q@mailinator.com", $yes, null);
        $answer = $action('add', ['name' => 'zz', 'email' => " ANA-{$mark}-Q@mailinator.com "]);
        $check(($answer['success'] ?? null) === false && ($answer['message'] ?? null) === $message && $countRows() === $rowsNow + 1, 'g9 GUARDA: el alta del panel dice que el correo ya existe', $json($answer));
        $answer = $action('edit', ['id' => (string) $older, 'name' => 'zz', 'email' => "ANA-{$mark}-Q@mailinator.com"]);
        $check(($answer['success'] ?? null) === false && ($answer['message'] ?? null) === $message && NewsletterSuscriberMapper::getBy($older)?->email === "ANA-{$mark}@mailinator.com", 'g10 GUARDA: y la edición, si es el de otro contacto', $json($answer));
        $answer = $action('edit', ['id' => (string) $older, 'name' => 'zz-otro', 'email' => "ANA-{$mark}@mailinator.com"]);
        $check(($answer['success'] ?? null) === true && NewsletterSuscriberMapper::getBy($older)?->name === 'zz-otro', 'g11 uno repetido de antes se sigue pudiendo editar', $json($answer));
        $repeated = $insert("ana@{$domain}", $no, null);
        $answer = $action('edit', ['id' => (string) $repeated, 'name' => 'zz-otro', 'email' => (string) $ascii]);
        $check(($answer['success'] ?? null) === true && NewsletterSuscriberMapper::getBy($repeated)?->name === 'zz-otro', 'g11b GUARDA: también si el navegador envía su dominio en «xn--»', $json($answer));
        $answers = [];
        foreach (["{$mark}@", "{$mark}", "{$mark}-ñ@", '@', "{$mark}@@"] as $broken) {
            $answers[] = $action('add', ['name' => 'zz', 'email' => $broken])['success'] ?? null;
        }
        $check(!in_array(null, $answers, true), 'g11c GUARDA: un correo sin dominio no es un error interno en el panel', $json($answers));
        $email = "{$mark}-r@mailinator.com";
        $contact($email, false, "zz\x1B[31m\u{202E}" . str_repeat('ñ', 300));
        $name = (string) ($row($email)['name'] ?? '');
        $check(mb_strlen($name) === NewsletterSuscriberMapper::NAME_MAX_LENGTH && preg_match('/[\p{Cc}\x{202E}]/u', $name) === 0, 'g12 GUARDA: un nombre larguísimo o con caracteres de control se guarda limpio y recortado', mb_strlen($name) . ' ' . $json($name));
        $refused = false;
        try {
            NewsletterSuscriberMapper::register('zz', 'zz-no-es-correo', true, NewsletterSuscriberMapper::CONSENT_ORIGIN_CONTACT);
        } catch (\InvalidArgumentException) {
            $refused = true;
        }
        $check($refused && $row('zz-no-es-correo') === null, 'g13 GUARDA: register() no acepta lo que no es un correo');

        echoTerminal('');
        echoTerminal('[t] El tope de suscripciones por visitante');
        $via = OTPRateLimiter::VIA_PUBLIC_SUBSCRIPTION;
        $maximum = NewsletterController::SUBSCRIPTIONS_MAX_PER_HOUR;
        $address = '203.0.113.77';
        $attempts = function (string $ip) use ($database): array {
            $statement = $database->prepare('SELECT * FROM ' . LoginAttemptsModel::TABLE . ' WHERE ip = ?');
            $statement->execute([$ip]);
            return $statement->fetchAll(\PDO::FETCH_ASSOC);
        };
        $errorLog = basepath('app/logs/' . GenericHandler::FILE_ENTRIES);
        $entries = function () use ($errorLog): array {
            clearstatcache(true, $errorLog);
            return is_file($errorLog) ? (file($errorLog, \FILE_IGNORE_NEW_LINES) ?: []) : [];
        };
        $shape = fn (array $answer): array => ['message' => preg_replace('/ERR-\d{8}-[0-9A-F]{6}/', 'ERR', (string) ($answer['message'] ?? ''))] + $answer;
        $statusBefore = [OTPRateLimiter::secondsToUnlock('', $address), OTPRateLimiter::loginSecondsToUnlock($address)];
        $check($attempts($address) === [] && $statusBefore === [0, 0], 't0 PRE: esa dirección empieza sin intentos ni frenos', $json($statusBefore));
        $root = (object) ['id' => 1, 'type' => UsersModel::TYPE_USER_ROOT, 'organization' => null];
        $figures = function () use ($root): array {
            [$from, $to] = LoginAttemptsModel::periodRange(14, new \DateTimeImmutable());
            return [LoginAttemptsModel::periodStats($from, $to, $root), LoginAttemptsModel::countsBySuccess($root), LoginAttemptsModel::countsBySuccess($root, $from, $to), count(LoginAttemptsModel::all(false, $root))];
        };
        $figuresBefore = $figures();
        $linesBefore = count($entries());
        $wrongMail = "{$mark}-sin-arroba";
        $refused = [$subscribe($wrongMail, $address), $subscribe($wrongMail, $address), (array) json_decode((string) (new NewsletterController())->addSuscriber($request([]), new ResponseRoute())->getBody(), true)];
        $new = array_slice($entries(), $linesBefore);
        $check($attempts($address) === [], 't1 un correo que no vale no gasta el tope');
        $check(array_column($refused, 'success') === [false, false, false] && !in_array('', array_column($refused, 'message'), true) && count($new) <= 2 && !str_contains(implode("\n", $new), $mark) && !str_contains(implode("\n", $new), 'ParameterException'), 't1b GUARDA: y se anota leve, agrupado y sin lo que se escribió; tampoco un cuerpo sin correo es un error grave', $json([$refused, $new]));
        $accepted = "{$mark}-t-si@mailinator.com";
        $subscribe($accepted, $address);
        $linesBefore = count($entries());
        $repeated = $answerOf($accepted, $address);
        $repeatedBody = (array) json_decode((string) $repeated->getBody(), true);
        $subscribe($accepted, $address);
        $new = array_slice($entries(), $linesBefore);
        $check(preg_match('/ERR-\d{8}-[0-9A-F]{6}/', (string) ($repeatedBody['message'] ?? '')) === 1 && ($repeatedBody['success'] ?? null) === false && count($new) <= 1 && !str_contains(implode("\n", $new), $mark) && !str_contains(implode("\n", $new), 'log_exception'), 't2 GUARDA: un correo que ya acepta se contesta igual, y se anota una vez, leve y sin el correo', $json([$repeatedBody, $new]));
        for ($index = count($attempts($address)); $index < $maximum - 1; $index++) {
            OTPRateLimiter::record($via, null, '', false, $mark);
        }
        $last = "{$mark}-t-ultimo@mailinator.com";
        $check($added($subscribe($last, $address)) && count($attempts($address)) === $maximum, "t3 la número {$maximum} de la hora todavía entra", (string) count($attempts($address)));
        $over = "{$mark}-t-pasado@mailinator.com";
        $dismissed = $insert("{$mark}-t-baja@mailinator.com", $no, null);
        $linesBefore = count($entries());
        $braked = $answerOf($over, $address);
        $brakedBody = (array) json_decode((string) $braked->getBody(), true);
        for ($index = 0; $index < 3; $index++) {
            $subscribe("{$mark}-t-baja@mailinator.com", $address);
        }
        $check($row($over) === null && NewsletterSuscriberMapper::getBy($dismissed)?->acceptUpdates == $no, 't4 GUARDA: la siguiente no registra a nadie, ni pasa a «Sí» a quien se dio de baja', $json($brakedBody));
        $check($braked->getStatusCode() === $repeated->getStatusCode() && $shape($brakedBody) === $shape($repeatedBody) && array_keys($braked->getHeaders()) === array_keys($repeated->getHeaders()), 't5 GUARDA: y contesta lo mismo que un correo que ya acepta', $json([$braked->getStatusCode(), $brakedBody, $repeatedBody]));
        $new = array_slice($entries(), $linesBefore);
        $check(count($new) <= 1 && !str_contains(implode("\n", $new), $mark) && count($attempts($address)) === $maximum, 't6 GUARDA: cuatro frenadas dejan como mucho una entrada, sin el correo, y ningún intento más', $json([$new, count($attempts($address))]));
        $rows = $attempts($address);
        $check(array_filter($rows, fn (array $r): bool => (int) $r['success'] !== LoginAttemptsModel::FAIL_ATTEMPT || (string) $r['usernameAttempt'] !== '' || str_contains((string) $r['message'] . (string) ($r['extraData'] ?? ''), '@')) === [], 't7 GUARDA: cada intento se guarda como fallo, no como ingreso, y sin el correo', $json($rows[0] ?? null));
        $check([OTPRateLimiter::secondsToUnlock('', $address), OTPRateLimiter::loginSecondsToUnlock($address)] === [0, 0] && !in_array($via, OTPRateLimiter::VIAS, true), 't8 GUARDA: gastar el tope no frena el acceso ni los códigos desde esa dirección');
        $figuresAfter = $figures();
        OTPRateLimiter::record(OTPRateLimiter::VIA_LOGIN_PASSWORD, null, $mark, false, 'zz');
        $forged = [$via, '"' . OTPRateLimiter::EXTRA_DATA_VIA . '":"' . $via . '"'];
        foreach ($forged as $agent) {
            LoginAttemptsModel::addLogin(null, $mark, false, 'zz', [OTPRateLimiter::EXTRA_DATA_VIA => OTPRateLimiter::VIA_LOGIN_PASSWORD, 'userAgent' => $agent]);
        }
        $check($figuresAfter === $figuresBefore && $figures()[1]['error'] === $figuresBefore[1]['error'] + 3, 't8b GUARDA: tampoco cuentan en las cifras de accesos ni en su exportación; un fallo de verdad sí, aunque su agente de usuario finja esa vía', $json([$figuresBefore[1], $figuresAfter[1]]));
        $check($added($subscribe($over, '203.0.113.78')), 't9 CONTROL: otro visitante sí puede');
        $check(LoginAttemptsModel::viaLabel([OTPRateLimiter::EXTRA_DATA_VIA => $via]) === __(LOGIN_REPORT_LANG_GROUP, 'Suscripción desde el sitio'), 't10 el registro de accesos la llama por su nombre');

        echoTerminal('');
        echoTerminal('[h] El sembrador');
        $seeder = new NewsletterSuscribersSeeder();
        $seen = ['con' => 0, 'sin' => 0];
        $mismatch = [];
        for ($index = 0; $index < $seeder->defaultCount(); $index++) {
            $element = new NewsletterSuscriberMapper();
            foreach (['email' => "{$mark}-s{$index}@mailinator.com"] + $seeder->row($index, new SeedContext()) as $column => $value) {
                $element->$column = $value;
            }
            $element->save();
            $element = new NewsletterSuscriberMapper((int) $element->id);
            $history = $element->consentHistory();
            $seen[$history !== [] ? 'con' : 'sin']++;
            if ($history !== [] && ($history[0]['accepts'] !== $element->acceptUpdates() || $history[0]['date'] <= $history[1]['date'])) {
                $mismatch[] = $index;
            }
        }
        $check($seen['con'] > 0 && $seen['sin'] > 0 && $mismatch === [], 'h1 deja contactos con y sin historial, y el último cambio dice su decisión', $json([$seen, $mismatch]));
    } catch (\Throwable $e) {
        $check(false, 'z0 la prueba corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        if ($previousAddress === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $previousAddress;
        }
        NewsletterRoutes::swapEnabledForTesting($previousSwitch);
        foreach ($previousConfig as $configName => $value) {
            set_config($configName, $value === false ? null : $value);
        }
        $mine = array_filter(glob(MailDelivery::outboxDirectory() . '/*.eml') ?: [], fn (string $file): bool => str_contains((string) @file_get_contents($file), $recipient));
        foreach ($mine as $file) {
            //RETORNO-IGNORADO: z2 cuenta los que quedan.
            @unlink($file);
        }
    }

    $check(count($mine) > 0, 'z1 CANARIO: los mensajes del contacto se guardaron en el buzón, y ninguno salió', (string) count($mine));
    $leftLog = $database->prepare('SELECT COUNT(*) FROM `' . MailLogMapper::TABLE . '` WHERE recipients LIKE ?');
    $leftLog->execute(["%{$recipient}%"]);
    $check($countRows() === $rowsBefore && (int) $leftLog->fetchColumn() === 0 && array_filter($mine, 'is_file') === [], 'z2 no queda ningún contacto, correo registrado ni mensaje en el buzón de la prueba', $countRows() . ' de ' . $rowsBefore);

    return $balance();

})->setDescription('Contactos: el alta por el formulario de contacto, la suscripción pública y el panel, con la decisión y su historial; `meta` ajeno o roto; el módulo apagado; y el mismo correo escrito de otra forma. Ningún correo sale.')->setEffects([CliActions::EFFECT_DATABASE, CliActions::EFFECT_FILES])->register();
