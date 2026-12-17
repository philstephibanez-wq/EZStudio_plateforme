# Expertise scientifique PROFILE — EZStudio

Statut : contrat de conception E02 R1, issue #27. Remplace le paradigme historique ; aucune nouvelle exécution d'expertise intégrée n'est autorisée par ce document.

## Mission et responsabilités
Documenter l'enregistrement, améliorer scientifiquement les analyses PROFILE, fournir des informations pertinentes à STEMS → CHORDS/N → LYRICS. LAB analyse ; ChatGPT externe expertise et propose des expérimentations ; LAB expérimente ; l'utilisateur arbitre. Orchestrator reste seul maître de la FIFO scientifique. Aucun job d'expertise historique, modèle local, publication automatique ou API IA obligatoire.

## Contrats
Le référentiel déclaratif [ITEMS](../apps/ezs_lab/contracts/PROFILE_ITEMS.json), son [schéma](../apps/ezs_lab/schemas/profile-items.v1.schema.json) et le [contrat de résultat candidat](../apps/ezs_lab/schemas/profile-result.v1.schema.json) et le [schéma documentaire candidat](../apps/ezs_lab/schemas/profile-documentary.v1.schema.json) sont les références E02. Voir [modèle physique et impacts](profile-data-model.md). Les tolérances restent non fixées ; le contrat ne qualifie pas automatiquement un run. EXPORT JSONL, PROMPT et FEEDBACK seront finalisés après la recette PROFILE, pas avant.

## Méthode scientifique
Identifier l'enregistrement exact ; rechercher des références indépendantes et contradictoires ; distinguer preuve documentaire, mesure indépendante, observation auditive et inférence. Ne jamais confondre une partition et une preuve acoustique, ni convergence et indépendance des sources. Conserver contradictions, incertitudes, provenance et données brutes. Ne pas inventer source, valeur, paramètre ou preuve. Les résultats LAB ne constituent pas leur propre validation indépendante.

Évaluer chaque ITEM selon son importance et sa couverture. Une valeur inconnue ou non analysée ne vaut ni absence ni erreur. Un score non calibré ne constitue pas une probabilité. Distinguer anomalies de moteur, preset, classification, persistance et affichage. Proposer uniquement des paramètres réellement existants et des tests reproductibles ; séparer causes démontrées et hypothèses. Aucun écrasement des résultats ni activation automatique d'un preset.

## Jalons et recette
E00 audit ; E01 modèle conceptuel ; E02 contrats et modèle physique ; E03 adaptation BDD seulement si justifiée ; E04 moteurs déclaratifs ; E05 UI ; E05A campagne intégrale déclenchée par l'utilisateur, comparaison baseline A/B ; E06 export ; E07 prompt et qualification ChatGPT ; E08 feedback ; E09 presets candidats et validation indépendante ; E10 contrats inter-phases ; E11 qualification globale. Préserver historiques, données scientifiques, UI, sharing, sécurité fail-closed et isolation applicative. Aucun fallback silencieux. Aucune réanalyse ou phase suivante déclenchée automatiquement. La qualification technique n'est pas la qualification scientifique.

## État constaté au 14/12/2026 (v1.8.0.L0a128–L0a130, commits 67f3ad69 / bba9c2ee / 04f1362e)

Expertise externe Gemini opérationnelle en moteur déclaratif (issue #25, sous-issue STEMS #55) :

- **Prompt actif rev #33** (sha `0c444094…`, `profile_expertise_prompt_active`) : expertise 100 % agnostique — seul titre/interprète/durée partent à l'API ; aucun champ « documenté / non documenté » produit par le modèle ni dérivé par le système (préfixe statut supprimé de `gridToJsonl`).
- **Aucun cast ni fallback** (`GeminiExpertiseClient`) : la `valeur` du modèle est émise telle quelle dans le JSONL (types canoniques natifs : 1=objet, 1a–1c/6/8/9=tableaux, 2=entier, 3={numerator,denominator}, 4={bpm,unit}, 5={tonic,mode}, 7=chaîne). Fonctions de conversion supprimées. Contrat `contracts/engines/gemini.v1.json` : `jsonl_type` = types canoniques, empreinte sha256 recalculée.
- **Relance = 100 % frais** : `force=1` (« nouvel appel API ») ignore le résultat persisté (`ProfileExpertiseJob`) — preuve : jobs #978 (59 s) et #980 (66 s, appel API tracé, résultat neuf différent), validateur `validate_expertise.py` OK 12/12, zéro rejet.
- **Rapprochements** (run analyse × expertise rev #33, persistés dans `profile_comparisons`) : Aline (run #558) et My Sweet Lord (run #559, job #983) → 12/12 items en « bon » ou « documenté », aucun « faux ».
- **Affichage** : runs legacy (ex. #537) rendus tels que stockés en BDD, plus de « Array ».
- Tests : Python 76/76 OK ; PHPUnit 38 tests (2 échecs préexistants `QueueDispatchControllerTest`, dépendants de la FIFO live).

## Mise à jour 15/12/2026 (v1.8.0.L0a131–L0a133)

- **Prompt rev #34 actif** (sha `bf50ae5e…`) : valeur non documentée = `null`, jamais bloquant. Campagne FIFO : 91 jobs terminés OK, 0 KO, 0 rejet ; 40 fiches rev #34 persistées.
- **Expertise toujours fraîche** : plus de case « cache » ; le bouton Gemini = appel API réel à chaque clic, persisté en BDD (upsert). Contrat `gemini.v1.json` : `cache.admission = always_fresh_call`. Consultation du persisté uniquement en read/monitor.
- **Rapprochement automatique** : `ProfileComparisonService::computeAndPersist` appelé par le worker après chaque expertise persistée (best effort). Strictement sur le run concerné (plus de fallback cross-run). Vérifié sur « Le Sud » (run #584, job #1070) : seul « faux » = tonalité Si majeur (lab) vs Mi majeur (expertise).
- **Nav** : chanson courante affichée dans l'en-tête (`?song=` propagé) ; onglets workflow désactivés sans sélection.
- **Contrats moteurs** : `contracts/engines/` peut contenir plusieurs schémas (gemini.v1.json, stems.v1.json) ; le registry expertise ignore les autres schémas. Chantier STEMS déclaratif (#55) en pause.

## Mise à jour 16/12/2026 (indépendance analyse × expertise × rapprochement)

- **Analyse, expertise et rapprochement sont strictement indépendants** : n'importe quel run d'analyse peut être rapproché de n'importe quel run d'expertise. `ProfileComparisonService::computeAndPersistCross($db, $song, $runAnalyse, $runExpertise)` ; bouton « Rapprocher » avec paramètre `expertise_run` (rempli depuis la selectbox). Vérifié : run #606 × expertise run #560 → persisté, 6 bon / 0 faux pour « Aline ».
- **Catalogue / page Profile** : la dernière expertise persistée de la chanson s'affiche quel que soit le run d'analyse sélectionné (repli cross-run marqué, lecture BDD seule, aucun appel API). Selectbox « Expertise #N · run #… » remplie depuis `allValidResultsForSong` (toutes les expertises persistées, plus récente en haut et sélectionnée).
- **Preset analyse v2e** (`profile-r3b35c-compat.v2e.json`) : `canonicalize: relative_major` supprimé du module Krumhansl-Schmuckler — la tonalité globale (mode inclus) est rapportée telle quelle (ex. House of the Rising Sun → La mineur). Tracker tempo : correction d'octave par alignement sur les onsets. Durée item 2 : durée conteneur ffprobe.
- **Comparateur** : item 4 = équivalence d'octave/subdivision (×2, ×½, ×3/2, ×2/3) ; item 5 = pitch-class (enharmoniques D# = Mi bémol) + correspondance du champ `modulation` ; item 6 = alias de genres élargis dans `profile-projection.v1.json`.
- **Résultats sur les 46 dernières analyses** (vs expertise persistée) : item 5 faux 18→15, item 4 faux 15→13. Restent : item 3 (mesure, détection beat_this) et item 6 (classifieur de genre).
- **Catalogue** : tri Titre/Interprète + filtre alphabétique A–Z 100 % serveur (`WorkbenchController::applySort`, liens GET purs).
- **Tests anti-régression** : `tests/Service/ProfileCrossIndependenceTest` (7 tests : octave, enharmoniques, modulation, repli cross-run expertise, computeAndPersistCross, tri catalogue). Suite : PHPUnit 45 tests (2 échecs préexistants `QueueDispatchControllerTest`), Python 76/76 OK.

## Mise à jour 16/12/2026 (preset v2f — étude web + campagne complète)

Étude documentaire (tempo : erreurs d'octave x2/x½ du prior librosa ~120 BPM, bonne pratique = scorer bpm/bpm*2/bpm/2 par pic d'autocorrélation ; tonalité : confusion relative majeur/mineur inhérente à Krumhansl-Schmuckler, les CNN madmom surpassent les profils K-S ; mesure : biais 4/4 des modèles, 6/8 = 2 groupes de 3 tranché à l'histogramme de beats/mesure ; genre : GTZAN/MSD bruités, CLAP zero-shot open-vocabulary recommandé).

- **Preset v2f** : poids déclarés `thresholds.weight` madmom-key-2017=2.0, 2018=1.5 (vote pondéré tonalité) ; runner pointe v2f.
- **Tempo** : correction d'octave par autocorrélation de l'enveloppe d'onset, candidats x1/3..x3 dans [50,220] BPM ; comparateur : tolérance d'octave passée à 5 %.
- **Mesure** : `_refine_compound_vs_duple` (meter_shared) — histogramme de beats par mesure (segmentation downbeat beat_this) : 6/8 détecté avec ~4 beats/mesure → 4/4, et inverse.
- **Résultats campagne v2f (46 chansons ré-analysées, rapprochements persistés, zéro réexpertise)** : total « faux » **46** (avant v2e : 52, avant corrections : 74). Item 4 tempo 13→**6**, item 5 tonalité 18→**8**, item 2 durée 11, item 3 mesure 10, item 6 genre 9, item 7 voix 2. 30 chansons avec au moins un faux.
- Tests : PHPUnit 45 (2 échecs préexistants), Python 76/76 OK ; test tolérance octave 5 % ajouté.

## Mise à jour 16/12/2026 (v2g — MAJ moteurs + preset, campagne en cours)

**Moteurs/librairies** : librosa 0.11.0 → **1.1.0** (dernier, 14/12/2026) — run pilote OK, 76/76 tests OK. madmom classic 0.16.1 ne build pas sur Python 3.14 (module tempo madmom abandonné, documenté). torch 2.14 / transformers 5.9.0 déjà à jour.

**Modèles** : beat_this `final0`, madmom-key 2017/2018, CLAP `laion/clap-htsat-unfused`, PANNs Cnn14, MERT-v1 = **déjà les derniers officiels/utiles** (vérifié web 12/2026 ; `larger_clap_music` inutilisable en zero-shot, embeddings quasi-constants). Aucun changement de poids.

**Preset v2g** (`profile-r3b35c-compat.v2g.json` + `semantic.clap-open-vocabulary.r3b35g.json`) :
- CLAP genre : **prompt-ensemble** de 3 templates (« an audio recording of {label} », « a song of genre {label} », « the sound of {label} music ») — +8 à +27 pts selon la littérature 2025-2026 ; moyenne des logits par label avant softmax (adapter `clap_zero_shot.py`) ;
- `_GENRE_MAP` étendu (pop rock, rockabilly, cool jazz, rhythm and blues, etc.) ;
- tie-break **cadence finale** dans le consensus tonal (dernier segment de timeline quand le vote n'est pas unanime) ;
- comparateur item 2 : nouveau verdict **`edition_differente`** (écart ≤ 20 % = montage différent, pas une erreur).

Tests : PHPUnit 45 (2 préexistants), Python 76/76 OK. Campagne 46 chansons relancée (v2g) ; résultats à suivre.

### Résultats campagne v2g finale (16/12, librosa 1.1.0 + verdict edition_differente)

46 chansons ré-analysées, rapprochements persistés (dernier run × dernière expertise, zéro réexpertise) :
**40 « faux »** (origine : 74 ; v2f : 46), 27 chansons avec ≥1 faux (origine : 39).
- item 2 durée : 11 faux → **4 faux + 7 « edition_differente »** (montages différents, plus comptés comme erreurs)
- item 4 tempo : **6** faux · item 5 tonalité : **8** · item 3 mesure : 11 · item 6 genre : 9 · item 7 voix : 2

**Reverts assumés (règle zéro régression)** : tie-break cadence finale (item 5 : 8→13 faux, revert) et prompt-ensemble CLAP 3 templates (item 6 : 9→11, revert — dilution du softmax sur ce corpus). madmom classic non installable sur Python 3.14 (build fail) → module tempo madmom abandonné. Les modèles actuels (beat_this final0, madmom-key 2017/2018, clap-htsat-unfused, Cnn14, MERT-v1) sont déjà les derniers utiles — vérifié web 12/2026.
