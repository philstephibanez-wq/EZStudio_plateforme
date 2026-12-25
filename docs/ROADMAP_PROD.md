# Roadmap PROD — architecture cible de la plateforme

## 1. Trois instances FrankenPHP dédiées (legacy intouchable)

| # | Rôle | Port | Proto | Notes |
|---|------|------|-------|-------|
| 1 | **EZScore legacy** | 8501 (127.0.0.1) | HTTP | Cloudflare Tunnel `ezscore.legacy.logandplay.com` → origine `http://127.0.0.1:8501`. **Ne jamais modifier.** |
| 2 | **Plateforme DEV** | 8000 | **HTTPS** | hôtes `ezstudio.local`, `dev|lab|orchestrator.ezstudio.local`, `localhost` — Caddyfile `config/frankenphp/Caddyfile.dev`, cert `H:\FRANKENPHP\certs/cert.pem` (CA « EZS Local CA » dans le magasin racine Windows ; SAN : ezstudio.local + sous-domaines + localhost + 127.0.0.1). SSO Google via loopback HTTP dédié `http://127.0.0.1:8502/connect/google` (Google n'accepte que http://127.0.0.1 en loopback) + handoff de session one-shot vers `*.ezstudio.local:8000`. |
| 3 | **Plateforme PROD** | 8100 | HTTP (TLS par Cloudflare) | racine `H:\EZStudio_plateforme_PROD`, Caddyfile dédié : `http://ezscore.logandplay.com:8100` (front public, noyau `ezscore` figé) + hôtes admin locaux en HTTP. |

- DEV est en **HTTPS** (cookies `secure` des navigateurs stricts — Brave/Edge — exigent un contexte sûr) ; PROD reste en HTTP derrière Cloudflare qui termine le TLS.
- Lanceur `ezs <dev|prod> <commande>` ; `ezs` tout court = aide. Filtre process par nom de dossier racine.
- `ezstudio.local` (apex) est mappé vers le noyau `orchestrator` dans `public/index.php` et servi par `Caddyfile.dev` ; entrée dans le fichier hosts Windows (`127.0.0.1 ezstudio.local`).

## 2. Stratégie de déploiement PROD à chaque avancée

1. Développer/tester en DEV (instance 2).
2. Déploiement PROD (instance 3) : **maintenance 503 ON** → synchro du répertoire `_PROD` (robocopy) → warmup cache → restart `ezs prod` → tests de fumée → **maintenance OFF**.
3. En cas de régression : rollback (réinstaller la version précédente du `_PROD`) ou maintenance ON.

## 3. Auth / ACL (préreq. avant exposition PROD)

- **Login + SSO dans `shared/`** : page unique `shared/templates/security/login.html.twig` (toggle œil mdp, bloc erreur), `shared/src/Security/` (GoogleAuthenticator, RoleBasedAuthSuccessHandler, handoff loopback).
- **Cookie de session `domain=.ezstudio.local`** : couvre l'apex `ezstudio.local` ET tous les sous-domaines — la session admin suit sur dev/lab/orchestrator sans ré-identification. Cible post-login relativisée (même hôte). Fix de la boucle infinie de login sur Brave/Edge (v5.0a2).
- **Déconnexion** : lien « Déconnexion » dans le header partagé ; `ApexLogoutSuccessHandler` (listener `LogoutEvent`) redirige vers `https://ezstudio.local:8000/` depuis n'importe quel hôte (v5.0a5).
- Rôles `ROLE_USER` / `ROLE_ADMIN` ; **orchestrator + lab = `ROLE_ADMIN` uniquement** (access_control `^/` → ROLE_ADMIN, `^/$`, `^/(login|logout|connect/google)`, `^/shared/` publics).
- Comptes de test (dev) : `admin@ezstudio.local` / `Admin1234!` (ROLE_ADMIN), `editor@…` / `Editor1234!`, `reader@…` / `Reader1234!`, `display@…` / `Display1234!`, `user@…` / `User1234!`.
- Frontend ezscore : jamais d'accès direct BDD plateforme, REST authentifié uniquement.

## 3b. Front ezscore plateforme (v5.0a6-a8)

- `/` = accueil public (anonyme) ; catalogue présenté en lecture seule. `/catalogue` : connecté non-admin uniquement (anonyme → 302 `/`).
- Volet gauche repliable via ☰ dans le header partagé (masque aussi la sonde GPU sur lab/orchestrator) ; responsive PC/tablette/smartphone.
- Poschettes servies depuis `public/uploads/covers/` ; assets `public/shared/**` versionnés depuis v5.0a7.
- Admin → `/infrastructure` ; backoffice `/jobs`, `/hardware`, lab = ROLE_ADMIN (403 sinon).

- **Volet gauche fixe partagé** (`@shared/_app_sidebar.html.twig`, v5.0a9) : squelette commun (style `position:fixed`, carte profil, **Déconnexion**) + nav spécifique passée par chaque page (`sidebar_nav`) : catalogue (Répertoire/Playlists/Groupes/Sessions) vs orchestrator (Infrastructure/Hardware/Ordonnanceur). Masqué via ☰ header (classe `.hidden`, marge contenu ajustée).

- **Catalogue ezscore = BDD lab plateforme** (`EZS_Lab.sqlite`, v5.0a10) : chansons + pochettes via `/uploads/covers/<hash>.<ext>`.

- **Moteurs déclaratifs lab (v5.0a11)** : `contracts/engines/chords.v1.json` (chord-N = évolution du même moteur) et `lyrics.v1.json`, sha256 canonique, mêmes paramètres que legacy, timeline commune. **Profile inchangé.**

- **UI lab STEMS/CHORDS/LYRICS branchée sur la FIFO globale (v5.0a12)** : boutons ▶ du workbench (`templates/profile/home.html.twig`) → `lab_stems_analyze` / `lab_chords_experiment_create` / `lab_lyrics_analyze` (POST) → `analysis_jobs` (`dispatch_owner=orchestrator`) → `OrchestratorQueueClient->dispatch('lab', …)` → `job_queue` orchestrator (FIFO R1, `waiting`). Vérifié E2E en dev : login apex → `lab.ezstudio.local` 200, POST lyrics → job `waiting` #N dans `job_queue`. Deux fix inclus :
  - **Auth cross-host lab** : `Shared\Security\OrchestratorUserProvider` lit les comptes en PDO dans `EZS_Orchestrator.sqlite` (source de vérité unique) — le provider entity de lab lisait `EZS_Lab.sqlite` et le refresh du token échouait (`Username could not be found {"id":9}`) → 302 `/login` sur `lab.ezstudio.local`. `User::fromDatabaseRow()` ajouté. `apps/ezs_lab/config/packages/security.yaml` utilise ce provider.
  - **`ORCHESTRATOR_BASE_URL` en `https://`** (`.env`, `.env.local`) : le port 8000 dev ne sert qu'en HTTPS, `http://` faisait répondre Caddy en HTML → `JsonException` au dispatch.

- **ACL fine rapatriée du legacy + playlists/groupes front ezscore (v5.0a13, issues #68–#71)** :
  - `shared/src/Security/Acl/` : `AclPrivilege` (22 constantes identiques legacy) + `PlaylistVoter`, `GroupVoter`, `SongVoter`, `EventVoter` portés à l'identique (sujets = id ou ligne, données PDO dans `EZS_Lab.sqlite` via `LabAclDb`). Règle : ROLE_ADMIN = tout ; playlists : view = publique/owner/invitation acceptée/membre groupe lié, édition = owner ; groupes : `GROUP_CREATE` = ROLE_EDITOR, view = membre, edit/membres/playlists = owner|manager, delete/delegate = owner.
  - `access_control` orchestrator : `^/playlists`, `^/groups`, `^/concert`, `^/api/concert` → ROLE_USER (avant `^/` ROLE_ADMIN).
  - `Shared\Service\AclStore` + `PlaylistController`/`GroupController` (CRUD playlists/groupes, CSRF, rendu serveur) + templates + liens volet gauche. Tables dans `EZS_Lab.sqlite`.
  - Migration données legacy (one-shot, **sans aucun fallback**) : users 5/5 déjà présents ; mapping morceaux UNIQUEMENT par `audio_sha256` — 5 items de playlists exclus (hash absent du catalogue lab, listés dans le rapport) ; 1 groupe « Blues Fiber » + 5 membres, 2 playlists publiques + items + liens portés.
  - Vérifié HTTP : anon `/playlists` → 302 login ; ROLE_USER → 200, `POST /groups` → 403, édition playlist d'autrui → 403 ; non-membre `/groups/1` → 403 ; admin → 200 ; `/jobs` user → 403 (backoffice intact).

## 4. Clôture du legacy (quand la PROD sera stable)

Arrêt du tunnel Cloudflare 8501 (`ezscore.legacy.logandplay.com`) et du process legacy, la plateforme PROD devient le frontal user sur `ezscore.logandplay.com`.
