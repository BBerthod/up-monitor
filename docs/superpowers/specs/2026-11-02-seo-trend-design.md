# Séparer la santé du site et la tendance SEO

Date : 2026-11-02. Statut : à valider par Billy.

## Problème

La note A à F mélange deux questions : « le site fonctionne-t-il ? » et « est-il bien
positionné ? ». La dimension SEO vaut `max(0, 100 - (position - 1) * 4)`, donc 0 dès la
position 26. Trois conséquences :

- Les sites au-delà de la position 26 sont pénalisés en permanence : l'un d'eux est à
  environ 55 (F) alors qu'il répond bien et que sa visibilité progresse.
- La tendance existante réutilise cette formule : 0 contre 0 donne `flat`, donc elle est
  aveugle sur ces sites.
- La position moyenne seule trompe. `KpiRegressionDetector` documente déjà ce cas : quand
  Google montre un site sur de nouvelles requêtes lointaines, la position moyenne se
  dégrade alors que le site gagne en visibilité (« position dilution »).

## Décision

Option 1, retenue par Billy le 02/11 :

- A à F ne décrit plus que la santé : disponibilité, performance, temps de réponse,
  monétisation.
- Le SEO sort de ce score et reçoit un indicateur séparé à cinq niveaux, sans lettre.

## Hors périmètre

- Nouvelle alerte de baisse SEO : `KpiRegressionDetector` et les insights `traffic_change`,
  `position_change` et `ctr_change` couvrent déjà ce besoin.
- Prise en compte de Bing ou de GA4 dans la tendance.
- Révision des poids des autres dimensions (les poids restent ceux de la config et sont
  renormalisés comme aujourd'hui).
- Modification des seuils de lettres (A ≥ 90, B ≥ 80, C ≥ 70, D ≥ 60).
- Nouvelle table : tout se calcule depuis `kpi_snapshots`.

## Indicateur SEO

Nouveau service `App\Services\SeoTrendService`, méthode
`forSite(string $site): array`, sans dépendance à `auth()`.

### Métrique

Lecture de `clicks_28d` et `impressions_28d` (source GSC). Ces valeurs sont déjà des
cumuls sur 28 jours, donc comparer deux instantanés espacés de 28 jours compare deux
périodes sans recouvrement.

Choix de la métrique, sur `max(actuel, précédent)` :

1. clics ≥ 30 : les clics ;
2. sinon impressions ≥ 100 : les impressions ;
3. sinon : `insufficient_data`.

Seuils dans `config('monitoring.seo_trend')`, surchargeables par env. Répartition observée
le 02/11 sur 21 sites : 6 sur les clics, 3 sur les impressions, 12 en données insuffisantes.

### Comparaison

- `current` : instantané le plus récent.
- `previous` : instantané le plus proche de J-28, à ±3 jours.
- `movement = (current / previous - 1) * 100`. Si `previous` vaut 0 : niveau calculé comme
  une forte hausse dès que `current` dépasse le seuil de la métrique, sinon
  `insufficient_data`.
- Pas de `previous` : `insufficient_data`.

### Saisonnalité

Si les instantanés de J-364 et J-392 existent (±3 jours), que la métrique dépasse son seuil
il y a un an et que J-392 n'est pas nul, on calcule le mouvement de l'an dernier sur la même
période et :

`adjusted = (1 + movement/100) / (1 + movement_an_dernier/100) - 1`, en pourcentage.

Sinon `adjusted = movement` et `seasonally_adjusted = false`. Exemple : un site saisonnier qui
perd 20 % en novembre, comme l'an dernier, ressort stable.

La rétention de `kpi_snapshots` est de 400 jours : J-392 ±3 tient dedans. L'ancienneté réelle
de l'historique par site reste à mesurer ; tant qu'il manque, la comparaison reste
séquentielle et le dit.

### Niveaux

Alignés sur les seuils déjà employés par `kpi_regression_*` (10 % et 25 %) :

| `adjusted` | Niveau | Libellé |
|---|---|---|
| ≥ +25 | `strong_up` | Forte hausse |
| +10 à +25 | `up` | Hausse |
| -10 à +10 | `stable` | Stable |
| -25 à -10 | `down` | Baisse |
| ≤ -25 | `strong_down` | Forte baisse |
| — | `insufficient_data` | Données insuffisantes |

### Résultat

```php
[
    'level' => 'up',
    'metric' => 'impressions',   // clicks | impressions | null
    'current' => 15367.0,
    'previous' => 12000.0,
    'change_pct' => 28.1,        // movement brut
    'adjusted_pct' => 28.1,
    'seasonally_adjusted' => false,
    'position' => 63.3,          // information seule
]
```

## Changements dans `HealthScoreService`

- Retirer `seo` de `$core`, du calcul du score et de `coverage`. Supprimer le poids
  `monitoring.health_score.weights.seo` : uptime 0,40, perf 0,20 et ttfb 0,10 se
  renormalisent seuls, ce qui donne 57 %, 29 % et 14 % avant monétisation.
- `breakdown.seo` disparaît. Une nouvelle clé `seo_trend`, de même niveau que `trend`, porte
  le résultat de `SeoTrendService`.
- `trend` ne porte plus que sur la disponibilité (`computeUptimeScore` contre
  `previousUptimeScore`), avec la même zone morte de 3 points. `computeSeoScore` est
  supprimé.
- Le calcul de `position_28d` dans `KpiCollector` et `health_score.seo` ne changent pas.

## Rupture d'historique

Le changement de formule décale tous les scores le jour du déploiement, parfois à la
baisse : un site très bien positionné perd l'appui de sa dimension SEO. Sans précaution,
`HealthDropDetector` lèverait de fausses alertes, critiques si la note passe à F.

- `DispatchKpiCollection` écrit `meta.formula = 2` sur les instantanés `health_score`.
- `HealthDropDetector` n'émet rien si les deux instantanés comparés n'ont pas la même
  `formula`, l'absence valant 1.
- Les anciens instantanés restent intacts. Aucune réécriture rétroactive.
- Les courbes de score dans le temps montreront une marche à la date du déploiement.
  Accepté : elle reste exacte, et une annotation n'est pas justifiée pour ce volume.

## Consommateurs à adapter

| Fichier | Changement |
|---|---|
| `resources/js/Components/HealthScorePortfolio.vue` | Retirer `seo` de `DIMENSIONS`, type `breakdown` et affichage ; ajouter la pastille de tendance SEO |
| `resources/js/Pages/KpiTrends.vue` | Pastille de tendance SEO près du score |
| `resources/js/Pages/Digest.vue` | Afficher `seo_trend` à côté de la flèche `trend` |
| `app/Http/Controllers/KpiTrendsController.php` | Exposer `seo_trend` |
| `app/Services/DigestService.php` | Exposer `seo_trend` dans `health_scores` |
| `app/Http/Controllers/DashboardController.php` | `seoBusinessHealth` : `health_avg` et `worst_site` restent, mais ne décrivent plus le SEO. Garder les clés pour ne pas casser le front, renommer leur libellé affiché en « Santé », ajouter `seo_trend_counts` (nombre de sites par niveau) |
| `app/Services/SiteReportService.php` | La jauge `health` reste. Ajouter le libellé de tendance SEO si le rapport a une section SEO. Vérifier `ReportBenchmarks::classify('health', …)` |
| Docblocks de `HealthScoreService`, `config/monitoring.php`, `docs/api.md` | Mettre à jour la description du score |
| Fichiers de traduction `reports.*` | Libellés français des six niveaux |

`app/Services/DashboardOverviewService.php`, `WhatChangedService.php`, `InsightReportText.php`
et `SiteController.php` lisent le score ou `trend` : à contrôler, a priori sans changement.

Les rapports `report_frequency` envoyés à des destinataires verront leur score changer sans
explication : à garder en tête avant le premier envoi suivant le déploiement.

## Tests

- `tests/Unit/Services/SeoTrendServiceTest.php` (nouveau) : choix de la métrique, chaque
  niveau et ses bornes exactes (10, 25, -10, -25), `previous` nul, `previous` absent, tolérance
  de ±3 jours, ajustement saisonnier présent et absent.
- `HealthScoreServiceTest` et `MonetizationHealthDimensionTest` : le score ignore la
  position, les poids se renormalisent, `seo_trend` est présent, `trend` ne suit que la
  disponibilité.
- `HealthDropDetectorTest` : pas d'alerte entre `formula` différentes, alerte normale entre
  deux instantanés `formula = 2`.
- Test Dashboard, Digest et `DispatchKpiCollection` : forme des réponses et `meta.formula`.

Les tests Up se lancent dans Docker (Postgres en tmpfs, image `up-review:php84`), comparés à
`origin/main` via junit à cause d'échecs préexistants.

## Critères de réussite

1. En production, le score d'un site mal positionné mais disponible ne dépend plus de sa
   position : deux positions différentes donnent le même score, à données égales.
2. Un site dont les impressions progressent de plus de 25 % sur 28 jours affiche
   `strong_up`, même au-delà de la position 26.
3. Le jour du déploiement, aucun `HEALTH_DROP` n'est créé par le seul changement de formule.
4. Un site sans volume affiche « Données insuffisantes », jamais une tendance.
5. Captures light et dark du portefeuille et du digest avant commit.

## Hypothèses à vérifier

- **L'historique remonte assez loin.** Invalidée si aucun site n'a d'instantané à J-392 :
  l'ajustement saisonnier reste alors inactif jusqu'à ce que l'historique existe, sans
  changer le reste du design.
- **`clicks_28d` est collecté chaque jour.** Invalidée si des trous dépassent ±3 jours :
  il faudra élargir la tolérance, faute de quoi trop de sites tomberaient en
  `insufficient_data`.
