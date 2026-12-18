<?php
//La pieza pinta el botón con sus atributos; lo que hace al pulsarlo lo engancha el JavaScript del módulo.
$this->helpController->_render('panel/built-in/content/main-action.php', [
    'title' => __($langGroup, 'Borrar todo lo temporal'),
    'description' => __($langGroup, 'Vacía todas las cachés de una vez. El sitio irá algo más lento mientras se vuelven a crear.'),
    'buttonText' => __($langGroup, 'Borrar todo lo temporal'),
    'attributes' => ['data-confirm' => __($langGroup, '¿Borrar todas las copias temporales?')],
]);
//La destructiva, roja y básica, dentro de su formulario: `submit` lo envía, `titleId` nombra la sección y los data-confirmation-* del form los lee el JS del módulo para confirmar.
?>
<section aria-labelledby="design-sheet-main-action-title">
    <form method="POST" action="#" data-confirmation-title="<?= escape_html(__($langGroup, 'Cerrar sesiones')); ?>" data-confirmation-message="<?= escape_html(__($langGroup, 'Se cerrarán todas las sesiones de este usuario.')); //@pcsphp-texto adminZone ?>">
        <?php
            $this->helpController->_render('panel/built-in/content/main-action.php', [
                'title' => __($langGroup, 'Cerrar todas sus sesiones'),
                'description' => __($langGroup, 'Saca a este usuario de todos los dispositivos en los que haya entrado.'),
                'buttonText' => __($langGroup, 'Cerrar todas sus sesiones'),
                'variant' => 'negative',
                'icon' => 'sign out alternate',
                'buttonType' => 'submit',
                'titleId' => 'design-sheet-main-action-title',
            ]);
        ?>
    </form>
</section>
