<?php

//La ventana del asistente (ADR 0075, ronda 3b): lanzador, contenedor, JS, posición y tipo de fallo. Sin red; el centro en
//memoria. Anota consumo «zz-ventana» y lo borra.
//@areas nucleo
//@areas src/app/classes/PiecesPHP/Mcp/
//@requires-module PiecesPHP\Mcp\McpRoutes

use PiecesPHP\AI\AIGateway;
use PiecesPHP\AI\Mappers\AIUsageMapper;
use PiecesPHP\AI\Providers\AIProviderRegistry;
use PiecesPHP\BuiltIn\Helpers\Mappers\GenericContentPseudoMapper;
use PiecesPHP\Core\BaseController;
use PiecesPHP\Core\BaseModel;
use PiecesPHP\Core\Mcp\McpProtocol;
use PiecesPHP\Core\Roles;
use PiecesPHP\Core\Validation\Parameters\Exceptions\InvalidParameterValueException;
use PiecesPHP\Mcp\Assistant;
use PiecesPHP\Mcp\Controllers\McpController;
use PiecesPHP\Mcp\McpRoutes;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\ORM\UsersModel;
use PiecesPHP\UserSystem\UserDataPackage;

CliActions::make('unit-tests:core/assistant-window', function ($args) {

    echoTerminal("\e[33m[TEST:AssistantWindow] La ventana del asistente: lanzador, contenedor, posición y tipo de fallo\e[39m");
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

    $database = (new BaseModel())->getDatabase();
    $modelo = UsersModel::model();
    $modelo->resetAll();
    $modelo->select(['id'])->where(['type' => UsersModel::TYPE_USER_ROOT, 'status' => UsersModel::STATUS_USER_ACTIVE])->execute(false, 1, 1);
    $idRoot = (int) (((array) (((array) $modelo->result())[0] ?? []))['id'] ?? 0);
    if (!$check($database !== null && $idRoot > 0 && McpRoutes::ENABLE, 'c0 CANARIO: conexión, un root y el módulo MCP encendido')) {
        return ['success' => false, 'message' => "{$passed}/" . ($passed + $failed)];
    }

    $opciones = [AIGateway::CONFIG_NAME, AIProviderRegistry::KEYS_CONFIG_NAME, 'current_user', 'pcsphp_current_user_stored', 'global_assets', 'menus', 'alternatives_url', 'translationAI'];
    $previos = array_combine($opciones, array_map(fn(string $opcion) => get_config($opcion), $opciones));
    $rolActual = new \ReflectionProperty(Roles::class, 'currentRole');
    $rolAntes = $rolActual->getValue();
    $acumulado = GenericContentPseudoMapper::getContentData(GenericContentPseudoMapper::CONTENT_TOKENS_USED);
    $borrarConsumo = function () use ($database): void {
        //RETORNO-IGNORADO: limpieza de la prueba; lo comprueba z1 contando lo que queda.
        $database->prepare('DELETE FROM `' . AIUsageMapper::TABLE . '` WHERE provider = ?')->execute(['zz-ventana']);
    };
    $filasAsistente = fn(): int => (int) $database->query('SELECT COUNT(*) FROM `' . AIUsageMapper::TABLE . "` WHERE capability IN ('" . Assistant::CAPABILITY . "', '" . AIGateway::PROVIDER_USAGE_ROW . "')")->fetchColumn();
    $filasAntes = $filasAsistente();
    $centro = fn(array $asistente = [], bool $encendida = true): array => [
        'enabled' => $encendida,
        AIProviderRegistry::CONVERTED_FLAG => true,
        'providers' => [['id' => 'zz-prov-ventana', 'type' => 'deepseek', 'alias' => 'Zz ventana']],
        'capabilities' => [Assistant::CAPABILITY => array_merge(['enabled' => true, 'userTypes' => [], 'quota' => 0, 'period' => 'accumulated', 'provider' => 'zz-prov-ventana', 'model' => 'zz-modelo-ventana'], $asistente)],
    ];
    //La barra y lo flotante, como los pinta header.php, con root conectado; y si la página cargaría el JS.
    $pintar = function () use ($previos): array {
        set_config('global_assets', $previos['global_assets']);
        $controlador = new BaseController();
        $barra = (string) $controlador->render('panel/layout/topbar-bar', [], false);
        $flotante = (string) $controlador->render('panel/layout/topbar', [], false);
        $js = get_config('global_assets');
        $conJS = is_array($js) && count(array_filter((array) ($js['js'] ?? []), fn($asset) => is_string($asset) && str_ends_with($asset, 'js/panel-assistant.js'))) > 0;
        return ['barra' => $barra, 'flotante' => $flotante, 'js' => $conJS];
    };
    $contenedores = function (string $html): array {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>');
        $hallados = [];
        foreach ((new \DOMXPath($dom))->query('//*[@id="panel-assistant"]') ?: [] as $nodo) {
            if ($nodo instanceof \DOMElement) {
                $hallados[] = $nodo;
            }
        }
        return $hallados;
    };
    $lanzadores = fn(string $html): int => (int) preg_match_all('/data-chat="#panel-assistant"/', $html);

    try {
        $borrarConsumo();
        set_config('current_user', (object) ['id' => $idRoot]);
        set_config('pcsphp_current_user_stored', null);
        Roles::setCurrentRole(UsersModel::TYPE_USER_ROOT);
        $silencio = Roles::getSilentMode();
        Roles::setSilentMode(true);
        include basepath('app/config/menu.php');
        Roles::setSilentMode($silencio);
        //Lo que el arranque de una petición pone y la terminal no: las direcciones de cada idioma (el selector de topbar.php).
        set_config('alternatives_url', array_fill_keys(\PiecesPHP\Core\Config::get_allowed_langs(), baseurl()));
        set_config(AIProviderRegistry::KEYS_CONFIG_NAME, AIProviderRegistry::sealKeys(['zz-prov-ventana' => 'zz-clave-ventana']));
        $root = new UserDataPackage($idRoot);

        //─── 1 · Lanzador, contenedor y JS según availability('assistant') ─────────────────────────
        echoTerminal('[1] Lanzador, contenedor y JS según la disponibilidad');
        set_config(AIGateway::CONFIG_NAME, $centro([], false));
        $oculta = $pintar();
        $check(AIGateway::availability(Assistant::CAPABILITY, $root)['state'] === AIGateway::AVAILABILITY_HIDDEN && Assistant::panelWindow($root) === null, '1a con la IA apagada, availability da hidden y panelWindow() null');
        $check($lanzadores($oculta['barra']) === 0 && $contenedores($oculta['flotante']) === [] && !$oculta['js'], '1b hidden: ni lanzador, ni contenedor, ni JS', (string) json_encode(['lanzadores' => $lanzadores($oculta['barra']), 'contenedores' => count($contenedores($oculta['flotante'])), 'js' => $oculta['js']]));

        set_config(AIGateway::CONFIG_NAME, $centro());
        $disponible = $pintar();
        $nodos = $contenedores($disponible['flotante']);
        $nodo = $nodos[0] ?? null;
        $check(AIGateway::availability(Assistant::CAPABILITY, $root)['state'] === AIGateway::AVAILABILITY_AVAILABLE, '1c encendida, con registro y modelo: available');
        $check(preg_match('/<button class="[^"]*\bmobile hidden\b[^"]*" type="button" data-chat="#panel-assistant"/', $disponible['barra']) === 1 && preg_match('/<a class="mobile only item" href="#" data-chat="#panel-assistant">/', $disponible['barra']) === 1, '1d available: el lanzador de la barra (mobile hidden) y el item del menú de usuario (mobile only)');
        $check(count($nodos) === 1 && $disponible['js'], '1e available: un contenedor y el JS', (string) json_encode(['contenedores' => count($nodos), 'js' => $disponible['js']]));
        $textos = $nodo !== null ? json_decode($nodo->getAttribute('data-text'), true) : null;
        $sugerencias = $nodo !== null ? json_decode($nodo->getAttribute('data-suggestions'), true) : null;
        $check($nodo !== null && $nodo->hasAttribute('hidden') && $nodo->getAttribute('class') === 'ui chat' && $nodo->getAttribute('data-url') === McpController::routeName('assistant-ask') && $nodo->getAttribute('data-position') === Assistant::POSITION_RIGHT && !$nodo->hasAttribute('data-limit-message'), '1f el contenedor: oculto, la dirección de mcp-assistant-ask por routeName(), la posición por omisión y sin aviso de límite', $nodo !== null ? $nodo->getAttribute('data-url') . ' · ' . $nodo->getAttribute('data-position') : 'sin nodo');
        $check(is_array($textos) && is_string($textos['title'] ?? null) && is_array($textos['notices'] ?? null) && is_string($textos['networkError'] ?? null) && is_array($sugerencias) && count($sugerencias) === 3, '1g los textos y las tres sugerencias llegan como JSON en data-*');

        //El límite: una cuota de 1 y 5 tokens anotados.
        set_config(AIGateway::CONFIG_NAME, $centro(['quota' => 1]));
        AIGateway::recordUsage(Assistant::CAPABILITY, 'zz-ventana', 5);
        $limite = AIGateway::availability(Assistant::CAPABILITY, $root);
        $enLimite = $pintar();
        $nodo = $contenedores($enLimite['flotante'])[0] ?? null;
        $check($limite['state'] === AIGateway::AVAILABILITY_LIMIT && is_string($limite['message']), '1h con la cuota alcanzada: limit, con su aviso');
        $check($lanzadores($enLimite['barra']) === 2 && $nodo !== null && $enLimite['js'] && $nodo->getAttribute('data-limit-message') === $limite['message'], '1i limit: lanzador, contenedor y JS, con el aviso en data-limit-message', $nodo !== null ? $nodo->getAttribute('data-limit-message') : 'sin nodo');
        $borrarConsumo();
        echoTerminal(' ');

        //─── 2 · La posición ───────────────────────────────────────────────────────────────────────
        echoTerminal('[2] La posición de la ventana');
        $leidas = [];
        foreach (Assistant::POSITIONS as $posicion) {
            set_config(AIGateway::CONFIG_NAME, $centro(['position' => $posicion]));
            $leidas[$posicion] = Assistant::position();
        }
        $check($leidas === array_combine(Assistant::POSITIONS, Assistant::POSITIONS), '2a las cuatro posiciones del componente se leen tal cual', (string) json_encode($leidas));
        $raras = [];
        foreach (['arriba', 'RIGHT', '', 7, null] as $rara) {
            set_config(AIGateway::CONFIG_NAME, $centro(['position' => $rara]));
            $raras[] = Assistant::position();
        }
        set_config(AIGateway::CONFIG_NAME, $centro());
        $raras[] = Assistant::position();
        set_config(AIGateway::CONFIG_NAME, false);
        $raras[] = Assistant::position();
        $check(array_unique($raras) === [Assistant::POSITION_RIGHT], '2b una posición que no es de las cuatro, ninguna o sin centro: right', (string) json_encode($raras));
        set_config(AIGateway::CONFIG_NAME, $centro(['position' => 'floating left']));
        $nodo = $contenedores($pintar()['flotante'])[0] ?? null;
        $check($nodo !== null && $nodo->getAttribute('data-position') === 'floating left', '2c el contenedor lleva la posición guardada', $nodo !== null ? $nodo->getAttribute('data-position') : 'sin nodo');

        //El guardado de Configuración › IA.
        $guardado = $centro(['position' => 'left']);
        $entrada = fn(array $asistente): array => ['enabled' => '1', 'capabilities' => [Assistant::CAPABILITY => array_merge(['enabled' => '1', 'userTypes' => [''], 'quota' => '0', 'period' => 'accumulated', 'periodLength' => '1'], $asistente)]];
        $guardadas = [];
        foreach (Assistant::POSITIONS as $posicion) {
            $guardadas[$posicion] = SettingsController::aiCenterFromInput($entrada(['position' => $posicion]), $guardado)['capabilities'][Assistant::CAPABILITY]['position'] ?? null;
        }
        $check($guardadas === array_combine(Assistant::POSITIONS, Assistant::POSITIONS), '2d el guardado acepta las cuatro', (string) json_encode($guardadas));
        $rechazos = 0;
        foreach (['arriba', 'floating', ['right'], 'right; DROP'] as $rara) {
            try {
                SettingsController::aiCenterFromInput($entrada(['position' => $rara]), $guardado);
            } catch (InvalidParameterValueException $e) {
                $rechazos++;
            }
        }
        $check($rechazos === 4, '2e el guardado rechaza cualquier otra', "{$rechazos}/4");
        $sinCampo = SettingsController::aiCenterFromInput($entrada([]), $guardado)['capabilities'][Assistant::CAPABILITY]['position'] ?? null;
        $check($sinCampo === 'left', '2f un formulario sin el campo conserva la guardada', (string) json_encode($sinCampo));
        $check(array_keys(SettingsController::aiAssistantPositionOptions()) === Assistant::POSITIONS, '2g el desplegable ofrece exactamente las cuatro, en orden');
        echoTerminal(' ');

        //─── 3 · El tipo de fallo de reply() ───────────────────────────────────────────────────────
        echoTerminal('[3] reply() dice el tipo de fallo');
        //El adaptador simulado no es un AIChatProvider: reply() anota su consumo con translationAI.
        set_config('translationAI', 'zz-ventana');
        Assistant::setAdapterFactoryForTesting(fn(): object => new class {
            /**
             * @param array<int,array<string,mixed>> $messages
             * @param array<int,array<string,mixed>> $tools
             * @param float $temperature
             * @param int $maxTokens
             * @return array{content:string,toolCalls:list<array{id:string,name:string,arguments:string}>,usage:int}
             */
            public function chatWithTools(array $messages, array $tools, float $temperature = 0.2, int $maxTokens = 800): array
            {
                return ['content' => 'zz-respuesta-ventana', 'toolCalls' => [], 'usage' => 0];
            }
        });
        set_config(AIGateway::CONFIG_NAME, $centro([], false));
        $apagada = Assistant::reply($root, '¿zz?');
        set_config(AIGateway::CONFIG_NAME, $centro(['quota' => 1]));
        AIGateway::recordUsage(Assistant::CAPABILITY, 'zz-ventana', 5);
        $cuota = Assistant::reply($root, '¿zz?');
        $borrarConsumo();
        set_config(AIGateway::CONFIG_NAME, $centro());
        $vacia = Assistant::reply($root, '   ');
        $larga = Assistant::reply($root, str_repeat('z', Assistant::MAX_QUESTION_CHARS + 1));
        $buena = Assistant::reply($root, '¿zz?');
        $borrarConsumo();
        $check($apagada['ok'] === false && $apagada['kind'] === Assistant::KIND_UNAVAILABLE, '3a apagada: unavailable', (string) json_encode($apagada));
        $check($cuota['ok'] === false && $cuota['kind'] === Assistant::KIND_UNAVAILABLE, '3b con la cuota alcanzada: unavailable', (string) json_encode($cuota));
        $check($vacia['ok'] === false && $vacia['kind'] === Assistant::KIND_ERROR && $larga['ok'] === false && $larga['kind'] === Assistant::KIND_ERROR, '3c la pregunta vacía y la demasiado larga: error');
        $check($buena['ok'] === true && $buena['kind'] === null && $buena['answer'] === 'zz-respuesta-ventana', '3d una respuesta: kind null', (string) json_encode($buena));
        echoTerminal(' ');

        //─── 4 · La vuelta final vacía o cortada (D1) ───────────────────────────────────────────────
        echoTerminal('[4] Una vuelta final vacía o cortada no se da por buena');
        $final = ['content' => '', 'finishReason' => 'stop'];
        Assistant::setAdapterFactoryForTesting(function () use (&$final): object {
            return new class ($final) {
                /**
                 * @param array{content:string,finishReason:string} $final
                 */
                public function __construct(private array &$final)
                {
                }

                /**
                 * @param array<int,array<string,mixed>> $messages
                 * @param array<int,array<string,mixed>> $tools
                 * @param float $temperature
                 * @param int $maxTokens
                 * @param array<string,mixed> $extra
                 * @return array{content:string,toolCalls:list<array{id:string,name:string,arguments:string}>,usage:int,finishReason:string,reasoningTokens:int}
                 */
                public function chatWithTools(array $messages, array $tools, float $temperature = 0.2, int $maxTokens = 800, array $extra = []): array
                {
                    return ['content' => $this->final['content'], 'toolCalls' => [], 'usage' => 0, 'finishReason' => $this->final['finishReason'], 'reasoningTokens' => 790];
                }
            };
        });
        $cortada = McpProtocol::text('La respuesta se cortó antes de terminar. Prueba a preguntarlo de forma más concreta.');
        $sinTerminar = McpProtocol::text('No he podido terminar de buscarlo; prueba a preguntarlo de otra forma.');
        $casos = [];
        foreach ([['', 'length'], ['zz a medias', 'length'], ['', 'stop'], ["  \n ", 'stop']] as [$contenido, $motivo]) {
            $final = ['content' => $contenido, 'finishReason' => $motivo];
            $r = Assistant::reply($root, '¿zz?');
            $casos[] = [$r['ok'], $r['kind'], $r['error']];
        }
        $borrarConsumo();
        $check($casos[0] === [false, Assistant::KIND_ERROR, $cortada] && $casos[1] === [false, Assistant::KIND_ERROR, $cortada], '4a con finish_reason «length», vacía o a medias: ok false, kind error, «La respuesta se cortó…»', (string) json_encode(array_slice($casos, 0, 2)));
        $check($casos[2] === [false, Assistant::KIND_ERROR, $sinTerminar] && $casos[3] === [false, Assistant::KIND_ERROR, $sinTerminar], '4b vacía o solo espacios por otra causa: ok false, kind error, «No he podido terminar…»', (string) json_encode(array_slice($casos, 2)));
        $check(Assistant::lastTurn() === ['finishReason' => 'stop', 'reasoningTokens' => 790, 'outputTokens' => 0], '4c lastTurn() dice cómo terminó la última vuelta, sin su contenido', (string) json_encode(Assistant::lastTurn()));
        echoTerminal(' ');

        //─── 5 · Texto plano (D2) ──────────────────────────────────────────────────────────────────
        echoTerminal('[5] La respuesta sale en texto plano');
        $markdown = "## Correo\nPara configurarlo ve a **Sistema › Correo**: [http://localhost/admin/mail/](http://localhost/admin/mail/)\n- Uno __dos__\n- [Gestión de usuarios](/admin/users/list/)";
        $plano = "Correo\nPara configurarlo ve a Sistema › Correo: http://localhost/admin/mail/\n- Uno dos\n- Gestión de usuarios";
        $check(Assistant::plainText($markdown) === $plano, '5a fuera el título, el énfasis y [texto](url) (queda el texto); las viñetas y los saltos se quedan', (string) json_encode(Assistant::plainText($markdown)));
        $check(Assistant::plainText('Sin nada que quitar: 3 * 4, a_b y [nota].') === 'Sin nada que quitar: 3 * 4, a_b y [nota].', '5b un texto sin Markdown sale igual');
        $final = ['content' => $markdown, 'finishReason' => 'stop'];
        $limpia = Assistant::reply($root, '¿zz?');
        $borrarConsumo();
        $check($limpia['ok'] === true && $limpia['answer'] === $plano && $limpia['signature'] === Assistant::sign($plano), '5c reply() devuelve el texto limpio, y la firma es la del texto limpio', (string) json_encode(['answer' => $limpia['answer']]));
        $check(str_contains(Assistant::instructions(), 'sin Markdown') || str_contains(Assistant::instructions(), 'without Markdown'), '5d las instrucciones piden texto plano, sin Markdown');
        echoTerminal(' ');

        //─── 6 · Olvidar la conversación (H329) ────────────────────────────────────────────────────
        echoTerminal('[6] Los minutos tras los que el navegador olvida la conversación');
        $olvidos = [];
        foreach ([null, 5, 90, 1440, 4, 1441, '90', 0] as $guardadoOlvido) {
            set_config(AIGateway::CONFIG_NAME, $centro($guardadoOlvido === null ? [] : ['forgetAfterMinutes' => $guardadoOlvido]));
            $olvidos[] = Assistant::forgetAfterMinutes();
        }
        $check($olvidos === [60, 5, 90, 1440, 60, 60, 60, 60], '6a guardado: 5 a 1440 tal cual; sin guardar, fuera de rango o en texto, 60', (string) json_encode($olvidos));
        $entradaOlvido = fn($valor): array => ['enabled' => '1', 'capabilities' => [Assistant::CAPABILITY => ['enabled' => '1', 'userTypes' => [''], 'quota' => '0', 'period' => 'accumulated', 'periodLength' => '1', 'forgetAfterMinutes' => $valor]]];
        $aceptados = [];
        foreach (['5', '1440', '', ' 30 '] as $valorOlvido) {
            $aceptados[] = SettingsController::aiCenterFromInput($entradaOlvido($valorOlvido), $centro())['capabilities'][Assistant::CAPABILITY]['forgetAfterMinutes'] ?? null;
        }
        $rechazosOlvido = 0;
        foreach (['4', '1441', 'texto', '12.5', '-10'] as $valorOlvido) {
            try {
                SettingsController::aiCenterFromInput($entradaOlvido($valorOlvido), $centro());
            } catch (InvalidParameterValueException $e) {
                $rechazosOlvido++;
            }
        }
        $check($aceptados === [5, 1440, 60, 30] && $rechazosOlvido === 5, '6b el guardado: 5 y 1440 entran, vacío vale 60; 4, 1441, texto, decimales o negativo, rechazo', (string) json_encode(['aceptados' => $aceptados, 'rechazos' => $rechazosOlvido]));
        set_config(AIGateway::CONFIG_NAME, $centro(['forgetAfterMinutes' => 90]));
        $nodo = $contenedores($pintar()['flotante'])[0] ?? null;
        $check($nodo !== null && $nodo->getAttribute('data-forget-after-minutes') === '90' && $nodo->getAttribute('data-user-id') === (string) $idRoot, '6c el contenedor lleva los minutos (data-forget-after-minutes) y el usuario de la clave (data-user-id)', $nodo !== null ? $nodo->getAttribute('data-forget-after-minutes') . ' / ' . $nodo->getAttribute('data-user-id') : 'sin nodo');
        echoTerminal(' ');

        //─── 7 · La tarjeta de confirmación (ADR 0097 §5) ──────────────────────────────────────────
        echoTerminal('[7] La tarjeta de confirmación: textos, bidi, lo destructivo y el envío con archivos');
        set_config(AIGateway::CONFIG_NAME, $centro());
        $nodo = $contenedores($pintar()['flotante'])[0] ?? null;
        $confirmar = $nodo !== null ? (json_decode($nodo->getAttribute('data-text'), true)['confirm'] ?? null) : null;
        $marcas = ['intro' => ['${title}'], 'yes' => [], 'no' => [], 'destructive' => [], 'confirmAgain' => [], 'fileRequired' => ['${label}'], 'fileTooBig' => ['${label}', '${limit}'], 'fileType' => ['${label}', '${accept}'], 'omitted' => ['${n}'], 'showAll' => [], 'markup' => [], 'unknown' => [], 'notDone' => []];
        $malos = [];
        foreach ($marcas as $clave => $huecos) {
            $texto = is_array($confirmar) ? ($confirmar[$clave] ?? null) : null;
            if (!is_string($texto) || $texto === '' || count(array_filter($huecos, fn(string $hueco) => !str_contains($texto, $hueco))) > 0) {
                $malos[] = $clave;
            }
        }
        $check($malos === [], '7a data-text lleva los trece textos de la tarjeta, cada uno con sus huecos', (string) json_encode($malos));
        $plantilla = (string) file_get_contents(basepath('app/view/panel/layout/topbar.php'));
        $ingles = include basepath('app/classes/PiecesPHP/Mcp/lang/en.php');
        $sinTraducir = [];
        if (preg_match("/'confirm' => \[(.*?)\n    \],/s", $plantilla, $bloque) === 1) {
            //RETORNO-IGNORADO: el número de coincidencias lo cuenta el caso con count($fuentes[1]).
            preg_match_all("/__\(\\\$assistantLang, '([^']+)'\)/", $bloque[1], $fuentes);
            foreach ($fuentes[1] as $fuente) {
                if (!is_array($ingles) || !is_string($ingles[$fuente] ?? null)) {
                    $sinTraducir[] = $fuente;
                }
            }
        }
        $check(isset($fuentes) && count($fuentes[1]) === count($marcas) && $sinTraducir === [], '7b los textos de la tarjeta tienen su traducción en Mcp/lang/en.php', (string) json_encode($sinTraducir, \JSON_UNESCAPED_UNICODE));

        $js = (string) file_get_contents(basepath('app/classes/PiecesPHP/Mcp/Statics/js/panel-assistant.js'));
        //Las dos clases de caracteres del JS, ejecutadas aquí con PCRE: lo que el cliente quita se mide, no se lee.
        $claseJS = function (string $nombre) use ($js): ?string {
            if (preg_match('/static ' . $nombre . ' = \/(\[[^\]]+\])\/g/', $js, $m) !== 1) {
                return null;
            }
            return '/' . preg_replace('/\\\\u([0-9A-Fa-f]{4})/', '\\x{$1}', $m[1]) . '/u';
        };
        $control = $claseJS('CONTROL_CHARS');
        $bidi = $claseJS('BIDI_CHARS');
        $peligrosos = ["\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}", "\u{200E}", "\u{200F}", "\u{061C}"];
        $muestra = 'zz' . implode('a', $peligrosos) . "b\u{0007}c\nd\u{009F}e";
        $limpia = ($control !== null && $bidi !== null) ? (string) preg_replace($bidi, '', (string) preg_replace($control, ' ', $muestra)) : null;
        $check($limpia === 'zz' . str_repeat('a', count($peligrosos) - 1) . 'b c d e', '7c las clases del JS quitan los doce de formato bidi y cambian los de control por espacio', (string) json_encode($limpia));
        $neutral = preg_match('/static neutral\(value, keepBreaks = false\) \{.*?return text\.replace\(PanelAssistant\.CONTROL_CHARS, \' \'\)\.replace\(PanelAssistant\.BIDI_CHARS, \'\'\)\.replace\(PanelAssistant\.FORMAT_CHARS, \'\'\)/s', $js) === 1 && str_contains($js, 'static FORMAT_CHARS = /\p{Cf}/gu');
        $usos = ['el título' => "join(PanelAssistant.neutral(pending.title || pending.tool))", 'el resumen' => "const label = row.label === '' ? '' : PanelAssistant.rowLabel(row.label)", 'la etiqueta' => 'const text = PanelAssistant.neutral(label)', 'el valor' => 'text: PanelAssistant.neutral(row.value, true)', 'el valor entero' => "full: PanelAssistant.neutral(omitted > 0 && typeof row.full === 'string' ? row.full : row.value, true)", 'los argumentos' => "const text = PanelAssistant.neutral(typeof value === 'string' ? value : JSON.stringify(value), true)", 'la etiqueta de los argumentos' => 'label: PanelAssistant.rowLabel(key)', 'las etiquetas de archivo' => 'label: PanelAssistant.neutral('];
        $sinNeutralizar = array_keys(array_filter($usos, fn(string $uso) => !str_contains($js, $uso)));
        $check($neutral && $sinNeutralizar === [], '7d neutral() aplica las tres clases (control, bidi y formato \\p{Cf}), y la tarjeta la usa en el título, el resumen (también el valor entero), los argumentos y las etiquetas', (string) json_encode(['neutral' => $neutral, 'sin' => $sinNeutralizar], \JSON_UNESCAPED_UNICODE));
        $check(str_contains($js, 'value.textContent = row.omitted > 0 ? row.text') && str_contains($js, 'value.textContent = row.full') && str_contains($js, 'label.textContent = row.label') && !str_contains($js, 'innerHTML') && !str_contains($js, 'insertAdjacentHTML'), '7e la tarjeta pinta con textContent: ni innerHTML ni insertAdjacentHTML en el JS');

        $multipart = '';
        if (($desde = strpos($js, 'new FormData()')) !== false && ($hasta = strpos($js, '} else {', $desde)) !== false) {
            $multipart = substr($js, $desde, $hasta - $desde);
        }
        $campos = ["form.append('token', pending.token)", "form.append('decision', decision)", "form.append('tool', pending.tool)", "form.append('arguments', JSON.stringify(args))", 'form.append(name, file, file.name)'];
        $faltan = array_values(array_filter($campos, fn(string $campo) => !str_contains($multipart, $campo)));
        $check($multipart !== '' && $faltan === [] && !str_contains($multipart, 'Content-Type') && str_contains($multipart, 'body: form'), '7f con archivos sale multipart: FormData con token, decision, tool, arguments en JSON y cada archivo con su nombre, sin Content-Type a mano', (string) json_encode($faltan));
        $check(str_contains($js, "decision === 'yes' && inputs.length > 0 ? files : null"), '7g «No» y lo que no pide archivos van como JSON');
        $check(str_contains($js, "pending.effect === 'destructive'") && str_contains($js, "'ui red segment'") && str_contains($js, 'this.confirmTexts.destructive') && preg_match('/if \(destructive && armed === null\) \{[^}]*confirmAgain[^}]*setTimeout\(disarm, PanelAssistant\.CONFIRM_GRACE_MS\)[^}]*return/s', $js) === 1, '7h lo destructivo: tarjeta roja con su aviso, y el primer «Sí» solo arma el botón durante CONFIRM_GRACE_MS');
        $check(preg_match('/if \(text !== \'\'\) \{\s*disarm\(\)\s*return/', $js) === 1 && str_contains($js, 'fileRequired') && str_contains($js, 'file.size > field.maxBytes'), '7i un archivo obligatorio que falta o que pasa del tope no deja enviar');
        $check(str_contains($js, "notices: { unknown: 'warning' }") && str_contains($js, "data.kind === 'unknown' ? data.kind : 'error'"), '7j kind unknown: aviso de advertencia con el texto del servidor');
        echoTerminal(' ');

        //─── 8 · La tarjeta, ejecutada con node ─────────────────────────────────────────────────────
        //Lo que discrimina se ejecuta, no se lee: el JS de verdad, cargado en un contexto de node sin navegador.
        echoTerminal('[8] La tarjeta, ejecutada con node: la segunda pulsación, la tecla mantenida, las filas y el «Sí» sin respuesta');
        $arnes = <<<'JS'
        const fs = require('fs'), vm = require('vm')
        const ctx = { window: { addEventListener() {} }, console, setTimeout, Promise }
        const mk = (tag) => ({ tag, children: [], attrs: {}, style: {}, listeners: {}, hidden: false, disabled: false, files: null, textContent: '', className: '',
          classList: { add() {} },
          appendChild(c) { this.children.push(c); c.parent = this; return c },
          setAttribute(k, v) { this.attrs[k] = String(v) },
          removeAttribute(k) { delete this.attrs[k] },
          addEventListener(t, f) { (this.listeners[t] = this.listeners[t] || []).push(f) },
          remove() { this.parent.children = this.parent.children.filter((c) => c !== this) },
          fire(t) { (this.listeners[t] || []).forEach((f) => f({ detail: 1 })) } })
        ctx.document = { createElement: mk }
        vm.createContext(ctx)
        vm.runInContext(fs.readFileSync(process.argv[1], 'utf8') + '\n;globalThis.PA = PanelAssistant', ctx)
        const PA = ctx.PA
        const press = [[{ detail: 1 }, 0, 900], [{ detail: 2 }, 0, 900], [{ detail: 1 }, 0, 500], [{ detail: 0 }, 0, 900], [{ detail: 3 }, 0, 5000], [{ detail: 1 }, 0, 799], [{ detail: 1 }, 0, 800]].map((a) => PA.secondPressCounts(...a))
        const held = [{ repeat: true, key: 'Enter' }, { repeat: false, key: 'Enter' }, { repeat: true, key: ' ' }, { repeat: true, key: 'a' }].map((e) => PA.isHeldKey(e))
        const rows = PA.rows({ summary: [{ label: 'T\u202E', value: 'abc', full: 'abc<b>def\u202E</b>', omitted: 12, markup: true }, { label: 'N', value: '3', omitted: 0, markup: false }] })
        const rowsArgs = PA.rows({ arguments: { k: '\u2066v' } })
        const rowsLabels = PA.rows({ summary: [{ label: 'El título.', value: 'a' }, { label: 'Precio: ', value: '1' }, { label: 'Sin punto', value: 'x' }, { label: '.', value: 'y' }] }).map((r) => r.label)
        const rowsInvisible = PA.rows({ summary: [{ label: 'E\u200B', value: 'a\u200Bb\u2060c\uFEFFd\u00ADe\u200Df', omitted: 0 }] })
        const sizes = JSON.parse(process.argv[2]).map((b) => PA.size(b))
        const rowsBreaks = PA.rows({ summary: [{ label: 'L', value: 'uno\n\ndos\r\ntres\u0007\u202Ecuatro', full: 'uno\n\ndos\r\ntres\u0007\u202Ecuatro\n\ncinco', omitted: 7 }] })
        const all = (e) => [e].concat(...e.children.map(all))
        const card = (pending, clicks) => {
          const turn = mk('div'), sentCard = []
          const inst = Object.create(PA.prototype)
          Object.assign(inst, { root: { querySelectorAll: () => [turn] }, confirmTexts: { intro: '${title}', yes: 'SI', no: 'NO', destructive: '!', confirmAgain: '?', fileRequired: 'FALTA ${label}', fileTooBig: '', fileType: '', omitted: ' (+${n})', showAll: 'VER', markup: 'M', unknown: 'NOSE', notDone: 'NOHECHO' }, sendDecision: (p, d) => sentCard.push(d) })
          inst.showPending(pending)
          const nodes = all(turn)
          clicks.forEach((t) => nodes.find((n) => n.tag === 'button' && n.textContent === t).fire('click'))
          const problem = nodes.find((n) => n.attrs['data-assistant-file-error'] !== undefined)
          const values = all(turn).filter((n) => n.attrs['data-assistant-row'] !== undefined).map((v) => ({ text: v.textContent, ws: v.style.whiteSpace || '' }))
          const items = all(turn).filter((n) => n.tag === 'li').map((li) => ({
            bold: all(li).filter((n) => n.style.fontWeight === 'bold').map((n) => n.attrs['data-assistant-label'] !== undefined ? 'label' : n.tag),
            parts: li.children.map((c) => ({ tag: c.tag, role: Object.keys(c.attrs).join(','), text: c.textContent, children: c.children.length,
              display: c.style.display || '', border: c.style.borderLeft || '', pad: c.style.paddingLeft || '', ws: c.style.whiteSpace || '', weight: c.style.fontWeight || '' })) }))
          return { sent: sentCard, hidden: problem.hidden, problem: problem.children[0].textContent, values, items }
        }
        const paras = { token: 't', tool: 'zz', title: 'T', summary: [{ label: 'El cuerpo.', value: 'uno\n\ndos', full: 'uno\n\ndos\n\ntres', omitted: 6 }], files: [] }
        const withFile = { token: 't', tool: 'zz', title: 'T', summary: [{ label: 'N', value: '1' }], files: [{ name: 'f', label: 'F', required: true }] }
        const fake = { token: 't', tool: 'zz', title: 'T', summary: [{ label: 'El cuerpo.', value: 'x\nEl título de la publicación: falso' }, { label: 'R', value: 'a', full: 'a<b>', omitted: 3, markup: true }], files: [] }
        const fakeArgs = { token: 't', tool: 'zz', title: 'T', arguments: { k: 'x\nEl título de la publicación: falso' }, files: [] }
        const bare = { token: 't', tool: 'zz', title: 'T', summary: [{ label: '', value: 'Título actual: zz', full: 'Título actual: zz', omitted: 0, markup: false }], files: [] }
        const cards = { bare: card(bare, []), paras: card(paras, []), parasAll: card(paras, ['VER']), yesOnly: card(withFile, ['SI']), yesThenNo: card(withFile, ['SI', 'NO']), fake: card(fake, []), fakeAll: card(fake, ['VER']), fakeArgs: card(fakeArgs, []) }
        const send = async (decision, fetchImpl) => {
          const calls = []
          const inst = Object.create(PA.prototype)
          Object.assign(inst, { confirmUrl: 'zz', networkError: 'RED', confirmTexts: { unknown: 'NOSE', notDone: 'NOHECHO' }, $chat: { chat: (...a) => calls.push(a) }, showAnswer: (d) => calls.push(['add notice', 'answer', String(d.error)]) })
          ctx.fetch = fetchImpl
          vm.runInContext('fetch = globalThis.fetch', ctx)
          inst.sendDecision({ token: 't', tool: 'zz', arguments: {} }, decision, null)
          await new Promise((r) => setTimeout(r, 30))
          return calls.filter((c) => c[0] === 'add notice').map((c) => c[1] + ':' + c[2])
        }
        const reply = (status, body) => () => Promise.resolve({ status, text: () => (body === null ? Promise.reject(new Error('cuerpo')) : Promise.resolve(body)) })
        const html = reply(200, '<html><body>WAF</body></html>')
        const down = () => Promise.reject(new Error('red'))
        const empty = (status) => reply(status, '')
        ;(async () => {
          const sent = { yesHtml: await send('yes', html), yesDown: await send('yes', down), noHtml: await send('no', html), noDown: await send('no', down) }
          const byStatus = { y413: await send('yes', empty(413)), y415: await send('yes', empty(415)), y403: await send('yes', empty(403)), y413Blank: await send('yes', reply(413, ' \n\t')),
            y403Html: await send('yes', reply(403, '<html>Forbidden</html>')), y400: await send('yes', empty(400)), y404: await send('yes', empty(404)), y500: await send('yes', empty(500)),
            y413Unread: await send('yes', reply(413, null)), yDown: await send('yes', down), n413: await send('no', empty(413)), y422Json: await send('yes', reply(422, '{"ok":false,"error":"ZZ"}')) }
          process.stdout.write(JSON.stringify({ press, held, rows, rowsArgs, rowsLabels, rowsBreaks, rowsInvisible, sizes, cards, sent, byStatus }))
        })()
        JS;
        $cableado = preg_match('/armedAt = performance\.now\(\)\s*armed = setTimeout/', $js) === 1 && str_contains($js, 'if (destructive && !PanelAssistant.secondPressCounts(event, armedAt, performance.now())) {') && preg_match('/yes\.addEventListener\(\'keydown\', \(event\) => \{\s*if \(PanelAssistant\.isHeldKey\(event\)\) \{\s*event\.preventDefault\(\)/', $js) === 1;
        $check($cableado, '8f el «Sí» usa las dos guardas: anota el armado, filtra el segundo clic con secondPressCounts() y frena la tecla mantenida con isHeldKey()');
        $check(str_contains($js, "problemText.className = 'ui error text'"), '8g el aviso de archivo va con el color de error del tema');
        $jsRuta = basepath('app/classes/PiecesPHP/Mcp/Statics/js/panel-assistant.js');
        $hayNode = trim((string) shell_exec('command -v node 2>/dev/null')) !== '';
        if (!$hayNode) {
            echoTerminal("   \e[33m[NO APLICA]\e[39m 8a-8e y 8h-8l: no hay node en el PATH; la pasada de bin/navegador lo cubre");
        } else {
            $tamanos = [1, 49, 500, 999, 1000, 1500, 512000, 999949, 1000000, 1048576, 1500000, 1949999, 2000000, 2097152, 52428800, 104857600];
            $crudo = (string) shell_exec('node -e ' . escapeshellarg($arnes) . ' ' . escapeshellarg($jsRuta) . ' ' . escapeshellarg((string) json_encode($tamanos)) . ' 2>&1');
            $medida = json_decode($crudo, true);
            $medida = is_array($medida) ? $medida : [];
            $check(($medida['press'] ?? null) === [true, false, false, true, false, false, true], '8a DISCRIMINANTE: la segunda pulsación confirma solo con detail ≤ 1 y a 800 ms o más del armado (doble clic, triple clic, a 500 y a 799 ms, no)', (string) json_encode($medida['press'] ?? mb_substr($crudo, 0, 300)));
            $check(($medida['held'] ?? null) === [true, false, true, false], '8b DISCRIMINANTE: Enter o espacio con autorrepetición no pulsan el «Sí»; una pulsación sin repetir y otra tecla, sí pasan', (string) json_encode($medida['held'] ?? null));
            $esperadas = [['label' => 'T:', 'text' => 'abc', 'full' => 'abc<b>def</b>', 'omitted' => 12, 'markup' => true], ['label' => 'N:', 'text' => '3', 'full' => '3', 'omitted' => 0, 'markup' => false]];
            $check(($medida['rows'] ?? null) === $esperadas, '8c una fila recortada trae omitted, full entero y neutralizado, y markup; una entera, igual a su valor', (string) json_encode($medida['rows'] ?? null, \JSON_UNESCAPED_UNICODE));
            $check(($medida['rowsArgs'] ?? null) === [['label' => 'k:', 'text' => 'v', 'full' => 'v', 'omitted' => 0, 'markup' => false]], '8d sin resumen, los argumentos neutralizados y sin recorte', (string) json_encode($medida['rowsArgs'] ?? null, \JSON_UNESCAPED_UNICODE));
            $check(($medida['rowsLabels'] ?? null) === ['El título:', 'Precio:', 'Sin punto:', '.:'], '8h DISCRIMINANTE: la etiqueta pierde su punto o sus dos puntos finales antes de los suyos (no «El título.:»)', (string) json_encode($medida['rowsLabels'] ?? null, \JSON_UNESCAPED_UNICODE));
            $parrafos = ['label' => 'L:', 'text' => "uno\n\ndos\ntres cuatro", 'full' => "uno\n\ndos\ntres cuatro\n\ncinco", 'omitted' => 7, 'markup' => false];
            $check(($medida['rowsBreaks'] ?? null) === [$parrafos], '8i DISCRIMINANTE: el valor y el entero conservan los saltos de línea (\\r\\n como \\n); el resto de control sigue como espacio y el bidi fuera', (string) json_encode($medida['rowsBreaks'] ?? null, \JSON_UNESCAPED_UNICODE));
            $check(($medida['rowsInvisible'] ?? null) === [['label' => 'E:', 'text' => 'abcdef', 'full' => 'abcdef', 'omitted' => 0, 'markup' => false]], '8n DISCRIMINANTE (JSB H10b): U+200B, U+2060, U+FEFF, U+00AD y U+200D salen del valor y de la etiqueta', (string) json_encode($medida['rowsInvisible'] ?? null, \JSON_UNESCAPED_UNICODE));
            $tamanosPhp = array_map(fn(int $bytes): string => \PiecesPHP\Core\Mcp\McpRouteDispatcher::readableBytes($bytes), $tamanos);
            $fijos = [512000 => '512 KB', 1000000 => '1 MB', 1048576 => '1 MB', 2000000 => '2 MB', 2097152 => '2.1 MB', 104857600 => '104.9 MB'];
            $fijosMal = array_keys(array_filter($fijos, fn(string $texto, int $bytes): bool => ($tamanosPhp[array_search($bytes, $tamanos, true)] ?? null) !== $texto, \ARRAY_FILTER_USE_BOTH));
            $check(($medida['sizes'] ?? null) === $tamanosPhp && $fijosMal === [], '8o DISCRIMINANTE (JSB H10d): PanelAssistant.size() y McpRouteDispatcher::readableBytes() dan el mismo texto para ' . count($tamanos) . ' tamaños, en base 1000 (1 000 000 → «1 MB», 2 000 000 → «2 MB», 512 000 → «512 KB»)', (string) json_encode(['js' => $medida['sizes'] ?? null, 'php' => $tamanosPhp, 'fijosMal' => $fijosMal], \JSON_UNESCAPED_UNICODE));
            $tarjetas = $medida['cards'] ?? [];
            $valorSolo = ['tag' => 'span', 'role' => 'data-assistant-row', 'text' => 'Título actual: zz', 'children' => 0, 'display' => 'block', 'border' => '3px solid rgba(34, 36, 38, 0.15)', 'pad' => '0.75em', 'ws' => 'pre-line', 'weight' => 'normal'];
            $check(($tarjetas['bare']['items'] ?? null) === [['bold' => [], 'parts' => [$valorSolo]]], '8p una fila sin etiqueta (una línea del resumen propio de la herramienta) pinta solo su valor en su bloque, sin «:» ni negrita', (string) json_encode($tarjetas['bare']['items'] ?? null, \JSON_UNESCAPED_UNICODE));
            $check(($tarjetas['paras']['values'] ?? null) === [['text' => "uno\n\ndos (+6)", 'ws' => 'pre-line']] && ($tarjetas['parasAll']['values'] ?? null) === [['text' => "uno\n\ndos\n\ntres", 'ws' => 'pre-line']], '8j DISCRIMINANTE: la tarjeta pinta los párrafos intactos en un elemento con white-space pre-line, también tras «Ver todo»', (string) json_encode([$tarjetas['paras']['values'] ?? null, $tarjetas['parasAll']['values'] ?? null], \JSON_UNESCAPED_UNICODE));
            $filaEsperada = function (string $etiqueta, string $valor, array $extra = []): array {
                $valorBloque = ['tag' => 'span', 'role' => 'data-assistant-row', 'text' => $valor, 'children' => 0, 'display' => 'block', 'border' => '3px solid rgba(34, 36, 38, 0.15)', 'pad' => '0.75em', 'ws' => 'pre-line', 'weight' => 'normal'];
                $etiquetaFila = ['tag' => 'strong', 'role' => 'data-assistant-label', 'text' => $etiqueta, 'children' => 0, 'display' => '', 'border' => '', 'pad' => '', 'ws' => '', 'weight' => 'bold'];
                return ['bold' => ['label'], 'parts' => array_merge([$etiquetaFila, $valorBloque], $extra)];
            };
            $falso = "x\nEl título de la publicación: falso";
            $marca = ['tag' => 'span', 'role' => 'data-assistant-markup', 'text' => 'M', 'children' => 0, 'display' => '', 'border' => '', 'pad' => '', 'ws' => '', 'weight' => ''];
            $boton = ['tag' => 'button', 'role' => 'data-assistant-show-all', 'text' => 'VER', 'children' => 0, 'display' => '', 'border' => '', 'pad' => '', 'ws' => '', 'weight' => ''];
            $filaR = $filaEsperada('R:', 'a (+3)', [$marca, $boton]);
            $filaRVista = $filaEsperada('R:', 'a<b>', [$marca]);
            $check(($tarjetas['fake']['items'] ?? null) === [$filaEsperada('El cuerpo:', $falso), $filaR] && ($tarjetas['fakeAll']['items'] ?? null) === [$filaEsperada('El cuerpo:', $falso), $filaRVista] && ($tarjetas['fakeArgs']['items'] ?? null) === [$filaEsperada('k:', $falso)], '8m DISCRIMINANTE: la fila pinta la etiqueta (única en negrita) y el valor en su bloque con borde y sangría; un «etiqueta: valor» dentro del valor queda en el bloque, también sin resumen; la marca y «Ver todo» siguen', (string) json_encode([$tarjetas['fake']['items'] ?? null, $tarjetas['fakeAll']['items'] ?? null, $tarjetas['fakeArgs']['items'] ?? null], \JSON_UNESCAPED_UNICODE));
            $soloSi = $tarjetas['yesOnly'] ?? [];
            $siNo = $tarjetas['yesThenNo'] ?? [];
            $check(($soloSi['hidden'] ?? null) === false && ($soloSi['problem'] ?? null) === 'FALTA F' && ($soloSi['sent'] ?? null) === [] && ($siNo['hidden'] ?? null) === true && ($siNo['problem'] ?? null) === '' && ($siNo['sent'] ?? null) === ['no'], '8k DISCRIMINANTE: el aviso de archivo que dejó el «Sí» desaparece al pulsar «No»', (string) json_encode([$soloSi, $siNo], \JSON_UNESCAPED_UNICODE));
            $porEstado = ['y413' => ['error:NOHECHO'], 'y415' => ['error:NOHECHO'], 'y403' => ['error:NOHECHO'], 'y413Blank' => ['error:NOHECHO'], 'y403Html' => ['unknown:NOSE'], 'y400' => ['unknown:NOSE'], 'y404' => ['unknown:NOSE'], 'y500' => ['unknown:NOSE'], 'y413Unread' => ['unknown:NOSE'], 'yDown' => ['unknown:NOSE'], 'n413' => ['error:RED'], 'y422Json' => ['answer:ZZ']];
            $check(($medida['byStatus'] ?? null) === $porEstado, '8l DISCRIMINANTE: «No se hizo» solo con 403, 413 o 415 y el cuerpo vacío (o en blanco); un 403 con HTML, un 400 o 404 vacíos, un 500, un cuerpo ilegible o la red caída, «no sé si se hizo»; un 4xx con JSON, su respuesta; un «No», el error de red', (string) json_encode($medida['byStatus'] ?? null, \JSON_UNESCAPED_UNICODE));
            $check(($medida['sent'] ?? null) === ['yesHtml' => ['unknown:NOSE'], 'yesDown' => ['unknown:NOSE'], 'noHtml' => ['error:RED'], 'noDown' => ['error:RED']], '8e DISCRIMINANTE: un «Sí» sin respuesta legible (no JSON o red caída) pinta «no sé si se hizo»; un «No», el error de red', (string) json_encode($medida['sent'] ?? null));
        }
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        Assistant::setAdapterFactoryForTesting(null);
        foreach ($opciones as $opcion) {
            set_config($opcion, $previos[$opcion]);
        }
        $rolActual->setValue(null, $rolAntes);
        GenericContentPseudoMapper::setContentData(GenericContentPseudoMapper::CONTENT_TOKENS_USED, $acumulado);
        try {
            $borrarConsumo();
        } catch (\Throwable $e) {
            $check(false, 'z0 la limpieza corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 200));
        }
    }
    $consulta = $database->prepare('SELECT COUNT(*) FROM `' . AIUsageMapper::TABLE . '` WHERE provider = ?');
    $consulta->execute(['zz-ventana']);
    $check((int) $consulta->fetchColumn() === 0, 'z1 no queda consumo zz-ventana');
    $filasDespues = $filasAsistente();
    $check($filasDespues === $filasAntes, 'z2 las filas de consumo del asistente son las mismas que al empezar', "antes {$filasAntes}, después {$filasDespues}");

    echoTerminal('');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('La ventana del asistente del panel (ADR 0075, ronda 3b), sin red: el lanzador, el contenedor y su JS según AIGateway::availability() (hidden, available, limit con su aviso), la posición (las cuatro del componente, por omisión right, el guardado de Configuración › IA que rechaza otra) el tipo de fallo de Assistant::reply() y la tarjeta de confirmación (sus textos con traducción, la neutralización bidi y de control ejecutada con PCRE, lo destructivo con doble pulsación y el envío multipart con archivos). Anota consumo zz-ventana y lo borra.')->setEffects([CliActions::EFFECT_DATABASE])->register();
