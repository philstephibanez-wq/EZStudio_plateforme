(() => {
    const button = document.querySelector('[data-profile-gemini]');
    if (!button) return;
    const result = document.getElementById('profile-gemini-result');
    const jsonl = result.querySelector('[data-report-text]');
    // Copie JSONL gérée par le helper partagé jQuery (délégation [data-ezs-copy]
    // dans /shared/js/ezs-copy.js) : fonctionne aussi après re-rendu du fragment.
    const copyJsonl = result.querySelector('[data-ezs-copy]');
    const copyStatus = result.querySelector('[data-copy-status]');
    // Icône DANS le bouton (même dimension que le libellé) : spinner pendant le job, ✓/✗ à la fin.
    const BUTTON_LABEL = button.dataset.label || 'Gemini';
    function drawState(mode, title = '') {
        button.title = title || BUTTON_LABEL;
        button.classList.toggle('ok', mode === 'ok');
        button.classList.toggle('ko', mode === 'ko');
        if (mode === 'running') {
            const s = document.createElement('img');
            s.src = '/shared/img/ezs-icon-profile.svg';
            s.className = 'spin-img';
            s.alt = 'En cours';
            button.replaceChildren(s);
        } else if (mode === 'ok' || mode === 'ko') {
            // Bouton toujours reconnaissable et cliquable pour relancer (avec/sans cache).
            button.textContent = BUTTON_LABEL + (mode === 'ok' ? ' ✓' : ' ✗');
        } else {
            button.textContent = BUTTON_LABEL;
        }
    }
    let table = document.querySelector('#profile-expertise-table table');
    // Règle plateforme : JAMAIS de location.reload() (le scroll saute en haut).
    // Le fragment HTML est rendu par le backend et substitué en place. Le rafraîchissement
    // se déclenche sur la SIGNATURE du rapport persisté (run + révision + hash du JSONL) :
    // une nouvelle expertise terminée met à jour le tableau même si un ancien était affiché.
    let refreshingTable = false;
    function reportSig(data) {
        let h = 0;
        const s = typeof data.jsonl === 'string' ? data.jsonl : '';
        for (let i = 0; i < s.length; i++) { h = (h * 31 + s.charCodeAt(i)) | 0; }
        return [data.run, data.prompt_revision, h].join(':');
    }
    async function reloadIfServerMissing(data) {
        const sec = document.getElementById('profile-expertise-table');
        if (!sec || !data || !valid(data) || refreshingTable) return;
        const sig = reportSig(data);
        if (sec.dataset.expertiseSig === sig) return; // rien de nouveau côté serveur
        refreshingTable = true;
        const sx = window.scrollX, sy = window.scrollY;
        try {
            const url = '/song/' + encodeURIComponent(button.dataset.song) + '/expertise-table';
            const resp = await fetch(url, {headers: {'X-EZS-Fragment': 'expertise-table'}, signal: AbortSignal.timeout(8000)});
            if (resp.ok) {
                const html = await resp.text();
                const tmp = document.createElement('div');
                tmp.innerHTML = html;
                const newTbl = tmp.querySelector('table');
                if (newTbl) {
                    if (table) table.replaceWith(newTbl); else sec.append(newTbl);
                    table = newTbl;
                    sec.dataset.expertisePresent = '1';
                    sec.dataset.expertiseSig = sig;
                    if (typeof alignTables === 'function') alignTables();
                }
            }
        } catch { /* le prochain poll retentera */ }
        finally {
            refreshingTable = false;
            if (window.scrollX !== sx || window.scrollY !== sy) window.scrollTo(sx, sy);
        }
        // Verdicts (rapprochement 100% PHP) : on resynchronise le bloc résultats LAB si la
        // signature des verdicts persistés a changé (ex. job auto profile_rapprochement terminé).
        await refreshVerdicts();
    }
    let refreshingVerdicts = false;
    async function refreshVerdicts() {
        const cur = document.getElementById('profile-canonical-results');
        if (!cur || refreshingVerdicts) return;
        refreshingVerdicts = true;
        const sx = window.scrollX, sy = window.scrollY;
        try {
            const url = '/song/' + encodeURIComponent(button.dataset.song) + '/analysis-results';
            const resp = await fetch(url, {headers: {'X-EZS-Fragment': 'analysis-results'}, signal: AbortSignal.timeout(8000)});
            if (resp.ok) {
                const html = await resp.text();
                const tmp = document.createElement('div');
                tmp.innerHTML = html;
                const fresh = tmp.querySelector('#profile-canonical-results');
                if (fresh && fresh.dataset.verdictsSig !== cur.dataset.verdictsSig) {
                    cur.replaceWith(fresh);
                    if (typeof alignTables === 'function') alignTables();
                }
            }
        } catch { /* le prochain poll retentera */ }
        finally {
            refreshingVerdicts = false;
            if (window.scrollX !== sx || window.scrollY !== sy) window.scrollTo(sx, sy);
        }
    }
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
    const cancelBtn = document.getElementById('profile-gemini-cancel');
    cancelBtn?.addEventListener('click', async () => {
        if (cancelBtn.disabled) return;
        cancelBtn.disabled = true;
        try {
            await fetch(cancelBtn.dataset.cancelUrl, {
                method: 'POST',
                headers: {'X-EZS-Expertise': 'gemini'},
                body: new URLSearchParams({song: cancelBtn.dataset.song, run: cancelBtn.dataset.run}),
            });
        } catch (_) {}
        cancelBtn.disabled = false;
        await readPersisted();
    });
    const key = 'ezs-expertise:' + button.dataset.song + ':' + button.dataset.run;
    const https = url => typeof url === 'string' && url.startsWith('https://') && URL.canParse(url);
    // Met à jour le texte du verdict SANS écraser le div listbox [data-source-select]
    // (la listbox vit dans la même cellule td[data-verdict]).
    function setVerdictText(cell, text) {
        let val = cell.querySelector(':scope > .val');
        if (!val) {
            val = document.createElement('span');
            val.className = 'val';
            cell.prepend(val);
        }
        val.textContent = text;
    }
    // Colonne Sources remplacée par une listbox (<select>) dans la colonne Référence :
    // une seule ligne par item, chaque option = une URL de référence (ouvre dans un onglet).
    function fillSourceSelect(row, urls) {
        const sel = row.querySelector('[data-source-select]');
        if (!sel) return;
        const uniq = [...new Set((urls || []).filter(https))];
        sel.replaceChildren();
        if (!uniq.length) { sel.hidden = true; return; }
        sel.append(new Option('Sources (' + uniq.length + ')…', ''));
        for (const url of uniq) sel.append(new Option(url, url));
        sel.hidden = false;
        sel.onchange = () => {
            if (sel.value) window.open(sel.value, '_blank', 'noopener,noreferrer');
            sel.selectedIndex = 0;
        };
    }
    // Analyse et expertise sont indépendantes : un rapport d'expertise est valide
    // quel que soit le run d'analyse affiché (le run du rapport est data.run).
    const valid = data => data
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
        void reloadIfServerMissing(data);
        return;
        const items = new Map(data.references.map(item => [item.item_id, item]));
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const item = items.get(row.dataset.expertiseItem);
            if (!item || item.valeur == null) continue;
            const value = Array.isArray(item.valeur) && item.valeur.length === 0 ? 'Aucun élément confirmé' :
                typeof item.valeur === 'string' ? item.valeur : JSON.stringify(item.valeur);
            setVerdictText(row.querySelector('[data-verdict]'), 'Référence : ' + value);
            fillSourceSelect(row, item.sources);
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
        // Les rows de réconciliation v2 n'ont pas de sources : on retombe sur le JSONL.
        const jsonlItems = decodeDocumentaryJsonl(raw).items;
        const allSources = new Set();
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const id = row.dataset.expertiseItem;
            const item = decoded.items.get(id);
            const cell = row.querySelector('[data-verdict]');
            cell.style.whiteSpace = 'normal'; cell.style.overflowWrap = 'anywhere';
            setVerdictText(cell, decoded.duplicates.has(id) ? 'Références multiples : conflit' : decoded.invalid?.has(id) ? 'Référence invalide' : item ? referenceValue(id,item.valeur) : 'Non fourni dans la fiche');
            if (item && typeof item.commentaire === 'string' && item.commentaire.trim()) {
                const comment = document.createElement('span');
                comment.textContent = item.commentaire;
                const box = cell.querySelector('[data-source-select]');
                const frag = document.createDocumentFragment();
                frag.append(document.createElement('br'), comment);
                if (box) cell.insertBefore(frag, box); else cell.append(frag);
            }
            const urls = [...new Set([...(jsonlItems.get(id)?.sources ?? []), ...(item?.sources ?? [])])].filter(https);
            fillSourceSelect(row, urls);
            urls.forEach(u => allSources.add(u));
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
        // Le contenu des tableaux est rendu UNIQUEMENT côté serveur (BDD + Twig).
        // Ici on se contente de recharger la page si le rapport n'est pas encore affiché.
        void reloadIfServerMissing(data);
        return;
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
            setVerdictText(row.querySelector('[data-verdict]'), [item.verdict, item.justification].filter(Boolean).join(' · '));
            fillSourceSelect(row, item.sources);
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
    function syncRapprocherRun() {
        // Croisement libre analyse × expertise : le run d'expertise choisi alimente le formulaire Rapprocher.
        const input = document.getElementById('rapprocher-expertise-run');
        const data = reports[Number(revision.value)];
        if (input) input.value = data && data.run ? String(data.run) : '';
    }
    function choices() {
        if (!reports.length) return;
        // Liste de la plus récente à la plus ancienne ; la plus récente est sélectionnée.
        revision.replaceChildren(...reports.map((_, i) => new Option('Expertise #' + (i + 1) + (reports[i].run ? ' · run #' + reports[i].run : ''), i)));
        revision.value = '0';
        revision.disabled = button.disabled;
        syncRapprocherRun();
    }
    revision.addEventListener('change', () => {
        const data = reports[Number(revision.value)];
        if (!data) return;
        renderReport(data);
        drawQueueProgress(currentState);
        syncRapprocherRun();
    });
    choices();
    if (reports.length) {
        renderReport(reports[0]);
    }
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
    let currentLabel = 'Prêt';
    let lastDrawnKey = ''; // anti-redraw : ne redessine le DOM que si l'état a changé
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
        // Flux simplifié : 4 états seulement (waiting / running / OK / KO) — icône animée puis ✓/✗.
        const view = queueView(state, state !== null || currentState !== null);
        const label = currentLabel;
        if (state && view.active) drawState('running', label);
        else if (state?.status === 'ended') drawState(state.has_error === false ? 'ok' : 'ko', label);
        else if (state?.status === 'cancelled') drawState('ko', label || 'Annulé');
        else drawState('idle');
        // PAS d'alignTables() ici : le poll d'état ne touche qu'au bouton/label,
        // les tableaux ne sont réalignés que quand leur contenu change (renderReport).
    }
    function keepReport(report) {
        if (!valid(report) || JSON.stringify(report) === knownReport) return;
        const i = reports.findIndex(r => r.prompt_revision === report.prompt_revision && r.jsonl === report.jsonl);
        if (i < 0) reports.push(report); else reports[i] = report;
        renderReport(report); choices();
        knownReport = JSON.stringify(report);
    }
    async function readPersistedRaw() {
        if (submitting) return;
        if (reading) { pendingRefresh = true; return; }
        reading = true;
        const epoch = generation;
        try {
            const data = await queueRequest({monitor:'1'});
            if (epoch !== generation || submitting) return;
            if (typeof data.queue_available !== 'boolean' || !Object.hasOwn(data, 'queue_state')) throw new Error('État FIFO absent');
            keepReport(data.report);
            if (Array.isArray(data.reports)) for (const r of data.reports) keepReport(r);
            const state = data.queue_available ? data.queue_state : null;
            const view = queueView(state, data.queue_available);
            if (attemptKey(currentState) !== attemptKey(state) || state?.status !== 'progressing') { /* état terminal ou nouveau job */ }
            currentState = state;
            button.disabled = view.blocked;
            if (cancelBtn) cancelBtn.hidden = !view.active;
            revision.disabled = !reports.length;
            if (view.active) admissionError = '';
            const details = Array.isArray(data.error_details) ? data.error_details.filter(x => typeof x === 'string') : [];
            currentLabel = stateLabel(state, view) + (details.length ? ' · ' + details.join(' | ') : '')
                + (admissionError && !view.active && data.queue_available ? ' · ' + admissionError : '');
            if (state?.status === 'ended' && state.has_error === false && (!valid(data.report) || String(data.report.prompt_revision) !== String(state.prompt_revision_id))) currentLabel += ' · Rapport indisponible';
            const dk = attemptKey(state) + '|' + currentLabel;
            if (dk !== lastDrawnKey) { lastDrawnKey = dk; drawQueueProgress(state); }
        } catch (error) {
            if (epoch === generation && !submitting) {
                currentState = null;
                button.disabled = true;
                drawState('ko', 'FIFO indisponible');
                lastDrawnKey = '';
                // A server answer (422 metadata, 5xx) is not an Orchestrator outage: show its message.
                currentLabel = typeof error?.status === 'number' && error.message ? error.message : queueView(null, false).label;
                const dk0 = 'err|' + currentLabel;
                if (dk0 !== lastDrawnKey) { lastDrawnKey = dk0; drawQueueProgress(null); }
            }
        } finally {
            reading = false;
            if (pendingRefresh && !submitting) { pendingRefresh = false; void readPersisted(); }
        }
    }
    // Vide les valeurs affichées du tableau d'expertise au moment du lancement :
    // plus aucune ancienne valeur pendant que le nouveau job tourne.
    function clearExpertiseTable() {
        for (const row of table?.querySelectorAll('[data-expertise-item]') ?? []) {
            const cell = row.querySelector('[data-verdict]');
            if (!cell) continue;
            for (const node of Array.from(cell.childNodes)) {
                if (node.nodeType === Node.ELEMENT_NODE && node.matches('[data-source-select]')) continue;
                cell.removeChild(node);
            }
            setVerdictText(cell, '');
            const sel = cell.querySelector('[data-source-select]');
            if (sel) { sel.replaceChildren(); sel.hidden = true; sel.selectedIndex = -1; }
        }
        alignTables();
    }
    async function submitExpertise() {
        if (submitting || button.disabled) return;
        submitting = true;
        generation++;
        currentState = null;
        admissionError = '';
        button.disabled = true;
        drawState('running', 'Admission dans la FIFO');
        currentLabel = 'Admission dans la FIFO';
        drawQueueProgress(null);
        // Pas de vidage JS : le backend rend les tableaux vides (run en cours / expertise obsolète).
        // Toute expertise demandée déclenche un appel API réel et complet (nocache systématique).
        try {
            await queueRequest({nocache: '1'});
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
    // Le polling ne doit jamais faire sauter la position de lecture : on fige le scroll
    // pendant les mises à jour DOM du poll.
    async function readPersisted() {
        const sx = window.scrollX, sy = window.scrollY;
        try {
            await readPersistedRaw();
        } finally {
            if (window.scrollX !== sx || window.scrollY !== sy) window.scrollTo(sx, sy);
        }
    }
        // Plus de télémétrie de stage : le flux FIFO n'expose que waiting / running / OK / KO.
    button.disabled = true;
    setInterval(() => { if (!document.hidden) void readPersisted(); }, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) void readPersisted(); });
    void readPersisted();
    // END EZS_FIFO_STATE_R1
})();
