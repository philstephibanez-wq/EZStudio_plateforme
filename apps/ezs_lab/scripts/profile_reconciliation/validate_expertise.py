"""Offline admission validator. Raw response remains unchanged on success."""
import sys,json
from normalizer import normalize,valid_source
from engine import parse_detailed, IDS


def text(v):return isinstance(v,str) and bool(v.strip())
def labels(v):return isinstance(v,list) and all(text(x) for x in v)


def validate(raw):
    normalized, repairs=normalize(raw)
    items, errors, invalid, global_error=parse_detailed(normalized)
    missing=set(IDS)-items.keys()
    if missing:errors.append('ITEMS manquants : '+','.join(sorted(missing)))
    for i,item in items.items():
        v=item['valeur']
        if not all(valid_source(s) for s in item['sources']):errors.append('ITEM '+i+' : URL HTTPS invalide')
        if v is None: continue  # valeur null acceptée telle quelle : la FIFO ne bloque jamais sur le contenu
        if i in ('1a','1b','1c') and not (text(v) or labels(v)):
            errors.append('ITEM '+i+' : crédits invalides')
        if i in ('8','9') and not labels(v):errors.append('ITEM '+i+' : libellés invalides')
        if i=='6':
            # Keep the older documented string/list forms; enriched prompt uses an object.
            if not (text(v) or labels(v) or (isinstance(v,dict) and set(v)=={'genre','sous_genre'} and text(v['genre']) and (v['sous_genre'] is None or text(v['sous_genre']) or labels(v['sous_genre'])))):
                errors.append('ITEM 6 : classification invalide')
        if i=='1' and not isinstance(v,dict):errors.append('ITEM 1 : identification invalide')
    return {'ok':not (errors or invalid or global_error),'errors':errors,'normalization':repairs}


if __name__=='__main__':
    result=validate(sys.stdin.read())
    print(json.dumps(result,ensure_ascii=False))
    sys.exit(0 if result['ok'] else 2)
