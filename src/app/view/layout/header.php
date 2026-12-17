<?php

use PiecesPHP\Core\Config;

defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");

$alternativesURL = Config::get_config('alternatives_url');

?>
<!DOCTYPE HTML>
<html lang="<?= escape_html((string) get_config('app_lang')); ?>" dlang="<?= escape_html((string) get_config('default_lang')); ?>"<?= \PiecesPHP\Settings\Controllers\SettingsController::loaderHtmlAttributes(); ?>>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta http-equiv="X-UA-Compatible" content="ie=edge">
    <meta name="cache-stamp" value="<?= get_config('cacheStamp'); ?>">
    <meta name="lang-messages-from-server-url" value="<?= base64_encode(\PiecesPHP\LocalizationSystem\Controllers\LocalizationSystemController::routeName('get-lang-messages-by-group')); ?>">
    <meta name="config-admin-url" value="<?= base64EncodeOrDefault(jsonEncodeFallbackNull(get_config('admin_url')), '{}'); ?>">
    <meta name="front-configurations" value="<?= base64EncodeOrDefault(jsonEncodeFallbackNull(get_front_configurations()), '[]'); ?>">
    <base href="<?= escape_html(baseurl()); ?>">
    <?= \PiecesPHP\Core\Utilities\Helpers\MetaTags::getMetaTagsGeneric(); ?>
    <?= \PiecesPHP\Core\Utilities\Helpers\MetaTags::getMetaTagsOpenGraph(); ?>
    <?= \PiecesPHP\Core\Utilities\Helpers\StructuredData::get(); ?>
    <link rel="shortcut icon" href="<?= escape_html(add_cache_stamp_to_url(get_config('favicon'))); ?>" type="image/x-icon">
    <?php $appleTouchIcon = \PiecesPHP\Settings\Controllers\SettingsController::appleTouchIcon(); ?>
    <?php if ($appleTouchIcon !== null): ?>
    <link rel="apple-touch-icon" href="<?= escape_html(baseurl($appleTouchIcon)); ?>">
    <?php endif; ?>
    <?php load_font() ?>
    <?php load_css([
            'base_url' => "",
            'custom_url' => "",
    ]) ?>
    <?= \PiecesPHP\Core\Utilities\Helpers\ExtraScripts::getScriptsFor('public', 'head'); ?>
</head>

<body class="<?=isset($bodyClasses) && is_string($bodyClasses) ? $bodyClasses : '';?>">
    <?= \PiecesPHP\Core\Utilities\Helpers\ExtraScripts::getScriptsFor('public', 'body_start'); ?>
