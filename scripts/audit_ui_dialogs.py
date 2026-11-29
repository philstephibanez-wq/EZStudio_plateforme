"""Read-only architectural inventory. Strict mode is a migration gate, not a parser."""
import argparse, json, pathlib, re, subprocess
RULES={
 'native':r'(?<![\w.])(?:window\s*\.\s*)?(?:alert|confirm|prompt)\s*\(',
 'html-dialog':r'<dialog\b|createElement\s*\(\s*[\"\']dialog[\"\']|\.showModal\s*\(',
 'local-modal':r'\.\s*(?:dialog|modal)\s*\(|(?:new\s+)?bootstrap\s*\.\s*(?:Modal|Toast)\b|data-bs-toggle\s*=\s*[\"\']modal|ezs-confirm-',
 'shared-call':r'EZS\s*\.\s*ui\s*\.',
 'review-notification':r'addFlash\s*\(|role\s*=\s*[\"\']alert|data-confirm|setInterval\s*\(|setTimeout\s*\(',
}
ALLOW={'public/shared/js/ezs-dialog.js','public/shared/css/ezs-dialog.css','shared/assets/js/ezs-dialog.js','shared/assets/css/ezs-dialog.css'}
EXCLUDED={'vendor','node_modules','var','runtime','data','dist','build','.git'}
def scan(path, content):
 return [{'path':path,'line':i,'rule':rule,'blocking':rule in {'native','html-dialog','local-modal'} and path not in ALLOW,'excerpt':line.strip()[:240]} for i,line in enumerate(content.splitlines(),1) for rule,pattern in RULES.items() if re.search(pattern,line,re.I)]
def inventory(root):
 raw=subprocess.check_output(['git','-C',str(root),'ls-files','-z','--cached','--others','--exclude-standard'])
 files=sorted(set(raw.decode('utf-8').split('\0'))-{''}); rows=[]; errors=[]; count=0
 for name in files:
  p=pathlib.PurePosixPath(name)
  if set(p.parts)&EXCLUDED or p.suffix.lower() not in {'.js','.ts','.twig','.html','.php','.css'} or name.endswith('.min.js'):continue
  f=root/name
  if not f.is_file():continue
  count+=1
  try:rows.extend(scan(name,f.read_text(encoding='utf-8-sig')))
  except (OSError,UnicodeError) as e:errors.append({'path':name,'error':str(e)})
 return {'head':subprocess.check_output(['git','-C',str(root),'rev-parse','HEAD'],text=True).strip(),'files':count,'findings':rows,'errors':errors,'blocking':sum(r['blocking'] for r in rows)}
def main():
 p=argparse.ArgumentParser();p.add_argument('--root',required=True,type=pathlib.Path);p.add_argument('--report',required=True,type=pathlib.Path);p.add_argument('--strict',action='store_true');a=p.parse_args();root=a.root.resolve(strict=True);report=a.report.resolve()
 if report.is_relative_to(root):p.error('Report must be outside repository')
 result=inventory(root)
 with report.open('x',encoding='utf-8') as f:json.dump(result,f,ensure_ascii=False,indent=2)
 print('FILES',result['files'],'BLOCKING',result['blocking'],'ERRORS',len(result['errors']),'REPORT',report)
 return 1 if result['errors'] or (a.strict and result['blocking']) else 0
if __name__=='__main__':raise SystemExit(main())
