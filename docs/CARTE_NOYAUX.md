# Cartographie des noyaux — source de vérité

**Vérifié au HEAD `9886abf` / jalon `1.7.0.L0a24`.** Ce document fait foi sur l'arborescence réelle du monorepo ; en cas de divergence avec le README ou un autre document, ce fichier et le code prévalent. Toute évolution d'arborescence doit mettre à jour ce document dans le même jalon (issue #31).

## Noyaux réels (`apps/`)

4 noyaux, 2 fichiers `VERSION` gouvernés (`L` et `O`, cf. [ARCHITECTURE_RELEASE_GATES.md](ARCHITECTURE_RELEASE_GATES.md)) :

| Répertoire | Namespace PSR-4 | APP_ID | URL (hôte) | VERSION | Statut |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `apps/ezs_orchestrator/` | `Ezs\Web\` | `ezs_orchestrator` (alias historique : `orchestrator`) | `orchestrator.ezstudio.local` | `4.3.0.O0rc16` | Actif — FIFO, supervision, cycle de vie |
| `apps/ezs_lab/` | `EZSLab\` | `ezs_lab` | `lab.ezstudio.local` | `1.7.0.L0a23` | Actif — LAB scientifique, PROFILE |
| `apps/ezscore_dev/` | `EZStudioDev\` | `ezscore_dev` (alias historique : `ezstudio_dev`) | `dev.ezstudio.local` | *(pas de `VERSION` gouverné)* | DEV active |
| `apps/ezscore/` | `EZStudio\` | `ezscore` (alias historique : `ezstudio`) | `ezstudio.local` | *(pas de `VERSION` gouverné)* | **PROD figée** (`.prod-frozen`) |

## Résolution de l'APP_ID

1. **HTTP** : `public/index.php:9-18` route par hôte (table ci-dessus) ; hôte inconnu → variable `APP_ID` de l'environnement, sinon `orchestrator` (alias de `ezs_orchestrator`).
2. **CLI** : `src/Kernel.php:19` résout `APP_ID` (défaut `orchestrator`) ; seules 7 valeurs sont acceptées : les 4 `APP_ID` ci-dessus plus les 3 alias historiques.
3. **Alias historiques** : `orchestrator` → `apps/ezs_orchestrator/`, `ezstudio` → `apps/ezscore/`, `ezstudio_dev` → `apps/ezscore_dev/` (`src/Kernel.php:24-28`). Ils existent pour compatibilité des scripts et de la documentation antérieure ; ne pas les supprimer sans décision explicite.

## Isolation par noyau

- Caches : `var/cache/<app_id>/<env>/` ; logs : `var/log/<app_id>/` (`src/Kernel.php:35-42`).
- Bases SQLite : `data/databases/EZS_Orchestrator.sqlite`, `data/databases/EZS_Lab.sqlite`, `data/databases/ezstudio.sqlite`, `data/databases/ezstudio_dev.sqlite`.
- Schémas canoniques versionnés : `data/schemas/EZS_Orchestrator.sql`, `data/schemas/EZS_Lab.sql` (cf. issue #6, recette du 26/11/2026).
- Config chargée : `shared/config/` (socle) puis `apps/<répertoire>/config/` (noyau) — `src/Kernel.php`.

## Socles mutualisés

- `src/` — namespace `App\` : entités et services partagés (`JobQueue`, `QueueManager`, `EzsFifoTrace`, `App\Gpu`, `App\Version`).
- `shared/` — namespace `Shared\` : config, templates et assets communs.
- `architecture_contracts/` : validateur R5, politique `rules.json`, hooks Git, tests négatifs.

## Exécution (Windows)

- Lanceur unifié : `ezs <dev|prod> <start|stop|restart|status>` (`ezs` tout court affiche l'aide) — le script déployé vit dans `H:\EZS\ezs.ps1` (copie de `bin/ezs.ps1`, alias PowerShell `ezs`), la source de vérité reste `bin/ezs.ps1` du repo.
  - `dev` : racine `H:\EZStudio_plateforme_DEV`, FrankenPHP port **8000** — `prod` : racine `H:\EZStudio_plateforme_PROD`, FrankenPHP port **8100** (deux serveurs FrankenPHP distincts, deux répertoires distincts ; le port est porté par le Caddyfile de chaque racine `config/frankenphp/Caddyfile`).
  - Le lanceur ne touche jamais aux processus de l'autre environnement (filtrage par racine).
  - Chaque env démarre FrankenPHP (`H:\FRANKENPHP`, config `config/frankenphp/Caddyfile` de sa racine) + worker `orchestrator:queue:consume`.
- Commande Symfony ciblée : `$env:APP_ID="<app_id>"; php bin/console ...`.
