/* Bouton Expertiser (mistral, local) — hors ordonnanceur. Pilote le composant FSM EZSProgress. */
(function () {
  const btn = document.getElementById('profile-mistral-btn');
  if (!btn) return;
  let busy = false;

  btn.addEventListener('click', async function () {
    if (busy) return;
    busy = true;
    btn.disabled = true;
    const prog = window.__mistralProg;
    if (prog) prog.set('queued', 0, '');
    try {
      const fd = new FormData();
      fd.append('song', btn.dataset.song);
      fd.append('run', btn.dataset.run);
      const r = await fetch(btn.dataset.url, { method: 'POST', credentials: 'same-origin', headers: { 'X-EZS-Expertise': 'mistral' }, body: fd });
      if (!r.ok) {
        const d = await r.json().catch(() => ({}));
        alert('Expertise mistral impossible : ' + (d.error || ('HTTP ' + r.status)));
        if (prog) prog.set('waiting', 0, '');
        return;
      }
      poll();
    } catch (e) {
      alert('Expertise mistral impossible : ' + e.message);
      if (prog) prog.set('waiting', 0, '');
    } finally {
      busy = false;
      btn.disabled = false;
    }
  });

  let timer = null;
  let pct = 0;

  function poll() {
    const url = btn.dataset.status + '?song=' + btn.dataset.song + '&run=' + btn.dataset.run;
    const prog = window.__mistralProg;
    const steps = ['Préparation', 'Connexion', 'Recherche', 'Inférence'];
    const tick = async () => {
      try {
        const r = await fetch(url, { credentials: 'same-origin' });
        const d = await r.json();
        if (d.state === 'done' || d.state === 'invalid') {
          if (timer) clearInterval(timer);
          if (prog) prog.set(d.state === 'invalid' ? 'ended_ko' : 'ended_ok', 100, '');
          // le bouton OK du composant gère le retour waiting + refresh (onAck)
        } else if (d.state === 'running' || d.state === 'queued') {
          // progression réelle renvoyée par le statut live (FIFO) quand disponible
          const p = (typeof d.progress === 'number' && d.progress > 0) ? d.progress : Math.min(100, pct + 25);
          pct = p;
          const i = Math.min(steps.length - 1, Math.floor(pct / 25));
          if (prog) prog.set(d.state === 'running' ? 'running' : 'queued', d.state === 'running' ? pct : 0, steps[i] + '…');
        } else {
          if (prog) prog.set('queued', 0, '');
        }
      } catch (_) { /* retry au prochain tick */ }
      // Rendu live des étapes du pipeline (persistées au fur et à mesure par le moteur)
      if (Array.isArray(d.steps)) renderSteps(d.steps, d.state);
    };

    function renderSteps(steps, state) {
      const body = document.getElementById('expertise-pipeline-body');
      if (body) {
        body.textContent = '';
        steps.forEach((s, i) => {
          const tr = document.createElement('tr');
          const cells = [String(i + 1), s.step || '', s.engine || '', s.device || '—', s.status || '', s.seconds != null ? Number(s.seconds).toFixed(2) + 's' : '—'];
          cells.forEach((c, j) => {
            const td = document.createElement('td');
            td.textContent = c;
            if (j === 2 && s.detail) td.title = s.detail;
            if (j >= 3) td.className = 'meta';
            tr.appendChild(td);
          });
          body.appendChild(tr);
        });
      }
      // Ligne de progression : l'étape RÉELLE en cours remplace les 4 phases statiques.
      const stepsLine = document.getElementById('profile-mistral-steps');
      if (stepsLine && steps.length) {
        const done = steps.filter(s => s.status === 'Terminé').length;
        const total = 10;
        const cur = steps.find(s => s.status === 'En cours') || steps[steps.length - 1];
        const pct = Math.min(95, Math.round(100 * done / total));
        stepsLine.textContent = `Étape ${Math.min(done + 1, total)}/${total} · ${cur ? cur.step : ''}`;
        if (prog && (state === 'running' || state === 'queued')) prog.set(state === 'running' ? 'running' : 'queued', state === 'running' ? pct : 0, '');
      }
    }
    // Poll aussi au chargement : un re-run lancé après un résultat 'done' doit afficher
    // sa progression même sans clic sur "Expertiser". Idempotent (un seul intervalle).
    if (!timer) {
      tick();
      timer = setInterval(tick, 4000);
    } else {
      tick();
    }
  }

  poll();
})();
