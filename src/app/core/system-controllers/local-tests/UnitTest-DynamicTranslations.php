<?php

//@areas src/app/classes/PiecesPHP/LocalizationSystem/ src/app/classes/API/
//@requires-module API\APIRoutes
//@requires-module Organizations\OrganizationsRoutes
//@requires-module SystemApprovals\SystemApprovalsRoutes

use API\Controllers\APIController;
use Organizations\Mappers\OrganizationMapper;
use PiecesPHP\AI\AIGateway;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Config;
use PiecesPHP\Core\Database\ORM\Statements\Critery\WhereItem;
use PiecesPHP\Core\Database\ORM\Statements\WhereSegment;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Routing\RequestRoute;
use PiecesPHP\Core\Routing\ResponseRoute;
use PiecesPHP\Core\Routing\Slim3Compatibility\Exception\NotFoundException;
use PiecesPHP\LocalizationSystem\Packages\JSONTranslationsPackage;
use PiecesPHP\LocalizationSystem\Util\DynamicTranslationsHelper;
use PiecesPHP\Settings\ORM\SettingsModel;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\Profile\UserProfileMapper;
use PiecesPHP\UserSystem\UserTypes;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use SystemApprovals\Mappers\SystemApprovalsMapper;

$cliTaskName = 'unit-tests';
$cliTaskFlag = 'core/dynamic-translations';
$cliTaskDescription = 'Lo que guardan las traducciones dinámicas conserva la forma de la clave y no trae carga, y registerGroup registra solo lo que falta, con la clave como valor, para quien tenga la ruta';

CliActions::make("{$cliTaskName}:{$cliTaskFlag}", function ($args) {

    echoTerminal('[TEST:DynamicTranslations] Iniciando suite...', true, "\r\n", '33');
    echoTerminal('');

    $passed = 0;
    $failed = 0;

    $check = function (bool $condition, string $name, ?string $detail = null) use (&$passed, &$failed) {
        if ($condition) {
            $passed++;
            echoTerminal("   \e[32m[PASÓ]\e[39m {$name}");
        } else {
            $failed++;
            echoTerminal("   \e[31m[FALLÓ]\e[39m {$name}");
        }
        if ($detail !== null) {
            echoTerminal("      - {$detail}");
        }
        return $condition;
    };

    //──── 1. Lo legítimo se acepta tal cual ─────────────────────────────────────────────
    echoTerminal('[1/9] acceptTranslations() acepta lo que conserva la forma de la clave');

    $claves = ['Hola', 'Hola <b>mundo</b>', 'Ver <a href="/terminos">términos</a>'];
    $resultado = DynamicTranslationsHelper::acceptTranslations($claves, [
        'Hola' => 'Hello',
        'Hola <b>mundo</b>' => 'Hello <b>world</b>',
        'Ver <a href="/terminos">términos</a>' => 'See <a href="/terminos">terms</a>',
    ]);
    $check(($resultado['accepted']['Hola'] ?? null) === 'Hello', 'sin HTML: se acepta');
    $check(($resultado['accepted']['Hola <b>mundo</b>'] ?? null) === 'Hello <b>world</b>', 'con <b>…</b>: se acepta');
    $check(($resultado['accepted']['Ver <a href="/terminos">términos</a>'] ?? null) === 'See <a href="/terminos">terms</a>', 'con <a href>: se acepta y el enlace se conserva');
    $check($resultado['rejected'] === [], 'nada rechazado', json_encode($resultado['rejected'], JSON_UNESCAPED_UNICODE) ?: null);
    echoTerminal(' ');

    //──── 2. Lo que cambia la forma o trae carga se rechaza ─────────────────────────────
    echoTerminal('[2/9] acceptTranslations() rechaza, cada una con su motivo');

    $claves = ['Texto', 'Imagen <img src="a.png">', 'Enlace <a href="/x">aquí</a>', 'Falta', '<script>x</script>'];
    $resultado = DynamicTranslationsHelper::acceptTranslations($claves, [
        'Texto' => 'Text <b>bold</b>',
        'Imagen <img src="a.png">' => 'Image <img src="a.png" onerror="alert(1)">',
        'Enlace <a href="/x">aquí</a>' => 'Link <a href="javascript:alert(1)">here</a>',
        '<script>x</script>' => '<script>x</script>',
        'Sobra' => 'Extra',
    ]);
    $motivo = fn (string $clave): ?string => $resultado['rejected'][$clave] ?? null;
    //DISCRIMINANTE de la guarda: sin la comparación de etiquetas, esta pasaría como aceptada.
    $check($motivo('Texto') === 'etiquetas-distintas', 'una etiqueta añadida: rechazada por etiquetas distintas', var_export($motivo('Texto'), true));
    $check($motivo('Imagen <img src="a.png">') === 'atributo-on', 'un onerror: rechazado', var_export($motivo('Imagen <img src="a.png">'), true));
    $check($motivo('Enlace <a href="/x">aquí</a>') === 'javascript', 'un javascript: rechazado', var_export($motivo('Enlace <a href="/x">aquí</a>'), true));
    $check($motivo('Falta') === 'falta', 'una clave que falta: rechazada', var_export($motivo('Falta'), true));
    $check($motivo('<script>x</script>') === 'etiqueta-prohibida:script', 'un <script> en la clave: rechazado aunque la clave también lo tenga', var_export($motivo('<script>x</script>'), true));
    $check($resultado['accepted'] === [], 'ninguna de las anteriores se acepta', json_encode($resultado['accepted'], JSON_UNESCAPED_UNICODE) ?: null);
    echoTerminal(' ');

    //──── 3. Solo cuentan las claves pedidas ────────────────────────────────────────────
    echoTerminal('[3/9] Lo que la IA añade sin que se pidiera no entra');

    $check(!array_key_exists('Sobra', $resultado['accepted']) && !array_key_exists('Sobra', $resultado['rejected']), 'una clave que sobra: ignorada');
    echoTerminal(' ');

    //──── 4. El esqueleto del original se conserva ─────────────────────────────────────
    echoTerminal('[4/9] Lo aceptado conserva el esqueleto: etiquetas tal cual y no más «"», «<» ni «>» fuera de ellas');

    //La pareja real de about-us en francés (JSON históricos): quita las dos «"» del original y debe seguir pasando.
    $aboutUsKey = 'Iniciativa del <span class="blue-span"><strong>Institut français Colombia (IFCol)</strong></span>, organismo de la <span class="blue-span"><strong>Embajada de Francia en Colombia</strong></span>, nace en el marco del FEF-R "amplificar las coaliciones de actores para promover la cooperación científica entre Francia y Colombia" con el objetivo de reforzar la cooperación científica bilateral. Para responder a esta necesidad, <span class="blue-span">la plataforma</span> actúa como el punto de encuentro para investigadores, instituciones y proyectos de ambos países, creando un entorno digital donde el conocimiento se comparte, las ideas florecen y las oportunidades se hacen realidad.';
    $aboutUsValue = 'Initiative de l’<span class="blue-span"><strong>Institut français Colombia (IFCol)</strong></span>, organisme de <span class="blue-span"><strong>l’Ambassade de France en Colombie</strong></span>, née dans le cadre du FEF-R amplifier des coalitions d’acteurs au service de la coopération scientifique France-Colombie » avec pour objectif de renforcer la coopération scientifique bilatérale. Pour répondre à ce besoin, <span class="blue-span">la plateforme</span> agit comme un point de rencontre pour les chercheurs, institutions et projets des deux pays, créant un environnement numérique où le savoir se partage, les idées fleurissent et les opportunités deviennent réalité.';
    $aceptables = [
        'Hola <strong>mundo</strong>' => 'Hello <strong>world</strong>',
        'Lea los <a href="/terminos?x=1">términos</a>' => 'Read the <a href="/terminos?x=1">terms</a>',
        'No recuerdo <b>mi usuario</b>' => "I don't remember <b>my user</b>",
        'La <em>inscripción</em> está abierta' => "L'<em>inscription</em> est ouverte",
        $aboutUsKey => $aboutUsValue,
    ];
    $resultado = DynamicTranslationsHelper::acceptTranslations(array_keys($aceptables), $aceptables);
    $check(($resultado['accepted']['Hola <strong>mundo</strong>'] ?? null) === 'Hello <strong>world</strong>', 'con <strong>: se acepta');
    $check(isset($resultado['accepted']['Lea los <a href="/terminos?x=1">términos</a>']), 'con <a href="…"> igual: se acepta');
    $check(isset($resultado['accepted']['No recuerdo <b>mi usuario</b>']), 'con apóstrofo en inglés: se acepta');
    $check(isset($resultado['accepted']['La <em>inscripción</em> está abierta']), "francés con «l'»: se acepta");
    $check(isset($resultado['accepted'][$aboutUsKey]), 'la pareja real de about-us en francés (2 «"» → 0): se acepta');
    $check($resultado['rejected'] === [], 'nada rechazado', json_encode($resultado['rejected'], JSON_UNESCAPED_UNICODE) ?: null);

    $rechazables = [
        'Hola <b>mundo</b>' => 'Hello "<b>world</b>',
        'Negrita <b>aquí</b>' => 'Bold <b class="x">here</b>',
        'Ver <a href="/x">aquí</a>' => 'See <a href="/y">here</a>',
        'Abrir <a href="/x">enlace</a>' => 'Open <a href="/x">link" onerror="zz(1)</a>',
        'Uno <i>dos</i>' => 'One <i>two</i> >',
        'Nombre del campo' => 'X" autofocus onfocus="zz(1)" x="',
        //Sin on…=, para que solo los pare el esqueleto (on…= ya lo rechaza atributo-on en cualquier sitio).
        'Cerrar <a href="/x">enlace</a>' => 'Close <a href="/x">link" autofocus x="</a>',
        'Apellido del campo' => 'X" autofocus x="',
    ];
    $resultado = DynamicTranslationsHelper::acceptTranslations(array_keys($rechazables), $rechazables);
    $motivo = fn (string $clave): ?string => $resultado['rejected'][$clave] ?? null;
    //DISCRIMINANTE de la guarda: sin la regla del esqueleto, todas estas pasarían como aceptadas.
    $check($motivo('Hola <b>mundo</b>') === 'estructura-distinta', 'una «"» de más: rechazada', var_export($motivo('Hola <b>mundo</b>'), true));
    $check($motivo('Negrita <b>aquí</b>') === 'estructura-distinta', 'un atributo nuevo: rechazado', var_export($motivo('Negrita <b>aquí</b>'), true));
    $check($motivo('Ver <a href="/x">aquí</a>') === 'estructura-distinta', 'un href cambiado: rechazado', var_export($motivo('Ver <a href="/x">aquí</a>'), true));
    $check($motivo('Abrir <a href="/x">enlace</a>') !== null, 'un onerror metido fuera de la etiqueta: rechazado', var_export($motivo('Abrir <a href="/x">enlace</a>'), true));
    $check($motivo('Cerrar <a href="/x">enlace</a>') === 'estructura-distinta', 'comillas y un atributo metidos fuera de la etiqueta: rechazado', var_export($motivo('Cerrar <a href="/x">enlace</a>'), true));
    $check($motivo('Uno <i>dos</i>') === 'estructura-distinta', 'un «>» suelto de más: rechazado', var_export($motivo('Uno <i>dos</i>'), true));
    $check($motivo('Nombre del campo') !== null, 'comillas y un onfocus en una clave que no las trae (pintada en un atributo): rechazada', var_export($motivo('Nombre del campo'), true));
    $check($motivo('Apellido del campo') === 'estructura-distinta', 'comillas en una clave que no las trae (pintada en un atributo): rechazada', var_export($motivo('Apellido del campo'), true));
    $check($resultado['accepted'] === [], 'ninguna de las anteriores se acepta', json_encode($resultado['accepted'], JSON_UNESCAPED_UNICODE) ?: null);
    echoTerminal(' ');

    //──── 5. Etiquetas con «>» entre comillas, on…= fuera de etiqueta y marcadores ──────
    echoTerminal('[5/9] Un «>» entre comillas no cierra la etiqueta, on…= se rechaza en cualquier sitio y los marcadores se conservan');

    $casos = [
        'Título <span title="a>b">Hola</span>' => 'Title <span title="a>" onmouseover=x(1) >Hola</span>',
        'Aviso <span title="a>b">Hola</span>' => 'Notice <span title="a>" autofocus>Hola</span>',
        'Etiqueta del campo' => "x' onmouseover='x(1)'",
        'Hola "mundo" aquí' => 'Hola " onmouseover="x(1)"',
        'Ponemos on= aquí, con salmón=rico' => 'We put on= here, with saumon=bon',
        'Hola %s' => 'Hello %s %s',
        'Saludo %s' => 'Greeting %999999999s',
        'Hola ${x}' => 'Hello',
        '%1$s de %2$s' => '%2$s of %1$s',
        '50 % de descuento' => '50 % de réduction',
        '30 % de recargo' => '30% surcharge',
        'Fue contactado desde %s' => 'Contacted from % s ',
    ];
    $resultado = DynamicTranslationsHelper::acceptTranslations(array_keys($casos), $casos);
    $motivo = fn (string $clave): ?string => $resultado['rejected'][$clave] ?? null;
    $check($motivo('Título <span title="a>b">Hola</span>') !== null, 'un «>» dentro de title y un onmouseover después: rechazado', var_export($motivo('Título <span title="a>b">Hola</span>'), true));
    //DISCRIMINANTE de la etiqueta con comillas: sin ella, «<span title="a>» se toma por la etiqueta entera y esto pasa.
    $check($motivo('Aviso <span title="a>b">Hola</span>') === 'estructura-distinta', 'un «>» dentro de title y un atributo colado: rechazado', var_export($motivo('Aviso <span title="a>b">Hola</span>'), true));
    //DISCRIMINANTE de on…= en cualquier sitio: sin «<» delante, la regla vieja no lo veía.
    $check($motivo('Etiqueta del campo') === 'atributo-on', "x' onmouseover='x(1)': rechazado", var_export($motivo('Etiqueta del campo'), true));
    $check($motivo('Hola "mundo" aquí') === 'atributo-on', 'Hola " onmouseover="x(1)" con clave de dos «"»: rechazado', var_export($motivo('Hola "mundo" aquí'), true));
    $check(isset($resultado['accepted']['Ponemos on= aquí, con salmón=rico']), '«on=» y «salmón=» en texto normal: se aceptan', var_export($motivo('Ponemos on= aquí, con salmón=rico'), true));
    //DISCRIMINANTE de los marcadores: sin la regla, los tres pasarían.
    $check($motivo('Hola %s') === 'marcadores-distintos', 'un %s de más: rechazado', var_export($motivo('Hola %s'), true));
    $check($motivo('Saludo %s') === 'marcadores-distintos', '%999999999s en lugar de %s: rechazado', var_export($motivo('Saludo %s'), true));
    $check($motivo('Hola ${x}') === 'marcadores-distintos', 'un ${x} perdido: rechazado', var_export($motivo('Hola ${x}'), true));
    $check(isset($resultado['accepted']['%1$s de %2$s']), '%1$s y %2$s reordenados: se aceptan', var_export($motivo('%1$s de %2$s'), true));
    //Para sprintf «50 % de» es «% d»: la traducción lo conserva o se rechaza.
    $check(isset($resultado['accepted']['50 % de descuento']), '«50 % de» conservado («% d» para sprintf): se acepta', var_export($motivo('50 % de descuento'), true));
    $check($motivo('30 % de recargo') === 'marcadores-distintos', '«30 % de» → «30% surcharge» («% d» → «% s»): rechazado', var_export($motivo('30 % de recargo'), true));
    $check(isset($resultado['accepted']['Fue contactado desde %s']), '«% s» cuenta como %s: se acepta', var_export($motivo('Fue contactado desde %s'), true));
    echoTerminal(' ');

    //──── 6. Marcadores con los que sprintf lanzaría ─────────────────────────────────────
    echoTerminal('[6/9] Lo que haría lanzar a sprintf(__(…)) no se acepta, aunque la clave lo traiga igual');

    //Con la clave 'Hola %s', cada uno de estos hace que sprintf($valor, 'X') lance (ArgumentCountError o ValueError).
    $lanzan = ['%h', '%H', '%ls', '% sabor', '%*s', '%.*s', '%y', '%', '%5'];
    foreach ($lanzan as $sufijo) {
        $valor = "Hello %s {$sufijo}";
        $resultado = DynamicTranslationsHelper::acceptTranslations(['Hola %s'], ['Hola %s' => $valor]);
        //DISCRIMINANTE del lector fiel a sprintf: con el anterior, los nueve pasaban.
        $check(($resultado['rejected']['Hola %s'] ?? null) === 'marcadores-distintos', "'Hola %s' → '{$valor}': rechazado", var_export($resultado['rejected']['Hola %s'] ?? null, true));
    }
    //El relleno «'» toma UN byte en sprintf: con «ñ» lee el segundo byte como conversión y lanza.
    $resultado = DynamicTranslationsHelper::acceptTranslations(['Hola %s'], ['Hola %s' => "Hello %'ñs"]);
    $check(($resultado['rejected']['Hola %s'] ?? null) === 'marcadores-distintos', "DISCRIMINANTE: 'Hola %s' → 'Hello %'ñs' (relleno de varios bytes): rechazado", var_export($resultado['rejected']['Hola %s'] ?? null, true));
    $resultado = DynamicTranslationsHelper::acceptTranslations(['Hola %5s'], ['Hola %5s' => "Hello %'*5s"]);
    $check(isset($resultado['accepted']['Hola %5s']), "'Hola %5s' → 'Hello %'*5s' (relleno ASCII): se acepta", var_export($resultado['rejected']['Hola %5s'] ?? null, true));
    $resultado = DynamicTranslationsHelper::acceptTranslations(['Total %y', 'Quedan 5 %'], ['Total %y' => 'Total %y', 'Quedan 5 %' => '5 % left %']);
    $check(($resultado['rejected']['Total %y'] ?? null) === 'marcadores-distintos', 'una conversión desconocida se rechaza aunque la clave la traiga igual', var_export($resultado['rejected']['Total %y'] ?? null, true));
    $check(($resultado['rejected']['Quedan 5 %'] ?? null) === 'marcadores-distintos', 'un «%» al final del valor se rechaza aunque la clave lo traiga', var_export($resultado['rejected']['Quedan 5 %'] ?? null, true));
    $resultado = DynamicTranslationsHelper::acceptTranslations(['%1$s de %2$s', 'Hola %ls'], ['%1$s de %2$s' => '%2$s of %1$s', 'Hola %ls' => 'Hello %s']);
    $check(isset($resultado['accepted']['%1$s de %2$s']), '%1$s y %2$s reordenados: se aceptan', var_export($resultado['rejected']['%1$s de %2$s'] ?? null, true));
    $check(isset($resultado['accepted']['Hola %ls']), '«%ls» es «%s» para sprintf (la «l» no consume argumento): se acepta', var_export($resultado['rejected']['Hola %ls'] ?? null, true));
    echoTerminal(' ');

    //──── 7. translateGroup no traduce al idioma por omisión ────────────────────────────
    echoTerminal('[7/9] translateGroup rechaza como destino el idioma por omisión del sitio');

    $validar = new \ReflectionMethod(APIController::class, 'dynamicTranslationsInputError');
    $controlador = new APIController();
    $porOmision = Config::get_default_lang();
    $otro = null;
    foreach (Config::get_allowed_langs() as $idioma) {
        if ($idioma !== $porOmision) {
            $otro = $idioma;
            break;
        }
    }
    $error = $validar->invoke($controlador, $porOmision, 'zz-agente-jrn', ['Hola']);
    //DISCRIMINANTE: sin la comprobación, el idioma por omisión está entre los permitidos y pasa.
    $check($error === __(APIController::LANG_GROUP, 'El idioma de destino es el idioma por omisión del sitio: no se traduce.'), "to={$porOmision} (el idioma por omisión): rechazado", var_export($error, true));
    $check($otro !== null && $validar->invoke($controlador, $otro, 'zz-agente-jrn', ['Hola']) === null, 'otro idioma permitido (' . var_export($otro, true) . '): pasa la validación');
    echoTerminal(' ');

    //──── 8 y 9. registerGroup y quién llega a él ───────────────────────────────────────
    if ($otro === null) {
        $check(false, 'b- CANARIO: hay un idioma permitido distinto del de por omisión');
        return ['success' => false, 'message' => 'Sin un segundo idioma permitido no se prueba registerGroup.'];
    }
    $database = (new BaseModel())->getDatabase();
    if (!$check($database !== null, 'b0 hay conexión a la base')) {
        return ['success' => false, 'message' => 'Sin conexión a la base.'];
    }
    $prefijo = 'zz-prueba-registro-' . bin2hex(random_bytes(3));
    $grupo = 'zz-agente-jrv';
    $check(preg_match(DynamicTranslationsHelper::GROUP_PATTERN, $grupo) === 1, 'b1 CANARIO: el grupo de prueba cumple GROUP_PATTERN');
    $tablaUsuarios = UsersModel::TABLE;
    $usuarios = [];
    $previoUsuario = get_config('current_user');
    $previoGuardado = get_config('pcsphp_current_user_stored');
    $centroPrevio = get_config(AIGateway::CONFIG_NAME);
    $estaticasPrevias = get_config('pcsphp_system_translations');

    //Las dos filas de la opción, en crudo: se restauran tal cual, también la ausencia de fila.
    $tablaOpciones = (new SettingsModel())->getModel()->getTable();
    $config = get_config('DYNAMIC_TRANSLATIONS');
    $nombresFilas = [
        GenericContentPseudoMapper::nameFor((string) $config['dataConfigName']),
        GenericContentPseudoMapper::nameFor((string) $config['lastDateConfigName']),
    ];
    $filasOpcion = function () use ($database, $tablaOpciones, $nombresFilas): array {
        $filas = [];
        foreach ($nombresFilas as $nombre) {
            $consulta = $database->prepare("SELECT * FROM `{$tablaOpciones}` WHERE BINARY name = ?");
            $consulta->execute([$nombre]);
            $fila = $consulta->fetch(\PDO::FETCH_ASSOC);
            $filas[$nombre] = $fila === false ? null : $fila;
        }
        return $filas;
    };
    $filasPrevias = $filasOpcion();
    $pendiente = fn (): array => (array) (GenericContentPseudoMapper::getContentData((string) $config['dataConfigName']) ?? []);
    $pendientePrevio = $pendiente();

    $crearUsuario = function (string $sufijo, int $tipo) use ($prefijo, &$usuarios): int {
        $u = new UsersModel();
        $u->username = "{$prefijo}-{$sufijo}";
        $u->email = "{$prefijo}-{$sufijo}@example.com";
        $u->password = password_hash(bin2hex(random_bytes(12)), \PASSWORD_DEFAULT);
        $u->firstname = 'Zz';
        $u->secondname = '';
        $u->firstLastname = 'Registro';
        $u->secondLastname = '';
        $u->type = $tipo;
        $u->status = UsersModel::STATUS_USER_ACTIVE;
        $u->failedAttempts = 0;
        $u->organization = OrganizationMapper::INITIAL_ID_GLOBAL;
        $u->createdAt = new \DateTime();
        $u->modifiedAt = $u->createdAt;
        $u->save();
        $usuarios[$sufijo] = (int) $u->id;
        return (int) $u->id;
    };
    $comoUsuario = function (?int $id): void {
        set_config('current_user', $id === null ? null : (object) ['id' => $id]);
        set_config('pcsphp_current_user_stored', null);
    };
    //Atiende como translations(): devuelve el código y el cuerpo, o '403'/'404' si lanza. CLI: requestIsSameDomain() da true.
    $atender = function (string $accion, array $cuerpo = [], string $metodo = 'POST'): array {
        $peticion = (new RequestRoute($metodo, (new UriFactory())->createUri('http://localhost/zz-prueba-registro'), new Headers(), [], [], (new StreamFactory())->createStream('')))
            ->withParsedBody($cuerpo)
            ->withAttribute('actionType', $accion)
            ->withAttribute('route', null);
        try {
            $respuesta = (new APIController())->translations($peticion, new ResponseRoute());
            $json = json_decode((string) $respuesta->getBody(), true);
            return ['status' => (string) $respuesta->getStatusCode(), 'body' => is_array($json) ? $json : []];
        } catch (HttpForbiddenException $e) {
            return ['status' => '403', 'body' => []];
        } catch (NotFoundException $e) {
            return ['status' => '404', 'body' => []];
        }
    };
    $registrar = fn (string $idioma, array $claves, array $extra = []): array => $atender('registerGroup', array_merge(['to' => $idioma, 'group' => $grupo, 'keys' => json_encode($claves)], $extra));
    $enPendiente = fn (string $idioma, string $clave) => $pendiente()[$idioma][$grupo][$clave] ?? null;
    $detalle = fn (array $r): string => $r['status'] . ' ' . json_encode($r['body'], JSON_UNESCAPED_UNICODE);
    //El centro de IA en memoria: encendido, con la lista de tipos que se pida, o apagado.
    $centro = fn (bool $encendido, ?array $tipos = null): array => ['enabled' => $encendido, 'capabilities' => $tipos === null ? [] : ['translation' => ['enabled' => true, 'userTypes' => $tipos]]];
    //La misma expresión que APIRoutes: la URL llega al navegador solo con permiso.
    $endpoints = function (): array {
        $register = ['actionType' => 'registerGroup'];
        $translate = ['actionType' => 'translateGroup'];
        $canTranslate = APIController::translationAIAvailable() && APIController::currentUserCanTranslate() && APIController::allowedRoute('translations-actions-full', $translate);
        $registerURL = APIController::allowedRoute('translations-actions-full', $register) ? (string) APIController::routeName('translations-actions-full', $register) : '';
        return [
            'register' => $registerURL,
            'translate' => $canTranslate ? (string) APIController::routeName('translations-actions-full', $translate) : '',
            'aiEnabled' => $registerURL !== '' && APIController::translationAIAvailable(),
        ];
    };
    $fijarPendiente = function (array $datos) use ($config): void {
        GenericContentPseudoMapper::setContentData((string) $config['dataConfigName'], $datos);
    };
    $constante = fn (string $nombre) => (new \ReflectionClassConstant(APIController::class, $nombre))->getValue();
    $fuenteRutas = (string) file_get_contents(basepath('app/classes/API/APIRoutes.php'));

    try {
        $check(\PiecesPHP\AI\AICapabilityRegistry::get('translation') !== null, 'b2 CANARIO: la traducción está registrada en el centro de IA');
        set_config(AIGateway::CONFIG_NAME, $centro(true));
        $check(APIController::translationAIAvailable(), 'b3 CANARIO: con el centro encendido, la IA está disponible');
        $root = $crearUsuario('root', UsersModel::TYPE_USER_ROOT);
        $admin = $crearUsuario('admin', UsersModel::TYPE_USER_ADMIN_GRAL);
        $general = $crearUsuario('general', UsersModel::TYPE_USER_GENERAL);

        //──── 8. registerGroup ───────────────────────────────────────────────────────────
        echoTerminal('[8/9] registerGroup guarda clave→clave solo lo que falta, sin leer valores del cuerpo y sin la IA');
        $comoUsuario($root);

        //r1
        $k1 = 'zz-jrv Hola uno';
        $k2 = 'zz-jrv Hola dos';
        $r = $registrar($otro, [$k1]);
        $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1 && $enPendiente($otro, $k1) === $k1, 'r1a una clave nueva: saved 1 y vale su clave', $detalle($r));
        $r = $registrar($otro, [$k1, $k2]);
        //DISCRIMINANTE de «solo lo que falta»: sin el filtro, la respuesta trae también k1 aunque no se guardó.
        $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1 && array_keys($r['body']['translation'][$grupo] ?? []) === [$k2] && $enPendiente($otro, $k2) === $k2, 'r1b dos claves, una ya registrada: saved 1, solo la nueva en la respuesta y guardada', $detalle($r));
        $check(($r['body']['translation'] ?? null) === [$grupo => [$k2 => $k2]], 'r1c la respuesta es translation[grupo][clave] = clave');

        //r2: un valor mandado en el cuerpo, bajo cualquier forma, se ignora
        $k3 = 'zz-jrv Hola tres';
        $r = $registrar($otro, [$k3], [
            'values' => [$k3 => 'MALICIOSO <script>x</script>'],
            'translation' => [$k3 => 'MALICIOSO <script>x</script>'],
            'translations' => [$grupo => [$k3 => 'MALICIOSO']],
        ]);
        //DISCRIMINANTE: tomar el valor del cuerpo guardaría 'MALICIOSO…' en vez de la clave.
        $check($r['status'] === '200' && $enPendiente($otro, $k3) === $k3 && !str_contains((string) json_encode($pendiente()), 'MALICIOSO'), 'r2a values/translation/translations en el cuerpo se ignoran: se guarda la clave', $detalle($r));
        $k4 = 'zz-jrv Hola cuatro';
        $r = $atender('registerGroup', ['to' => $otro, 'group' => $grupo, 'keys' => [$k4 => 'MALICIOSO']]);
        $check($r['status'] === '400' && $enPendiente($otro, $k4) === null && !str_contains((string) json_encode($pendiente()), 'MALICIOSO'), 'r2b keys como objeto clave→valor: 400 y nada guardado', $detalle($r));

        //r3: nunca sobrescribe
        $k5 = 'zz-jrv Hola cinco';
        $k6 = 'zz-jrv Hola seis';
        $cargadas = is_array($estaticasPrevias) ? $estaticasPrevias : [];
        $cargadas[$otro][$grupo][$k5] = 'Traducción estática';
        set_config('pcsphp_system_translations', $cargadas);
        $r = $registrar($otro, [$k5]);
        $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 0 && $enPendiente($otro, $k5) === null, 'r3a una clave con traducción estática: saved 0 y no entra en la opción', $detalle($r));
        set_config('pcsphp_system_translations', $estaticasPrevias);
        $datos = $pendiente();
        $datos[$otro][$grupo][$k6] = 'Valor ya traducido';
        GenericContentPseudoMapper::setContentData((string) $config['dataConfigName'], $datos);
        $r = $registrar($otro, [$k6]);
        $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 0 && $enPendiente($otro, $k6) === 'Valor ya traducido', 'r3b una clave pendiente con otro valor: saved 0 y queda el valor anterior', $detalle($r));

        //r4: topes y grupo
        $antes = json_encode($pendiente());
        $muchas = [];
        for ($i = 0; $i <= DynamicTranslationsHelper::KEYS_MAX_PER_GROUP; $i++) {
            $muchas[] = "zz-jrv tope {$i}";
        }
        $r = $registrar($otro, $muchas);
        $check($r['status'] === '400' && ($r['body']['saved'] ?? null) === 0, 'r4a KEYS_MAX_PER_GROUP + 1 claves: 400', $detalle($r));
        $r = $registrar($otro, [str_repeat('x', DynamicTranslationsHelper::KEY_MAX_LENGTH + 1)]);
        $check($r['status'] === '400', 'r4b una clave de KEY_MAX_LENGTH + 1: 400', substr($detalle($r), 0, 200));
        $r = $atender('registerGroup', ['to' => $otro, 'group' => 'zz grupo/inválido', 'keys' => json_encode([$k1])]);
        $check($r['status'] === '400', 'r4c grupo inválido: 400', $detalle($r));
        $r = $atender('registerGroup', ['to' => 'zz', 'group' => $grupo, 'keys' => json_encode(['zz-jrv idioma'])]);
        $check($r['status'] === '400', 'r4d idioma no permitido: 400', $detalle($r));
        $check(json_encode($pendiente()) === $antes, 'r4e los rechazos no escriben nada');

        //r5: el idioma por omisión, sí en registerGroup y no en translateGroup
        $k7 = 'zz-jrv Hola siete';
        $r = $registrar($porOmision, [$k7]);
        $check($r['status'] === '200' && $enPendiente($porOmision, $k7) === $k7, "r5a registerGroup admite el idioma por omisión ({$porOmision})", $detalle($r));
        $check($validar->invoke($controlador, $porOmision, $grupo, [$k7]) !== null && $validar->invoke($controlador, $porOmision, $grupo, [$k7], true) === null, 'r5b DISCRIMINANTE: sin el permiso explícito, el idioma por omisión sigue rechazado (translateGroup)');

        //r6: con la IA apagada
        set_config(AIGateway::CONFIG_NAME, $centro(false));
        $k8 = 'zz-jrv Hola ocho';
        $r = $registrar($otro, [$k8]);
        $check(!APIController::translationAIAvailable() && $r['status'] === '200' && $enPendiente($otro, $k8) === $k8, 'r6a con la IA apagada, registerGroup funciona', $detalle($r));
        $t = $atender('translateGroup', ['to' => $otro, 'group' => $grupo, 'keys' => json_encode([$k1])]);
        $check($t['status'] === '404', 'r6b y con la IA apagada translateGroup da 404', $detalle($t));
        set_config(AIGateway::CONFIG_NAME, $centro(true));

        //Métodos y retirada
        $r = $atender('registerGroup', ['to' => $otro, 'group' => $grupo, 'keys' => json_encode([$k1])], 'GET');
        $check($r['status'] === '405', 'm1 GET a registerGroup: 405', $detalle($r));
        $r = $atender('saveGroup', ['to' => $otro, 'group' => $grupo, 'keys' => json_encode([$k1])]);
        $check($r['status'] === '410' && ($r['body']['message'] ?? null) === __(APIController::LANG_GROUP, 'saveGroup ya no guarda traducciones: use registerGroup o translateGroup.'), 'm2 saveGroup: 410 con el mensaje que apunta a registerGroup', $detalle($r));
        $comoUsuario(null);
        $r = $registrar($otro, [$k1]);
        $check($r['status'] === '403', 'm3 sin usuario, 403', $detalle($r));

        //──── Validación UTF-8 (H2) y reserva 'default' (H4) ──────────────────────────────
        $comoUsuario($root);
        $antes = json_encode($pendiente());
        //keys llega como lista PHP: un JSON con un byte inválido ni siquiera se decodificaría y no discriminaría.
        $r = $atender('registerGroup', ['to' => $otro, 'group' => $grupo, 'keys' => ["zz-jrv malo \xFF"]]);
        //DISCRIMINANTE de mb_check_encoding: sin él, la clave pasa y json_encode de la opción daría false.
        $check($r['status'] === '400' && ($r['body']['message'] ?? null) === __(APIController::LANG_GROUP, 'Cada clave debe ser texto UTF-8 válido.'), 'h2a una clave con el byte \xFF: 400 con su mensaje', $detalle($r));
        $r = $atender('registerGroup', ['to' => $otro, 'group' => "{$grupo}-\xFF", 'keys' => ['zz-jrv ok']]);
        $check($r['status'] === '400', 'h2b un grupo con el byte \xFF: 400', $detalle($r));
        $check(json_encode($pendiente()) === $antes, 'h2c ninguno de los dos escribe nada');

        $kd = 'zz-jrv con default';
        $kn = 'zz-jrv sin default';
        $cargadas = is_array($estaticasPrevias) ? $estaticasPrevias : [];
        $cargadas['default'][$grupo][$kd] = 'Valor de default';
        set_config('pcsphp_system_translations', $cargadas);
        $r = $registrar($otro, [$kd, $kn]);
        //DISCRIMINANTE: sin la guarda de 'default', saved sería 2 y la clave taparía la reserva.
        $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1 && $enPendiente($otro, $kd) === null && $enPendiente($otro, $kn) === $kn, 'h4 una clave con valor en default no se registra; otra sin default, sí', $detalle($r));
        set_config('pcsphp_system_translations', $estaticasPrevias);

        //──── Topes globales, cada uno en el borde ────────────────────────────────────────
        $maxClaves = $constante('DYNAMIC_KEYS_MAX_PER_LANG_GROUP');
        $maxGrupos = $constante('DYNAMIC_GROUPS_MAX_PER_LANG');
        $maxBytes = $constante('DYNAMIC_STORED_MAX_BYTES');
        $check($maxClaves === 500 && $maxGrupos === 100 && $maxBytes === 2 * 1024 * 1024, 't0 CANARIO: los topes son 500 claves, 100 grupos y 2 MiB', json_encode([$maxClaves, $maxGrupos, $maxBytes]) ?: '');
        $volcado = \PiecesPHP\LocalizationSystem\Util\DynamicTranslationsHelper::getCurrentDynamicTranslationsJSON()->getData();
        $volcado = is_array($volcado) ? $volcado : [];
        $claves = fn (array $d, string $g): array => isset($d[$otro][$g]) && is_array($d[$otro][$g]) ? array_map('strval', array_keys($d[$otro][$g])) : [];
        $grupos = fn (array $d): array => isset($d[$otro]) && is_array($d[$otro]) ? array_map('strval', array_keys($d[$otro])) : [];
        $mensajeClaves = sprintf(__(APIController::LANG_GROUP, 'El grupo alcanzó el tope de %s textos por idioma: no se guardó nada.'), $maxClaves);
        $mensajeGrupos = sprintf(__(APIController::LANG_GROUP, 'El idioma alcanzó el tope de %s grupos de traducción: no se guardó nada.'), $maxGrupos);
        $mensajeBytes = sprintf(__(APIController::LANG_GROUP, 'Las traducciones dinámicas guardadas alcanzaron el tope de %s bytes: no se guardó nada.'), $maxBytes);

        //Claves por grupo e idioma: a 499 (con lo volcado) entra una; dos, no, y no entra ni la primera.
        $gk = 'zz-agente-jrv-claves';
        $datos = $pendientePrevio;
        $llenas = [];
        $yaVolcadas = count($claves($volcado, $gk));
        for ($i = 0; $i < $maxClaves - 1 - $yaVolcadas; $i++) {
            $llenas[sprintf('zz-jrv-%03d', $i)] = sprintf('zz-jrv-%03d', $i);
        }
        $datos[$otro][$gk] = $llenas;
        $fijarPendiente($datos);
        $antes = json_encode($pendiente());
        $r = $atender('registerGroup', ['to' => $otro, 'group' => $gk, 'keys' => json_encode(['zz-jrv-nueva-a', 'zz-jrv-nueva-b'])]);
        //DISCRIMINANTE del tope de claves: sin él (o con uno mayor), las dos entran.
        $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeClaves && json_encode($pendiente()) === $antes, 't1a 499 + 2 claves nuevas (501): 400 y NADA escrito, ni la primera', $detalle($r));
        $r = $atender('registerGroup', ['to' => $otro, 'group' => $gk, 'keys' => json_encode(['zz-jrv-nueva-a'])]);
        $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1 && ($pendiente()[$otro][$gk]['zz-jrv-nueva-a'] ?? null) === 'zz-jrv-nueva-a', 't1b 499 + 1 (justo 500): 200 y guardada', $detalle($r));
        $r = $atender('registerGroup', ['to' => $otro, 'group' => $gk, 'keys' => json_encode(['zz-jrv-nueva-b'])]);
        $check($r['status'] === '400' && !isset($pendiente()[$otro][$gk]['zz-jrv-nueva-b']), 't1c ya en 500, una más: 400 y no se guarda', $detalle($r));
        //translateGroup mira el tope ANTES de la IA; solo se prueba si no hay proveedor que pudiera llamarse.
        set_config(AIGateway::CONFIG_NAME, $centro(true));
        $sinProveedor = false;
        try {
            AIGateway::translator();
        } catch (\PiecesPHP\AI\AIUnavailableException $e) {
            $sinProveedor = true;
        } catch (\Throwable $e) {
            $sinProveedor = false;
        }
        if (!$sinProveedor) {
            echoTerminal('   [OMITIDO] t1d/t1e translateGroup en el tope: AIGateway::translator() no lanza (hay proveedor), y no se arriesga una llamada real');
        } else {
            $antes = json_encode($pendiente());
            $r = $atender('translateGroup', ['to' => $otro, 'group' => $gk, 'keys' => json_encode(['zz-jrv-nueva-c'])]);
            $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeClaves && json_encode($pendiente()) === $antes, 't1e translateGroup en el tope: 400 antes de la IA y nada escrito', $detalle($r));
        }

        //Grupos por idioma: a 99 (volcados + pendientes) entra el centésimo; el 101, no.
        $datos = $pendientePrevio;
        $existentes = array_unique(array_merge($grupos($volcado), $grupos($datos)));
        $faltan = $maxGrupos - 1 - count(array_diff($existentes, [$grupo]));
        $datos[$otro] = isset($datos[$otro]) && is_array($datos[$otro]) ? $datos[$otro] : [];
        for ($i = 0; $i < $faltan; $i++) {
            $datos[$otro][sprintf('zz-agente-jrv-%03d', $i)] = [sprintf('zz-jrv-%03d', $i) => sprintf('zz-jrv-%03d', $i)];
        }
        $fijarPendiente($datos);
        $uniones = fn (): int => count(array_unique(array_merge($grupos($volcado), $grupos($pendiente()))));
        if ($check($faltan >= 0 && $uniones() === $maxGrupos - 1, 't2a CANARIO: el idioma queda con 99 grupos entre volcados y pendientes', (string) $uniones())) {
            $antes = json_encode($pendiente());
            $r = $atender('registerGroup', ['to' => $otro, 'group' => 'zz-agente-jrv-g100', 'keys' => json_encode(['zz-jrv-g100'])]);
            $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1, 't2b el grupo número 100: 200 y guardado', $detalle($r));
            $antes = json_encode($pendiente());
            $r = $atender('registerGroup', ['to' => $otro, 'group' => 'zz-agente-jrv-g101', 'keys' => json_encode(['zz-jrv-g101'])]);
            //DISCRIMINANTE del tope de grupos.
            $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeGrupos && json_encode($pendiente()) === $antes && !isset($pendiente()[$otro]['zz-agente-jrv-g101']), 't2c el grupo 101: 400 y NADA escrito', $detalle($r));
        }

        //──── Lo que ocupa ESCRITO (D4), la estimación de translateGroup (D5) y las entradas por idioma (D8) ──────
        //La unión de volcado y pendiente, como la escribe el volcado; con los indicadores de writeJSONFile() o con otros.
        $unir = function (array $pend) use ($volcado): array {
            $union = $volcado;
            foreach ($pend as $l => $gs) {
                foreach (is_array($gs) ? $gs : [] as $g => $ts) {
                    foreach (is_array($ts) ? $ts : [] as $k => $v) {
                        $union[$l][$g][$k] = $v;
                    }
                }
            }
            return $union;
        };
        $escrito = fn (array $pend, int $indicadores = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES): int => strlen((string) json_encode(new JSONTranslationsPackage(new \DateTime(), $unir($pend)), $indicadores));
        $claveDe = fn (string $inicio, int $bytes, int $tildes): string => $inicio . str_repeat('á', $tildes) . str_repeat('y', max(0, $bytes - strlen($inicio) - 2 * $tildes));
        $limite = new \ReflectionMethod(APIController::class, 'dynamicTranslationsLimitError');
        $estimar = new \ReflectionMethod(APIController::class, 'dynamicTranslationsEstimate');

        //Bytes: un relleno deja la unión escrita a 2400 bytes del tope; cada borde se calcula sobre lo que resta.
        $datos = $pendientePrevio;
        $gb = 'zz-agente-jrv-bytes';
        $destino = $gb . '-base';
        $datos[$otro][$destino] = ['zz-jrv-base' => 'zz-jrv-base'];
        $datos[$otro][$gb . '-relleno'] = ['zz-jrv-relleno' => ''];
        $datos[$otro][$gb . '-relleno']['zz-jrv-relleno'] = str_repeat('x', (int) max(0, $maxBytes - $escrito($datos) - 2400));
        $fijarPendiente($datos);
        $resto = $maxBytes - $escrito($pendiente());
        $largoAscii = intdiv($resto - 6, 2);
        $largoEstimado = intdiv($resto - 6, 3);
        //«,"k":"v"» dentro de un grupo con claves: 6 bytes más la clave y el valor, ESCRITOS.
        if ($check($resto === 2400 && $largoAscii + 1 <= DynamicTranslationsHelper::KEY_MAX_LENGTH, 't3a CANARIO: la unión escrita queda a 2400 bytes del tope y el borde cabe en una clave', "resto {$resto}")) {
            $antes = json_encode($pendiente());
            $r = $atender('registerGroup', ['to' => $otro, 'group' => $destino, 'keys' => json_encode([str_pad('zz-jrv-p', $largoAscii + 1, 'z')])]);
            //DISCRIMINANTE del tope de bytes: la de un byte más no cabe.
            $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeBytes && json_encode($pendiente()) === $antes, 't3b una clave ASCII que deja la unión escrita en el tope + 2: 400 y NADA escrito', substr($detalle($r), 0, 200));

            //D5: la estimación de translateGroup, por reflexión (no llama a nadie).
            $check($estimar->invoke($controlador, ['ab', 'ñu']) === ['ab' => 'abab', 'ñu' => 'ñuñu'], 't5a la estimación da a cada clave un valor del doble de su tamaño');
            $claveRas = str_pad('zz-jrv-e', $largoEstimado, 'e');
            $claveSobra = str_pad('zz-jrv-e', $largoEstimado + 1, 'e');
            $check($limite->invoke($controlador, $otro, $destino, $estimar->invoke($controlador, [$claveRas]), $pendiente()) === null
                && $limite->invoke($controlador, $otro, $destino, $estimar->invoke($controlador, [$claveSobra]), $pendiente()) === $mensajeBytes
                && $limite->invoke($controlador, $otro, $destino, [$claveSobra => $claveSobra], $pendiente()) === null, 't5b con la estimación a ras del tope cabe; con un byte más de clave, no, aunque la clave sola sí cabría');
            //Con proveedor no se llama por HTTP: el canario de la fuente ata t5b a translateGroup, antes de la IA.
            $fuenteControlador = (string) file_get_contents(basepath('app/classes/API/Controllers/APIController.php'));
            $tramoTraducir = strstr((string) strstr($fuenteControlador, "} elseif (\$actionType == 'translateGroup') {"), "} elseif (\$actionType == 'registerGroup') {", true);
            $llamadaEstimada = strpos((string) $tramoTraducir, '$limitError = $this->dynamicTranslationsLimitError($to, $group, $this->dynamicTranslationsEstimate($pending), $pendingData);');
            $llamadaIA = strpos((string) $tramoTraducir, 'AIGateway::translator()');
            $check($llamadaEstimada !== false && $llamadaIA !== false && $llamadaEstimada < $llamadaIA, 't5d CANARIO: translateGroup comprueba el tope con la estimación antes de AIGateway::translator()');
            if (!$sinProveedor) {
                echoTerminal('   [OMITIDO] t5c translateGroup a ras del tope por HTTP: AIGateway::translator() no lanza (hay proveedor); t5b lo prueba por reflexión');
            } else {
                $antes = json_encode($pendiente());
                $r = $atender('translateGroup', ['to' => $otro, 'group' => $destino, 'keys' => json_encode([$claveSobra])]);
                //DISCRIMINANTE de D5: sin la estimación pasaría a pedir a la IA y respondería 200 sin proveedor.
                $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeBytes && json_encode($pendiente()) === $antes, 't5c translateGroup con la estimación pasada del tope: 400 antes de la IA y nada escrito', substr($detalle($r), 0, 200));
            }

            //D4: una clave con tildes cuenta lo que ocupa escrita (2 bytes por «á»), no escapada (6).
            $antes = json_encode($pendiente());
            $r = $atender('registerGroup', ['to' => $otro, 'group' => $destino, 'keys' => json_encode([$claveDe('zz-jrv-t', $largoAscii + 1, 200)])]);
            $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeBytes && json_encode($pendiente()) === $antes, 't3e una clave con tildes un byte más larga que el borde: 400 y NADA escrito', substr($detalle($r), 0, 200));
            $claveTildes = $claveDe('zz-jrv-t', $largoAscii, 200);
            $r = $atender('registerGroup', ['to' => $otro, 'group' => $destino, 'keys' => json_encode([$claveTildes])]);
            $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1 && $escrito($pendiente()) <= $maxBytes && $maxBytes - $escrito($pendiente()) < 3, 't3c una clave con 200 tildes que deja la unión ESCRITA justo en el tope (a lo sumo 2 bytes por debajo): 200 y guardada', substr($detalle($r), 0, 120) . ' total ' . $escrito($pendiente()));
            //DISCRIMINANTE de D4: medida escapada (json_encode sin indicadores), la misma clave pasaría del tope.
            $check($escrito($pendiente(), 0) > $maxBytes, 't3d y escapada esa unión pasaría del tope: la medida es la escrita', 'escapada ' . $escrito($pendiente(), 0));
        }
        $fijarPendiente($pendientePrevio);

        //D8: entradas por idioma, todas las claves de todos sus grupos (volcado ∪ pendiente ∪ lo nuevo).
        $maxIdioma = $constante('DYNAMIC_KEYS_MAX_PER_LANG');
        $mensajeIdioma = sprintf(__(APIController::LANG_GROUP, 'El idioma alcanzó el tope de %s textos entre todos sus grupos: no se guardó nada.'), $maxIdioma);
        $contar = function (array $pend) use ($unir, $otro): int {
            $total = 0;
            foreach ($unir($pend)[$otro] ?? [] as $ts) {
                $total += is_array($ts) ? count($ts) : 0;
            }
            return $total;
        };
        $datos = $pendientePrevio;
        $faltan = $maxIdioma - 1 - $contar($datos);
        for ($i = 0; $i < $faltan; $i++) {
            $datos[$otro][sprintf('zz-agente-jrw-l%02d', intdiv($i, 450))][sprintf('zz-jrw-l%04d', $i)] = sprintf('zz-jrw-l%04d', $i);
        }
        $fijarPendiente($datos);
        $gl = 'zz-agente-jrw-lnueva';
        if ($check($maxIdioma === 5000 && $contar($pendiente()) === $maxIdioma - 1, 't8a CANARIO: el tope es 5000 y el idioma queda con 4999 entradas entre volcado y pendiente', (string) $contar($pendiente()))) {
            $antes = json_encode($pendiente());
            $r = $atender('registerGroup', ['to' => $otro, 'group' => $gl, 'keys' => json_encode(['zz-jrw-l-a', 'zz-jrw-l-b'])]);
            $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeIdioma && json_encode($pendiente()) === $antes, 't8b 4999 + 2 (5001): 400 y NADA escrito, ni la primera', $detalle($r));
            $r = $atender('registerGroup', ['to' => $otro, 'group' => $gl, 'keys' => json_encode(['zz-jrw-l-a'])]);
            $check($r['status'] === '200' && ($r['body']['saved'] ?? null) === 1 && $contar($pendiente()) === $maxIdioma, 't8c 4999 + 1 (justo 5000): 200 y guardada', $detalle($r));
            $antes = json_encode($pendiente());
            $r = $atender('registerGroup', ['to' => $otro, 'group' => $gl, 'keys' => json_encode(['zz-jrw-l-b'])]);
            //DISCRIMINANTE del tope por idioma: ningún grupo pasa de 450 ni el idioma de 100 grupos.
            $check($r['status'] === '400' && ($r['body']['message'] ?? null) === $mensajeIdioma && json_encode($pendiente()) === $antes, 't8d ya en 5000, una más (5001): 400 y NADA escrito', $detalle($r));
        }
        $fijarPendiente($pendientePrevio);
        echoTerminal(' ');

        //──── 9. Quién llega ─────────────────────────────────────────────────────────────
        echoTerminal('[9/9] La ruta es de root y administradores; la lista de IA solo recorta translate y translateGroup; las URL del navegador');
        foreach (['api-admin-translations-actions', 'api-admin-translations-actions-full'] as $ruta) {
            $malos = [];
            foreach (UserTypes::codes() as $tipo) {
                $esperado = in_array($tipo, [UsersModel::TYPE_USER_ROOT, UsersModel::TYPE_USER_ADMIN_GRAL], true);
                if (Roles::hasPermissions($ruta, $tipo, true) !== $esperado) {
                    $malos[] = $tipo;
                }
            }
            //DISCRIMINANTE: con la lista de los seis tipos, general y los demás pasarían.
            $check($malos === [], "r7 {$ruta}: root y administrador general sí; los otros tipos no", json_encode($malos) ?: '');
        }

        //r8: fuera de la lista de IA, registra pero no traduce
        set_config(AIGateway::CONFIG_NAME, $centro(true, [UsersModel::TYPE_USER_GENERAL]));
        $comoUsuario($admin);
        $k9 = 'zz-jrv Hola nueve';
        $r = $registrar($otro, [$k9]);
        $check(!APIController::currentUserCanTranslate() && $r['status'] === '200' && $enPendiente($otro, $k9) === $k9, 'r8a administrador general fuera de la lista de IA: registerGroup, 200', $detalle($r));
        $t = $atender('translateGroup', ['to' => $otro, 'group' => $grupo, 'keys' => json_encode([$k1])]);
        $check($t['status'] === '403', 'r8b DISCRIMINANTE: y translateGroup, 403 (la lista sigue frenando lo que gasta créditos)', $detalle($t));
        $t = $atender('translate', ['text' => 'Hola', 'to' => $otro]);
        $check($t['status'] === '403', 'r8c y translate, 403', $detalle($t));

        //r9: las URL que recibe el navegador
        $check(str_contains($fuenteRutas, "\$canTranslate = APIController::translationAIAvailable() && APIController::currentUserCanTranslate() && APIController::allowedRoute('translations-actions-full', \$translate);")
            && str_contains($fuenteRutas, "\$registerURL = APIController::allowedRoute('translations-actions-full', \$register) ? (string) APIController::routeName('translations-actions-full', \$register) : '';")
            && str_contains($fuenteRutas, "'register' => \$registerURL,")
            && str_contains($fuenteRutas, "'translate' => \$canTranslate ? (string) APIController::routeName('translations-actions-full', \$translate) : '',")
            && str_contains($fuenteRutas, "'aiEnabled' => \$registerURL !== '' && APIController::translationAIAvailable(),"), 'r9a CANARIO: APIRoutes calcula dynamicTranslationsEndpoints así: lo de abajo prueba su expresión');
        $comoUsuario(null);
        $e = $endpoints();
        //DISCRIMINANTE de D6: con la IA encendida, sin la condición aiEnabled saldría true.
        $check(APIController::translationAIAvailable() && $e === ['register' => '', 'translate' => '', 'aiEnabled' => false], 'r9b un visitante con la IA encendida: las dos URL vacías y aiEnabled false (no aprende si la IA está encendida)', json_encode($e) ?: '');
        $comoUsuario($general);
        $e = $endpoints();
        $check($e === ['register' => '', 'translate' => '', 'aiEnabled' => false], 'r9c un tipo sin la ruta (general): las dos vacías y aiEnabled false', json_encode($e) ?: '');
        set_config(AIGateway::CONFIG_NAME, $centro(true));
        $comoUsuario($root);
        $e = $endpoints();
        $check($e['register'] !== '' && $e['translate'] !== '' && str_contains($e['register'], 'registerGroup') && str_contains($e['translate'], 'translateGroup') && $e['aiEnabled'] === true, 'r9d root con la IA encendida: las dos URL, cada una a su acción, y aiEnabled true', json_encode($e) ?: '');
        set_config(AIGateway::CONFIG_NAME, $centro(false));
        $e = $endpoints();
        $check($e['register'] !== '' && $e['translate'] === '' && $e['aiEnabled'] === false, 'r9e root con la IA apagada: solo la de registrar y aiEnabled false', json_encode($e) ?: '');
        $comoUsuario($admin);
        set_config(AIGateway::CONFIG_NAME, $centro(true, [UsersModel::TYPE_USER_GENERAL]));
        $e = $endpoints();
        $check($e['register'] !== '' && $e['translate'] === '' && $e['aiEnabled'] === true, 'r9f IA encendida y administrador fuera de la lista: translate vacía y aiEnabled true (el navegador no pide nada)', json_encode($e) ?: '');
        echoTerminal(' ');

        //──── Poda de las copias fechadas (D7) ────────────────────────────────────────────
        echoTerminal('[poda] El volcado conserva las 20 copias fechadas más recientes de la carpeta de traducciones dinámicas');
        $carpeta = rtrim(basepath("app/lang/{$config['folderName']}"), '/');
        $respaldo = sys_get_temp_dir() . '/zz-jrw-traducciones-' . bin2hex(random_bytes(4));
        //Ruta relativa → sha1 de cada archivo, subcarpetas incluidas.
        $huella = function (string $raiz): array {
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
                $directorio = dirname("{$hacia}/{$ruta}");
                $bien = (is_dir($directorio) || mkdir($directorio, 0775, true)) && copy("{$desde}/{$ruta}", "{$hacia}/{$ruta}") && $bien;
            }
            return $bien;
        };
        $huellaAntes = $huella($carpeta);
        $respaldado = mkdir($respaldo, 0700) && $copiarArchivos($carpeta, $respaldo, array_keys($huellaAntes));
        if ($check($respaldado && $huella($respaldo) === $huellaAntes && isset($huellaAntes['current-translations.json']), 'p0 CANARIO: la carpeta, respaldada entera y con la misma huella', $respaldo)) {
            try {
                $patron = '/^' . preg_quote((string) $config['filePrefix'], '/') . '\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.json$/';
                $fechadas = function () use ($carpeta, $patron): array {
                    $nombres = array_values(array_filter(scandir($carpeta) ?: [], fn (string $n): bool => preg_match($patron, $n) === 1));
                    sort($nombres, \SORT_STRING);
                    return $nombres;
                };
                //Copias de prueba más antiguas que cualquier real, hasta 21: el volcado pone la 22.
                $creadas = true;
                for ($i = 0, $n = 21 - count($fechadas()); $i < $n; $i++) {
                    $creadas = file_put_contents($carpeta . '/' . $config['filePrefix'] . sprintf('2000-01-01 00:00:%02d', $i) . '.json', '{}') === 2 && $creadas;
                }
                $antes = $fechadas();
                $check($creadas && count($antes) >= 21, 'p1 CANARIO: 21 copias fechadas antes del volcado', (string) count($antes));
                GenericContentPseudoMapper::setContentData((string) $config['dataConfigName'], [$otro => ['zz-agente-jrw-poda' => ['zz-jrw-poda' => 'zz-jrw-poda']]]);
                GenericContentPseudoMapper::setContentData((string) $config['lastDateConfigName'], new \DateTime());
                $sincronizar = get_config('add_dynamic_translations');
                if ($check(is_callable($sincronizar), 'p2 CANARIO: la lógica del volcado está en add_dynamic_translations')) {
                    ($sincronizar)();
                }
                $despues = $fechadas();
                $nuevas = array_values(array_diff($despues, $antes));
                $todas = array_merge($antes, $nuevas);
                sort($todas, \SORT_STRING);
                //DISCRIMINANTE de la poda: sin ella quedan las 22.
                $check(count($nuevas) === 1 && count($despues) === 20 && $despues === array_slice($todas, -20), 'p3 con 22 copias fechadas quedan 20, las más recientes (la del volcado incluida)', count($despues) . ' quedan; nueva ' . json_encode($nuevas));
                $check(is_file("{$carpeta}/current-translations.json") && is_dir("{$carpeta}/en") && is_dir("{$carpeta}/es") && is_file("{$carpeta}/.gitignore"), 'p4 current-translations.json, .gitignore y las subcarpetas no se tocan');
            } finally {
                $repuesto = true;
                $respaldadas = $huella($respaldo);
                foreach (array_diff_key($huella($carpeta), $respaldadas) as $sobrante => $sha) {
                    $repuesto = unlink("{$carpeta}/{$sobrante}") && $repuesto;
                }
                $distintas = array_keys(array_diff_assoc($respaldadas, $huella($carpeta)));
                $repuesto = $copiarArchivos($respaldo, $carpeta, $distintas) && $repuesto;
                clearstatcache();
                $check($repuesto && $huella($carpeta) === $huellaAntes, 'p5 la carpeta queda como estaba: mismos archivos y misma huella, sin copias de prueba');
            }
        }
        if (is_dir($respaldo)) {
            $limpio = true;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($respaldo, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entrada) {
                $limpio = ($entrada->isDir() ? rmdir($entrada->getPathname()) : unlink($entrada->getPathname())) && $limpio;
            }
            $check(rmdir($respaldo) && $limpio, 'p6 el respaldo temporal no queda');
        }
    } catch (\Throwable $e) {
        $check(false, 'e* el recorrido corre entero', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
    } finally {
        set_config(AIGateway::CONFIG_NAME, $centroPrevio);
        set_config('pcsphp_system_translations', $estaticasPrevias);
        set_config('current_user', $previoUsuario);
        set_config('pcsphp_current_user_stored', $previoGuardado);
        try {
            foreach ($nombresFilas as $nombre) {
                $database->prepare("DELETE FROM `{$tablaOpciones}` WHERE BINARY name = ?")->execute([$nombre]);
                $fila = $filasPrevias[$nombre];
                if ($fila !== null) {
                    $columnas = implode('`, `', array_keys($fila));
                    $marcas = implode(', ', array_fill(0, count($fila), '?'));
                    $database->prepare("INSERT INTO `{$tablaOpciones}` (`{$columnas}`) VALUES ({$marcas})")->execute(array_values($fila));
                }
            }
        } catch (\Throwable $e) {
            $check(false, 'z2 la opción se repone', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $check($filasOpcion() === $filasPrevias && json_encode($pendiente()) === json_encode($pendientePrevio), 'z2 las dos filas de la opción quedan como estaban: con su valor, o sin ninguna');
        try {
            foreach ($usuarios as $id) {
                $aprobaciones = SystemApprovalsMapper::model();
                $aprobaciones->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $aprobaciones->delete(new WhereSegment([
                    new WhereItem('referenceTable', WhereItem::EQUAL_OPERATOR, $tablaUsuarios),
                    new WhereItem('referenceValue', WhereItem::EQUAL_OPERATOR, (string) $id, WhereItem::AND_OPERATOR),
                ]))->execute();
                $perfiles = UserProfileMapper::model();
                $perfiles->resetAll();
                //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
                $perfiles->delete(['belongsTo' => $id])->execute();
            }
            $modeloUsuarios = UsersModel::model();
            $modeloUsuarios->resetAll();
            //RETORNO-IGNORADO: lo comprueba z1 contando lo que queda.
            $modeloUsuarios->delete(new WhereSegment([WhereItem::like('username', "{$prefijo}%")]))->execute();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        $quedan = (int) $database->query("SELECT COUNT(*) FROM `{$tablaUsuarios}` WHERE username LIKE " . $database->quote("{$prefijo}%"))->fetchColumn();
        $check($quedan === 0, 'z1 no queda ningún usuario de la prueba', "quedan {$quedan}");
    }
    echoTerminal(' ');

    //──── Balance ───────────────────────────────────────────────────────────────────────
    echoTerminal(str_repeat('=', 80));
    echoTerminal(" BALANCE FINAL: {$passed}/" . ($passed + $failed) . " PASADAS ");
    echoTerminal(str_repeat('=', 80));
    echoTerminal('');
    echoTerminal('[TEST:DynamicTranslations] Suite finalizada.', true, "\r\n", $failed === 0 ? '32' : '31');
    echoTerminal('');

    return [
        'success' => $failed === 0,
        'message' => $failed === 0
            ? "Las traducciones dinámicas solo aceptan lo que conserva la forma ({$passed} comprobaciones)."
            : "{$failed} comprobaciones fallaron.",
    ];

})->setDescription($cliTaskDescription)->setEffects([CliActions::EFFECT_DATABASE])->register();
