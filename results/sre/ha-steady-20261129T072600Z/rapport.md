# Rapport de session SRE

**Dossier :** `ha-steady-20261129T072600Z`


## Résultats par run

| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |
|---|---:|---:|---:|---:|
| ha-steady-run1 | 704 | 0 | ✅ 100.00% | 4628 |
| ha-steady-run2 | 767 | 0 | ✅ 100.00% | 2455 |
| ha-steady-run3 | 1076 | 0 | ✅ 100.00% | 2195 |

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