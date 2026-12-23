/* Composant jQuery de TEST uniquement : $.ezsProgress (FSM barre de progression).
   Ne pas utiliser en production plateforme — la page de test seule l'embarque. */
(function ($) {
  const S = { WAITING: 'waiting', QUEUED: 'queued', RUNNING: 'running', DONE: 'done', FAILED: 'failed' };
  const DEFAULTS = {
    steps: ['Préparation', 'Connexion', 'Recherche', 'Inférence'],
    labels: { waiting: 'En attente', queued: 'En file d\'attente', running: 'En cours', done: 'Terminé', failed: 'Échec' },
    icon: '/shared/img/ezs-icon-profile.svg',
    onTransition: null,
    onAck: null,
  };
  const STATES = [S.WAITING, S.QUEUED, S.RUNNING, S.DONE, S.FAILED];

  function Progress(el, opts) {
    this.el = el;
    this.o = $.extend({}, DEFAULTS, opts);
    this.state = S.WAITING;
    this.pct = 0;
    this.$el = $(el);
    this.render();
  }
  Progress.prototype.render = function () {
    const o = this.o, st = this.state;
    const cur = (this.stepLabel || '').replace('…', '');
    this.$el.find('.pb-status').attr('data-st', st)
      .text(o.labels[st] + (st === S.RUNNING ? ' (' + this.pct + '%)' : ''));
    this.$el.find('.pb-steps').html(o.steps.map(x =>
      '<span style="' + (x === cur ? 'color:#2563eb;font-weight:700' : '') + '">' + x + '</span>').join(' › '));
    const $row = this.$el.find('.prof-run-row');
    $row.attr('data-st', st).prop('hidden', st === S.WAITING);
    $row.find('progress').val(this.pct);
    $row.find('.pb-pct').text(this.pct + '%');
    this.$el.find('.pb-ack').prop('hidden', !(st === S.DONE || st === S.FAILED));
    this.$el.closest('.card').find('.pb-ack-in').prop('hidden', !(st === S.DONE || st === S.FAILED));
  };
  Progress.prototype.set = function (ns, pct, stepLabel) {
    if (STATES.indexOf(ns) < 0) return;
    this.state = ns;
    if (pct !== undefined) this.pct = pct;
    this.stepLabel = stepLabel || '';
    this.render();
    if (this.o.onTransition) this.o.onTransition(ns, this.pct, this.stepLabel);
  };
  /* Transitions manuelles — une seule à la fois, déclenchée par appel explicite. */
  Progress.prototype.queue = function () { if (this.state === S.WAITING) this.set(S.QUEUED, 0, ''); };
  Progress.prototype.advance = function () {
    if (this.state === S.QUEUED || this.state === S.RUNNING) {
      this.pct = Math.min(100, this.pct + 25);
      const i = Math.min(this.o.steps.length - 1, Math.floor(this.pct / 25));
      this.set(S.RUNNING, this.pct, this.o.steps[i] + '…');
    }
  };
  Progress.prototype.done = function (ok) { if (this.state === S.RUNNING) this.set(ok ? S.DONE : S.FAILED, 100, ok ? '' : 'échec'); };
  Progress.prototype.ack = function () {
    if (this.state === S.DONE || this.state === S.FAILED) {
      this.set(S.WAITING, 0, '');
      if (this.o.onAck) this.o.onAck();
    }
  };
  Progress.prototype.reset = function () { this.set(S.WAITING, 0, ''); };

  $.fn.ezsProgress = function (opts) {
    return this.each(function () {
      const $el = $(this);
      if (!$el.find('.prof-run-row').length) {
        $el.append(
          '<div class="row pb-status-row" style="display:flex;justify-content:space-between;font-size:11px"><span class="pb-status meta" data-st="waiting"></span></div>' +
          '<div class="pb-steps steps" style="margin:6px 0"></div>' +
          '<div class="row prof-run-row" data-st="waiting" hidden>' +
          '<img src="' + (opts && opts.icon || DEFAULTS.icon) + '" width="16" height="16">' +
          '<progress style="flex:1" value="0" max="100"></progress>' +
          '<span class="pb-pct meta" style="min-width:38px;text-align:right">0%</span></div>' +
          '<button type="button" class="pb-ack" hidden>OK</button>'
        );
      }
      const p = new Progress($el, opts);
      $el.data('ezsProgress', p);
      const $scope = $el.closest('.card').length ? $el.closest('.card') : $el;
      $scope.find('[data-sim="queue"]').on('click', () => p.queue());
      $scope.find('[data-sim="run"]').on('click', () => p.advance());
      $scope.find('[data-sim="done-ok"]').on('click', () => p.done(true));
      $scope.find('[data-sim="done-ko"]').on('click', () => p.done(false));
      $scope.find('[data-sim="ack"]').on('click', () => p.ack());
      $scope.find('[data-sim="reset"]').on('click', () => p.reset());
    });
  };
})(jQuery);
