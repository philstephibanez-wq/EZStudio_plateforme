from __future__ import annotations

from collections import defaultdict
import math
from typing import Any, Callable

from module import ModuleContext, ModuleConfig, run_module
from optimization_guard import run_with_probe
from canonical_profile import build_genre_hierarchy, build_vocal_profile, build_declared_vocal_profile
from producer_policy import validate_policy, policy_sha256


class ModuleRegistry:
    def __init__(self, producer_policy=None) -> None:
        self._producer_policy = validate_policy(producer_policy) if producer_policy is not None else None
        self._entries: list[
            tuple[ModuleConfig, Callable[[ModuleContext], dict[str, Any]]]
        ] = []

    def add(
        self,
        spec: ModuleConfig,
        fn: Callable[[ModuleContext], dict[str, Any]],
    ) -> "ModuleRegistry":
        self._entries.append((spec, fn))
        return self

    def preset_manifest(
        self,
        records: list[dict[str, Any]] | None = None,
    ) -> dict[str, Any]:
        import hashlib
        import inspect
        from pathlib import Path

        by_id = {
            str(record.get("id")): record
            for record in (records or [])
        }
        modules = []

        for spec, fn in sorted(
            self._entries,
            key=lambda item: item[0].order,
        ):
            runtime = by_id.get(spec.module_id, {})
            source_file = inspect.getsourcefile(fn)
            source_sha256 = None
            if source_file and Path(source_file).is_file():
                h = hashlib.sha256()
                with Path(source_file).open("rb") as handle:
                    for chunk in iter(
                        lambda: handle.read(1024 * 1024),
                        b"",
                    ):
                        h.update(chunk)
                source_sha256 = h.hexdigest()

            engine = {
                "name": spec.engine,
                "version": spec.engine_version,
            }
            if isinstance(runtime.get("engine"), dict):
                engine.update(runtime["engine"])

            model = {
                "id": spec.model_id,
                "path": spec.model_path,
            }
            if isinstance(runtime.get("model"), dict):
                model.update(runtime["model"])

            parameters = spec.parameters
            # Use exactly the immutable config resolved by the execution registry.
            # Capture its full scientific content, not merely the filename/phase hints.
            if spec.resolved_module_config is not None:
                parameters = {
                    **spec.parameters,
                    "effective_module_config": spec.resolved_module_config.data,
                    "effective_module_config_sha256": spec.resolved_module_config.sha256,
                }
            modules.append(
                {
                    "id": spec.module_id,
                    "name": spec.display_name,
                    "family": spec.family,
                    "order": spec.order,
                    "engine": engine,
                    "model": model,
                    "device": runtime.get("device") or spec.device,
                    "parameters": parameters,
                    "thresholds": spec.thresholds,
                    "weights": spec.weights,
                    "implementation": {
                        "callable": f"{fn.__module__}.{fn.__qualname__}",
                        "source_sha256": source_sha256,
                    },
                }
            )

        return {
            "schema": "ezstudio.preset.phase.v1",
            "phase": "profile",
            "pipeline_revision": ("profile-r3b35c-canonical-genre-vocals" if self._producer_policy is None else "profile-e04r3-" + policy_sha256(self._producer_policy)),
            **({"producer_policy": validate_policy(self._producer_policy)} if self._producer_policy is not None else {}),
            "modules": modules,
        }

    def run(
        self,
        context: ModuleContext,
        progress: Callable[[int, str], None] | None = None,
        observation: Callable[[str, dict], None] | None = None,
    ) -> dict[str, Any]:
        entries = sorted(self._entries, key=lambda item: item[0].order)
        records: list[dict[str, Any]] = []
        total = max(1, len(entries))
        def _observed(event: str, data: dict) -> None:
            if observation is not None:
                try:
                    observation(event, data)
                except Exception:
                    pass  # Observability must never affect scientific results.
        _observed("manifest", {"modules": [
            {"id": spec.module_id, "name": spec.display_name}
            for spec, _ in entries
        ]})

        for index, (spec, fn) in enumerate(entries):
            if progress:
                percent = 8 + int((index / total) * 84)
                progress(percent, f"PROFILE: {spec.display_name}")
            _observed("started", {"id": spec.module_id})
            import time as _forensic_time
            import traceback as _forensic_traceback
            from profile_forensic_probe import event as _forensic_event
            _forensic_event("engine.begin", {"module_id": spec.module_id,
                "engine": spec.engine, "engine_version": spec.engine_version,
                "parameters": spec.parameters, "thresholds": spec.thresholds,
                "weights": spec.weights, "device": spec.device})
            _forensic_started = _forensic_time.perf_counter_ns()
            try:
                _forensic_record = run_with_probe(spec, context, fn, run_module)
            except BaseException as _forensic_error:
                _observed("failed", {"id": spec.module_id})
                _forensic_event("engine.exception", {"module_id": spec.module_id,
                    "error_type": type(_forensic_error).__name__,
                    "traceback": _forensic_traceback.format_exc()}, since_ns=_forensic_started)
                raise
            records.append(_forensic_record)
            _observed("finished", {
                "id": spec.module_id,
                "status": str(_forensic_record.get("status") or "error"),
                "device": _forensic_record.get("device"),
                "elapsed_seconds": (_forensic_record.get("timing") or {}).get("elapsed_seconds"),
            })
            _forensic_event("engine.result", {"module_id": spec.module_id,
                "record": _forensic_record}, since_ns=_forensic_started)

        by_family: dict[str, list[dict[str, Any]]] = defaultdict(list)
        for record in records:
            by_family[str(record.get("family") or "unknown")].append(record)

        return {
            "schema": "ezstudio.profile.modules.v1",
            "modules": records,
            "families": dict(by_family),
            "consensus": build_consensus(records, self._producer_policy),
        }


def _semantic_rows(
    record: dict[str, Any],
    family: str,
) -> list[dict[str, Any]]:
    normalized = record.get("normalized")
    if not isinstance(normalized, dict):
        return []
    rows = normalized.get(family)
    return rows if isinstance(rows, list) else []


def _temporal_row(
    record: dict[str, Any],
    family: str,
    label: str,
) -> dict[str, Any]:
    raw = record.get("raw")
    if not isinstance(raw, dict):
        return {}
    temporal = raw.get("temporal")
    if not isinstance(temporal, dict):
        return {}
    family_rows = temporal.get(family)
    if not isinstance(family_rows, dict):
        return {}

    direct = family_rows.get(label)
    if isinstance(direct, dict):
        return direct

    wanted = label.casefold()
    for key, value in family_rows.items():
        if str(key).casefold() == wanted and isinstance(value, dict):
            return value
    return {}



_INSTRUMENT_CANONICAL = {
    "acoustic guitar": "acoustic guitar",
    "electric guitar": "electric guitar",
    "guitar": "guitar",
    "bass guitar": "bass guitar",
    "acoustic bass": "acoustic bass",
    "double bass": "acoustic bass",
    "piano": "piano",
    "electric piano": "electric piano",
    "organ": "organ",
    "electronic organ": "organ",
    "synthesizer": "synthesizer",
    "synthesizer keyboard": "synthesizer",
    "drum kit": "drum kit",
    "drums": "drum kit",
    "snare drum": "snare drum",
    "bass drum": "kick drum",
    "kick drum": "kick drum",
    "cymbal": "cymbal",
    "percussion": "percussion",
    "violin": "violin",
    "fiddle": "violin",
    "cello": "cello",
    "string section": "string section",
    "brass instrument": "brass section",
    "brass section": "brass section",
    "trumpet": "trumpet",
    "trombone": "trombone",
    "saxophone": "saxophone",
    "flute": "flute",
    "clarinet": "clarinet",
    "harmonica": "harmonica",
    "accordion": "accordion",
    "harp": "harp",
    "mandolin": "mandolin",
    "ukulele": "ukulele",
    "keyboard (musical)": "keyboard",
    "keyboard": "keyboard",
}


def _canonical_instrument(label: str, aliases=None) -> str | None:
    key = " ".join(str(label).casefold().replace("_", " ").split())
    mapping = _INSTRUMENT_CANONICAL if aliases is None else aliases
    if key in mapping:
        return mapping[key]
    return None


def _build_instrumentation_consensus(
    records: list[dict[str, Any]],
    producer_policy=None,
) -> dict[str, Any]:
    """Cross-engine instrumentation evidence, intentionally uncalibrated.

    CLAP supplies open-vocabulary instrument hypotheses. PANNs and PaSST
    supply AudioSet labels. We canonicalize only exact known instrument labels,
    preserve each source/rank, and require support from >=2 engines for a
    candidate. This is an experimental PROFILE output until human benchmarking
    proves it reliable enough for STEMS.
    """
    # The None path is retained for explicitly legacy presets/callers only.
    config = ({"clap_top_k": 6, "audioset_top_k": 25, "minimum_engine_support": 2,
               "candidate_limit": 12, "weak_limit": 20, "aliases": _INSTRUMENT_CANONICAL}
              if producer_policy is None else validate_policy(producer_policy)["instrumentation"])
    evidence: dict[str, list[dict[str, Any]]] = defaultdict(list)
    seen_module_label: set[tuple[str, str]] = set()

    for record in records:
        if record.get("status") != "ok":
            continue
        module_id = str(record.get("id") or "")

        if module_id == "semantic.clap-open-vocabulary":
            rows = _semantic_rows(record, "instrumentation")[:config["clap_top_k"]]
            source_family = "clap_instrumentation"
        elif module_id in {"semantic.panns-cnn14", "semantic.passt-audioset"}:
            rows = _semantic_rows(record, "audioset")[:config["audioset_top_k"]]
            source_family = "audioset"
        else:
            continue

        for rank, row in enumerate(rows, start=1):
            if not isinstance(row, dict):
                continue
            source_label = str(row.get("label") or "").strip()
            canonical = _canonical_instrument(source_label, config["aliases"])
            if canonical is None:
                continue
            dedupe = (module_id, canonical)
            if dedupe in seen_module_label:
                continue
            seen_module_label.add(dedupe)

            temporal = _temporal_row(record, "audioset", source_label)
            evidence[canonical].append(
                {
                    "module": module_id,
                    "source_family": source_family,
                    "source_label": source_label,
                    "rank": rank,
                    "raw_score": round(float(row.get("score") or 0.0), 6),
                    "top5_support": temporal.get("top5_support"),
                    "top10_support": temporal.get("top10_support"),
                }
            )

    rows: list[dict[str, Any]] = []
    for label, sources in evidence.items():
        support = len({str(item["module"]) for item in sources})
        reciprocal_rank = sum(
            1.0 / max(1, int(item["rank"]))
            for item in sources
        ) / max(1, len(sources))
        rows.append(
            {
                "label": label,
                "support": support,
                "source_count": len(sources),
                "rank_consensus": round(reciprocal_rank, 6),
                "sources": sources,
                "decision": "candidate" if support >= config["minimum_engine_support"] else "weak",
            }
        )

    rows.sort(
        key=lambda row: (
            -int(row["support"]),
            -float(row["rank_consensus"]),
            str(row["label"]),
        )
    )
    candidates = [row for row in rows if row["decision"] == "candidate"]
    weak = [row for row in rows if row["decision"] == "weak"]

    return {
        "schema": "ezstudio.profile.instrumentation-consensus.v1",
        "status": "experimental",
        "method": "canonical-label-rank-support-v1",
        "calibrated": False,
        "usable_for_stems": False,
        "candidate_min_engine_support": config["minimum_engine_support"],
        "candidates": candidates[:config["candidate_limit"]],
        "weak": weak[:config["weak_limit"]],
        "abstain": len(candidates) == 0,
        "note": (
            "Experimental mix-level instrumentation. No calibrated probability; "
            "STEMS use is forbidden until the human benchmark gate passes."
        ),
    }



_CHOIR_CLAP_LABELS = {
    "choir",
    "backing vocals",
    "vocal harmonies",
}
_CHOIR_AUDIOSET_LABELS = {
    "choir",
    "chant",
    "a capella",
    "vocal music",
}


def _full_audioset_rank(
    record: dict[str, Any],
    wanted: set[str],
) -> dict[str, Any] | None:
    raw = record.get("raw")
    if not isinstance(raw, dict):
        return None
    scores = raw.get("audioset_scores")
    if not isinstance(scores, dict) or not scores:
        return None

    ranked: list[tuple[str, float]] = []
    for label, value in scores.items():
        try:
            ranked.append((str(label), float(value)))
        except (TypeError, ValueError):
            continue
    ranked.sort(key=lambda item: item[1], reverse=True)

    best = None
    for rank, (label, score) in enumerate(ranked, start=1):
        if label.casefold() not in wanted:
            continue
        row = {
            "label": label,
            "score": round(score, 6),
            "rank": rank,
            "class_count": len(ranked),
        }
        if best is None or rank < int(best["rank"]):
            best = row
    return best


def _build_choir_consensus(
    records: list[dict[str, Any]],
) -> dict[str, Any]:
    # Conservative mix-level choir/backing-vocals evidence.
    # Absence of a choir-specific label is never converted into a negative assertion.
    sources: list[dict[str, Any]] = []

    for record in records:
        if record.get("status") != "ok":
            continue
        module_id = str(record.get("id") or "")

        if module_id == "semantic.clap-open-vocabulary":
            rows = _semantic_rows(record, "voice")
            best = None
            for rank, row in enumerate(rows, start=1):
                if not isinstance(row, dict):
                    continue
                label = str(row.get("label") or "").strip()
                if label.casefold() not in _CHOIR_CLAP_LABELS:
                    continue
                try:
                    score = float(row.get("score") or 0.0)
                except (TypeError, ValueError):
                    score = 0.0
                candidate = {
                    "module": module_id,
                    "label": label,
                    "score": round(score, 6),
                    "rank": rank,
                    "evidence": (
                        "strong"
                        if rank <= 3 and score >= 0.10
                        else "weak"
                    ),
                }
                if best is None or rank < int(best["rank"]):
                    best = candidate
            if best is not None:
                sources.append(best)

        elif module_id in {
            "semantic.panns-cnn14",
            "semantic.passt-audioset",
        }:
            best = _full_audioset_rank(
                record,
                _CHOIR_AUDIOSET_LABELS,
            )
            if best is not None:
                rank = int(best["rank"])
                score = float(best["score"])
                sources.append(
                    {
                        "module": module_id,
                        "label": best["label"],
                        "score": round(score, 6),
                        "rank": rank,
                        "class_count": best["class_count"],
                        "evidence": (
                            "strong"
                            if rank <= 12
                            else (
                                "weak"
                                if rank <= 25
                                else "trace"
                            )
                        ),
                    }
                )

    strong_genes = {
        str(row["module"])
        for row in sources
        if row.get("evidence") == "strong"
    }
    weak_or_better = {
        str(row["module"])
        for row in sources
        if row.get("evidence") in {"strong", "weak"}
    }

    if len(strong_genes) >= 2:
        decision = "detected"
    elif len(strong_genes) >= 1 or len(weak_or_better) >= 2:
        decision = "possible"
    else:
        decision = "inconclusive"

    return {
        "schema": "ezstudio.profile.choirs-consensus.v1",
        "status": "experimental",
        "decision": decision,
        "calibrated": False,
        "usable_for_stems": False,
        "sources": sources,
        "strong_engine_support": len(strong_genes),
        "weak_or_better_engine_support": len(weak_or_better),
        "abstain": decision == "inconclusive",
        "note": (
            "Conservative pre-STEMS choir/backing-vocals evidence. "
            "Inconclusive means machine abstention, never confirmed absence."
        ),
    }



def _record_by_id(
    records: list[dict[str, Any]],
    module_id: str,
) -> dict[str, Any] | None:
    for record in records:
        if str(record.get("id") or "") == module_id:
            return record
    return None


def _canonical_metric_unit(signature: str) -> str | None:
    try:
        numerator_text, denominator_text = signature.split("/", 1)
        numerator = int(numerator_text)
        denominator = int(denominator_text)
    except Exception:
        return None

    # Convention commune : le tempo est toujours exprimé à la NOIRE (quarter),
    # quelle que soit la mesure (4/4, 6/8, 12/8...).
    return "quarter"


def _tempo_conversion(
    detected_unit: str,
    primary_unit: str,
) -> float | None:
    quarter_lengths = {
        "half": 2.0,
        "quarter": 1.0,
        "eighth": 0.5,
        "dotted_quarter": 1.5,
    }
    detected = quarter_lengths.get(detected_unit)
    primary = quarter_lengths.get(primary_unit)
    if detected is None or primary is None or primary <= 0.0:
        return None
    # detected_bpm / primary_bpm = primary_duration / detected_duration
    return primary / detected


def _build_tempo_metric_consensus(
    records: list[dict[str, Any]],
) -> dict[str, Any]:
    rhythm = _record_by_id(records, "rhythm.librosa-beat")
    meter = _record_by_id(records, "meter.chords-shared-r9")

    unavailable = {
        "decision": "unavailable",
        "primary": None,
        "confidence": None,
        "calibrated": False,
    }
    if not isinstance(rhythm, dict) or not isinstance(meter, dict):
        return unavailable
    if rhythm.get("status") != "ok" or meter.get("status") != "ok":
        return unavailable

    rhythm_n = (
        rhythm.get("normalized")
        if isinstance(rhythm.get("normalized"), dict)
        else {}
    )
    meter_n = (
        meter.get("normalized")
        if isinstance(meter.get("normalized"), dict)
        else {}
    )
    try:
        tracker_bpm = float(rhythm_n.get("bpm") or 0.0)
    except (TypeError, ValueError):
        tracker_bpm = 0.0

    signature = str(
        meter_n.get("label")
        or meter_n.get("suggested_label")
        or ""
    ).strip()

    metric = (
        meter_n.get("metric_level")
        if isinstance(meter_n.get("metric_level"), dict)
        else {}
    )
    candidates = [
        row for row in (metric.get("candidates") or [])
        if isinstance(row, dict)
    ]
    # Bonus de score par unité préférée (preset beat_unit_score_bonus) : l unité canonique
    # de la mesure (noire pointée en ternaire, noire en binaire) gagne quand les scores sont proches.
    _mth = meter.get("thresholds") if isinstance(meter.get("thresholds"), dict) else {}
    _bonus = _mth.get("beat_unit_score_bonus", {}) if isinstance(_mth.get("beat_unit_score_bonus"), dict) else {}
    def _eff_score(row):
        try:
            return float(row.get("score") or -1e9) + float(_bonus.get(str(row.get("beat_unit") or ""), 0.0))
        except (TypeError, ValueError):
            return float(row.get("score") or -1e9)

    candidates.sort(
        key=lambda row: (
            -_eff_score(row),
            -float(row.get("phase_margin") or -1e9),
            str(row.get("beat_unit") or ""),
        )
    )

    thresholds = (
        meter.get("thresholds")
        if isinstance(meter.get("thresholds"), dict)
        else {}
    )
    score_margin_threshold = float(
        thresholds.get("metric_level_score_margin", 0.02)
    )
    min_score = float(
        thresholds.get("metric_level_min_score", 0.0)
    )

    if tracker_bpm <= 0.0 or not signature or not candidates:
        return {
            **unavailable,
            "signature": signature or None,
            "tracker_bpm": tracker_bpm or None,
            "candidates": candidates,
        }

    best = candidates[0]
    second_score = (
        float(candidates[1].get("score") or -1e9)
        if len(candidates) > 1
        else -1e9
    )
    best_score = float(best.get("score") or -1e9)
    score_margin = (
        best_score - second_score
        if len(candidates) > 1
        else float("inf")
    )

    accepted = (
        best_score >= min_score
        and score_margin >= score_margin_threshold
    )

    detected_unit = str(best.get("beat_unit") or "")
    primary_unit = _canonical_metric_unit(signature)

    if not accepted or primary_unit is None:
        return {
            "decision": "ambiguous",
            "signature": signature,
            "tracker_bpm": round(tracker_bpm, 3),
            "detected_grid": {
                "bpm": round(tracker_bpm, 3),
                "beat_unit": detected_unit or None,
            },
            "primary": None,
            "relationship": None,
            "confidence": None,
            "calibrated": False,
            "score_margin": (
                round(score_margin, 6)
                if score_margin != float("inf")
                else None
            ),
            "score_margin_threshold": score_margin_threshold,
            "metric_level_min_score": min_score,
            "candidates": candidates,
            "source": metric.get("source"),
        }

    conversion = _tempo_conversion(detected_unit, primary_unit)
    if conversion is None:
        return {
            "decision": "ambiguous",
            "signature": signature,
            "tracker_bpm": round(tracker_bpm, 3),
            "primary": None,
            "confidence": None,
            "calibrated": False,
            "candidates": candidates,
        }

    # Le bpm du tracker (Librosa) est exprimé dans SON propre niveau de beat,
    # pas forcément dans celui du candidat meter gagnant. Le meter connaît son
    # tempo dans l'unité de la pulsation détectée (tempo_bpm, niveau du candidat
    # à events_per_bar maximal) : on rescale par events_per_bar pour obtenir le
    # bpm réellement dans l'unité détectée, sans mélanger les niveaux.
    detected_bpm = tracker_bpm
    try:
        meter_tempo = float(meter_n.get("tempo_bpm") or 0.0)
    except (TypeError, ValueError):
        meter_tempo = 0.0
    if meter_tempo > 0.0 and candidates:
        try:
            max_epb = max(float(c.get("events_per_bar") or 0.0) for c in candidates)
            epb = float(best.get("events_per_bar") or 0.0)
            if max_epb > 0.0 and epb > 0.0:
                detected_bpm = meter_tempo * epb / max_epb
        except (TypeError, ValueError):
            detected_bpm = tracker_bpm

    primary_bpm = detected_bpm / conversion
    # Convention commune : tempo exprimé à la NOIRE. En x/4 la noire est le quarter.
    # Si le tracker (tactus) est à ~x2 du primary quarter, la grille détectée est en
    # réalité au niveau half : on remonte le primary à la noire via le tracker.
    if (
        primary_unit == "quarter"
        and tracker_bpm > 0.0
        and primary_bpm > 0.0
        and abs(tracker_bpm / primary_bpm - 2.0) <= 0.05
    ):
        primary_bpm = tracker_bpm
    ratio = detected_bpm / primary_bpm if primary_bpm else 0.0

    if abs(ratio - 2.0) <= 0.03:
        relationship = "double_grid_to_primary"
    elif abs(ratio - 0.5) <= 0.03:
        relationship = "half_grid_to_primary"
    elif abs(ratio - 3.0) <= 0.05:
        relationship = "triple_grid_to_primary"
    else:
        relationship = "same_level"

    alternatives = []
    if detected_unit != primary_unit:
        alternatives.append(
            {
                "bpm": round(detected_bpm, 3),
                "beat_unit": detected_unit,
                "relationship": relationship,
                "source": "detected_grid",
            }
        )

    return {
        "decision": "accepted",
        "signature": signature,
        "tracker_bpm": round(tracker_bpm, 3),
        "detected_grid": {
            "bpm": round(detected_bpm, 3),
            "beat_unit": detected_unit,
        },
        "primary": {
            "bpm": round(primary_bpm, 3),
            "beat_unit": primary_unit,
        },
        "alternatives": alternatives,
        "relationship": relationship,
        "confidence": None,
        "calibrated": False,
        "confidence_note": (
            "Metric-level decision is evidence-based but not yet calibrated "
            "against the PROFILE validation corpus."
        ),
        "score_margin": (
            round(score_margin, 6)
            if score_margin != float("inf")
            else None
        ),
        "score_margin_threshold": score_margin_threshold,
        "metric_level_min_score": min_score,
        "candidates": candidates,
        "source": metric.get("source"),
    }

def _key_changes_from_records(
    tonal_records: list[dict[str, Any]],
) -> tuple[list[dict[str, Any]], list[dict[str, Any]]]:
    """Agrège les fenêtres temporelles des modules tonals en segments stables.

    Déclaratif : les seuils viennent du preset de chaque module
    (thresholds.key_change_min_confidence, thresholds.key_change_min_segment_seconds).
    """
    windows: list[dict[str, Any]] = []
    min_conf = 0.5
    min_seg = 20.0
    for rec in tonal_records:
        th = rec.get("thresholds") if isinstance(rec.get("thresholds"), dict) else {}
        try:
            if th.get("key_change_min_confidence") is not None:
                min_conf = float(th["key_change_min_confidence"])
            if th.get("key_change_min_segment_seconds") is not None:
                min_seg = float(th["key_change_min_segment_seconds"])
        except (TypeError, ValueError):
            pass
        raw = rec.get("raw") if isinstance(rec.get("raw"), dict) else {}
        temporal = raw.get("temporal") if isinstance(raw.get("temporal"), dict) else {}
        rows = temporal.get("windows")
        if isinstance(rows, list):
            for w in rows:
                if isinstance(w, dict) and isinstance(w.get("label"), str):
                    windows.append(w)
    if not windows:
        return [], []
    windows.sort(key=lambda w: float(w.get("start_seconds") or 0.0))
    # ne retenir que les fenêtres au-dessus du seuil de confiance
    kept = [
        w for w in windows
        if isinstance(w.get("confidence"), (int, float)) and float(w["confidence"]) >= min_conf
    ]
    if not kept:
        return [], []
    # regrouper les fenêtres consécutives de même label en segments
    segments: list[dict[str, Any]] = []
    for w in kept:
        start = float(w.get("start_seconds") or 0.0)
        end = float(w.get("end_seconds") or start)
        label = str(w["label"])
        conf = float(w.get("confidence") or 0.0)
        if segments and segments[-1]["label"] == label:
            segments[-1]["end_seconds"] = end
            segments[-1]["confidence"] = max(segments[-1]["confidence"], conf)
        else:
            segments.append({"start_seconds": start, "end_seconds": end, "label": label, "confidence": conf})
    # ne garder que les segments assez longs
    timeline = [
        {
            "start_seconds": round(s["start_seconds"], 3),
            "end_seconds": round(s["end_seconds"], 3),
            "label": s["label"],
            "confidence": round(s["confidence"], 6),
        }
        for s in segments
        if (s["end_seconds"] - s["start_seconds"]) >= min_seg
    ]
    changes = []
    for prev, cur in zip(timeline, timeline[1:]):
        if prev["label"] != cur["label"]:
            changes.append({
                "from": prev["label"],
                "to": cur["label"],
                "at_seconds": round(cur["start_seconds"], 3),
                "confidence": round(cur["confidence"], 6),
            })
    return changes, timeline


def build_consensus(records: list[dict[str, Any]], producer_policy=None) -> dict[str, Any]:
    semantic_records = [
        record
        for record in records
        if record.get("family") == "semantic"
        and record.get("status") == "ok"
    ]

    semantic_by_id = {
        str(record.get("id")): record
        for record in semantic_records
    }

    semantic: dict[str, Any] = {}
    for family in (
        "genre",
        "instrumentation",
        "mood",
        "voice",
        "audioset",
    ):
        support: dict[str, list[dict[str, Any]]] = defaultdict(list)
        per_engine: dict[str, list[dict[str, Any]]] = {}

        for record in semantic_records:
            rows = _semantic_rows(record, family)
            if not rows:
                continue
            per_engine[str(record["id"])] = rows
            for row in rows:
                if not isinstance(row, dict):
                    continue
                label = str(row.get("label") or "").strip()
                if not label:
                    continue
                try:
                    score = float(row.get("score") or 0.0)
                except (TypeError, ValueError):
                    score = 0.0
                support[label.casefold()].append(
                    {
                        "label": label,
                        "score": score,
                        "module": record["id"],
                    }
                )

        agreements = []
        divergences = []
        for items in support.values():
            canonical = items[0]["label"]
            row = {
                "label": canonical,
                "support": len(items),
                "sources": [
                    {
                        "module": item["module"],
                        "score": round(float(item["score"]), 6),
                    }
                    for item in items
                ],
            }

            if family == "audioset" and len(items) >= 2:
                source_evidence = []
                for item in items:
                    source_record = semantic_by_id.get(str(item["module"]))
                    if not isinstance(source_record, dict):
                        continue
                    temporal = _temporal_row(
                        source_record,
                        family,
                        canonical,
                    )
                    rank = temporal.get("rank")
                    top5_support = temporal.get("top5_support")
                    top10_support = temporal.get("top10_support")
                    if (
                        rank is None
                        or top5_support is None
                        or top10_support is None
                    ):
                        continue

                    rank_value = max(1, int(rank))
                    top5 = max(0.0, min(1.0, float(top5_support)))
                    top10 = max(0.0, min(1.0, float(top10_support)))

                    rank_score = math.exp(
                        -math.log(2.0)
                        * float(rank_value - 1)
                        / 9.0
                    )
                    temporal_score = math.sqrt(top5 * top10)
                    engine_confidence = math.sqrt(
                        rank_score * temporal_score
                    )

                    source_evidence.append(
                        {
                            "module": item["module"],
                            "raw_score": round(float(item["score"]), 6),
                            "rank": rank_value,
                            "class_count": temporal.get("class_count"),
                            "rank_score": round(rank_score, 6),
                            "top5_support": round(top5, 6),
                            "top10_support": round(top10, 6),
                            "temporal_score": round(temporal_score, 6),
                            "engine_confidence": round(
                                engine_confidence,
                                6,
                            ),
                        }
                    )

                confidence = (
                    min(
                        float(item["engine_confidence"])
                        for item in source_evidence
                    )
                    if len(source_evidence) == len(items)
                    else None
                )

                normalized_label = canonical.casefold()
                generic_labels = {
                    "music",
                    "musical instrument",
                    "song",
                }
                contextual_labels = {
                    "christian music",
                    "christmas music",
                    "gospel music",
                }

                if normalized_label in generic_labels:
                    semantic_role = "generic"
                elif normalized_label in contextual_labels:
                    semantic_role = "contextual_style"
                else:
                    semantic_role = "audioset_evidence"

                informative = semantic_role == "audioset_evidence"
                accepted = (
                    informative
                    and confidence is not None
                    and confidence >= 0.60
                )

                row.update(
                    {
                        "confidence": (
                            round(confidence, 6)
                            if confidence is not None
                            else None
                        ),
                        "confidence_method": (
                            "min-cross-model-geomean"
                            "(absolute-rank-decay,"
                            "top5-top10-temporal)-v3"
                        ),
                        "confidence_threshold": 0.60,
                        "calibrated": False,
                        "semantic_role": semantic_role,
                        "informative": informative,
                        "source_evidence": source_evidence,
                        "decision": (
                            "accepted"
                            if accepted
                            else (
                                "generic"
                                if semantic_role == "generic"
                                else (
                                    "contextual"
                                    if semantic_role == "contextual_style"
                                    else "uncertain"
                                )
                            )
                        ),
                    }
                )

            if len(items) >= 2:
                agreements.append(row)
            else:
                divergences.append(row)

        agreements.sort(
            key=lambda row: (-int(row["support"]), str(row["label"]).casefold())
        )
        divergences.sort(
            key=lambda row: str(row["label"]).casefold()
        )

        if per_engine:
            payload = {
                "method": (
                    "exact-label-agreement-"
                    "no-cross-engine-score-calibration"
                ),
                "agreements": agreements,
                "divergences": divergences,
                "per_engine": per_engine,
            }
            if family == "audioset":
                payload.update(
                    {
                        "confidence_method": (
                            "min-cross-model-geomean"
                            "(absolute-rank-decay,"
                            "top5-top10-temporal)-v3"
                        ),
                        "confidence_threshold": 0.60,
                        "calibrated": False,
                        "accepted": [
                            row
                            for row in agreements
                            if row.get("decision") == "accepted"
                        ],
                    }
                )
            semantic[family] = payload

    tonal_records = [
        record
        for record in records
        if record.get("family") == "tonal"
        and record.get("status") == "ok"
    ]
    labels = []
    for record in tonal_records:
        normalized = record.get("normalized")
        if isinstance(normalized, dict) and normalized.get("label"):
            calibrated = (
                record.get("calibrated")
                if isinstance(record.get("calibrated"), dict)
                else {}
            )
            labels.append(
                {
                    "module": record["id"],
                    "label": normalized.get("label"),
                    "confidence": normalized.get("confidence"),
                    "margin": normalized.get("margin"),
                    "temporal_stability": normalized.get(
                        "temporal_stability"
                    ),
                    "calibration_status": calibrated.get("status"),
                    "calibration_method": calibrated.get("method"),
                }
            )

    tonal: dict[str, Any] = {}
    if labels:
        # Vote pondéré : le poids de chaque module est déclaré dans le preset
        # (weights / thresholds.weight). Sans poids déclaré -> vote au count (comportement historique).
        def _module_weight(item: dict[str, Any]) -> float:
            rec = next((r for r in tonal_records if r.get("id") == item.get("module")), None)
            if isinstance(rec, dict):
                w = rec.get("weights")
                if isinstance(w, list) and w and isinstance(w[0], (int, float)):
                    return float(w[0])
                th = rec.get("thresholds")
                if isinstance(th, dict) and isinstance(th.get("weight"), (int, float)):
                    return float(th["weight"])
            return 1.0

        scores: dict[str, float] = defaultdict(float)
        for item in labels:
            scores[str(item["label"])] += _module_weight(item)

        ranked = sorted(
            scores.items(),
            key=lambda pair: (-pair[1], pair[0].casefold()),
        )
        candidate_label, support = ranked[0]
        total_sources = len(labels)
        total_weight = sum(scores.values()) or float(total_sources)
        accepted = support >= 2.0 or (len(labels) == 1 and support > 0)
        dissent = [
            item
            for item in labels
            if str(item["label"]) != candidate_label
        ]

        tonal = {
            "method": "weighted-vote-preserving-source-evidence-v2",
            "decision": "accepted" if accepted else "ambiguous",
            "label": candidate_label if accepted else None,
            "candidate_label": candidate_label,
            "support": support,
            "total_sources": total_sources,
            "agreement_ratio": round(
                support / float(total_weight),
                6,
            ),
            "sources": labels,
            "dissent": dissent,
            "unanimous": support == total_weight,
            "calibrated": False,
            "confidence": None,
            "confidence_note": (
                "No calibrated cross-module tonal probability yet; "
                "source confidences/margins and dissent are preserved."
            ),
        }
        # Changements de tonalité (modulations) : agrégés depuis les fenêtres
        # temporelles des modules, seuils déclarés dans le preset du module
        # (thresholds.key_change_min_confidence / key_change_min_segment_seconds).
        changes, timeline = _key_changes_from_records(tonal_records)
        if timeline:
            tonal["timeline"] = timeline
        if changes:
            tonal["key_changes"] = changes
            # Consensus global = tonalité de base (segment avant la dernière
            # modulation) + cible votée par les modules. La timeline reste
            # l verdad des segments détectés, non bloquante pour le consensus.
            base = changes[-1].get("from")
            if accepted and isinstance(base, str) and base and base != candidate_label:
                tonal["label"] = base
                tonal["modulation"] = candidate_label
        # NB : tie-break par cadence finale testé (v2g) puis REVERTÉ — régression
        # mesurée sur le corpus (item 5 : 8 -> 13 faux). Le vote pondéré madmom reste.

    embedding_records = [
        record
        for record in records
        if record.get("family") == "embedding"
        and record.get("status") == "ok"
    ]

    instrumentation = _build_instrumentation_consensus(records, producer_policy)
    choirs = _build_choir_consensus(records)
    tempo_metric = _build_tempo_metric_consensus(records)
    tuning_record = _record_by_id(
        records,
        "tuning.librosa-reference-pitch",
    )
    tuning = (
        tuning_record.get("normalized")
        if isinstance(tuning_record, dict)
        and tuning_record.get("status") == "ok"
        and isinstance(tuning_record.get("normalized"), dict)
        else {}
    )

    return {
        "semantic": semantic,
        "genre_hierarchy": build_genre_hierarchy(semantic),
        "vocal_profile": (build_vocal_profile(semantic) if producer_policy is None else build_declared_vocal_profile(semantic, producer_policy)),
        "instrumentation": instrumentation,
        "choirs": choirs,
        "tempo_metric": tempo_metric,
        "tuning": tuning,
        "tonal": tonal,
        "embedding": {
            "policy": "preserve-each-representation-no-vector-fusion",
            "sources": [
                {
                    "module": record["id"],
                    "model": (record.get("model") or {}).get("id"),
                    "normalized": record.get("normalized"),
                }
                for record in embedding_records
            ],
        },
        "policy": {
            "cross_engine_scores_are_not_assumed_calibrated": True,
            "raw_and_normalized_outputs_are_preserved": True,
            "divergence_is_preserved": True,
            "embedding_vectors_are_not_averaged_across_models": True,
            "confidence_is_not_calibrated_probability": True,
            "semantic_acceptance_threshold": 0.60,
            "instrumentation_status": "experimental",
            **({"producer_policy": validate_policy(producer_policy), "producer_policy_sha256": policy_sha256(producer_policy)} if producer_policy is not None else {}),
            "instrumentation_usable_for_stems": False,
            "choirs_status": "experimental",
            "choirs_usable_for_stems": False,
        },
    }


