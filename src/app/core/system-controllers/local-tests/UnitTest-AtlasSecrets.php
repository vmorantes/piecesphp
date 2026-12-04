<?php

//El mapa del código (ADR 0091): lo que no se enseña (AtlasSecrets) y las marcas de escritura y lectura contra las tablas.
//En memoria; [e] lee el índice de src/app.
//@areas nucleo

use EventsLog\Mappers\LogsMapper;
use PiecesPHP\Core\Atlas\AtlasMarks;
use PiecesPHP\Core\Atlas\AtlasSecrets;
use PiecesPHP\Core\Atlas\CallGraph;
use PiecesPHP\Core\Atlas\Expression;
use PiecesPHP\Core\Atlas\SymbolIndex;
use PiecesPHP\Core\Atlas\TokenIndex;
use PiecesPHP\Terminal\CliActions;
use PiecesPHP\UserSystem\Controllers\UserTokensController;

CliActions::make('unit-tests:core/atlas-secrets', function ($args) {

    echoTerminal("\e[33m[TEST:AtlasSecrets] Lo que el mapa del código no enseña y las marcas de tabla\e[39m");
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
    $show = fn(mixed $value): string => mb_substr((string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 0, 700);

    $corpus = <<<'CORPUS'
<?php
namespace Zz\S;

use SensitiveParameter as Hidden;

class Svc {
    public function plain($encryptionKey = 'zz-v1', $keyword = 'zz-v2', $limit = 5, string $label = 'zz-v3'): void {}
    public function attributes(
        #[\SensitiveParameter] $first = 'zz-v4',
        #[SensitiveParameter] $second = 'zz-v5',
        #[\Zz\S\Other, SensitiveParameter] $third = 'zz-v6',
        #[Hidden] $fourth = 'zz-v7',
        #[\Zz\S\Other] $fifth = 'zz-v8',
        #[\Zz\S\Other(SensitiveParameter::class)] $sixth = 'zz-v9'
    ): void {}
}
CORPUS;

    try {
        //─── a · El valor por defecto de un parámetro ───────────────────────────────────────────────────
        echoTerminal('[a] El valor por defecto de un parámetro: por su nombre');
        $extracted = SymbolIndex::extract($corpus, 'app/s.php');
        $defaultsOf = function (string $id) use ($extracted): array {
            foreach ($extracted['symbols'] as $symbol) {
                if ($symbol['id'] === $id) {
                    return array_column($symbol['params'] ?? [], 'default', 'name');
                }
            }
            return [];
        };
        $plain = $defaultsOf('Zz\\S\\Svc::plain');
        $check(($plain['$encryptionKey'] ?? null) === '…', 'a1 $encryptionKey sale «…»', $show($plain));
        $check(($plain['$keyword'] ?? null) === '…', 'a2 $keyword también: el patrón es ancho a propósito', $show($plain));
        $check(($plain['$limit'] ?? null) === '5' && ($plain['$label'] ?? null) === "'zz-v3'", 'a3 DISCRIMINANTE: $limit sale 5 y $label su texto', $show($plain));
        $check(SymbolIndex::extract($corpus, 'app/config/s.php')['symbols'] !== [] && !str_contains((string) json_encode(SymbolIndex::extract($corpus, 'app/config/s.php')), 'zz-v'), 'a4 en app/config/ no sale ningún valor por defecto');
        echoTerminal(' ');

        //─── b · El atributo ────────────────────────────────────────────────────────────────────────────
        echoTerminal('[b] El valor por defecto de un parámetro: por #[\\SensitiveParameter]');
        $attributes = $defaultsOf('Zz\\S\\Svc::attributes');
        $check(($attributes['$first'] ?? null) === '…', 'b1 #[\\SensitiveParameter] con nombre neutro: «…»', $show($attributes));
        $check(($attributes['$second'] ?? null) === '…', 'b2 #[SensitiveParameter] sin barra: «…»', $show($attributes));
        $check(($attributes['$third'] ?? null) === '…', 'b3 entre otros atributos del mismo #[…]: «…»', $show($attributes));
        $check(($attributes['$fourth'] ?? null) === '…', 'b4 con un alias importado (use SensitiveParameter as Hidden): «…»', $show($attributes));
        $check(($attributes['$fifth'] ?? null) === "'zz-v8'" && ($attributes['$sixth'] ?? null) === "'zz-v9'", 'b5 DISCRIMINANTE: otro atributo, o el nombre como argumento de otro, no esconde nada', $show($attributes));
        $check(AtlasSecrets::parameterName('$limit', true) && !AtlasSecrets::parameterName('$limit', false) && AtlasSecrets::parameterName('limit_PASSWORD', false), 'b6 parameterName(): el atributo basta; sin él, decide el nombre (con o sin $, sin mayúsculas)');
        echoTerminal(' ');

        //─── c · El criterio de las constantes ──────────────────────────────────────────────────────────
        echoTerminal('[c] El criterio de las constantes (lo que enseñan route_explain, symbol_uses y los valores de Expression)');
        //Si esta tabla cambia, cambia lo que enseñan las herramientas: TOKEN y PASSWORD solo cuentan al final del nombre.
        $expected = [
            'DEFAULT_APP_KEY' => true, 'API_KEY' => true, 'APIKEY' => true, 'KEY_NAME' => true, 'JWT_SECRET' => true,
            'USER_PASSWORD' => true, 'PASSWD' => true, 'TOKEN_TTL' => false, 'MAX_TOKENS' => false, 'PRIVATE_DIR' => true,
            'SALT' => true, 'CREDENTIALS' => true, 'jwt_secret' => true,
            'ROLES_SEO' => false, 'ROUTE_NAME' => false, 'CONFIG_NAME' => false, 'KEYWORDS' => false, 'MONKEY' => false,
            'LANG_GROUP' => false, 'KEYS' => false, 'ROLES_PASS_RESET' => false,
            'ACCESS_TOKEN' => true, 'TOKEN' => true, 'session_token' => true, 'DB_PASSWORD' => true, 'PASSWORD' => true,
            'MSG_TOKEN_ISSUED' => false, 'MSG_REQUEST_PASSWORD_RECOVERY' => false, 'TOKENS_TAB' => false, 'HISTORY_TYPES' => false,
            'CronJobKey' => true, 'OpenAIApiKey' => true, 'GoogleReCaptchaV3SiteKey' => true, 'configKey' => false, 'cacheKey' => false, 'Key' => false,
        ];
        $got = [];
        foreach (array_keys($expected) as $name) {
            $got[$name] = AtlasSecrets::constantName($name);
        }
        $check($got === $expected, 'c1 constantName() para ' . count($expected) . ' nombres: TOKEN y PASSWORD al final, y la Key de PascalCase', $show(array_diff_assoc($got, $expected)));
        $check(!AtlasSecrets::constantName('KEYWORDS') && AtlasSecrets::parameterName('$keywords', false), 'c2 DISCRIMINANTE: el de las constantes es estrecho y el de los parámetros, ancho (KEYWORDS frente a $keywords)');
        $check(!AtlasSecrets::constantName('MSG_TOKEN_ISSUED') && AtlasSecrets::constantName('ACCESS_TOKEN'), 'c3 DISCRIMINANTE: MSG_TOKEN_ISSUED nombra un suceso y se enseña; ACCESS_TOKEN, no');
        $check(AtlasSecrets::constantName('CronJobKey') && !AtlasSecrets::constantName('configKey'), 'c4 DISCRIMINANTE: CronJobKey (como una opción) es secreta; $configKey (la clave de un arreglo), no');
        $check(AtlasSecrets::textNamesSecret('$x = self::API_KEY . $y') && !AtlasSecrets::textNamesSecret('GoogleReCaptchaV3Controller::verifyTokenCaptcha($tokenCaptcha)') && !AtlasSecrets::textNamesSecret("get_config('GoogleReCaptchaV3SiteKey')"), 'c5 textNamesSecret() palabra a palabra: API_KEY esconde; verifyTokenCaptcha y el nombre de una opción, no');
        $names = ['otp_security' => true, 'OpenAIApiKey' => true, 'secret' => true, 'sk_live_51HzzQQ123456789xyz' => false, 'sk-proj-abc' => false, 'ghp_abcdef' => false, 'AKIAIOSFODNN7EXAMPLE' => false, 'a b' => false, 'zz-con-guion' => false];
        $gotNames = [];
        foreach (array_keys($names) as $value) {
            $gotNames[$value] = AtlasSecrets::nameValue($value);
        }
        $check($gotNames === $names && AtlasSecrets::nameValue(['OpenAIApiKey', 'GroqAPIKey']) && !AtlasSecrets::nameValue(['OpenAIApiKey', 'sk_live_51HzzQQ123456789xyz']) && !AtlasSecrets::nameValue([]), 'c6 DISCRIMINANTE: nameValue() deja pasar un nombre (o una lista de nombres) y no una credencial que casaría con [\\w.|:-]', $show(array_diff_assoc($gotNames, $names)));
        echoTerminal(' ');

        //─── d · Las marcas de tabla ────────────────────────────────────────────────────────────────────
        echoTerminal('[d] Las marcas de escritura y lectura nombran una tabla conocida');
        $prefix = SymbolIndex::MARK_PREFIX;
        $code = "<?php\nnamespace Zz\\T;\nfunction w(): void {\n    //{$prefix}escribe zz_known\n    \$a = 1;\n    //{$prefix}lee zz_known.zz_column\n    \$b = 2;\n    //{$prefix}escribe zz_unknown\n    \$c = 3;\n    //{$prefix}lee zz_known, zz_other.zz_column\n    \$d = 4;\n}\n";
        $marks = ['app/t.php' => SymbolIndex::marks($code, 'app/t.php')];
        $graph = new CallGraph(['app/t.php' => SymbolIndex::extract($code, 'app/t.php')]);
        $known = AtlasMarks::check($marks, $graph, [], ['zz_known']);
        $lines = array_map(fn(string $failure): string => (string) explode(': ', $failure, 2)[0], $known['failures']);
        $check($lines === ['app/t.php:8', 'app/t.php:10'] && $known['broken'] === 2 && str_contains($known['failures'][0], 'nombra zz_unknown, que') && str_contains($known['failures'][1], 'nombra zz_other.zz_column, que'), 'd1 DISCRIMINANTE: con la lista, la tabla desconocida rompe la marca (también tabla.columna) y la conocida no', $show($known['failures']));
        $check(AtlasMarks::check($marks, $graph, [], ['zz_known', 'zz_unknown', 'zz_other'])['failures'] === [], 'd2 con todas las tablas conocidas, ningún fallo', $show(AtlasMarks::check($marks, $graph, [], ['zz_known', 'zz_unknown', 'zz_other'])['failures']));
        $check(AtlasMarks::check($marks, $graph, [])['failures'] === [] && AtlasMarks::check($marks, $graph, [], null)['total'] === 4, 'd3 sin lista (null), no se coteja: como antes');
        $check(AtlasMarks::check($marks, $graph, [], [])['broken'] === 4, 'd4 con la lista vacía, las cuatro marcas caen', $show(AtlasMarks::check($marks, $graph, [], [])['failures']));
        echoTerminal(' ');

        //─── u · las direcciones ────────────────────────────────────────────────────────────────────────
        echoTerminal('[u] url(): sin usuario:clave@ ni valores de la consulta');
        $urls = [
            'https://maps.googleapis.com/maps/api/js?key=AIzaSyAbCdEfGhIjKlMnOpQrStUvWxYz' => 'https://maps.googleapis.com/maps/api/js?key=…',
            'https://cdn.zz.example/x?api_key=Zq8LmWnPtRsVbXc' => 'https://cdn.zz.example/x?api_key=…',
            'https://user:Sup3rS3cret@cdn.example/x.js' => 'https://cdn.example/x.js',
            '//cdn.example/x.js?token=abcdefghijklmnop&v=2' => '//cdn.example/x.js?token=…&v=…',
            'statics/css/style.css' => 'statics/css/style.css',
            '//cdn.example/img@2x.png' => '//cdn.example/img@2x.png',
        ];
        $wrong = array_filter($urls, fn(string $expected, string $url): bool => AtlasSecrets::url($url) !== $expected, \ARRAY_FILTER_USE_BOTH);
        $check($wrong === [], 'u1 DISCRIMINANTE: esquema, máquina y ruta se quedan; usuario:clave@ y los valores de la consulta, no; lo que no es una dirección pasa igual', $show(array_map(fn(string $url): string => AtlasSecrets::url($url), array_keys($wrong))));
        echoTerminal(' ');

        //─── e · src/app: los nombres inocuos ───────────────────────────────────────────────────────────
        echoTerminal('[e] src/app: HISTORY_TYPES y LogsMapper::MESSAGES se evalúan enteras, sin «…»');
        $index = TokenIndex::get();
        $evaluateConstant = function (string $symbol) use ($index): array {
            $declared = $index->constant($symbol);
            $name = substr($symbol, (int) strrpos($symbol, ':') + 1);
            $tokens = $declared !== null ? ($index->file($declared['file'])['tokens'] ?? []) : [];
            foreach ($tokens as $i => $token) {
                if ($token->line !== $declared['line'] || $token->text !== $name || $token->id !== T_STRING) {
                    continue;
                }
                $equals = $index->next($tokens, $i);
                if ($equals === null || $tokens[$equals]->text !== '=') {
                    continue;
                }
                for ($end = $equals + 1; isset($tokens[$end]) && $tokens[$end]->text !== ';'; $end++) {
                }
                return Expression::evaluate($index, $declared['file'], $equals + 1, $end);
            }
            return ['resolved' => false, 'value' => null, 'reason' => "{$symbol} no está en el índice"];
        };
        $history = $evaluateConstant(UserTokensController::class . '::HISTORY_TYPES');
        $messages = $evaluateConstant(LogsMapper::class . '::MESSAGES');
        $check($history['resolved'] && $history['value'] === UserTokensController::HISTORY_TYPES, 'e1 DISCRIMINANTE: HISTORY_TYPES (LogsMapper::MSG_TOKEN_*) sale igual que su valor real, sin «…»', $show($history));
        $check($messages['resolved'] && is_array($messages['value']) && array_keys($messages['value']) === array_keys(LogsMapper::MESSAGES), 'e2 DISCRIMINANTE: las ' . count(LogsMapper::MESSAGES) . ' claves de MESSAGES (con MSG_TOKEN_* y MSG_*_PASSWORD_*) salen todas, sin juntarse en una «…»', $show(is_array($messages['value']) ? array_diff(array_keys(LogsMapper::MESSAGES), array_keys($messages['value'])) : $messages));
    } catch (\Throwable $e) {
        $check(false, 'la suite corre entera', get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300) . ' @' . $e->getFile() . ':' . $e->getLine());
    }

    echoTerminal(' ');
    $total = $passed + $failed;
    echoTerminal($failed === 0
        ? "\e[32m BALANCE FINAL: {$passed}/{$total} PASADAS \e[39m"
        : "\e[31m BALANCE FINAL: {$passed}/{$total} PASADAS, {$failed} FALLIDAS \e[39m");
    return ['success' => $failed === 0 && $total > 0, 'message' => "{$passed}/{$total}"];

})->setDescription('El mapa del código (ADR 0091): el criterio de los secretos (constantes, estrecho; parámetros, ancho y por #[\SensitiveParameter]) y las marcas de escritura y lectura cotejadas con las tablas conocidas, sobre un corpus en memoria.')->setEffects([CliActions::EFFECT_NONE])->register();
