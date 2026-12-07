#!/usr/bin/env python3
"""Benchmark R1I (issue #51, étape 7) : comparaison avec/sans Web Search.

Pour chaque chanson de référence (ayant un run PROFILE terminé en BDD), lance le
moteur d'expertise complet DEUX fois sur une COPIE de la BDD lab (var/tmp) :
- web_search.enabled = true  (config active, révision dédiée dans la copie)
- web_search.enabled = false (sources structurées MusicBrainz uniquement)

Mesure : état final, latence, couverture par item (valeur non null), sources
retenues/rejetées et motifs (sourcing_trace_json), durée de la recherche.
Rapport JSON : var/tmp/r1i_benchmark_<ts>.json

Usage : python -B benchmark-r1i-websearch.py [--songs 69,22] [--max-songs 3]
"""
import argparse
import hashlib
import json
import pathlib
import shutil
import sqlite3
import subprocess
import sys
import time
from datetime import datetime, timezone

ROOT = pathlib.Path(__file__).resolve().parents[3]
LAB = ROOT / "apps" / "ezs_lab"
ENGINE = LAB / "scripts" / "profile-mistral-local.py"
SRC_DB = ROOT / "data" / "databases" / "EZS_Lab.sqlite"
PY = sys.executable


def now() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def canonical_sha(cfg: dict) -> str:
    body = {k: v for k, v in cfg.items() if k != "fingerprint"}
    return hashlib.sha256(json.dumps(body, sort_keys=True, separators=(",", ":"), ensure_ascii=False).encode("utf-8")).hexdigest()


def set_enabled(db: str, enabled: bool) -> None:
    """Crée une révision dédiée dans la COPIE avec web_search.enabled basculé
    (empreinte recalculée) et la rend active."""
    con = sqlite3.connect(db, timeout=15)
    row = con.execute(
        "SELECT r.id, r.content_json FROM expertise_sourcing_config_revision r "
        "JOIN expertise_sourcing_config_active a ON a.revision_id=r.id WHERE a.id=1"
    ).fetchone()
    if row is None:
        raise RuntimeError("aucune config active dans la copie")
    cfg = json.loads(row[1])
    cfg["web_search"]["enabled"] = enabled
    cfg["fingerprint"]["sha256"] = canonical_sha(cfg)
    con.execute(
        "INSERT INTO expertise_sourcing_config_revision(config_version, content_json, content_sha256, note, created_at) "
        "VALUES(?,?,?,?,?)",
        (f"{cfg['config_version']}-benchmark", json.dumps(cfg, ensure_ascii=False), cfg["fingerprint"]["sha256"],
         f"benchmark web_search.enabled={enabled}", now()),
    )
    new_id = con.execute("SELECT last_insert_rowid()").fetchone()[0]
    con.execute("UPDATE expertise_sourcing_config_active SET revision_id=? WHERE id=1", (new_id,))
    con.commit()
    con.close()


def reference_songs(db: str, only: list[int] | None, max_songs: int) -> list[tuple[int, int]]:
    con = sqlite3.connect("file:" + pathlib.Path(db).resolve().as_posix() + "?mode=ro", uri=True)
    rows = con.execute(
        "SELECT song_id, source_run_id FROM profile_local_results WHERE model='mistral' AND state='done' "
        "GROUP BY song_id ORDER BY song_id"
    ).fetchall()
    con.close()
    out = [(int(s), int(r)) for s, r in rows]
    if only:
        out = [t for t in out if t[0] in only]
    return out[:max_songs]


def run_once(db: str, song: int, run: int) -> dict:
    t0 = time.monotonic()
    proc = subprocess.run(
        [PY, "-B", str(ENGINE), "--database", pathlib.Path(db).resolve().as_posix(), "--song", str(song), "--run", str(run)],
        capture_output=True, text=True, timeout=900,
    )
    wall = round(time.monotonic() - t0, 1)
    con = sqlite3.connect("file:" + pathlib.Path(db).resolve().as_posix() + "?mode=ro", uri=True)
    row = con.execute(
        "SELECT state, seconds, jsonl, steps_json, sourcing_trace_json FROM profile_local_results "
        "WHERE song_id=? AND source_run_id=? AND model='mistral'", (song, run)
    ).fetchone()
    con.close()
    state, seconds, jsonl, steps_json, trace_json = row if row else ("none", None, "", "[]", None)
    items = {}
    for line in (jsonl or "").splitlines():
        line = line.strip()
        if not line.startswith("{"):
            continue
        try:
            o = json.loads(line)
            items[str(o.get("item_id"))] = o.get("valeur")
        except json.JSONDecodeError:
            pass
    covered = sum(1 for v in items.values() if v is not None)
    steps = json.loads(steps_json or "[]")
    search_s = next((s.get("seconds") for s in steps if "Recherche" in str(s.get("step", ""))), None)
    trace = json.loads(trace_json) if trace_json else {}
    stats = {"retained": 0, "rejected": 0, "motifs": {}}
    for it in trace.get("items", {}).values():
        stats["retained"] += len(it.get("retained", []))
        for r in it.get("rejected", []):
            stats["rejected"] += 1
            for m in r.get("motifs", []):
                stats["motifs"][m] = stats["motifs"].get(m, 0) + 1
    return {
        "state": state, "wall_s": wall, "infer_s": seconds, "search_s": search_s,
        "items_total": len(items), "items_covered": covered, "covered_ids": sorted(k for k, v in items.items() if v is not None),
        "sources_retained": stats["retained"], "candidates_rejected": stats["rejected"], "rejection_motifs": stats["motifs"],
        "exit_code": proc.returncode, "stderr_tail": proc.stderr.strip().splitlines()[-1] if proc.stderr.strip() else "",
    }


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--songs", default="", help="liste d'ids song séparés par des virgules")
    ap.add_argument("--max-songs", type=int, default=3)
    args = ap.parse_args()
    only = [int(x) for x in args.songs.split(",") if x.strip()] or None

    songs = reference_songs(str(SRC_DB), only, args.max_songs)
    if not songs:
        print("aucune chanson de référence (run done) trouvée", file=sys.stderr)
        return 1
    print(f"jeu de référence : {songs}")

    ts = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    work = ROOT / "var" / "tmp" / f"r1i_bench_{ts}.sqlite"
    shutil.copyfile(SRC_DB, work)
    report = {"started_at": now(), "songs": [], "db_copy": str(work)}
    try:
        for song, run in songs:
            entry = {"song_id": song, "run_id": run, "modes": {}}
            for enabled in (True, False):
                set_enabled(str(work), enabled)
                print(f"run song={song} run={run} web_search={enabled} ...", flush=True)
                entry["modes"]["web" if enabled else "noweb"] = run_once(str(work), song, run)
            report["songs"].append(entry)
            w, nw = entry["modes"]["web"], entry["modes"]["noweb"]
            print(f"  song {song}: web covered={w['items_covered']}/{w['items_total']} sources={w['sources_retained']} "
                  f"search={w['search_s']}s | noweb covered={nw['items_covered']}/{nw['items_total']} "
                  f"sources={nw['sources_retained']} search={nw['search_s']}s state={nw['state']}")
    finally:
        out = ROOT / "var" / "tmp" / f"r1i_benchmark_{ts}.json"
        report["finished_at"] = now()
        out.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
        print(f"RAPPORT: {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
