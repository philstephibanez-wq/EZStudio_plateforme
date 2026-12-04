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

  function poll() {
    const url = btn.dataset.status + '?song=' + btn.dataset.song + '&run=' + btn.dataset.run;
    const prog = window.__mistralProg;
    const steps = ['Préparation', 'Connexion', 'Recherche', 'Inférence'];
    let pct = 0;
    const t = setInterval(async () => {
      try {
        const r = await fetch(url, { credentials: 'same-origin' });
        const d = await r.json();
        if (d.state === 'done' || d.state === 'invalid') {
          clearInterval(t);
          if (prog) prog.set(d.state === 'invalid' ? 'ended_ko' : 'ended_ok', 100, '');
          // le bouton OK du composant gère le retour waiting + refresh (onAck)
        } else if (d.running || d.state === 'running') {
          pct = Math.min(100, pct + 25);
          const i = Math.min(steps.length - 1, Math.floor(pct / 25));
          if (prog) prog.set('running', pct, steps[i] + '…');
        } else {
          if (prog) prog.set('queued', 0, '');
        }
      } catch (_) { /* retry au prochain tick */ }
    }, 4000);
  }
})();
