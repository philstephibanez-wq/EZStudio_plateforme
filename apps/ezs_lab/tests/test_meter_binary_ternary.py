# -*- coding: utf-8 -*-
"""Tests unitaires detect_binary_ternary + _refine_compound_vs_duple (sans GPU ni audio)."""

import importlib.util
import sys
import types
import unittest
from pathlib import Path

import numpy as np

HERE = Path(__file__).resolve()
ROOT = next(p for p in HERE.parents if (p / 'apps/ezs_lab/python/ezs_science/pipeline/profile/meter_shared.py').is_file())
METER = ROOT / 'apps/ezs_lab/python/ezs_science/pipeline/profile/meter_shared.py'


def load_meter_shared():
    # Stub du probe de phase pour import sans arborescence runtime.
    probe = types.ModuleType('ezs_science.runtime.profile_phase_probe')
    probe.mark = lambda *a, **k: None
    runtime = types.ModuleType('ezs_science.runtime')
    science = types.ModuleType('ezs_science')
    saved = {k: sys.modules.get(k) for k in ('ezs_science', 'ezs_science.runtime', 'ezs_science.runtime.profile_phase_probe')}
    sys.modules['ezs_science'] = science
    sys.modules['ezs_science.runtime'] = runtime
    sys.modules['ezs_science.runtime.profile_phase_probe'] = probe
    try:
        spec = importlib.util.spec_from_file_location('meter_shared_under_test', METER)
        mod = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mod)
        return mod
    finally:
        for k, v in saved.items():
            if v is None:
                sys.modules.pop(k, None)
            else:
                sys.modules[k] = v


def make_onset(beats, sr, hop, fractions, width_frames=2, peak=1.0):
    """Onset synthétique : pics aux positions t0 + frac*T pour chaque intervalle de beat."""
    n = int(round(beats[-1] * sr / hop)) + 10
    onset = np.zeros(n)
    for i in range(len(beats) - 1):
        t0, t1 = beats[i], beats[i + 1]
        for frac in fractions:
            idx = int(round((t0 + (t1 - t0) * frac) * sr / hop))
            onset[max(0, idx - width_frames):idx + width_frames] = peak
    return onset


class DetectBinaryTernaryTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.m = load_meter_shared()

    def test_binary_subdivision_detected(self):
        sr, hop = 22050, 512
        beats = np.arange(0, 20, 0.5)  # 120 BPM, beats à la noire
        onset = make_onset(beats, sr, hop, fractions=[0.5])  # croches
        r = self.m.detect_binary_ternary(beats, onset, sr, hop)
        self.assertEqual(r['label'], 'binary')

    def test_ternary_subdivision_detected(self):
        sr, hop = 22050, 512
        beats = np.arange(0, 20, 0.5)
        onset = make_onset(beats, sr, hop, fractions=[1 / 3, 2 / 3])  # triolets
        r = self.m.detect_binary_ternary(beats, onset, sr, hop)
        self.assertEqual(r['label'], 'ternary')


class RefineCompoundVsDupleTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.m = load_meter_shared()

    def _downbeats(self, beats, per_bar):
        act = np.zeros(len(beats))
        act[::per_bar] = 1.0
        return act

    def test_9_of_8_from_2_of_4(self):
        # Blue Rondo à la Turk : 9 beats/mesure, ternaire -> 9/8 (et non 2/4)
        sr, hop = 22050, 512
        beats = np.arange(0, 60, 0.4)
        onset = make_onset(beats, sr, hop, fractions=[1 / 3, 2 / 3])
        sig, fix = self.m._refine_compound_vs_duple(beats, self._downbeats(beats, 9), "2/4", onset=onset, sr=sr, hop=hop)
        self.assertEqual(sig, "9/8")
        self.assertIsNotNone(fix)

    def test_6_of_8_kept_when_ternary_6_beats(self):
        sr, hop = 22050, 512
        beats = np.arange(0, 60, 0.4)
        onset = make_onset(beats, sr, hop, fractions=[1 / 3, 2 / 3])
        sig, _ = self.m._refine_compound_vs_duple(beats, self._downbeats(beats, 6), "4/4", onset=onset, sr=sr, hop=hop)
        self.assertEqual(sig, "6/8")

    def test_4_of_4_kept_when_binary_4_beats(self):
        sr, hop = 22050, 512
        beats = np.arange(0, 60, 0.5)
        onset = make_onset(beats, sr, hop, fractions=[0.5])
        sig, fix = self.m._refine_compound_vs_duple(beats, self._downbeats(beats, 4), "6/8", onset=onset, sr=sr, hop=hop)
        self.assertEqual(sig, "4/4")

    def test_5_of_4_asymmetric(self):
        # Take Five : 5 beats/mesure, binaire -> 5/4
        sr, hop = 22050, 512
        beats = np.arange(0, 60, 0.45)
        onset = make_onset(beats, sr, hop, fractions=[0.5])
        sig, _ = self.m._refine_compound_vs_duple(beats, self._downbeats(beats, 5), "6/8", onset=onset, sr=sr, hop=hop)
        self.assertEqual(sig, "5/4")

    def test_no_onset_falls_back_to_legacy_rules(self):
        beats = np.arange(0, 60, 0.5)
        sig, _ = self.m._refine_compound_vs_duple(beats, self._downbeats(beats, 6), "4/4", onset=None)
        self.assertEqual(sig, "6/8")


class RefineModeTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.m = load_meter_shared()

    def test_ternary_uses_mode_not_median(self):
        # Histogramme bruité : médiane 2 mais mode 3 -> 9/8 (3 temps, impair), pas 6/8.
        sr, hop = 22050, 512
        # 60 mesures : 28 mesures de 3 beats, 26 de 2, le reste varié
        spans = [3] * 28 + [2] * 26 + [4] * 6
        beats = [0.0]
        for s in spans:
            beats.extend(beats[-1] + 0.4 * np.arange(1, s + 1))
        beats = np.array(beats)
        onset = make_onset(beats, sr, hop, fractions=[1 / 3, 2 / 3])
        act = np.zeros(len(beats))
        idx = 0
        for s in spans:
            act[idx] = 1.0
            idx += s
        sig, fix = self.m._refine_compound_vs_duple(beats, act, "2/4", onset=onset, sr=sr, hop=hop)
        self.assertEqual(sig, "9/8")


if __name__ == '__main__':
    unittest.main()
