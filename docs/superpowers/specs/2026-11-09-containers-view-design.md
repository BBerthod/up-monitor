# Vue Containers — design

Date : 2026-11-09 · Statut : visuel validé par le propriétaire le 09/11, spec à relire.
Maquettes validées : toile Design « Up — Vue Containers » (le quai v2, salle de contrôle v2, mosaïque v2, détail v2, mobile).

## But

Voir dans Up, en direct, l'état de chaque container Docker des serveurs suivis : inventaire, santé, mémoire et CPU par service avec historique, et des alertes qui distinguent un crash d'un déploiement. La vue se met à jour seule (relevé toutes les 60 s, diffusion Reverb).

Critères de succès :

1. Après installation de l'agent sur un serveur, `/containers` affiche ses services en moins de 2 minutes, avec mémoire, CPU, état, santé et réplicas.
2. Un container tué par la mémoire (OOM) produit un événement `oom` et un insight `CONTAINER_HEALTH` notifié par les canaux de l'équipe ; un redéploiement Swarm ne produit jamais d'alerte.
3. Aucune variable d'environnement, commande, montage ni label hors liste blanche n'est envoyé par l'agent ni stocké.
4. Les quatre écrans des maquettes existent, fonctionnent à 412 et 1440 px, en clair et en sombre.

## Hors périmètre

- Actions sur les containers (redémarrer, arrêter, scaler) : Up reste en lecture seule.
- Logs des containers.
- Vraie 3D rotative (three.js) : le quai est en SVG isométrique, sans dépendance.
- Onglet « Historique » du serveur et bouton « Ouvrir dans Dokploy ».
- Collecte en pull via l'API Dokploy.
- Tests unitaires front (pas de Vitest dans le projet ; en ajouter un = dépendance, donc hors périmètre).

## Architecture

```
serveur ── up-containers-agent.sh (timer 60 s, root, docker CLI --format)
   │  POST /api/servers/containers  (Bearer = ingest token du serveur)
   ▼
ContainerSnapshotController ── auth → validation → dédoublonnage 30 s
   ├─ ContainerSnapshotIngestor   normalise, agrège par service, upsert server_containers,
   │                              dérive container_events, échantillonne container_metrics (5 min)
   ├─ ContainerHealthDetector     règles → Insight CONTAINER_HEALTH (création, mise à jour, auto-résolution)
   └─ ContainersSnapshotReceived  broadcast team.{id}, « server.containers.received »
DispatchServerAlerts (5 min)   notifie aussi CONTAINER_HEALTH
PruneContainerData (quotidien) métriques 30 j, événements 90 j, services disparus 7 j
UI : /containers (salle de contrôle) · /servers/{id}/containers (quai | mosaïque) · /servers/{id}/containers/{c} (détail)
```

L'agent est volontairement bête : il envoie des lignes brutes filtrées par liste blanche. Toute la logique (agrégation, détection d'événements, règles) vit en PHP, où elle se teste.

## Unité suivie : le service logique

| Cas | Clé (`key`) | `kind` | `project` | `name` |
|---|---|---|---|---|
| Service Swarm (label `com.docker.swarm.service.name`) | `swarm:<service>` | `swarm` | null | service |
| Compose (labels `com.docker.compose.project` + `.service`) | `compose:<projet>/<service>` | `compose` | projet | service |
| Container isolé | `container:<nom>` | `standalone` | null | nom |

Un service Swarm à plusieurs réplicas agrège ses containers en marche : CPU et mémoire sommés, limite = limite d'un réplica × réplicas désirés. Les containers Swarm arrêtés (historique des tâches) ne sont pas des services : ils servent seulement à dériver les événements.

Groupes d'affichage (zones du quai, groupes de la mosaïque) calculés côté PHP par `ContainerGroup::for(ServerContainer)` :

| Groupe | Règle |
|---|---|
| `dokploy` | nom commençant par `dokploy` |
| `databases` | Swarm dont le nom commence par `mysql`, `mariadb`, `postgres`, `redis`, `mongo` |
| `apps` | autres services Swarm |
| `compose` | `kind = compose` ou `standalone` (rangés par projet ; `standalone` dans un projet « isolé ») |

## Données

Trois tables (changement de schéma : confirmé par le propriétaire avant la fusion).

### `server_containers` — état courant, une ligne par service

| Colonne | Type | Note |
|---|---|---|
| `id` | bigint | |
| `server_id` | FK servers, cascade | |
| `key` | string(255) | unique avec `server_id` |
| `kind` | string(16) | `swarm`, `compose`, `standalone` |
| `project` | string(255) null | |
| `name` | string(255) | |
| `image` | string(255) null | référence sans digest (`@sha256:` retiré) |
| `image_size_mb` | unsignedInteger null | |
| `state` | string(16) | `running`, `exited`, `restarting`, `paused`, `dead`, `created` |
| `health` | string(16) | `healthy`, `unhealthy`, `starting`, `none` |
| `replicas_running`, `replicas_desired` | unsignedSmallInteger null | Swarm seulement |
| `update_state` | string(32) null | `updating`, `paused`, `completed`, `rollback_started`, `rollback_completed`… |
| `service_updated_at` | timestamp null | `UpdatedAt` Swarm |
| `container_id` | string(12) null | container principal (premier réplica en marche) |
| `restart_count` | unsignedInteger default 0 | |
| `exit_code` | smallInteger null | dernier code de sortie connu |
| `started_at` | timestamp null | |
| `cpu_percent` | decimal(7,2) default 0 | 100 = un cœur |
| `mem_used_mb` | unsignedInteger default 0 | |
| `mem_limit_mb` | unsignedInteger null | null = sans limite |
| `unhealthy_streak` | unsignedSmallInteger default 0 | relevés consécutifs unhealthy |
| `down_since`, `partial_since`, `mem_high_since` | timestamp null | début de la condition en cours |
| `last_seen_at` | timestamp | |
| `removed_at` | timestamp null | absent du dernier relevé |
| timestamps | | |

Index : `unique(server_id, key)`, `index(server_id, removed_at)`.

### `container_metrics` — série temporelle (append-only, sans `updated_at`)

`id`, `server_container_id` (FK cascade), `cpu_percent` decimal(7,2), `mem_used_mb` unsignedInteger, `mem_limit_mb` unsignedInteger null, `captured_at` timestamp. Index `(server_container_id, captured_at)`.
Une ligne par service au plus toutes les 5 minutes (environ 33 000 lignes par jour pour 114 services). Rétention `CONTAINER_METRICS_RETENTION_DAYS`, défaut 30.

### `container_events`

`id`, `server_container_id` (FK cascade), `type` string(16) (`oom`, `crash`, `deploy`, `rollback`, `restart`, `unhealthy`, `recovered`), `occurred_at` timestamp, `exit_code` smallInteger null, `message` string(255) null (erreur de tâche Swarm tronquée), `source_ref` string(64) null (id de tâche ou de container, sert au dédoublonnage), `created_at`.
Index unique `(server_container_id, type, source_ref)` quand `source_ref` n'est pas null ; index `(server_container_id, occurred_at)`. Rétention `CONTAINER_EVENTS_RETENTION_DAYS`, défaut 90.

Modèles : `ServerContainer` (scope d'équipe via le serveur : relation `server`, scope `forTeam`), `ContainerMetric` (`$timestamps = false`), `ContainerEvent` (`UPDATED_AT = null`). Relations ajoutées à `Server` : `containers()` HasMany. Factories pour les trois modèles.

## Contrat de l'agent : `POST /api/servers/containers`

Authentification identique à `ServerMetricController` (Bearer haché SHA-256, serveur actif, 401 avant 422). `throttle:6,1`. Corps maximal 2 Mo. Dédoublonnage : un relevé reçu moins de 30 s après le précédent répond 200 `{deduplicated: true}`.

```json
{
  "captured_at": "2026-11-09T16:00:00Z",
  "agent_version": "1",
  "host": { "mem_total_mb": 160820, "nproc": 64 },
  "containers": [
    {
      "id": "3f2a9c1b7d4e", "name": "app-x.1.k2j3", "image": "registry/app-x:latest",
      "state": "running", "health": "healthy", "exit_code": 0, "oom_killed": false,
      "restart_count": 0, "started_at": "2026-11-09T14:00:00Z", "finished_at": null,
      "swarm_service": "app-x", "swarm_task_id": "k2j3...", "compose_project": null, "compose_service": null,
      "cpu_percent": 0.4, "mem_used_mb": 222, "mem_limit_mb": 512, "image_size_mb": 1600
    }
  ],
  "services": [
    { "name": "app-x", "mode": "replicated", "replicas_running": 1, "replicas_desired": 1,
      "update_state": "completed", "updated_at": "2026-11-09T14:00:00Z" }
  ],
  "tasks": [
    { "id": "k2j3...", "service": "app-x", "desired_state": "running", "state": "running", "error": null, "timestamp": "2026-11-09T14:00:00Z" }
  ]
}
```

Validation (`ContainerSnapshotRequest` ou règles inline) : tableaux bornés (`containers` ≤ 1000, `services` ≤ 500, `tasks` ≤ 5000), chaînes ≤ 255, `error` ≤ 255, `state`/`health` dans leurs listes, nombres ≥ 0. `mem_limit_mb` à 0 = sans limite. Seuls les champs validés sont lus (`$request->validated()`) : un champ inconnu est ignoré, jamais stocké.

Réponse 201 `{services: <n>, events: <n>}`.

## Dérivation des événements (ContainerSnapshotIngestor)

| Événement | Source | `source_ref` |
|---|---|---|
| `oom` | container non running avec `oom_killed = true` ; `occurred_at = finished_at` | `<container>:<finished_at>` (un container relancé par sa politique de redémarrage garde son id) |
| `crash` | Swarm : tâche `state = failed` ou `rejected` jointe à son container (`finished_at`) ; Compose/isolé : container `exited` avec code ≠ 0 et ≠ 143 non OOM | id de tâche (Swarm) ou `<container>:<finished_at>` (Compose/isolé) |
| `restart` | Compose/isolé : `restart_count` supérieur au relevé précédent | `restart:<container>:<count>` |
| `deploy` | Swarm : `updated_at` différent du `service_updated_at` stocké ; Compose : `container_id` changé sans crash ni OOM | `deploy:<updated_at>` ou `deploy:<container_id>` |
| `rollback` | Swarm : `update_state` commençant par `rollback` | `rollback:<updated_at>` |
| `unhealthy` / `recovered` | passage de `health` à `unhealthy` / retour à `healthy` | `health:<started_at>:<n>` |

Une tâche Swarm `shutdown` (arrêt voulu) ne produit jamais d'événement. Le code de sortie seul ne décide rien : 137 n'est un OOM que si `oom_killed` est vrai. L'unicité de `source_ref` rend l'ingestion idempotente (même relevé rejoué = zéro nouvel événement).

Services absents du relevé : `removed_at = now()` ; réapparus : `removed_at = null`.

## Règles d'alerte (ContainerHealthDetector)

Nouveau cas `InsightType::CONTAINER_HEALTH` (domaine INFRASTRUCTURE, poids 5, label « Container health »). Un insight ouvert au plus par `(server_id, container_key, rule)`, recherché comme dans `ServerHealthDetector` (`payload->server_id`, `payload->container_key`, `payload->rule`). Payload : `rule, server_id, server_name, container_key, container_name, project, value, threshold`. `site = server_name`, `server_id` renseigné. Auto-résolution comme `ServerHealthDetector::resolveAlerts` (acquittement + `dispatchRecovery` si notifié + oubli du cache de triage).

| Règle (`rule`) | Déclenchement | Sévérité | Résolution |
|---|---|---|---|
| `service_down` | Swarm `replicas_desired > 0` et `replicas_running = 0` depuis ≥ 2 min, hors grâce de déploiement | CRITICAL | réplicas > 0 |
| `replicas_partial` | `0 < running < desired` depuis ≥ 5 min, hors grâce | WARNING | running = desired |
| `crash_loop` | ≥ 3 événements `crash` ou `restart` en 15 min (un container Compose relancé par sa politique de redémarrage est souvent déjà reparti au relevé suivant : sa boucle n'apparaît qu'en `restart`) | CRITICAL | aucun crash ni restart depuis 15 min |
| `oom` | 1 événement `oom` dans les 24 h | WARNING | aucun OOM depuis 24 h |
| `oom_repeated` | ≥ 2 OOM en 1 h ou ≥ 3 OOM en 7 jours | CRITICAL (remplace `oom`, qui est résolu) | sous les deux seuils |
| `unhealthy` | `unhealthy_streak ≥ 2` | WARNING | `health ≠ unhealthy` |
| `memory_high` | `mem_used ≥ 90 %` de la limite depuis ≥ 10 min | WARNING | sous 90 % |
| `rollback` | événement `rollback` | CRITICAL | `update_state = completed` après un nouveau déploiement, ou acquittement manuel |
| `stopped_failed` | Compose : container `exited` avec code ≠ 0 alors qu'un autre service du même projet tourne | WARNING | container running ou disparu |

Grâce de déploiement : `update_state = updating`, ou événement `deploy` il y a moins de 2 min. Seuils dans `config/monitoring.php`, clé `container_health`, chacun surchargeable par variable d'environnement (`CONTAINER_MEMORY_HIGH_PERCENT=90`, etc.).

Affichage seulement, jamais d'insight :
- badge ambre dès 80 % de la limite ;
- « sans limite mémoire » (compteur dans les garde-fous) ;
- relevé de plus de 3 min : services grisés « données périmées » ; le serveur muet reste couvert par `servers:heartbeat-check`.

`DispatchServerAlerts` ajoute `CONTAINER_HEALTH` à sa liste de types. L'ingestion appelle le détecteur dans un `try` séparé, comme `ServerMetricController`.

## Diffusion

`ContainersSnapshotReceived` : `PrivateChannel('team.'.$team_id)`, nom `server.containers.received`, payload `{server: {id, name}, counts: {total, critical, warning}, captured_at}`. `useRealtimeUpdates` gagne une option `onContainersReceived: string[]` (filtrée par `serverId` si fourni) qui recharge les props citées.

## Écrans

Tous les composants utilisent les tokens du design system Radiank (`resources/theme`) : aucune couleur en dur hors tokens. Les maquettes sont la référence visuelle. Mode Operate.

### `/containers` — salle de contrôle (`Containers/Index.vue`)

Sélecteur de serveur (`?server=`, défaut : premier serveur ayant des containers), bouton « Ouvrir le quai 3D ».

1. Bandeau d'état global + quatre jauges (`MetricGauge` existant) : mémoire des containers / RAM hôte, charge / cœurs (dernière `ServerMetric`), disque, healthchecks sains / total.
2. « Où va la mémoire » : treemap (`MemoryTreemap.vue`, algorithme squarify dans `resources/js/lib/treemap.ts`). Les 15 plus gros services en cases propres, le reste regroupé « N autres » par groupe. Contour pointillé = sans limite, ambre ≥ 80 %, rouge = insight critique ouvert.
3. « Fil des événements » : 7 jours, 8 derniers événements, déploiements regroupés par fenêtre de 10 min (« 16 services redéployés »).
4. « Les dernières 24 heures » : frise SVG à deux lignes, déploiements et crashs/OOM.
5. « Garde-fous » : sans limite, sans healthcheck, arrêtés, boucles de redémarrage, anciennes tâches masquées.

### `/servers/{server}/containers` — le quai et la mosaïque (`Servers/Containers.vue`)

Onglets serveur (`ServerTabs.vue`, aussi ajouté en tête de `Servers/Show.vue`) : Vue d'ensemble · Containers · Mosaïque (`?view=mosaic`).

- **Le quai** (`IsoDock.vue`, mise en page dans `resources/js/lib/isoDock.ts`) : SVG isométrique, une boîte par service, hauteur = `min(100, round(6 + 1,25 × √mem_mo))` px, zones au sol par groupe (piles par projet pour Compose), étiquettes sur les critiques, les avertissements, le plus lourd et le dernier déploiement. Couleur selon État (défaut), Mémoire / limite, CPU, Sans limite. Survol : `<title>` + infobulle ; clic : détail. Anneau clignotant sur le critique, coupé par `prefers-reduced-motion`. Au-dessus : vitaux du serveur et barre de poids par zone ; dessous : « À traiter », « Les plus lourds », « Les plus actifs ».
- **La mosaïque** : groupes avec totaux (services, mémoire, CPU, sans limite, pire état), cases avec nom, projet, CPU, mémoire, barre de remplissage par rapport à la limite ; filtres Critique / Attention / Sans limite / Arrêtés ; tri ; recherche ; panneau latéral du service sélectionné.
- **À moins de 768 px** : le quai est remplacé par la liste triée par mémoire de la maquette mobile ; « À traiter » passe en tête.

### `/servers/{server}/containers/{container}` — détail (`Containers/Show.vue`)

Container dessiné à l'échelle de sa limite (`ContainerCage.vue` : cage pointillée = limite, bloc plein = mémoire), badge d'état, phrase d'explication tirée de l'insight ouvert le plus grave, actions de l'insight via `ContextualInsights` (prompt de correction, sourdine). Cinq faits, courbe mémoire face à la limite sur 24 h / 7 j / 30 j (`ContainerMemoryChart.vue`, même agrégation `date_bin` que `ServerController::show`) avec marqueurs OOM et déploiement, chronologie des événements, état de chaque règle, fiche technique et la phrase « Jamais collecté : variables d'environnement, commandes, montages, secrets ».

### Navigation

Entrée « Containers » sous Infrastructure, badge = insights `CONTAINER_HEALTH` ouverts WARNING ou CRITICAL (`TriageService::pageCounts` gagne `containers`), `critique` si un CRITICAL est ouvert.

## L'agent

Fichiers dans `infra/server-agent/` : `up-containers-agent.sh`, `systemd/up-containers-agent.service`, `systemd/up-containers-agent.timer` (`OnBootSec=2min`, `OnUnitActiveSec=60s`, `RandomizedDelaySec=5`), mise à jour de `install.sh` (installe aussi l'agent containers, idempotent) et du README.

- Bash + awk + curl + docker CLI, sans jq, comme `up-server-agent.sh`. Même fichier d'environnement ; `UP_CONTAINERS_URL` optionnelle, sinon dérivée de `UP_METRICS_URL` (`/metrics` → `/containers`). `UP_RESOLVE` respecté. `UP_DOCKER_BIN` (défaut `docker`) pour les tests.
- Collecte, uniquement par `--format` (templates Go) qui nomment chaque champ autorisé :
  - `docker ps -a --format` : id, nom, image, état, labels `com.docker.swarm.service.name`, `com.docker.swarm.task.id`, `com.docker.compose.project`, `com.docker.compose.service` (via `{{.Label "…"}}`, jamais `{{.Labels}}`) ;
  - `docker inspect --format` sur ces containers : `State.Health.Status`, `State.ExitCode`, `State.OOMKilled`, `RestartCount`, `State.StartedAt`, `State.FinishedAt` ;
  - `docker stats --no-stream --format` : CPU % et mémoire utilisée / limite ; une limite ≥ RAM hôte − 64 Mo est envoyée à 0 (sans limite) ;
  - `docker service ls --format` (nom, mode, réplicas) et `docker service inspect --format` (`UpdatedAt`, `UpdateStatus.State`) ;
  - `docker service ps --no-trunc --format` (id, service, état désiré, état courant, erreur tronquée à 255) ;
  - `docker image ls --format` pour la taille des images.
- Jamais lu ni envoyé : `Config.Env`, `Spec…Env`, `Args`, `Cmd`, `Entrypoint`, `Mounts`, `{{.Labels}}`, sortie des healthchecks.
- `--dry-run` affiche le JSON sans l'envoyer. Échappement JSON des chaînes (`\`, `"`, caractères de contrôle) dans une fonction dédiée.
- Unité systemd : `Type=oneshot`, `NoNewPrivileges=yes`, `ProtectSystem=strict`, `ProtectHome=yes`, `PrivateTmp=yes`, `ReadWritePaths=/run/docker.sock`.
- Test : `tests/agent/fake-docker.sh` (renvoie des sorties figées selon les arguments) + `tests/agent/run.sh` qui lance l'agent en `--dry-run` avec `UP_DOCKER_BIN` pointé dessus, vérifie que la sortie est un JSON valide (`python3 -m json.tool`), contient les champs attendus et ne contient aucune valeur sentinelle placée dans les variables d'environnement factices.
- Le payload de `fake-docker.sh` sert aussi de fixture PHP (`tests/Fixtures/containers/snapshot.json`) : les deux côtés du contrat sont testés sur le même fichier.

L'installation sur le serveur de production est une modification d'infrastructure : elle se fait après la fusion, avec l'accord du propriétaire.

## Rétention

`PruneContainerData` (quotidien, `withoutOverlapping`) : métriques plus vieilles que 30 jours, événements plus vieux que 90 jours, services avec `removed_at` de plus de 7 jours (cascade sur leurs métriques et événements).

## Sécurité

- Dépôt public : fixtures et tests avec des noms factices (`app-example`, `example.com`), aucun nom de serveur, de site ni d'IP réels.
- Liste blanche côté agent (formats explicites) et côté serveur (`validated()`).
- Données d'équipe : toute requête web passe par `ServerPolicy` et la relation au serveur ; un container d'une autre équipe répond 404.
- `security-reviewer` sur le contrôleur d'ingestion, l'agent et les contrôleurs web avant la PR.

## Tests et preuve de bout en bout

PHP (PHPUnit, Postgres, `RefreshDatabase`), un fichier par unité :

- ingestion : 401/422/201, dédoublonnage 30 s, agrégation Swarm multi-réplicas, clés Compose et isolées, `removed_at`, échantillonnage 5 min, champ inconnu non stocké ;
- événements : OOM, crash Swarm (`failed`) contre arrêt voulu (`shutdown`) sans événement, restart Compose, deploy Swarm et Compose, rollback, idempotence d'un relevé rejoué ;
- détecteur : chaque règle déclenche, ne déclenche pas sous le seuil, respecte la grâce de déploiement, se résout ; `oom_repeated` résout `oom` ;
- `DispatchServerAlerts` notifie `CONTAINER_HEALTH` ;
- contrôleurs web : props Inertia de chaque page, isolement d'équipe (404), badge de navigation ;
- prune ;
- broadcast (`Event::fake`).

Agent : `tests/agent/run.sh`.

Front : `npm run build` (vue-tsc), puis vérification visuelle des trois pages en clair et en sombre à 412 et 1440 px avec des données de seed (`ContainerDemoSeeder`, noms factices).

Preuve de bout en bout : la fixture `snapshot.json` postée sur l'endpoint dans un test Feature crée les services, un événement `oom`, un insight `CONTAINER_HEALTH`, et la page `/servers/{id}/containers` renvoie ces services dans ses props.
