"""Merge only sourced documentary credits into the existing canonical schema."""
import json, copy
FIELDS={'1a':'lyricists','1b':'composers','1c':'arrangers'}
def merge(current, report, song, prompt):
    doc=copy.deepcopy(current) if current is not None else {'schema':'ezstudio.profile.documentary.v1', **{f:{'state':'unknown','value':None,'provenance':[]} for f in ('recording_version',*FIELDS.values())}}
    changes=[]
    for row in report['rows']:
        ident=row['item_id']; ref=row.get('reference')
        if ident not in FIELDS or row['state']!='documentary' or not ref or not ref.get('sources'): continue
        value=ref.get('valeur')
        if isinstance(value,str): value=[value]
        if not isinstance(value,list) or not value or not all(isinstance(x,str) and x.strip() for x in value): continue
        value=list(dict.fromkeys(x.strip() for x in value))
        field=FIELDS[ident]; old=doc[field]
        if old['state']=='not_applicable': continue
        if old['state']=='known' and set(old['value'])!=set(value):
            changes.append({'item_id':ident,'state':'conflict'}); continue
        provenance=[{'kind':'documentary','ref':u} for u in ref['sources']]
        provenance.append({'kind':'documentary','ref':f"profile_chatgpt_results:{song}:{report['run_id']}:{prompt}:{report['reference_sha256']}:{report['audio_sha256']}"})
        new={'state':'known','value':old['value'] if old['state']=='known' else value,'provenance':old['provenance'][: ]}
        for p in provenance:
            if p not in new['provenance']: new['provenance'].append(p)
        if new!=old: doc[field]=new; changes.append({'item_id':ident,'state':'enriched'})
    return doc,changes
