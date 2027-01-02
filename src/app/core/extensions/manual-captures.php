<?php

/**
 * @pcsphp-config framework
 * Qué conviene editar aquí: nada: es lo que bin/capturas-manual pregunta a la instalación. Tus recetas van en manual/proyecto/captures.json.
 */

use PiecesPHP\Terminal\CliActions;
use Terminal\ManualCaptures;

CliActions::make('manual-captures', function ($args) {

    $names = is_string($args['captures'] ?? null) ? array_values(array_filter(array_map('trim', explode(',', $args['captures'])), fn(string $n): bool => $n !== '')) : [];
    //Un archivo que no es JSON sube como excepción: bin/capturas-manual enseña su mensaje.
    $resolved = ManualCaptures::resolve($names);

    if (($args['json'] ?? '') === 'yes') {
        echoTerminal('manual-captures: ' . json_encode([
            'captures' => $resolved,
            'panel' => ManualCaptures::path('admin'),
            'login' => ManualCaptures::path('users-form-login'),
            'loginPattern' => ManualCaptures::pattern('users-form-login'),
            'seeded' => ManualCaptures::isSeeded(),
        ], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR));
        return ['success' => true, 'message' => ''];
    }

    foreach ($resolved as $capture) {
        echoTerminal($capture['name'] . ' · ' . ($capture['problem'] ?? "{$capture['route']} · {$capture['user']} · receta de {$capture['origin']}"));
    }
    return ['success' => true, 'message' => count($resolved) . ' captura(s)'];

})->setDescription('Las recetas de las capturas del manual, con su dirección en esta instalación. Solo lee. Parámetros: captures=<nombre>,<nombre> · json=yes')->setEffects([CliActions::EFFECT_NONE])->register();
