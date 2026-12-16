from __future__ import annotations

import numpy as np

from module import ModuleContext


def _best_octave(tempo: float, onset_env, sr: int, hop_length: int = 512) -> float:
    """Correction d'octave : parmi les candidats (x1/2, x2/3, x1, x3/2, x2) dans la
    plage de pulsation perçue [50, 220] BPM, choisir celui dont les temps tombent
    le mieux sur les pics d'onset (moyenne d'onset aux positions de beats)."""
    if tempo <= 0:
        return tempo
    n = len(onset_env)
    if n == 0:
        return tempo
    duration = n * hop_length / float(sr)
    best, best_score = tempo, -1.0
    for mult in (0.5, 2.0 / 3.0, 1.0, 1.5, 2.0):
        cand = tempo * mult
        if not (50.0 <= cand <= 220.0):
            continue
        step = 60.0 / cand
        if step <= 0:
            continue
        times = np.arange(0.0, duration, step)
        frames = np.clip((times * sr / hop_length).astype(int), 0, n - 1)
        score = float(np.mean(np.asarray(onset_env, dtype=float)[frames])) if frames.size else -1.0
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
