from __future__ import annotations

import numpy as np

from module import ModuleContext


def _params(config) -> dict:
    params = getattr(config, "parameters", None)
    return params if isinstance(params, dict) else {}


def _harmonic(context: ModuleContext) -> tuple[np.ndarray, int]:
    # Réutilise la composante harmonique HPSS mise en cache par le module meter
    # quand elle existe, sinon la calcule.
    h = getattr(context, "_meter_harmonic", None)
    hsr = getattr(context, "_meter_harmonic_sr", None)
    if isinstance(h, np.ndarray) and hsr == int(context.sr) and h.shape == context.y.shape:
        return h, int(context.sr)
    import librosa

    harmonic, _ = librosa.effects.hpss(np.asarray(context.y, dtype=np.float32))
    return harmonic, int(context.sr)


def run(context: ModuleContext, config=None) -> dict:
    import librosa

    # Déclaratif : toutes les bornes viennent du preset (parameters.*).
    p = _params(config)
    f0_min = float(p.get("f0_min_hz", 65.0))
    f0_max = float(p.get("f0_max_hz", 500.0))
    male_max = float(p.get("male_max_hz", 125.0))
    female_min = float(p.get("female_min_hz", 250.0))
    min_voiced = float(p.get("min_voiced_ratio", 0.05))
    sex_pct = float(p.get("sex_percentile", 20.0))

    harmonic, sr = _harmonic(context)
    # piptrack sur la composante harmonique : F0 par frame où un pic existe.
    pitches, magnitudes = librosa.piptrack(
        y=harmonic, sr=sr, fmin=f0_min, fmax=f0_max, threshold=0.1
    )
    voiced = []
    for t in range(pitches.shape[1]):
        idx = magnitudes[:, t].argmax()
        if magnitudes[idx, t] > 0:
            hz = float(pitches[idx, t])
            if f0_min <= hz <= f0_max:
                voiced.append(hz)
    total_frames = int(pitches.shape[1])
    voiced_ratio = (len(voiced) / total_frames) if total_frames else 0.0

    if voiced and voiced_ratio >= min_voiced:
        arr = np.asarray(voiced, dtype=float)
        median = float(np.median(arr))
        p10 = float(np.percentile(arr, 10))
        p90 = float(np.percentile(arr, 90))
        sex_ref = float(np.percentile(arr, sex_pct))
        if sex_ref <= male_max:
            sex = "male"
        elif sex_ref >= female_min:
            sex = "female"
        else:
            sex = "unknown"
        value = {
            "f0_median_hz": round(median, 2),
            "f0_p10_hz": round(p10, 2),
            "f0_p90_hz": round(p90, 2),
            "f0_sex_ref_hz": round(sex_ref, 2),
            "voiced_ratio": round(voiced_ratio, 4),
            "sex_hypothesis": sex,
        }
    else:
        value = {
            "f0_median_hz": None,
            "f0_p10_hz": None,
            "f0_p90_hz": None,
            "voiced_ratio": round(voiced_ratio, 4),
            "sex_hypothesis": "unknown",
        }

    return {
        "raw": {
            "voiced_frame_count": len(voiced),
            "total_frames": total_frames,
            "thresholds": {
                "f0_min_hz": f0_min,
                "f0_max_hz": f0_max,
                "male_max_hz": male_max,
                "female_min_hz": female_min,
                "min_voiced_ratio": min_voiced,
            },
        },
        "normalized": {**value, "source": "vocal.f0-harmonic"},
        "calibrated": {"status": "heuristic", "method": "f0_median_sex_thresholds", "confidence": None},
        "engine": {"version": getattr(librosa, "__version__", None)},
    }
