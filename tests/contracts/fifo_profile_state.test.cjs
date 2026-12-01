'use strict';
// Tests execute the installed JS monitor verbatim, not a second implementation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const test = require('node:test');
const source = fs.readFileSync(process.env.EZS_JS_UNDER_TEST || path.resolve(__dirname, '../../public/js/ezs-profile-chatgpt.js'),'utf8');
const begin = source.indexOf('// BEGIN EZS_FIFO_STATE_R1');
const end = source.indexOf('// END EZS_FIFO_STATE_R1');
assert.ok(begin >= 0 && end > begin, 'Monitor implementation markers required');
const code = source.slice(begin,end);
const settle = () => new Promise(resolve => setImmediate(resolve));
const oldReport = {run:355,prompt_revision:8,jsonl:'{"item_id":"2","valeur":280,"sources":[]}',fallback:true};
const state = (status, opts={}) => ({queue_id:659,status,progress:0,has_error:false,attempts:1,prompt_revision_id:9,...opts});
const response = (queue_state, report=null, extra={}) => ({queue_available:true,queue_state,report,...extra});
function harness(initial) {
    const queue=[initial], calls=[], rendered=[], listeners={}, timers=[], phases=[];
    const context=vm.createContext({
        button:{disabled:false,dataset:{song:'21',run:'355'}},
        revision:{disabled:false}, panel:{hidden:false},status:{textContent:''},
        reports:[], order:['export','oauth','search'], labels:{export:'Préparation',oauth:'Connexion',search:'Recherche'},
        draw:p=>phases.push(p), alignTables:()=>{}, choices:()=>{}, renderReport:r=>rendered.push(r),
        valid:r=>!!r && r.run===355 && typeof r.jsonl==='string' && r.jsonl.length>0,
        queueRequest:async fields=>{
            calls.push({...fields});
            if (!queue.length) throw new Error('No mocked response');
            const item=queue.shift();
            if(item instanceof Error) throw item;
            return await item;
        },
        window:{addEventListener:(name,fn)=>listeners[name]=fn},
        document:{hidden:false,addEventListener:(name,fn)=>listeners[name]=fn},
        setInterval:fn=>{timers.push(fn);return timers.length;}
    });
    vm.runInContext(code,context);
    return {context,calls,rendered,listeners,timers,queue,phases,
        read:async value=>{queue.push(value);await vm.runInContext('readPersisted()',context);await settle();},
        submit:()=>vm.runInContext('submitExpertise()',context)};
}

test('external waiting and progressing block admission even with older valid report', async()=>{
    const h=harness(response(state('waiting'),oldReport));
    assert.equal(h.context.button.disabled,true,'initial state must fail closed');
    await settle();
    assert.equal(h.context.button.disabled,true); assert.match(h.context.status.textContent,/En attente/);
    assert.equal(h.rendered.length,1);
    await h.read(response(state('progressing',{attempts:2}),oldReport));
    assert.equal(h.context.button.disabled,true); assert.match(h.context.status.textContent,/En cours.*Tentative 2/);
    assert.equal(h.rendered.length,1,'unchanged report not re-rendered');
    assert.equal(h.calls.every(x=>x.monitor==='1'),true,'monitor never dispatches');
});
test('terminal KO is distinct from historical report and manual retry stays same job', async()=>{
    const h=harness(response(state('ended',{has_error:true}),oldReport,{error_details:['JSONL refusé']}));await settle();
    assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/Échec.*JSONL refusé/);
    await h.read(response(state('waiting',{attempts:1}),oldReport));
    assert.match(h.context.status.textContent,/En attente.*#659/);
    await h.read(response(state('progressing',{attempts:2}),oldReport));
    assert.match(h.context.status.textContent,/Tentative 2/);assert.equal(h.context.button.disabled,true);
    await h.read(response(state('ended',{attempts:2,progress:100}),{...oldReport,prompt_revision:9,fallback:false,jsonl:'new'}));
    assert.match(h.context.status.textContent,/Terminé/);assert.equal(h.context.button.disabled,false);assert.equal(h.rendered.length,2);
});
test('Orchestrator unavailable retains prior report and blocks admission',async()=>{
    const h=harness({queue_available:false,queue_state:null,report:oldReport});await settle();
    assert.equal(h.rendered.length,1);assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/indisponible/);
    await h.read(response(null,oldReport));assert.equal(h.context.button.disabled,false);assert.equal(h.rendered.length,1);
    await h.read(new Error('network down'));assert.equal(h.context.button.disabled,true);assert.equal(h.rendered.length,1);
});
test('cancellation and unknown state are fail-safe',async()=>{
    const h=harness(response(state('cancelling'),oldReport));await settle();assert.equal(h.context.button.disabled,true);
    assert.match(h.context.status.textContent,/Annulation/);
    await h.read(response(state('cancelled'),oldReport));assert.equal(h.context.button.disabled,false);assert.match(h.context.status.textContent,/Annulé/);
    await h.read(response(state('unrecognized'),oldReport));assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/indisponible/);
});
test('lost admission acknowledgement triggers read only, never automatic redispatch',async()=>{
    const h=harness(response(null));await settle();
    h.queue.push(new Error('lost acknowledgement'),response(state('waiting')));
    await h.submit();await settle();
    assert.equal(h.calls.filter(x=>!x.monitor).length,1);assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/En attente/);
});
test('stale poll cannot override admission in progress',async()=>{
    const h=harness(response(null));await settle();
    let release; const deferred=new Promise(resolve=>release=resolve);
    h.queue.push(deferred,{queue_id:659},response(state('progressing')));
    const stale=vm.runInContext('readPersisted()',h.context);
    await h.submit();
    assert.equal(h.context.button.disabled,true);
    release(response(null));await stale;await settle();
    assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/En cours/);
    assert.equal(h.calls.filter(x=>!x.monitor).length,1);
});
test('quota telemetry cannot promote or terminate an authoritative job',async()=>{
    const h=harness(response(null));await settle();
    const event={detail:[{job:659,song:21,run:355,revision:9,stage:'search'}]};
    h.listeners['ezs-expertise-monitor'](event);
    assert.equal(h.context.button.disabled,false);assert.match(h.context.status.textContent,/Prêt/);
    await h.read(response(state('progressing')));
    h.listeners['ezs-expertise-monitor']({detail:[]});
    assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/En cours/);
    h.listeners['ezs-expertise-monitor'](event);
    assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/En cours.*Recherche/);
});
test('invalid envelope blocks, never interprets old report as success',async()=>{
    const h=harness({report:oldReport});await settle();assert.equal(h.context.button.disabled,true);assert.match(h.context.status.textContent,/indisponible/);
});
test('terminal OK with only a report from another revision is explicit',async()=>{
    const h=harness(response(state('ended',{progress:100}),oldReport));await settle();
    assert.match(h.context.status.textContent,/Terminé.*Rapport indisponible/);
    assert.equal(h.rendered.length,1);
});

test('HTTP consultation refusal shows the server message, network loss keeps canonical outage label',async()=>{
    const h=harness(response(null,oldReport));await settle();
    const refused=new Error('Consultation indisponible : aucune analyse PROFILE terminée avec révision active pour cette sélection.');
    refused.status=422;
    await h.read(refused);
    assert.match(h.context.status.textContent,/Consultation indisponible/);
    assert.doesNotMatch(h.context.status.textContent,/État FIFO indisponible/);
    assert.equal(h.context.button.disabled,true);
    await h.read(new Error('network down'));
    assert.match(h.context.status.textContent,/État FIFO indisponible/);
    assert.equal(h.context.button.disabled,true);
});

test('FIFO polling preserves real search phase and elapsed label',async()=>{
    const h=harness(response(state('progressing')));await settle();
    h.listeners['ezs-expertise-monitor']({detail:[{job:659,song:21,run:355,revision:9,stage:'search',started_at:Math.floor(Date.now()/1000)-5}]});
    assert.equal(h.phases.at(-1),2);assert.match(h.context.status.textContent,/Recherche.* s/);
    await h.read(response(state('progressing'),oldReport));
    assert.equal(h.phases.at(-1),2);assert.match(h.context.status.textContent,/Recherche/);
    assert.equal(h.context.panel.hidden,false);
    h.listeners['ezs-expertise-monitor']({detail:[]});
    assert.equal(h.phases.at(-1),2);
    h.listeners['ezs-expertise-monitor']({detail:[{job:999,song:21,run:355,revision:9,stage:'export'}]});
    assert.equal(h.phases.at(-1),2);
    h.listeners['ezs-expertise-monitor']({detail:[{job:659,song:21,run:355,revision:9,stage:'oauth'}]});
    assert.equal(h.phases.at(-1),2);
    await h.read(response(state('waiting',{attempts:2}),oldReport));assert.equal(h.phases.at(-1),0);
    await h.read(response(state('progressing',{attempts:2}),oldReport));assert.equal(h.phases.at(-1),0);
    await h.read(response(state('ended',{attempts:2}),{...oldReport,prompt_revision:9}));assert.equal(h.phases.at(-1),3);
    h.listeners['ezs-expertise-monitor']({detail:[{job:659,song:21,run:355,revision:9,stage:'search'}]});
    assert.equal(h.phases.at(-1),3);assert.equal(h.context.panel.hidden,false);assert.equal(h.timers.length,1);
});
