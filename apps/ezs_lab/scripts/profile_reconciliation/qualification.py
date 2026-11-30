"""Documentary comparison, not recording certification. No mutation of LAB inputs."""
import re, math, unicodedata
from decimal import Decimal, ROUND_HALF_UP
from fractions import Fraction
RULES='profile-qualification.r4.4'
TEMPO_SOURCE='https://mir-eval.readthedocs.io/stable/api/tempo.html'
TEMPO_TOL=Fraction(8,100)
NOTES={'c':0,'d':2,'e':4,'f':5,'g':7,'a':9,'b':11,'do':0,'ré':2,'re':2,'mi':4,'fa':5,'sol':7,'la':9,'si':11}
MODES={'major':'major','majeur':'major','minor':'minor','mineur':'minor','maj':'major','min':'minor','m':'minor'}
def norm(s):
    if not isinstance(s,str):return ''
    return ' '.join(''.join(c for c in unicodedata.normalize('NFKD',s.casefold()) if not unicodedata.combining(c)).split())
def key(tonic,mode):
    if not isinstance(tonic,str) or not isinstance(mode,str):return None
    t=norm(tonic).replace('♯','#').replace('♭','b').replace(' diese','#').replace(' bemol','b').replace(' sharp','#').replace(' flat','b')
    m=re.fullmatch(r'(do|re|mi|fa|sol|la|si|[a-g])\s*([#b]{0,2})',t)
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
        m=re.fullmatch(r'\s*([1-9]\d*)\s*/\s*(1|2|4|8|16|32|64)\s*',v)
        if not m:return None
        v={'numerator':int(m[1]),'denominator':int(m[2])}
    if not isinstance(v,dict):return None
    a,b=v.get('numerator'),v.get('denominator')
    return (a,b) if type(a) is int and a>0 and type(b) is int and b in {1,2,4,8,16,32,64} else None
def num(v):
    if type(v) not in (int,float) or not math.isfinite(v) or v<=0:return None
    return Fraction(str(v))
UNITS={}
for scale,aliases in [(1,('quarter','quarter note','noire','♩','1/4 note','1/4','quarter-note pulse','pulsation a la noire')),(Fraction(1,2),('eighth','eighth note','croche','♪','1/8 note','1/8','pulsation a la croche')),(Fraction(3,2),('dotted quarter','dotted quarter note','noire pointee','pulsation a la noire pointee','quarter dotted')),(2,('half','half note','blanche')),(3,('dotted half','dotted half note','blanche pointee')),(4,('whole','whole note','ronde')),(Fraction(1,4),('sixteenth','sixteenth note','double croche')),(Fraction(3,4),('dotted eighth','croche pointee'))]:
    UNITS.update({norm(a).replace('_',' ').replace('-',' '):Fraction(scale) for a in aliases})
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
ALIASES={}
for canonical,labels in {
 'lead':('lead','lead vocal','lead vocals','voix principale','chant principal','chant solo','solo vocal'),
 'duet_lead':('duet lead','duo vocal','duo','duet'),
 'backing':('backing','backing vocals','backing vocal','choeurs','chœurs','voix de soutien'),
 'harmony':('harmony','harmonies','vocal harmonies','harmonies vocales'),
 'choir':('choir','chorale','chorus choir'),
 'narration':('narration','spoken narration','voix narree'),
 'countermelody':('countermelody','contrechant'), 'response':('response','reponse vocale'), 'interjection':('interjection',),
 'acoustic guitar':('acoustic guitar','guitare acoustique'), 'electric guitar':('electric guitar','guitare electrique'),
 'bass guitar':('bass guitar','guitare basse','electric bass','basse electrique'), 'double bass':('double bass','contrebasse'),
 'piano':('piano','acoustic piano','piano acoustique'), 'electric piano':('electric piano','piano electrique'),
 'drums':('drums','drum kit','batterie','drum set'), 'harmonica':('harmonica',), 'mandolin':('mandolin','mandoline'),
 'ukulele':('ukulele',), 'harp':('harp','harpe'), 'violin':('violin','violon'), 'cello':('cello','violoncelle'),
 'accordion':('accordion','accordeon'), 'flute':('flute',), 'trumpet':('trumpet','trompette'), 'saxophone':('saxophone',),
 'organ':('organ','orgue'), 'synthesizer':('synthesizer','synthesiser','synthetiseur'), 'tambourine':('tambourine','tambourin'),
 'banjo':('banjo',), 'clarinet':('clarinet','clarinette'), 'trombone':('trombone',)
}.items():
    for label in (canonical,*labels):ALIASES[norm(label.replace('_',' '))]=canonical
ROLES={'lead','duet_lead','backing','harmony','choir','narration','countermelody','response','interjection'}
def label(s,i):
    a=ALIASES.get(norm(s).replace('_',' '))
    if i=='7':return a if a in {'lead','duet_lead'} else None
    if i=='8':return a if a in ROLES-{'lead','duet_lead'} else None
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

def qualify(result,report,refs):
    report['qualification_revision']=RULES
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
                elif type(r) is int and Decimal(str(v)).quantize(Decimal('1'), rounding=ROUND_HALF_UP)==Decimal(r):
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
                    info={'method':'single_tempo_relative_error_mir_eval_hit_adaptation','tolerance_relative':0.08,'rule_source':TEMPO_SOURCE,'converted_bpm':float(converted),'relative_error':float(error),'reference_unit':r['unite']}
                    row['delta']=f'{float(converted-b):.6g} BPM (unité référence)';detail='Écart relatif à unité métrique identique ; seuil 8 % issu de mir_eval (critère hit adapté à un seul tempo)'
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
