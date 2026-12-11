(() => {
    const button = document.querySelector('[data-profile-gemini]');
    if (!button) return;
    const result = document.getElementById('profile-gemini-result');
    const jsonl = result.querySelector('[data-report-text]');
    const copyJsonl = result.querySelector('[data-copy-jsonl]');
    const copyStatus = result.querySelector('[data-copy-status]');
    copyJsonl.addEventListener('click', async () => {
        if (!jsonl.value) return;
        try {
            await navigator.clipboard.writeText(jsonl.value);
            copyStatus.textContent = 'JSONL copié';
        } catch {
            jsonl.focus();
            jsonl.select();
            if (document.execCommand('copy')) copyStatus.textContent = 'JSONL copié';
            else copyStatus.textContent = 'Texte sélectionné. Utilise Ctrl+C.';
        }
    });
    // Icône d'état à la place de la progressbar : spinner pendant le job, ✓/✗ à la fin.
    const stateIcon = document.getElementById('profile-gemini-state');
    function drawState(mode, title = '') {
        if (!stateIcon) return;
        stateIcon.hidden = false;
        stateIcon.className = 'ezs-state-icon' + (mode === 'ok' ? ' ok' : mode === 'ko' ? ' ko' : '');
        stateIcon.title = title;
        stateIcon.textContent = mode === 'running' ? '' : mode === 'ok' ? '✓' : mode === 'ko' ? '✗' : '';
        if (mode === 'running') {
            const s = document.createElement('span');
            s.className = 'spin';
            stateIcon.replaceChildren(s);
        }
    }
    const table = document.querySelector('#profile-expertise-table table');
    const canonical = document.getElementById('profile-canonical-results');
    const spacer = document.querySelector('[data-expertise-spacer]');
    function alignTables() {
        const left = canonical?.querySelector('table');
        if (!left || !table) return;
        const rows = Array.from(left.rows);
        const peers = Array.from(table.rows);
        for (const row of [...rows, ...peers]) row.style.height = '';
        spacer.style.height = '0px';
        left.style.marginTop = '';
        if (!matchMedia('(min-width:1101px)').matches) return;
        const offset = left.getBoundingClientRect().top - table.getBoundingClientRect().top;
        if (offset >= 0) spacer.style.height = offset + 'px';
        else left.style.marginTop = (parseFloat(getComputedStyle(left).marginTop) - offset) + 'px';
        rows.forEach((row, i) => {
            const peer = peers[i];
            if (!peer) return;
            const height = Math.ceil(Math.max(row.getBoundingClientRect().height, peer.getBoundingClientRect().height));
            row.style.height = peer.style.height = height + 'px';
        });
    }
    addEventListener('resize', alignTables);
    requestAnimationFrame(alignTables);
    const revision = document.getElementById('profile-gemini-revision');
    const key = 'ezs-expertise:' + button.dataset.song + ':' + button.dataset.run;
    const https = url => typeof url === 'string' && url.startsWith('https://') && URL.canParse(url);
    const valid = data => data && String(data.run) === button.dataset.run
        && (typeof data.jsonl === 'string' && data.jsonl.trim().length > 0 ||
        Array.isArray(data.items) && data.items.length > 0 && data.items.every(item => item &&
            typeof item.item_id === 'string' && (typeof item.verdict === 'string' || item.verdict === null) &&
            typeof item.justification === 'string' && Array.isArray(item.sources) && item.sources.every(https))
        && Array.isArray(data.sources) && data.sources.every(https));
    function readReports() {
        const saved = JSON.parse(localStorage.getItem(key) || '[]');
        return Array.isArray(saved) ? saved.filter(valid) : [];
    }
    async function queueRequest(fields) {
        const response = await fetch(button.dataset.profileGemini, {
            method: 'POST',
            signal: AbortSignal.timeout(fields.monitor ? 12000 : 25000),
            headers: {'X-EZS-Expertise': 'gemini'},
            body: new URLSearchParams({song: button.dataset.song, run: button.dataset.run, ...fields}),
        });
        const data = await response.json();
        if (!response.ok) throw Object.assign(new Error(data.error || 'FIFO indisponible.'), {status: response.status});
        return data;
    }
    let reports = [];
    // R2: do not treat browser cache as canonical history.
    reports = [];
    function showReferences(data) {
        if (String(data.run) !== button.dataset.run || !Array.isArray(data.references)) return;
        const items = new Map(data.references.map(item => [item.item_id, item]));
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const item = items.get(row.dataset.expertiseItem);
            if (!item || item.valeur == null) continue;
            const value = Array.isArray(item.valeur) && item.valeur.length === 0 ? 'Aucun élément confirmé' :
                typeof item.valeur === 'string' ? item.valeur : JSON.stringify(item.valeur);
            row.querySelector('[data-verdict]').textContent = 'Référence : ' + value;
            const cell = row.querySelector('[data-sources]');
            cell.replaceChildren();
            for (const url of item.sources.filter(https)) {
                const link = document.createElement('a');
                link.href = url;
                link.textContent = new URL(url).hostname;
                link.rel = 'noopener noreferrer';
                link.target = '_blank';
                cell.append(link, document.createElement('br'));
            }
        }
        alignTables();
    }
    // EZS_PROFILE_REFERENCE_R1: read-only projection of the stored documentary report.
    function decodeDocumentaryJsonl(raw) {
        const allowed = new Set(['1','1a','1b','1c','2','3','4','5','6','7','8','9']);
        const items = new Map(), duplicates = new Set();
        let errors = 0;
        let lines = raw.replace(/^\uFEFF/, '').trim().split(/\r?\n/);
        if (/^```(?:jsonl|json|ndjson)?\s*$/i.test(lines[0]) && /^```\s*$/.test(lines.at(-1))) {
            lines = lines.slice(1,-1);
        }
        for (const line of lines) {
            if (!line.trim()) continue;
            let item;
            try { item = JSON.parse(line); } catch (_) { errors++; continue; }
            if (!item || typeof item !== 'object' || Array.isArray(item) || !allowed.has(item.item_id)
                || !Object.hasOwn(item,'valeur') || !Array.isArray(item.sources)) { errors++; continue; }
            if (items.has(item.item_id) || duplicates.has(item.item_id)) {
                duplicates.add(item.item_id); items.delete(item.item_id); errors++; continue;
            }
            items.set(item.item_id,item);
        }
        return {items,duplicates,errors};
    }
    function referenceValue(id, value) {
        if (value === null) return 'Non documenté';
        if (typeof value === 'string') return value;
        if (id === '2' && typeof value === 'number' && Number.isFinite(value)) return String(value) + ' s';
        if (id === '4' && value && !Array.isArray(value) && typeof value === 'object'
            && typeof value.bpm === 'number' && typeof value.unite === 'string') {
            return String(Math.round(value.bpm)) + ' BPM · ' + value.unite;
        }
        if (id === '6' && value && !Array.isArray(value) && typeof value === 'object') return Object.entries(value).map(([k,v]) => k + ' : ' + referenceValue('6',v)).join(' · ');
        if (Array.isArray(value)) return value.length ? value.map(v => referenceValue(id,v)).join(' ; ') : 'Liste vide (référence)';
        return JSON.stringify(value);
    }
    function matchingReport(data) {
        const report = data.reconciliation;
        if (!report || report.schema !== 'ezstudio.profile.reconciliation.v2' ||
            String(report.run_id) !== button.dataset.run || String(report.expertise_song_id) !== button.dataset.song ||
            report.prompt_revision_id !== data.prompt_revision || !Array.isArray(report.rows)) return null;
        return report;
    }
    function projectDocumentaryReport(report) {
        const allowed = new Set(['1','1a','1b','1c','2','3','4','5','6','7','8','9']);
        const items = new Map(), duplicates = new Set(), invalid = new Set(), seen = new Set();
        let errors = 0;
        for (const row of report.rows) {
            if (!row || !allowed.has(row.item_id)) { errors++; continue; }
            const id = row.item_id;
            if (seen.has(id)) { duplicates.add(id); items.delete(id); errors++; continue; }
            seen.add(id);
            if (row.state === 'invalid') { invalid.add(id); continue; }
            const ref = row.reference;
            if (ref == null) continue;
            if (ref.item_id !== id || !Object.hasOwn(ref,'valeur') || !Array.isArray(ref.sources)) {
                invalid.add(id); errors++; continue;
            }
            items.set(id,ref);
        }
        return {items,duplicates,invalid,errors};
    }
    function renderDocumentaryJsonl(raw, report) {
        const decoded = report ? projectDocumentaryReport(report) : decodeDocumentaryJsonl(raw);
        const allSources = new Set();
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const id = row.dataset.expertiseItem;
            const item = decoded.items.get(id);
            const cell = row.querySelector('[data-verdict]');
            const sources = row.querySelector('[data-sources]');
            cell.style.whiteSpace = 'normal'; cell.style.overflowWrap = 'anywhere';
            sources.style.whiteSpace = 'normal'; sources.style.overflowWrap = 'anywhere';
            cell.textContent = decoded.duplicates.has(id) ? 'Références multiples : conflit' : decoded.invalid?.has(id) ? 'Référence invalide' : item ? referenceValue(id,item.valeur) : 'Non fourni dans la fiche';
            if (item && typeof item.commentaire === 'string' && item.commentaire.trim()) {
                const comment = document.createElement('span');
                comment.textContent = item.commentaire;
                cell.append(document.createElement('br'),comment);
            }
            sources.replaceChildren();
            for (const url of new Set(item?.sources ?? [])) {
                if (!https(url)) continue;
                const link = document.createElement('a');
                link.href = url; link.textContent = new URL(url).hostname;
                link.title = url; link.target = '_blank'; link.rel = 'noopener noreferrer';
                sources.append(link,document.createElement('br')); allSources.add(url);
            }
            if (!sources.childNodes.length) sources.textContent = '—';
        }
        if (decoded.errors) result.querySelector('[data-report-label]').textContent += ' · ' + decoded.errors + ' ligne(s) invalide(s) ou en conflit';
        if (report && Array.isArray(report.errors) && report.errors.length) {
            const label = result.querySelector('[data-report-label]');
            label.textContent += ' · ' + report.errors.filter(e => typeof e === 'string').join(' | ');
        }
        const list = result.querySelector('[data-report-sources]');
        list.replaceChildren();
        for (const url of allSources) {
            const li = document.createElement('li'); const a = document.createElement('a');
            a.href = url; a.textContent = url; a.target = '_blank'; a.rel = 'noopener noreferrer';
            li.append(a); list.append(li);
        }
    }
    function resetVerdicts() {
        return; // rapprochement 100% PHP (ProfileComparisonService) — le JS ne touche plus aux verdicts
    }
    function renderReconciliation(data) {
        const report = matchingReport(data);
        if (!report) return;
        const rows = new Map(), duplicates = new Set();
        for (const item of report.rows) {
            if (!item || typeof item.item_id !== 'string') continue;
            if (rows.has(item.item_id)) duplicates.add(item.item_id);
            rows.set(item.item_id,item);
        }
        const documentary = new Set(['1','1a','1b','1c','6']);
        const labels = new Map([['BON',['VRAI','ok']],['VRAI',['VRAI','ok']],['FAUX',['FAUX','ko']],['NON DOCUMENTÉ',['NON DOCUMENTÉ','waiting']]]);
        for (const cell of canonical?.querySelectorAll('[data-lab-verdict]') ?? []) {
            continue; // rapprochement 100% PHP — le JS ne réécrit jamais les verdicts
            const id = cell.dataset.labVerdict, item = rows.get(id);
            if (!item || duplicates.has(id) || documentary.has(id) || ['invalid','missing','documentary','lab_unknown','pending','not_comparable'].includes(item.state)) continue;
            const label = labels.get(item.verdict);
            if (!label || (item.verdict === 'NON DOCUMENTÉ' && item.state !== 'undocumented')) continue;
            const badge = document.createElement('span');
            badge.className = 'ezs-badge ezs-badge--state-' + label[1];
            const documentaryOnly = item.scope === 'documentary_only' && ['BON','FAUX'].includes(item.verdict);
            badge.textContent = label[0];
            if (documentaryOnly) {
                badge.title = 'Comparaison à la référence documentaire ; version exacte non établie.';
            }
            cell.replaceChildren(badge);
        }
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const id = row.dataset.expertiseItem, item = rows.get(id);
            if (!item || duplicates.has(id)) continue;
            const cell = row.querySelector('[data-verdict]');
            const detail = document.createElement('div');
            detail.className = 'meta';
            detail.textContent = typeof item.detail === 'string' ? item.detail : '';
            if (item.delta !== null && item.delta !== undefined) {
                const delta = document.createElement('div');
                delta.textContent = 'Écart : ' + item.delta;
                detail.append(delta);
            }
            cell.append(detail);
        }
        result.querySelector('[data-report-label]').textContent += ' · Rapprochement enregistré';
    }
    function renderReport(data) {
        resetVerdicts();

        result.querySelector('[data-report-label]').textContent =
            'Analyse #' + data.run + ' · Prompt #' + data.prompt_revision + (data.fallback ? ' · Dernière expertise valide (prompt actif #' + data.active_prompt_revision + ')' : '');
        if (typeof data.jsonl === 'string') {
            jsonl.value = data.jsonl;
            copyJsonl.disabled = false;
            copyStatus.textContent = '';
            result.querySelector('[data-report-sources]').replaceChildren();
            renderDocumentaryJsonl(data.jsonl, matchingReport(data));
            renderReconciliation(data);
            alignTables();
            return;
        }
        jsonl.value = data.kind === 'fiche_reference'
            ? data.references.map(item => JSON.stringify(item)).join('\n') : '';
        const items = new Map(data.items.map(item => [item.item_id, item]));
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const item = items.get(row.dataset.expertiseItem);
            if (!item) continue;
            row.querySelector('[data-verdict]').textContent = [item.verdict, item.justification].filter(Boolean).join(' · ');
            const cell = row.querySelector('[data-sources]');
            cell.replaceChildren();
            for (const url of item.sources) {
                const link = document.createElement('a');
                link.href = url;
                link.textContent = new URL(url).hostname;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                cell.append(link, document.createElement('br'));
            }
            if (!item.sources.length) cell.textContent = '—';
        }
        if (data.kind === 'fiche_reference') {
            showReferences(data);
        }
        alignTables();
        const sources = result.querySelector('[data-report-sources]');
        sources.replaceChildren();
        for (const url of data.sources) {
            if (!url.startsWith('https://')) continue;
            const li = document.createElement('li');
            const link = document.createElement('a');
            link.href = url;
            link.rel = 'noopener noreferrer';
            link.target = '_blank';
            link.textContent = url;
            li.append(link);
            sources.append(li);
        }
        copyJsonl.disabled = !jsonl.value;
        copyStatus.textContent = '';
    }
    function choices() {
        if (!reports.length) return;
        revision.replaceChildren(...reports.map((_, i) => new Option('Expertise #' + (i + 1), i)));
        revision.value = String(reports.length - 1);
        revision.disabled = button.disabled;
    }
    revision.addEventListener('change', () => {
        const data = reports[Number(revision.value)];
        if (!data) return;
        renderReport(data);
        drawQueueProgress(currentState);
    });
    choices();
    if (reports.length) {
        renderReport(reports.at(-1));
    }
    const labels = {
        identity: 'Préparation du run',
        api: 'Appel API Gemini · Recherche de sources',
        result: 'Validation · Enregistrement du rapport',
    };
    button.addEventListener('click', async () => {
        if (button.disabled) return;
        // R2B: metadata guard before disabling controls or dispatching a job.
        const titleField = document.getElementById('inplace-title');
        const artistField = document.getElementById('inplace-artist');
        const value = field => String(window.jQuery ? window.jQuery(field).val() ?? '' : field?.value ?? '').trim();
        const missing = [];
        if (!value(titleField)) missing.push('le titre');
        if (!value(artistField)) missing.push('l’interprète');
        if (missing.length || !titleField?.readOnly || !artistField?.readOnly) {
            const message = missing.length ? 'Veuillez renseigner ' + missing.join(' et ') + ' avant de lancer l’expertise.' : 'Veuillez valider les modifications du titre et de l’interprète avant de lancer l’expertise.';
            await window.EZS.ui.dialog.warning('Expertise impossible', message, {origin:'user'});
            return;
        }
        await submitExpertise();
    });

    // BEGIN EZS_FIFO_STATE_R1 (covered by tests/contracts/fifo_profile_state.test.cjs)
    let reading = false, submitting = false, pendingRefresh = false;
    let generation = 0, knownReport = null, currentState = null, admissionError = '';
    let telemetry = null, currentLabel = 'Prêt';
    const attemptKey = state => state ? [state.queue_id,state.attempts,state.prompt_revision_id].join(':') : '';
    function queueView(state, available) {
        if (!available) return {blocked:true, label:'État FIFO indisponible', active:false};
        if (state === null) return {blocked:false, label:'Prêt', active:false};
        switch (state?.status) {
            case 'waiting': return {blocked:true, label:'En attente', active:true};
            case 'progressing': return {blocked:true, label:'En cours', active:true};
            case 'cancelling': return {blocked:true, label:'Annulation en cours', active:true};
            case 'ended': return {blocked:state.has_error !== false, label:state.has_error === false ? 'Terminé' : 'Échec · Voir Orchestrator', active:false};
            case 'cancelled': return {blocked:false, label:'Annulé', active:false};
            default: return {blocked:true, label:'État FIFO indisponible', active:false};
        }
    }
    function stateLabel(state, view) {
        return view.label + (view.active ? ' · Job #' + state.queue_id + ' · Tentative ' + state.attempts + ' · Prompt #' + state.prompt_revision_id : '');
    }
    function drawQueueProgress(state) {
        // Plus de progressbar : icône animée pendant le job, ✓/✗ en終, libellé en title.
        const view = queueView(state, state !== null || currentState !== null);
        const a = state?.status === 'progressing' && telemetry?.key === attemptKey(state) ? telemetry : null;
        const label = currentLabel + (a ? ' · ' + a.label : '');
        if (state && view.active) drawState('running', label);
        else if (state?.status === 'ended') drawState(state.has_error === false ? 'ok' : 'ko', label);
        else if (state?.status === 'cancelled') drawState('ko', label || 'Annulé');
        else drawState('idle');
        alignTables();
    }
    function keepReport(report) {
        if (!valid(report) || JSON.stringify(report) === knownReport) return;
        const i = reports.findIndex(r => r.prompt_revision === report.prompt_revision && r.jsonl === report.jsonl);
        if (i < 0) reports.push(report); else reports[i] = report;
        renderReport(report); choices();
        knownReport = JSON.stringify(report);
    }
    async function readPersisted() {
        if (submitting) return;
        if (reading) { pendingRefresh = true; return; }
        reading = true;
        const epoch = generation;
        try {
            const data = await queueRequest({monitor:'1'});
            if (epoch !== generation || submitting) return;
            if (typeof data.queue_available !== 'boolean' || !Object.hasOwn(data, 'queue_state')) throw new Error('État FIFO absent');
            keepReport(data.report);
            const state = data.queue_available ? data.queue_state : null;
            const view = queueView(state, data.queue_available);
            if (attemptKey(currentState) !== attemptKey(state) || state?.status !== 'progressing') telemetry = null;
            currentState = state;
            button.disabled = view.blocked;
            button.hidden = view.active; // icône animée tant que le job tourne
            revision.disabled = !reports.length;
            if (view.active) admissionError = '';
            const details = Array.isArray(data.error_details) ? data.error_details.filter(x => typeof x === 'string') : [];
            currentLabel = stateLabel(state, view) + (details.length ? ' · ' + details.join(' | ') : '')
                + (admissionError && !view.active && data.queue_available ? ' · ' + admissionError : '');
            if (state?.status === 'ended' && state.has_error === false && (!valid(data.report) || String(data.report.prompt_revision) !== String(state.prompt_revision_id))) currentLabel += ' · Rapport indisponible';
            drawQueueProgress(state);
        } catch (error) {
            if (epoch === generation && !submitting) {
                currentState = null;
                button.disabled = true;
                button.hidden = false;
                drawState('ko', 'FIFO indisponible');
                telemetry = null;
                // A server answer (422 metadata, 5xx) is not an Orchestrator outage: show its message.
                currentLabel = typeof error?.status === 'number' && error.message ? error.message : queueView(null, false).label;
                drawQueueProgress(null);
            }
        } finally {
            reading = false;
            if (pendingRefresh && !submitting) { pendingRefresh = false; void readPersisted(); }
        }
    }
    async function submitExpertise() {
        if (submitting || button.disabled) return;
        submitting = true;
        generation++;
        currentState = null;
        admissionError = '';
        button.disabled = true;
        button.hidden = true; // le bouton est remplacé par l'icône animée
        drawState('running', 'Admission dans la FIFO');
        telemetry = null;
        currentLabel = 'Admission dans la FIFO';
        drawQueueProgress(null);
        const nocacheBox = document.getElementById('profile-gemini-nocache');
        try {
            await queueRequest(nocacheBox && nocacheBox.checked ? {nocache: '1'} : {});
        } catch (error) {
            admissionError = error.message || 'Admission non confirmée';
            currentLabel = admissionError;
            drawQueueProgress(null);
        } finally {
            submitting = false;
            // No redispatch on a lost response: read the canonical queue first.
            await readPersisted();
        }
    }
    window.addEventListener('ezs-expertise-monitor', event => {
        // AttemptLedger is telemetry only. It never sets admission or terminal state.
        const state = currentState;
        if (submitting || state?.status !== 'progressing' || !Array.isArray(event.detail)) return;
        const matching = event.detail.filter(x => String(x.job) === String(state.queue_id)
            && String(x.song) === button.dataset.song && String(x.run) === button.dataset.run
            && String(x.revision) === String(state.prompt_revision_id));
        if (matching.length !== 1) return;
        const a = matching[0];
        const phase = ['result', 'validate', 'persist', 'reconcile', 'parse'].includes(a.stage) ? 2 :
            ['api', 'prompt'].includes(a.stage) ? 1 : 0;
        const started = typeof a.started_at === 'number' ? a.started_at : NaN;
        if (telemetry?.key === attemptKey(state) && phase < telemetry.phase) return;
        telemetry = {key:attemptKey(state), phase, started, label:['result','validate','persist','reconcile'].includes(a.stage) ? 'Enregistrement' : labels[order[phase]]};
        drawQueueProgress(state);
    });
    button.disabled = true;
    setInterval(() => { if (!document.hidden) void readPersisted(); }, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void readPersisted(); });
    void readPersisted();
    // END EZS_FIFO_STATE_R1
})();
