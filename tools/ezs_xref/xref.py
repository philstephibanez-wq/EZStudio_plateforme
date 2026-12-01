#!/usr/bin/env python3
"""EZS_XREF R1: static candidate index; no automatic source deletion."""
import argparse, ast, collections, contextlib, datetime, hashlib, json, os, re, shutil, sqlite3, subprocess, sys, tempfile, time
from pathlib import Path

VERSION = '1.0.3-R1'
HOME = Path(__file__).resolve().parent
ROOT = HOME.parent.parent
REPORT_REMOTE = 'philstephibanez-wq/ezstudio_run_reports'
PLATFORM_REMOTE = 'philstephibanez-wq/ezstudio_plateforme'
REPORT_BRANCH = 'xref-reports'
IDENT = re.compile(r'[A-Za-z_$][\w$]*', re.ASCII)
SUPPORTED = {'.php','.py','.js','.mjs','.cjs','.ts','.twig','.html','.css','.sql','.ps1','.psm1','.vbs','.cmd','.yaml','.yml','.json','.xml','.ini','.toml','.md'}
EXCLUDED = {'vendor','node_modules','__pycache__','.git','runtime','logs','diagnostics','.venv','venv'}
SCHEMA = '''CREATE TABLE metadata(key TEXT PRIMARY KEY,value TEXT NOT NULL);
CREATE TABLE files(path TEXT PRIMARY KEY,sha256 TEXT,language TEXT,status TEXT NOT NULL,scope TEXT NOT NULL);
CREATE TABLE symbols(id INTEGER PRIMARY KEY,path TEXT NOT NULL,line INTEGER NOT NULL,name TEXT NOT NULL,kind TEXT NOT NULL,method TEXT NOT NULL);
CREATE INDEX symbols_name ON symbols(name);
CREATE TABLE refs(symbol_id INTEGER NOT NULL,path TEXT NOT NULL,line INTEGER NOT NULL,method TEXT NOT NULL,ambiguity INTEGER NOT NULL,scope TEXT NOT NULL,PRIMARY KEY(symbol_id,path,line,method));
CREATE INDEX refs_path ON refs(path);
CREATE TABLE function_fingerprints(path TEXT,line INTEGER,name TEXT,language TEXT,method TEXT,digest TEXT);
-- XREF 1.0.3-R1: test-scope files legitimately duplicate stubs; excluded from duplicates.
CREATE VIEW duplicates AS SELECT f.* FROM function_fingerprints f JOIN files fi ON fi.path=f.path JOIN (SELECT f2.digest AS dg,f2.method AS me,f2.language AS la FROM function_fingerprints f2 JOIN files fi2 ON fi2.path=f2.path WHERE fi2.scope NOT IN ('test') GROUP BY f2.digest,f2.method,f2.language HAVING count(*)>1) d ON f.digest=d.dg AND f.method=d.me AND f.language=d.la WHERE fi.scope NOT IN ('test');
CREATE TABLE dynamic_bindings(path TEXT,line INTEGER,kind TEXT,target TEXT);
CREATE VIEW where_used AS SELECT s.id,s.path,s.line,s.name,s.kind,s.method,f.scope,
 COUNT(DISTINCT r.path || char(0) || r.line) AS incoming,
 COUNT(DISTINCT CASE WHEN r.scope='production' THEN r.path || char(0) || r.line END) AS production_incoming
 FROM symbols s JOIN files f ON f.path=s.path LEFT JOIN refs r ON r.symbol_id=s.id GROUP BY s.id;
CREATE VIEW dead_candidates AS SELECT * FROM where_used WHERE production_incoming=0 AND scope='production';
'''

def git(root,*args,check=True):
    env=os.environ.copy()
    for key in ('GIT_DIR','GIT_WORK_TREE','GIT_INDEX_FILE','GIT_COMMON_DIR','GIT_OBJECT_DIRECTORY','GIT_ALTERNATE_OBJECT_DIRECTORIES','GIT_PREFIX'):env.pop(key,None)
    p=subprocess.run(['git','-C',str(root),*args],stdout=subprocess.PIPE,stderr=subprocess.PIPE,check=False,env=env)
    if check and p.returncode: raise RuntimeError(f'git {args[0]} failed ({p.returncode})')
    return p.stdout

def files(root):
    raw=git(root,'ls-files','-z','--cached','--others','--exclude-standard')
    return sorted(set(os.fsdecode(x) for x in raw.split(b'\0') if x))

def classification(path):
    p=Path(path); parts={x.lower() for x in p.parts}; n=p.name.lower()
    if n.startswith('.env') or 'secrets' in parts or n.endswith(('.pem','.key','.pfx','.p12')): return 'sensitive_excluded'
    # Installed copies and generated stubs are not sources (XREF 1.0.2-R1):
    # public/shared/ holds the deployed copies of shared/assets/ (byte-identical by
    # install design), and config/reference.php is a Symfony-generated stub.
    # public/assets/ is NOT excluded: those files have no other source in the repo.
    posix=p.as_posix().lower()
    if posix.startswith('public/shared/'): return 'installed_copy_excluded'
    if n=='reference.php' and p.parent.name.lower()=='config': return 'generated_excluded'
    # Runtime namespaces under source roots are application code, not generated state.
    source_runtime = p.as_posix().lower().startswith(('shared/src/runtime/','apps/ezs_lab/python/ezstudio/runtime/'))
    runtime_excluded = 'runtime' in parts and not source_runtime
    if parts & (EXCLUDED - {'runtime'}) or runtime_excluded or n.endswith(('.min.js','.min.css')) or n.startswith(('jquery.min','bootstrap.min')): return 'third_party_or_runtime_excluded'
    if p.suffix.lower() not in SUPPORTED and path not in ('bin/console','bin/phpunit'): return 'unsupported_inventory_only'
    return 'indexed'

def source_scope(path):
    p=Path(path); parts=[x.lower() for x in p.parts]; n=p.name.lower()
    if path.startswith('tools/ezs_xref/'): return 'tooling'
    if any(x in ('tests','test','fixtures','__tests__') for x in parts) or n.startswith('test_') or n.endswith(('test.php','.test.js','.test.cjs','.spec.js')): return 'test'
    if p.suffix.lower()=='.md' or 'docs' in parts: return 'documentation'
    return 'production'

def py_defs(text):
    out=[]; tree=ast.parse(text); refs=[]
    for node in ast.walk(tree):
        if isinstance(node,(ast.FunctionDef,ast.AsyncFunctionDef,ast.ClassDef)):
            out.append((node.name,node.lineno,'class' if isinstance(node,ast.ClassDef) else 'function'))
        elif isinstance(node,ast.Name) and isinstance(node.ctx,ast.Load): refs.append((node.id,node.lineno))
        elif isinstance(node,ast.Attribute): refs.append((node.attr,node.lineno))
        elif isinstance(node,ast.alias): refs.append((node.name.split('.')[-1],node.lineno))
    for node in tree.body:
        targets=node.targets if isinstance(node,ast.Assign) else [node.target] if isinstance(node,ast.AnnAssign) else []
        for target in targets:
            if isinstance(target,ast.Name):out.append((target.id,target.lineno,'binding'))
        if isinstance(node,(ast.Import,ast.ImportFrom)):
            for alias in node.names:
                if alias.name!='*':out.append((alias.asname or alias.name.split('.')[0 if isinstance(node,ast.Import) else -1],alias.lineno,'import'))
    return out,refs

def lexical_defs(text,ext):
    patterns={
      '.js':[(r'\b(?:async\s+)?function\s+([\w$]+)','function'),(r'\bclass\s+([\w$]+)','class'),(r'\b(?:const|let|var)\s+([\w$]+)','binding')],
      '.ps1':[(r'(?im)^\s*function\s+([\w-]+)','function')],
      '.sql':[(r'(?i)\bCREATE\s+(TABLE|VIEW|INDEX)\s+(?:IF\s+NOT\s+EXISTS\s+)?["`\[]?([\w]+)','sql')],
      '.css':[(r'(?<![\w-])\.([A-Za-z_][\w-]*)\s*[^{};]*\{','css_class')],
      '.html':[(r'\bid\s*=\s*["\']([\w-]+)["\']','html_id')],
      '.twig':[(r'\bid\s*=\s*["\']([\w-]+)["\']','html_id'),(r'\{%\s*(?:macro|block)\s+([\w]+)','twig_symbol')],
    }
    ext='.js' if ext in ('.mjs','.cjs','.ts') else ext
    return [(m.group(2) if k=='sql' else m.group(1),text.count('\n',0,m.start())+1,k) for pat,k in patterns.get(ext,[]) for m in re.finditer(pat,text)]

def tokens(text):
    # Broad lexical evidence intentionally includes strings/comments: conservative candidates.
    for line,content in enumerate(text.splitlines(),1):
        for m in re.finditer(r'[A-Za-z_$][\w$-]*',content,re.ASCII):
            yield m.group().lstrip('$'),line

def fingerprints(text,ext):
    if ext=='.py':
        try: tree=ast.parse(text)
        except SyntaxError: return
        for node in ast.walk(tree):
            if not isinstance(node,(ast.FunctionDef,ast.AsyncFunctionDef)): continue
            body=node.body[:]
            if body and isinstance(body[0],ast.Expr) and isinstance(body[0].value,ast.Constant) and isinstance(body[0].value.value,str): body=body[1:]
            if not body: continue
            # XREF 1.0.3-R1: short bodies keep raw names, so distinct trivial
            # accessors no longer collide while identical small helpers still do.
            raw_dump=ast.dump(ast.Module(body=body,type_ignores=[]),include_attributes=False)
            if sum(1 for _ in ast.walk(ast.Module(body=body,type_ignores=[])))<10:
                yield node.lineno,node.name,'python_ast_body_candidate',hashlib.sha256(raw_dump.encode()).hexdigest();continue
            names={}
            class Normal(ast.NodeTransformer):
                def visit_Name(self,n):
                    n.id=names.setdefault(n.id,'v'+str(len(names)));return n
            import copy
            normalized=Normal().visit(ast.Module(body=copy.deepcopy(body),type_ignores=[]))
            yield node.lineno,node.name,'python_ast_body_candidate',hashlib.sha256(ast.dump(normalized,include_attributes=False).encode()).hexdigest()
    elif ext in ('.js','.mjs','.cjs','.ts','.ps1'):
        # Heuristic only: brace bodies with strings/comments treated as indivisible tokens.
        pat=r'''(?is)\bfunction\s+&?\s*([\w$-]+)\s*(?:\([^{}]*?\)\s*)?(?::\s*[?\w\\|&]+\s*)?\{'''
        tok=re.compile(r"//[^\n]*|/\*[\s\S]*?\*/|\#[^\n]*|\"(?:\\.|[^\"\\])*\"|'(?:\\.|[^'\\])*'|[A-Za-z_$][\w$]*|\d+(?:\.\d+)?|[^\s]")
        for m in re.finditer(pat,text):
            depth=1;parts=[];raw=[];names={}
            for t in tok.finditer(text,m.end()):
                v=t.group()
                if v=='{':depth+=1
                elif v=='}':
                    depth-=1
                    if depth==0:break
                if v.startswith(('//','/*','#')):continue
                if IDENT.fullmatch(v) and v not in {'return','if','else','for','while','throw','new','true','false','null','let','var','const','foreach','try','catch','await','yield'}:
                    raw.append(v)
                    v=names.setdefault(v,'v'+str(len(names)))
                else:raw.append(v)
                parts.append(v)
            if depth==0 and len(parts)>=1:
                # XREF 1.0.3-R1: short bodies keep raw tokens, so distinct trivial
                # bodies (getters, tiny handlers) no longer collide while literally
                # identical small helpers still do.
                yield text.count('\n',0,m.start())+1,m.group(1),'brace_body_candidate',hashlib.sha256(json.dumps(parts if len(parts)>=10 else raw).encode()).hexdigest()

def run_php(root,paths):
    if not paths: return {}
    php=os.environ.get('EZS_PHP_CLI') or shutil.which('php')
    if not php: raise RuntimeError('PHP CLI unavailable; configure EZS_PHP_CLI')
    probe=subprocess.run([php,'-r','echo PHP_SAPI;'],capture_output=True,check=True)
    if probe.stdout.strip()!=b'cli': raise RuntimeError('EZS_PHP_CLI must point to PHP CLI')
    p=subprocess.run([php,str(HOME/'php_tokens.php')],cwd=root,input=json.dumps(paths).encode(),capture_output=True,check=True)
    return {r['path']:r for r in map(json.loads,p.stdout.decode('utf-8').splitlines())}

def run_js(root,paths):
    if not paths: return {},None
    node=shutil.which('node')
    if not node: return {},'node_unavailable'
    env=os.environ.copy()
    # Use installed TypeScript, never download or execute analysed sources.
    bundled=root/'var'/'xref'/'deps'/'typescript.js'
    candidates=[env.get('EZS_XREF_TYPESCRIPT'),str(bundled),str(root/'node_modules'/'typescript'), 'typescript']
    if os.name=='nt' and env.get('APPDATA'): candidates.append(str(Path(env['APPDATA'])/'npm'/'node_modules'/'typescript'))
    npm=shutil.which('npm')
    if npm and not bundled.is_file():
        try:
            g=subprocess.run([npm,'root','-g'],capture_output=True,timeout=10)
            if g.returncode==0: candidates.append(str(Path(os.fsdecode(g.stdout).strip())/'typescript'))
        except (OSError,subprocess.TimeoutExpired): pass
    for candidate in filter(None,candidates):
        env['EZS_XREF_TYPESCRIPT']=candidate
        probe=subprocess.run([node,'-e','require(process.env.EZS_XREF_TYPESCRIPT)'],cwd=HOME,env=env,capture_output=True)
        if probe.returncode==0: break
    else: return {},'typescript_unavailable'
    p=subprocess.run([node,str(HOME/'js_ast.cjs')],cwd=root,env=env,input=json.dumps(paths).encode(),capture_output=True)
    if p.returncode: raise RuntimeError('JavaScript analyser failed')
    return {r['path']:r for r in map(json.loads,p.stdout.decode('utf-8').splitlines())},None

def inventory_state(root):
    result=[]
    for rel in files(root):
        p=root/rel; status=classification(rel); digest=None
        if p.is_symlink(): status='symlink_excluded'
        elif not p.is_file():status='missing'
        elif status=='indexed':
            try:
                raw=p.read_bytes();raw.decode('utf-8-sig');digest=hashlib.sha256(raw).hexdigest()
            except (OSError,UnicodeError):status='read_error'
        result.append((rel,digest,p.suffix.lower() or 'script',status,source_scope(rel)))
    return result

def fingerprint(inventory):
    return hashlib.sha256(json.dumps(inventory,ensure_ascii=True,separators=(',',':')).encode()).hexdigest()

@contextlib.contextmanager
def lock(path):
    path.parent.mkdir(parents=True,exist_ok=True)
    with path.open('a+b') as f:
        f.seek(0,2)
        if f.tell()==0: f.write(b'0');f.flush()
        f.seek(0)
        if os.name=='nt':
            import msvcrt
            for _ in range(120):
                try: msvcrt.locking(f.fileno(),msvcrt.LK_NBLCK,1);break
                except OSError: time.sleep(.25)
            else: raise RuntimeError('XREF lock timeout')
        else:
            import fcntl
            fcntl.flock(f,fcntl.LOCK_EX)
        try: yield
        finally:
            f.seek(0)
            if os.name=='nt': msvcrt.locking(f.fileno(),msvcrt.LK_UNLCK,1)
            else: fcntl.flock(f,fcntl.LOCK_UN)

def refresh(root,output,test=None):
    root=root.resolve(); output=output.resolve(); output.parent.mkdir(parents=True,exist_ok=True)
    with lock(output.with_suffix('.lock')):
        return _refresh(root,output,test)

def _refresh(root,output,test):
    inventory=inventory_state(root);paths=[x[0] for x in inventory];texts={};php_paths=[];js_paths=[];failures=[]
    for rel,digest,ext,status,scope in inventory:
        if status=='read_error':failures.append(rel)
        if status!='indexed':continue
        raw=(root/rel).read_bytes()
        if hashlib.sha256(raw).hexdigest()!=digest:raise RuntimeError('source changed during indexing: '+rel)
        texts[rel]=raw.decode('utf-8-sig')
        if ext=='.php' or rel in ('bin/console','bin/phpunit'):php_paths.append(rel)
        elif ext in ('.js','.mjs','.cjs','.ts'):js_paths.append(rel)
    php=run_php(root,php_paths);js,js_warning=run_js(root,js_paths)
    if set(php)!=set(php_paths) or (js_warning is None and set(js)!=set(js_paths)):raise RuntimeError('analyser inventory mismatch')
    defs=[];evidence=[];fingerprints_all=[];bindings=[]
    for rel,text in texts.items():
        ext=Path(rel).suffix.lower();method='lexical_candidate';fp=[]
        if rel in php:
            d=php[rel]['defs'];method='php_token'
            evidence.extend((n,rel,l,'php_token_candidate') for n,l in php[rel]['refs']);fp=php[rel]['fingerprints']
            if php[rel].get('parse_error'):failures.append(rel)
        elif rel in js:
            d=js[rel]['defs'];method='js_ast';fp=js[rel]['fingerprints']
            evidence.extend((n,rel,l,'js_ast_candidate') for n,l in js[rel]['refs'])
            bindings.extend((rel,l,k,t) for l,k,t in js[rel]['bindings'])
            if js[rel]['parse_errors']:failures.append(rel)
        elif ext=='.py':
            try:
                d,pr=py_defs(text);method='python_ast'
                evidence.extend((n,rel,l,'python_ast_candidate') for n,l in pr);fp=list(fingerprints(text,ext))
            except SyntaxError:d=[];failures.append(rel)
        else:
            d=lexical_defs(text,ext);fp=list(fingerprints(text,ext))
            if ext in ('.js','.mjs','.cjs','.ts'):
                for match in re.finditer(r'''(?:\$|jQuery)\(\s*["']([.#][A-Za-z_][\w-]*)["']''',text):bindings.append((rel,text.count('\n',0,match.start())+1,'selector_lexical_candidate',match.group(1)[1:]))
                for match in re.finditer(r'''\.on\(\s*["']([A-Za-z][\w.:-]*)["']''',text):bindings.append((rel,text.count('\n',0,match.start())+1,'event_lexical_candidate',match.group(1)))
        defs.extend((rel,l,n,k,method) for n,l,k in d if n)
        fingerprints_all.extend((rel,l,n,ext,m,h) for l,n,m,h in fp)
    if inventory!=inventory_state(root):raise RuntimeError('source inventory changed during indexing')
    # Deterministic IDs and de-duplicated declarations.
    defs=sorted(set(defs));index=collections.defaultdict(list);definitions=set()
    for i,(p,l,n,k,m) in enumerate(defs,1):index[n].append(i);definitions.add((p,l,n))
    for rel,text in texts.items():
        evidence.extend((n,rel,l,'lexical_candidate') for n,l in tokens(text) if n in index)
    current_fingerprint=fingerprint(inventory)
    old_results={}
    if output.is_file():
        try:
            with contextlib.closing(sqlite3.connect(output.resolve().as_uri()+'?mode=ro',uri=True)) as old:
                old_meta=dict(old.execute('SELECT key,value FROM metadata'))
                if json.loads(old_meta.get('source_fingerprint','null'))==current_fingerprint:
                    old_results=json.loads(old_meta.get('test_results','{}'))
        except (sqlite3.Error,ValueError):pass
    if test:
        test=dict(test,source_unchanged=test.get('before_fingerprint')==current_fingerprint)
        old_results[test['kind']]=test
    fd,tmp=tempfile.mkstemp(prefix='xref-',suffix='.sqlite',dir=output.parent);os.close(fd)
    try:
        c=sqlite3.connect(tmp)
        try:
            c.executescript(SCHEMA)
            c.executemany('INSERT INTO files VALUES (?,?,?,?,?)',inventory)
            c.executemany('INSERT INTO symbols(path,line,name,kind,method) VALUES (?,?,?,?,?)',defs)
            c.executemany('INSERT INTO function_fingerprints VALUES (?,?,?,?,?,?)',fingerprints_all)
            c.executemany('INSERT INTO dynamic_bindings VALUES (?,?,?,?)',bindings)
            refs=set()
            for n,p,l,m in evidence:
                ids=index.get(n,[])
                if (p,l,n) in definitions: continue
                for i in ids: refs.add((i,p,l,m,len(ids),source_scope(p)))
            c.executemany('INSERT INTO refs VALUES (?,?,?,?,?,?)',sorted(refs))
            # Refuse to misrepresent unresolved dynamic dispatch as proof of dead code.
            summary={'schema':'ezs.xref.r1','version':VERSION,'head':git(root,'rev-parse','HEAD').decode().strip(),'source_fingerprint':current_fingerprint,'at_utc':datetime.datetime.now(datetime.timezone.utc).isoformat(),'files':len(inventory),'indexed':len(texts),'inventory_status':dict(collections.Counter(x[3] for x in inventory)),'symbols':len(defs),'candidate_refs':len(refs),'zero_reference_candidates':c.execute('SELECT count(*) FROM dead_candidates').fetchone()[0],'duplicate_candidates':c.execute('SELECT count(*) FROM duplicates').fetchone()[0],'analysis_errors':sorted(set(failures)),'test':test,'test_results':old_results,'javascript_ast_files':len(js),'javascript_warning':js_warning,'dynamic_bindings':len(bindings),'resolution':'candidate_only; zero does not establish dead code'}
            c.executemany('INSERT INTO metadata VALUES (?,?)',[(k,json.dumps(v,ensure_ascii=False)) for k,v in summary.items()]);c.commit()
            if c.execute('PRAGMA integrity_check').fetchone()[0]!='ok': raise RuntimeError('SQLite integrity check failed')
        finally: c.close()
        os.replace(tmp,output)
    finally: Path(tmp).unlink(missing_ok=True)
    print(json.dumps(summary,ensure_ascii=True));return summary

def export_report(db,target):
    target.mkdir(parents=True,exist_ok=True)
    # Never publish source text, environment values, command arguments, test logs or audio.
    with contextlib.closing(sqlite3.connect(db.resolve().as_uri()+'?mode=ro',uri=True)) as c:
        c.row_factory=sqlite3.Row
        summary={r['key']:json.loads(r['value']) for r in c.execute('SELECT * FROM metadata')}
        (target/'summary.json').write_text(json.dumps(summary,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
        manifest={}
        queries=[('symbols','SELECT * FROM where_used ORDER BY name,id','name'),('references','SELECT * FROM refs ORDER BY symbol_id,path,line,method','symbol_id'),('dead_candidates','SELECT * FROM dead_candidates ORDER BY name,id','name'),('files',"SELECT path,language,status,scope FROM files WHERE status!='sensitive_excluded' ORDER BY path",'path'),('duplicates','SELECT * FROM duplicates ORDER BY digest,path,line','digest'),('dynamic_bindings','SELECT * FROM dynamic_bindings ORDER BY path,line','path')]
        for name,query,key in queries:
            pages=[];f=None;size=0;count=0
            try:
                for r in c.execute(query):
                    raw=(json.dumps(dict(r),ensure_ascii=False)+'\n').encode('utf-8')
                    if f is None or size+len(raw)>512000:
                        if f:f.close()
                        filename=f'{name}-{len(pages)+1:04d}.jsonl';f=(target/filename).open('wb');size=0
                        pages.append({'file':filename,'first':r[key],'last':r[key],'rows':0})
                    f.write(raw);size+=len(raw);count+=1;pages[-1]['last']=r[key];pages[-1]['rows']+=1
            finally:
                if f:f.close()
            manifest[name]={'rows':count,'pages':pages}
        (target/'manifest.json').write_text(json.dumps(manifest,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')

def publish(db,repo):
    repo=repo.resolve()
    if not (repo/'.git').exists():raise RuntimeError('report repository not found: '+str(repo))
    allowed=('https://github.com/'+REPORT_REMOTE,'git@github.com:'+REPORT_REMOTE,'ssh://git@github.com/'+REPORT_REMOTE)
    for args in [('remote','get-url','origin'),('remote','get-url','--push','origin')]:
        if git(repo,*args).decode().strip().lower().removesuffix('.git') not in allowed:raise RuntimeError('report origin mismatch')
    with lock(repo/'.git'/'ezs-xref-publish.lock'):
        if git(repo,'status','--porcelain'):raise RuntimeError('report repository not clean; no publication performed')
        branch=git(repo,'symbolic-ref','--short','HEAD').decode().strip()
        if branch not in ('main','master'):raise RuntimeError('report branch must be main or master')
        git(repo,'fetch','origin',f'refs/heads/{branch}:refs/remotes/origin/{branch}')
        remote=f'refs/remotes/origin/{branch}'
        if subprocess.run(['git','-C',str(repo),'merge-base','--is-ancestor',remote,'HEAD']).returncode:raise RuntimeError('report repository behind/diverged; no publication performed')
        # Never publish unrelated local commits, even if the working tree is clean.
        for commit in git(repo,'rev-list',remote+'..HEAD').decode().splitlines():
            changed=git(repo,'diff-tree','--root','-m','--no-commit-id','--name-only','-r','-z',commit).split(b'\0')
            if not any(changed) or any(x and not x.startswith(b'xref/latest/') for x in changed):raise RuntimeError('unpublished non-XREF commits; no publication performed')
        target=repo/'xref'/'latest'
        if target.is_symlink() or target.parent.is_symlink():raise RuntimeError('report path is a symlink')
        with tempfile.TemporaryDirectory(prefix='ezs-xref-report-') as td:
            staging=Path(td)/'latest'
            with lock(db.with_suffix('.lock')):export_report(db,staging)
            # Replace only the explicitly owned report subtree; preserve old snapshot until export completes.
            backup=Path(td)/'old'
            if target.exists():shutil.copytree(target,backup)
            try:
                if target.exists():shutil.rmtree(target)
                shutil.copytree(staging,target)
                git(repo,'add','--','xref/latest')
                if git(repo,'diff','--cached','--name-only'):
                    git(repo,'commit','-m','chore(xref): refresh latest reference index','--','xref/latest')
            except BaseException:
                if target.exists():shutil.rmtree(target)
                if backup.exists():shutil.copytree(backup,target)
                git(repo,'reset','-q','HEAD','--','xref/latest',check=False)
                raise
        git(repo,'push','origin',f'HEAD:refs/heads/{branch}')
        print('XREF_PUBLISHED')

def allowed_remote(url,repository):
    return url.strip().lower().removesuffix('.git') in ('https://github.com/'+repository,'git@github.com:'+repository,'ssh://git@github.com/'+repository)

def publish_branch(root,db):
    remote=git(root,'remote','get-url','origin').decode().strip()
    if not allowed_remote(remote,PLATFORM_REMOTE):raise RuntimeError('platform origin mismatch; no publication performed')
    # Use a new isolated Git repository. It has no application source objects or refs.
    # The only permitted destination is xref-reports, never master/main.
    with lock(db.with_suffix('.publish.lock')):
        with tempfile.TemporaryDirectory(prefix='ezs-xref-git-') as td:
            repo=Path(td)
            git(repo,'init','-q','-b',REPORT_BRANCH)
            git(repo,'remote','add','origin',remote)
            for key in ('user.name','user.email'):
                value=git(root,'config','--get',key,check=False).decode().strip()
                if value:git(repo,'config',key,value)
            remote_ref='refs/heads/'+REPORT_BRANCH
            remote_rows=git(repo,'ls-remote','--heads','origin',remote_ref)
            if remote_rows:
                fetched='refs/remotes/origin/'+REPORT_BRANCH
                git(repo,'fetch','--depth=1','origin',remote_ref+':'+fetched)
                for item in git(repo,'ls-tree','-r','-z',fetched).split(b'\0'):
                    if not item:continue
                    meta,path=item.split(b'\t',1)
                    if not meta.startswith((b'100644 blob ',b'100755 blob ')) or not path.startswith(b'xref/latest/'):
                        raise RuntimeError('report branch contains non-XREF content; refusing publication')
                git(repo,'checkout','-q','-B',REPORT_BRANCH,fetched)
            target=repo/'xref'/'latest'
            if target.exists():shutil.rmtree(target)
            with lock(db.with_suffix('.lock')):export_report(db,target)
            git(repo,'add','--','xref/latest')
            if git(repo,'diff','--cached','--name-only'):
                git(repo,'commit','-m','chore(xref): refresh latest reference index','--','xref/latest')
            git(repo,'push','origin','HEAD:'+remote_ref)
            print('XREF_PUBLISHED_BRANCH='+REPORT_BRANCH)

def main(argv=None):
    p=argparse.ArgumentParser();p.add_argument('--root',type=Path,default=ROOT);p.add_argument('--db',type=Path);p.add_argument('--reports',type=Path,default=Path(os.environ['EZS_XREF_REPORTS']) if os.environ.get('EZS_XREF_REPORTS') else None);p.add_argument('--local-only',action='store_true',default=os.environ.get('EZS_XREF_LOCAL_ONLY')=='1')
    sub=p.add_subparsers(dest='action',required=True);sub.add_parser('refresh');run=sub.add_parser('run');run.add_argument('--kind',choices=['php','python','js','other'],required=True);run.add_argument('command',nargs=argparse.REMAINDER);q=sub.add_parser('where');q.add_argument('name');sub.add_parser('publish');x=sub.add_parser('export');x.add_argument('destination',type=Path);u=sub.add_parser('uses');u.add_argument('path');sub.add_parser('dead');sub.add_parser('duplicates')
    a=p.parse_args(argv);root=a.root.resolve();db=a.db or root/'var'/'xref'/'EZS_XREF.sqlite';reports=a.reports;test_rc=0
    try:
        if a.action in ('where','uses','dead','duplicates'):
            with contextlib.closing(sqlite3.connect(db.resolve().as_uri()+'?mode=ro',uri=True)) as c:
                c.row_factory=sqlite3.Row
                queries={'where':('SELECT s.name,s.path AS definition,s.line AS definition_line,r.path,r.line,r.method,r.ambiguity,r.scope FROM symbols s LEFT JOIN refs r ON r.symbol_id=s.id WHERE s.name=?',(getattr(a,'name',None),)), 'uses':('SELECT s.name,s.path AS definition,s.line AS definition_line,r.* FROM refs r JOIN symbols s ON s.id=r.symbol_id WHERE r.path=?',(getattr(a,'path',None),)), 'dead':('SELECT * FROM dead_candidates',()),'duplicates':('SELECT * FROM duplicates ORDER BY digest,path,line',())}
                for r in c.execute(*queries[a.action]):print(json.dumps(dict(r),ensure_ascii=True))
            return 0
        if a.action=='publish':
            if reports:publish(db,reports)
            else:publish_branch(root,db)
            return 0
        if a.action=='export':export_report(db,a.destination);return 0
        test=None
        if a.action=='run':
            cmd=a.command[1:] if a.command[:1]==['--'] else a.command
            if not cmd:raise RuntimeError('missing test command')
            before=fingerprint(inventory_state(root))
            try:test_rc=subprocess.run(cmd,cwd=root).returncode
            except OSError:test_rc=127
            except KeyboardInterrupt:test_rc=130
            if test_rc<0:test_rc=128-test_rc
            test={'kind':a.kind,'exit_code':test_rc,'passed':test_rc==0,'before_fingerprint':before,'finished_at_utc':datetime.datetime.now(datetime.timezone.utc).isoformat()}
        s=refresh(root,db,test)
        if s['javascript_warning']:print('XREF_JS_FALLBACK: '+s['javascript_warning'],file=sys.stderr)
        if not a.local_only:
            if reports:publish(db,reports)
            else:publish_branch(root,db)
        else:print('XREF_LOCAL_ONLY',file=sys.stderr)
        return test_rc or (2 if s['analysis_errors'] or s['javascript_warning'] or (s['test'] and not s['test']['source_unchanged']) else 0)
    except Exception as e:
        print('XREF_FAILED: '+str(e),file=sys.stderr);return test_rc or 2

if __name__=='__main__':raise SystemExit(main())
