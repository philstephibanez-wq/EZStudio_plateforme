# EZStudio Plateforme (`v5.0a1`)

Plateforme unifiée multi-noyaux **Symfony 8.2** regroupant l'ensemble de l'écosystème musical et d'ingénierie audio **EZStudio** au sein d'un monorepo unique, avec isolation stricte des données, des sessions et des cycles de vie.

> **Source de vérité de l'arborescence :** [docs/CARTE_NOYAUX.md](docs/CARTE_NOYAUX.md). En cas de divergence, ce fichier et le code prévalent.

---

## Architecture du Monorepo

```text
H:\EZStudio_plateforme_DEV\
├── apps/
│   ├── ezs_orchestrator/  # Orchestrator : FIFO scientifique, supervision, cycle de vie (VERSION gouvernée O)
│   ├── ezs_lab/           # LAB : laboratoire audio, PROFILE, extraction stems/paroles/accords (VERSION gouvernée L)
│   ├── ezscore_dev/       # EZScore DEV (branche de développement active)
│   └── ezscore/           # EZScore PROD figée (.prod-frozen)
├── src/                   # Kernel multi-noyaux + socle PHP mutualisé (App\ : entités, services partagés)
├── shared/                # Config, templates et assets mutualisés (Shared\)
├── data/
│   ├── databases/         # Bases SQLite isolées par noyau (EZS_Orchestrator, EZS_Lab, ezstudio, ezstudio_dev)
│   └── schemas/           # Schémas canoniques versionnés (EZS_Lab.sql, EZS_Orchestrator.sql)
├── architecture_contracts/ # Gate R5 : validateur, politique, hooks Git, tests négatifs
├── public/                # Point d'entrée HTTP unique avec routage par hôte
├── var/                   # Caches et logs isolés par noyau (var/cache/<app_id>/, var/log/<app_id>/)
└── VERSION                # Version globale de la plateforme (v5.0a1)
```

---

## Cartographie des 4 Noyaux

Détail complet (APP_ID, namespaces, aliases historiques, résolution) : [docs/CARTE_NOYAUX.md](docs/CARTE_NOYAUX.md).

| Application (`APP_ID`) | Hôte local | Namespace PHP | Base de données | Statut |
| :--- | :--- | :--- | :--- | :--- |
| **Orchestrator** (`ezs_orchestrator`) | `orchestrator.ezstudio.local` | `Ezs\Web\` | `data/databases/EZS_Orchestrator.sqlite` | Actif |
| **EZS_Lab** (`ezs_lab`) | `lab.ezstudio.local` | `EZSLab\` | `data/databases/EZS_Lab.sqlite` | Actif |
| **EZScore DEV** (`ezscore_dev`) | `dev.ezstudio.local` | `EZStudioDev\` | `data/databases/ezstudio_dev.sqlite` | DEV active |
| **EZScore PROD** (`ezscore`) | `ezstudio.local` | `EZStudio\` | `data/databases/ezstudio.sqlite` | **PROD figée** |

---

## Versioning & Gouvernance

* **Double niveau conjugué :** chaque noyau conserve son fichier `apps/<app_id>/VERSION` indépendant, conjugué avec la version globale de la plateforme (`VERSION` racine) sous la forme **`<version_site>+pf<version_plateforme>`** (ex. `v4.3a24+pf5.0a1`). Règles complètes : [docs/VERSIONING.md](docs/VERSIONING.md).
* **Gouvernance R5 :** tags annotés contrôlés, contrats architecturaux exécutables, profils `development` / `strict-coverage` — voir [docs/ARCHITECTURE_RELEASE_GATES.md](docs/ARCHITECTURE_RELEASE_GATES.md).
* **Protection de la PROD :** le noyau `apps/ezscore/` est verrouillé (`.prod-frozen`). Aucune modification directe n'y est effectuée ; toute évolution passe par `apps/ezscore_dev/` puis par un déploiement validé.
* **Synchronisation GitHub :** effectuée par l'utilisateur uniquement ; aucun push par l'agent (cf. [docs/CONTRAT_METHODOLOGIE.md](docs/CONTRAT_METHODOLOGIE.md)).

---

## Démarrage rapide

```powershell
# Démarrer / arrêter / redémarrer la plateforme (FrankenPHP port 8000 + worker Orchestrator)
.\bin\ezs.ps1 start
.\bin\ezs.ps1 status

# Exécuter une commande Symfony ciblée sur un noyau précis
$env:APP_ID="ezs_lab"; php bin/console debug:router
```

## Sources documentaires musicales

Musical tempo and key data provided by
[GetSongBPM](https://getsongbpm.com/).
