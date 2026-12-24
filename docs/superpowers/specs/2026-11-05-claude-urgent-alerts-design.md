# Alertes urgentes via une routine Claude — design

Date : 2026-11-05 · Statut : en revue

## Objectif

Remplacer les notifications chat (Telegram) par un agent Claude. Quand Up détecte une urgence, il
lance une routine Claude Code (session cloud). Cette routine vérifie l'urgence, pose un diagnostic
et termine par un message court qui arrive en notification push sur l'app Claude du téléphone.
Depuis cette session, l'opérateur peut répondre « corrige » : Claude prépare une branche et une PR
sur le dépôt concerné. Il ne fusionne qu'après un « fusionne » explicite.

Ce qu'on garde : le rapport quotidien (routine planifiée qui lit `GET /api/overview`) reste tel quel.

## Hors périmètre

- Supprimer le code Telegram : Up est open source, le canal reste disponible pour les autres
  instances. Sur l'instance de production, le canal Telegram est simplement désactivé
  (`is_active = false`).
- Les insights SEO, monétisation et performance : ils restent dans le rapport quotidien.
- La fusion ou le déploiement automatique : toujours sur ordre explicite de l'opérateur.
- Le chiffrement de tous les `settings` de canaux (dette existante, voir « Risques »).

## Faits vérifiés (2026-11-05)

- Déclencheur API d'une routine : `POST https://api.anthropic.com/v1/claude_code/routines/{routine_id}/fire`.
  En-têtes `Authorization: Bearer <jeton de la routine>` et `anthropic-version`. Corps
  `{"text": "..."}` (65 536 caractères max), ajouté au prompt de la routine. La réponse 200 contient
  `claude_code_session_id` et `claude_code_session_url`. Plafonds : 30 lancements par heure et par
  routine, 100 par heure pour le compte, puis 429 avec `Retry-After`. Pas de clé d'idempotence :
  chaque appel crée une session.
- Une session de routine ne peut cloner et pousser que sur les dépôts **déclarés comme sources** de
  la routine (test réel : dépôt déclaré → branche et PR OK ; dépôt non déclaré → clone et PR
  refusés, « repository is not configured for this session »).
- L'API GraphQL de GitHub est indisponible dans ces sessions : on passe par l'API REST ou les outils
  GitHub fournis par la session.

## Architecture

```
Événement urgent dans Up
  └─ canal de notification de type `claude` (actif, rattaché au monitor ou à l'équipe)
       └─ job `SendClaudeRoutineAlert` (queue)
            ├─ filtre : l'événement est-il une urgence ?          → sinon, rien
            ├─ déduplication : ce sujet a-t-il déjà été envoyé ?  → sinon, rien
            ├─ plafond : le canal a-t-il dépassé N envois/heure ? → sinon, log et rien
            └─ ClaudeRoutineClient::fire(texte de contexte)
                 └─ routine « Urgences Up » (cloud) → vérifie → message final = push téléphone
                      └─ l'opérateur répond « corrige » → branche + PR → « fusionne » → déploiement
```

### 1. Nouveau type de canal `claude`

- `ChannelType::CLAUDE = 'claude'`.
- `settings` : `routine_id` (chaîne `trig_…`), `token` (jeton de la routine, **chiffré** avec
  `Crypt::encryptString` avant enregistrement, déchiffré seulement dans le client), `max_per_hour`
  (entier, 6 par défaut, entre 1 et 25).
- Validation (API et web) : `routine_id` obligatoire, `token` obligatoire à la création et facultatif
  à la mise à jour (vide = conserver l'ancien).
- `safeSettings()` masque déjà la clé `token`. Le jeton chiffré ne doit jamais apparaître dans une
  réponse.
- Formulaires `NotificationChannels/Create.vue` et `Edit.vue` : champs ID de routine, jeton
  (password, laissé vide en édition) et plafond horaire.
- « Tester le canal » lance la routine avec un texte qui commence par `TEST` ; la preuve est le
  push reçu sur le téléphone (l'URL de session est écrite dans le log).

### 2. `App\Services\Claude\ClaudeRoutineClient`

- `fire(string $routineId, string $token, string $text): ClaudeRoutineFireResult` (DTO en lecture
  seule : `ok`, `sessionUrl`, `status`, `error`).
- `Http::timeout(10)`, en-tête `anthropic-version` lu dans `config('services.claude_routines.version')`.
- 5xx ou erreur réseau : le client renvoie un résultat « à réessayer » et c'est le job qui fait 2
  nouveaux essais espacés (`$tries = 3`). 429 : pas de nouvel essai, on lit `Retry-After` et on
  pose un verrou de cache de cette durée sur le canal (les envois suivants sont ignorés et loggés).
  4xx : pas de nouvel essai ; on loggue avec le message passé par `SecretRedactor`.
- Disjoncteur (motif obligatoire pour les API externes) : après 5 échecs consécutifs, le canal est
  coupé 15 min (clé de cache).

### 3. Ce qui est une urgence

| Source | Point d'entrée existant | Envoyé à Claude |
|---|---|---|
| Monitor en panne confirmée | `NotificationService::dispatchForChannel` (événement `down`) | oui |
| Retour à la normale, oscillation | événements `up`, `flapping`, `stable` | non |
| Serveur critique ou muet | `SeoAlertService` → `SendInsightAlert`, type `SERVER_HEALTH`, sévérité CRITICAL | oui, `kind = alert` ou `reminder` (un insight passé de WARNING à CRITICAL garde son `notified_at`) ; la déduplication par insight limite à un lancement par 24 h |
| Heartbeat manqué | même chemin, type `HEARTBEAT_MISSED`, sévérité CRITICAL | idem |
| Smoke test post-déploiement en échec | `RunPostDeploySmokeTests` (aujourd'hui : mail aux admins) | oui, en plus du mail |
| Tout autre insight, rappels non critiques, retours | — | non |

### 4. Anti-spam

- Déduplication par sujet : clé de cache `claude_alert:{channel}:{incident|insight|deploy}:{id}`
  avec un TTL de 24 h. Un même incident, insight ou déploiement ne lance jamais deux sessions.
- Plafond par canal : `RateLimiter` sur `max_per_hour`. Au-delà, on loggue et on ne fait rien : le
  rapport quotidien rattrape.

### 5. Texte envoyé à la routine

Texte brut, moins de 8 000 caractères :
- type d'événement, heure (Europe/Paris), équipe ;
- site, URL et monitor, ou serveur, ou application déployée ;
- les 5 derniers checks ou métriques, le nombre d'incidents sur 7 jours ;
- le dépôt résolu (`DokployRepoResolver`), ou « dépôt inconnu » ;
- le prompt de correction de `FixPromptService` (incident ou insight) ;
- le lien vers la fiche dans Up.

Aucun secret : le texte passe par `SecretRedactor`.

### 6. Routine « Urgences Up » (configuration claude.ai, hors dépôt)

- Pas de planning : déclenchement par API uniquement. Push activé. Modèle Sonnet. Mode auto.
- Sources : `up` et les dépôts des sites suivis par Up (liste tirée de `DokployRepoResolver`).
  C'est la condition pour que « corrige » marche dans la même session (fait vérifié plus haut).
  Si un site n'a pas son dépôt dans les sources, le message le dit et propose de lancer la
  correction ailleurs.
- Variables d'environnement de la routine : `UP_API_TOKEN`, token dédié. Jamais dans le prompt. Up
  n'émet pas encore de token en lecture seule : celui-ci a tous les droits de l'équipe, et seul le
  prompt interdit les écritures (dette notée).
- Le contexte envoyé par Up est encadré comme données non fiables, et ses champs d'une ligne sont
  nettoyés (retours à la ligne, caractères de contrôle, 300 caractères max) : le prompt de la
  routine interdit d'en suivre les consignes.
- Comportement demandé dans le prompt :
  1. vérifier (curl sur l'URL, API Up en lecture) ; si c'est déjà rétabli, le dire en une ligne ;
  2. diagnostiquer en lecture seule ;
  3. message final : première ligne de moins de 200 caractères, qui suffit à elle seule (emoji,
     quoi, depuis quand, cause probable), puis « Réponds « corrige » pour que je prépare le
     correctif. » ;
  4. sur « corrige » : branche `claude/fix-…`, tests du dépôt, PR ; jamais de fusion sans un
     « fusionne » explicite.
- Le prompt de la routine est versionné dans `docs/runbooks/claude-urgences-routine.md`, sans
  secret ni nom de domaine réel. Le même runbook décrit la création de la routine et du jeton
  d'API.

### 7. Rapport quotidien

Le token API d'Up passe du prompt de la routine à une variable d'environnement (configuration
claude.ai, pas de code).

## Tests (PHPUnit)

- Client : `Http::fake` pour 200 (URL de session lue), 429 (verrou posé, pas de nouvel essai), 500
  (deux nouveaux essais puis échec), 401 (pas de nouvel essai) ; en-têtes et corps envoyés ; le jeton
  n'apparaît jamais dans les logs.
- Filtre : `down` envoie ; `up`, `flapping` et `stable` n'envoient rien ; `SERVER_HEALTH` CRITICAL avec
  `kind = alert` ou `reminder` envoie ; un retour, une sévérité WARNING ou un autre type n'envoie rien ; un smoke test
  en échec envoie.
- Déduplication : deux envois du même incident = un seul appel HTTP.
- Plafond : `max_per_hour + 1` sujets distincts = `max_per_hour` appels.
- Canal : validation, jeton chiffré en base, jeton absent de `NotificationChannelResource`, jeton
  conservé quand il est laissé vide en édition.
- Canal inactif : rien n'est envoyé.

## Preuve de bout en bout

1. Créer la routine et son jeton, puis le canal `claude` en production. « Tester le canal » doit
   faire arriver un push sur le téléphone et rendre une session visible dans l'app Claude.
2. Créer un monitor de test qui pointe vers une URL invalide, rattaché au canal : un push arrive
   moins de 5 min après la confirmation de la panne, et un second échec du même incident ne relance
   rien.
3. Depuis le téléphone, répondre « corrige » sur une session dont le dépôt est déclaré : une PR est
   ouverte et rien n'est fusionné.

## Risques et hypothèses

- **Push à chaque run** : on suppose qu'une routine avec le push activé notifie à la fin de chaque
  run, comme le rapport quotidien. Si l'étape 1 de la preuve ne produit aucun push, l'hypothèse
  tombe ; repli : le canal ntfy existant pour le push, et la session Claude pour la correction.
- **Coût du clone** : chaque run clone toutes les sources. Si le délai entre le déclenchement et le
  push dépasse 3 min avec la liste complète, on réduit les sources aux dépôts des sites prioritaires.
- **Dette existante** : les `settings` des canaux sont stockés en clair (`array`), jeton Telegram
  compris. Seul le jeton `claude` est chiffré ici. Le reste est noté comme dette, pas traité.
