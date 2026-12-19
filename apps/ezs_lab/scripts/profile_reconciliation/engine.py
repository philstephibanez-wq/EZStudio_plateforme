"""Offline, conservative PROFILE reconciliation; no network or preset writes."""
import json, math, hashlib, re
from urllib.parse import urlsplit
from decimal import Decimal
from qualification import qualify, unit
from normalizer import normalize
IDS=('1a','1b','1c','2','3','4','5','5a','5b','6','7','8','9')
DOC={'1','1a','1b','1c','5a','5b','6'}
def unique(pairs):
    out={}
    for k,v in pairs:
        if k in out: raise ValueError('duplicate_key')
        out[k]=v
    return out

def number(v): return type(v) in (float,int) and math.isfinite(v) and v>0

def url(v):
    if not isinstance(v,str) or any(c.isspace() for c in v): return False
    try:
        u=urlsplit(v); return u.scheme=='https' and bool(u.hostname) and not u.username and not u.password
    except ValueError: return False

def parse_detailed(raw):
    items={}; errors=[]; seen=set(); invalid=set(); global_error=False
    for n,line in enumerate(raw.lstrip('\ufeff').splitlines(),1):
        if not line.strip(): continue
        i=None
        try:
            x=json.loads(line,object_pairs_hook=unique,parse_constant=lambda _: (_ for _ in ()).throw(ValueError('nonfinite')))
            if not isinstance(x,dict) or not {'item_id','valeur','sources'}<=x.keys() or x.keys()-{'item_id','valeur','sources','commentaire'}: raise ValueError('structure')
            i=x['item_id']; v=x['valeur']; s=x['sources']
            if not isinstance(i,str) or i not in (*IDS,'1'): raise ValueError('unknown_item')
            if i in seen: raise ValueError('duplicate_item')
            seen.add(i)
            # item 1 = identification fournie par l'utilisateur (titre/artiste) : pas de source documentaire requise.
            if not isinstance(s,list) or not all(url(u) for u in s) or (v is not None and not s and i != '1'): raise ValueError('sources')
            if 'commentaire' in x and not isinstance(x['commentaire'],str): raise ValueError('commentaire')
            if v is not None:
                if i=='2' and not number(v): raise ValueError('duration')
                if i=='3' and not (isinstance(v,dict) and number(v.get('numerator')) and number(v.get('denominator'))): raise ValueError('meter')
                if i=='4' and not (isinstance(v,dict) and set(v)=={'bpm','unit'} and number(v['bpm']) and isinstance(v['unit'],str) and v['unit'].strip()): raise ValueError('tempo')
                if i=='5' and not (isinstance(v,dict) and isinstance(v.get('tonic'),str) and isinstance(v.get('mode'),str)): raise ValueError('key')
                if i=='1' and not (isinstance(v,dict) and isinstance(v.get('title'),str) and isinstance(v.get('artist'),str)): raise ValueError('recording')
                if i in {'1a','1b','1c','6','8','9'} and not isinstance(v,list): raise ValueError('list')
                if i=='7' and not (isinstance(v,str) and v.strip()): raise ValueError('label')
            items[i]=x
        except (ValueError,TypeError,OverflowError) as e:
            errors.append(f'ligne {n}: {e}')
            if isinstance(i,str) and i in ('1',*IDS):
                invalid.add(i); items.pop(i,None)
            else: global_error=True
    if not items: errors.append('expertise vide'); global_error=True
    return items,errors,invalid,global_error

def parse(raw):
    items,errors,_,_=parse_detailed(raw); return items,errors

def reconcile(result,raw):
    normalized, repairs = normalize(raw)
    refs,errors,invalid,global_error=parse_detailed(normalized); rows=[]
    for i in ('1',*IDS):
        ref=refs.get(i)
        # 5a/5b (capo, accordage) : documentaires, JAMAIS présents dans le résultat d'analyse.
        lab=result['items'].get(i); v=lab['value'] if lab is not None else None
        r=ref['valeur'] if ref else None
        state='documentary' if i in DOC else 'pending'; verdict=None; detail='Sans verdict scientifique' if i in DOC else 'Règle scientifique non activée'; delta=None
        if global_error or i in invalid: state='invalid'; detail='Référence invalide : aucun verdict' + (' ; '+ ' | '.join(errors)[:1000] if errors else '')
        elif i not in DOC:
            if ref is None: state='missing'; detail='ITEM absent de l’expertise'
            elif r is None: state='undocumented'; verdict='NON DOCUMENTÉ'; detail='Référence non documentée'
            elif lab['state']!='known': state='lab_unknown'; detail='Résultat LAB non établi'
            else:
                if i=='2' and number(v): delta=str(Decimal(str(v))-Decimal(str(r)))+' s'
                elif i=='3' and isinstance(v,dict) and isinstance(r,dict) and number(r.get('numerator')): delta=f"{v.get('numerator')}/{v.get('denominator')} ↔ {r.get('numerator')}/{r.get('denominator')}"
                elif i=='4' and isinstance(v,dict) and isinstance(r,dict):
                    a=unit(v.get('unit')); b=unit(r.get('unit'))
                    if a and b and number(v.get('bpm')): delta=str(Decimal(str(v['bpm']))*(Decimal(a.numerator)/Decimal(a.denominator))/(Decimal(b.numerator)/Decimal(b.denominator))-Decimal(str(r['bpm'])))+' BPM (unité référence)'
                    else: detail='Unité métrique non comparable'
                elif i in {'7','8','9'}: detail='Taxonomie, couverture et cardinalité à qualifier'
                state='not_comparable'
                if i in {'2','3','4','5'} and delta is not None: detail='Écart calculé ; règle et version à qualifier'
        rows.append(dict(item_id=i,state=state,verdict=verdict,detail=detail,delta=delta,reference=ref))
    return qualify(result, {'schema':'ezstudio.profile.reconciliation.v2','run_id':result['run_id'],'song_id':result['song_id'],'audio_sha256':result['audio_sha256'],'reference_sha256':hashlib.sha256(raw.encode()).hexdigest(),'errors':errors,'normalization':repairs,'rows':rows}, refs)
