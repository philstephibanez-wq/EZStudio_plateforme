/* EZS.copy — copie presse-papiers partagée (jQuery).
 * Usage : EZS.copyText(text, $status) ou data-attribute :
 *   <button data-ezs-copy="#mon-textarea" data-ezs-copy-status="#mon-status">Copier</button>
 * Fonctionne en HTTPS (navigator.clipboard) comme en HTTP local (execCommand fallback).
 */
(function ($) {
  'use strict';
  window.EZS = window.EZS || {};

  async function copyText(text, $status) {
    var ok = false;
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        ok = true;
      }
    } catch (e) { ok = false; }
    if (!ok) {
      var tmp = document.createElement('textarea');
      tmp.value = text;
      tmp.style.position = 'fixed';
      tmp.style.opacity = '0';
      document.body.appendChild(tmp);
      tmp.focus();
      tmp.select();
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(tmp);
    }
    if ($status && $status.length) {
      $status.text(ok ? 'Copié' : 'Texte sélectionné. Utilise Ctrl+C.');
    }
    return ok;
  }

  EZS.copyText = function (text, statusEl) {
    return copyText(String(text == null ? '' : text), statusEl ? $(statusEl) : null);
  };

  // Délégation : tout bouton [data-ezs-copy] copie le contenu du sélecteur donné.
  $(document).on('click', '[data-ezs-copy]', function () {
    var $btn = $(this);
    if ($btn.prop('disabled')) return;
    var target = $btn.attr('data-ezs-copy');
    var $ta = target ? $(target) : null;
    var text = $ta && $ta.length ? ($ta.val() || '') : '';
    if (!text) return;
    copyText(text, $btn.attr('data-ezs-copy-status') ? $($btn.attr('data-ezs-copy-status')) : null);
  });
})(jQuery);
