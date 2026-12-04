/* global document, window */
/**
 * Hide the SAG ERP token after an explicit administrator POST reveal.
 * The secret is not retrieved over AJAX and is never exposed in a GET response.
 */
(function () {
    'use strict';
    function init() {
        var input = document.getElementById('pya-sag-stored-token');
        var show = document.getElementById('pya-sag-token-show');
        var hide = document.getElementById('pya-sag-token-hide');
        var status = document.getElementById('pya-sag-token-status');
        if (!input || !show || !hide || !status) {
            return;
        }
        var timeout = null;
        function conceal() {
            if (timeout !== null) {
                window.clearTimeout(timeout);
                timeout = null;
            }
            input.type = 'password';
            input.value = '';
            show.hidden = false;
            hide.hidden = true;
            status.textContent = 'Token oculto. Pulsa Mostrar token guardado para consultarlo de nuevo.';
        }
        hide.addEventListener('click', conceal);
        document.addEventListener('visibilitychange', function () {
            if (document.hidden) {
                conceal();
            }
        });
        window.addEventListener('pagehide', conceal);
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                conceal();
            }
        });
        if (input.value) {
            timeout = window.setTimeout(conceal, 20000);
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
