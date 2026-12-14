#!/usr/bin/env python3
"""Export read-only du résultat d'analyse LAB en JSONL au format exact de l'expertise
({item_id, valeur, sources, commentaire}) — mêmes types canoniques des deux côtés."""

import argparse
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "python/ezs_science/pipeline/profile"))

from result_projection import read_result

IDS = ("1", "1a", "1b", "1c", "2", "3", "4", "5", "6", "7", "8", "9")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--database", required=True, type=Path)
    parser.add_argument("--run-id", required=True, type=int)
    args = parser.parse_args()

    result = read_result(args.database, args.run_id, ROOT / "schemas")
    out = []
    for item_id in IDS:
        item = result["items"].get(item_id)
        if item is None:
            continue
        valeur = item.get("value")
        sources = [p.get("ref") for p in item.get("provenance", []) if isinstance(p, dict) and p.get("ref")]
        commentaire = f"state={item.get('state')} confidence={item.get('confidence', {}).get('kind')}"
        out.append(json.dumps(
            {"item_id": item_id, "valeur": valeur, "sources": sources, "commentaire": commentaire},
            ensure_ascii=False, allow_nan=False, separators=(",", ":")))
    print("\n".join(out))


if __name__ == "__main__":
    main()
