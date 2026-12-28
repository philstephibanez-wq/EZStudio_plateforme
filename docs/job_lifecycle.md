# Cycle de vie des jobs (job_lifecycle)

Diagramme officiel généré par php bin/console workflow:dump job_lifecycle --dump-format=mermaid.

```mermaid
graph LR
place0(["waiting"])
place1(("progressing"))
place2(("cancelling"))
place3(("cancelled"))
place4(("ended"))
place0-->|"start"|place1
place1-->|"request_cancel"|place2
place0-->|"cancel"|place3
place2-->|"confirm_cancel"|place3
place1-->|"complete"|place4
place2-->|"complete"|place4
place1-->|"fail"|place4
```

## Audit v5.0a14 — la FIFO comme batch + verrou + IPC unique

Rôle réel de la FIFO (`job_queue`, orchestrator) :

1. **Batch** : mémorise les jobs à effectuer, ordonnés (`created_at ASC, id ASC`), avec dédoublonnage par identité (source + type + song_id [+ run_id/revision]).
2. **Verrou** : un seul job `progressing` à la fois (claim transactionnel dans `QueueManager::claimNextWaiting()`).
3. **IPC orchestrator ↔ lab** : l'orchestrateur dépile et dispatche (sous-processus lab, payload avec identité), le lab exécute et rend compte via REST interne (`/api/queue/*`, token). Le lab ne séquence jamais.
4. **État unique** : `waiting` / `progressing` / `ended` (OK via `has_error=0`, KO via `has_error=1`) / `cancelled`. Un KO envoie un mail (`KoMailNotifier`) et **la file continue** (plus de barrière `pause_on_ko` depuis v5.0a14).

### Affichage unique (charte graphique)

`App\Queue\JobStateBadge` (`src/Queue/JobStateBadge.php`) est le **seul** mapping état → badge :

| état | libellé | classe CSS |
|---|---|---|
| `waiting` | En attente | `ezs-badge--state-queued` |
| `progressing` | En cours | `ezs-badge--state-running` (pulsing) |
| `ended` OK | Terminé (fait) | `ezs-badge--state-ok` |
| `ended` KO | Terminé (KO) | `ezs-badge--state-ko` |
| `cancelled` | Annulé | `ezs-badge--state-cancelled` |

- Endpoint unique : `GET /api/v2/queue/snapshot` (orchestrator, loopback) → tous les jobs mappés.
- Le catalogue lab (`/home`) lit ce snapshot via `OrchestratorQueueClient::snapshot()` et affiche les badges par phase (PROFILE/STEMS/CHORDS/LYRICS) ; l'état **« fait » est persistant** (job `ended` OK) et bloque les étapes suivantes.
- Fonction Twig partagée : `job_state_badge(status, has_error)` (`App\Twig\JobStateBadgeExtension`).

### Transportabilité

Aucun chemin d'installation ni serveur figé dans le code : domaine public (`EZS_PUBLIC_DOMAIN`), cookie (`EZS_SESSION_COOKIE_DOMAIN`), URLs de base, binaires (python/php), racines et ports de sonde sont en env. Le routage Host → noyau (`public/index.php`) dérive `lab.<EZS_PUBLIC_DOMAIN>` du domaine courant.

### Issues ouvertes

- #73 Runner lyrics dédié (API lyrics.ovh, contrat `lyrics.v1.json`) — en attendant, les jobs `lyrics` sont KO volontaire (`lyrics_engine_runner_pending`) + mail.
- #74 Porter le Cloudflare Turnstile du legacy (contact/login).
