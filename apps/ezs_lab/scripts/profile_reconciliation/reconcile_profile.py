"""Explicit offline command. No database changes unless --apply."""
import argparse, hashlib, json, sqlite3, sys
from pathlib import Path
from contextlib import closing
from engine import reconcile
from qualification import RULES
from documentary import merge
from jsonschema import Draft202012Validator
SCHEMA='''CREATE TABLE IF NOT EXISTS profile_reconciliations_v2 (
 song_id INTEGER NOT NULL, source_run_id INTEGER NOT NULL, prompt_revision_id INTEGER NOT NULL,
 reference_sha256 TEXT NOT NULL, result_sha256 TEXT NOT NULL, report_json TEXT NOT NULL,
 created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(song_id,source_run_id,prompt_revision_id,reference_sha256,result_sha256))'''
SCHEMA_R4=SCHEMA.replace('profile_reconciliations_v2','profile_reconciliations_v4').replace(' created_at TEXT', ' qualification_revision TEXT NOT NULL, created_at TEXT').replace('reference_sha256,result_sha256))','reference_sha256,result_sha256,qualification_revision))')
QUERY='''SELECT e.song_id,e.source_run_id,e.prompt_revision_id,e.jsonl,s.audio_sha256,o.audio_sha256 FROM profile_gemini_results e JOIN songs s ON s.id=e.song_id JOIN scientific_runs r ON r.id=e.source_run_id AND r.item='profile' AND r.state='done' JOIN songs o ON o.id=r.song_id ORDER BY e.song_id,e.source_run_id,e.prompt_revision_id'''
def encode(x): return json.dumps(x,ensure_ascii=False,sort_keys=True,allow_nan=False)
def run(db,reader,apply=False,documentary_schema=None, only=None):
    with closing(sqlite3.connect(db.as_uri()+('?mode=rw' if apply else '?mode=ro'),uri=True)) as c, c:
        if not apply: c.execute('PRAGMA query_only=ON')
        c.execute('BEGIN IMMEDIATE' if apply else 'BEGIN')
        records=c.execute(QUERY).fetchall()
        # Garde-fou orphelin : uniquement en réconciliation GLOBALE (sans --only).
        # En mode --only (appel du job après persistance), les orphelins historiques
        # (chansons supprimées) ne doivent pas faire échouer la réconciliation ciblée.
        if only is None and len(records)!=c.execute('SELECT count(*) FROM profile_gemini_results').fetchone()[0]: raise ValueError('expertise_orphan')
        if only is not None: records=[x for x in records if tuple(x[:3])==only]
        if only is not None and len(records)!=1: raise ValueError("expertise_not_found")
        if apply: c.execute(SCHEMA_R4)
        reports=[]
        for song,rid,prompt,raw,sha,origin in records:
            if not sha or sha!=origin: raise ValueError('audio_identity_mismatch')
            result=reader(rid)
            if result['audio_sha256']!=sha or result['run_id']!=rid: raise ValueError('projection_identity_mismatch')
            report=dict(reconcile(result,raw),expertise_song_id=song,prompt_revision_id=prompt)
            digest=hashlib.sha256(encode(result).encode()).hexdigest()
            report['result_sha256']=digest
            if documentary_schema is not None:
                validator=Draft202012Validator(documentary_schema)
                for target in sorted({song,result['song_id']}):
                    row=c.execute('SELECT profile_documentary_json,audio_sha256 FROM songs WHERE id=?',(target,)).fetchone()
                    if row is None or row[1]!=sha: raise ValueError('documentary_identity_mismatch')
                    old=json.loads(row[0]) if row[0] is not None else None
                    if old is not None: validator.validate(old)
                    doc,changes=merge(old,report,song,prompt)
                    validator.validate(doc)
                    if apply and any(x['state']=='enriched' for x in changes):
                        c.execute('UPDATE songs SET profile_documentary_json=? WHERE id=? AND audio_sha256=?',(encode(doc),target,sha))
                    report.setdefault('documentary_changes',[]).append({'song_id':target,'changes':changes})
            reports.append(report)
            if apply: c.execute('INSERT OR IGNORE INTO profile_reconciliations_v4(song_id,source_run_id,prompt_revision_id,reference_sha256,result_sha256,report_json,qualification_revision) VALUES(?,?,?,?,?,?,?)',(song,rid,prompt,report['reference_sha256'],digest,encode(report),RULES))
        return reports

def main():
    p=argparse.ArgumentParser(); p.add_argument('--root',required=True,type=Path); p.add_argument('--apply',action='store_true'); p.add_argument('--backup',type=Path); p.add_argument('--only',nargs=3,type=int); a=p.parse_args()
    root=a.root.resolve(strict=True); db=(root/'data/databases/EZS_Lab.sqlite').resolve(strict=True)
    if sys.version_info[:2] not in ((3,13),(3,14)): raise SystemExit('Python 3.13 ou 3.14 requis')
    lab=root/'apps/ezs_lab'; sys.path.insert(0,str(lab/'python/ezs_science/pipeline/profile')); from result_projection import read_result
    if a.apply and not a.only:
        if not a.backup and not a.only: raise SystemExit('--backup obligatoire')
        dest=a.backup.resolve()
        if dest.exists() or dest.is_relative_to(root): raise SystemExit('Sauvegarde nouvelle hors dépôt obligatoire')
        with closing(sqlite3.connect(db.as_uri()+'?mode=ro',uri=True)) as src, closing(sqlite3.connect(dest)) as dst, dst:
            src.backup(dst)
            if dst.execute('PRAGMA integrity_check').fetchone()[0]!='ok': raise ValueError('backup_integrity')
    reports=run(db,lambda rid:read_result(db,rid,lab/'schemas'),a.apply,json.loads((lab/'schemas/profile-documentary.v1.schema.json').read_text(encoding='utf8')),tuple(a.only) if a.only else None)
    print('EZS_RECONCILIATION_'+('APPLY' if a.apply else 'CHECK')+'_OK',len(reports))
if __name__=='__main__': main()
