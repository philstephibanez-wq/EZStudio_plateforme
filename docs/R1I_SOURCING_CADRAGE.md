# R1I — Note de cadrage (étape 0) : sourcing documentaire déclaratif + Web Search amont

Date : 2026-12-07. Branche : `master`. Issue : #51 (epic R1I). Plan de référence :
`Plan_R1I_WebSearch_Whitelist_Blacklist_EZStudio.md`.

## 1. Point d'entrée actuel de l'expertise

L'expertise documentaire Ministral est lancée hors ordonnanceur par
`apps/ezs_lab/scripts/profile-mistral-local.py` (commande `lab:profile:once`, voir
`apps/ezs_lab/src/Command/ProfileOnceCommand.php`). Le script lit le prompt actif
canonique (`profile_expertise_prompt_revision` + `profile_expertise_prompt_active`, BDD lab,
lecture seule) et la chanson (`songs.title/artist`), produit un résultat JSONL (11 items)
persisté dans `profile_local_results` + `profile_expertise_attempts`.

## 2. Frontière exacte du pipeline (constatée dans le code)

| Phase | Code actuel | Fichier:ligne |
|---|---|---|
| Collecte structurée | `resolve_identity` (MusicBrainz artist, MBID + alias), `mb_get` (recording/work, cache `mb_cache`) | `profile-mistral-local.py:242`, `:272` |
| Collecte web | `search()` — DDGS puis repli scraping DDG HTML, requêtes **codées en dur** `QUERIES` | `:52`, `:31` |
| Qualification / corpus | score **codé en dur** `r2c_score`, allowlist **codée en dur** `TRUSTED_DOMAINS`, plafond **codé en dur** `MAX_PER_ITEM_R2C = 4`, validation `source_ok` (domaine exact + UUID MBID) | `:372`, `:338`, `:370`, `:352` |
| Inférence | `infer()` — corpus en message system avec avertissement anti-injection, prompt en user, llama-server `mistral` | `:96` |
| Gates post-inférence | E3 (sources ⊆ corpus, domaines fiables) `:440`, R2D (cohérence déterministe) `:442`, validation identité (item 7 vs alias MBID) | `:440+` |
| Contrat de sortie | JSONL 11 items, validateur commun `profile_reconciliation/validate_expertise.py` | — |

## 3. Décisions métier actuellement codées en dur dans le Python (cibles R1I)

1. `QUERIES` (:31) — requêtes de recherche par item (preset « R1H »).
2. `PRESET = "R1H"` (:27) — nom du preset codé en dur.
3. `TRUSTED_DOMAINS` (:338) — allowlist de domaines (whitelist implicite, « certifiée »).
4. `MAX_PER_ITEM_R2C = 4` (:370) — plafond de sources par item.
5. `r2c_score` (:372) — poids de classement (artiste +2, titre +1, domaine fiable +2, MB +1).
6. `source_ok` (:352) — règle de domaine exact + structure MBID (UUID).
7. `max_per_item=3` (:52) — plafond de résultats par requête.

Le moteur Python conserve les mécanismes techniques génériques (réseau, normalisation,
calcul, parsing, stockage, orchestration) : toutes les décisions ci-dessus doivent sortir
du code vers une configuration déclarative versionnée (étape 1).

## 4. Baseline reproductible (étape 0)

- Cas de référence : **song 69** (« Il était… » — Gérard Lanvin), **run 442**.
- Résultat actuel conservé : artifact `artifact-000442-profile_json-8fdc6fe919c4` dans
  `scientific_artifact_payloads.payload` (clé tonalité stockée en EN : `"B"` / `"minor"`).
- Reproduction : relancer l'expertise sur song 69 via l'UI lab (`/profile?song=69`) ou
  `APP_ID=ezs_lab php bin/console lab:profile:once <job>` ; comparer le JSONL produit avec
  l'artifact ci-dessus (baseline « sans web search déclaratif »).

## 5. Points d'intégration R1I (étape 1 → livrables contrats)

Contrats à définir dans `apps/ezs_lab/schemas/` + exemples dans `apps/ezs_lab/contracts/`
(conventions existantes : `ezstudio.<domaine>.vN`, Draft 2020-12, empreinte sha256) :

- `expertise-sourcing.v1.schema.json` — configuration déclarative unique couvrant :
  fournisseur web search + requêtes par item, politique de sources (whitelist/blacklist,
  portée globale ou par item, correspondance de domaine stricte), poids de classement,
  seuils/plafonds de corpus, motifs normalisés de rejet, version + empreinte.
- Exemple valide `expertise-sourcing.v1.example.json` (migration des valeurs actuelles :
  `QUERIES`, `TRUSTED_DOMAINS`, plafond 4, poids R2C) + exemples invalides sous
  `contracts/examples-invalid/`.
- Validateur offline `apps/ezs_lab/scripts/validate-r1i-sourcing.py` (jsonschema
  Draft202012, clés dupliquées et non-finis rejetés, empreinte recomputée).

**Store runtime éditable (complément étape 1)** : la config n'est PAS lue depuis le
dépôt à l'exécution. Elle est persistée en BDD lab, versionnée et éditable depuis la
page Profile (popup) :
- tables `expertise_sourcing_config_revision` + `expertise_sourcing_config_active`
  (pattern `ProfileExpertisePrompt` : création sans activation automatique, activation
  explicite, empreinte sha256 vérifiée) — `EZSLab\Service\SourcingConfigRegistry` ;
- validation stricte côté PHP : `EZSLab\Service\SourcingConfigValidator` (miroir du
  schéma ; empreinte canonique identique au validateur Python, cross-checké en test) ;
- UI : page `/sourcing-config` (`SourcingConfigController` + template) ouverte en popup
  via le composant shared réutilisable `EZS.editorModal`
  (`shared/assets/js/ezs-editor-modal.js` + `@shared/_editor_modal.html.twig`, modal
  Bootstrap/jQuery) — le même composant ouvre aussi l'éditeur de prompt
  (`/profile/expertise-prompt/page`) depuis la page Profile ;
- le fichier `contracts/expertise-sourcing.v1.example.json` ne sert que de **seed**
  initial (première initialisation) et d'exemple de contrat.

**Étape 2 — moteur 100% déclaratif (fait)** : `profile-mistral-local.py` ne contient
plus aucune requête ni domaine en dur (`QUERIES`, `TRUSTED_DOMAINS`, `PRESET` supprimés).
- la config est chargée depuis la **révision active en BDD** (empreinte sha256 vérifiée,
  fail-closed) ; repli explicite et journalisé sur le seed du dépôt si aucune révision ;
- adaptateurs Web Search interchangeables (`DdgsProvider`, `DdgHtmlProvider`, interface
  `search(query, max_results)` normalisée) choisis par `web_search.provider` ;
  `web_search.enabled=false` = repli sources structurées uniquement ;
- requêtes par item, plafonds, `https_only`, timeout viennent de `web_search` ;
- whitelist/blacklist appliquées par `source_policy_for()` : correspondance de domaine
  **stricte** (exact, ou sous-domaines uniquement si `match=subdomains`), portée
  globale ou par item, blacklist `exclude` avant classement / `penalize` avec pénalité ;
- la révision et l'empreinte de la config sont enregistrées dans les steps du run.
- Validation E2E (song 69 / run 442, tentative #4) : config BDD rev #1 chargée, recherche
  38 sources, qualification, inférence, gates E3/R2D OK ; résultat `done` non dégradé.

**Étapes 3+4 — ranking déclaratif + corpus borné traçable (fait)** :
- `qualify_corpus()` dans `profile-mistral-local.py` : blacklist `exclude` avant
  classement, `penalize` avec pénalité déclarative, score = somme pondérée des
  sous-scores (relevance, authority, recording_match, evidence_quality, freshness)
  par `ranking.weights` + bonus whitelist plafonné à `whitelist_bonus_max`
  (jamais véracité) ; rejet si `score <= ranking.min_score` (`low_score`) ou
  pertinence nulle (`off_topic`) ; dédup URL normalisée (`duplicate_url`) ;
  syndication par contenu normalisé (`syndication_duplicate`) ; plafond
  `corpus.max_sources_per_item` (`over_budget`, les whitelistées jamais éjectées).
- **Trace complète** persistée dans `profile_local_results.sourcing_trace_json`
  (nouvelle colonne, guard ALTER PHP + Python) : par item, retenus et rejetés avec
  score, sous-scores, policy et motifs normalisés (`rejection_reasons` du contrat) +
  version/empreinte de la config appliquée. Le JSONL final garde son contrat à 4 clés
  inchangé ; seules les sources retenues y figurent (gate E3 ⊆ corpus whitelisté).
- Validation : smoke unitaire de tous les motifs + E2E song 69/run 442 (tentative #5,
  `done`, trace 8640 octets / 10 items persistée).

**Étape 7 — benchmark avec/sans Web Search (fait)** : `scripts/benchmark-r1i-websearch.py`
(d sangre : copie de la BDD en var/tmp, 2 modes par chanson, rapport JSON
`var/tmp/r1i_benchmark_<ts>.json`). Résultat (songs 10/22/69, 2026-12-07) :
- web ON : couverture 6/11, 0/11, 5/11 items ; sources retenues 41/0/26 ;
  rejets tracés (off_topic, over_budget, syndication_duplicate) ; recherche ~170-184 s
  (DDGS), inférence 8-33 s.
- web OFF (sources structurées MB seules) : couverture 0/11 partout (gate E3 +
  prompt : rien de prouvé) — le web search est bien le moteur de couverture.
- Réserve : song 22 → 52/52 candidats off_topic (heuristique pertinence artiste/titre
  dans le texte) ; à calibrer via les poids déclaratifs si besoin.
- Fix générique « durée d'une collection » (ex. Apple « 8 min pour 2 titres ») :
  sous-score `recording_match` structurel — niveau enregistrement (MB recording/work,
  /track/, /song/) > titre dans l'URL > niveau collection (/album/, /release/,
  /artist/, /playlist/) ; + gate R2D scoping titre étendu à l'item 2. Aucun domaine ni
  chanson en dur ; les poids restent ajustables via la config éditable (UI).

**Étape 6 — tests contractuels** : `scripts/test-r1i-sourcing.py`, 39 tests offline OK.

**R1I v2 — sondes structurées + passe de vérification (fait)** :
- schéma `expertise-sourcing.v2` (rétro-compatible v1) : `structured_probes` (templates
  d'URL API https par item, mapping JSON des champs, provenance `probe:<id>`) +
  `inference` (`max_tokens`, `verify_pass`) ;
- le moteur exécute les sondes AVANT la recherche web (ex. API Deezer sans clé :
  durée exacte 236 s pour « Il était (mon père) », crédits, lien track) ;
- passe de vérification LLM : re-vérifie chaque valeur non nulle contre le corpus,
  ne retenu que si les 11 item_id sont exactement présents (garde-fou) ;
- config active BDD v2.0.0 (27 domaines whitelistés incl. api.deezer.com/deezer.com/
  radiofrance.fr, requêtes par item vers sources d'autorité, max 5 résultats/requête).

**Progression live (fix UX)** : sonde file accepte `profile_mistral`, `ORCHESTRATOR_BASE_URL`
corrigée (port 8000), validateur client `prompt_revision_id>=0`, payload avec révision,
étapes « En cours » persistées au fur et à mesure + rendues live dans le tableau pipeline,
% réel poussé vers la FIFO, ligne de progression = étape réelle en cours, icône animée
quand running. Fix générique anti « page de collection » pour les preuves de durée.

## 6. Principes repris du plan (impératifs)

- Rien de spécifique à une chanson en dur dans le moteur Python.
- Whitelist = bonus de priorité, **jamais** véracité ; blacklist stricte avant classement.
- Pages web = données non fiables, jamais des instructions pour le modèle.
- Aucun moteur scientifique LAB, preset scientifique ni mesure souveraine LAB modifié.
- Pas de promotion/mutation automatique de preset ; pas de déploiement PROD.
- `enabled=false` doit permettre de retrouver le comportement sans Web Search.
