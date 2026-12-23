/* EZStudio shared UI R1 — Bootstrap Modal, jQuery, no polling modal. */
(function (w, $) {
    'use strict';
    const levels = Object.freeze({info:'ℹ',success:'✓',warning:'⚠',error:'✕',confirm:'?'});
    const ui = (w.EZS ||= {}).ui ||= {};
    if (ui.dialog) return;
    let active = null;
    function open(level, title, message, options = {}) {
        if (options.origin !== 'user') return Promise.resolve(false);
        if (active) return Promise.resolve(false);
        if (!$ || !w.bootstrap?.Modal) return Promise.reject(new Error('EZS UI dependencies unavailable'));
        if (document.querySelector('.modal.show, dialog[open]')) return Promise.resolve(false);
        const previous = document.activeElement;
        const $modal = $('<div class="modal ezs-dialog" tabindex="-1" role="dialog" aria-labelledby="ezs-dialog-title" aria-describedby="ezs-dialog-message"></div>');
        const $content = $('<div class="modal-content"></div>').appendTo($('<div class="modal-dialog modal-dialog-centered"></div>').appendTo($modal));
        const $heading = $('<div class="ezs-dialog-heading"></div>').appendTo($content);
        $('<span class="ezs-dialog-icon" aria-hidden="true"></span>').attr('data-level',level).text(levels[level]).appendTo($heading);
        $('<strong id="ezs-dialog-title"></strong>').text(String(title)).appendTo($heading);
        $('<p id="ezs-dialog-message"></p>').text(String(message)).appendTo($content);
        const $actions = $('<div class="ezs-dialog-actions"></div>').appendTo($content);
        const confirmation = level === 'confirm';
        const $cancel = confirmation ? $('<button type="button" class="secondary"></button>').text(String(options.cancelLabel || 'Annuler')).appendTo($actions) : null;
        const $ok = $('<button type="button"></button>').text(confirmation ? 'Confirmer' : 'OK').appendTo($actions);
        if (confirmation && options.destructive) $ok.addClass('ezs-dialog-destructive');
        $modal.appendTo(document.body);
        const modal = new w.bootstrap.Modal($modal[0], {backdrop:'static',keyboard:true,focus:true});
        active = modal;
        return new Promise(resolve => {
            let accepted = false;
            $ok.one('click', () => { accepted = true; modal.hide(); });
            $cancel?.one('click', () => modal.hide());
            $modal.one('shown.bs.modal', () => ($cancel || $ok)[0].focus());
            $modal.one('hidden.bs.modal', () => {
                modal.dispose(); $modal.remove(); active = null;
                if (previous?.isConnected) previous.focus();
                resolve(accepted);
            });
            modal.show();
        });
    }
    ui.dialog = Object.freeze(Object.fromEntries(Object.keys(levels).map(level => [level,(title,message,options) => open(level,title,message,options)])));
    // Declarative confirmation for existing Symfony/Twig forms. Preserve validation and submitter.
    const confirmed = new WeakSet(), pending = new WeakSet();
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches?.('form[data-ezs-confirm]')) return;
        if (confirmed.has(form)) { confirmed.delete(form); return; }
        event.preventDefault();
        if (pending.has(form)) return;
        pending.add(form);
        const submitter = event.submitter;
        try {
            if (!await ui.dialog.confirm('Confirmation', form.dataset.ezsConfirm, {origin:'user', destructive:form.dataset.ezsDestructive === 'true'})) return;
            if (!form.isConnected || (submitter && (!submitter.isConnected || submitter.disabled))) return;
            confirmed.add(form);
            try { form.requestSubmit(submitter || undefined); } finally { confirmed.delete(form); }
        } catch (error) { console.error('EZS confirmation indisponible', error); }
        finally { pending.delete(form); }
    });
    ui.status = Object.freeze({
        set(target,level,message) {
            if (!Object.hasOwn(levels,level) || level === 'confirm') throw new TypeError('Niveau inconnu');
            $(target).each(function(){ if (this.textContent !== String(message) || this.dataset.ezsUiLevel !== level) {
                this.setAttribute('role','status'); this.setAttribute('aria-live','polite');
                this.dataset.ezsUiLevel = level; this.textContent = String(message);
            }});
        },
        clear(target) { $(target).each(function(){ delete this.dataset.ezsUiLevel; this.textContent = ''; }); }
    });
})(window, window.jQuery);
