/* Suivi de la consommation du moteur d'expertise Gemini (compteur local du lab).
   Lit /gemini/quota/status, relaie la télémétrie FIFO (ezs-expertise-monitor)
   et l'alerte de saturation. Aucune saisie manuelle : plus de sonde externe. */
(function () {
    'use strict';
    document.addEventListener('DOMContentLoaded', function () {
        var host = document.querySelector('[data-ezs-quota]');
        if (!host || !host.attachShadow || !window.jQuery) return;
        var $ = window.jQuery;
        var messages = host.querySelector('[data-messages]').dataset;
        var tpl = host.querySelector('template');
        var shadow = host.attachShadow({ mode: 'open' });
        shadow.appendChild(tpl.content.cloneNode(true));
        var root = $(shadow.querySelector('[data-bs-theme]'));
        var panel = root.find('.qpanel');
        var toggle = root.find('[data-toggle]');
        var busy = false;

        var nf = new Intl.NumberFormat('fr', { maximumFractionDigits: 0 });
        function fmt(v) { return typeof v === 'number' ? nf.format(v) : '—'; }

        function render(data) {
            var c = (data && data.consumption) || null;
            var totals = (c && c.totals) || {};
            root.find('[data-kpi="api_calls"]').text(fmt(totals.api_calls));
            root.find('[data-kpi="cache_hits"]').text(fmt(totals.cache_hits));
            root.find('[data-kpi="total_tokens"]').text(fmt(totals.total_tokens));
            root.find('[data-short]').text(fmt(totals.total_tokens) + ' tok');
            var rows = '';
            var byModel = (c && c.by_model) || {};
            Object.keys(byModel).sort().forEach(function (m) {
                var b = byModel[m] || {};
                rows += '<tr><td>' + $('<div>').text(m).html() + '</td><td>' + fmt(b.api_calls) + '</td><td>' + fmt(b.cache_hits) + '</td><td><b>' + fmt(b.total_tokens) + '</b></td></tr>';
            });
            root.find('[data-by-model]').html(rows || '<tr><td colspan="4" style="color:#8fa3b8">' + (messages.unknown || '') + '</td></tr>');
            var warn = false;
            var st = data.statistics;
            var statEl = root.find('[data-statistics]');
            if (st) {
                statEl.text((messages.statistics || '')
                    .replace('%a%', st.attempts).replace('%s%', st.success)
                    .replace('%k%', st.measured).replace('%t%', st.total_tokens === null ? (messages.unknown_usage || '') : nf.format(st.total_tokens)));
                if (st.latest === 'saturated') warn = true;
            } else {
                statEl.text(messages.error || '');
            }
            var alert = warn ? (messages.saturation || '') : '';
            root.find('[data-alert]').text(alert);
            $('[data-ezs-quota-alert]').text(alert).prop('hidden', !warn);
        }

        function refresh() {
            if (busy || document.hidden) return;
            busy = true;
            $.ajax({ url: host.dataset.status, dataType: 'json', cache: false, global: false, timeout: 10000 })
                .done(function (v) {
                    render(v);
                    window.dispatchEvent(new CustomEvent('ezs-expertise-monitor', { detail: Array.isArray(v.active) ? v.active : [] }));
                })
                .fail(function () { root.find('[data-message]').text(messages.error || ''); })
                .always(function () { busy = false; });
        }

        toggle.on('click', function () {
            var hidden = panel.prop('hidden');
            panel.prop('hidden', !hidden);
            toggle.attr('aria-expanded', String(hidden));
            if (hidden) refresh();
        });
        root.find('[data-close]').on('click', function () { panel.prop('hidden', true); });
        setInterval(refresh, 3000);
        refresh();
    });
})();
