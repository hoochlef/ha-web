# Comparaison de charge baseline et HA — runs du 28–29 novembre 2026

Même `tests/load.js` sur `/`, mêmes stages k6 (20 s vers 10 VUs, 40 s vers 30, 20 s vers 0), même seuil de p95 à 2 000 ms et d'échec HTTP à 1 %. Les campagnes ont été exécutées séquentiellement, avec l'autre architecture arrêtée.

| Architecture | Requêtes par run | Échecs | Disponibilité/run | p95 brut par run | Médiane p95 | Étendue p95 | Durées négatives écartées |
| --- | --- | ---: | ---: | --- | ---: | ---: | ---: |
| Baseline | 1 021 / 1 040 / 1 050 | 0 / 0 / 0 | 100 % / 100 % / 100 % | 1 929,78 / 1 750,64 / 1 683,87 ms | **1 750,64 ms** | 245,90 ms | 1 |
| HA | 1 428 / 1 517 / 1 248 | 0 / 0 / 0 | 100 % / 100 % / 100 % | 1 570,27 / 1 378,04 / 1 877,42 ms | **1 570,27 ms** | 499,38 ms | 3 |

Les six sorties live k6 rapportent les seuils passés. Selon le calcul sur les JSONL, les deux architectures ont une disponibilité par requête de 100 % sur ces fenêtres, et toutes les médianes p95 sont sous 2 s. La médiane observée HA est inférieure de 180,37 ms (environ 10,3 %) ; son débit médian observé est de 18,63 req/s contre 13,41 req/s en baseline. Ce sont des résultats de ces runs, pas une preuve que HA sera intrinsèquement plus rapide : la charge hôte et les ressources n'ont pas été mesurées simultanément.

## Qualité des mesures

Un événement JSONL de durée négative apparaît dans le run baseline 2 et dans chacun des trois runs HA. Ces quatre valeurs sont exclues des p95 et signalées par `invalid_durations` dans `graphs/scenario-metrics.csv`. Leur cause est à rechercher avant une conclusion de latence définitive. Les champs de seuil dans les résumés k6 exportés sont incohérents avec les seuils marqués réussis dans la console et les points bruts ; les statistiques ci-dessus sont recalculées depuis les JSONL.

Ces tests ne démontrent pas un SLO mensuel de 99,9 %. Les scénarios de panne restent à exécuter.
