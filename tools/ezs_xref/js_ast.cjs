'use strict';
// Static parsing only: do not import or execute the analysed sources.
const fs = require('node:fs');
const crypto = require('node:crypto');
const ts = require(process.env.EZS_XREF_TYPESCRIPT || 'typescript');
const paths = JSON.parse(fs.readFileSync(0, 'utf8'));
for (const path of paths) {
  const text = fs.readFileSync(path, 'utf8');
  const sf = ts.createSourceFile(path, text, ts.ScriptTarget.Latest, true);
  const defs = [], refs = [], fingerprints = [], bindings = [];
  const line = n => sf.getLineAndCharacterOfPosition(n.getStart(sf)).line + 1;
  const nameOf = n => n && (ts.isIdentifier(n) || ts.isPrivateIdentifier(n) || (ts.isStringLiteral(n) && /^[A-Za-z_$][\w$-]{0,127}$/.test(n.text))) ? n.text : null;
  function digest(body, anonym) {
    const names = new Map(), parts = [], raw = [];
    function walk(n) {
      if (ts.isIdentifier(n)) {
        if (!names.has(n.text)) names.set(n.text, names.size);
        parts.push(['identifier', names.get(n.text)]);
        raw.push(['identifier', n.text]);
      } else {
        const children = n.getChildren(sf);
        parts.push(['kind', n.kind]);
        raw.push(['kind', n.kind]);
        if (children.length) children.forEach(walk);
        else {
          parts.push(['token', n.getText(sf)]);
          raw.push(['token', n.getText(sf)]);
        }
      }
      parts.push(['end']);
      raw.push(['end']);
    }
    walk(body);
    // XREF 1.0.3-R1: anonymous bodies (<callback>) are closures over local state;
    // their textual similarity never implies a refactorable duplicate; no fingerprint.
    // Short named bodies keep raw identifiers, so distinct trivial accessors no
    // longer collide while literally identical small helpers still do.
    if (anonym) return null;
    return crypto.createHash('sha256').update(JSON.stringify(parts.length < 10 ? raw : parts)).digest('hex');
  }
  function visit(n) {
    let name = null, kind = null;
    if (ts.isFunctionDeclaration(n) || ts.isMethodDeclaration(n) || ts.isGetAccessorDeclaration(n) || ts.isSetAccessorDeclaration(n)) {
      name = nameOf(n.name); kind = 'function';
    } else if (ts.isClassDeclaration(n)) { name = nameOf(n.name); kind = 'class'; }
    else if (ts.isVariableDeclaration(n)) { name = nameOf(n.name); kind = n.initializer && (ts.isArrowFunction(n.initializer) || ts.isFunctionExpression(n.initializer)) ? 'function' : 'binding'; }
    if (name && kind) defs.push([name, line(n), kind]);
    if (ts.isFunctionLike(n) && n.body) {
      let label = nameOf(n.name) || nameOf(n.parent && n.parent.name);
      if (!label) label = '<callback>';
      if (label !== '<callback>' && !name && !ts.isVariableDeclaration(n.parent) && (ts.isArrowFunction(n) || ts.isFunctionExpression(n))) {
        defs.push([label, line(n), 'function']);
      }
      const fp = digest(n.body, label === '<callback>');
      if (fp !== null) fingerprints.push([line(n), label, 'js_ast_body_candidate', fp]);
    }
    if (ts.isIdentifier(n) || ts.isPrivateIdentifier(n)) refs.push([n.text, line(n)]);
    if (ts.isCallExpression(n)) {
      const callee = n.expression;
      const member = ts.isPropertyAccessExpression(callee) ? callee.name.text : nameOf(callee);
      const arg = n.arguments[0];
      if (arg && ts.isStringLiteralLike(arg)) {
        if (member === '$' || member === 'jQuery' || member === 'find' || member === 'querySelector' || member === 'querySelectorAll') {
          for (const match of arg.text.matchAll(/[.#]([A-Za-z_][\w-]*)/g)) bindings.push([line(n), 'selector_candidate', match[1]]);
        }
        if (['on','one','off','addEventListener','removeEventListener','trigger'].includes(member)) {
          for (const event of arg.text.split(/\s+/)) if (/^[A-Za-z][\w.:-]*$/.test(event)) bindings.push([line(n), 'event_candidate', event]);
        }
      }
    }
    ts.forEachChild(n, visit);
  }
  visit(sf);
  console.log(JSON.stringify({path, defs, refs, fingerprints, bindings, parse_errors: sf.parseDiagnostics.length}));
}
