<?php

//Configuración › IA: lo que el servidor da para que «Funciones» siga a «Proveedores» sin recargar (los ids de las filas
//nuevas y, en la vista, los tipos con sus intensidades y lo que pide cada función). Sin escribir en la base.
//@areas src/app/classes/PiecesPHP/Settings/

use PiecesPHP\AI\AIGateway;
use PiecesPHP\AI\Providers\AIProviderRegistry;
use PiecesPHP\Settings\Controllers\SettingsController;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/ai-provider-tabs-refresh', function ($args) {

    echoTerminal("\e[33m[TEST:AIProviderTabsRefresh] «Funciones» sigue a «Proveedores» sin recargar\e[39m");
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

    $centroPrevio = get_config(AIGateway::CONFIG_NAME);
    $usuarioPrevio = get_config('current_user');
    $guardadoPrevio = get_config('pcsphp_current_user_stored');

    try {
        //─── r1 · Los ids de las filas nuevas ───────────────────────────────────────────────────────────
        echoTerminal('[r1] aiNewProviderIds(): solo las filas que llegan sin id, por su índice, con el id que se guardará');
        $cuerpo = SettingsController::aiAssignProviderIds([AIGateway::CONFIG_NAME => ['providers' => [
            '0' => ['id' => 'openai', 'alias' => 'OpenAI'],
            'new3' => ['id' => '', 'alias' => 'zz-nueva', '_newId' => 'zz-del-cliente'],
            'new4' => 'no es una fila',
        ]]]);
        $ids = SettingsController::aiNewProviderIds($cuerpo);
        $asignado = $cuerpo[AIGateway::CONFIG_NAME]['providers']['new3']['_newId'] ?? null;
        $check(array_keys($ids) === ['new3'] && is_string($asignado) && $ids['new3'] === $asignado && $asignado !== 'zz-del-cliente', 'r1a solo «new3», con el _newId del servidor (no el que mande el cliente)', (string) json_encode([$ids, $asignado]));
        $check(SettingsController::aiNewProviderIds(['otra' => 1]) === [] && SettingsController::aiNewProviderIds(null) === [], 'r1b sin filas de proveedor, ninguno');
        echoTerminal(' ');

        //─── r2 · La vista ──────────────────────────────────────────────────────────────────────────────
        echoTerminal('[r2] La vista lleva los tipos (nombre, capacidades, intensidades) y lo que pide cada función');
        set_config('current_user', (object) ['id' => 1]);
        set_config('pcsphp_current_user_stored', null);
        set_config(AIGateway::CONFIG_NAME, ['enabled' => true, AIProviderRegistry::CONVERTED_FLAG => true, 'providers' => [['id' => 'zz-prov-r2', 'type' => 'openai', 'alias' => 'Zz r2']], 'capabilities' => []]);
        $vista = (function (): string {
            $langGroup = SettingsController::LANG_GROUP;
            $title = 'zz';
            $description = '';
            $actionURL = '';
            $indexLink = '';
            $helpController = new \PiecesPHP\AdminPanel\Controllers\HelperController();
            ob_start();
            include basepath('app/classes/PiecesPHP/Settings/Views/panel/pages/app_configurations/ai.php');
            return (string) ob_get_clean();
        })();
        $dom = new \DOMDocument();
        //RETORNO-IGNORADO: el HTML del panel trae etiquetas que libxml no conoce; lo que cuenta es lo que se busca después.
        @$dom->loadHTML('<?xml encoding="utf-8"?>' . $vista);
        $xpath = new \DOMXPath($dom);
        $atributo = function (string $consulta) use ($xpath): ?string {
            $nodos = $xpath->query($consulta);
            return $nodos !== false && $nodos->length === 1 ? (string) $nodos->item(0)?->nodeValue : null;
        };
        $tipos = json_decode((string) $atributo('//*[@data-ai-providers]/@data-ai-types'), true);
        $etiquetas = json_decode((string) $atributo('//*[@data-ai-providers]/@data-ai-effort-labels'), true);
        $check(($tipos['openai']['efforts'] ?? null) === ['minimal', 'low', 'medium', 'high'] && ($tipos['groq']['efforts'] ?? null) === ['low', 'medium', 'high'] && ($tipos['mistral']['efforts'] ?? null) === [], 'r2a data-ai-types: las intensidades de cada tipo, las de AIProviderCatalog::reasoningEfforts()', (string) json_encode([$tipos['openai'] ?? null, $tipos['groq'] ?? null]));
        $check(($tipos['groq']['capabilities'] ?? null) === ['chat', 'tools', 'speech'] && ($tipos['custom']['name'] ?? null) === __(SettingsController::LANG_GROUP, 'Personalizado'), 'r2b y sus capacidades y su nombre (Personalizado, traducido)', (string) json_encode($tipos['custom'] ?? null));
        $check(($etiquetas[''] ?? null) === __(SettingsController::LANG_GROUP, 'La de fábrica del modelo') && ($etiquetas['minimal'] ?? null) === __(SettingsController::LANG_GROUP, 'Mínima') && ($etiquetas['high'] ?? null) === __(SettingsController::LANG_GROUP, 'Alta'), 'r2c data-ai-effort-labels: las etiquetas traducidas, con «La de fábrica del modelo»', (string) json_encode($etiquetas, \JSON_UNESCAPED_UNICODE));
        $necesita = fn(string $capacidad): ?string => $atributo("//*[@data-ai-capability='{$capacidad}']//select[@data-ai-capability-provider]/@data-ai-needs");
        //Sin la capacidad de traducción la vista no pinta su fila: r2d mide solo las otras dos.
        $sinTraduccion = \Terminal\ConfigConditions::unmet('ai:translation');
        if ($sinTraduccion !== null) {
            echoTerminal("   \e[33m[OMITIDA]\e[39m r2d (la parte de «translation»): {$sinTraduccion}.");
            $check($necesita(AIGateway::SPEECH_CAPABILITY) === 'speech' && $necesita(\PiecesPHP\Mcp\Assistant::CAPABILITY) === 'tools', 'r2d data-ai-needs: speech y tools (el asistente usa herramientas)', (string) json_encode([$necesita(AIGateway::SPEECH_CAPABILITY), $necesita(\PiecesPHP\Mcp\Assistant::CAPABILITY)]));
        } else {
            $check($necesita('translation') === 'chat' && $necesita(AIGateway::SPEECH_CAPABILITY) === 'speech' && $necesita(\PiecesPHP\Mcp\Assistant::CAPABILITY) === 'tools', 'r2d data-ai-needs: chat, speech y tools (el asistente usa herramientas)', (string) json_encode([$necesita('translation'), $necesita(AIGateway::SPEECH_CAPABILITY), $necesita(\PiecesPHP\Mcp\Assistant::CAPABILITY)]));
        }
        echoTerminal(' ');
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . basename($e->getFile()) . ':' . $e->getLine());
    } finally {
        set_config(AIGateway::CONFIG_NAME, $centroPrevio);
        set_config('current_user', $usuarioPrevio);
        set_config('pcsphp_current_user_stored', $guardadoPrevio);
    }

    echoTerminal('');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Configuración › IA: los ids que el servidor da a las filas de proveedor nuevas (aiNewProviderIds()) y, en la vista, los tipos con sus intensidades y etiquetas y lo que pide cada función, para que «Funciones» siga a «Proveedores» sin recargar. Solo en memoria.')->setEffects([CliActions::EFFECT_NONE])->register();
