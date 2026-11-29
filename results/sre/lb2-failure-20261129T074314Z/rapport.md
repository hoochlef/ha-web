# Rapport de session SRE

**Dossier :** `lb2-failure-20261129T074314Z`


## Résultats par run

| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |
|---|---:|---:|---:|---:|
| lb2-failure-run1 | 825 | 17 | ❌ 97.94% | 5993 |
| lb2-failure-run2 | 815 | 26 | ❌ 96.81% | 5011 |
| lb2-failure-run3 | 959 | 25 | ❌ 97.39% | 2662 |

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