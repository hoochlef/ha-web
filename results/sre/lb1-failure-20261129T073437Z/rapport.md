# Rapport de session SRE

**Dossier :** `lb1-failure-20261129T073437Z`


## Résultats par run

| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |
|---|---:|---:|---:|---:|
| lb1-failure-run1 | 782 | 2 | ❌ 99.74% | 3038 |
| lb1-failure-run2 | 850 | 1 | ❌ 99.88% | 2783 |
| lb1-failure-run3 | 982 | 1 | ❌ 99.90% | 2652 |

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