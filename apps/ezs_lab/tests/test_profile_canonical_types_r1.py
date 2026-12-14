"""Invariants canoniques R1 : types identiques analyse/expertise, unités, sémantique voix."""
import json, pathlib, re, sys, unittest
ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'python/ezs_science/pipeline/profile'))
sys.path.insert(0, str(ROOT / 'scripts/profile_reconciliation'))
from items_projection import load_policy, project_scientific_items
from normalizer import normalize
from engine import parse_detailed

POLICY = load_policy(ROOT / 'contracts')

CANONICAL_TYPES = {
    "1": dict, "1a": list, "1b": list, "1c": list, "2": (int, float),
    "3": dict, "4": dict, "5": dict, "6": list, "7": str, "8": list, "9": list,
}


def full_input():
    char = {
        "duration_seconds": 166.417,
        "time_signature": {"label": "12/8", "decision": "accepted"},
        "tempo": {"bpm": 92.285, "metric_level": {"decision": "accepted", "primary": {"bpm": 92.285, "beat_unit": "quarter"}}},
        "key": {"tonic": "C", "mode": "major"},
        "vocal_f0": {"f0_median_hz": 88.0, "f0_sex_ref_hz": 88.0, "sex_hypothesis": "male"},
    }
    view = {
        "genre_hierarchy": {"candidates": [{"genre_family": "folk_roots", "genre": "singer-songwriter", "subgenre": None}]},
        "vocal_profile": {"dimensions": {"lead_vocal": {"decision": "present", "evidence": [{"role": "direct", "label": "male lead vocal"}]}, "backing_vocals": {"decision": "possible", "evidence": [{"role": "direct", "label": "backing vocals"}]}}},
        "instrumentation": {"candidates": [{"label": "violin", "decision": "candidate"}]},
    }
    return char, view, {}


class CanonicalTypeTests(unittest.TestCase):
    def test_projection_types_match_canonical(self):
        out = project_scientific_items(*full_input(), POLICY)
        for item_id, expected in CANONICAL_TYPES.items():
            if item_id in ("1", "1a", "1b", "1c"):
                continue  # items documentaires, non projetés côté scientifique
            value = out["items"][item_id]["value"]
            self.assertIsNotNone(value, item_id)
            self.assertIsInstance(value, expected, f"item {item_id}: {type(value)} != {expected}")

    def test_item7_string_has_sex_label_prefix(self):
        out = project_scientific_items(*full_input(), POLICY)
        v = out["items"]["7"]["value"]
        self.assertIsInstance(v, str)
        self.assertRegex(v, r"^voix d'homme")
        # le détail pitch est hors value
        self.assertIn("pitch", out["items"]["7"]["detail"])

    def test_item4_unit_always_with_bpm(self):
        out = project_scientific_items(*full_input(), POLICY)
        v = out["items"]["4"]["value"]
        self.assertIsInstance(v["bpm"], (int, float))
        self.assertIsInstance(v["unit"], str)
        self.assertTrue(v["unit"])

    def test_normalizer_maps_legacy_item1_keys(self):
        raw = json.dumps({"item_id": "1", "valeur": {"titre": "Aline", "interprete": "Christophe", "duree": None}, "sources": [], "commentaire": "x"})
        norm, _ = normalize(raw + "\n")
        items, errors, _, _ = parse_detailed(norm)
        self.assertEqual(errors, [])
        self.assertEqual(items["1"]["valeur"], {"title": "Aline", "artist": "Christophe"})

    def test_normalizer_ne_modifie_pas_les_valeurs(self):
        # Anti-fallback : le normalizer ne remplit jamais une valeur null, ne strippe aucun label.
        lines = [
            {"item_id": "2", "valeur": None, "sources": ["https://x"], "commentaire": "DOCUMENTAIRE — Durée de 2 min 50 s (170 s)."},
            {"item_id": "8", "valeur": None, "sources": [], "commentaire": "NON DOCUMENTAIRE — Estimation analytique."},
        ]
        raw = "\n".join(json.dumps(l, ensure_ascii=False) for l in lines) + "\n"
        norm, repairs = normalize(raw)
        self.assertNotIn("coerce", json.dumps(repairs))
        for l in norm.splitlines():
            o = json.loads(l)
            self.assertIsNone(o["valeur"])  # jamais rempli par le système
            self.assertIn("DOCUMENTAIRE", o["commentaire"])  # commentaire brut conservé

    def test_validation_accepte_valeur_null(self):
        # La FIFO ne bloque jamais sur le contenu : valeur null acceptée telle quelle (décision humaine ensuite).
        from validate_expertise import validate
        raw = json.dumps({"item_id": "2", "valeur": None, "sources": ["https://x"], "commentaire": "durée 167 s"}) + "\n"
        r = validate(raw)
        self.assertFalse(any("valeur requise" in e for e in r["errors"]))

    def test_engine_rejects_wrong_type(self):
        # item 3 en chaîne (legacy) doit être rejeté : le canon exige un objet
        raw = json.dumps({"item_id": "3", "valeur": "12/8", "sources": ["https://a"], "commentaire": ""})
        _, errors, invalid, _ = parse_detailed(raw + "\n")
        self.assertIn("3", invalid)
        self.assertTrue(any("meter" in e for e in errors))


if __name__ == "__main__":
    unittest.main()
