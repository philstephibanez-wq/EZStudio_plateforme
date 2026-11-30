"""Deterministic JSONL transport repair; never repairs musical content."""
import json,re
from urllib.parse import urlsplit

def unique(pairs):
    out={}
    for key,value in pairs:
        if key in out: raise ValueError('duplicate_key')
        out[key]=value
    return out

def reject_constant(value):
    raise ValueError('nonfinite')

def normalize(raw):
    lines=[]; changes=[]
    for n,line in enumerate(raw.splitlines(keepends=True),1):
        if not line.strip():
            lines.append(line); continue
        try:
            obj=json.loads(line.lstrip('\ufeff') if n==1 else line,object_pairs_hook=unique,parse_constant=reject_constant)
        except (ValueError,TypeError):
            return raw,[] # never partially repair malformed transport
        if not isinstance(obj,dict): return raw,[]
        edits=[]
        if 'item' in obj:
            if 'item_id' in obj: return raw,[]
            obj['item_id']=obj.pop('item'); edits.append('item_to_item_id')
        if isinstance(obj.get('sources'),list):
            for i,source in enumerate(obj['sources']):
                if not isinstance(source,str): continue
                # Only the exact single-link wrappers seen in the bridge response.
                match=re.fullmatch(r'\(\[[^\[\]\r\n]+\]\((https://[^\s()<>]+)\)\)',source)
                if match is None: match=re.fullmatch(r'\[[^\[\]\r\n]+\]\((https://[^\s()<>]+)\)',source)
                if match:
                    candidate=match[1]
                    try:
                        u=urlsplit(candidate)
                        if not u.hostname or u.username or u.password: continue
                    except ValueError: continue
                    obj['sources'][i]=candidate; edits.append(f'source_{i}_markdown_unwrapped')
        if edits:
            changes.append({'line':n,'item_id':obj.get('item_id'),'operations':edits})
            lines.append(json.dumps(obj,ensure_ascii=False,allow_nan=False)+'\n')
        else: lines.append(line)
    return ''.join(lines),changes
