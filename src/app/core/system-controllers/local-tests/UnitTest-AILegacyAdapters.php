<?php

//Los adaptadores de IA viejos (API\Adapters: OpenAI, Mistral y la voz de Groq), sin red: la guarda de red de las pruebas
//y la lectura de la respuesta de OpenAI desde el cuerpo. Crea un audio de prueba en el temporal y lo borra.
//@areas src/app/classes/API/

use API\Adapters\MistralHandlerAdapter;
use API\Adapters\OpenAIHandlerAdapter;
use API\Adapters\SpeechToTextGroqAdapter;
use PiecesPHP\AI\Providers\AIProviderCatalog;
use PiecesPHP\Terminal\CliActions;

CliActions::make('unit-tests:core/ai-legacy-adapters', function ($args) {

    echoTerminal("\e[33m[TEST:AILegacyAdapters] Los adaptadores de IA en desuso, sin red\e[39m");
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

    //El cliente PSR-18 simulado: cuenta las peticiones y responde lo que se le diga.
    $cliente = new class implements \Psr\Http\Client\ClientInterface {
        public int $status = 200;
        public string $body = '';
        public int $peticiones = 0;

        public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
        {
            $this->peticiones++;
            return new \GuzzleHttp\Psr7\Response($this->status, ['Content-Type' => 'application/json'], $this->body);
        }
    };
    //Como Groq con gpt-oss (JKQ): el detalle del consumo solo con reasoning_tokens; el SDK pide los otros campos sin «??».
    $cuerpoRazonado = (string) json_encode(['id' => 'zz', 'object' => 'chat.completion', 'created' => 1, 'model' => 'zz', 'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'zz-razonada'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 7, 'total_tokens' => 18, 'completion_tokens_details' => ['reasoning_tokens' => 5]]]);
    $intenta = function (callable $llamada): array {
        try {
            return ['ok' => $llamada(), 'clase' => null, 'mensaje' => ''];
        } catch (\Throwable $e) {
            return ['ok' => null, 'clase' => get_class($e), 'mensaje' => $e->getMessage()];
        }
    };

    //─── 1 · La guarda de red ───────────────────────────────────────────────────────────────────
    echoTerminal('[1] Sin cliente simulado, ningún adaptador en desuso sale a la red: falla cerrado, sin petición');
    //La fábrica del cliente «real» se cambia por el simulado: si la guarda faltara, la petición acabaría aquí (y se contaría),
    //nunca en un proveedor.
    $cliente->status = 200;
    $cliente->body = $cuerpoRazonado;
    $cliente->peticiones = 0;
    $fabricaPrevia = AIProviderCatalog::swapRealHttpClientFactoryForTesting(fn(array $opciones): \Psr\Http\Client\ClientInterface => $cliente);
    $audio = (string) tempnam(sys_get_temp_dir(), 'zz-audio-legado-');
    try {
        if (file_put_contents($audio, 'zz') === false) {
            throw new \RuntimeException('No se pudo escribir el audio temporal de la prueba.');
        }
        $intentos = [
            'openai-askToChat' => fn() => (new OpenAIHandlerAdapter('zz-clave-legado', '-', 'zz'))->askToChat('zz'),
            'openai-chatWithTools' => fn() => (new OpenAIHandlerAdapter('zz-clave-legado', '-', 'zz'))->chatWithTools([['role' => 'user', 'content' => 'zz']], []),
            'openai-askToAssistent' => fn() => (new OpenAIHandlerAdapter('zz-clave-legado', 'zz-asistente', 'zz'))->askToAssistent('zz'),
            'mistral-askToChat' => fn() => (new MistralHandlerAdapter('zz-clave-legado', 'zz'))->askToChat('zz'),
            'mistral-chatWithTools' => fn() => (new MistralHandlerAdapter('zz-clave-legado', 'zz'))->chatWithTools([['role' => 'user', 'content' => 'zz']], []),
            'groq-transcribe' => fn() => (new SpeechToTextGroqAdapter('zz-clave-legado'))->transcribe($audio),
        ];
        $resultados = [];
        foreach ($intentos as $quien => $intento) {
            $r = $intenta($intento);
            //chatWithTools() de OpenAI envuelve el error sin su mensaje (puede llevar la clave): la clase va en el suyo.
            $cerrado = $r['clase'] === \LogicException::class || ($quien === 'openai-chatWithTools' && $r['clase'] === \RuntimeException::class && str_contains($r['mensaje'], 'LogicException'));
            $resultados[$quien] = $cerrado ? 'cerrado' : ($r['clase'] ?? 'sin excepción');
        }
        $check(AIProviderCatalog::inTestRun() && array_unique($resultados) === ['openai-askToChat' => 'cerrado'] && $cliente->peticiones === 0, '1a DISCRIMINANTE: OpenAI (askToChat, chatWithTools, askToAssistent), Mistral (askToChat, chatWithTools) y la voz de Groq, sin cliente simulado, fallan cerrado por la guarda y no piden el cliente real', (string) json_encode(['resultados' => $resultados, 'clienteReal' => $cliente->peticiones], \JSON_UNESCAPED_UNICODE));
    } finally {
        AIProviderCatalog::swapRealHttpClientFactoryForTesting($fabricaPrevia);
        if (is_file($audio)) {
            //RETORNO-IGNORADO: un temporal de la prueba en el directorio del sistema; si no se borra, no afecta a nada.
            unlink($audio);
        }
    }
    //Nacer no es pedir: el constructor deja el cliente sin tocar la red, también en una prueba.
    $antes = $cliente->peticiones;
    $nacen = $intenta(fn() => [new OpenAIHandlerAdapter('zz', '-'), new MistralHandlerAdapter('zz'), new SpeechToTextGroqAdapter('zz')]);
    $check($nacen['clase'] === null && $cliente->peticiones === $antes, '1b los tres nacen en una prueba sin lanzar y sin petición', (string) $nacen['clase']);
    echoTerminal(' ');

    //─── 2 · OpenAI lee la respuesta del cuerpo (afc4312c) ────────────────────────────────────────
    echoTerminal('[2] OpenAIHandlerAdapter lee la respuesta 2xx del cuerpo, también sin un campo opcional del consumo');
    $simulado = new class ('zz-clave-legado', '-', 'zz-modelo', $cliente) extends OpenAIHandlerAdapter {
        public function __construct(string $apiKey, string $assistantID, string $model, private \Psr\Http\Client\ClientInterface $falso)
        {
            parent::__construct($apiKey, $assistantID, $model);
            $this->openAIClient = \OpenAI::factory()->withApiKey($apiKey)->withHttpClient(self::capturing($falso, $this->lastResponse))->make();
        }

        protected function chatHttpClient(): \Psr\Http\Client\ClientInterface
        {
            return $this->falso;
        }
    };
    $cliente->status = 200;
    $cliente->body = $cuerpoRazonado;
    $conHerramientas = $intenta(fn() => $simulado->chatWithTools([['role' => 'user', 'content' => 'zz']], []));
    $usoHerramientas = $simulado->lastUsage();
    $check(is_array($conHerramientas['ok']) && $conHerramientas['ok']['content'] === 'zz-razonada' && $conHerramientas['ok']['usage'] === 18 && ($usoHerramientas[0]['completion_tokens_details']['reasoning_tokens'] ?? null) === 5 && $simulado->getTokensUsed() === 18, '2a DISCRIMINANTE: chatWithTools con un 200 cuyo completion_tokens_details solo trae reasoning_tokens: se lee, con su consumo', (string) ($conHerramientas['clase'] !== null ? "{$conHerramientas['clase']}: {$conHerramientas['mensaje']}" : json_encode([$conHerramientas['ok'], $usoHerramientas])));
    $directa = $intenta(fn() => $simulado->askToChat('zz'));
    $check($directa['ok'] === 'zz-razonada' && $simulado->getTokensUsed() === 18 && ($simulado->getLastAskToChatOriginalResponse()['usage']['completion_tokens_details']['reasoning_tokens'] ?? null) === 5, '2b DISCRIMINANTE: askToChat con el mismo 200: el texto, el consumo y la respuesta original', (string) ($directa['clase'] !== null ? "{$directa['clase']}: {$directa['mensaje']}" : json_encode($directa['ok'])));
    $marcador = 'zz-marcador-legado-' . bin2hex(random_bytes(4));
    $cliente->status = 401;
    $cliente->body = (string) json_encode(['error' => ['message' => "Incorrect API key provided: {$marcador}", 'type' => 'invalid_request_error', 'code' => 'invalid_api_key']]);
    $error = $intenta(fn() => $simulado->chatWithTools([['role' => 'user', 'content' => 'zz']], []));
    $check($error['clase'] === \RuntimeException::class && str_contains($error['mensaje'], 'HTTP 401') && !str_contains($error['mensaje'], $marcador), '2c chatWithTools con un 401: RuntimeException con el código HTTP y sin el cuerpo del proveedor', "{$error['clase']}: {$error['mensaje']}");
    $cliente->status = 200;
    $cliente->body = (string) json_encode(['id' => 'zz', 'object' => 'chat.completion', 'created' => 1, 'model' => 'zz', 'choices' => []]);
    $sinOpciones = $intenta(fn() => $simulado->chatWithTools([['role' => 'user', 'content' => 'zz']], []));
    $directaSinOpciones = $intenta(fn() => $simulado->askToChat('zz'));
    $check($sinOpciones['clase'] === \RuntimeException::class && str_contains($sinOpciones['mensaje'], 'HTTP 0'), '2d un 200 sin choices no es una respuesta legible en chatWithTools: RuntimeException, no un texto vacío', "{$sinOpciones['clase']}: {$sinOpciones['mensaje']}");
    $check($directaSinOpciones['clase'] === null && $directaSinOpciones['ok'] === '', '2e askToChat con un 200 sin choices devuelve texto vacío, como antes (translate() lo espera así)', (string) json_encode($directaSinOpciones, JSON_UNESCAPED_UNICODE));
    echoTerminal(' ');

    echoTerminal('');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0, 'message' => "{$passed}/{$total}"];

})->setDescription('Los adaptadores de IA en desuso (OpenAI, Mistral y la voz de Groq), sin red: sin cliente simulado fallan cerrado por la guarda de red de las pruebas, y OpenAI lee la respuesta 2xx del cuerpo aunque falte un campo opcional del consumo. Crea y borra un audio en el temporal.')->setEffects([CliActions::EFFECT_FILES])->register();
