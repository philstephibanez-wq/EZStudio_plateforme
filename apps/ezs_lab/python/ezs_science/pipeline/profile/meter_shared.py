from __future__ import annotations

import os
import sys
from pathlib import Path

import numpy as np
from ezs_science.runtime.profile_phase_probe import mark as phase_mark



def _metric_level_periods(signature: str) -> list[tuple[str, int]]:
    try:
        numerator_text, denominator_text = signature.split("/", 1)
        numerator = int(numerator_text)
        denominator = int(denominator_text)
    except Exception:
        return []

    if denominator == 4:
        rows: list[tuple[str, int]] = [
            ("quarter", numerator),
            ("eighth", numerator * 2),
        ]
        if numerator >= 4 and numerator % 2 == 0:
            rows.append(("half", numerator // 2))
        return rows

    if denominator == 8 and numerator in {6, 9, 12}:
        return [
            ("dotted_quarter", numerator // 3),
            ("eighth", numerator),
        ]

    return []


def _metric_level_candidates(
    signature: str,
    downbeat_activation: np.ndarray,
    choose_phase_fn,
) -> dict:
    values = np.asarray(downbeat_activation, dtype=float)
    candidates = []
    for beat_unit, events_per_bar in _metric_level_periods(signature):
        if events_per_bar < 2:
            continue
        if len(values) < events_per_bar * 2:
            continue
        phase = choose_phase_fn(values, events_per_bar)
        candidates.append(
            {
                "beat_unit": beat_unit,
                "events_per_bar": int(events_per_bar),
                "score": round(float(phase["score"]), 6),
                "phase": int(phase["phase"]),
                "phase_margin": round(float(phase["margin"]), 6),
            }
        )

    candidates.sort(
        key=lambda row: (
            -float(row["score"]),
            -float(row["phase_margin"]),
            str(row["beat_unit"]),
        )
    )
    return {
        "source": "beat-this-downbeat-periodicity",
        "signature": signature,
        "candidates": candidates,
        "calibrated": False,
    }

def _harmonic_novelty_from_harmonic(h, sr, hop, bf):
    """Same computation as engine.harmonic_novelty, reusing existing HPSS."""
    import librosa

    c = librosa.feature.chroma_cqt(y=h, sr=sr, hop_length=hop)
    if c.shape[1] < 2:
        return np.zeros(len(bf))
    a, b = c[:, :-1], c[:, 1:]
    nov = np.r_[0.0, 1.0 - np.sum(a * b, axis=0) / (np.linalg.norm(a, axis=0) * np.linalg.norm(b, axis=0) + 1e-9)]
    from engine import sample_frames
    return sample_frames(nov, bf)


def detect_binary_ternary(beats, onset, sr: int = 22050, hop: int = 512) -> dict:
    """Détection binaire vs ternaire : score l'énergie d'onset aux sous-divisions de
    chaque intervalle de beat — binaire à T/2, ternaire à T/3 et 2T/3 — agrégé sur
    tous les beats. Retourne {'label': 'binary'|'ternary'|None, 'binary':…, 'ternary':…}."""
    beats = np.asarray(beats, dtype=float)
    onset = np.asarray(onset, dtype=float)
    if beats.size < 8 or onset.size == 0:
        return {"label": None, "binary": 0.0, "ternary": 0.0}
    n = onset.size

    def energy_at(t: float) -> float:
        idx = int(round(t * sr / hop))
        return float(onset[idx]) if 0 <= idx < n else 0.0

    bin_scores: list[float] = []
    ter_scores: list[float] = []
    for i in range(beats.size - 1):
        t0, t1 = float(beats[i]), float(beats[i + 1])
        period = t1 - t0
        if period <= 0:
            continue
        bin_scores.append(energy_at(t0 + period * 0.5))
        ter_scores.append(max(energy_at(t0 + period / 3.0), energy_at(t0 + 2.0 * period / 3.0)))
    b = float(np.mean(bin_scores)) if bin_scores else 0.0
    t = float(np.mean(ter_scores)) if ter_scores else 0.0
    if t > b * 1.15:
        label = "ternary"
    elif b > t * 1.15:
        label = "binary"
    else:
        label = None
    return {"label": label, "binary": round(b, 6), "ternary": round(t, 6)}


def _refine_compound_vs_duple(beats, downbeat_act, signature: str, onset=None, sr: int = 22050, hop: int = 512,
                              refine_params: dict | None = None):
    """Raffinement binaire/ternaire + numérateur depuis les beats par mesure.

    - test de sous-division (detect_binary_ternary) : ternaire -> famille /8
      (6/8, 9/8, 12/8), binaire -> famille /4 (2/4, 3/4, 4/4, 5/4) ;
    - med = médiane des beats par mesure (segmentation downbeat beat_this) :
      en ternaire, med 6/9/12 -> 6/8, 9/8, 12/8 ; med 3 -> 9/8 (noire pointée) ;
      en binaire, med 2/3/4/5 -> 2/4, 3/4, 4/4, 5/4.
    - règle générique ternaire sur grille quarter (paramétrable via refine_params) :
      quand le beat tracker verrouille la noire, une mesure de n/8 dure n/2 noires
      (6/8=3, 9/8=4.5, 12/8=6). Si aucune règle ci-dessus n'a conclu et que le test
      de sous-division est ternaire avec une marge suffisante, on retient le n de
      {6,9,12} le plus proche de 2*med, à erreur relative <= max_relative_error.
      Ex. Blue Rondo à la Turk : med=4 -> 2*med=8 -> 9/8 (err 11%).
    Retourne (signature, info)."""
    try:
        n, d = (int(x) for x in signature.split("/", 1))
    except Exception:
        return signature, None
    beats = np.asarray(beats, dtype=float)
    act = np.asarray(downbeat_act, dtype=float)
    if beats.size < 12 or act.size != beats.size:
        return signature, None
    db_idx = np.where(act > 0.5)[0]
    if db_idx.size < 4:
        return signature, None
    counts = np.diff(db_idx)  # beats par mesure
    med = float(np.median(counts))
    sub = detect_binary_ternary(beats, onset, sr, hop) if onset is not None else {"label": None}
    ternary = sub.get("label") == "ternary"
    binary = sub.get("label") == "binary"
    # En ternaire, le nombre de TEMPS par mesure = n/3 (6/8=2, 9/8=3, 12/8=4) :
    # on prend le MODE de l'histogramme (plus fiable que la médiane sur downbeats bruités),
    # sinon la médiane arrondie.
    # Utilité pour le lab de la plateforme : la mesure stockée sert de base au
    # rapprochement analyse vs expertise (item "3 · Mesure"). Une erreur de PARITÉ
    # du nombre de temps (ex. 2/4 = 2 temps pair servi pour un morceau réellement en
    # 9/8 = 3 temps impair, cf. Blue Rondo à la Turk) invalide la comparaison :
    # 2/4 et 9/8 ne sont pas équivalents, même à tempo voisin. D'où la règle
    # déclarative beats/mesure -> n/8 en ternaire (et n/4 en binaire) ci-dessous.
    m = int(round(med))
    if ternary and counts.size:
        vals, freqs = np.unique(counts.astype(int), return_counts=True)
        mode = int(vals[int(np.argmax(freqs))])
        if mode in (2, 3, 6, 9, 12):
            m = mode
    rp = dict(refine_params or {})
    tpg = rp.get("ternary_uncertain_note") or {}
    tpg_margin = float(tpg.get("subdivision_margin", 0.05))
    target = None
    if ternary and m in (6, 9, 12):
        target = f"{m}/8"
    elif ternary and m == 3:
        target = "9/8"  # 3 temps pointés par mesure
    elif ternary and m == 2:
        target = "6/8"  # 2 temps pointés par mesure
    elif binary and m in (2, 3, 4, 5):
        target = f"{m}/4"
    elif binary and m == 8:
        target = "4/4"
    # Pas de forçage quand la preuve est ambiguë (les modèles de meter sont biaisés 4/4,
    # et en ternaire sur grille quarter une mesure de n/8 dure n/2 noires : 9/8 = 4,5,
    # indiscernable d'un 4/4 à la médiane). On rapporte alors une note « à vérifier »
    # avec le nombre de beats/médian estimé, sans changer la signature (méthode
    # « confiance / à vérifier » plutôt que label forcé).
    if target is None and ternary and counts.size:
        ter = float(sub.get("ternary") or 0.0)
        bin_ = float(sub.get("binary") or 0.0)
        if ter - bin_ >= tpg_margin:
            sub = dict(sub, beats_per_bar_median=round(med, 3), note="à vérifier : subdivision ternaire détectée mais nombre de temps incertain")
    # binaire avec m >= 6 : on ne force rien (6/4 vs 3/4 vs 6/8 ambigu -> signature courante).
    # Repli : règles historiques (sans test de sous-division disponible).
    if target is None:
        if d == 8 and n in (6, 9, 12) and 3.5 <= med <= 4.5:
            target = "4/4"
        elif signature == "4/4" and (2.5 <= med <= 3.5 or 5.5 <= med <= 6.5):
            target = "6/8"
        elif m == 5:
            target = "5/4"
    if target is None:
        # Pas de cible : si une note « à vérifier » a été produite (subdivision ternaire
        # ambiguë), on la rapporte sans changer la signature.
        if isinstance(sub, dict) and sub.get("note"):
            return signature, {"from": f"{n}/{d}", "to": f"{n}/{d}", "median_beats_per_bar": med, "subdivision": sub}
        return signature, None
    if target == signature:
        return signature, None
    fix = {
        "from": f"{n}/{d}",
        "to": target,
        "median_beats_per_bar": med,
        "subdivision": sub,
    }
    return target, fix


def estimate_meter_from_chords_engine(
    y: np.ndarray,
    sr: int,
    *,
    confidence_threshold: float = 0.50,
    harmonic_sink=None,
    refine_params: dict | None = None,
) -> dict:
    """
    Reuse the metric logic already validated in python/engine.py without
    launching a CHORDS run.
    """
    project_python = Path(__file__).resolve().parents[3]
    if str(project_python) not in sys.path:
        sys.path.insert(0, str(project_python))

    dep_root = Path(
        os.getenv("EZSTUDIO_DEP_ROOT", r"H:\temp\EZStudio_lab\deps")
    )
    if dep_root.is_dir() and str(dep_root) not in sys.path:
        sys.path.append(str(dep_root))

    phase_mark("meter", "dependency_start")
    import librosa
    import torch

    phase_mark("meter", "dependency_done")
    if not torch.cuda.is_available():
        raise RuntimeError("profile_meter_cuda_required")

    from engine import (
        z,
        sample_frames,
        sample_times,
        sigmoid,
        bass_feature,
        harmonic_novelty,
        auto_signature,
        choose_phase,
        refine_duple_signature_with_beat_this,
    )

    try:
        from beat_this.inference import Audio2Frames
    except Exception as exc:
        raise RuntimeError(
            f"profile_meter_beat_this_unavailable:{type(exc).__name__}:{exc}"
        ) from exc

    hop = 512
    phase_mark("meter", "hpss_start")
    if os.getenv("EZSTUDIO_PROFILE_HPSS_MEDIAN_BACKEND", "scipy") == "medfilt2d":
        from ezs_science.pipeline.profile.hpss_median_optin import hpss_medfilt2d
        harmonic, perc = hpss_medfilt2d(y)
    else:
        harmonic, perc = librosa.effects.hpss(y)
    if harmonic_sink is not None:
        harmonic_sink(harmonic)

    phase_mark("meter", "hpss_done")
    tempo_arr, beats = librosa.beat.beat_track(
        y=perc,
        sr=sr,
        hop_length=hop,
        units="time",
        trim=False,
    )
    beats = np.asarray(beats, dtype=float)

    if len(beats) < 12:
        return {
            "available": True,
            "label": None,
            "suggested_label": None,
            "numerator": None,
            "denominator": None,
            "confidence": 0.0,
            "candidate_scores": {},
            "source": "chords_metric_r9",
            "reason": "too_few_beats",
        }

    phase_mark("meter", "beat_detection_done")
    bf = librosa.time_to_frames(beats, sr=sr, hop_length=hop)
    onset = sample_frames(
        librosa.onset.onset_strength(y=perc, sr=sr, hop_length=hop),
        bf,
    )
    bass = bass_feature(y, sr, hop, bf)
    harm = _harmonic_novelty_from_harmonic(harmonic, sr, hop, bf)

    phase_mark("meter", "features_done")
    meter = auto_signature(z(onset), z(bass), z(harm))
    initial_signature = str(meter["signature"])

    checkpoint = Path(
        os.getenv(
            "EZSTUDIO_BEAT_THIS_CHECKPOINT",
            r"H:\EZStudioModels\beat_this\beat_this-final0.ckpt",
        )
    )
    if not checkpoint.is_file():
        raise RuntimeError(
            f"profile_meter_checkpoint_missing:{checkpoint}"
        )

    phase_mark("meter", "model_start")
    model = Audio2Frames(
        checkpoint_path=str(checkpoint),
        device="cuda",
        float16=False,
    )
    phase_mark("meter", "model_done")
    _, db = model(y, sr)
    phase_mark("meter", "inference_done")
    bt = sample_times(
        sigmoid(db.detach().float().cpu().numpy()),
        beats,
    )

    signature, refinement = refine_duple_signature_with_beat_this(
        initial_signature,
        bt,
    )
    # Contrôle ternaire/duple (recherche 2025 : les modèles de meter sont biaisés
    # 4/4 ; 6/8 = 2 groupes de 3, 4/4 = 4 temps égaux) : test de sous-division
    # binaire/ternaire + beats par mesure -> 6/8, 9/8, 12/8, 5/4, etc.
    signature, compound_fix = _refine_compound_vs_duple(beats, bt, signature, onset=onset, sr=sr, hop=hop, refine_params=refine_params)

    metric_level_candidates = _metric_level_candidates(
        signature,
        bt,
        choose_phase,
    )

    confidence = float(meter.get("confidence") or 0.0)
    confident = confidence >= float(confidence_threshold)
    numerator = int(signature.split("/", 1)[0])
    denominator = int(signature.split("/", 1)[1])

    return {
        "available": True,
        "label": signature if confident else None,
        "suggested_label": signature,
        "numerator": numerator if confident else None,
        "denominator": denominator if confident else None,
        "confidence": round(confidence, 4),
        "confidence_threshold": float(confidence_threshold),
        "candidate_scores": {
            str(k): round(float(v), 6)
            for k, v in (meter.get("scores") or {}).items()
        },
        "initial_signature": initial_signature,
        "duple_refinement": refinement,
        "compound_duple_fix": compound_fix,
        "metric_level": metric_level_candidates,
        "source": "chords_metric_r9",
        "beat_this_checkpoint": str(checkpoint),
        "tempo_bpm": float(np.asarray(tempo_arr).squeeze()),
    }
