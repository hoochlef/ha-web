# Rapport de session SRE

**Dossier :** `web2-failure-20261129T074905Z`


## Résultats par run

| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |
|---|---:|---:|---:|---:|
| web2-failure-run1 | 1127 | 34 | ❌ 96.98% | 2915 |
| web2-failure-run2 | 798 | 13 | ❌ 98.37% | 3369 |
| web2-failure-run3 | 937 | 29 | ❌ 96.91% | 2841 |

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