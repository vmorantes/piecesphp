<?php
//La pieza pinta el field entero con `calendar-js`, que el panel inicia al cargar; `type`: date, datetime o time.
?>
<div class="ui form">
    <?php
        $this->helpController->_render('panel/built-in/content/date-field.php', [
            'id' => 'design-sheet-date',
            'inputName' => 'publicDate',
            'label' => __($langGroup, 'Fecha'),
            'required' => true,
        ]);
    ?>
</div>
