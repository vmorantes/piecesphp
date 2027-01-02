# Arquitectura del front del panel

Qué es el panel por dentro y cómo se construye una vista suya. **Medido el 2026-09-16** (lote 9.4) con `git grep`
y lectura de archivos, y **revisado contra el código el 2026-12-18**: §0, §2, §3, §4 y §7 se reescribieron con el marcado
de hoy, porque desde el 2026-10-29 el panel lo pinta el tema (`f77f0298b`, el armazón; `15a0b0fa7`, los botones;
`60666222e`, las pestañas; `5772df382`, la barra superior) y esta guía seguía enseñando el de antes. Cada regla apunta a
la vista donde vive. Complementa `09-frontend-assets.md` (cómo se cargan los assets y los selectores del núcleo).

**La norma es el esqueleto, no un módulo.** Publications es el módulo que mejor lo cumple, y por eso sirve de
ejemplo, pero no integra todo (PO, 2026-09-15). Cuando esta guía y Publications discrepen, gana esta guía.

## 0. Antes de escribir una clase: piezas y tema

**Una pantalla nueva o tocada se compone con las piezas del panel (§9) y las clases del tema; una clase que ninguna hoja
define no pinta nada** (ADR 0069). El botón principal es `ui primary button`; el secundario o el de cancelar,
`ui basic button`; el destructivo, `ui basic negative button`; las pestañas, `ui secondary pointing menu`. Antes de
escribir marcado a mano se busca la pieza en `src/app/view/panel/built-in/content/` y su ejemplo en la hoja de diseño
(ruta `admin-design-sheet`; los ejemplos, en `AdminPanel/Views/panel/pages/design-sheet/examples/`).

No se copian, aunque sigan en vistas viejas o salieran en versiones anteriores de esta guía:

- **`brand-color` y `alt`** (de los botones): ninguna hoja las define desde `15a0b0fa7` (2026-10-29). Un
  `ui button brand-color` sale gris, sin estilo: así salió el guardar de una pantalla del 2026-12-10
  (`Mcp/Views/api-keys/admin.php:153` en `00429aee5`).
- **`tab-element`**: ninguna hoja ni ningún JavaScript la nombraba; sobraba junto a `ui tab`. Salió de las siete vistas
  que la llevaban (17 elementos) y de la hoja de diseño en JUD y JUE (2026-12-18); ninguna vista la lleva.
- **`section-title` y `main-buttons`**: aún tienen reglas viejas en `admin_app_base.scss` (`:185`, marcada en desuso
  hasta la `11.0.0`, y `:447`; `.section-title` también en `ui-pcs.scss:640`, en desuso), pero son el marcado de antes del tema. La cabecera es `page-header.php`; el título de
  una sección, `section-header.php`.
- **`topbar-content`, `topbar-options`, `topbar-switches` y `container-sidebar`**: el armazón de antes del `ui shell`.
  Ninguna hoja las define.

Para una clase dudosa: `grep -rn -E '\.<clase>([^-_a-zA-Z0-9]|$)'` sobre `src/statics/core/sass`, los
`src/app/classes/**/Statics/sass` y `src/statics/plugins/fomantic-piecesphp/components/*.css`. Si no sale, se busca en los
`.js`: o es un gancho de JavaScript, o no hace nada.

## 1. El esqueleto

Una vista del panel se pinta en tres llamadas desde el controlador
(`src/app/classes/Publications/Controllers/PublicationsController.php:351-353`):

```php
$this->helpController->render('panel/layout/header');
$this->render('list', $data);
$this->helpController->render('panel/layout/footer');
```

Anidamiento resultante (el armazón con el `ui shell` del tema desde JCF, `f77f0298`; plan
`.agents/docs/planes/2026-10-29-el-armazon-del-panel.md`):

```
body.<$bodyClasses>                                   panel/layout/header.php:42
├─ div.ui.small.modal[support-js]                     header.php:51 (solo con permiso y destinatarios de soporte)
├─ (salvo $noTopBar = true) panel/layout/topbar.php   LO QUE FLOTA: la franja de suplantación (sticky, :16-25), los
│                                                       avisos fijos (.system-alert-nags > ui bottom fixed nag, :27-41),
│                                                       la campana (ADR 0073, :44), el asistente (ui chat, ADR 0075),
│                                                       los flyouts de Configuración [admin-options-flyout] (:94) y del
│                                                       perfil [profile-flyout] (:127), las ventanas de noticias, idioma y
│                                                       suplantación, el popup de ayuda [help-center-menu] (:272)
└─ div.pusher                                         header.php:92 (lo exige el ui flyout de Fomantic)
   └─ div.ui.shell.admin-shell[data-shell-text]       header.php:93 (admin-shell: ámbito de las reglas funcionales)
      ├─ nav.navigation                               panel/layout/menu.php (marca, button.toggle, accordion menu, .footer)
      └─ div.main
         ├─ header.bar                                panel/layout/header-bar.php: topbar-search.php y .right > topbar-bar.php
         │                                              (los botones y el ui dropdown de usuario); datos en topbar-data.php
         └─ main.content.<$containerClasses>          header.php:116
            └─ LA VISTA DEL MÓDULO → section.module-view-container
footer.php cierra main, .main, el shell y el pusher, y carga el JS
```

Medido el 2026-10-29 (JCF y JCG). **`html` lleva `scroll-padding-top`** (la barra, y la franja al suplantar:
`_topbar.scss`): un `#ancla` o `scrollIntoView()` no queda bajo la barra; para desplazar a mano, `pcsStickyTopOffset()`
(`helpers.js`). Los avisos fijos de abajo publican su alto en `--pcs-bottom-nags`.

**Desde JCF se desplaza la PÁGINA**, no una caja (antes, `.container-sidebar > .content`). La barra es `sticky` y mide
64 px (56 en el móvil): lo que se ancle arriba la descuenta (el índice de la hoja de diseño, `design-sheet.scss`). El
geovisor es la excepción: `main.content` del alto visible y sin desplazar (`geo-viewer.scss`, regla con su motivo).
**`header.bar` lleva `backdrop-filter`**: es bloque contenedor de sus hijos `fixed`, así que nada flotante va dentro de
ella (por eso lo flotante vive en `topbar.php`, fuera de la barra, y la barra en `header-bar.php` y `topbar-bar.php`). **El shell no lleva `ui-pcs`**: una regla funcional del contenido se escribe
con `:is(.#{$globalClassPcs}, .admin-shell) &`. El JS: `pcsAdminShell()` en `configurations.js` (`rememberState`);
`pcsAdminSideBarIsOpen()`/`pcsAdminSideBarToggle()` quedan como API global. **Trampa**: `$('.ui.accordion').accordion()` sin acotar
reinicia también el de la navegación; un acordeón se inicia sobre su formulario (los seis del framework, acotados en
JCG, `bf858464`).

Variantes sin lateral: `panel/layout/header-no-sidebar.php` y `footer-no-sidebar.php`.

**Trampa: una vista corre DENTRO de `BaseController::render()`** (`src/app/core/psr4/PiecesPHP/Core/BaseController.php`
`:103-140`). Hace `extract($data)` y el `require` de la vista en el mismo ámbito, y decide al final con su `$mode` si
imprime o devuelve. Una vista que asigne `$mode`, `$output` o `$data` pisa las de `render()`: en JCH, un `foreach (… as
$mode …)` en `topbar-bar.php` dejó la barra entera sin imprimir (`#2172`; renombrado a `$themeOption`). Por la misma vía,
una clave `mode` en `$data` haría lo mismo, SIN VERIFICAR.

**Trampa: una `.menu` dentro de un `ui dropdown` es un submenú.** Fomantic la oculta y, si se la fuerza a verse, la
coloca fuera del desplegable con reglas que llevan `!important` (el comentario de `topbar-bar.php:95` habla del submenú). Por eso el selector del modo de
color del menú de usuario son botones (`ui fluid three mini buttons`) y no la pieza segmentada de la guía (JCH, `#2176`).
Y todo `.item` de dentro es un ítem del desplegable: le quita `active` al iniciarse (medido en JCH, `#2180`).

**El modo de color** (JCH, `9cc93c88`): la meta `theme_mode` del usuario (`AdminPanelController::themeModeOf()`) pone
`data-theme` en `<html>` con `AdminPanelController::htmlPreferenceAttributes()` (`header.php:4`; también
`header-no-sidebar.php`, el acceso, sus problemas, los tokens y la página de error, desde `5eea255ac`): siempre `light`,
`dark` o `auto`. Sin meta, el del sitio (`SettingsController::accessibilityThemeMode()`, de fábrica `auto`); ya no
`auto` a secas. Con él van `data-text-size`, `data-contrast`, `data-motion`, `data-focus`, `data-text-spacing` y
`data-transparency`. Una hoja propia que pinte un fondo o un texto usa los tokens de LECTURA del tema, nunca blanco o negro fijos.
CKEditor: `.ck { --ck-color-…: var(--theme-…) }` en `rich-editor-adapter.scss`.

**El contrato del tema** (README del tema, «Variables del host»): se ESCRIBEN en `:root` `--accent` (y `-2`, `-3`), `--data-2..5`, `--font-body`, `--font-heading`, `--font-size-base`, `--r-*`, `--shadow-*` (quitar una sombra: `0 0 transparent`, nunca `none`); se LEEN, nunca se redefinen, las siete `--theme-*`. **Lo que la instalación escribe hoy** (`SettingsController::themeTokens()`, servido por `CSSVariables` desde `containers.php`): `--accent` siempre; `--accent-2` y `--accent-3` si se apartan de fábrica; `--accent-dark`; `--data-2..5`; `--font-body` y `--font-heading`; `--font-size-site` (no `--font-size-base`), y `--r-xs`..`--r-lg`. **Trampa**: `--theme-text-muted` sobre `--theme-fill` en claro da 4,3:1 (bajo AA).

**Íconos SVG** (JCI): el panel y el acceso cargan, tras el tema, `svg-icons.css` del tema y `src/statics/svg-icons/svg-icons.css`
(la del clon, solo con el patrón comentado; `src/app/config/assets.php`, `fomantic-piecesphp`). **Trampa**: una hoja en el
`Statics/` de un módulo con `url("x.svg")` relativa da 404, porque se sirve desde `statics/server-delegated/`, que solo
enlaza lo que se pidió por su ruta PHP (`#2180` d).

**Las pestañas** (JCL, `60666222e`): `ui secondary pointing menu` + `item[data-tab]`, y cada panel `div.ui.tab[data-tab]`.
`tabs-controls` y `content-tabs` (en unas 20 y 18 vistas: el recuento varía según el universo; JUC midió 21/18 y 20/17) son ganchos sin estilo; los JS seleccionan con `.tabs-controls [data-tab]`
(`Publications/Statics/js/publications/list.js:86`); el desplazamiento horizontal en el móvil lo pone el tema. Lo que no es
pestaña dentro del menú no lleva `data-tab`, o el JS lo tomaría por una.

**La zona (panel o público) la declara el LAYOUT, no la clase del controlador**: `APIController` hereda de
`AdminPanelController` y `PublicationsPublicController` de `BaseController`. Quien necesite la zona la pide al layout
(`ExtraScripts::getScriptsFor($zone, …)`, `MetaTags::setRobots()`), nunca a `instanceof` (`pendientes.md` 273).

## 2. Dentro de la vista: `section.module-view-container`

Una vista de módulo pinta las piezas con el `HelperController` que le pasa su controlador:
`$this->helpController->_render('panel/built-in/content/<pieza>.php', [...])` (en las de `Settings`,
`$helpController->_render(...)`; en `SystemStatus` y `Logs`, `$pieces->_render(...)`, `mail-log.php:83`, `errors.php:276`). Las piezas escapan lo que pintan; quien llama pasa el texto tal cual (§9).

**Listado** (`src/app/classes/Publications/Views/publications/list.php`, medido el 2026-12-18):

```php
<section class="module-view-container">                    <!-- :10 -->
    <div class="limiter-content">                            <!-- :12 -->
        <?php $this->helpController->_render('panel/built-in/content/page-header.php', [
            'breadcrumbs' => $breadcrumbs, 'title' => $title, 'description' => $description,
            'primaryAction' => ['text' => __($langGroup, 'Nueva publicación'), 'url' => $addLink, 'icon' => 'plus'],
            'secondaryActions' => [['text' => __($langGroup, 'Categorías'), 'url' => $listCategoriesLink, 'icon' => 'tags']],
        ]); ?>                                               <!-- :16-22 -->
        <div class="ui secondary pointing menu tabs-controls content-tabs">   <!-- :25 -->
            <div class="active item" data-tab="all">…</div>
        </div>
        <div class="ui tab active" data-tab="all">         <!-- :32 -->
            <div class="mirror-scroll-x all" mirror-scroll-target=".container-standard-table.all">
                <div class="mirror-scroll-x-content"></div>
            </div>
            <div class="ui fluid card container-standard-table all">          <!-- :38 -->
                <table url="<?= $processTableLink; ?>" class="ui selectable very basic table content-table all">
                    <thead><tr>
                        <th>…</th>
                        <th class-name="collapsing">…</th>
                        <th order="false" class-name="collapsing" with-container="true">Acciones</th>
                    </tr></thead>
                </table>
            </div>
        </div>
    </div>
</section>
```

- **La cabecera es `page-header.php`**: migas (`nav.ui.breadcrumb`), `h1.ui.header` con su `.sub.header` y, con acciones,
  `ui stackable bottom aligned flex` con `ui right floated stackable spaced buttons`: las secundarias `ui basic`, la
  principal `ui primary` y la ÚLTIMA. No se escribe `div.breadcrumb`, `div.section-title` ni `div.main-buttons`.
- **Sin pestañas**, la tabla va directamente tras la cabecera (o tras los filtros).
- **Con filtros**, antes de la tabla: `form.ui.form.segment` con sus `.fields` y, al final, `filter-actions.php`
  (Filtrar `ui primary labeled icon button` y Limpiar `ui basic button`; `clearUrl` si filtra por GET). Ejemplos:
  `SystemStatus/Views/mail-log.php:42-83` y la hoja de diseño, `formularios-filtros.php`.
- **Las celdas de acciones** las pinta `RowActions::cell()` desde el `dataTables()` del controlador (§9).
- **Categorías o cosas de uno o dos campos**: el alta y la edición en `form-modal.php`, abierta por un
  `data-content-modal="<id>"` en la acción principal (`Publications/Views/categories/list.php:26` y `:68`).
- **Sin ningún registro**: `empty-state.php` (`ui placeholder segment`); la tabla sin resultados de una búsqueda sigue
  con el texto de DataTables.

El JS de la tabla es `dataTableServerProccesing(...)` (`src/statics/core/js/helpers.js:766`), llamado desde
`Statics/js/publications/list.js:82`; las pestañas, `$('.tabs-controls [data-tab]').tab(...)` (`:86`).

**Formulario** (`.../publications/forms/add.php`, medido el 2026-12-18):

```php
<section class="module-view-container">
    <div class="limiter-content">
        <?php $this->helpController->_render('panel/built-in/content/page-header.php', [
            'breadcrumbs' => $breadcrumbs, 'title' => $title,
        ]); ?>                                                                 <!-- :22-25 -->
        <div class="ui secondary pointing menu tabs-controls content-tabs">   <!-- :28 -->
            <div class="active item" data-tab="basic">…</div>
        </div>
        <form method="POST" action="<?= $action; ?>" class="ui form initial publications" data-content-form>  <!-- :38 -->
            <div class="container-standard-form">                             <!-- :40 -->
                <div class="ui tab active" data-tab="basic">                  <!-- :44 -->
                    <div class="field required">…</div>                        <!-- :53 -->
                    <div class="field required" calendar-js calendar-type="date">…</div>   <!-- :65 -->
                    <div class="ui toggle checkbox">…</div>                    <!-- :72 -->
                </div>
            </div>
            <?php $this->helpController->_render('panel/built-in/content/form-action-bar.php', [
                'saveText' => __($langGroup, 'Guardar'),
                'saveAttributes' => ['save' => ''],
                'secondaryActions' => [['text' => __($langGroup, 'Cancelar'), 'url' => $backLink, 'icon' => 'times']],
            ]); ?>                                                             <!-- :244-248, DENTRO del form -->
        </form>
    </div>
</section>
```

- **El `form` nace `ui form initial` con `data-content-form`**: el rojo de lo obligatorio sale solo al intentar guardar
  (`contentFormsInitial()`, `admin-area/js/main.js:375`).
- **Guardar lo pinta `form-action-bar.php`**: `div.actions.form-action-bar` dentro del `form`, con las peligrosas
  (`danger`, `ui basic negative button`) primero, las demás `ui basic button` y Guardar `ui primary button` la última
  (`type="submit"`; `saveAttributes` lleva el gancho del JS del módulo, aquí `save`). No se escribe el botón a mano.
- **Imágenes**: `image-field.php` dentro del formulario (`add.php:98-119`) y un `image-editor.php` por página, fuera del
  `form` (`add.php:257`).
- **Las pantallas de ajustes** (Configuración, Sistema) usan la otra caja: `form.ui.form.initial.<clase>.segment` con
  `data-content-form`, cada bloque con `section-header.php` y separados por `ui section divider`, y la misma
  `form-action-bar.php` al final (`Settings/Views/panel/pages/app_configurations/security.php:26-157`). Las dos cajas
  están en la hoja de diseño: `formularios-barra.php` (`container-standard-form`) y `formularios-seccion.php`
  (`ui form segment`).

El JS es `genericFormHandler` (`src/statics/core/js/helpers-lib/genericFormHandler.js:10`), llamado desde
`add-form.js:37`.

El CSS propio que queda para estas clases vive en `src/statics/core/sass/admin_app_base.scss`, bajo
`.module-view-container` (`:89`; la clase la llevan 83 vistas): `.container-standard-table` (`:241`, solo el desplazamiento horizontal y la columna de
acciones; la caja es el `ui fluid card`), `.container-standard-form` (`:280`), `.limiter-content` (`:434`).
`tabs-controls` y `content-tabs` no tienen estilo (`:467`).

## 3. Por situación

| Necesito… | Se hace con | Ejemplo vivo |
| :-- | :-- | :-- |
| Una página de listado | Esqueleto de §2: `page-header.php` + tabla en `ui fluid card container-standard-table` + `dataTableServerProccesing` | `Publications/Views/publications/list.php` |
| Un formulario | `form.ui.form.initial[data-content-form]` + `container-standard-form` (o `ui form … segment` en los ajustes) + `form-action-bar.php` + `genericFormHandler` | `Publications/Views/publications/forms/add.php`; `Settings/…/app_configurations/security.php` |
| El título de una sección dentro de un formulario o una tarjeta | `section-header.php` (`h2.ui.header` con `.sub.header`), y las secciones separadas con `ui section divider`. Sigue sin `ui dividing header` (el PO lo rechazó en Respaldos, 2026-10-16; la regla de `ui-pcs.scss` que lo pintaba de magenta salió en `15a0b0fa7`). `div.form-section-title` aún tiene estilo dentro de `container-standard-form` (`admin_app_base.scss:320`) y lo enseña `formularios-barra.php` | `Settings/…/app_configurations/email.php:54`; hoja de diseño, `formularios-seccion.php` |
| Una pantalla sin listado (estado, ajustes, acciones) | `page-header.php`, cada bloque en un `ui segment` (o el `form.ui.form.segment` de los ajustes), y la acción de peso al pie con `main-action.php`; una sola frase: la de la cabecera | `SystemStatus/Views/maintenance.php:77-125` |
| Separar dos bloques seguidos | Nada: el tema separa sus segmentos y tarjetas; `container-standard-form` lleva `margin-bottom: 1rem` si no es el último hijo, y lo que sigue a un `form` lleva `margin-top: 1rem` (`admin_app_base.scss:280-292` y `form + *`, `:275`, `b7b862342`) | `Settings/…/app_configurations/backups.php` |
| Un botón primario / secundario / destructivo | `ui primary button` / `ui basic button` / `ui basic negative button`; dentro de una pieza, la pieza los pone | `form-action-bar.php:31-43`; `page-header.php:33` |
| Pestañas | `ui secondary pointing menu tabs-controls content-tabs` + `item[data-tab]`, paneles `ui tab[data-tab]`, y `.tab()` sobre `.tabs-controls [data-tab]` | `list.php:25-32`; hoja de diseño, `contenido-pestanas.php` |
| Un desplegable | `ui dropdown` (con `search` si filtra) y `configFomanticDropdown()` (`helpers.js:1636`) | `Publications/Statics/js/publications/add-form.js:34` |
| Un mensaje de éxito o error tras una acción | `successMessage` / `warningMessage` / `infoMessage` / `errorMessage` (`helpers.js:92/146/200/254`): un `toast` de Fomantic arriba a la derecha (JCT, `8fcc6ae1`, el larguero; mientras dura tapa el menú de usuario) | cualquier `*-form.js` |
| Un aviso permanente del sistema | `ui bottom fixed nag` con el atributo `system-alert-nag` y `data-key`, dentro de `.system-alert-nags`, uno por aviso que registre `SystemAlertRegistry` (`topbar.php:27-41`; el cierre se recuerda por clave, `admin-area/js/main.js:804-811`). Hoy los registran varios módulos con `showAsNag` (séptimo argumento de `SystemAlert`, `SystemAlert.php:92`): la `app_key` de relleno o recién generada, el respaldo atrasado, las imágenes de marca de fábrica y los errores nuevos (`Logs/NewErrorsAlert.php:43`, `Settings/SettingsRoutes.php:97`, `:112`, `SystemStatus/SystemStatusRoutes.php:164-283`) | `topbar.php:31` |
| Un modal | Un formulario de uno o dos campos: `form-modal.php` + `contentModals()` (§9). Una pregunta: `confirmAction()` (§6). Lo demás, `div.ui.modal[<atributo>]` con `close icon`, `header`, `content` y `actions`, y `$(sel).modal(...)` | `Publications/Views/categories/list.php:68`; `topbar.php:289` |
| Subir y recortar una imagen | `image-field.php` (en un formulario) o `image-card.php`, más un `image-editor.php` por página y `ContentImageEditor` (§9). `modalImageUploaderForCropperAdminViews()` (`AppHelpers.php:3064`) sigue definida, pero ninguna vista la llama | `Publications/…/forms/add.php:98-119`; el avatar, `topbar.php:334-346` |
| Una tabla vacía | Sin ningún registro, `empty-state.php`. Sin resultados de una búsqueda, el texto `emptyTable`/`zeroRecords` de DataTables (`statics/core/js/translations/es.js:112/123`); en tarjetas, `helpers.js:1176` | `Logs/Views/errors.php` |
| El marco del acceso | `usuarios/inc/access-frame.php`: la vista captura su cuerpo con `ob_start()` y lo pasa en `$accessContent` (JCY: la comprobación de etiquetas no admite un abrir y cerrar en dos archivos) | `usuarios/login.php` |
| Un 403/404 | `forbiddenHandler`/`notFoundHandler` (`config/containers.php:152`, `:107`) pintan `pages/403` y `pages/404`, **sin el layout del panel**, las dos (y 503) con `pages/error-page.php`, que trae su hoja del tema también en la zona pública y no pasa por los assets (JCY); JSON si la petición es XHR. **La 500 de fuera de local** (`CustomSlimErrorHandler`) pinta `pages/500.php` dentro de un `try` y cae a la suelta, anotada, si falla (JOI `e76ec348`, JOJ `0e9f80f1`): consulta la sesión UNA vez (el `routeName()` de «Reportar problema»); si la persona carga, lee también sus preferencias (`htmlPreferenceAttributes()`, dentro de su `try`, que vuelve a las del sitio si la base cae); si no carga, nada más de la base. Si la base cae ANTES de registrar las rutas (`src/index.php:154` frente a `:813`), `get_route()` no tiene enrutador y sale la suelta: la marca al arrancar pide tocar las rutas (núcleo, PO) | `src/app/view/pages/404.php` |

## 4. Piezas que despliega el sistema

- **Menú de usuario y paneles laterales** (desde `5772df382`, 2026-10-29): ya no hay lateral propio
  (`.topbar-content`/`.topbar-options` no existen). El menú de usuario es un `ui dropdown[user-options-dropdown]`
  (`topbar-bar.php:41`); «Editar cuenta» y «Cambiar contraseña» abren el perfil en un `ui wide right flyout[profile-flyout]`
  y Configuración es un `ui right flyout[admin-options-flyout]` (`topbar.php:127` y `:94`), los dos del tema. Los inicia
  `pcsAdminTopbars()` (`configurations.js:785`); el CSS propio que queda, el del perfil dentro del flyout
  (`.profile-content-system`), está en `includes/components/_topbar.scss`.
- **Cambio de idioma:** opción con `change-system-lang-trigger` (un `MenuGroup` de `topbar-data.php:44-53`) y modal
  (`topbar.php:289`, solo con varios idiomas). `handleGlobalChangeLangModal` (`configurations.js:1419`) escribe la cookie
  `cookie_lang_definer` y recarga: no hay ruta.
- **Conectarse como otro usuario (solo root):** modal `connect-as-another-user-modal` (`topbar.php:311`) con
  búsqueda en la ruta `users-search-dropdown`; `handleConnectAsAnotherUser` (`configurations.js:1448`) llama con
  `postRequest()` a la URL de su `data-url` (`user-impersonation-start`) y recarga; un rechazo sale dentro del modal. La
  cookie la escribe el servidor (`HttpOnly`): JS ya no la toca. Salir: todo `[exit-as-logged-options]` con su `data-url`
  (`user-impersonation-end`): la franja `.impersonation-band` (`topbar.php:16-25`, también su aviso de fin) y la
  entrada del menú. Con la franja, el shell encoge y la navegación (también el cajón del móvil) y la barra se pegan debajo de ella (`body:has(> .impersonation-band)`, `_topbar.scss:129-140`).
  Líneas medidas el 2026-12-18.

## 5. Estética: lo que ya hay

- **Los colores del cliente son tokens del tema generados en PHP**: `CSSVariables` en `src/app/config/containers.php`
  publica lo que devuelve `SettingsController::themeTokens()` (`--accent` siempre, y los demás de §1, «El contrato del
  tema», si se apartan de fábrica; JCP, H106), servido en la ruta `admin-global-variables-css`. En SCSS, las variables
  de `includes/_variables.scss` (`$colorFirst`…) apuntan a los tokens del tema; la zona pública y `errors.scss`, a
  valores fijos.
- **Ningún color escrito a mano en el SCSS del panel** (bloque HF, 2026-10-22; la regla del PO es «colores solo por
  variable»). Lo que no es de marca (grises, sombras, los colores de estado de Fomantic) es una **variable de SCSS con
  nombre de su papel**: la que se usa en dos o más hojas, en la paleta de
  `src/statics/core/sass/includes/_variables.scss` (la leen las hojas del panel por `src/statics/core/sass/includes/_variables_app_base.scss`);
  la de una sola hoja, arriba de esa hoja. La variable se escribe con el valor **literal de antes**, así el CSS compilado
  es el mismo y `bin/huella-css --comparar` lo demuestra. **Por qué SCSS y no variables CSS**: una variable CSS nueva es
  contrato del núcleo (`containers.php`) y su sitio es el tema de Fomantic de la 10 (`abierto.md` D16), que cambiará
  los valores en un solo sitio: la paleta. Fuera de la regla: la zona pública (`src/statics/sass/`: el diseño es solo
  el panel) y las líneas que DEFINEN una variable. **Hecho en HF** (`dc85fcda`): ocho valores en la paleta
  (`$colorTextStrong`, `$colorTextMuted`, `$colorBorderSoft`, `$colorBorderSoftAlt`, `$colorShadowSoft`, `$colorSuccess`,
  `$colorError`, `$colorWhite`) y el resto, arriba de su hoja. Dos trampas: en un **parcial** (`_*.scss`, que se carga
  con `@use … as *`) la variable local es **privada**, `$-nombre`, o se exportaría a quien lo carga y chocaría con la
  paleta; y una hoja que ya carga otro parcial de variables `as *` carga la paleta **con espacio de nombres**
  (`@use '…/includes/variables' as palette;` y `palette.$colorTextMuted`: `UserSystem/Statics/sass/login.scss`). El CSS
  compilado va comprimido y en minúsculas: la huella no distingue `#FFF` de `#fff`.
- **Componentes de Fomantic que usan las vistas del panel** (medido el 2026-12-18 sobre 217 vistas: los `.php` de
  `src/app` bajo `/Views/` o `view/panel/`, sin las piezas de `built-in/`, las públicas, los correos, las suites ni los
  ejemplos de la hoja de diseño; cuenta cada palabra tras `ui` en un `class` literal que sea nombre de componente, sin
  `icon`, `image` ni `text`, que también son variaciones; un archivo cuenta una vez): `header` 89, `form` 69, `table` 66, `button` 51, `segment` 49, `message` 39, `dropdown` 35,
  `menu` 31, `card` 26, `divider` 25, `flex` 25, `checkbox` 22, `grid` 21, `tab` 20, `label` 17, `accordion` 15,
  `input` 13, `cards` 11, `modal` 10, `list` 9, `buttons` 8, `labels` 5, `shell` 2, y `loader`, `sticky`, `progress`,
  `chart`, `nag`, `toast`, `flyout`, `popup` 1. **Cero en las vistas**: `sidebar`, `calendar` (va por `calendar-js`),
  `steps` (lo pinta `GenericStepsViewHandler`), `breadcrumb` y `placeholder` (las ponen `page-header.php` y
  `empty-state.php`), `dimmer`, `statistic` (la ponen las piezas de estadística), `slider`, `colorpicker`
  (`color-field.php`) y `chip`.
- **Piezas propias donde Fomantic tiene una** (existentes; no se multiplican): el lateral, la barra y las migas ya son del
  tema (`ui shell`, `ui flyout`, `ui breadcrumb`) y las pestañas, `ui secondary pointing menu`; queda `.progress-circle`
  (`panel/built-in/statistics/progress-circle.php`, CSS en `_graphs-and-statistics.scss:120`, marcada en desuso hasta la 11.0.0 en `:118`) en vez de `ui progress`.

## 5b. Los textos de una pantalla

**El texto habla de QUÉ hace la pantalla para quien la usa, no de CÓMO lo hace para quien la programó** (PO,
2026-09-30, sobre «Lo que ya sirve el framework»: «esos errores de UI/UX son absurdos»).

- Fuera de los rótulos: «framework», «servir», «server-delegated», «caché de X», nombres de archivos, de opciones o de
  clases. Si el nombre técnico hace falta, va pequeño y en segundo plano (entre paréntesis, en gris), nunca como rótulo.
- Cada rótulo es un objeto o una acción que el usuario reconoce; cada ayuda, una frase y, si cabe, un ejemplo.
- **Quien revisa una pantalla nueva revisa sus textos en la captura**, no solo su armazón y sus medidas.

## 6. Prohibido

- **CSS propio donde Fomantic ya resuelve.** Una vista nueva o rehecha se construye con componentes de Fomantic; el
  CSS propio va solo donde Fomantic no llega, y se justifica en la instrucción (PO, 2026-09-15). **Un defecto en CSS
  propio no se parchea: se arregla sustituyendo ese CSS por el componente del tema** (PO, 2026-11-05, ante el parche de
  las migas de los perfiles: «¿no reduciremos CSS y usaremos los estilos base que ya nos provee nuestro tema?»). En una
  `10.x`, lo que un clon puede incluir o cargar por su nombre no se borra: deja de cargarse y queda `@en-desuso 11.0.0`
  (H170); y una plantilla de traducción con marcado (`src/app/lang/files/`) no se cambia hasta una MAYOR (H174).
- **Componentes fuera del sistema** (otra librería de UI, un modal a mano sin `ui modal`).
- **Una vista del panel fuera del esqueleto** sin decirlo: sin `section.module-view-container` dentro de `.content`.
- **Estilos en línea** para maquetar (`style="max-width…"`).
- **Toda instrucción que toque una vista del panel nombra el componente de Fomantic que usa y dice si es descartable
  y si se puede apagar** (PO, 2026-09-15). Sin eso, no sale.

- **Preguntar con `window.confirm`, `alert` o `iziToast.question`**: se pregunta con `confirmAction()`
  (`helpers-lib/confirmAction.js`, un `ui mini modal` desde JCT, `8fcc6ae1`; nunca `.modal('destroy')` al cerrar: destruiría el dimmer de la ventana que haya debajo) y se avisa con `errorMessage()`/`successMessage()`. Lo vigila la comprobación 50 de
  `verify-integrity` (artefacto `files/dev/browser-dialogs-allowed.json`, solo las cadenas de las suites de escapado).
- **Un color escrito a mano en el SCSS del panel** (`#…`, `rgb()`, `rgba()` fuera de la línea que define la variable):
  lo vigila la comprobación 54 de `verify-integrity` (`VerifyIntegrityTask::checkLooseColorsInPanelScss()`), cota 0,
  sobre las hojas VERSIONADAS del panel. No ve los colores con nombre (`red`, `white`) ni lo que va tras `//`.
- **Un archivo nuevo en lo global** (`src/app/view/`, `src/statics/core/js/`, `src/statics/core/sass/`) sin declararlo:
  va a su módulo, o se declara global con su motivo en `files/dev/global-files.json` (comprobación 49; criterio del PO,
  2026-10-14). Los estáticos de un módulo los sirve su propia ruta `…/statics/[{params:.*}]` (patrón:
  `UserSystemFeaturesRoutes`, `AdminPanelController`).
  **Qué es global** (criterio para la auditoría de C9, bloque HG; decide el arquitecto con el criterio del PO): (a) lo
  que usan **dos o más módulos** o el arranque del panel para todos (`ui-pcs.scss`, `configurations.js`, las
  traducciones de JS, `genericFormHandler`…); (b) lo **público sin módulo**: las páginas y el armazón de la zona pública
  y de los errores (`view/pages/`, `view/layout/`, `view/webflow/`); (c) lo que **todo el correo** usa
  (`view/mailing/template_base.php`). Lo que solo usa UN módulo, a ese módulo. Lo que no usa nadie, a `abierto.md` G11
  (basura), sin moverlo. El armazón del panel (`view/panel/`) espera a P194.
- **Un marco dentro de otro**: las piezas de estadística ya son `ui segment`; no se envuelven en otro segmento.

## 7. Quién no sigue el esqueleto (deuda, sin lote)

`git grep -l -F "module-view-container" -- 'src/*.php'` da **83 archivos** (medido el 2026-12-18). Lo que esta sección
listaba como fuera del esqueleto ya lo lleva: las pantallas de Configuración y de Sistema (`section.module-view-container
<clase>-view` + `page-header.php`; el armazón `main-body-header` quedó sin uso y sus reglas, desde `ui-pcs.scss:384`,
en desuso hasta la `11.0.0`), `about-framework.php`, `home.php` (el inicio; `dashboard.php` y `banner-zone` ya no
existen), `test-cropper.php`, `usuarios/form.php` y `select-type-user.php`, y `file-manager.php`. Fuera quedan:

- `file-manager-rich-editor.php`, el explorador dentro del editor de textos (`header-no-sidebar.php`).
- `Tokens/Views/panel/pages/generic_token/*`, con su propio `<html>` (`Tokens/Views/layout/header-for-token.php`).
Y tres pantallas que llevan el esqueleto pero tienen su propia trampa:

- **Usuarios** (`src/app/classes/PiecesPHP/UserSystem/Views/usuarios/`): el controlador elige `form-by-type/<modo>/<carpeta>/form.php` si existe y no está vacío, y si no el genérico `form-by-type/user-form.php` (ADR 0089, `UsersController::formViewByType()`, mapa `FORM_TYPE_FOLDERS`; un tipo propio, `type-<código>`). Los 18 de fábrica solo fijan `$formMode` y `$formType` e incluyen el genérico: el HTML es idéntico por los dos caminos, así que la suite `core/user-form-by-type` distingue la elección por reflexión.
- **El editor de textos y el gestor** (`statics/core/own-plugins/RichEditorAdapterComponent.js`, sin compilar: se sirve tal cual): el botón `imageUpload` sube con el selector del sistema y `CKFinder` (el icono de la carpeta) abre el explorador; **no son el mismo botón** (el arquitecto los confundió en A-2699). Subir pide el token de elFinder en `X-elFinder-CSRF` (`cmd=open&init=1`, uno por instancia, un reintento con `csrfReload`; sin él, 403 «Invalid request»). Sin la URL del explorador o del conector (capa apagada o sin permiso), el botón correspondiente se quita de la barra. El escuchador `message` del explorador es único y solo acepta su iframe y su origen. Lo prueba el recorrido `editor-subir-imagen.js`.
- **FileManager**: `file-manager.php` (una tarjeta `ui segment` desde JFH) y `file-manager-rich-editor.php`. **Su tema, `FileManager/Statics/sass/elfinder-theme.scss`, va entero dentro de `:root`**: elFinder carga su `css/theme.css` por su cuenta (`cssAutoLoad`, `elfinder.full.js:1189-1262`) DESPUÉS de nuestra hoja, aunque no esté en `assets.php`; una regla fuera de `:root` pierde contra él (`#2498` D2). `header-no-sidebar.php` pone `data-theme` desde JFH (`097b89a4`): una vista sin él sale en claro. **jQuery UI 1.14.2 completa** (JJQ, `21cf5491`): `$.fn.accordion` lo repone para Fomantic `jquery-ui-fomantic-restore.js` (JJR, `1c8c70b6`); `$.fn.slider` queda el de jQuery UI (elFinder lo usa; ya era así con la 1.12.1). Un componente de Fomantic con nombre de widget de jQuery UI (`slider`, `accordion`, `tabs`, `tooltip`, `button`, `menu`…) en esas dos páginas, se mide antes.

Los parciales (`panel/built-in/utilities/*`, `util/*`, `map-elements`) no son páginas y no cuentan. **Alinear esas
vistas no es un lote hasta que el PO lo decida**; su objetivo, si llega, es «parecerse un poco más», no copiar
Publications.

## 8. Capturas del panel

**`bin/comparativa --carpeta <dir> [--ancho <px>] <escaparate>=<ruta>`** (JCU, `a8b7df77`) junta la referencia del tema y nuestra pantalla en `<dir>/comparativa/`, con sus rótulos: con ella se cierra cada vista prototipada (H109). No viaja a la distribución.

`bin/navegador --capturas <carpeta>` guarda una imagen de cada pantalla de `--pantallas` (bloque DO, 2026-10-09):

- **La pantalla entera**: tras las comprobaciones, mide la caja visible con desplazamiento propio más alta —el
  contenido o el menú lateral (§1)— y agranda la ventana hasta ella (tope 20.000 px, que la línea declara). A 1440 px
  de ancho, el menú lateral mide 1.398 px: una pantalla corta sale con hueco bajo el contenido.
- **`--ancho <px>`** (por omisión 1440); a 390 el menú lateral se pliega.
- **`--oculta '<selector>[,…]'`**: oculta lo que se diga antes de medir y capturar, y lo declara por pantalla con su
  número de elementos. El aviso de la `app_key` de relleno: `'[system-alert-nag][data-key="app-key-placeholder"]'`.
- **Con datos**: se siembra, se captura y se limpia en la misma ronda (`13-recetas.md`, receta 8d).
- **El canal al PO**: el coder deja las capturas en `/tmp/pcsphp-capturas/<fecha>-<familia>-<ancho>/`; el arquitecto
  las lee y se las envía con el documento de propuesta.

## 8b. El menú lateral (FS, `f047af99`)

Las posiciones salen de las bandas de `MenuGroupCollection` (`BAND_HOME` 0 … `BAND_LANGUAGES` 900; P134 a), con un
desplazamiento por entrada y **ningún icono repetido**. Con posiciones iguales manda el orden de registro (desde PHP 8 la
ordenación es estable). `MenuGroup` no tiene títulos de sección. «Mi espacio» depende de
`ContentNavigationHubRoutes::ENABLE`. Las capturas (`bin/tools/navegador/recorrer.js:109-127`) resuelven por nombre de
ruta, no por orden del menú.

**Contraído, el menú desplaza, y con él los logos** (JDI, `9803d5f7`, P284; `admin_app_base.scss`, `menu.php`). El bloque `.collapsed.only` es el último hijo de `.ui.menu`, no del pie, y `.navigation` no desplaza: lo que sale de ella, como `.toggle`, se recortaría. Como el menú recorta, flotantes y tooltips van con `position: fixed`, a la altura que mide `pcsAdminRailPositions()` (`configurations.js`); `72px` y el hueco son del tema. **El puente del flotante mide 28 px**: con `fixed` hay un hueco que el del tema no cubre, y sin él no se pulsa un subítem. **Los logos no se encogen** (el PO rechazó eso en la `10.0.3`). Medido en `#2327`: 6 tamaños, con y sin aviso.

**Bloques registrados en tres huecos** (JIO, `08047832`, P312 a): `SidebarBlockRegistry::renderSlot()` en `menu.php`
(`brand-after-meta`, `menu-after`, `footer`); guía en `panel.md`, «La barra lateral». Trampa: **las tres llamadas van SIN
sangría**: con ella, sin bloques salen espacios y cae el invariante (sin bloques, el `<nav>` es idéntico byte a byte:
medido por sha1 del HTML del servidor). A 390 el cajón ignora contraer (`shell.js:320`). El estilo de `.sidebar-block` es del
tema (0.13.0, JIS `5448d183`). Suite `core/sidebar-blocks`.

**Preguntar** (FT, `57e3c7d4`): la comprobación 50 caza también un toast de Fomantic con botones (`actions` dentro de la
llamada); los avisos sin botones siguen permitidos. **`RowActions::delete()` pinta siempre en rojo** (decisión del
arquitecto con el criterio del PO del 2026-10-10: borrar no va en negro).

## 9. Las piezas de las pantallas de contenido (rediseño, 2026-10-09)

Aprobadas por el PO (P123, `../docs/diseno/01-contenidos.md`); las enseña, cada una con su código, la **hoja de diseño** del panel
(ruta `admin-design-sheet`; sus ejemplos, uno por archivo, en `src/app/classes/PiecesPHP/AdminPanel/Views/panel/pages/design-sheet/examples/`,
y su JavaScript, si lo necesitan, en `src/app/classes/PiecesPHP/AdminPanel/Statics/js/design-sheet/` con el mismo nombre; su hoja,
`AdminPanel/Statics/sass/design-sheet.scss`. Vivían en `src/statics/core/` hasta FK, `6d0b9a51`). Una pantalla nueva del rediseño se compone de
aquí; lo que falte, se añade aquí antes que a la pantalla.

| Pieza | Dónde | Fomantic | Apagable |
| :-- | :-- | :-- | :-- |
| Cabecera | `panel/built-in/content/page-header.php` (title, description, breadcrumbs como ARREGLO —la forma de `get_breadcrumbs()`—, que escapa y pinta con `ui breadcrumb`; un string → `E_USER_DEPRECATED` y sin migas; primaryAction, secondaryActions; cada acción con `attributes`) | `nav.ui.breadcrumb.content-breadcrumb` (separador `chevron right`, la activa `span[aria-current]`), `h1.ui.header > .sub.header`; con acciones, `ui stackable bottom aligned flex` del fork y `ui right floated stackable spaced buttons`, las secundarias `ui basic` y la `ui primary` la ÚLTIMA (`c1a25d2ff`); detrás, `ui hidden divider` | No |
| Acciones de fila | `PiecesPHP\Core\Utilities\Helpers\RowActions` (`action()`, `delete()`, `primary()`, `negative()`, `inactive()`, `text()`, `cell()`, `attributes()`): hasta `MAX_VISIBLE` = 3 acciones, todas a la vista; con más, la directa y un «⋯». `inactive()` es un `button` con `disabled` de clase y `aria-disabled`, sin el atributo: enfocable y con su tooltip | `ui icon button`, `ui primary icon button`, `ui negative basic icon button`, `ui basic button`, `ui dropdown` [row-actions-menu] | Sí |
| Etiqueta de estado | `PiecesPHP\Core\Utilities\Helpers\StatusLabel` (`html()` con `POSITIVE`, `NEGATIVE`, `WARNING`, `INFO`; `neutral()`). JCT `5bafbda6`. Un `ui <color> label` relleno da texto negro por la regla de contraste automático del tema | `ui <color> basic circular label` + `circle icon`; `ui label` | Sí |
| Título de sección | `panel/built-in/content/section-header.php` (`title`, `description`, `url`, `id`). JCV `95a6cda0` | `h2.ui.header`; las secciones, separadas con `ui section divider` | Sí |
| Interruptor con ayuda | `panel/built-in/content/toggle-field.php` (`inputName`, `label`, `checked`, `description`, `id`, `attributes`); lo inicia la pantalla con `.checkbox()`. JCV; `inline` salió en JCW (tema `ae32258`: el asterisco se queda en la etiqueta del campo) | `ui toggle checkbox` + `.description` | Sí |
| Adjuntos | `panel/built-in/content/attachments-field.php` (`field`, `items` [{id?, name, url?, isImage?, required?}] ya resueltos —nunca un mapper—, `slots`, `accept`, `maxSizeText`, `removable`, `attributes`). JUR `023ea9276`. JS: `own-plugins/AttachmentsField.js`, por contenedor, con `appendTo(formData)`; **se carga con `set_custom_assets()` en la pantalla** (es de la pantalla, no global). Servidor: `AttachmentsPayload` y `AttachmentStore` (`findAttachment`/`createAttachment`/`updateAttachment`/`deleteAttachment`/`purgeDeleted`; nombres propios a propósito: `update`/`delete` los confunde el mapa con el ORM). Ejemplo: Publicaciones | `.attach-placeholder` | Sí |
| Fecha y hora | `panel/built-in/content/date-field.php` (`inputName`, `label` —vacía, sin `<label>`—, `type` date/datetime/time, `value` `\DateTimeInterface\|null`, `required`, `id`, `placeholder`, `attributes` sin los que pinta la pieza). JUM `2f95ed8d3`. Llega «d-m-Y», «d-m-Y h:i A» o «g:i A» (su docblock dice cómo leerlo). **Nunca el control nativo**: lo vigila la 83 | `calendar-js`/`calendar-type` (Fomantic `calendar`, iniciado por `configurations.js`) | Sí |
| Lectura en vivo | `input[data-live-reading="days\|seconds"]`, y su texto en `[data-live-reading-for="<id>"]`; `contentLiveReadings()` (`admin-area/js/main.js`). JCV | ninguno | Sí |
| Tarjeta de imagen | `panel/built-in/content/image-card.php` (`id`, `title`, `headingTag`, `width`, `height`, `description`, `hint`, `accept`, `image`, `imageAlt`, `dark`, `field`, `action`, `format`, `quality`, `fillColor`; opcionales: `directUpload` (GIF o SVG tal cual, sin recortar), `previewCaption`, `extraContentHtml` (HTML YA escapado por quien llama), `previewsBelow` (la variante de Imágenes de marca: texto arriba, vistas previas a su medida debajo), `extraPreviewHtml`, `showSize`; `invertOnDark` en desuso hasta la `11.0.0`. **Las variantes se eligen por caso** (PO, 18): fondos, SEO y campos de formulario, la de siempre; Imágenes de marca, `previewsBelow`; la hoja de diseño enseña las dos) + `image-editor.php`, uno por página y fuera de los formularios + `own-plugins/ContentImageEditor.js` (`new ContentImageEditor()`, `onApply(id, fn)` sin `action`). JCW `8401f180` | `ui horizontal card` + `checkered image`; `ui fullscreen modal`; `ui slider` | Sí |
| Imagen en un formulario | `panel/built-in/content/image-field.php` (`card`, los parámetros de la tarjeta, y `attributes`): tarjeta + `.field`; lo aplicado lo añade el JavaScript con `onApply()` y el nombre de `field`. Con `required`, el rechazo es nativo y `updateCard` lo quita al aplicar. **`stacked => true` (parámetro de primer nivel, no de `card`) en una columna más estrecha que `eight wide`**: la horizontal parte el texto letra a letra (H238, JGL `bee0dff6`; hoy en Perfil de organización, Documentos y categorías de Noticias). JCZ `7e186c42` | `ui horizontal cards`; con `stacked`, `ui one cards` | Sí |
| Filtrar y Limpiar | `panel/built-in/content/filter-actions.php` (`clearUrl`: sin ella, `reset`). JCX `6394bb83` | `ui mobile equal width flex`, `ui primary labeled icon button` | Sí |
| Tarjeta de cifra | `panel/built-in/statistics/statistic-card.php` con `figure` (`value`, `dataType`, `label`, `meta`, `description`, `content`, `variant`, `size`), dentro de `ui cards`. JCX | `statistic card` del tema | Sí |
| Contraseña con ojo | `panel/built-in/content/password-field.php` (`id`, `inputName`, `value`, `label`, `placeholder`, `autocomplete`, `required`, `attributes`, `fieldExtra`); la mueve `contentPasswordFields()` (`admin-area/js/main.js`). JCT `3aceb0e9` | `ui action input` + `ui icon button` | Sí |
| Sin registros | `panel/built-in/content/empty-state.php` (`text`, `description`, `icon`; `action` con `text`, `url` e `icon`) | `ui placeholder segment` | Sí |
| Pasos | `GenericStepsViewHandler` (JS global, `helpers-lib/`; `options.indicators` sincroniza un `ui steps`): el ejemplo, «Pasos» de la hoja (`formularios-pasos`, JBZ `719121e4`). El valor del paso cambia de número a texto: comparar con `==` | `ui steps` | Sí |
| Acción principal al pie | `panel/built-in/content/main-action.php` (title, description, buttonText, attributes con `RowActions::attributes()`, variant `primary`/`negative`, icon); clase del framework `content-main-action` (JBY, `27f5479a`) | `ui secondary segment` + `ui stackable flex` del fork | Sí |
| Ventana de formulario | `panel/built-in/content/form-modal.php` (con `close icon` y `scrolling content`; guardar SIN `approve`: es `type="submit"`, y con `approve` Fomantic cerraría antes de guardar; un dropdown dentro sale recortado) + `contentModals()` (`admin-area/js/main.js`): el disparador `[data-content-modal="<id>"]`, con `data-content-modal-values` (JSON) para editar; `data-content-modal-action` y `-title` cambian acción y título | `ui modal` | Sí: una categoría compleja (color, imagen) va en página, como las de noticias |
| Campo de color | `panel/built-in/content/color-field.php` (`id`, `value`, `inputName`, `label`, `ariaLabel`, `disabled`, `attributes`); lo sincroniza `contentColorFields()` (`admin-area/js/main.js`). JCQ `c11379f1` | `ui colorpicker input` del tema (JCZ `f72bff8b`); `configColorPickers()` también | Sí |
| Barra de guardar | `panel/built-in/content/form-action-bar.php` (`saveAttributes`; cada secundaria con `attributes`, `type` y `danger`); el `form` nace `ui form initial` con `data-content-form` | desde JBV: `div.actions` (pieza del FORK; desde JBX la pinta el tema: `.ui.form .actions`, a la derecha y con una línea encima, sin caja); orden peligrosas (`ui basic negative`) → secundarias (`ui basic`) → guardar (`ui primary`); **sin fijar** (el PO, 2026-10-09: «flotante no; mantengámoslo simple»); sin CSS propio | No |

**Trampas medidas** (`#1234`-`#1240`):
- **Una segunda instancia de `ContentImageEditor` lleva `scope`** (`new ContentImageEditor('profile')` y `scope` en `image-editor.php` e `image-card.php`): el modal se desprende al dimmer, así que partir por DOM no vale (JCZ, `d321b279`). **`invert-on-dark`**, clase del framework (`ui-pcs.scss:55-60`): `filter` no admite `light-dark()`. El acceso, sus problemas y la página de error llevan `data-theme` desde `5eea255ac` (`htmlPreferenceAttributes()`), así que también allí se invierte.
- **Una pieza no recibe un parámetro `$name`**: `render()` ya trae `$name` con la ruta de la vista, y una llamada sin él la
  pintaría en el campo (JCQ; lo cazó `core/theme-tokens` k18). Por eso `color-field.php` usa `inputName`. Vale junto a
  `$mode`, `$output` y `$data`.
- **`getValue()` de `Parameters` revalida al leer**: quitar `validate()` no provoca nada; para provocar una validación
  previa hay que leer crudo (JCQ).
- **«Nadie lo nombra» no prueba que algo no se use** (`9a12ef36`, 2026-10-22; repuesto por H86): `src/gulpfile.js:397` mete todo
  `statics/core/js/helpers-lib/*.js` en el JavaScript global, y una vista se pinta por su nombre (`render('mailing/…')`).
  Y aunque no se use, **una utilidad no se borra: se revisa, se mejora y se documenta** (PO, 2026-10-29).
- **Una vista de correo que hace `new BaseController()` deja sin assets globales la página que la pinta a mitad**
  (`BaseController.php:72-74`, `clear_global_assets()` sin `lock_assets`; `#2134` 6a): ocho vistas de correo siguen ese patrón.
  Un ejemplo en la hoja va en su propia petición (iframe con `src`), nunca pintado dentro de la página.
- **El rojo de lo obligatorio es del tema** (`.ui.form:not(.initial) .field input:user-invalid`,
  `plugins/fomantic-piecesphp/components/form.css:630-631`; el fork cambió `:invalid` por `:user-invalid`, D70, así que
  ya ningún formulario nace en rojo al cargar). Con la clase `initial` no sale ni tras tocar un campo, y
  `contentFormsInitial()` (`admin-area/js/main.js:375`) la quita al intentar guardar, solo en los formularios con
  `data-content-form`.
- **jQuery 4.0.0 con jQuery Migrate 4.0.2** desde JJV (`118d2139`), los dos en el grupo `jquery` de `assets.php`, Migrate detrás, en todos los entornos y con sus mensajes encendidos (el clon los ve; Migrate sale en la `11.0.0`, H122). **Desde JJW (`v10.22.0`) nuestro código no usa nada que Migrate señale**: ni atajos de eventos (`.click(fn)` → `.on('click', fn)`; `.submit()` → `.trigger('submit')`), ni `.bind`/`.delegate`/`.hover`, ni `$.trim`/`$.isArray`/`$.proxy`, ni `.attr(<booleano>, true)` (→ `.attr(x, x)`, lo que hacía jQuery 3). **Cómo se leen, y la trampa que costó una ronda** (`#2856`): en Migrate 4 la lista es **`jQuery.migrateMessages`** (el repositorio solo trae `jquery-migrate.min.js`); `jQuery.migrateWarnings` era de Migrate 3 y en la 4 NO existe, así que `(jQuery.migrateWarnings||[])` da siempre `[]` y una medida con él no mide nada (pasó en JJV). Cada mensaje lleva su nivel (`WARN: …` o `INFO: … [código]`); los atajos y `bind`/`delegate` son INFO (`console.info`) y avisan al REGISTRAR el manejador, no al ejecutarlo; y se deduplican por página (`migrateDeduplicateMessages`), así que una provocación tras la carga no añade el aviso que la carga ya dio. `recorrer.js` solo guarda los `error` de la consola: se mide con `bin/navegador --mide '(jQuery.migrateMessages||[])'`, y el censo por AST es lo que dice de qué archivo sale cada uno. Origen y doble comprobación: el tarball de npm (sha512) y el SRI de elFinder o el CDN byte a byte; a Migrate se le quita el comentario `sourceMappingURL` (no embarcamos el `.map`), y así queda igual al del CDN.
- **DataTables es la 3.1.4 desde JCB** (`3c623771`): en sus callbacks `this` es un `DataTable.Dom`, no jQuery (`this.api()`);
  nada de propiedades internas (`aoColumns`, `nTable`); `import_datatables()` solo trae `responsive` y deja en el registro
  un plugin que no existe. Los iconos de orden: dos hojas pintaban el mismo `.dt-column-order::before/::after`; el tema trae
  su componente `datatables` (`Fomantic-UI` `3365ab0`) y el panel ya no carga `dataTables.semanticui.min.css` ni
  `responsive.semanticui.min.css` (JCC, `6deb9c40`); Responsive, solo si un listado lo pide (P254 a).
- **Toda tabla de DataTables nace `unstackable`** (`dataTables.semanticui.min.js`, `ext.classes.table`) y se desplaza: `.dt-layout-full` lleva `overflow-x: auto` en el tema. **Una tabla es una tabla** (PO, 2026-10-30; JCT). **`contentTablesStackable()`** (`admin-area/js/main.js`, escuchando `init.dt draw.dt` en el documento, puesto antes
  de que ningún `list.js` arranque) solo se la quita a `table.content-table-cards`, la opción, y pone en cada celda el `data-label` de su
  cabecera; a menos de 768 px el `thead` se oculta y cada fila es una tarjeta, con la etiqueta delante de cada dato salvo
  en la primera columna (título) y la última (acciones) (`#1264`). DataTables marca `dt-type-numeric` (a la derecha) las
  columnas numéricas: en la tarjeta se alinean a la izquierda. `dataTables.responsive.min.js` lo carga el layout y ningún
  listado lo usa (`responsive: false`).
- **La caja de un listado es `ui fluid card container-standard-table`** si la tabla pasa por DataTables (JCU, `5f83f3a1`): el `ui segment` metía la tabla en su relleno. Una tabla estática sigue en `ui segment`: su primera celda iría pegada al borde. DataTables envuelve la celda en `.cell-container`: `.row-actions` no es hijo directo del `td`.
- **Un error de formulario se pinta por defecto** (`genericFormHandler`, JCU): no se escribe un `onInvalidEvent` propio. Va compilado en `configurations.min.js`, que git ignora: sin `gulp js-vendor` se mide el código viejo. El prompt también es un `.ui.label`: `_placeholders.scss` lo excluye de su `display: none`.
- **`ui code segment` usa la fuente del cuerpo a propósito**: lo pide `design.md` §3.25.2 («sin monoespaciada»), no es defecto del fork. Para un bloque concreto, `<pre class="ui code segment"><code>…</code></pre>` sale monoespaciado, sin tocar el tema (medido por el agente del tema, 2026-10-30).
- **Dentro de una tabla, el tooltip es un popup** (`dataTablesTooltips()`, `admin-area/js/main.js`, en `draw.dt`): el `::after` de `data-tooltip` lo recortaría el desplazamiento. Quita `data-tooltip`, `data-position` y `data-inverted`: tras dibujar, esos atributos ya no están.
- **Las pestañas llevan su ARIA sin tocarlas** (`contentTabsAria()`, `admin-area/js/main.js`): `.ui.menu` con `.item[data-tab]`; las flechas saltan las pestañas ocultas.
- **`core/view-escapes` f2 busca el literal `name="password" value=""`**: en una pieza de contraseña, `name` va antes que `value` (JCT, `996d0b47`).
- **`render()` reformatea el HTML que devuelve**: una suite no busca literales de marcado crudo; usa `DOMDocument` (`core/image-card`; dos casos por literal pasaban SIN el escapado, JCW).
- **`genericFormHandler` con un elemento DOM cae en su selector por omisión**: pide `$(element)` (JCW).
- **`ui sticky`**: en una pestaña oculta mide cero, y `'destroy'` sin iniciar lo inicia: solo vive en la visible (`seo.js`, JCW).
- **Cropper repone la URL original al destruirse**: revocarla al `replace()` o al cerrar da `ERR_FILE_NOT_FOUND`; se suelta al abrir otra imagen (`ContentImageEditor.js`, JCW).
- **Antes de tocar una vista, busca las suites que leen sus ganchos** (`git grep` del selector y del `data-type` en `local-tests/`): `core/logs-trace-purged` y `core/login-attempts-organization` cayeron en JCX por un `$pieces` fuera del controlador y un `data-type` quitado; su lista previa no las tenía.
- **Una tabla nunca desplaza en vertical** (PO, 2026-10-31): desplaza la vista y la tabla crece; la horizontal, solo si no cabe. Una rejilla `ui grid` dentro de `.container-standard-table` desborda por sus márgenes negativos, enciende `overflow-x: auto` y `configMirrorScrollX()` enseña la barra espejo: no se usa `dom` propio con rejilla (H145).
- **Una tabla ancha a 390**: `ui basic fitted horizontal scrolling mirrored segment` con `ui unstackable table`
  (Importar, `import-form.php:105-106`). La de Salud se apila desde `77e6f230c`: sus filas se leen enteras sin desplazar. `mirrored` es gancho del tema: su JS pone la barra
  también arriba (`fff434f99`).
- **`.ui.grid > .tinted.column` pisa `background-size`**: un fondo con imagen pide más especificidad (`import/_access.scss`, JCY).
- **Los colores de `ui <color> text` solo casan sobre `span`** (`plugins/fomantic-piecesphp/components/text.css:16` y
  siguientes): en un `div` no pintan. `ui muted text` vale en `span`, `small`, `p`, `div`, `label`, `time` y `strong`
  (`:226`), y `truncated`, `clamped`, `tabular`, `regular` y `breaking`, en cualquiera.
- **La columna de acciones va `class-name="collapsing"` con `with-container="true"`** (`list.php:51`); el relleno de
  75 px de `th.buttons` salió en `bc3501155`.
- **Los textos de `RowActions` los traduce quien llama**; la clase los escapa todos.
- **Un módulo sin `Statics` no puede servir sus hojas**: hace falta su clase de rutas con `staticRoute()` y
  `staticResolver()`, como `MySpaceRoutes` y, desde EO, `SettingsRoutes` (`/admin/configurations/statics/…`). Una vista de
  módulo que quiera pintar una pieza del panel la pide con el `HelperController` que le pasa su controlador
  (`$helpController`), porque `$this` pinta desde la carpeta del módulo (`#1291`).
- **Ningún marco dentro de otro** (PO, 2026-10-10): pestañas `ui secondary pointing menu` sin segmento alrededor, y los
  bloques (cifras, tabla, formulario, barra de guardar) como hermanos separados, nunca anidados; la barra de guardar,
  desde JBV, `div.actions` dentro del formulario (sin segmento).
- **Los gráficos, con Apache ECharts 5.5.1** (JDL, `249dd6ff`), dentro de un `ui chart` del tema (`chart-card.php`,
  `chartModifiers`; una dona, `tall` o más: `square` la deja a la izquierda en `.data` y corta las etiquetas, `#2342`).
  La leyenda suelta (`chart-legend.php`, `.chart-data`) y `linkStatisticsChartLegend(chart, leyenda)` están **en desuso hasta la `11.0.0`** (JNX, `697dd442`; las pantallas usan `chart-card.php` `proportion`/`trend`). Antes: `linkStatisticsChartLegend(chart, leyenda)` con la nativa declarada y oculta
  (`legend: {show: false}`): `legendToggleSelect` la usa para ocultar (en una dona funcionó también sin declararla,
  `#2342`; en las líneas, sin medir). Desde JDN acepta también una instancia de ApexCharts (compatibilidad hasta la
  `11.0.0`, H155), y `chart-card.php` sin `chartModifiers` pinta el contenedor de antes, sin `ui chart`. Y `resizeStatisticsChart(chart)` para la
  ventana y las pestañas (`statics/core/js/statistics-chart-legend.js`). **Toda tarta o dona pasa por
  `fitStatisticsChart(chart, interior)`** (JEW, `dd623d0d`): con `radius` al 100 % la porción resaltada (`emphasis.scaleSize`,
  5 px en ECharts 5.5.1) salía cortada en plano; el radio lo calcula en px en cada `resize()`, y el tooltip lleva los colores
  del tema resueltos al iniciar (no cambian si el sistema pasa a oscuro sin recargar: H204). **Trampa**: con etiquetas blancas dentro del aro,
  un aro fino deja salir el texto de las porciones pequeñas sobre la tarjeta blanca, donde no se ve.
- **Las piezas de estadísticas** (`view/panel/built-in/statistics/`, siete) **no traen su CSS**: la pantalla carga
  `statics/core/css/graphs-and-statistics.css` (el parcial `_graphs-and-statistics.scss`, compilado una vez en el
  núcleo). Sin esa hoja, la sección sale sin estilos (`#1285`, `#1289`).
- **La cabecera ya no usa rejilla** (`c1a25d2ff`, 2026-10-29): `ui stackable bottom aligned flex` del fork, donde el
  título ocupa lo que sobra y las acciones van al borde derecho (`page-header.php:64-75`); a 767 px o menos se apila. Las
  columnas `twelve`/`four wide` de antes ya no existen.
- **`ui grid` lleva margen negativo** (`plugins/fomantic-piecesphp/components/grid.css:27`, `-0.71428571rem`; más en
  pantallas anchas, `:30-35`) para compensar el relleno de sus columnas: lo que sigue a un grid empieza justo donde acaba
  su texto. La cabecera deja detrás un `ui hidden divider` (`page-header.php:77`), el patrón del tema, no CSS (`#1246`).
- **Fomantic no alinea por ancho de pantalla** (no hay «mobile left aligned»), y `middle aligned` pone las columnas en
  `flex-direction: column`, que estira los botones a todo el ancho. Por eso la cabecera es `bottom aligned` y sin CSS
  propio de apilado.
- **El lenguaje de marcado del panel (ADR 0069)**: componer con las piezas; la raíz de cada vista conserva
  `module-view-container` y su clase propia, y las clases que nombran una zona se quedan aunque no pinten (JBW conservó
  `routes-search`, `backup-tables`… y todos los `data-*`). Las vistas principales, sin migas (`design.md` §2.3 del prototipo).
- **Los dos PUENTES de la fase (1)** (R1 y R2, `#2119`, sobre `.topbar-switches` y `.container-sidebar`) salieron con
  el armazón del `ui shell` (`f77f0298b`): `_content-screens.scss` ya no los tiene. El de `ui primary` SALIÓ en JBX: desde
  `a506068a` el panel y el acceso cargan el tema nuevo (`statics/plugins/fomantic-piecesphp/`, biblioteca
  `fomantic-piecesphp` de `assets.php`, traído con `bin/traer-tema`, que no viaja; su origen en `ORIGEN.json`), y
  `containers.php` le publica `--accent` desde `main_brand_color` (desde JCP; antes, un puente en `ui-pcs.scss`). **Desde JEY**
  (`3fa39429`, `8e59d83e`, `662ad7f9`) se trae ENTERO (con `components/`: 224 archivos, 17 MB), se carga con `import_fomantic()`
  en todo el framework, también la zona pública, e `import_semantic()` (`statics/plugins/semantic/`) queda en desuso para los
  clones hasta la `11.0.0`. **`section-nav`** (`panel/built-in/content/section-nav.php`, JFE `c57b3d1c`): la navegación fija por secciones; la usan «Correos del sitio» y el manual; JS `contentSectionNav()` en `admin-area/js/main.js`, CSS en `admin_app_base.scss`. **Trampas (JFL, `7ede3c6b`)**: fijada es `position: fixed` y va después de la barra superior; con el `z-index` 20 del `ui sticky` (el de `header.bar`) tapaba los resultados de Ctrl K, que viven DENTRO del contexto de apilamiento de la barra: por eso lleva `z-index: auto` (`admin_app_base.scss`); el desplazamiento se mide desde el BORDE INFERIOR de la barra (`getBoundingClientRect().bottom`), no desde su alto, porque la franja de suplantación la baja 36 px; desde 992 px el menú tiene `max-height: calc(100vh - var(--section-nav-offset))` con desplazamiento propio, y `--section-nav-offset` lo publica el JS (no se actualiza el del sticky al redimensionar: H214 b). El tema no tiene variable de capas. **Trampa de la dirección (H420, JMO `0f3e5bd4`)**: el panel lleva `<base href="<?= escape_html(baseurl()); ?>">` (`panel/layout/header.php:17`), así que un `#ancla` relativo (en un `href` o en `history.replaceState(…, '#' + id)`) se resuelve contra la RAÍZ del sitio, no contra la página: tras el clic queda `…/src/#ancla` y recargar lleva al sitio público. Un ancla se escribe siempre con la dirección de la página delante. **`import_fomantic_components([...])`** carga componentes sueltos con lo que su uso normal necesita, leído de `dependencias.json` del tema (H208, JFB, `77004625`): base `tokens.css` + `base-ui.css` (nunca `reset` ni `site`), el `cargar` de cada nombre, los opcionales solo pedidos por nombre, jQuery solo si hay JS; con `import_fomantic()` en la página no añade nada; las pruebas cambian el mapa con `set_config('fomantic_components_map', …)`. **Trampas**: escala con el `font-size` del `html` de la página (el tema mide en `rem`); `tokens.css` declara `color-scheme` en `:root`; **traer el tema con CSS nuevo deja rancio el censo de SCSS**: `bin/artefactos` antes de verificar (`#2479` H7). **Trampas**:
  una página que cargue `semantic` y `fomantic-piecesphp` rompe; `--accent-2` del tema no se deriva del color de
  marca; la fuente del panel la pone el tema (`--font-body`; desde la 0.17.1, Atkinson Hyperlegible Next, y Poppins y
  Public Sans salieron del framework).
- **En el tema un botón no tiene margen propio**: dos seguidos se separan con un espacio en el marcado (`RowActions::cell()`
  los une con `' '`, `RowActions.php:167-168`, `640b6ef0e`) o dentro de `ui spaced buttons` (`page-header.php:67`).
  `brand-color` ya no existe (§0).
- **La ventana no toca `genericFormHandler`**: le pasa `ignoreRedirection` e `ignoreReload` (`genericFormHandler.js:315-320`;
  sin ellos redirige o recarga a los 1.500 ms, `:558-572`) y en su `onSuccess` cierra y recarga las tablas con
  `$.fn.dataTable.tables({api:true}).ajax.reload(null, false)`. `form.reset()` no restaura un oculto cambiado con `.val()`:
  la pieza guarda su valor inicial (`#1268`).
- **Los atributos de las piezas pasan por `RowActions::attributes()`**, la única implementación del filtro (nombre limpio,
  ningún `on…`, valor escapado): el JS de un módulo sigue encontrando sus marcas (`save`, `add-translation`,
  `delete-publication-button`).
- **Las migas se pasan CRUDAS**: `page-header.php` las escapa al pintarlas, y `get_breadcrumbs()` (`AppHelpers.php:3262`)
  también desde `bbeb43e11`. Escaparlas antes las escapa dos veces (`escape_html()` no evita el doble escapado). La
  edición de publicaciones pasa «Editar: <título>» tal cual (`PublicationsController.php:266` y `:285-292`).
- **Pestañas que se deslizan a menos de 768 px**: las pinta así el tema (`ui secondary pointing menu`;
  lo recuerda `admin_app_base.scss:467-468`); `content-tabs` quedó como gancho sin estilo (`60666222e`).
- **El `net::ERR_ABORTED` al editar una imagen con recortador es de Cropper.js y es inofensivo**: sin
  `checkOrientation: false` (no lo ponen ni `ContentImageEditor.js:102` ni `SimpleCropperAdapter.js`) pide la imagen por XHR
  para leer la orientación EXIF y aborta si no es JPEG. No se apaga: con fotos de móvil en JPEG, esa lectura es la que las endereza (`#1248`).
- **Una clave de traducción ES el texto español**: dentro de un grupo, «Inicio» como cabecera de columna se traduce igual
  que «Inicio» de las migas («Home»). Un texto que ya existe con otro sentido pide otra redacción (`#1244`).

## Patrones nacidos en el banco de correos (JEU, 2026-11-05)

- **Navegación fija de una página larga**: `ui vertical menu` dentro de `ui sticky` del tema a 992 px o más; por debajo, un
  desplegable en una columna con `position: sticky` (el `ui sticky` no sigue a la columna cuando la rejilla se apila); `scroll-margin`
  para que el ancla no quede bajo la barra. Ya es la pieza `section-nav.php` (JFE, `c57b3d1c`; §9, trampas): la usan
  `MailCatalog/Views/list.php` y el manual.
- **La barra superior del panel es `panel/layout/header-bar.php`** (JMP `05a185d3`), que `header.php` pinta con `render()` y que reutiliza la vista previa de Imágenes de marca: un cambio en la barra va ahí, no en `header.php`. La vista previa (ocho sitios × dos modos) usa los parciales reales de cada sitio en iframes `srcdoc` (pieza común: `SettingsController::themePreviewDocument()`, `Settings/Statics/js/theme-preview.js` y `theme-preview.scss`); la pestaña del navegador es imitación. El tema 0.21.0 trae `data-theme` por contenedor: candidato a sustituir los iframes.
- **Una muestra en claro y en oscuro a la vez** («Estilo del panel», JMN `6c7192f3`, JMO `58d6c9bf`): dos `<iframe srcdoc>` con las mismas hojas de la página y `data-theme` en su `<html>`; los cambios se aplican por `contentDocument`; ancho interior 1024 escalado por JS si la columna da una escala ≥ 0,40 y 320 si no. El modo por contenedor del tema, si llega, puede sustituirlo (el agente del tema lo mide).
- **Vista previa de un correo**: `<iframe srcdoc sandbox="allow-same-origin">` sin `allow-scripts`, con el alto de su contenido:
  nunca una barra vertical propia (criterio del PO, 2026-10-31). Pintar un correo a mitad de página borra los assets globales (H89):
  `MailCatalog::preview()` guarda y repone las claves de la página.
- **El «⋯» de las acciones de fila lo inicia y lo coloca `contentRowActionsMenus()`** (`src/statics/admin-area/js/main.js`, JEV,
  `f1cd5fbc`): al ponerse `active`, el `.menu` sale con `position: fixed` junto a su botón (hacia arriba si abajo no cabe); se
  recoloca al desplazar y se cierra si su botón deja de verse. **La barra vertical la ponía `div.dt-layout-cell.dt-layout-full`**
  (el `overflow-x` de DataTables), no solo `.container-standard-table`; no se arregla con `overflow: visible`, que quita el
  desplazamiento horizontal. Límites: dentro de una `ui modal` (`will-change: transform`) `fixed` no es relativo a la ventana;
  sin `max-height` si no cabe ni arriba ni abajo. La medida: `bin/tools/navegador/mide-acciones-fila.js` con `bin/navegador
  --mide` (abre el «⋯» de la última fila); hoy solo Organizaciones pinta un «⋯» (4 acciones).

## Lo que manda al revisar: NUESTRO PANEL (P300, 2026-11-09)

Hasta el 2026-11-09 mandaba «la guía del tema > sus escaparates > el prototipo» (fase de rediseño). **Desde P300 manda el
panel implementado**, y el tema se compara contra él:

- **Ningún agente cambia el panel para parecerse a un escaparate.** Los escaparates de PiecesPHP
  (`Fomantic-UI/examples/catalogo/paginas/escaparate-piecesphp-*.html`) los pone al día el agente del tema replicando el
  panel, y pueden ir por detrás. **Lo que va por detrás se ve** (H220, JNZ, `04965c78`): `files/dev/escaparates.json`
  registra qué escaparate replica cada vista del panel (por nombre de ruta; el nombre es el de su fuente en
  `examples/catalogo/escaparates/`, y la página `paginas/escaparate-<nombre>.html` la arma el tema con su marco), sus
  fuentes de vista y la huella de esas fuentes en el commit en que se concilió; y la comprobación 72 de
  `verify-integrity` **avisa sin fallar** de las vistas desfasadas (fuentes cambiadas tras conciliarse), las sin
  conciliar y las que no tienen escaparate, con la cobertura N/M. Una ruta con pestañas lleva una lista de escaparates,
  uno por pestaña. **Falla** solo si el registro se pudre (una ruta que no existe o que el registro no puede nombrar
  —sin GET, sin sesión, con `statics`—, una fuente que no está, una huella que no es la de sus fuentes en el commit
  conciliado o una fuente que no existía en él, un commit que no tiene 40 caracteres, una lista de escaparates vacía o
  mala). El universo: rutas con GET y sesión, sin `statics`, bajo `adminPath()` (como la 61), menos `no_es_vista`; las
  de un módulo apagado no aplican. **Al conciliar una vista** se ponen su commit entero y la huella de sus fuentes en
  ese commit; **al añadirle una fuente** a una ya conciliada, se recalcula la huella o se pone `null` con el commit.
  **La ronda que etiqueta lleva al agente del tema las desfasadas y las sin escaparate.** El 24 (JOA, `86c8a49f`): 33/91,
  0 desfasadas, 25 sin conciliar, 58 sin escaparate.
- **La excepción son los errores evidentes del panel** (texto ilegible, contraste roto, algo desalineado o cortado, y lo
  que el prototipo pedía y no se implementó, como la insignia «Activa» del 2FA en el menú de usuario): no se copian y se
  corrigen aquí. Lo que el escaparate tenga mejor por gusto es una **propuesta**: decide el PO.
- **El patrón del tema sigue mandando sobre CÓMO se compone** (ADR 0069; un defecto propio se sustituye por el tema, §6):
  un botón destructivo es `ui basic negative button`, no un rojo sólido (el texto negro sobre `#f04438` es del tema y a
  propósito, por contraste AA; el `DESIGN.md` del tema admite también `ui negative button`, pero sus patrones usan el
  básico, y ese es el nuestro); cancelar o neutro, `ui basic button`; `confirmAction(…, 'red')` ya pinta el básico negativo
  (JFM, `8f5c22c1`).
- **Un desplegable de formulario lo pinta el tema entero**: la vieja «sobreescritura de formulario fomantic» de
  `admin_app_base.scss` (texto en `position: absolute`, `flex` en los múltiples) metía el texto bajo la flecha y dejaba una
  línea vacía en los múltiples; salió en JFP (`e39e8adf`). Un `<select class="ui dropdown">` que nadie inicia con
  `.dropdown()` sale nativo (el salto de «Correos del sitio» lo era); al iniciarlo, el envoltorio del tema no copia el
  `aria-label` del `select`: hay que copiarlo (H224).
- **Un desplegable con `allowAdditions` NO abre el menú con un clic si no le quedan opciones libres, y no enseña «Añadir…»**:
  es lo de fábrica del tema (`hideAdditions: true`, `components/dropdown.js:4333`; el menú solo se abre con ítems o mensaje,
  `:3846-3848`; el `.addition` se queda oculto con la primera letra, `:3164`). Su promesa, en un censo funcional: escribir y Enter
  añade la etiqueta, la «x» la quita y guardar la conserva. Vale para todos (SEO, perfil, organizaciones, ubicaciones,
  aprobaciones). Lo midió JOU (`#3321`): el FALSO de JOT era la expectativa del censo, no la pantalla.
- **Cada `bin/traer-tema` lleva capturas antes y después, a 1440 Y a 390** (la de JFO fue solo a 1440 y dejó pasar una
  regresión de móvil en la cabecera de página), de la hoja de diseño (etiquetas de estado, piezas) y de las
  pantallas que cambian: el punto de las etiquetas de estado partido en celdas estrechas entró con una traída y nadie lo
  vio. El tema compila en vivo: lo que se verifica es lo de `ORIGEN.json`, con `sin_commitear` 0.
- **El repositorio del tema avanza solo, y su compilado NO se versiona** (`dist-temas/` está en su `.gitignore:6`, medido el 2026-11-27): un
  `git log <etiqueta>..HEAD -- dist-temas/piecesphp` sale vacío siempre y no prueba nada. Antes de traer se comprueba
  `dist-temas/piecesphp/VERSION.json` (versión, `commit` de la etiqueta, `sinCommitear` false), el sha1 de
  `semantic.min.css` que da el agente del tema y `git status --short -- src dist-temas/piecesphp` vacío (lo que cuenta
  `sin_commitear`, `bin/traer-tema:181`); el resto de su árbol (`examples/`) no importa. `ORIGEN.json` registra el HEAD y
  `--check` avisa de que `VERSION.json` es de otro commit (esperado; JIS, `#2784`). La cuenta de archivos de `ORIGEN.json` es
  la del compilado más el `LICENSE.md` de la raíz del tema (`bin/traer-tema:60`), **menos los `*.rtl.*`**: los archivos de
  derecha a izquierda no se traen (P440 b, 2026-12-01; H571), porque nadie los carga (`import_fomantic_components()` no
  admite nombres con punto, `AppHelpers.php:2119`) y pesaban unos 16 MB en cada clon (16 196 734 bytes, `du -cb`). Un clon que los necesite, los pide.

## El sitio público por marcas (ADR 0084, JNB-JNC, 2026-11-20)

- **Qué es**: el sitio público de un proyecto desde cualquier diseño web, en `src/app/classes/PiecesPHP/PublicSite/`. Se
  activa con `$config['public_site']`. Referencia: `source-docs/.../new-features/sitio-publico.md`; recorrido:
  `adaptar-plantillas.md`.
- **El kit del diseñador** (`PublicSite/kit/`): el CÓDIGO (`pcs/`, `CHECK.html`, `package-map.json`, `example/`) es del
  coder; el CONTENIDO (`AGENTS.md`, `CLAUDE.md`, `GUIDE.html`, `skills/`, `subagents/`, `cursor-rules/`) es documentación del
  arquitecto.
- **Trampas que ya mordieron**:
  - el texto del kit que va fuera de la lista blanca (`GUIDE.html`) no puede llevar ninguno de los 20 términos del rastro
    de `bin/entregar-al-cliente` («subagente», «arquitecto», «coder», `AGENTS.md`…): el export falla;
  - los orígenes del kit van con nombres neutros (`agent-settings/`, `subagents/`): el detector de atribución del hook
    pre-commit rechaza la forma sin punto del nombre de la herramienta; el destino con punto (`.claude/…`) pasa;
  - el kit no nombra la herramienta en prosa (`menciones_ia.py` lo cuenta como atribución);
  - las páginas del sitio llevan el `<base>` del framework (sin él, las interiores no cargan sus estáticos; JNB solo
    había medido presencia, no carga): toda medida de este motor comprueba CARGA en una página interior;
  - **Tres órdenes y dos guiones generados** (ADR 0099, precisión a la §7): `public-site-update` recibe (abre el zip, importa y DESPUÉS
    rehace `files/design/adaptado/`; ese orden no se invierte), `public-site-export` con `committed=yes` entrega y
    `public-site-project-files` escribe `bin/public-site-compile`, `bin/public-site-package` y `files/design/LEEME.md`. El
    framework NO trae esos dos guiones: chocarían con los de cada clon al actualizar;
  - **Publicar sin guiones** (ADR 0110, JWN): `SitePublisher` (la pasada), `PublishInbox` (una carpeta de entrada), `PublishState` (la de
    estado), `PublishSettings` y `ServerPaths` (quita las rutas del servidor de los textos); el panel, en `PublicSite/Panel/`. **Invariantes**:
    toda operación en una carpeta de otros va dentro de `enter()`/`leave()` y con rutas relativas; nada se abre sin comparar lo abierto con lo
    mirado; lo recibido se copia, nunca se mueve; la web no toca `sftp`; una ficha o una petición solo valen en `inbox`. Un texto que la tarea deja para el panel es un
    `PublishNotice` (un código y sus datos, que se traduce al enseñarlo), nunca una frase; `signature`, en `history.json`, es la huella del sitio
    publicado, y con ella se sabe cuál es «Publicada ahora». `current.json` se escribe
    ANTES de abrir: si una pasada lo encuentra en `checking`, la anterior murió comprobando y ese elemento se rechaza. Lo que no sea de la cola se
    dice en `notes`: con la línea del programador, nadie lee la salida. Una carpeta «no servida» solo por un `.htaccess` no vale para lo que sube
    un tercero.
  - `public-site-export` sale de una carpeta (`from=`), de un sitio importado o, si `site=` nombra uno no importado, del ejemplo del kit; hacia
    `files/design/` escribe solo el sitio, y fuera del proyecto falla sin `files/design/PROJECT.md` (o el de
    `project-file=`) con «## Pendientes conocidos» (JOB, `a5c26f08`, `ac03c74a`).
  - `CHECK` y la importación (`SiteLint.php`, réplica por texto del de un proyecto, JTJ `b510254a1`) dan el MISMO veredicto
    con el mismo texto (paridad en `UnitTest-PublicSiteKit` l11 y `UnitTest-PublicSiteLint` §6): lo que finge
    (`lintFakes`), las URL ajenas (`knownHosts`), la ruta disfrazada (ERROR en las dos), las referencias rotas o con otras
    mayúsculas (ERROR; `href="/"` y `href="./"` también, H697), los archivos prohibidos (el suelo va en su propia
    expresión: una regla de `rules.json` mal escrita da «prohibido», no «permitido»; l8b) y las imágenes de más de 300 KB;
    tocar uno sin el otro rompe la paridad. Y los bloques copiados (JOC, `8b0e6f3b`, `a6981542`). `parseHtml` de `check.js` busca el cierre de un
    bloque RAW sin desplazar índices (JOD, `c29d5f7a`: antes, una «İ» se tragaba lo que seguía).
  - La vista previa: `?pcs-vacio=<recurso>` da cero filas (`items: []` también, pero nada lo genera y la exportación
    regenera `data/`); `ResourceContract::estimated()` (lector vacío)
    y el aviso `public-site-estimated-resources` (JOD, `546fc64c`). El salto de comentarios de `.css`/`.js` no es un
    analizador de JS: una expresión regular tras `)` o tras `return` se toma por división.
- **Lo global llega por defecto** (H488, JOF `b3246749`, `ccb6d522`): `PublicSite::GLOBALS` (seo, favicon, theme,
  loader, scripts, fonts) se aplica AL SERVIR (`SiteRenderer::headFragment`, `bodyStartFragment`, `bodyEndFragment`,
  `htmlAttributes`, `designerHead`), no al compilar: las exclusiones no entran en la huella y cambiarlas no recompila.
  `excludeGlobals()`/`useShared()` son estado ESTÁTICO del proceso, para todo el sitio, y validan todos los nombres antes
  de aplicar ninguno; se llaman al arrancar (el `routes()` del módulo o la sección del clon de `config/routes.php`).
  Lo del `<head>` del diseñador (y su JSON-LD) que el framework sustituye lo clasifica `designerHeadKind()`; su
  `data-theme` y sus `data-loader-*` los quita `Compiler::finishPage` y los decide `htmlAttributes()`. Un nombre mal
  escrito en `excludeGlobals()` lanza al arrancar: tumba todas las peticiones. Subir `PublicSite::ENGINE_VERSION`
  recompila solo, en la primera visita, todo sitio ya importado: su salida cambia, y eso es un CAMBIO INCOMPATIBLE en
  el CHANGELOG. `pcsphp-loader.css` es compilado (`.gitignore` ignora `src/statics/core/css/*`) y la distribución sale
  de `git archive`: no viaja; el clon compila.
- **Una regla, tres sitios**: `pcs/rules.json` es la única fuente de marcas y atributos para el servidor, `CHECK` y la
  vista previa; la lista blanca de URL vive en `MarkRegistry::safeUrl`, `check.js` y `pcs.js`, con su prueba de paridad.
  Igual dónde puede ir un `{{campo}}` dentro del molde (la tabla de `sitio-publico.md`, «Dentro de una `<template>`»):
  el compilador, `check.js` y `pcs.js` rechazan lo mismo, con paridad en `UnitTest-PublicSiteKit`; un cambio en uno va
  en los tres, y el compilador falla cerrado: lo que no sea texto ni valor de atributo deja la lista vacía.
- **El contrato del proyecto y las listas por atributo** (H643 lotes 1 y 3, JTI, 2026-12-16; fusión de lo de un proyecto, A38
  rondas 1 y 2, ADR 0099): `MarkRules::rules()` une las reglas del kit y las de las marcas del proyecto (`register()` con
  regla y script); `SiteContract` lo comprueba la importación y `check.js` con los MISMOS mensajes (suite de paridad
  `public-site/contract`); `SiteLists` sirve las dos rutas públicas (solo con sitio activo). Formato 2 y motor 10.
  Trampas: (1) un paquete de formato 1 CON `pcs.json` falla sobre un sitio instalado (el instalado guarda el formato
  vigente; `SiteImporter::contractDifferences`); (2) el paginador es un closure: su llamada `($this->paginator)(...)`
  cuenta como dinámica en el mapa del código (no se puede anotar), igual que la del proveedor; (3) la lista no se filtra
  por categoría: un recurso por categoría; (4) `pcs-lists.js` no entra todavía en la paridad m1/m6 de `pcs.js`.
- **La ficha de un recurso** (H643 lote 4a, JTL, 2026-12-16, `d7db5c097`…`506d46fcb`; ADR 0099 §6 y §11): la meta
  `pcs-record` + `data-pcs-record` con el molde de las listas; el índice derivado `app/view/<sitio>/records.json`
  (`PublicSite::recordPagesIn()`, entra en la huella); `PublicSite::hasRecordPage()` y `renderRecord()` (null = la vista
  del módulo); el registro en `MarkContext::$record = ['resource' => …, 'row' => fila limpia]`, nunca en un estático;
  `TYPE_HTML` sale crudo SOLO por `{{!campo}}`, que el compilador pone únicamente como único contenido de un elemento
  (T9) y nunca en las filas de lista (M1: la ruta anónima de listas no lleva el HTML). Formato 3, motor 11. Trampas: (1) la
  URL de la ficha es la del módulo (P518: que la ponga el diseño toca las rutas, núcleo); (2) la fila de la lista y la de
  la ficha salen de la misma función (`ResourceRegistry::publicationRow()`; la ficha, con `publicationItem()`, sin
  consultar): una consulta por fila en la ruta anónima no entra; (3) `renderRecord()` va DENTRO de lo que comprueba la
  visibilidad (`$allowShow` de `singleView`); (4) los textos T1-T17 son idénticos en PHP y `check.js` (paridad en
  `public-site/kit`); (5) una ficha con problemas de compilación se sirve con la vista del módulo y lo avisa UNA vez en el
  registro único de errores (`PublicSite::logUnique()`, JTM `400c3e1e8`; la firma lleva la traza: cuenta una por cada
  línea que llama a `renderRecord()`).

- **Las marcas por atributo** (JWJ, 2026-12-30, `eceec1796`, `d61363915`): `data-pcs-link|form|image|text` se traducen a su `<pcs-…>`
  ANTES de compilar (`Compiler::translateAttributeMarks()`, y su gemela en `check.js` y `pcs.js`): una sola implementación. Las
  reglas, en la clave `attribute` de cada marca y la sección `attributeMarks` de `rules.json`. Trampas: (1) lo que se comprueba solo
  en la forma nueva (`$written`) no puede cambiar un sitio ya importado; (2) un `data-pcs-*` nuevo del motor se añade a
  `attributeMarks.engine`, o el diseño recibirá «no conozco el atributo»; (3) el analizador de PHP quita un `<form>` dentro de otro
  sin decirlo: se mira en el texto (`SiteLint::nestedForms()`).
- **Las páginas en carpetas** (JWJ, `44d3fc4c5`, `e07bdd7e8`): el nombre de la página lleva `/`; en la ruta y en la caché, `--`. En un
  paquete cuelgan de `site/pages/` y en el sitio instalado de `pages/`: por eso `PublicSite::pageFiles($carpeta, $packaged)` pide
  cuál es. Las rutas relativas se llevan a `site/` antes de todo (`Compiler::fromSite()`), y lo demás solo conoce esa forma.
  `takenPaths()` se llama en CADA petición con el sitio activo: `head` descarta casi todas las rutas sin analizar el patrón (100
  páginas contra 430 rutas, 0,81 ms). Una ruta con marcadores solo cuenta si va DELANTE de las páginas, que es cuando FastRoute
  lanza; el orden sale de `PublicSite::markPagesPosition()`, que tiene que ser lo primero de `PublicAreaController::routes()`.
- **El buscador de todo el sitio** (JWL, 2026-12-30, `48a5db44b`, `fc2aa7617`; ADR 0109): `SiteSearch` (fuentes y orden) y
  `SiteSearchIndex` (el índice de las páginas, datos en la caché del sitio). Trampas: (1) nada de lo que va dentro de una marca del
  proyecto entra en el índice, tampoco si es una del kit que el proyecto sustituyó (`MarkRegistry::changed()`); (2) las páginas
  ocultas se quitan ANTES de calcular títulos y nombres, o el tiempo y la coletilla las delatan; (3) a cada fuente se le piden siempre
  `WINDOW` filas: con una ventana que crece, «Cargar más» repite o salta; (4) `isListed()` corre solo en la ruta de datos; (5) el
  fallo de una fuente se anota SIN su texto, que puede llevar lo que buscó el visitante; (6) `MAX_TITLE_ENDINGS` es un tope de
  memoria: quitarlo para probarlo colgó un equipo (contexto 21, «Provocar un tope»).
- **Lo que la dirección pide a una lista, pintado por el servidor** (`fa44ae6c8`, `317416ba1`): operaciones `list-value`, `list-choice` y
  `filter-options-chosen` de `CompiledView`; `LISTING` lleva seis argumentos (el quinto, el molde de `data-pcs-initial`). Atributos
  del motor: `data-pcs-default` (lo que traía el diseño, para que el JavaScript lo reponga) y `data-pcs-hidden` («Cargar más» que
  ocultó el servidor: solo esos los enseña `pcs-lists.js`). Sin parámetros en la dirección, el HTML no cambia.
- **Lo que una lista dice y recuerda** (`1d3e315b2`, motor 18): la operación `list-texts` escribe en el molde `data-pcs-texts`, los textos de
  `SiteLists::announcements()` en el idioma de la página; `pcs-lists.js` los dice en `[data-pcs-status]`, una región viva que crea él. Las filas
  cargadas van en `history.state.pcsLists` y solo se reponen con una navegación `back_forward`. **`HIDDEN_STYLE` (`;display:none!important`) vive
  en tres sitios que tienen que coincidir**: `MarkRules`, `pcs.js` y `pcs-lists.js`, que lo quita comparando el final del `style`.
- **La canónica de una página del sitio la pone `PublicSite::declareURL()`** con `MetaTags::setURL()`, y cede si alguien puso ya la suya.
- **Quién más puede escribir en las carpetas de publicar, lo mira solo la tarea** (`PublishSettings::otherWriters()`): el resultado depende del
  grupo del proceso, y la web corre con otro. La bandeja admite el grupo que ya puede escribir en ella (`tmp` es 2770 de la web, de fábrica).
- **`contact-form.js` lo usan el kit y la página de contacto del framework**: el token se pide sin pantalla de carga, y quien envía antes de
  tenerlo espera (`waitForCaptcha()`); con dos formularios en la página, solo se reanuda el que se envió.
- **`PublicationsController::_all(…, withItemHTML: false)`** no pinta la vista de cada fila: para quien solo lee `elements()`.

## Un formulario con mapa (`MapBoxAdapter`)

- **El centro por omisión no es una ubicación.** Con `configurateWhitForm(controles, { fillEmptyCoordinates: false }, …)` o, solo en los formularios que monta `locations-config.js`, el atributo `data-keep-empty` en el campo, un formulario sin coordenadas las deja vacías hasta que la persona mueve el marcador, busca, elige ciudad o las escribe. Por omisión sigue en `true`, como antes. Un formulario nuevo lo pone en `false`.
- Latitud y longitud van juntas: con una sola, se vacían las dos.
- **`stopFollowing()` apaga «Mi ubicación»**: el control de MapBox mueve el marcador en cada lectura, así que todo lo que coloca la posición a mano (arrastrar, doble clic, buscar, elegir ciudad, escribirla) lo llama. Un camino nuevo que la coloque, también.
- **El buscador del mapa repite lo elegido**: su «change» y su lista de sugerencias vuelven a lanzar el resultado al salir del campo o con Tab. El adaptador corta el «change» del navegador (`isTrusted`) y, al arrastrar o hacer doble clic, vacía la lista y saca el foco. Quien coloque la posición por otro camino con el buscador a medias, igual. Se apoya en piezas internas del geocodificador 2.3.0: al subirlo, el recorrido `ubicacion-pais-ciudad` dice si siguen valiendo.
- **Una búsqueda que lanza el código (elegir País, Departamento o Ciudad) no abre la lista de sugerencias, y su respuesta se descarta** si la persona colocó la posición mientras tanto o se lanzó otra. Un camino nuevo que coloque la posición tiene que anularla igual que los demás.
- `data-required-message` en el campo oculto es el aviso que sale junto al mapa si falta la posición: solo en el formulario de Localidades (`locations-forms.js`).
- **El formulario no espera al mapa**: se enlaza siempre, y el cargador se quita aunque la clave o el mapa fallen.
- El adaptador pone `type="button"` a los botones del mapa que nacen sin tipo: si no, Enter en un campo pulsaría la × del buscador.
