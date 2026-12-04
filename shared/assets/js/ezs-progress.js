/* EZSProgress — FSM standard partagée (composant shared).
   États : ready -> queued -> waiting -> running -> ended_ok | ended_ko.
   Une transition à la fois, déclenchée explicitement.
   Bouton OK visible uniquement sur ended_ok/ended_ko constatés DANS cette session ;
   au clic : onAck + retour à ready. */
window.EZSProgress = (function () {
  const STATES = ['ready', 'queued', 'waiting', 'running', 'ended_ok', 'ended_ko'];
  function labels(el) { return el.dataset.labels ? JSON.parse(el.dataset.labels) : {}; }
  function render(el) {
    const st = STATES.indexOf(el.dataset.st) >= 0 ? el.dataset.st : 'ready';
    const pct = parseInt(el.dataset.pct || '0', 10);
    const L = labels(el);
    const status = el.querySelector('.ezs-prog-status');
    if (status) {
      status.dataset.st = st;
      status.textContent = (L[st] || st) + (st === 'running' ? ' (' + pct + '%)' : '');
    }
    const row = el.querySelector('.prof-run-row');
    if (row) {
      row.dataset.st = st;
      const bar = row.querySelector('progress');
      if (bar) bar.value = pct;
      const pctEl = row.querySelector('[id$="-pct"]');
      if (pctEl) pctEl.textContent = pct + '%';
    }
    const cur = (el.dataset.step || '').replace('…', '');
    const steps = el.querySelector('.ezs-prog-steps');
    if (steps && cur) {
      steps.querySelectorAll('span').forEach(s => {
        s.style.color = s.textContent.trim() === cur ? 'var(--ezs-state-progressing)' : '';
        s.style.fontWeight = s.textContent.trim() === cur ? '700' : '';
      });
    }
    const ack = el.querySelector('.ezs-prog-ack');
    if (ack) ack.hidden = !(el.dataset.ack === '1' && (st === 'ended_ok' || st === 'ended_ko'));
    el.hidden = (st === 'ready' && el.dataset.stayHidden === '1');
  }
  function set(el, st, pct, step) {
    if (STATES.indexOf(st) < 0) return;
    if (st === 'ended_ok' || st === 'ended_ko') el.dataset.ack = '1';
    el.dataset.st = st;
    if (pct !== undefined) el.dataset.pct = String(pct);
    el.dataset.step = step || '';
    render(el);
  }
  function init(el, opts) {
    opts = opts || {};
    el.dataset.labels = JSON.stringify(opts.labels || {});
    render(el);
    const ack = el.querySelector('.ezs-prog-ack');
    if (ack) ack.addEventListener('click', function () {
      set(el, 'ready', 0, '');
      if (opts.onAck) opts.onAck(el);
    });
    return { set: (s, p, st) => set(el, s, p, st), el: el };
  }
  return { init: init, set: set, render: render };
})();
