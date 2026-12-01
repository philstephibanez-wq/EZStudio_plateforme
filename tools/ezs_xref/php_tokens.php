<?php
declare(strict_types=1);
// Native Zend tokenisation. Analysed PHP is never included or executed.
$paths = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach ($paths as $path) {
    $s = file_get_contents($path);
    if ($s === false) { throw new RuntimeException('read_failed'); }
    $tokens = array_values(array_filter(PhpToken::tokenize($s), static fn(PhpToken $t): bool => !$t->is([T_WHITESPACE,T_COMMENT,T_DOC_COMMENT])));
    $defs = []; $refs = []; $fingerprints = []; $parseError = false;
    try { PhpToken::tokenize($s, TOKEN_PARSE); } catch (ParseError) { $parseError = true; }
    $ident = [T_STRING,T_VARIABLE,T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED,T_NAME_RELATIVE];
    foreach ($tokens as $i => $t) {
        if ($t->is($ident)) {
            $parts = explode('\\', ltrim($t->text, '$')); $name = end($parts);
            $refs[] = [$name, $t->line];
        }
        if (!$t->is([T_CLASS,T_INTERFACE,T_TRAIT,T_ENUM,T_FUNCTION])) continue;
        $j = $i + 1;
        if ($t->is(T_FUNCTION) && isset($tokens[$j]) && $tokens[$j]->text === '&') $j++;
        $name = isset($tokens[$j]) && $tokens[$j]->is(T_STRING) ? $tokens[$j]->text : null;
        if ($name !== null) $defs[] = [$name,$tokens[$j]->line,strtolower(substr(token_name($t->id),2))];
        if (!$t->is(T_FUNCTION)) continue;
        // Locate body after parameter list, optional use() and return type.
        $depth = 0; $found = false;
        for ($k = $j; $k < count($tokens); $k++) {
            $v = $tokens[$k]->text;
            if ($v === '(') $depth++;
            elseif ($v === ')') $depth--;
            elseif ($depth === 0 && $v === ';') break;
            elseif ($depth === 0 && $v === '{') { $found = true; break; }
        }
        if (!$found) continue;
        $depth = 1; $parts = []; $rawParts = []; $names = [];
        for ($k++; $k < count($tokens); $k++) {
            $q = $tokens[$k]; $v = $q->text;
            if ($q->id === ord('{') || $q->is([T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES])) $depth++;
            if ($q->id === ord('}') && --$depth === 0) break;
            if ($q->is($ident)) {
                $rawParts[] = [$q->id,$v];
                if (!array_key_exists($v,$names)) $names[$v] = count($names);
                $parts[] = [$q->id,'identifier',$names[$v]];
            } else { $rawParts[] = [$q->id,$v]; $parts[] = [$q->id,$v]; }
        }
        if ($depth === 0 && count($parts) >= 1) {
            // XREF 1.0.3-R1: bodies without any call (no open parenthesis: getters,
            // setters, assignment-only constructors) are DI/plumbing and never
            // refactorable duplicates; no fingerprint. Short bodies keep raw tokens,
            // so structurally-identical but distinct trivial bodies no longer collide,
            // while literally identical small helpers still do.
            $hasCall = false;
            foreach ($rawParts as $rp) { if ($rp[1] === '(') { $hasCall = true; break; } }
            if ($hasCall && ($name ?? '') !== '__construct') {
                $digestParts = count($parts) < 10 ? $rawParts : $parts;
                $fingerprints[] = [$t->line,$name ?? '<callback>','php_token_body_candidate',hash('sha256',json_encode($digestParts,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE))];
            }
        }
    }
    echo json_encode(['path'=>$path,'defs'=>$defs,'refs'=>$refs,'fingerprints'=>$fingerprints,'parse_error'=>$parseError],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),"\n";
}
