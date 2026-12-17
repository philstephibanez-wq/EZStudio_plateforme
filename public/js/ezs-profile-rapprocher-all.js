(() => {
    const button = document.querySelector('[data-profile-rapprocher-all]');
    if (!button) return;
    const status = document.getElementById('profile-rapprocher-all-status');
    button.addEventListener('click', async () => {
        if (button.disabled || button.dataset.submitting === '1') return;
        if (button.dataset.confirm && !window.confirm(button.dataset.confirm)) return;
        button.dataset.submitting = '1';
        button.disabled = true;
        status.textContent = 'Admission dans la FIFO…';
        try {
            const response = await fetch(button.dataset.profileRapprocherAll, {
                method: 'POST',
                headers: {'X-EZS-Rapprochement': 'all'},
                body: new URLSearchParams({}),
            });
            const data = await response.json();
            status.style.color = '';
            status.textContent = (data.error ? data.error + ' ' : '') +
                (data.queued ?? 0) + ' job(s) de rapprochement dans la file · ' + (data.skipped ?? 0) + ' ignoré(s) (déjà actif)';
        } catch {
            status.textContent = 'Admission interrompue. Relance pour reprendre.';
        } finally {
            delete button.dataset.submitting;
            button.disabled = false;
        }
    });
})();
