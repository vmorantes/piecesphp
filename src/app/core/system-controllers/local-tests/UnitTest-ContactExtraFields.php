<?php

//Campos de más y asunto opcional del contacto. Sin envío: la acción corre en proceso sin claves de reCAPTCHA (solo en
//memoria) y para en el CAPTCHA, antes del correo y del boletín.
//@areas nucleo

use App\Controller\ContactFormsController;
use Newsletter\Mappers\NewsletterSuscriberMapper;
use Newsletter\NewsletterRoutes;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\GoogleReCaptchaV3\Controllers\GoogleReCaptchaV3Controller;
use PiecesPHP\MailCatalog\Definitions\ContactFormMail;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\SystemStatus\Mappers\MailLogMapper;
use PiecesPHP\Terminal\CliActions;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;

CliActions::make('unit-tests:core/contact-extra-fields', function ($args) {

    echoTerminal("\e[33m[TEST:ContactExtraFields] Los campos de más del formulario de contacto no se pierden\e[39m");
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
    $json = fn($value): string => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $labels = fn(array $fields): array => array_column($fields, 'label');

    $expected = ['from', 'name', 'email', 'subject', 'message', 'updates', 'tokenCaptcha'];
    $base = [
        'from' => 'https://zz-prueba.test/contacto',
        'name' => 'zz-agente-nombre',
        'email' => 'zz-prueba-a@mailinator.com',
        'subject' => 'zz asunto',
        'message' => 'zz mensaje',
        'updates' => 'yes',
        'tokenCaptcha' => 'zz-token',
    ];

    echoTerminal('[1/5] Qué campos entran');
    $fields = ContactFormsController::extraFields($base + [
        'phone' => ' 300 123 4567 ',
        'companyName' => 'ZZ S.A.',
        'preferred_time' => 'tarde',
        'interests' => ['web', 'correo'],
    ], $expected);
    $check($labels($fields) === ['Phone', 'Company Name', 'Preferred time', 'Interests'], 'a1 entran los de más, con la etiqueta sacada del nombre y en su orden', $json($fields));
    $check(($fields[0]['value'] ?? null) === '300 123 4567', 'a2 el valor llega recortado de espacios', $json($fields[0] ?? null));
    $check(($fields[3]['value'] ?? null) === 'web, correo', 'a3 una lista de casillas se une con comas', $json($fields[3] ?? null));
    $check(ContactFormsController::extraFields($base, $expected) === [], 'a4 sin campos de más, nada: los esperados no se duplican');
    $check(ContactFormsController::extraFields(['NAME' => 'x', 'Message' => 'y'], $expected) === [], 'a5 un esperado con otras mayúsculas tampoco entra');
    echoTerminal(' ');

    echoTerminal('[2/5] Qué campos se excluyen siempre');
    $excluded = [
        'g-recaptcha-response' => 'x', 'h-captcha-response' => 'x', 'cf-turnstile-response' => 'x', 'csrf_token' => 'x',
        'XSRF-TOKEN' => 'x', 'nonce' => 'x', 'password' => 'x', 'Passwd2' => 'x', 'apiToken' => 'x',
        '_method' => 'x', '1phone' => 'x', 'tel%' => 'x', 'a b' => 'x', str_repeat('n', 65) => 'x',
        'nested' => ['a' => 'x'], 'deep' => [['x']], 'object' => null, 'empty' => '   ', 'onlyControl' => "\x00\x01",
    ];
    $fields = ContactFormsController::extraFields($excluded + ['zzKept' => 'sí'], $expected);
    $check($labels($fields) === ['Zz Kept'], 'b1 protección, nombres sin forma segura, anidados, nulos y vacíos no entran', $json($fields));
    $fields = ContactFormsController::extraFields([0 => 'numérica', 'ok' => 'v'], $expected);
    $check($labels($fields) === ['Ok'], 'b2 una clave numérica no entra', $json($fields));
    $fields = ContactFormsController::extraFields(["name\n" => 'x', "phone\n" => 'x', 'ok' => 'v'], $expected);
    $check($labels($fields) === ['Ok'], 'b3 un nombre con salto de línea final («name\\n») no casa con la forma segura', $json($fields));
    $imitations = ['Nombre' => 'x', 'Asunto' => 'x', 'Mensaje' => 'x', 'Email_' => 'x', 'message-' => 'x', 'E-Mail' => 'x', 'correo' => 'x', 'CorreoElectronico' => 'x', 'Otros_campos_del_formulario' => 'x', 'from_' => 'x'];
    $fields = ContactFormsController::extraFields($imitations + ['ok' => 'v'], $expected);
    $check($labels($fields) === ['Ok'], 'b4 los que se llaman como una etiqueta del correo o un esperado (sin mayúsculas, acentos ni signos) no entran', $json($fields));
    $protection = ['pwd' => 'x', 'userPwd' => 'x', 'xsrfKey' => 'x', 'clientSecret' => 'x', 'otp' => 'x', 'otp_code' => 'x', 'pin' => 'x', 'pinCode' => 'x', 'pin2' => 'x', 'totp' => 'x', 'mfa' => 'x', 'passcode' => 'x'];
    $fields = ContactFormsController::extraFields($protection + ['ok' => 'v'], $expected);
    $check($labels($fields) === ['Ok'], 'b5 pwd, xsrf, secret, otp, pin, totp, mfa y passcode no entran', $json($fields));
    $lookAlikes = ['opinion' => 'x', 'spinner' => 'x', 'shipping' => 'x', 'footprint' => 'x', 'pinterest' => 'x', 'passenger' => 'x'];
    $fields = ContactFormsController::extraFields($lookAlikes, $expected);
    $check($labels($fields) === ['Opinion', 'Spinner', 'Shipping', 'Footprint', 'Pinterest', 'Passenger'], 'b6 las palabras que solo contienen pin, otp o pass sí entran', $json($fields));
    echoTerminal(' ');

    echoTerminal('[3/5] Los topes');
    $many = [];
    for ($i = 1; $i <= ContactFormsController::EXTRA_FIELDS_LIMIT + 5; $i++) {
        $many["zzField{$i}"] = "v{$i}";
    }
    $fields = ContactFormsController::extraFields($many, $expected);
    $check(count($fields) === ContactFormsController::EXTRA_FIELDS_LIMIT, 'c1 no entran más de ' . ContactFormsController::EXTRA_FIELDS_LIMIT . ' campos', (string) count($fields));
    $check(($fields[ContactFormsController::EXTRA_FIELDS_LIMIT - 1]['value'] ?? null) === 'v' . ContactFormsController::EXTRA_FIELDS_LIMIT, 'c2 entran los primeros, en orden', $json(end($fields)));
    $fields = ContactFormsController::extraFields(['empty1' => '', 'empty2' => ' '] + $many, $expected);
    $check(count($fields) === ContactFormsController::EXTRA_FIELDS_LIMIT && ($fields[0]['label'] ?? null) === 'Zz Field1', 'c3 los descartados no gastan cupo', $json($fields[0] ?? null));
    $long = str_repeat('ñ', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT + 20);
    $fields = ContactFormsController::extraFields(['comments' => $long, 'exact' => str_repeat('a', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT)], $expected);
    $check(($fields[0]['value'] ?? null) === str_repeat('ñ', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT) . '…', 'c4 un valor largo se corta en ' . ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT . ' caracteres (no bytes) y termina en «…»', (string) mb_strlen($fields[0]['value'] ?? ''));
    $check(($fields[1]['value'] ?? null) === str_repeat('a', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT), 'c5 uno justo en el tope no se corta');
    $fields = ContactFormsController::extraFields(['notes' => "línea uno\r\n\tlínea dos\x00", 'bad' => "zz\xC3"], $expected);
    $check(($fields[0]['value'] ?? null) === 'línea uno línea dos', 'c6 saltos, tabuladores y controles quedan en un espacio', $json($fields[0] ?? null));
    $check(isset($fields[1]['value']) && mb_check_encoding($fields[1]['value'], 'UTF-8'), 'c7 un UTF-8 roto sale como UTF-8 válido', $json($fields[1] ?? null));
    echoTerminal(' ');

    echoTerminal('[4/5] El cuerpo del correo los escapa');
    $mailData = [
        'name' => 'zz-agente-nombre',
        'email' => 'zz-prueba-a@mailinator.com',
        'subject' => 'zz asunto',
        'message' => 'zz mensaje',
        'updates' => false,
        'titleSuffix' => 'ZZ',
        'extraFields' => ContactFormsController::extraFields($base + [
            'phone' => '<script>zzRun(1)</script>',
            'zz-label' => '"comillas" & <b>negrita</b>',
        ], $expected),
    ];
    $body = (new ContactFormMail())->render($mailData);
    $check(!str_contains($body, '<script>zzRun(1)</script>'), 'd1 el <script> no sale vivo');
    $check(str_contains($body, '<strong>Phone:</strong> &lt;script&gt;zzRun(1)&lt;/script&gt;'), 'd2 sale como texto, con su etiqueta');
    $check(str_contains($body, '<strong>Zz label:</strong> &quot;comillas&quot; &amp; &lt;b&gt;negrita&lt;/b&gt;'), 'd3 comillas, & y etiquetas se escapan');
    $check(substr_count($body, 'zz mensaje') === 1 && !str_contains($body, 'Message:</strong>'), 'd4 el mensaje no se repite como campo de más');
    $title = (string) __(LANG_GROUP, 'Otros campos del formulario');
    $titleAt = strpos($body, "<strong>{$title}</strong>");
    $messageAt = strpos($body, 'zz mensaje');
    $check($titleAt !== false && $messageAt !== false && $titleAt > $messageAt && strpos($body, '<strong>Phone:</strong>') > $titleAt && strpos($body, '<strong>Zz label:</strong>') > $titleAt, 'd7 los campos de más van tras el mensaje, bajo su propio título', $json([$messageAt, $titleAt]));
    $bodyMalformed = (new ContactFormMail())->render(['extraFields' => [['label' => 'ok', 'value' => 'zz-bien'], ['label' => ['x'], 'value' => 'zz-mal'], 'zz-suelto']] + $mailData);
    $check(str_contains($bodyMalformed, 'zz-bien') && !str_contains($bodyMalformed, 'zz-mal') && !str_contains($bodyMalformed, 'zz-suelto'), 'd5 una entrada mal formada en extraFields se descarta');
    $bodyWithout = (new ContactFormMail())->render(array_diff_key($mailData, ['extraFields' => true]));
    $check(str_contains($bodyWithout, 'zz mensaje') && !str_contains($bodyWithout, 'Phone:') && !str_contains($bodyWithout, $title), 'd6 sin extraFields el correo es el de siempre, sin el título');
    $tooMany = [];
    for ($i = 1; $i <= ContactFormsController::EXTRA_FIELDS_LIMIT + 3; $i++) {
        $tooMany[] = ['label' => "zzLabel{$i}", 'value' => "zz-valor-{$i}"];
    }
    $tooMany[0]['value'] = str_repeat('x', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT + 40);
    $bodyCapped = (new ContactFormMail())->render(['extraFields' => $tooMany] + $mailData);
    $last = ContactFormsController::EXTRA_FIELDS_LIMIT;
    $check(str_contains($bodyCapped, "zzLabel{$last}:") && !str_contains($bodyCapped, 'zzLabel' . ($last + 1) . ':'), "d8 la definición del correo tampoco pinta más de {$last} campos aunque se los pasen");
    $check(str_contains($bodyCapped, str_repeat('x', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT) . '…') && !str_contains($bodyCapped, str_repeat('x', ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT + 1)), 'd9 ni un valor de más de ' . ContactFormsController::EXTRA_FIELD_LENGTH_LIMIT . ' caracteres');
    $check(in_array($title, ['Otros campos del formulario', 'Other form fields'], true) && str_contains($body, "<strong>{$title}</strong>"), 'd10 el título de la sección es «Otros campos del formulario» (o su inglés)', $title);
    echoTerminal(' ');

    echoTerminal('[5/5] El asunto es opcional');
    $default = (string) __(LANG_GROUP, 'Mensaje desde el sitio web');
    $prefix = (string) __(LANG_GROUP, 'Contacto');
    $definition = new ContactFormMail();
    $subjectData = ['titleSuffix' => 'ZZ'];
    $check($definition->subject($subjectData) === "{$prefix}: {$default} - ZZ", "e1 sin asunto, el del correo es «{$prefix}: {$default} - ZZ»", $definition->subject($subjectData));
    $check($definition->subject(['subject' => ''] + $subjectData) === "{$prefix}: {$default} - ZZ" && $definition->subject(['subject' => '   '] + $subjectData) === "{$prefix}: {$default} - ZZ", 'e2 vacío o en blanco, el mismo');
    $check($definition->subject(['subject' => 'ZZ asunto'] + $subjectData) === "{$prefix}: ZZ asunto - ZZ", 'e3 con asunto, el suyo, como siempre', $definition->subject(['subject' => 'ZZ asunto'] + $subjectData));
    $check(str_contains($definition->render(array_diff_key($mailData, ['subject' => true])), htmlspecialchars("{$prefix}: {$default}", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')), 'e4 el cuerpo lo pinta en «Asunto»');

    $captchaFail = (string) __(LANG_GROUP, 'CAPTCHA_FAIL');
    $originals = [];
    foreach (['GoogleReCaptchaV3SecretKey', 'GoogleReCaptchaV3TestSecretKey', 'contact_form_recipients'] as $configName) {
        $originals[$configName] = get_config($configName);
    }
    $post = function (array $body): array {
        $request = (new RequestRoute('POST', (new UriFactory())->createUri('http://localhost/zz-contact'), new Headers(), [], [], (new StreamFactory())->createStream('')))->withParsedBody($body);
        $decoded = json_decode((string) (new ContactFormsController())->contactMessage($request, new ResponseRoute())->getBody(), true);
        return is_array($decoded) ? $decoded : [];
    };
    try {
        //Sin claves, verifyTokenCaptcha() rechaza sin leer la base; sin destinatarios y con un correo no válido, nada
        //se enviaría ni suscribiría aunque el CAPTCHA pasara.
        set_config('GoogleReCaptchaV3SecretKey', '');
        set_config('GoogleReCaptchaV3TestSecretKey', '');
        set_config('contact_form_recipients', []);
        $form = ['from' => 'https://zz-prueba.test/', 'name' => 'zz-agente', 'email' => 'zz-no-es-correo', 'message' => 'zz mensaje', 'tokenCaptcha' => 'zz-token'];
        $response = $post($form);
        $check(($response['message'] ?? null) === $captchaFail, 'e5 un cuerpo con from, name, email y message, sin subject, pasa la validación (llega al CAPTCHA)', $json($response['message'] ?? $response));
        $response = $post(['subject' => ''] + $form);
        $check(($response['message'] ?? null) === $captchaFail, 'e6 con subject vacío, igual', $json($response['message'] ?? $response));
        $response = $post(array_diff_key($form, ['name' => true]));
        $check(($response['message'] ?? null) !== $captchaFail && ($response['success'] ?? null) === false, 'e7 CONTROL: sin name sigue rechazándose antes del CAPTCHA', $json($response['message'] ?? $response));
        //Sin destinatarios, quien escribe ve un error y nunca «enviado» (H788): con un token que la propia aplicación dio
        //por bueno (la lista de GoogleReCaptchaV3Controller), el CAPTCHA pasa sin red y se llega a la rama sin destinatarios.
        $captchaSettings = new SettingsModel(GoogleReCaptchaV3Controller::CONFIG_NAME);
        $captchaBefore = $captchaSettings->id !== null ? $captchaSettings->value : null;
        set_config('GoogleReCaptchaV3TestSecretKey', 'zz-secreto-de-prueba');
        if ($captchaSettings->id === null) {
            $captchaSettings->name = GoogleReCaptchaV3Controller::CONFIG_NAME;
            $captchaSettings->value = [['token' => 'zz-token-valido']];
            $captchaSettings->save();
        } else {
            $captchaSettings->value = array_merge(array_values((array) $captchaBefore), [['token' => 'zz-token-valido']]);
            $captchaSettings->update();
        }
        try {
            //Con el correo no válido de $form nadie entra en el boletín: el caso no escribe suscriptores.
            $response = $post(['tokenCaptcha' => 'zz-token-valido'] + $form);
            $sent = (string) __(LANG_GROUP, 'El mensaje ha sido enviado.');
            $unknown = (string) __(LANG_GROUP, 'Ha ocurrido un error desconocido, intente más tarde.');
            $check(($response['success'] ?? null) === false && ($response['message'] ?? null) === $unknown && ($response['message'] ?? null) !== $sent, 'e8 DISCRIMINANTE: sin destinatarios, la respuesta es un error (success false, «error desconocido») y nunca «enviado»', $json($response));
            if (NewsletterRoutes::ENABLE) {
                //El boletín: solo un mensaje enviado suscribe, y un correo ya suscrito no se toca (antes, error interno).
                $visitor = 'zz-prueba-contacto-' . bin2hex(random_bytes(3)) . '@example.com';
                $nlTable = NewsletterSuscriberMapper::TABLE;
                $nlDatabase = NewsletterSuscriberMapper::model()->getDatabase();
                $subscribed = function () use ($nlDatabase, $nlTable, $visitor): int {
                    $statement = $nlDatabase->prepare("SELECT COUNT(*) FROM `{$nlTable}` WHERE email = ?");
                    $statement->execute([$visitor]);
                    return (int) $statement->fetchColumn();
                };
                //Los correos de h1 se envían de verdad y quedan en el registro: se borran los suyos, nunca los de antes.
                $mailLogTable = MailLogMapper::TABLE;
                $mailLogDatabase = MailLogMapper::model()->getDatabase();
                $mailLogRecipient = 'zz-prueba-contacto@mailinator.com';
                $mailLogStartStatement = $mailLogDatabase->prepare("SELECT COALESCE(MAX(id), 0) FROM `{$mailLogTable}`");
                $mailLogStartStatement->execute();
                $mailLogStart = (int) $mailLogStartStatement->fetchColumn();
                $mailLogMine = function () use ($mailLogDatabase, $mailLogTable, $mailLogStart, $mailLogRecipient): int {
                    $statement = $mailLogDatabase->prepare("SELECT COUNT(*) FROM `{$mailLogTable}` WHERE id > ? AND recipients LIKE ?");
                    $statement->execute([$mailLogStart, "%{$mailLogRecipient}%"]);
                    return (int) $statement->fetchColumn();
                };
                $withToken = function (string $token) use ($captchaBefore): void {
                    $settings = new SettingsModel(GoogleReCaptchaV3Controller::CONFIG_NAME);
                    $settings->value = array_merge(array_values((array) ($settings->value ?? $captchaBefore ?? [])), [['token' => $token]]);
                    $settings->update();
                };
                try {
                    $withToken('zz-token-sin-destinatarios');
                    $post(['email' => $visitor, 'tokenCaptcha' => 'zz-token-sin-destinatarios'] + $form);
                    $check($subscribed() === 0, 'h2 DISCRIMINANTE: sin destinatarios el mensaje no se envía y el correo no se suscribe', (string) $subscribed());
                    set_config('contact_form_recipients', [$mailLogRecipient]);
                    $answers = [];
                    foreach (['zz-token-uno', 'zz-token-dos'] as $token) {
                        $withToken($token);
                        $answer = $post(['email' => $visitor, 'tokenCaptcha' => $token] + $form);
                        $answers[] = [$answer['success'] ?? null, $answer['message'] ?? null];
                    }
                    $check($answers === [[true, $sent], [true, $sent]], 'h1 DISCRIMINANTE: el mismo correo dos veces responde «enviado» las dos veces (antes, la segunda daba error interno)', $json($answers));
                    $check($subscribed() === 1, 'h1b y queda suscrito una sola vez', (string) $subscribed());
                } finally {
                    $nlDatabase->prepare("DELETE FROM `{$nlTable}` WHERE email = ?")->execute([$visitor]);
                    $mailLogDatabase->prepare("DELETE FROM `{$mailLogTable}` WHERE id > ? AND recipients LIKE ?")->execute([$mailLogStart, "%{$mailLogRecipient}%"]);
                    set_config('contact_form_recipients', []);
                }
                $check($mailLogMine() === 0, 'h3 tras la suite no queda ninguna fila nueva de su destinatario en el registro de correo', (string) $mailLogMine());
            } else {
                echoTerminal("   \e[33m[OMITIDA]\e[39m h1-h2: el boletín está apagado (NewsletterRoutes::ENABLE).");
            }
        } finally {
            $restore = new SettingsModel(GoogleReCaptchaV3Controller::CONFIG_NAME);
            if ($restore->id !== null) {
                if ($captchaBefore === null) {
                    $restore->value = [];
                } else {
                    $restore->value = $captchaBefore;
                }
                $restore->update();
            }
        }
    } finally {
        foreach ($originals as $configName => $original) {
            set_config($configName, $original === false ? null : $original);
        }
    }
    echoTerminal(' ');

    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");

    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los campos de más del formulario de contacto entran en el correo, escapados, acotados y sin los de protección; sin destinatarios, quien escribe ve un error; y el boletín solo suscribe lo enviado, una vez.')->setEffects([CliActions::EFFECT_DATABASE])->register();
