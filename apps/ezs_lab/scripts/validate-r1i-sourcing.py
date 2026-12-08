#!/usr/bin/env python3
"""Offline validation of R1I sourcing contracts (issue #51, etape 1); no DB or runtime access.

- verifie le schema lui-meme (Draft 2020-12) ;
- l'exemple valide contracts/expertise-sourcing.v1.example.json DOIT passer
  et son empreinte sha256 DOIT correspondre au JSON canonique reconstitue ;
- chaque fichier de contracts/examples-invalid/ DOIT etre rejete
  (schema invalide OU empreinte incorrecte).

Usage : python -B validate-r1i-sourcing.py
"""
import hashlib
import json
import math
import pathlib
import sys

from jsonschema import Draft202012Validator

ROOT = pathlib.Path(__file__).resolve().parents[1]
SCHEMA = ROOT / "schemas" / "expertise-sourcing.v1.schema.json"
SCHEMA_V2 = ROOT / "schemas" / "expertise-sourcing.v2.schema.json"
EXAMPLE = ROOT / "contracts" / "expertise-sourcing.v1.example.json"
EXAMPLE_V2 = ROOT / "contracts" / "expertise-sourcing.v2.example.json"
INVALID_DIR = ROOT / "contracts" / "examples-invalid"


def load(path: pathlib.Path):
    def unique(pairs):
        out = {}
        for key, value in pairs:
            if key in out:
                raise ValueError("duplicate_key:" + key)
            out[key] = value
        return out

    def reject(value):
        raise ValueError("nonfinite:" + value)

    def finite_float(value):
        result = float(value)
        if not math.isfinite(result):
            raise ValueError("nonfinite:" + value)
        return result

    return json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique,
                      parse_constant=reject, parse_float=finite_float)


def canonical_sha256(data: dict) -> str:
    body = {k: v for k, v in data.items() if k != "fingerprint"}
    canon = json.dumps(body, sort_keys=True, separators=(",", ":"), ensure_ascii=False)
    return hashlib.sha256(canon.encode("utf-8")).hexdigest()


def validate_config(schema, data) -> list[str]:
    """Validation stricte : schema + empreinte sha256 du JSON canonique."""
    errors = []
    for err in sorted(Draft202012Validator(schema).iter_errors(data), key=lambda e: list(e.absolute_path)):
        errors.append(f"schema: {'/'.join(map(str, err.absolute_path)) or '<racine>'}: {err.message}")
    fp = data.get("fingerprint") or {}
    if fp.get("algorithm") == "sha256-canonical-json" and isinstance(fp.get("sha256"), str):
        expected = canonical_sha256(data)
        if fp["sha256"] != expected:
            errors.append(f"fingerprint: sha256 attendu {expected}, trouve {fp['sha256']}")
    return errors


def main() -> int:
    schema = load(SCHEMA)
    Draft202012Validator.check_schema(schema)

    example = load(EXAMPLE)
    errors = validate_config(schema, example)
    if errors:
        for e in errors:
            print("INVALIDE (exemple valide rejete !): " + e, file=sys.stderr)
        return 1

    # v2 : schéma + exemple v2 (structured_probes + inference)
    schema2 = load(SCHEMA_V2)
    Draft202012Validator.check_schema(schema2)
    example2 = load(EXAMPLE_V2)
    errors2 = validate_config(schema2, example2)
    if errors2:
        for e in errors2:
            print("INVALIDE (exemple v2 rejete !): " + e, file=sys.stderr)
        return 1
    # un exemple v1 doit aussi passer sous le schéma v2 (rétro-compatible)
    if validate_config(schema2, example):
        print("INVALIDE (exemple v1 rejeté par le schéma v2 !)", file=sys.stderr)
        return 1

    invalid_files = sorted(INVALID_DIR.glob("expertise-sourcing.v1.*.json"))
    if not invalid_files:
        print("AUCUN exemple invalide trouve dans " + str(INVALID_DIR), file=sys.stderr)
        return 1
    for f in invalid_files:
        data = load(f)
        errs = validate_config(schema, data)
        if not errs:
            print(f"INVALIDE (exemple invalide accepted !): {f.name}", file=sys.stderr)
            return 1
        print(f"rejete (OK): {f.name} -> {errs[0][:120]}")

    print(f"R1I_SOURCING_CONTRACTS_VALID schema={schema['$id']}+v2 exemple=OK exemple_v2=OK invalides={len(invalid_files)}/OK")
    return 0


if __name__ == "__main__":
    sys.exit(main())
