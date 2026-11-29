# Rapport de session SRE

**Dossier :** `web1-failure-20261129T073023Z`


## Résultats par run

| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |
|---|---:|---:|---:|---:|
| web1-failure-run1 | 1135 | 24 | ❌ 97.89% | 2264 |
| web1-failure-run2 | 975 | 31 | ❌ 96.82% | 2779 |
| web1-failure-run3 | 948 | 23 | ❌ 97.57% | 3092 |

## Graphiques générés

| Fichier | Description |
|---|---|
| `graphs/availability-comparison.svg` | Disponibilité agrégée par scénario |
| `graphs/latency-comparison.svg` | p95 latence agrégée |
| `graphs/throughput-comparison.svg` | Débit par scénario |
| `graphs/availability.svg` | Disponibilité de chaque run |
| `graphs/p95-latency.svg` | p95 de chaque run |
| `graphs/failed-requests.svg` | Échecs de chaque run |
| `graphs/availability-over-time.svg` | Dispo par tranche de 5 s |

> SLO cible : **99.9 %**