# Acquittement des alertes /monitor dans Up — design

Date : 2026-11-17. Statut : à valider par Billy.

## But

Les alertes du rapport /monitor (`hsts_missing`, `gsc_key_page_not_indexed`, `gsc_clicks_drop`…) doivent pouvoir être
acquittées ou mises en sourdine **dans Up**, avec trois garanties :

1. une alerte acquittée ou en sourdine sort de « À traiter » et du verdict du rapport ;
2. une alerte qui disparaît d'un run puis revient **réapparaît**, même si sa sourdine courait encore ;
3. une alerte acquittée ou en sourdine dont la gravité **monte** réapparaît.

Une sourdine expirée fait réapparaître l'alerte (comportement déjà assuré par `Insight::scopeNotSnoozed`).

## Décisions prises (17/11/2026)

- Acquittement dans Up, pas dans le rapport ni dans le chat.
- Synchronisation complète à chaque run (approche A) : Up est la seule source de vérité de l'état d'une alerte.
- Aucune notification pour ces alertes : le rapport /monitor est leur canal.
- Une alerte n'est résolue que si son site fait partie du run : `/monitor examplestore` ne touche pas aux autres sites.

## Ce qui existe

- `insights` porte déjà `acknowledged_at`, `snoozed_until`, `source`, `payload` ; `Insight::acknowledge()`,
  `Insight::snooze()`, les routes web `insights.acknowledge` / `insights.snooze` et leurs boutons (triage, boîte de
  réception) fonctionnent pour tout type.
- Résolution dans Up : un détecteur **supprime** l'insight quand le problème disparaît. Un retour crée un insight neuf,
  non acquitté. On garde cette règle.
- `POST /api/insights` (`InsightIngestionController`) crée sans dédoublonner : inadapté, laissé tel quel.
- Côté /monitor, chaque finding porte une clé stable par site : `code` ou `code:cible` (`collect.rb`, `findings_for`).
- `SeoAlertService::dispatchForTeam` notifie tout insight `warning`/`critical` dont `notified_at` est nul.

## Up

### Données

Migration (changement de schéma, validé avec cette spec) : colonne `insights.fingerprint` (string 191, nullable) et
index unique `(team_id, source, fingerprint)`. Les insights existants gardent `fingerprint` nul : l'index ne les
contraint pas (PostgreSQL ignore les NULL dans l'unicité).

Empreinte d'une alerte /monitor : `<alias du site>|<clé du finding>`, par exemple `adequanto|hsts_missing` ou
`examplestore|gsc_key_page_not_indexed:https://fr.examplestore.com/top`.

Nouveau cas `InsightType::MONITOR_FINDING = 'monitor_finding'` : `label()` « Monitor finding » (les libellés de
l'enum sont en anglais), `domain()` `InsightDomain::SEO_BUSINESS` (l'essentiel des codes /monitor est SEO),
`businessWeight()` 3, en dessous de `SSL_EXPIRY` (6).

`payload` : `{ code, key, site_alias, monitor_severity, message, target, run_id }`.

Correspondance de gravité : `CRIT` et `HIGH` → `critical`, `WARN` → `warning`, `INFO` → `info`. La gravité fine
(`monitor_severity`) reste dans `payload` : c'est elle qui sert à détecter une aggravation (ordre `INFO` < `WARN` <
`HIGH` < `CRIT`).

### Route

`POST /api/monitor-findings/sync`, groupe Sanctum existant, même garde que `POST /api/insights`, limite de débit
`throttle:10,1`. Contrôleur mince, Form Request `SyncMonitorFindingsRequest` :

```json
{
  "run_id": "2026-11-17T06:40Z",
  "sites": [{ "alias": "adequanto", "domain": "adequanto.com" }],
  "findings": [
    { "site_alias": "adequanto", "key": "hsts_missing", "code": "hsts_missing",
      "severity": "HIGH", "message": "HSTS absent", "target": null }
  ]
}
```

Validation : `sites` 1–200, `findings` 0–2000, `severity` dans `INFO|WARN|HIGH|CRIT`, chaque `site_alias` de
`findings` présent dans `sites`, chaînes bornées. `site_id` résolu par domaine **dans l'équipe du jeton** ; absent →
`site_id` nul, `site` = domaine.

Réponse 200 :

```json
{ "data": { "created": 3, "updated": 18, "resolved": 1, "reopened": 0,
  "states": { "adequanto|hsts_missing": { "state": "snoozed", "until": "2026-12-01T00:00:00Z", "insight_id": 912 } } } }
```

`state` vaut `open`, `acknowledged` ou `snoozed` (sourdine en cours). Une sourdine expirée renvoie `open`.

### Service `MonitorFindingSyncService::sync(int $teamId, array $payload): array`

Une transaction. Pour l'équipe, `source = monitor`, `type = monitor_finding` :

1. Charger en une requête les insights existants dont l'empreinte appartient aux sites du run.
2. Pour chaque finding :
   - **absent** → créer, avec `notified_at = now()` (aucune notification), `detected_at = now()` ;
   - **présent, gravité égale ou en baisse** → mettre à jour titre, gravité, payload ; garder `acknowledged_at` et
     `snoozed_until` ;
   - **présent, gravité en hausse** → mettre à jour et remettre `acknowledged_at` et `snoozed_until` à nul ; compté
     dans `reopened`. `notified_at` reste posé.
3. Supprimer les insights des sites du run dont l'empreinte n'est pas dans `findings` (compté dans `resolved`).
   Les sites hors du run ne sont jamais touchés.
4. Renvoyer l'état de chaque empreinte reçue.

Les événements de cycle de vie existants (`InsightChanged`, diffusion du compteur de l'équipe) doivent partir sur
création, mise à jour d'acquittement et suppression, comme pour les autres détecteurs.

### Interface

Rien de neuf : les alertes `monitor_finding` apparaissent dans le triage et la boîte de réception avec les boutons
existants « Acquitter » et « Mettre en sourdine ». Vérifier seulement qu'aucun filtre de type ne les exclut et que le
libellé s'affiche.

## /monitor (dépôt Claude, `skills/monitor/`)

- `collect.rb` : après `apply_known_baselines!` et le calcul des statuts, un appel `POST /api/monitor-findings/sync`
  par organisation Up (client `UpClient` existant, même jeton). Les findings `KNOWN` ne partent pas. Chaque finding
  reçoit `ack = { state, until, insight_id }` depuis `states`.
- `report.rb` : un finding `acknowledged` ou `snoozed` sort de « À traiter », du compte d'alertes et du verdict du site
  et du run ; il va dans une section repliée « Acquittées (N) » par site et en annexe, avec la date de fin de sourdine
  et un lien vers l'insight dans Up.
- Up injoignable ou erreur de synchronisation : le rapport se construit comme aujourd'hui (rien n'est masqué) et
  affiche « acquittements Up non lus » dans le périmètre.
- `--dry-run` de la synchronisation, comme `push_report.rb`.

## Hors périmètre

- Acquitter depuis le rapport HTML ou le chat.
- Migrer `known_baselines` vers Up.
- Toute notification pour ces alertes.
- Les insights produits par les détecteurs d'Up (inchangés).

## Tests

Up (PHPUnit, `tests/Feature/Services/MonitorFindingSyncServiceTest.php`, `tests/Feature/Http/Api/MonitorFindingSyncTest.php`) :

- création, puis second run identique : aucun doublon, `updated` ;
- acquitté puis même gravité : reste acquitté ; gravité en hausse : réouvert ;
- en sourdine puis absent du run : supprimé ; présent au run suivant : nouvel insight `open` ;
- sourdine expirée : `open` ;
- site hors du run : ses insights ne bougent pas ;
- `notified_at` posé à la création, et `SeoAlertService::dispatchForTeam` ne notifie pas ces insights ;
- isolation d'équipe : un jeton ne lit ni ne supprime les insights d'une autre équipe ; `site_id` d'une autre équipe
  jamais rattaché ;
- validation : gravité inconnue, `site_alias` absent de `sites` → 422.

/monitor (`tests/run.rb`) : rendu d'un rapport avec un finding `snoozed` (absent d'« À traiter », présent dans
« Acquittées », verdict recalculé) ; Up injoignable (rapport inchangé + mention).

## Preuve de bout en bout

Après déploiement : un run /monitor crée les alertes dans Up ; acquitter `adequanto|hsts_missing` dans Up ; le run
suivant ne la montre plus dans « À traiter » mais dans « Acquittées » ; une alerte mise en sourdine puis corrigée
(absente d'un run) réapparaît `open` si elle revient.

## Découpage d'implémentation (pour le plan)

1. Up : migration `fingerprint` (commit seul).
2. Up : type, service, route, Form Request, tests (un commit).
3. /monitor : synchronisation dans `collect.rb` + tests.
4. /monitor : section « Acquittées » et verdict dans `report.rb` + tests.
