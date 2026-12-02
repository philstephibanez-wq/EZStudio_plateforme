/* Bouton Expertiser (mistral, local) — hors ordonnanceur. Ne touche pas au flux ChatGPT. */
(function () {
  const btn = document.getElementById('profile-mistral-btn');
  if (!btn) return;
  const spark = document.getElementById('profile-mistral-spark');
  let busy = false;

  btn.addEventListener('click', async function () {
    if (busy) return;
    busy = true;
    btn.disabled = true;
    if (spark) spark.classList.add('spin');
    const row = document.getElementById('profile-mistral-row');
    if (row) { row.hidden = false; row.dataset.st = 'queued'; }
    const bar0 = document.getElementById('profile-mistral-progress');
    if (bar0) bar0.value = 0;
    try {
      const fd = new FormData();
      fd.append('song', btn.dataset.song);
      fd.append('run', btn.dataset.run);
      const r = await fetch(btn.dataset.url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-EZS-Expertise': 'mistral' },
        body: fd,
      });
      if (!r.ok) {
        const d = await r.json().catch(() => ({}));
        alert('Expertise mistral impossible : ' + (d.error || ('HTTP ' + r.status)));
        return;
      }
      poll();
    } catch (e) {
      alert('Expertise mistral impossible : ' + e.message);
    } finally {
      busy = false;
      btn.disabled = false;
    }
  });

  function poll() {
    const url = btn.dataset.status + '?song=' + btn.dataset.song + '&run=' + btn.dataset.run;
    const bar = document.getElementById('profile-mistral-progress');
    const ic = document.getElementById('profile-mistral-ic');
    let step = 0;
    const t = setInterval(async () => {
      try {
        const r = await fetch(url, { credentials: 'same-origin' });
        const d = await r.json();
        if (d.state === 'done' || d.state === 'invalid') {
          clearInterval(t);
          if (bar) bar.value = 3;
          const row = document.getElementById('profile-mistral-row');
          if (row) { row.dataset.st = 'done'; }
          location.reload();
        } else {
          // job en cours : la barre avance par paliers, l'icône animée (anim interne au SVG)
          step = (step + 1) % 3;
          if (bar) bar.value = step;
          const row = document.getElementById('profile-mistral-row');
          if (row) { row.hidden = false; row.dataset.st = 'running'; }
        }
      } catch (_) { /* retry au prochain tick */ }
    }, 4000);
  }
})();
