# CDC — Pipelines scientifiques (EZStudio_lab)

> **Statut** : document vivant. Il évolue à chaque refacto/évolution touchant le
> workflow scientifique ; chaque jalon qui modifie un pipeline doit mettre à jour
> ce document dans le même commit.
>
> **Version de référence** : `1.7.0.L0a36` · Issue de suivi : #6 (maintenance),
> #25/#27 (pipelines), #32 (données en BDD).

---

## 1. Objet et périmètre

Ce document décrit le **workflow scientifique d'EZStudio_lab** : les étapes
(*steps*) d'analyse d'un morceau, les types de jobs associés, leurs dépendances
et la boucle d'amélioration des presets.

Il ne couvre pas :
- l'ordonnancement (voir `docs/cdc-queue-orchestrator.md`) ;
- le cycle de vie des jobs (voir `docs/job_lifecycle.md`) ;
- le modèle de données PROFILE (voir `docs/profile-data-model.md`) ;
- l'expertise ChatGPT en détail (voir `docs/expertise.md`).

## 2. Le modèle en une phrase

> **Un morceau traverse 4 steps ; chaque step produit un résultat d'analyse,
> éventuellement consolidé par une expertise ; le step PROFILE est la
> fondation dont tous les autres consomment les mesures.**

## 3. Steps et types de jobs

### 3.1 Les 4 steps (ordre du workflow)

| Rang | Slug machine | Libellé UI | Rôle |
|---|---|---|---|
| `step10` | `profile` | Profile | **Caractérisation fondateur** de l'enregistrement : tonalité, tempo, métrique, instruments présents, structure, configuration acoustique, paroler/crié, compositeur… |
| `step20` | `stems` | Stems | Découpage en pistes **guidé par les instruments identifiés par profile** |
| `step30` | `chords` | Chords/N | Génération des accords et n-accords à partir de la tonalité/tempo/métrique de profile |
| `step40` | `lyrics` | Lyrics | Paroles : analyse → recherche web → rapprochement |

Les rangs sont espacés de 10 pour permettre l'insertion d'un step futur sans
renumérotation. Le slug machine est la clé stable utilisée partout (BDD,
artefacts, presets, code) ; le rang n'y entre jamais.

### 3.2 Les 2 types de jobs par step

| Type de job | Slug | Obligatoire | Rôle |
|---|---|---|---|
| Analyse | `analyse` | oui — 1 par step | Calcul scientifique de l'item |
| Expertise | `expertise` | non — à la demande | Vérification/validation du résultat d'analyse (ChatGPT + sources documentaires web) |

### 3.3 Clé de job

```text
{step}.{type}   →   profile.analyse
                    profile.expertise
                    stems.analyse
                    chords.expertise
                    lyrics.expertise   …
```

La clé est stable vis-à-vis de l'ordre : si les dépendances évoluent, les clés
et l'historique en BDD ne changent pas.

## 4. Le workflow et ses dépendances

```text
PROFILE (fondation — collecte du maximum d'infos sur l'enregistrement)
  │  tonalité, tempo, time signature, instruments, structure,
  │  configuration acoustique, paroler/crié, compositeur…
  │
  │   boucle : analyse → expertise → rapprochement (bon / faux / non documenté)
  │            → amélioration du preset (itérée jusqu'à bons résultats)
  │
  ├─→ STEMS     : découpage instrumenté selon ce que profile a identifié
  │              (les bons modèles de séparation selon ce qui joue)
  ├─→ CHORDS/N  : accords/n-accords calculés avec tonalité, tempo, métrique
  │              fournies par profile (jamais redétectées en parallèle)
  └─→ LYRICS    : analyse → recherche web → rapprochement (le contexte
                 titre/artiste/instrumentation de profile alimente le
                 rapprochement)
```

### 4.1 PROFILE est la fondation

PROFILE n'existait pas dans l'ancien EZScore : l'ancien produit enchaînait
stems → accords avec des hypothèses génériques, donc des erreurs en cascade.
Ici, l'enregistrement est **caractérisé d'abord**, puis chaque step aval
**consomme** ces mesures au lieu de les redétecter.

**Règle de source unique appliquée aux données musicales** : une mesure
(tonalité, tempo, métrique, instruments…) est produite par `profile.analyse`
une seule fois ; les steps aval la lisent, ne la recalculent jamais.

**Conséquence d'ordonnancement** : sur un même morceau, `profile.analyse` doit
précéder `stems.analyse` et `chords.analyse`. Cette dépendance est exprimée au
niveau de l'orchestrateur (acteur × type × step), pas codée en dur dans les
workers.

### 4.2 La boucle de convergence (profile) : analyse → expertise → rapprochement

```text
profile.analyse ──→ profile.expertise ──→ rapprochement ──→ verdict par item
      ▲                                                          │
      │                  preset ajusté                             │
      └────────── amélioration du preset ←─────────────────────────┘
              (tant que les résultats ne sont pas satisfaisants)
```

- **Analyse** (`profile.analyse`) : produit les mesures brutes et **met à jour
  les items documentaires** (ceux qui seront sourcés : crédits, durées,
  tonalité…).
- **Expertise** (`profile.expertise`, optionnelle) : vérifie chaque item contre
  des sources documentaires web ; contrat de sortie :
  `{item_id, valeur, sources[], commentaire}` — toute valeur citée est sourcée.
- **Rapprochement** : compare analyse et expertise item par item, verdict à
  trois états : **bon** / **faux** / **non documenté**. Les écarts alimentent
  l'ajustement du preset.
- Les presets sont versionnés (`apps/ezs_lab/presets/`, historique immuable
  avec empreintes) ; chaque analyse référence le preset exact qui l'a produite
  (`preset.loaded` : id, révision, sha256).
- Le **journal forensic** (`profile-forensic.jsonl`, page
  `/workbench/profile/forensic-diagnostic`) trace chaque étape du moteur avec
  ses durées : c'est l'outil de debug pour améliorer presets et temps de
  réponse.

### 4.3 L'expertise (type de job optionnel)

L'expertise (`{step}.expertise`) est un job indépendant de l'analyse, piloté
par la queue globale (ex. job #668 : prompt n°9, recherche documentaire Brave,
quotas ChatGPT suivis par le ledger `var/ezs_quota_attempts/`). Elle valide ou
corrige le résultat d'analyse ; sa sortie est un artefact au même titre que
celle de l'analyse.

**Contrat de sortie de l'expertise** (figé d'après le run #668) :

```json
{"item_id": "1a", "valeur": "George Harrison",
 "sources": ["https://…", "…"],
 "commentaire": "Parolier crédité. …"}
```

Règle : **toute valeur citée doit être sourcée** (`sources[]` non vide) ;
`item_id` suit la nomenclature des items du step (ex. `1`, `1a`, `1b`, `2`…).
Le rapprochement (analyse vs expertise) attribue ensuite à chaque item un
verdict **bon / faux / non documenté**.

## 5. Sources de vérité et artefacts

| Donnée | Source unique | Notes |
|---|---|---|
| Résultats d'analyse (`profile_json`, …) | **BDD** `scientific_artifact_payloads` | issue #32 — plus de fichiers `profile.json` sur disque |
| Historique des presets | `apps/ezs_lab/presets/history/` (immuable) | empreintes SHA, pas de réécriture |
| Quotas/tentatives ChatGPT | `var/ezs_quota_attempts/*.json` (ledger R2) | volontairement hors BDD (isolation, atomicité) |
| Trace de diagnostic | `profile-forensic.jsonl` + archivage `EZStudio_Run_Reports` | télémétrie jetable, redaction sécurité |
| Stems (WAV) | disque | volumétrie, hors BDD |

## 6. Le moteur : package `ezs_science`

Le moteur scientifique est le package Python `apps/ezs_lab/python/ezs_science/`
(convention `ezs_<domaine>`), exécuté par le worker
(`apps/ezs_lab/analysis/worker_entrypoint.py`) :

```text
ezs_science/
├── pipeline/
│   ├── profile/    runner + modules (tuning, meter, CLAP, passt, madmom…)
│   │               + preset_registry + réconciliation/projection
│   └── stems/      runner de séparation de pistes
├── runtime/        contrats presets, plan d'exécution, décision, probes
├── distributed/    protocole worker distribué (capacités GPU, modèles)
└── jobs/           adaptateurs de jobs
```

Règles :
- `scripts/` = outils opérateur manuels uniquement ; le moteur n'y entre jamais ;
- les schémas de contrats (`ezstudio.profile.v1`, …) sont des identifiants de
  données versionnés : ils ne suivent pas les renommages de code ;
- `architecture_contracts/validate.py` épingle le worker PROFILE reviewé par
  empreinte SHA (GATE-012/014) : toute modification de
  `ProfileOnceCommand.php` exige une re-revue explicite et la republication de
  l'empreinte (diff justifiée dans le commit).

## 7. Nommage — résumé de la convention

| Objet | Convention | Exemples |
|---|---|---|
| Step | slug `a-z0-9_`, rang par dizaines | `profile` (`step10`), `stems` (`step20`) |
| Type de job | `analyse`, `expertise` | — |
| Clé de job | `{step}.{type}` | `profile.analyse` |
| Package Python moteur | `ezs_<domaine>` | `ezs_science` |
| Schémas de contrats | `{marque}.{domaine}.{version}` | `ezstudio.profile.v1` (immuable) |
| Artefacts | `artifact-{run:06d}-{role}-{empreinte}` | `artifact-000435-profile_json-4cda98bd…` |

## 8. Évolutions prévues (le CDC suivra)

- Expérimenter l'expertise sur `chords` et `lyrics` (aujourd'hui principalement
  profile) ;
- exprimer les dépendances inter-steps (profile → stems/chords) au niveau de
  l'ordonnanceur si les exécutions parallèles par morceau se généralisent ;
- qualification R5 de l'architecture (EZS-ARCH-001…010) — le gate passe en
  profil `development` en attendant.
