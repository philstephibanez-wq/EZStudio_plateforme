/* EZStudio shared component — wide editor modal (Bootstrap Modal + jQuery).
 * Reusable across kernels: any element with [data-ezs-editor] opens
 * data-ezs-editor-url inside an iframe modal.
 *   <button data-ezs-editor data-ezs-editor-url="/sourcing-config"
 *           data-ezs-editor-title="Sourcing R1I">…</button>
 * or JS: EZS.editorModal.open(url, title). */
(function (w, $) {
  if (!w.EZS) w.EZS = {};
  if (w.EZS.editorModal) return;
  let active = null;

  function open(url, title) {
    if (!url) return;
    if (active) { active.show(); return; }
    const label = title || 'Éditeur';
    const $modal = $('<div class="modal ezs-dialog ezs-dialog--wide" tabindex="-1" role="dialog" aria-modal="true"></div>');
    const $dialog = $('<div class="modal-dialog modal-dialog-centered"></div>').appendTo($modal);
    const $content = $('<div class="modal-content"></div>').appendTo($dialog);
    const $head = $('<div class="ezs-dialog-heading" style="justify-content:space-between;margin-bottom:10px"></div>').appendTo($content);
    $('<strong></strong>').text(label).appendTo($head);
    const $close = $('<button type="button" class="secondary">Fermer</button>').appendTo($head);
    const $body = $('<div></div>').appendTo($content);
    const sep = url.includes('?') ? '&' : '?';
    $('<iframe style="width:100%;height:72vh;border:0" loading="lazy"></iframe>')
      .attr('src', url + sep + 'embed=1').attr('title', label).appendTo($body);
    $modal.appendTo(document.body);
    const modal = new w.bootstrap.Modal($modal[0], { backdrop: 'static', keyboard: true, focus: true });
    active = modal;
    $close.one('click', () => modal.hide());
    $modal.one('hidden.bs.modal', () => { modal.dispose(); $modal.remove(); active = null; });
    modal.show();
  }

  $(document).on('click', '[data-ezs-editor]', function (e) {
    e.preventDefault();
    open($(this).attr('data-ezs-editor-url'), $(this).attr('data-ezs-editor-title'));
  });

  w.EZS.editorModal = { open };
})(window, window.jQuery);
