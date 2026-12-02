/*!
 * Fomantic (fork): paquetes de idioma de los módulos (D99, D155).
 *
 * Carga: semantic.js, este archivo y los paquetes que se quieran (en.js, es.js, fr.js), antes de iniciar los módulos.
 *   <script src="semantic.min.js"></script>
 *   <script src="i18n/fomantic-i18n.js"></script>
 *   <script src="i18n/es.js"></script>
 * El paquete cuyo idioma coincide con el `lang` de <html> (es-CO cuenta como es) se aplica solo al cargarse. Para cambiar
 * de idioma: FomanticI18n.use('fr'). Un paquete solo cambia los ajustes por defecto ($.fn.<módulo>.settings): afecta a los
 * módulos que se inicien después; un módulo ya iniciado conserva sus textos hasta que se vuelva a iniciar. Lo que se pase
 * al iniciar un módulo (`$('.ui.calendar').calendar({ text: … })`) sigue mandando.
 *
 * Cambiar o añadir textos sin tocar el fork: FomanticI18n.extend('es', { dropdown: { message: { noResults: 'Nada' } } })
 * mezcla esas claves en el paquete de ese idioma (lo crea si no existe) y, si es el idioma en uso, las aplica ya. Lo extendido
 * manda sobre el paquete del fork aunque este se cargue después, y se conserva al volver a ese idioma con use().
 * Los textos se aplican como copias: un objeto propio asignado a un ajuste ($.fn.form.settings.prompt = misMensajes) no se
 * modifica; tras use() o extend() el ajuste apunta a una copia con los textos del paquete encima. Para que tus textos
 * manden, pásalos con extend() del idioma en uso (o al iniciar el módulo).
 */
(function ($, window, document) {
    'use strict';

    var packs = {};
    // Lo que el proyecto extiende, aparte: se mezcla encima del paquete del fork al registrarlo y al aplicarlo
    var extensions = {};
    var current = null;
    var wanted = function () {
        return (document.documentElement.getAttribute('lang') || '').toLowerCase();
    };
    var matches = function (lang, target) {
        return target === lang || target.split('-')[0] === lang;
    };
    var api = {
        // Registra un paquete; si es el idioma de la página y aún no se ha elegido otro, lo aplica
        add: function (lang, pack) {
            packs[lang.toLowerCase()] = pack;
            if (current !== null && matches(lang.toLowerCase(), current)) {
                api.use(current);
            }
            if (current === null && wanted() && matches(lang.toLowerCase(), wanted())) {
                api.use(lang);
            }

            return api;
        },
        // Aplica un paquete registrado (con o sin región: es-CO usa es si no hay es-CO)
        use: function (lang) {
            lang = String(lang || '').toLowerCase();
            var base = packs[lang] ? lang : lang.split('-')[0];
            var pack = packs[base];
            if (!pack && !extensions[base] && !extensions[lang]) {
                return false;
            }
            // El paquete y, encima, lo extendido para el idioma y para la región (es y después es-co)
            pack = $.extend(true, {}, pack || {}, extensions[base] || {}, base !== lang ? extensions[lang] || {} : {});
            // Cada ajuste de primer nivel (text, prompt, message…) pasa a ser una copia mezclada, nunca se escribe dentro del
            // objeto que hubiera: un proyecto que asignó el suyo por referencia ($.fn.form.settings.prompt = misMensajes)
            // lo conserva intacto (lo encontró PiecesPHP, 2026-12-01)
            $.each(pack, function (module, values) {
                var settings = $.fn[module] && $.fn[module].settings;
                if (!settings) {
                    return;
                }
                $.each(values, function (key, value) {
                    if ($.isPlainObject(value)) {
                        settings[key] = $.extend(true, {}, $.isPlainObject(settings[key]) ? settings[key] : {}, value);
                    } else if (Array.isArray(value)) {
                        settings[key] = $.extend(true, [], value);
                    } else {
                        settings[key] = value;
                    }
                });
            });
            current = lang;

            return true;
        },
        // Cambia o añade textos de un idioma sin redefinir el paquete entero
        extend: function (lang, pack) {
            lang = String(lang || '').toLowerCase();
            extensions[lang] = $.extend(true, extensions[lang] || {}, pack);
            if (current !== null && matches(lang, current)) {
                api.use(current);
            } else if (current === null && wanted() && matches(lang, wanted()) && packs[lang.split('-')[0]]) {
                api.use(wanted());
            }

            return api;
        },
        lang: function () {
            return current;
        },
        available: function () {
            return Object.keys(packs);
        },
    };
    window.FomanticI18n = api;
})(jQuery, window, document);
