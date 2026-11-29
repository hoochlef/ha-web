# Rapport de session SRE

**Dossier :** `baseline-20261129T072155Z`


## Résultats par run

| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |
|---|---:|---:|---:|---:|
| baseline-run1 | 919 | 0 | ✅ 100.00% | 2245 |
| baseline-run2 | 808 | 0 | ✅ 100.00% | 4123 |
| baseline-run3 | 838 | 0 | ✅ 100.00% | 2377 |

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