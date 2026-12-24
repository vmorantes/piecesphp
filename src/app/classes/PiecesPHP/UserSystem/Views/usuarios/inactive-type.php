<?php
defined("BASEPATH") or die("<h1>El script no puede ser accedido directamente</h1>");
/**
 * La edición de un usuario cuyo tipo no tiene rol en esta instalación (H796): el aviso y el cambio de tipo.
 *
 * @var string $pageTitle
 * @var string $pageDescription
 * @var array $breadcrumbs
 * @var string $noticeText
 * @var string $noticeDescription
 * @var array{text:string,url:string,icon?:string} $changeTypeAction
 */
?>
<section class="module-view-container">

<div class="limiter-content">

<?php
$this->helpController->_render('panel/built-in/content/page-header.php', [
    'breadcrumbs' => $breadcrumbs ?? [],
    'title' => $pageTitle ?? '',
    'description' => $pageDescription ?? '',
]);
$this->helpController->_render('panel/built-in/content/empty-state.php', [
    'text' => $noticeText,
    'description' => $noticeDescription,
    'icon' => 'exclamation triangle',
    'action' => $changeTypeAction,
]);
?>

</div>

</section>
