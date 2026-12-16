from __future__ import annotations

import numpy as np

from module import ModuleContext


def _best_octave(tempo: float, onset_env, sr: int, hop_length: int = 512) -> float:
    """Correction d'octave (recherche documentaire 2025 : le prior de librosa
    centre ~120 BPM provoque des erreurs d'octave x2/x1/2 ; bonne pratique =
    scorer bpm, bpm/2, bpm*2, etc. par le pic d'autocorrélation de l'enveloppe
    d'onset au lag correspondant). Candidats x1/3..x3 dans [50, 220] BPM."""
    if tempo <= 0:
        return tempo
    env = np.asarray(onset_env, dtype=float)
    n = len(env)
    if n < 64:
        return tempo
    env = env - env.mean()
    # Autocorrélation normalisée de l'enveloppe d'onset (comme le tempogram).
    ac = np.correlate(env, env, mode="full")[n - 1:]
    if ac[0] > 0:
        ac = ac / ac[0]
    best, best_score = tempo, -1.0
    for mult in (1.0 / 3.0, 0.5, 2.0 / 3.0, 1.0, 1.5, 2.0, 3.0):
        cand = tempo * mult
        if not (50.0 <= cand <= 220.0):
            continue
        lag = int(round(60.0 * sr / (hop_length * cand)))
        if lag < 1 or lag >= n:
            continue
        score = float(ac[lag])
        if score > best_score:
            best_score, best = score, cand
    return best


def run(context: ModuleContext, config=None) -> dict:
    import librosa

    hop_length = 512
    onset_env = librosa.onset.onset_strength(y=context.y, sr=context.sr, hop_length=hop_length)
    tempo_value, beat_frames = librosa.beat.beat_track(
        onset_envelope=onset_env,
        sr=context.sr,
        hop_length=hop_length,
        units="frames",
    )
    tempo = (
        float(np.asarray(tempo_value).reshape(-1)[0])
        if np.size(tempo_value)
        else 0.0
    )
    # Correction d'octave déclarative : paramètre du preset (désactivable).
    octave_correct = True
    if config is not None:
        params = getattr(config, "parameters", None)
        if isinstance(params, dict) and params.get("octave_correct") is not None:
            octave_correct = bool(params["octave_correct"])
    if octave_correct:
        tempo = _best_octave(tempo, onset_env, context.sr, hop_length)
    normalized = {
        "bpm": round(tempo, 3),
        "unit": "noire",
        "confidence": None,
        "source": "librosa.beat",
        "beat_count": int(len(beat_frames)),
    }
    return {
        "raw": {
            "tempo": tempo,
            "beat_frames": np.asarray(beat_frames, dtype=int).tolist(),
        },
        "normalized": normalized,
        "engine": {"version": getattr(librosa, "__version__", None)},
    }
