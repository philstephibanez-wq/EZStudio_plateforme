# État de qualification ISO/IEC 25010:2023 — Plateforme EZStudio

Ce document décrit, **sans valeur de certification**, où se situe la plateforme au regard des neuf caractéristiques de qualité d'ISO/IEC 25010:2023, vérifié au HEAD `36091ae` / jalon `1.7.0.L0a23` (`apps/ezs_lab`). Il précise la mention de [ARCHITECTURE_RELEASE_GATES.md](ARCHITECTURE_RELEASE_GATES.md) : le gate R5 n'atteste **pas** la conformité 25010:2023 ; il documente ce qui est effectivement prouvé, partiel ou non évalué.

## Niveau global

| Caractéristique 25010:2023 | Niveau actuel | Preuves principales |
| :--- | :--- | :--- |
| **Maintenabilité** | **Structuré et prouvé** (le plus abouti) | Gate R5 : 10 contrats exécutables *fail-closed* (`architecture_contracts/`), tests négatifs en CI ([`.github/workflows/architecture-contracts.yml`](../.github/workflows/architecture-contracts.yml)), profils `--development` / `--strict-coverage`, registre de couverture protégé (GATE-010), modularité monorepo (4 noyaux sous `apps/`, dont 2 fichiers `VERSION` gouvernés `L` et `O`, namespaces et caches isolés) |
| **Sécurité** | Partiel — mécanismes prouvés, limites documentées | Contrôle d'accès `/jobs` (`IS_AUTHENTICATED_FULLY` + `ROLE_ORCHESTRATOR_OPERATOR` + CSRF, [SECURITY_ORCHESTRATOR_ACCESS.md](SECURITY_ORCHESTRATOR_ACCESS.md)), `JobRetrySecurityTest` (rejet 401/403, contrôle IP, validation kind/run/song) ; limites : hooks Git locaux contournables, gouvernance serveur GitHub non effective, aucun audit de sécurité général |
| **Fiabilité** | Partiel — mécanismes prouvés par tests ciblés | Verrouillage exclusif `LockFactory`, rollback compensatoire et réconciliation idempotente inter-bases (recette Issue #2), cycle de vie des jobs avec transitions `fail`/`cancel` ([job_lifecycle.md](job_lifecycle.md)), reprise Caddy/FastCGI exigée par [CONTRAT_METHODOLOGIE.md](CONTRAT_METHODOLOGIE.md) ; pas de mesure de disponibilité continue (MTBF/MTTR) |
| **Compatibilité** | Couvert par conception + tests d'isolation | Isolation stricte des noyaux : BDD distinctes (`data/*.sqlite`), caches `var/cache/<app_id>/`, cookies de session distincts (`EZS_PROD_SESSID` / `EZS_DEV_SESSID`), barrières de chemins (`QueueBarrierPathsTest`), bases de test séparées (recette Issue #2 : zéro résidu sur les bases de production) |
| **Adéquation fonctionnelle** | Partiel — recette fonctionnelle en cours | Machine à états des jobs (Symfony Workflow), FIFO Orchestrator, contrats de retry et d'enveloppes de dispatch (`tests/contracts/`), recettes documentées ([RECETTE_ISSUE_1_DISPATCH.md](RECETTE_ISSUE_1_DISPATCH.md), [RECETTE_ISSUE_2_E2E.md](RECETTE_ISSUE_2_E2E.md)) ; le gate R5 ne couvre pas la recette musicale ni la recette d'exploitation RC |
| **Capacité d'interaction** | Partiel — contrat établi, audit manuel | Standard de dialogues accessibles `EZS.ui.dialog` (interdiction des modales natives, [ui-dialog-standard.md](ui-dialog-standard.md)), audit `scripts/audit_ui_dialogs.py` ; aucun test d'accessibilité automatisé (WCAG) |
| **Flexibilité** (ex-portabilité) | Partiel | Paramétrage par `rules.json` et `.env`, installateur sans effet de bord sur FIFO/BDD/moteurs/presets ; couplage Windows documenté (`AI_MODELS_ROOT` = `H:\AIModels`, `bin/ezs.ps1`) : pas de portabilité Linux documentée |
| **Sûreté de fonctionnement** (Safety, 2023) | Partiel — par règles de gouvernance | PROD figée (`.prod-frozen`, verrou `apps/ezscore/`), étude d'impacts obligatoire avant tout code, interdiction de modifier FIFO / BDD / moteurs scientifiques / presets, verrous anti-réintroduction ; non mesuré |
| **Efficacité de la performance** | **Non évalué** | Télémétrie GPU de l'Orchestrator collectée, mais aucun seuil mesuré ni benchmark automatisé dans les gates ou la CI |

## Ce qui n'est pas acquis

- **Aucune certification ni déclaration de conformité 25010:2023.** Ce document décrit un état interne, pas un résultat d'évaluation tierce partie.
- L'**efficacité de la performance** n'a aucun critère mesurable défini (temps de réponse, utilisation des ressources, capacité).
- La **recette d'exploitation RC** exigée par le gate R5 reste à documenter et n'est vérifiée par aucun contrôle automatisé.
- La **gouvernance serveur GitHub** (protection de branches et de tags, contrôle requis, interdiction de contournement) reste un chantier distinct : aucun tag stable ne doit être publié tant qu'elle n'est pas effective ([ARCHITECTURE_RELEASE_GATES.md](ARCHITECTURE_RELEASE_GATES.md)).
- Les niveaux ci-dessus sont constatés au jalon courant ; toute évolution des contrats, tests ou gates invalide cette table et appelle une mise à jour.

## Conventions de niveau utilisées

- **Structuré et prouvé** : exigences traduites en contrôles exécutables bloquants, exécutés en CI sur chaque push/PR/tag.
- **Partiel** : mécanismes ou règles existants, prouvés par tests ciblés ou recettes documentées, sans couverture ni mesure systématique.
- **Non évalué** : aucune preuve ni critère défini dans le dépôt.
