# Rapport technique — Projet 04
## Hébergement web haute disponibilité — CCDAD-Shop

**Binôme : Omrane HAHA et Amine Hochlef**

**Formation :** Mastère CCDAD — Administration système, Cloud, DevOps & SRE

**Établissement :** ISET Sousse · **Encadrant :** Pr Noureddine GRASSA

**Année universitaire :** 2026–2027 · **Environnement :** Windows 11, VMware Workstation, Vagrant et WSL2 Ubuntu

**Date des mesures présentées :** 29 novembre 2026

> Projet de laboratoire et de démonstration. CCDAD-Shop est un site WordPress de test ; il ne traite aucune donnée client de production.

<!-- PAGEBREAK -->

# Synthèse et vérification du sujet

Le sujet demande de remplacer un serveur Apache/mod_php unique par deux serveurs applicatifs, protégés par deux load balancers HAProxy/Keepalived, avec une VIP, TLS, partage des sessions et des fichiers, tests de charge et de panne, mesure de disponibilité, et procédure de mise à jour progressive. Le dépôt fournit les playbooks Ansible, les templates, les scripts de test, des résultats horodatés et un tableau de supervision WordPress.

## État des critères du mini-projet

| Critère du sujet | État | Éléments observés et réserve |
|---|---|---|
| Deux serveurs applicatifs | Couvert | WordPress déployé sur `web1` et `web2` par le rôle Ansible `web`. |
| HAProxy, contrôles, statistiques et VRRP | Couvert dans la configuration | Deux load balancers, VIP Keepalived, health check `/healthz` et statistiques sur `:8404`. Les précontrôles montrent les deux HAProxy actifs ; la lecture des stats a été montrée sur `lb1`. |
| Sessions partagées | Démontré | La page `/info.php` et le tableau de bord montrent des compteurs croissants en passant par plusieurs nœuds. |
| Fichiers partagés | Configuré, preuve croisée à compléter | Les deux web montent le même export NFS ; la sonde de stockage et les uploads affichés sont OK. Conserver la sortie du test de lecture web1→web2 pour la soutenance. |
| Tests avant/après | Réalisés, gain non démontré | Baseline et HA ont zéro erreur HTTP, mais les p95 dépassent 2 s et le débit observé n’augmente pas. Conditions de test variables. |
| Pannes web et load balancer | Réalisé | Quatre campagnes de panne ont produit des erreurs mesurées. Toutes les bascules ne respectent pas le SLO de 99,9 %. |
| Disponibilité vs SLO | Mesurée | Fonctionnement normal 100 % ; pannes web et `lb2` sous 99,9 % ; `lb1` à environ 99,85 %, donc également sous la cible. |
| Mise à jour progressive | Démontrée une fois | Un déploiement a terminé sur les deux nœuds sans échec HTTP ; une première tentative a été annulée après expiration du délai de drainage. |
| TLS et renouvellement | Configuré dans Ansible | Certificat auto-signé renouvelé automatiquement ; l’exécution effective du timer n’est pas attestée par les sorties collectées. Les certificats des deux LB sont indépendants. |
| Sécurité et dépôt reproductible | Partiel | Secrets de base de données et WordPress gérés par Vault. Un secret VRRP apparaît encore en clair dans les variables Ansible : le déplacer dans Vault avant livraison publique. |

**Verdict :** l’architecture et les scénarios pédagogiques sont en place, mais tous les critères ne sont pas « OK » au sens de l’évaluation. Le SLO de 99,9 % n’est pas atteint durant les pannes, le gain de performance n’est pas établi, et deux preuves opérationnelles restent à consolider : le timer TLS et la lecture NFS inter-nœuds.

<!-- PAGEBREAK -->

# 1. Contexte, objectifs et périmètre

## 1.1 Problème étudié

Le scénario pédagogique de CCDAD-Corp part d’un site marchand hébergé sur un seul serveur Apache/mod_php. Un arrêt de ce serveur rend le site indisponible ; les mises à jour peuvent aussi interrompre le service. Le projet vise à introduire de la redondance applicative et réseau, puis à mesurer son comportement sous charge.

L’application retenue est WordPress, sous le nom **CCDAD-Shop**. Elle sert à tester les fonctions du laboratoire. Le SLO de disponibilité de **99,9 %** est une cible de comparaison, pas une garantie contractuelle ni une mesure de disponibilité mensuelle.

## 1.2 Objectifs

- Comparer une baseline Apache/mod_php à deux nœuds Nginx/PHP-FPM.
- Distribuer les requêtes via HAProxy et déplacer une VIP avec Keepalived/VRRP.
- Partager l’état de session PHP avec Redis et les médias WordPress avec NFS.
- Terminer TLS sur les load balancers et automatiser le renouvellement du certificat de laboratoire.
- Mesurer les performances, les erreurs et la disponibilité sous trafic normal, panne et mise à jour.
- Identifier les limites et proposer des corrections appuyées par des mesures.

## 1.3 Choix de l’environnement

Le sujet propose des machines locales ou Proxmox. Le binôme utilise Windows 11, VMware Workstation et Vagrant, avec WSL2 Ubuntu comme poste Ansible/SRE. Ce choix permet d’isoler six rôles de VM sur la machine disponible et de rejouer les playbooks. Il ne fournit pas de redondance matérielle : toutes les VM dépendent du même ordinateur.

<!-- PAGEBREAK -->

# 2. Architecture de la solution

## 2.1 Nœuds et réseau

Les VM utilisent Debian 12. Chaque nœud dispose d’un adaptateur NAT pour l’accès sortant et d’un adaptateur privé sur `192.168.122.0/24`. Les adresses sont centralisées dans `ansible/group_vars/all/lab-network.json`.

| Nœud | Adresse privée | Rôle et services |
|---|---:|---|
| `lb1` | `192.168.122.21` | HAProxy, TLS, Keepalived — propriétaire initial préféré de la VIP |
| `lb2` | `192.168.122.22` | HAProxy, TLS, Keepalived — secours VRRP |
| VIP | `192.168.122.100` | Point d’entrée HTTPS du site |
| `web1` | `192.168.122.11` | Nginx, PHP-FPM 8.2, WordPress |
| `web2` | `192.168.122.12` | Nginx, PHP-FPM 8.2, WordPress |
| `data` | `192.168.122.30` | MariaDB, Redis, serveur NFS |
| `baseline` | `192.168.122.10` | VM facultative Apache/mod_php, arrêtée pendant les tests HA |

La configuration Vagrant déclare le réseau privé avec `auto_config: false`. Le bon fonctionnement dépend donc du réseau VMnet et de la configuration de l’interface dans la VM ; les adresses Ansible doivent être vérifiées après démarrage. WSL2 en mode NAT peut ne pas router vers VMnet1 même lorsque Windows atteint les VM.

## 2.2 Flux de requête

1. Le client ouvre HTTPS vers la VIP.
2. HAProxy, sur le LB propriétaire, termine TLS et répartit les requêtes HTTP vers `web1` et `web2` en round-robin.
3. Nginx sert les ressources et transmet les scripts PHP à PHP-FPM via socket Unix.
4. WordPress utilise MariaDB sur `data`. PHP-FPM stocke les sessions dans Redis.
5. Les deux nœuds web voient le même chemin `wp-content/uploads`, monté depuis l’export NFS.
6. HAProxy vérifie `/healthz` et retire un nœud qui ne répond plus avec le statut attendu.

Les statistiques HAProxy sont configurées sur le port `8404` des deux LB. L’accès doit rester limité au réseau de laboratoire : l’interface actuelle n’a pas d’authentification dédiée.

## 2.3 Redondance et limites structurelles

Keepalived annonce la VIP par VRRP ; `lb1` a la priorité initiale la plus élevée. HAProxy répartit entre les web nœuds et vérifie leurs dépendances. Redis rend les sessions PHP accessibles aux deux web nœuds ; le partage ne repose pas sur une affinité de session HAProxy.

La VM `data` reste un point unique de défaillance. Une panne de cette VM affecterait simultanément WordPress/MariaDB, les sessions Redis et les fichiers NFS. La solution démontre la haute disponibilité des couches LB et web, pas celle du stockage de données.

<!-- PAGEBREAK -->

# 3. Mise en œuvre technique

## 3.1 Infrastructure as Code

Le `Vagrantfile` définit les VM Debian 12 et leurs ressources. Les playbooks Ansible sont séparés par rôle :

- `ansible/site.yml` : data, web, puis load balancers ; le rôle web est appliqué en série.
- `ansible/baseline.yml` : déploiement facultatif Apache/mod_php.
- `ansible/roles/data` : MariaDB, Redis, export NFS et compte de service partagé.
- `ansible/roles/web` : Nginx, PHP-FPM, WordPress, `/healthz`, page de session et montage NFS.
- `ansible/roles/load_balancer` : HAProxy, Keepalived, certificat et timer systemd.

Le dépôt contient des inventaires distincts pour le laboratoire et VMware. `inventory-vmware.ini` doit pointer vers les clés SSH privées présentes dans WSL. Le mot de passe Vault n’est pas documenté dans ce rapport et ne doit pas être commité.

## 3.2 Santé et équilibrage

L’endpoint PHP `/healthz` renvoie un état JSON et un statut HTTP. Il vérifie le fonctionnement PHP, une requête MariaDB, Redis et la présence du point de montage uploads. Le test de stockage du plugin va plus loin : création, écriture, lecture et suppression d’un fichier temporaire sous `www-data`.

La configuration HAProxy actuelle utilise des vérifications fréquentes (intervalle de 500 ms, `fastinter` 200 ms, deux échecs), `timeout connect` de 2 s, `redispatch` et `abortonclose`. Ces réglages ont été déployés avant les campagnes présentées. Malgré cela, les mesures de panne montrent qu’une amélioration de configuration ne suffit pas à garantir le SLO.

## 3.3 TLS et certificats

HAProxy écoute sur le port 443 avec HTTP/2 négocié, redirige le port 80 vers HTTPS et transmet le trafic aux backends sur le réseau privé en HTTP. Le rôle Ansible génère un certificat auto-signé de 30 jours avec l’adresse de la VIP dans les SAN. Un timer systemd persistant vérifie le certificat chaque jour ; le script le renouvelle lorsqu’il reste sept jours ou moins, installe le PEM de façon atomique et recharge HAProxy s’il est actif.

Ce mécanisme est un renouvellement automatique de certificat local, pas une émission ACME ni une chaîne de confiance publique. Chaque LB génère son certificat séparément ; une bascule de VIP peut présenter une autre empreinte et provoquer un nouvel avertissement navigateur. Les sorties de précontrôle disponibles ne vérifient pas encore l’état du timer sur les deux VM.

## 3.4 Sessions, CRUD et stockage partagé

La page `/info.php` incrémente un compteur PHP en session. La sonde du plugin l’appelle via la VIP et réutilise le cookie de session. L’interface a montré des réponses alternant entre `web1` et `web2`, avec un compteur progressif. Elle affiche également une empreinte SHA-256 tronquée de l’ID de session, sans exposer le jeton.

Le plugin comprend des tests temporaires MariaDB et Redis, un catalogue de produits de test CRUD persistant et une sonde de stockage. Les tests temporaires sont nettoyés ; les produits du catalogue restent présents jusqu’à leur suppression par l’administrateur. L’upload accepte les formats autorisés (JPG, PNG, GIF, PDF, TXT) et limite le fichier à 5 Mio dans `wp-content/uploads/ccdshop-supervision`.

<!-- PAGEBREAK -->

# 4. Déploiement, sécurité et reproductibilité

## 4.1 Séquence de déploiement

Depuis PowerShell à la racine du projet, les VM sont lancées avec le fournisseur VMware, data en premier. Depuis WSL, l’inventaire et le playbook provisionnent ensuite le cluster. Le démarrage Vagrant et le provisionnement Ansible sont deux étapes distinctes.

```powershell
vagrant up --provider=vmware_desktop data
vagrant up --provider=vmware_desktop --no-parallel web1 web2 lb1 lb2
```

```bash
ANSIBLE_CONFIG=ansible/ansible.cfg ANSIBLE_VAULT_PASSWORD_FILE=ansible/.vault_pass \
  ansible-playbook -i ansible/inventory-vmware.ini ansible/site.yml
bash scripts/sre/00-prechecks.sh
bash scripts/sre/install-wordpress-plugin.sh
```

Les scripts de panne et de rolling update modifient l’état des services. Ils exigent une confirmation interactive et ne doivent pas être lancés en parallèle. Les scénarios sont réservés au réseau isolé de test.

## 4.2 Contrôles de sécurité

- Secrets de base de données et d’administration WordPress référencés via Ansible Vault ; aucune valeur secrète n’est reproduite ici.
- Le formulaire d’upload est protégé par nonce, contrôle d’administration, limite de taille et liste blanche de types.
- Le certificat TLS est auto-signé et la vérification TLS est tolérée uniquement pour l’origine VIP configurée par le plugin.
- HAProxy ajoute `Strict-Transport-Security`, `X-Content-Type-Options`, `X-Frame-Options` et `Referrer-Policy` aux réponses HTTPS.
- NFS et Redis sont configurés pour le réseau privé du lab ; Redis est lié à ses adresses d’écoute dédiées.
- Le tableau de supervision est réservé aux utilisateurs disposant de `manage_options`.

**Action de sécurité avant publication :** une valeur d’authentification VRRP est actuellement définie en clair dans les variables Ansible. Elle n’est pas reproduite dans ce rapport. Il faut la déplacer dans Vault et valider que le dépôt ne contient aucun secret en clair, conformément au sujet.

Autres durcissements recommandés : protéger ou filtrer le port de statistiques HAProxy `8404`, remplacer le certificat auto-signé par un certificat adapté au contexte de production, et réévaluer les règles réseau du data node.

## 4.3 Répétabilité

Les templates, inventaires, playbooks et scripts sont versionnés sur la branche `feature/ha-optimisation`. Les fichiers `results/sre/<scenario>-<timestamp>/` conservent les résumés k6, journaux de panne et graphiques. Les résultats doivent rester associés à leur date et leur version de configuration.

Les anciennes mesures sous `results/` ou dans des sessions antérieures peuvent viser `192.168.56.0/24`. Elles ne doivent pas être mélangées aux sessions récentes du réseau `192.168.122.0/24`.

<!-- PAGEBREAK -->

# 5. Protocole de mesure

## 5.1 Profil de charge

Les campagnes SRE utilisent k6 avec 30 VU maximum et un profil nominal de 80 secondes : montée en charge, plateau puis descente. Trois exécutions sont réalisées par scénario de base et de panne. Le seuil de latence configuré est `p(95) < 2000 ms`, avec un seuil de taux d’échec HTTP inférieur à 1 %. Les scénarios de panne enregistrent des probes de la VIP à environ 250 ms et consignent les événements.

Les tests sont exécutés depuis WSL vers la VIP ou vers la VM baseline. Le certificat étant auto-signé, les commandes de laboratoire acceptent explicitement le TLS du lab. La vérification n’est pas désactivée globalement dans le plugin.

## 5.2 Scénarios réalisés

| Campagne | Configuration | Runs disponibles | Effet |
|---|---|---:|---|
| Baseline | Apache/mod_php seul, baseline active, HA arrêté | 3 | Charge sans redondance |
| HA stable | Les cinq VM HA actives | 3 | Charge sans panne injectée |
| Panne `web1` | Nginx arrêté pendant environ 12 s sous charge | 3 | Vérifie le maintien du trafic par `web2` |
| Panne `web2` | Nginx arrêté pendant environ 12 s sous charge | 3 | Vérifie le maintien du trafic par `web1` |
| Panne `lb1` | Keepalived arrêté sur le propriétaire initial de VIP | 3 | Bascule VRRP vers `lb2` |
| Panne `lb2` | VIP déplacée sur `lb2`, Keepalived interrompu | 3 | Retour de VIP vers `lb1` |
| Rolling update | Drain, déploiement Ansible limité, vérifications et remise en service | 1 réussi + 1 annulé | Mise à jour séquentielle sous charge |

## 5.3 Calculs

Disponibilité observée pour une exécution :

`(requêtes totales − requêtes en échec) / requêtes totales × 100`

Le SLO de disponibilité du sujet est 99,9 %. La latence p95 est une métrique séparée : respecter 100 % de requêtes réussies ne signifie pas respecter un seuil de p95 à 2 secondes. Les runs sont courts et constituent des observations du laboratoire, pas une projection mensuelle.

<!-- PAGEBREAK -->

# 6. Résultats — baseline et fonctionnement HA

Les valeurs ci-dessous proviennent des rapports k6 horodatés du 29/11/2026. La latence indiquée est la médiane des p95 des runs d’un scénario ; le débit est la médiane des rates `http_reqs` exportés par k6.

| Scénario | Requêtes | Échecs | Disponibilité | p95 médian | Débit médian |
|---|---:|---:|---:|---:|---:|
| Baseline Apache/mod_php | 2 565 | 0 | 100,00 % | 2 374 ms | 10,85 req/s |
| HA stable Nginx/PHP-FPM | 2 547 | 0 | 100,00 % | 2 455 ms | 9,77 req/s |

![Comparaison des p95 de latence par scénario](figures/p95-scenarios.png)

Le p95 HA est environ 3,4 % plus élevé que celui de la baseline. Le débit médian k6 est environ 9,9 % plus faible sur ces runs. Tous les runs des deux campagnes dépassent le seuil p95 de 2 000 ms, même si aucun échec HTTP n’a été comptabilisé.

Ces résultats ne démontrent pas un gain de performance de Nginx/PHP-FPM dans cet environnement. Les exécutions sont courtes, la charge de l’hôte VMware varie et les mesures baseline/HA ne constituent pas une expérience contrôlée avec plusieurs répétitions équilibrées et des ressources isolées. La conclusion honnête est que l’objectif de comparaison a été exécuté, mais le gain n’est pas établi ; il faut refaire une campagne contrôlée avant toute revendication d’amélioration.

**Sources :** `baseline-20261129T072155Z` et `ha-steady-20261129T072600Z`.

<!-- PAGEBREAK -->

# 7. Résultats — pannes et mise à jour progressive

| Scénario | Requêtes | Échecs | Disponibilité observée | p95 médian | SLO 99,9 % |
|---|---:|---:|---:|---:|:---:|
| Fonctionnement HA stable | 2 547 | 0 | 100,00 % | 2 455 ms | Atteint |
| Panne `web1` | 3 058 | 78 | 97,45 % | 2 779 ms | Non atteint |
| Panne `web2` | 2 862 | 76 | 97,34 % | 2 915 ms | Non atteint |
| Panne `lb1` | 2 614 | 4 | 99,85 % | 2 783 ms | Non atteint |
| Panne `lb2` | 2 599 | 68 | 97,38 % | 5 012 ms | Non atteint |
| Rolling update réussi | 941 | 0 | 100,00 % | 2 112 ms | Atteint sur ce run |

![Disponibilité observée, cible 99,9 %](figures/disponibilite-scenarios.png)

Les deux pannes web provoquent des erreurs malgré le retrait automatique du serveur défaillant. La panne de `lb1` s’approche de la cible mais manque 99,9 % sur l’agrégat des trois runs. La panne `lb2` est la plus pénalisante et présente le p95 médian le plus élevé.

Le journal `rolling-update-20261129T064254Z.log` documente une première tentative annulée : les connexions n’ont pas été drainées en 60 secondes et aucun déploiement n’a commencé. Le run suivant (`rolling-update-20261129T064956Z.log`) a drainé puis déployé `web1` et `web2`, contrôlé `/healthz`, NFS, MariaDB et Redis, et remis les deux nœuds en service. Le résumé k6 de ce run compte 941 requêtes sans échec. Son p95 de 2 112 ms dépasse cependant le seuil de latence de 2 secondes.

**Sources :** dossiers de campagne `web1-failure-20261129T073023Z`, `web2-failure-20261129T074905Z`, `lb1-failure-20261129T073437Z`, `lb2-failure-20261129T074314Z` et rolling update cités ci-dessus.

<!-- PAGEBREAK -->

# 8. Analyse des écarts et recommandations

## 8.1 Disponibilité

Les mesures montrent une disponibilité parfaite pendant les campagnes baseline et HA stable, mais elles ne valident pas le SLO en cas de panne. La disponibilité agrégée de `lb1` est d’environ 99,85 %, inférieure à 99,9 % ; le considérer conforme serait une erreur d’arrondi ou de seuil. Les campagnes web et `lb2` sont nettement sous la cible.

Les checks HAProxy ont été accélérés avant les campagnes récentes (500 ms, `fastinter` 200 ms, `fall 2`). Les résultats de panne restent sous la cible ; l’ancienne explication du délai de détection à six secondes ne doit donc plus être présentée comme cause racine des mesures actuelles. Les journaux enregistrent événements et probes, mais l’analyse disponible ne sépare pas suffisamment le délai de détection, la reconvergence VRRP, les connexions TCP en vol et la reprise applicative. La cause précise des erreurs résiduelles est **à instrumenter**, pas à affirmer.

## 8.2 Priorités

1. **Secret VRRP :** déplacer le secret en clair vers Ansible Vault, vérifier les fichiers suivis par Git, puis renouveler la valeur si le dépôt a été partagé.
2. **Mesure de bascule :** synchroniser les horloges, horodater panne/détection/VIP/retour, rapprocher les probes de 250 ms des logs HAProxy et Keepalived, et répéter les campagnes après stabilisation.
3. **Baseline contrôlée :** mêmes ressources, même état de cache, charge identique, ordre alterné, au moins cinq runs, collecte CPU/RAM et rapport des seuils p95.
4. **Rolling update :** analyser pourquoi les connexions restent actives après 60 s, ajuster le drainage si justifié, puis répéter plusieurs déploiements sans erreurs ni dépassement de p95.
5. **Stockage NFS :** exécuter et archiver `scripts/sre/60-check-nfs.sh`, qui vérifie l’écriture par `web1` et la lecture du même fichier par `web2`.
6. **TLS :** vérifier l’état du timer systemd sur les deux LB et envisager un certificat identique géré de façon cohérente pour éviter un changement d’empreinte lors du failover.
7. **Résilience data :** pour dépasser le cadre pédagogique, ajouter une stratégie de sauvegarde et de reprise pour MariaDB, Redis et NFS ; la VM unique demeure le SPOF majeur.
8. **Stats HAProxy :** restreindre `:8404` au réseau d’administration ou activer une authentification avant un environnement moins isolé.

## 8.3 Limites

Les VM partagent un seul hôte physique et disposent chacune d’un vCPU. Les résultats sont sensibles à la mémoire disponible et à la contention locale. Le certificat est auto-signé. Les tests ne durent qu’environ 80 secondes. Le SLO de 99,9 % ne peut pas être validé sur ces seules fenêtres de mesure.

<!-- PAGEBREAK -->

# 9. Conclusion et livrables

Le binôme a construit une architecture à deux niveaux de redondance : deux serveurs web derrière deux load balancers et une VIP. Redis permet de conserver la session pendant le changement de nœud web ; NFS fournit un chemin de fichiers commun. Les playbooks et scripts rendent le laboratoire reproductible, et le tableau WordPress fournit des contrôles fonctionnels ainsi qu’un catalogue de test CRUD, des sondes Redis/NFS et un upload partagé.

Le projet couvre les principaux objectifs techniques du sujet et les simulations ont produit des mesures réelles. Il ne faut toutefois pas présenter le SLO comme atteint dans tous les scénarios : les pannes web, les deux scénarios LB (dont `lb1` à 99,85 %) échouent à la cible. De même, les résultats baseline/HA ne prouvent pas un gain de performance et tous les p95 dépassent 2 secondes. Le rolling update est démontré sur un run complet, avec un premier échec de drainage conservé dans les résultats.

Le travail restant avant la remise finale porte surtout sur la sécurité du dépôt (secret VRRP), la collecte de preuves croisées NFS/TLS et l’explication rigoureuse des interruptions. Cette présentation des limites renforce la qualité de l’analyse : les observations mesurées sont distinguées des objectifs et des hypothèses.

## Livrables présents

- Vagrantfile, inventaires, playbooks, rôles et templates Ansible versionnés.
- Scripts de précontrôle, benchmark, panne, analyse, rolling update et vérification NFS.
- Plugin de supervision WordPress et pages de démonstration HA.
- Résumés k6, journaux horodatés, tableaux et graphiques dans `results/`.
- Présent rapport en Markdown et en document Word.

## Déclaration d’assistance IA

OpenAI Codex a été utilisé pour analyser le dépôt et le sujet, comparer les résultats enregistrés aux critères, structurer et rédiger ce rapport, et préparer sa version Word. Le binôme doit relire les chiffres, confirmer les preuves opérationnelles, vérifier les configurations et être en mesure d’expliquer chaque choix lors de la soutenance.

<!-- PAGEBREAK -->

# Annexe — Commandes de reproduction

À exécuter depuis WSL2, à la racine du dépôt, avec les clés SSH et le fichier Vault déjà configurés localement. Ne jamais afficher ni copier leur contenu dans le rapport.

```bash
# Précontrôles de l'inventaire, des VM, de la VIP et d'HAProxy
bash scripts/sre/00-prechecks.sh

# Vérification NFS inter-nœuds (crée puis supprime un fichier temporaire)
bash scripts/sre/60-check-nfs.sh

# Campagnes de charge et de panne (chaque script demande confirmation)
bash scripts/sre/10-benchmark-baseline.sh
bash scripts/sre/11-benchmark-ha.sh
bash scripts/sre/20-panne-web1.sh
bash scripts/sre/23-panne-web2.sh
bash scripts/sre/21-panne-lb1.sh
bash scripts/sre/22-panne-lb2.sh
bash scripts/sre/30-rolling-update.sh

# Génération des indicateurs et graphiques depuis les résultats conservés
python3 scripts/sre/40-analyse.py --input results/sre --output results/sre/graphs
```

**Références :** fiche `MiniProjet_04_Web_HauteDisponibilite.pdf`; playbooks et templates sous `ansible/`; protocoles sous `docs/sre/README.md`; mesures archivées sous `results/sre/`.
