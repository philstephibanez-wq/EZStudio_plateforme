const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const root=process.env.EZS_CATALOG_ROOT || path.resolve(__dirname,'../..');
const twig=fs.readFileSync(path.join(root,'apps/ezs_lab/templates/workbench/home.html.twig'),'utf8');
const scripts=Array.from(twig.matchAll(/<script>([\s\S]*?)<\/script>/g), m=>m[1]);
const code=scripts.find(s=>s.includes('function updateExpertiseAvailability'));
assert.ok(code);
const bulk=fs.readFileSync(path.join(root,'public/js/ezs-profile-expertise-all.js'),'utf8');
function fixture(){
 let card, next, tick, click, mode='ok', nextAvailable='1', requests=0, release;
 const button={dataset:{profileExpertiseAll:'/expertise'},disabled:false,addEventListener:(name,fn)=>{click=fn}};
 const status={textContent:''}, row={textContent:'Expertise : en cours'};
 const mkCard=(v)=>({dataset:{expertiseAvailable:v},replaceWith(other){card=other;}});
 card=mkCard('1');
 const document={visibilityState:'visible',getElementById:id=>id==='catalog-live-phase'?card:status,
 querySelector:()=>button,querySelectorAll:()=>[row],importNode:n=>n};
 const fetch=async (url,options)=>{
  requests++;
  if(options?.method==='POST'||url==='test') {await new Promise(r=>release=r);return {json:async()=>({queued:1,done:0})};}
  if(mode==='throw')throw Error('offline');
  if(mode==='http')return {ok:false};
  next=mode==='missing'?null:mkCard(nextAvailable);
  return {ok:true,text:async()=>'<html></html>'};
 };
 const context={window:{setInterval:fn=>{tick=fn},location:{href:'/home'}},document,fetch,AbortSignal,URLSearchParams,DOMParser:class{parseFromString(){return {getElementById:()=>next}}}};
 vm.runInNewContext(code,context);vm.runInNewContext(bulk,context);
 return {button,row,document,refresh:()=>tick(),submit:()=>click(),setMode:v=>mode=v,setAvailable:v=>nextAvailable=v,getCard:()=>card,requests:()=>requests,release:()=>release()};
}
test('successful refresh updates authority and restores admission',async()=>{const f=fixture();f.setAvailable('0');await f.refresh();assert.equal(f.button.disabled,true);assert.match(f.row.textContent,/indisponible/);f.setAvailable('1');await f.refresh();assert.equal(f.button.disabled,false);assert.equal(f.getCard().dataset.expertiseAvailable,'1');});
for(const mode of ['throw','http','missing'])test('refresh failure '+mode+' fails closed',async()=>{const f=fixture();f.setMode(mode);await f.refresh();assert.equal(f.getCard().dataset.expertiseAvailable,'0');assert.equal(f.button.disabled,true);assert.match(f.row.textContent,/indisponible/);await f.submit();assert.equal(f.requests(),1);});
test('refresh never unlocks in-flight bulk admission',async()=>{const f=fixture();const submitting=f.submit();assert.equal(f.button.disabled,true);await f.refresh();assert.equal(f.button.disabled,true);f.release();await submitting;assert.equal(f.button.disabled,false);});
test('offline during admission stays blocked after completion',async()=>{const f=fixture();const submitting=f.submit();f.setMode('throw');await f.refresh();f.release();await submitting;assert.equal(f.button.disabled,true);assert.equal(f.getCard().dataset.expertiseAvailable,'0');});
test('hidden catalogue does not poll',async()=>{const f=fixture();f.document.visibilityState='hidden';await f.refresh();assert.equal(f.requests(),0);});
