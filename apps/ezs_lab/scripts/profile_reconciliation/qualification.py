"""Documentary comparison, not recording certification. No mutation of LAB inputs."""
import re, math, unicodedata
from decimal import Decimal, ROUND_HALF_UP
from fractions import Fraction
from pathlib import Path
import hashlib, json
from jsonschema import Draft202012Validator

def load_config(root):
    raw=(root/'shared/config/profile/qualification.json').read_bytes().replace(b'\r\n',b'\n')
    schema_raw=(root/'shared/contracts/profile-qualification.v1.schema.json').read_bytes()
    def strict(pairs):
        d={}
        for k,v in pairs:
            if k in d:raise ValueError('duplicate configuration key: '+k)
            d[k]=v
        return d
    cfg=json.loads(raw,object_pairs_hook=strict)
    Draft202012Validator(json.loads(schema_raw,object_pairs_hook=strict)).validate(cfg)
    tol=Fraction(cfg['tempo']['tolerance_relative'])
    if not 0 <= tol < 1 or any(Fraction(v)<=0 for v in cfg['tempo']['units'].values()):raise ValueError('invalid metric configuration')
    roles=set(cfg['vocals']['roles']); lead=set(cfg['vocals']['lead_roles'])
    if not lead <= roles:raise ValueError('invalid lead roles')
    for k in ('aliases','extended_aliases'):
        a=cfg['vocals'][k]; b=cfg['instruments'][k]
        if set(a)&set(b) or not set(a.values())<=roles or set(b.values())&roles:raise ValueError('ambiguous taxonomy')
    if not set(cfg['instruments']['family_aliases'].values())<=set(cfg['instruments']['families']):raise ValueError('unknown family')
    re.compile(cfg['documentary']['person_credit_pattern'])
    for k in ('role_patterns','instrument_patterns'):
        for pattern in cfg['documentary'][k].values():re.compile(pattern)
    return cfg,hashlib.sha256(raw).hexdigest()

HERE=Path(__file__).resolve().parent
ROOT=HERE.parents[3] if HERE.name=='profile_reconciliation' else HERE
CONFIG,CONFIG_SHA256=load_config(ROOT)
RULES=CONFIG['revision']+'+'+CONFIG_SHA256
TEMPO_SOURCE=CONFIG['tempo']['source']
TEMPO_TOL=Fraction(CONFIG['tempo']['tolerance_relative'])
NOTES=CONFIG['tonality']['notes']
MODES=CONFIG['tonality']['modes']
def norm(s):
    if not isinstance(s,str):return ''
    return ' '.join(''.join(c for c in unicodedata.normalize('NFKD',s.casefold()) if not unicodedata.combining(c)).split())
def key(tonic,mode):
    if not isinstance(tonic,str) or not isinstance(mode,str):return None
    t=norm(tonic).replace('♯','#').replace('♭','b').replace(' diese','#').replace(' bemol','b').replace(' sharp','#').replace(' flat','b')
    m=re.fullmatch(r'('+ '|'.join(re.escape(n) for n in sorted(NOTES,key=len,reverse=True))+r')\s*([#b]{0,2})',t)
    mode=MODES.get(mode.strip().casefold())
    if not m or mode is None:return None
    return ((NOTES[m[1]]+m[2].count('#')-m[2].count('b'))%12,mode)
def reference_key(s):
    if not isinstance(s,str):return None
    s=re.sub(r'^(?:tonalit[ée]\s+(?:de|en)|key of|en)\s+', '', s.strip(), flags=re.I)
    m=re.fullmatch(r'(.+?)\s*(major|minor|majeur|mineur|maj|min|m)',s,re.I)
    if m:return key(m[1],m[2])
    # Uppercase chord/key symbol alone does not establish a mode.
    return None
def meter(v):
    if isinstance(v,str):
        m=re.fullmatch(r'\s*([1-9]\d*)\s*/\s*([1-9]\d*)\s*',v)
        if not m:return None
        v={'numerator':int(m[1]),'denominator':int(m[2])}
    if not isinstance(v,dict):return None
    a,b=v.get('numerator'),v.get('denominator')
    return (a,b) if type(a) is int and a>0 and type(b) is int and b in CONFIG['meter']['denominators'] else None
def num(v):
    if type(v) not in (int,float) or not math.isfinite(v) or v<=0:return None
    return Fraction(str(v))
UNITS={k:Fraction(v) for k,v in CONFIG["tempo"]["units"].items()}
def unit(s):return UNITS.get(norm(s).replace('_',' ').replace('-',' '))
def identity(result,refs,report):
    if any(x['item_id']=='1' and x['state']=='invalid' for x in report['rows']):return None
    if '1' not in refs:return 'documentary_only'
    lab=result['items']['1']; ref=refs['1']; v=ref.get('valeur')
    if lab['state']!='known' or not isinstance(v,dict) or not ref.get('sources'):return None
    a=lab['value']; av=a.get('recording_version'); bv=v.get('recording_version')
    if a.get('title')!=v.get('title') or a.get('artists')!=v.get('artists'):return None
    if not isinstance(av,str) or not av.strip() or av!=bv:return None
    return 'recording_version'
# Explicit equivalences only; no family-to-instrument equivalence or fuzzy matching.
ALIASES={**CONFIG["vocals"]["aliases"], **CONFIG["instruments"]["aliases"]}
ROLES=set(CONFIG["vocals"]["roles"])
LEAD_ROLES=set(CONFIG["vocals"]["lead_roles"])
def label(s,i):
    a=ALIASES.get(norm(s).replace('_',' '))
    if i=='7':return a if a in LEAD_ROLES else None
    if i=='8':return a if a in ROLES-LEAD_ROLES else None
    return a if a and a not in ROLES else None
def parts(i,v,r):
    if not isinstance(v,dict) or not isinstance(v.get('entries'),list):return None,'Structure LAB non comparable',{}
    refs=[r] if i=='7' and isinstance(r,str) else r
    if not isinstance(refs,list) or not all(isinstance(x,str) and x.strip() for x in refs):return None,'Référence non comparable (libellés attendus)',{}
    expected={label(x,i) for x in refs}; unknown=[x for x in refs if label(x,i) is None]
    present=set(); possible=set(); unmapped=[]
    for entry in v['entries']:
        if not isinstance(entry,dict):return None,'Entrée LAB invalide',{}
        raw=entry.get('instrument') if i=='9' else entry.get('role'); a=label(raw,i)
        if a is None:unmapped.append(raw);continue
        if entry.get('presence')=='present':present.add(a)
        else:possible.add(a)
    expected.discard(None); missing=expected-present; extra=present-expected
    details={'confirmed':sorted(expected&present),'missing_from_confirmed':sorted(missing),'additional_confirmed':sorted(extra),'possible':sorted(possible),'unmapped_reference':unknown,'unmapped_lab':unmapped,'lab_coverage':v.get('coverage')}
    if unknown:return None,'Libellés documentaires hors taxonomie explicite ; comparaison partielle',details
    complete=v.get('coverage')=='complete' and not unmapped and not (possible-present)
    if not refs:
        if i=='7':return None,'Rôle principal non documenté',details
        if present:return False,'Liste documentaire explicitement vide, présence LAB confirmée',details
        if complete:return True,'Absence concordante ; couverture LAB complète',details
        return None,'Absence LAB non démontrée',details
    if not missing:return True,'Présences documentées confirmées ; exhaustivité documentaire non présumée',details
    if complete:return False,'Présences documentées manquantes dans une couverture LAB complète',details
    return None,'Présences non confirmées ; couverture LAB insuffisante ou détection possible',details

def _qualify_r4d(result,report,refs):
    report['qualification_revision']=RULES
    report['qualification_config_sha256']=CONFIG_SHA256
    report['qualification_config_revision']=CONFIG['revision']
    scope=identity(result,refs,report)
    for row in report['rows']:
        i=row['item_id']
        if i not in '2345789' or row['state']!='not_comparable':continue
        if scope is None:row['detail']+=' ; identité documentaire invalide, incomplète ou contradictoire';continue
        v=result['items'][i]['value']; r=row['reference']['valeur']; verdict=None; info={}; detail='Référence ou résultat non comparable'
        if i=='2':
            a,b=num(v),num(r)
            if a is not None and b is not None:
                info={'exact_difference_seconds':str(float(a-b))}
                if a==b:verdict=True;detail='Durées numériques identiques ; aucune tolérance supposée'
                elif CONFIG['documentary']['duration_integer_display_agreement'] and type(r) is int and Decimal(str(v)).quantize(Decimal('1'), rounding=ROUND_HALF_UP)==Decimal(r):
                    verdict=True;detail='Concordance à la seconde affichée (arrondi au plus proche) ; pas de tolérance scientifique ni certification de version';info['method']='integer_second_display_agreement'
                else:detail='Écart de durée ; précision de référence et tolérance non établies, aucun verdict négatif'
        elif i=='3':
            a,b=meter(v),meter(r)
            if a is not None and b is not None:verdict=a==b;detail='Comparaison exacte des signatures rythmiques'
        elif i=='4':
            if isinstance(v,dict) and isinstance(r,dict):
                a,b=num(v.get('primary_bpm')),num(r.get('bpm')); u,w=unit(v.get('beat_unit')),unit(r.get('unite'))
                if a is not None and b is not None and u and w:
                    converted=a*u/w; error=abs(converted-b)/b; verdict=error<=TEMPO_TOL
                    info={'method':'single_tempo_relative_error_mir_eval_hit_adaptation','tolerance_relative':float(TEMPO_TOL),'rule_source':TEMPO_SOURCE,'converted_bpm':float(converted),'relative_error':float(error),'reference_unit':r['unite']}
                    row['delta']=f'{float(converted-b):.6g} BPM (unité référence)';detail='Écart relatif à unité métrique identique ; seuil configuré issu de mir_eval (critère hit adapté à un seul tempo)'
                else:detail='Pulsation principale ou unité métrique non établie ; tracker seul non substitué'
        elif i=='5':
            if isinstance(v,dict):
                a,b=key(v.get('tonic'),v.get('mode')),reference_key(r)
                if a is not None and b is not None:
                    verdict=a==b; detail='Comparaison fondamentale enharmonique et mode'; row['delta']=f'{v.get("tonic")} {v.get("mode")} ↔ {r}'
        else:verdict,detail,info=parts(i,v,r)
        if info:row['comparison']=info
        row['detail']=detail+(' ; version exacte non établie, comparaison documentaire' if scope=='documentary_only' else ' ; version concordante')
        if verdict is not None:
            row.update(state='qualified',verdict='BON' if verdict else 'FAUX',scope=scope)
            if i in '789':row['comparison']['scope']='documented_presence_not_exhaustive'
    return report


# Documentary family claims are existential, never claims of an exact subtype.
# Reference taxonomy: https://musicbrainz.org/doc/Instrument and
# https://musicbrainz.org/instruments . Local explicit bilingual crosswalk.
TAXONOMY_SOURCE=CONFIG["instruments"]["source"]
EXTRA_ALIASES={**CONFIG["vocals"]["extended_aliases"], **CONFIG["instruments"]["extended_aliases"]}
FAMILIES={k:set(v) for k,v in CONFIG["instruments"]["families"].items()}
FAMILY_LABELS=CONFIG["instruments"]["family_aliases"]
def extended_label(raw,i):
    old=label(raw,i)
    if old:return old
    x=EXTRA_ALIASES.get(norm(raw).replace('_',' ').replace('-',' '))
    if i=='8':return x if x in ROLES-LEAD_ROLES else None
    if i=='7':return None
    return x if x and x not in ROLES else None

def family(raw):return FAMILY_LABELS.get(norm(raw))

def extended_parts(i,v,r):
    if not isinstance(v,dict) or not isinstance(v.get('entries'),list) or not isinstance(r,list) or not r:return None
    if not all(isinstance(x,str) and x.strip() for x in r):return None
    matches=[]; missing=[]; unknown=[]
    for raw in r:
        specific=extended_label(raw,i); group=family(raw) if i=='9' else None
        if specific is None and group is None:unknown.append(raw);continue
        hits=[]
        for entry in v['entries']:
            if not isinstance(entry,dict) or entry.get('presence')!='present':continue
            val=entry.get('instrument') if i=='9' else entry.get('role')
            canonical=extended_label(val,i)
            if specific is not None and canonical==specific: hits.append(val)
            elif group is not None and (canonical in FAMILIES[group] or family(val)==group or (val is None and family(entry.get('family'))==group)):
                hits.append(val if val is not None else entry['family'])
        if hits:matches.append({'reference':raw,'confirmed_by':hits,'level':'family' if group else 'specific'})
        else:missing.append(raw)
    return {'matches':matches,'unconfirmed':missing,'unmapped_reference':unknown,'lab_coverage':v.get('coverage'),'scope':'documented_presence_not_exhaustive','taxonomy_source':TAXONOMY_SOURCE}

def _qualify_r4e(result,report,refs):
    report=_qualify_r4d(result,report,refs)
    scope=identity(result,refs,report)
    if scope is None:return report
    for row in report['rows']:
        i=row['item_id']
        if row.get('state')!='not_comparable' or i not in ('3','5','8','9'):continue
        v=result['items'][i]['value']; r=row['reference']['valeur']; verdict=None
        if i=='3':
            aliases=CONFIG['meter']['aliases']
            a=meter(v); b=meter(aliases.get(norm(r),r))
            if a is not None and b is not None:verdict=a==b;detail='Signature rythmique explicite normalisée'
        elif i=='5' and isinstance(v,dict) and isinstance(r,str):
            # Parenthesized mode and French tonalité prefix are explicit, not inferred.
            cleaned=re.sub(r'\s*\((major|minor|majeur|mineur)\)\s*$',r' \1',r,flags=re.I)
            cleaned=re.sub(r'^(?:tonalit[ée]|key)\s*:\s*','',cleaned,flags=re.I)
            a,b=key(v.get('tonic'),v.get('mode')),reference_key(cleaned)
            if a is not None and b is not None:verdict=a==b;detail='Fondamentale et mode explicites normalisés'
        elif i in ('8','9'):
            info=extended_parts(i,v,r)
            if info is not None:
                row['comparison_extended']=info
                if info['matches'] and not info['unconfirmed'] and not info['unmapped_reference']:
                    verdict=True;detail='Présences documentées confirmées par correspondance explicite ; famille non assimilée à un sous-type'
        if verdict is not None:
            row.update(state='qualified',verdict='BON' if verdict else 'FAUX',scope=scope,detail=detail+(' ; version exacte non établie, comparaison documentaire' if scope=='documentary_only' else ' ; version concordante'))
    return report

# Corpus R4E: explicit principal signature, redundant notation, and credited roles.
def corpus_meter(raw):
    m=re.fullmatch(r'\s*(\d+\s*/\s*\d+)\s*(?:dominant)?\s*,\s*avec (?:des mesures(?: ponctuelles)?|une mesure) (?:à|de) (\d+/\d+)(?: et (?:à )?(\d+/\d+))?(?: dans le couplet)?\s*',raw,re.I) if isinstance(raw,str) else None
    if not m:return None
    a=meter(m[1]); others=[meter(x) for x in m.groups()[1:] if x]
    return (a,others) if a and all(others) else None

def corpus_key(raw):
    if not isinstance(raw,str):return None
    m=re.fullmatch(r'(.+?)\s*\(([^()]+)\)',raw)
    if not m:return None
    a=reference_key(m[1]); b=reference_key(m[2].removesuffix(' par enharmonie'))
    if b is None and a and a[1]=='major' and re.fullmatch(r'[A-G][#b]?',m[2]):b=key(m[2], 'major')
    return a if a is not None and a==b else None

def credited_label(raw,i):
    if not isinstance(raw,str):return None
    # Explicit role after a credit separator, or instrument before a credit separator.
    candidates=[raw]
    if CONFIG['documentary']['credit_separator'] in raw:
        left,right=raw.split(CONFIG['documentary']['credit_separator'],1);candidates.append(right if i=='8' else left)
    m=re.fullmatch(r'(.+?)\s*\(([^()]+)\)',raw)
    if m and (i=='8' or re.fullmatch(CONFIG['documentary']['person_credit_pattern'],m[2])):candidates.append(m[2] if i=='8' else m[1])
    for c in candidates:
        n=norm(c).replace('’',"'")
        a=extended_label(c,i)
        if a:return a
        if i=='8':
            if n in CONFIG['documentary']['role_aliases']:return CONFIG['documentary']['role_aliases'][n]
            for canonical,pattern in CONFIG['documentary']['role_patterns'].items():
                if re.fullmatch(pattern,n):return canonical
        else:
            for canonical,pattern in CONFIG['documentary']['instrument_patterns'].items():
                if re.fullmatch(pattern,n):return canonical
    return None

def qualify(result,report,refs):
    report=_qualify_r4e(result,report,refs); scope=identity(result,refs,report)
    if scope is None:return report
    for row in report['rows']:
        i=row['item_id']
        if row.get('state')!='not_comparable':continue
        v=result['items'][i]['value']; r=row['reference']['valeur']; verdict=None
        if i=='3':
            parsed=corpus_meter(r); a=meter(v)
            if parsed and a:
                principal,others=parsed
                row['comparison']={'principal_reference':principal,'secondary_signatures':others,'method':'principal_signature_only'}
                if a==principal:verdict=True; detail='Signature principale concordante ; changements ponctuels non évalués'
                else:row['detail']+=' ; référence à plusieurs signatures, divergence globale non établie'
        elif i=='5' and isinstance(v,dict):
            a=key(v.get('tonic'),v.get('mode')); b=corpus_key(r)
            if a is not None and b is not None:verdict=a==b;detail='Tonalité explicite et notation complémentaire concordantes'
        elif i in ('8','9') and isinstance(v,dict) and isinstance(r,list):
            evidence=[]
            for raw in r:
                canon=credited_label(raw,i)
                hits=[e.get('presence') for e in v.get('entries',[]) if isinstance(e,dict) and e.get('presence') in ('present','possible','inconclusive') and canon and extended_label(e.get('role' if i=='8' else 'instrument'),i)==canon]
                evidence.append({'reference':raw,'canonical':canon,'lab_presence':sorted(set(hits))})
            row['corpus_evidence']=evidence
            if evidence and all('present' in e['lab_presence'] for e in evidence):
                verdict=True;detail='Rôles ou instruments crédités confirmés ; identités et cardinalité non évaluées'
            else:row['detail']+=' ; crédits analysés, présences possibles non assimilées à des confirmations'
        if verdict is not None:row.update(state='qualified',verdict='BON' if verdict else 'FAUX',scope=scope,detail=detail+(' ; version exacte non établie, comparaison documentaire' if scope=='documentary_only' else ' ; version concordante'))
    return report
