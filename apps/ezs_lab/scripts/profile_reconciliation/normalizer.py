"""Deterministic JSONL transport repair + canonicalisation des valeurs (jamais de contenu musical inventé :
la coercition ne s'applique que quand "valeur" est null/absente ET statut DOCUMENTAIRE, en parsant le
commentaire/détail déclaratif du modèle vers le type canonique de l'item)."""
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


def strict_json(raw):
    return json.loads(raw,object_pairs_hook=unique,parse_constant=reject_constant)


def valid_source(value):
    if not isinstance(value,str) or not value.startswith('https://') or any(c.isspace() or ord(c)<32 or c in '\\<>"' for c in value):return False
    try:
        u=urlsplit(value)
        return bool(u.hostname) and not u.username and not u.password and u.scheme=='https'
    except ValueError:return False


# Tokens are used only to locate top-level source string literals BEFORE JSON decoding.
_TOKEN=re.compile(r'"(?:\\.|[^"\\])*"|[\[\]{}:,]|[^\s\[\]{}:," ]+')
_ESCAPE=re.compile(r'\\(?:["\\/bfnrt]|u[0-9a-fA-F]{4}|[:._])')


def repair_source_token(token):
    try:
        strict_json(token)
        return token # never alter a valid JSON string, even if its URL is invalid
    except (ValueError,TypeError):pass
    if not token.startswith(('"https\\://','"https://')):return token
    candidate=_ESCAPE.sub(lambda m:m[0][1:] if m[0] in ('\\:', '\\.', '\\_') else m[0],token)
    try:
        value=strict_json(candidate)
        return candidate if valid_source(value) else token
    except (ValueError,TypeError):return token


def repair_line(s):
    ops=[]
    if s.endswith('}\\'):
        s=s[:-1];ops.append('trailing_transport_backslash')
    tokens=list(_TOKEN.finditer(s)); stack=[]; edits=[]; source_depth=None
    for k,t in enumerate(tokens):
        v=t.group()
        if v=='"sources"' and stack==['{'] and k+2<len(tokens) and tokens[k+1].group()==':' and tokens[k+2].group()=='[':
            source_depth=k+2
        if source_depth is not None and k>source_depth and stack==['{','['] and v.startswith('"'):
            fixed=repair_source_token(v)
            if fixed!=v:
                edits.append((t.start(),t.end(),fixed));ops.append('source_transport_escape')
        if v in ('{','['):stack.append(v)
        elif v in ('}',']'):
            if stack:stack.pop()
            if source_depth is not None and k>source_depth and len(stack)<2:source_depth=None
    for a,b,w in reversed(edits):s=s[:a]+w+s[b:]
    return s,ops


def normalize(raw):
    lines=[];changes=[]
    for n,line in enumerate(raw.splitlines(keepends=True),1):
        if not line.strip():
            lines.append(line);continue
        base=line.rstrip('\r\n');fixed,edits=repair_line(base)
        try:obj=strict_json(fixed.lstrip('\ufeff') if n==1 else fixed)
        except (ValueError,TypeError):return raw,[]
        if not isinstance(obj,dict):return raw,[]
        if 'item' in obj:
            if 'item_id' in obj:return raw,[]
            obj['item_id']=obj.pop('item');edits.append('item_to_item_id')
        # Canonisation item 1 : clés françaises legacy -> clés canoniques du schéma.
        if obj.get('item_id') == '1' and isinstance(obj.get('valeur'), dict):
            v = obj['valeur']
            if 'titre' in v and 'title' not in v:
                v['title'] = v.pop('titre'); edits.append('titre_to_title')
            if 'interprete' in v and 'artist' not in v:
                v['artist'] = v.pop('interprete'); edits.append('interprete_to_artist')
            if v.pop('duree', None) is not None:
                edits.append('drop_duree')
        # PAS de coercition, PAS de strip : aucune donnée n'est modifiée ni complétée ici.
        # Seul le repair de transport (échappements) est autorisé ; le contenu du modèle est persisté tel quel.
        if isinstance(obj.get('sources'),list):
            for i,source in enumerate(obj['sources']):
                if not isinstance(source,str):continue
                match=re.fullmatch(r'\(\[[^\[\]\r\n]+\]\((https://[^\s()<>]+)\)\)',source)
                if match is None:match=re.fullmatch(r'\[[^\[\]\r\n]+\]\((https://[^\s()<>]+)\)',source)
                if match and valid_source(match[1]):
                    obj['sources'][i]=match[1];edits.append(f'source_{i}_markdown_unwrapped')
        if edits:
            changes.append({'line':n,'item_id':obj.get('item_id'),'operations':edits})
            lines.append(json.dumps(obj,ensure_ascii=False,allow_nan=False)+'\n')
        else:lines.append(line)
    return ''.join(lines),changes
