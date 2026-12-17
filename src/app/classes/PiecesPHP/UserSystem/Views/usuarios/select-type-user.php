<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
use PiecesPHP\UserSystem\Controllers\UsersController;
$langGroup = UsersController::LANG_GROUP;
/**
 * @var array<int,array{link:string,text:string,description:string}> $types Los tipos sobre los que el usuario actual tiene autoridad
 * @var string $title
 * @var string $description
 * @var array<string|int,string|array{url:string}> $breadcrumbs Opcional: el cambio de tipo (H184) las pone; el alta, no
 * @var string $cardIcon Opcional: el icono de cada tarjeta
 * @var string $unavailableMessage Opcional: HTML YA escapado por quien llama. Con él, el mensaje de error en lugar de las
 * tarjetas (el cambio de tipo sin su tabla)
 */
$cardIcon = isset($cardIcon) && is_string($cardIcon) ? $cardIcon : 'user plus';
$unavailableMessage = isset($unavailableMessage) && is_string($unavailableMessage) ? $unavailableMessage : '';
?>
<section class="module-view-container select-type-user-view">

    <div class="limiter-content">

        <?php
            //El alta es vista principal, sin migas (design.md §2.3); el cambio de tipo trae las suyas.
            $this->helpController->_render('panel/built-in/content/page-header.php', [
                'breadcrumbs' => $breadcrumbs ?? [],
                'title' => $title,
                'description' => $description,
            ]);
        ?>

        <?php if ($unavailableMessage !== '') : ?>
        <div class="ui negative message">
            <p><?= $unavailableMessage; ?></p>
        </div>
        <?php else : ?>
        <section class="ui three doubling stackable cards" aria-label="<?= escape_html(__($langGroup, 'Tipos de usuario')); ?>">
            <?php foreach ($types as $type) : ?>
            <a class="link statistic card" href="<?= escape_html($type['link']); ?>" aria-label="<?= escape_html($type['text'] . ': ' . $type['description']); ?>">
                <div class="content">
                    <i class="right floated chevron right icon" aria-hidden="true"></i>
                    <i class="bordered primary <?= escape_html($cardIcon); ?> icon" aria-hidden="true"></i>
                    <div class="header"><?= escape_html($type['text']); ?></div>
                    <div class="description"><?= escape_html($type['description']); ?></div>
                </div>
            </a>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

    </div>

</section>
