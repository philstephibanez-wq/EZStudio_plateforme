# Architecture d'acces et securite - Orchestrateur (`/jobs`)

## 1. Controle d'acces applicatif (Symfony Security)
- Toutes les routes `^/jobs` exigent `IS_AUTHENTICATED_FULLY` et `ROLE_ORCHESTRATOR_OPERATOR` (`config/packages/security.yaml`).
- Les actions critiques (`POST /jobs/{id}/retry` et `POST /jobs/{id}/delete`) appliquent une double barriere :
  1. Attribut `#[IsGranted('ROLE_ORCHESTRATOR_OPERATOR')]` sur `JobsPageController::retry()` et `delete()`.
  2. Validation stricte du jeton CSRF lie a la session (`QueueActionCsrfManager`).

## 2. Deploiement derriere un Reverse Proxy (Nginx / Caddy / IIS)
- L'interface d'orchestration ne doit jamais etre exposee directement sur Internet sans terminaison TLS ni filtrage IP.
- Configurer `TRUSTED_PROXIES` dans `.env.local` (ex. `127.0.0.1,10.0.0.0/8`) et restreindre l'acces reseau au reseau d'administration ou VPN.
- Definissez `ORCHESTRATOR_OPERATOR_PASSWORD_HASH` (genere via `php bin/console security:hash-password`) dans `.env.local`.

## 3. API interne `/api/queue` (token serveur, fail-closed)
- Contrat implemente dans `QueueDispatchController::denyIfUnauthorized()` (apps/ezs_orchestrator/src/Module/Coordination/Controller/QueueDispatchController.php) et verifie au HEAD `36091ae` (v1.7.0.L0a23) :
  1. Secret serveur `EZS_QUEUE_INTERNAL_TOKEN` non configure ou vide : toute requete est refusee en **503** (`queue_auth_not_configured`) — jamais de passage en clair (fail-closed).
  2. En-tete `X-EZS-Queue-Token` absent ou different du secret : rejet **401** (`unauthorized`), comparaison en temps constant (`hash_equals`).
- Definir `EZS_QUEUE_INTERNAL_TOKEN` dans `.env.local` (valeur forte, jamais dans Git) et la partager uniquement avec les appelants internes (LAB, Assistant).
- Couverture de test : `tests/Controller/QueueDispatchControllerTest.php` (rejet non autorise) ; verifier a chaque evolution que le cas "secret non configure" reste refuse.
