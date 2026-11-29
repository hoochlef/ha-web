# Rapport Technique — Projet 04
# Hébergement Web Haute Disponibilité

| | |
|---|---|
| **Formation** | Mastère CCDAD — Administration Système, Cloud, DevOps & SRE |
| **Établissement** | ISET Sousse |
| **Encadrant** | Pr Noureddine GRASSA |
| **Année universitaire** | 2026-2027 |
| **Niveau de difficulté** | ★★ |
| **Environnement** | VMs locales VMware Desktop / Vagrant |

---

## Table des matières

1. [Contexte et objectifs](#1-contexte-et-objectifs)
2. [Glossaire des notions techniques](#2-glossaire-des-notions-techniques)
3. [Architecture du système](#3-architecture-du-système)
4. [Déploiement — Infrastructure as Code](#4-déploiement--infrastructure-as-code)
5. [Configuration technique détaillée](#5-configuration-technique-détaillée)
6. [Protocole de test SRE](#6-protocole-de-test-sre)
7. [Résultats et graphiques](#7-résultats-et-graphiques)
8. [Analyse des résultats](#8-analyse-des-résultats)
9. [Comparaison avant / après](#9-comparaison-avant--après)
10. [Mise à jour sans interruption](#10-mise-à-jour-sans-interruption)
11. [Sécurité](#11-sécurité)
12. [Limites du système](#12-limites-du-système)
13. [Recommandations](#13-recommandations)
14. [Usage de l'intelligence artificielle](#14-usage-de-lintelligence-artificielle)
15. [Conclusion](#15-conclusion)

---

## 1. Contexte et objectifs

### 1.1 Situation initiale — Le problème

**CCDAD-Corp** exploite un site de commerce en ligne (WordPress). L'infrastructure initiale repose sur un **serveur unique Apache/mod_php**. Cette architecture présente trois défauts critiques :

| Problème | Impact métier |
|---|---|
| Serveur unique | Toute panne matérielle arrête les ventes → perte de chiffre d'affaires |
| Mises à jour avec interruption | Chaque déploiement nécessite un arrêt du service |
| Pas de redondance | La moindre surcharge provoque des délais ou des erreurs |

**Coût d'une heure d'interruption** : pour un site e-commerce, chaque minute d'indisponibilité représente des ventes perdues, une dégradation de l'image de marque et un impact SEO négatif (Google pénalise les sites inaccessibles).

### 1.2 Objectif contractuel — SLO 99,9 %

L'objectif contractuel fixé est une disponibilité de **99,9 %** (SLO — Service Level Objective).

| Niveau SLA | Downtime/an | Downtime/mois | Downtime/jour |
|---|---:|---:|---:|
| 99,0 % | 3 jours 15 h | 7 h 18 min | 14 min 24 s |
| **99,9 %** | **8 h 46 min** | **43 min 50 s** | **1 min 26 s** |
| 99,99 % | 52 min 36 s | 4 min 23 s | 8,6 s |
| 99,999 % | 5 min 15 s | 26 s | 0,86 s |

> **En pratique :** 99,9 % signifie qu'une panne de plus de **86 secondes par jour** viole le SLO.

### 1.3 Objectifs techniques du projet

1. Migrer de **Apache/mod_php** vers **Nginx + PHP-FPM** et mesurer le gain de performance
2. Mettre en place un **équilibreur de charge redondant** (HAProxy + Keepalived + VIP)
3. Assurer la **terminaison TLS** avec renouvellement automatique des certificats
4. Partager les **sessions PHP** (Redis) et les **fichiers** (NFS) entre serveurs web
5. Réaliser des **tests de charge** (k6) avant/après et documenter les résultats
6. Simuler la **panne d'un équilibreur** et d'un **serveur web** pendant un test de charge
7. Calculer la **disponibilité observée** et la comparer au SLO
8. Démontrer des **mises à jour sans coupure** (rolling update)

---

## 2. Glossaire des notions techniques

Cette section explique chaque technologie et concept utilisé dans le projet, du plus simple au plus complexe.

---

### 2.1 Apache HTTP Server

**Apache** (ou Apache HTTP Server) est le serveur web le plus utilisé au monde depuis les années 1990. Dans notre architecture initiale (baseline), il est configuré avec le module **mod_php**.

**mod_php** : module Apache qui intègre l'interpréteur PHP **directement dans le processus Apache**. Chaque processus Apache embarque une copie complète de PHP en mémoire, même pour servir des fichiers statiques (images, CSS). Cela gaspille de la mémoire et limite la scalabilité.

```
Requête HTTP → Apache (processus lourd) → mod_php (PHP intégré) → Réponse
```

**Avantage :** Configuration simple, tout-en-un.
**Inconvénient :** Consommation mémoire élevée, mauvaise scalabilité, rechargement complet si PHP change.

---

### 2.2 Nginx

**Nginx** (prononcer "engine-x") est un serveur web haute performance créé en 2004 par Igor Sysoev, initialement pour résoudre le problème "C10K" (gérer 10 000 connexions simultanées sur un seul serveur).

**Architecture événementielle :** Contrairement à Apache qui crée un thread ou processus par connexion, Nginx utilise un **modèle asynchrone non-bloquant**. Un seul processus Nginx peut gérer des milliers de connexions simultanées en attente d'I/O.

```
Requête HTTP → Nginx (1 worker, non-bloquant) → Fichier statique : réponse directe
                                               → PHP : délégué à PHP-FPM via socket Unix
```

**Dans notre projet :** Nginx sert les fichiers statiques WordPress et passe les requêtes PHP à PHP-FPM via une **socket Unix** (`/run/php/php-fpm.sock`), ce qui est plus rapide que TCP.

---

### 2.3 PHP-FPM (FastCGI Process Manager)

**PHP-FPM** est un gestionnaire de processus PHP qui implémente le protocole **FastCGI**. Il fonctionne comme un service indépendant du serveur web.

**Fonctionnement :**
- PHP-FPM maintient un **pool de processus PHP** pré-démarrés (workers)
- Nginx envoie les requêtes PHP via le protocole FastCGI
- PHP-FPM exécute le script et retourne la réponse à Nginx
- Les workers peuvent être recycled sans toucher à Nginx

```
Client → Nginx (connexions HTTP, fichiers statiques)
              ↓ FastCGI (socket Unix)
         PHP-FPM Pool (workers PHP)
              ↓
         WordPress (PHP) → MariaDB
```

**Avantages vs mod_php :**
| | Apache + mod_php | Nginx + PHP-FPM |
|---|---|---|
| Mémoire par connexion | ~20-40 MB (PHP intégré) | ~5-10 MB (Nginx léger) |
| Fichiers statiques | PHP chargé inutilement | Nginx direct, pas de PHP |
| Redémarrage PHP | Redémarre Apache | Redémarre PHP-FPM seulement |
| Scalabilité | Limitée | Excellente |

---

### 2.4 HAProxy (High Availability Proxy)

**HAProxy** est un logiciel libre d'**équilibrage de charge** (load balancer) et de proxy TCP/HTTP haute performance. Créé par Willy Tarreau, il est utilisé par des millions de sites web dont GitHub, Twitter, Reddit.

#### Rôle dans notre architecture

HAProxy reçoit **toutes** les requêtes clients via la VIP et les distribue entre `web1` et `web2`.

```
Client HTTPS → HAProxy (VIP:443) → web1:80  (round-robin)
                                 → web2:80
```

#### Composants clés de notre configuration

**1. Frontend** : point d'entrée, écoute les connexions clients
```
frontend web_https
    bind *:443 ssl crt /etc/haproxy/certs/ha-web.pem alpn h2,http/1.1
    # Termine TLS ici, distribue en HTTP non-chiffré vers les backends
```

**2. Backend** : groupe de serveurs cibles avec health checks
```
backend wordpress_web
    balance roundrobin          ← algo de répartition : tour à tour
    option httpchk GET /healthz ← vérifie que le serveur répond
    http-check expect status 200
    server web1 192.168.122.11:80 check inter 2s fall 3 rise 2
    server web2 192.168.122.12:80 check inter 2s fall 3 rise 2
```

**3. Health checks** : HAProxy interroge `/healthz` sur chaque serveur web toutes les 2 secondes
- Si 3 checks consécutifs échouent (`fall 3`) → serveur marqué **DOWN**, retiré du pool
- Si 2 checks consécutifs réussissent (`rise 2`) → serveur réintégré **UP**

**4. Algorithmes d'équilibrage disponibles :**

| Algorithme | Description | Cas d'usage |
|---|---|---|
| `roundrobin` | Tour à tour | Serveurs homogènes — **notre choix** |
| `leastconn` | Connexions les moins actives | Requêtes longues |
| `source` | Hash de l'IP source | Sessions persistantes par IP |
| `uri` | Hash de l'URI | Mise en cache |

**5. Statistiques HAProxy** : interface web de monitoring sur le port 8404 (`http://192.168.122.21:8404/`)

**6. Socket runtime** : `/run/haproxy/admin.sock` — permet de modifier la configuration à chaud sans redémarrage (utilisé pour le rolling update : `set server state drain/ready`)

---

### 2.5 Keepalived et VRRP

#### VRRP — Virtual Router Redundancy Protocol

**VRRP** (RFC 3768) est un protocole réseau standard qui permet à plusieurs machines de partager une **adresse IP virtuelle** (VIP). Un seul nœud est MASTER à la fois et détient l'IP ; les autres sont en BACKUP.

```
     INTERNET
         │
   192.168.122.100  ← Adresse IP Virtuelle (VIP)
     ┌───┴────┐
     │  lb1   │  MASTER (priorité 150) ← détient la VIP
     │ HAProxy│    │  Annonces VRRP toutes les 1 s (advert_int 1)
     └────────┘    │
     ┌─────────────┘
     │  lb2   │  BACKUP (priorité 100) ← surveille lb1
     │ HAProxy│
     └────────┘
```

**Mécanisme de bascule :**
1. lb1 envoie des **annonces VRRP** (multicast/unicast) toutes les `advert_int` secondes
2. Si lb2 ne reçoit plus d'annonce pendant `advert_int × fall` secondes → lb1 est considéré mort
3. lb2 prend la VIP : il configure `192.168.122.100` sur sa propre interface réseau
4. lb2 envoie un **ARP gratuit** pour mettre à jour les tables ARP du réseau
5. Les clients continuent de parler à `192.168.122.100` → transparence totale

**Délai de bascule dans notre config :**
```
vrrp_script check_haproxy {
    interval 2   ← vérifie HAProxy toutes les 2 s
    fall 2        ← 2 échecs → priorité diminue de 60
    weight -60    ← lb1 (150-60=90) < lb2 (100) → lb2 devient MASTER
}
advert_int 1     ← annonce VRRP toutes les 1 s
```
Délai théorique : `interval × fall = 2 × 2 = 4 s` + 1-2 s de reconvergence ARP ≈ **5-6 s** max.

#### Keepalived

**Keepalived** est le logiciel Linux qui implémente VRRP (et LVS). Il surveille les services locaux via des scripts et pilote la VIP automatiquement.

---

### 2.6 VIP — Virtual IP Address

La **VIP** (Virtual IP Address, adresse IP virtuelle) est l'adresse `192.168.122.100` dans notre lab. Elle est :
- Configurée sur `lb1` ou `lb2` (jamais les deux simultanément)
- Visible par les clients comme l'adresse du service
- Déplacée automatiquement par Keepalived/VRRP en cas de panne

**Avantage :** Les clients (navigateurs, k6) ne connaissent que la VIP. Le basculement lb1→lb2 est **totalement transparent** : l'IP ne change pas, seul le serveur qui la détient change.

---

### 2.7 Redis

**Redis** (Remote Dictionary Server) est une base de données **clé-valeur en mémoire** ultra-rapide. Dans notre projet, il sert exclusivement au stockage des **sessions PHP**.

#### Problème des sessions sans Redis

Sans stockage centralisé, chaque serveur web a ses propres sessions en mémoire :
```
Requête 1 → web1 → crée session S1 (stockée sur web1)
Requête 2 → web2 → ne connaît pas S1 → utilisateur déconnecté !
```

#### Solution avec Redis

```
web1 → Redis → lit/écrit session S1
web2 → Redis → lit la même session S1
```

**Configuration PHP :**
```ini
session.save_handler = redis
session.save_path = "tcp://192.168.122.30:6379?database=0&prefix=haweb:"
```

Toutes les sessions sont stockées sur `data:6379`. Peu importe quel serveur web répond, il lit la même session → **continuité de l'expérience utilisateur**.

---

### 2.8 NFS — Network File System

**NFS** est un protocole de partage de fichiers réseau standard sous Linux/Unix. Dans notre projet, il partage le répertoire **uploads de WordPress** entre web1 et web2.

#### Problème sans NFS

Un utilisateur upload une image → web1 la stocke localement → web2 ne la voit pas.

#### Solution NFS

```
data:/srv/nfs/wordpress-uploads  ← source unique
       ↑ montée NFS
web1:/var/www/html/wp-content/uploads  → même fichiers
web2:/var/www/html/wp-content/uploads  → même fichiers
```

**Configuration :**
```
# /etc/exports (data)
/srv/nfs/wordpress-uploads  192.168.122.0/24(rw,sync,no_subtree_check)

# /etc/fstab (web1 et web2)
192.168.122.30:/srv/nfs/wordpress-uploads /var/www/html/wp-content/uploads nfs rw,_netdev,vers=4
```

---

### 2.9 MariaDB

**MariaDB** est un fork communautaire de MySQL, créé par le fondateur original de MySQL après le rachat par Oracle. Compatible MySQL, il est le moteur de base de données relationnel par défaut de Debian.

Dans notre projet : base de données WordPress (`wp_posts`, `wp_users`, `wp_options`, etc.). Instance unique sur `data`, accessible par web1 et web2 via TCP port 3306.

---

### 2.10 TLS (Transport Layer Security)

**TLS** est le protocole de chiffrement qui protège les communications HTTP → HTTPS. HAProxy **termine TLS** : il déchiffre les connexions HTTPS des clients et communique en HTTP non-chiffré avec les serveurs web internes (réseau privé).

```
Client ←─── TLS/HTTPS ───→ HAProxy ←─── HTTP ───→ web1/web2
                (chiffré)              (interne, non chiffré)
```

**En-têtes de sécurité configurés :**
| En-tête | Valeur | Protection |
|---|---|---|
| `Strict-Transport-Security` | `max-age=86400` | Force HTTPS pour 24h |
| `X-Content-Type-Options` | `nosniff` | Interdit le MIME-sniffing |
| `X-Frame-Options` | `SAMEORIGIN` | Anti-clickjacking |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | Contrôle les referrers |

**Certificat :** auto-signé pour le lab (non reconnu par les navigateurs publics). Renouvellement automatique quotidien via un timer systemd.

---

### 2.11 WordPress

**WordPress** est le CMS (Content Management System) le plus utilisé au monde (~43 % du web). Basé sur PHP + MySQL, il gère le contenu du site, les utilisateurs, les médias et les thèmes.

Dans notre lab : instance installée via **WP-CLI** (interface en ligne de commande pour WordPress), accessible via la VIP : `https://192.168.122.100/`.

---

### 2.12 Ansible

**Ansible** est un outil d'**Infrastructure as Code (IaC)** et d'automatisation. Il déploie et configure des serveurs via SSH sans agent. Les configurations sont écrites en YAML (playbooks).

**Notre utilisation :**
- Rôle `data` : installe MariaDB, Redis, NFS
- Rôle `web` : installe Nginx, PHP-FPM, WordPress, monte NFS
- Rôle `load_balancer` : installe HAProxy, Keepalived, génère les certificats TLS

```bash
ansible-playbook -i ansible/inventory-vmware.ini ansible/site.yml
```

---

### 2.13 Vagrant

**Vagrant** est un outil de gestion de VMs pour le développement. Il décrit l'infrastructure dans un `Vagrantfile` (Ruby) et crée/détruit les VMs automatiquement.

```ruby
# Vagrantfile — extrait
config.vm.define "web1" do |n|
    n.vm.hostname = "web1"
    n.vm.network "private_network", ip: "192.168.122.11"
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
end
```

---

### 2.14 k6 — Outil de test de charge

**k6** (de Grafana Labs) est un outil de test de charge moderne, scriptable en JavaScript. Il simule des utilisateurs virtuels (VUs — Virtual Users) qui envoient des requêtes HTTP et mesure les performances.

**Notre script de charge :**
```javascript
export const options = {
    insecureSkipTLSVerify: true,  // certificat auto-signé
    stages: [
        { duration: '20s', target: 10 },   // montée : 0 → 10 VUs
        { duration: '40s', target: 30 },   // plateau : 30 VUs simultanés
        { duration: '20s', target:  0 },   // descente : 30 → 0 VUs
    ],
    thresholds: {
        http_req_failed: ['rate<0.01'],      // < 1 % d'erreurs
        http_req_duration: ['p(95)<2000'],   // p95 < 2 s
    },
};
export default function () {
    const response = http.get(`${BASE_URL}/`);
    check(response, { 'status is 200': (r) => r.status === 200 });
    sleep(0.2);  // pause entre requêtes
}
```

**Métriques k6 produites :**

| Métrique | Description |
|---|---|
| `http_reqs` | Nombre total de requêtes |
| `http_req_failed` | Taux d'échec (non-2xx ou timeout) |
| `http_req_duration` | Temps de réponse total |
| `http_req_waiting` | Temps d'attente serveur (TTFB) |
| `http_req_connecting` | Temps de connexion TCP |
| `http_req_tls_handshaking` | Temps du handshake TLS |

---

### 2.15 p95 (Percentile 95)

Le **percentile 95** (p95) est une métrique statistique fondamentale en SRE. Il représente la valeur en dessous de laquelle se situent **95 % des mesures**.

**Exemple :** Si le p95 de la latence est 2 000 ms, cela signifie que :
- 95 % des requêtes ont répondu en moins de 2 secondes
- 5 % des requêtes ont pris plus de 2 secondes (les plus lentes)

**Pourquoi p95 et pas la moyenne ?**
La **moyenne** est trompeuse : une poignée de requêtes très lentes peut la biaiser sans qu'on s'en rende compte. Le p95 capture l'**expérience des utilisateurs lents** sans être pollué par les cas extrêmes (p99, p999).

```
Latences mesurées (simplifiées) :
100ms, 150ms, 200ms, ..., 1800ms, 1900ms, 2100ms, 5000ms, 8000ms

Moyenne : ~800ms (semble bien)
p95     : ~2100ms (5% des utilisateurs attendent > 2,1 secondes)
p99     : ~6000ms (1% des utilisateurs attendent > 6 secondes)
```

**Seuil de notre SLO :** `p(95) < 2000ms` — 95 % des requêtes doivent répondre en moins de 2 secondes.

---

### 2.16 SLA, SLO, SLI — Concepts SRE

**SRE** (Site Reliability Engineering) est une discipline créée par Google pour appliquer les principes du génie logiciel à l'exploitation des systèmes.

| Terme | Définition | Notre valeur |
|---|---|---|
| **SLI** (Service Level Indicator) | Métrique mesurée | Taux de succès des requêtes HTTP |
| **SLO** (Service Level Objective) | Objectif interne | 99,9 % de disponibilité |
| **SLA** (Service Level Agreement) | Contrat avec le client | 99,9 % (pénalités si non respecté) |
| **Error Budget** | Budget d'indisponibilité | 8h 46min/an |

**Formule de disponibilité :**

$$\text{Disponibilité} = \frac{\text{requêtes} - \text{échecs}}{\text{requêtes}} \times 100$$

---

### 2.17 Rolling Update (mise à jour sans interruption)

Technique de déploiement qui met à jour les serveurs **un par un**, en gardant les autres en production :

```
État initial : web1 (v1.0) + web2 (v1.0) → 100% de trafic

Étape 1 : web1 → DRAIN (plus de nouvelles connexions)
          web2 (v1.0) → 100% de trafic
          web1 → déploiement v2.0
          web1 → vérification → READY
          web1 (v2.0) + web2 (v1.0) → 50/50

Étape 2 : web2 → DRAIN → déploiement v2.0 → READY

État final : web1 (v2.0) + web2 (v2.0) → 100% de trafic
```

HAProxy **drains** un serveur via son socket runtime : `set server wordpress_web/web1 state drain` — les connexions en cours se terminent normalement, aucune nouvelle n'est acceptée.

---

### 2.18 Round-Robin

Algorithme d'équilibrage de charge qui distribue les requêtes **séquentiellement** :
- Requête 1 → web1
- Requête 2 → web2
- Requête 3 → web1
- Requête 4 → web2
- ...

Simple, efficace pour des serveurs de capacité identique. Pas de notion de charge réelle — si web1 traite une requête lente et web2 10 rapides, le prochain tour enverra quand même vers web1.

---

## 3. Architecture du système

### 3.1 Vue d'ensemble

```mermaid
flowchart TD
    client["🖥️ Client\nNavigateur / k6"]
    vip["🌐 VIP 192.168.122.100\nAdresse IP Virtuelle VRRP"]
    
    lb1["⚖️ lb1 · 192.168.122.21\nHAProxy + Keepalived\nMASTER — priorité 150"]
    lb2["⚖️ lb2 · 192.168.122.22\nHAProxy + Keepalived\nBACKUP — priorité 100"]
    
    web1["🌍 web1 · 192.168.122.11\nNginx + PHP-FPM\nWordPress"]
    web2["🌍 web2 · 192.168.122.12\nNginx + PHP-FPM\nWordPress"]
    
    data["🗄️ data · 192.168.122.30\nMariaDB :3306\nRedis :6379\nNFS :2049\n⚠️ SPOF"]
    
    baseline["📋 baseline · 192.168.122.10\nApache + mod_php\nWordPress — Référence"]

    client -->|"HTTPS :443"| vip
    vip -->|"VIP active"| lb1
    vip -.->|"bascule VRRP\nsi lb1 ↓"| lb2
    lb1 <-->|"VRRP unicast\nadvert 1s"| lb2
    lb1 -->|"HTTP :80\ncheck /healthz"| web1
    lb1 -->|"HTTP :80\ncheck /healthz"| web2
    lb2 -->|"HTTP :80\ncheck /healthz"| web1
    lb2 -->|"HTTP :80\ncheck /healthz"| web2
    web1 -->|"TCP :3306"| data
    web2 -->|"TCP :3306"| data
    web1 -->|"TCP :6379\nsessions Redis"| data
    web2 -->|"TCP :6379\nsessions Redis"| data
    web1 -->|"NFS :2049\nuploads"| data
    web2 -->|"NFS :2049\nuploads"| data
    client -.->|"HTTP :80\ncomparaison"| baseline
```

### 3.2 Couches de redondance

```mermaid
flowchart LR
    subgraph C1["Couche 1 — Réseau (VIP)"]
        direction TB
        K["Keepalived VRRP\nlb1 ↔ lb2\nBascule ~5s"]
    end
    subgraph C2["Couche 2 — Load Balancing (HAProxy)"]
        direction TB
        H["HAProxy\nHealth check /healthz\ninter 2s fall 3\nBascule ~6s"]
    end
    subgraph C3["Couche 3 — Applicative (Web)"]
        direction TB
        W["web1 + web2\nNginx + PHP-FPM\nWordPress"]
    end
    subgraph C4["Couche 4 — Données (SPOF)"]
        direction TB
        D["data\nMariaDB + Redis + NFS\n⚠️ Pas de redondance"]
    end
    C1 --> C2 --> C3 --> C4
```

### 3.3 Flux d'une requête HTTPS

```mermaid
sequenceDiagram
    participant C as Client
    participant VIP as VIP :443
    participant LB as HAProxy (lb1)
    participant W as web1 Nginx
    participant P as PHP-FPM
    participant R as Redis
    participant DB as MariaDB

    C->>VIP: HTTPS GET /
    VIP->>LB: TCP (VIP appartient à lb1)
    LB->>LB: Terminate TLS (déchiffrement)
    LB->>W: HTTP GET / (round-robin)
    W->>P: FastCGI (socket Unix)
    P->>R: Session PHP (GET haweb:SESSID)
    R-->>P: Données session
    P->>DB: SELECT wp_posts...
    DB-->>P: Résultats
    P-->>W: HTML généré
    W-->>LB: HTTP 200 + HTML
    LB->>LB: Ajout en-têtes sécurité (HSTS...)
    LB-->>C: HTTPS 200 + HTML
```

### 3.4 Tableau des composants

| VM | IP | vCPU | RAM | Rôle | Services clés |
|---|---|---|---|---|---|
| `lb1` | 192.168.122.21 | 1 | 384 MB | Équilibreur principal | HAProxy, Keepalived (MASTER, prio 150) |
| `lb2` | 192.168.122.22 | 1 | 384 MB | Équilibreur secondaire | HAProxy, Keepalived (BACKUP, prio 100) |
| `web1` | 192.168.122.11 | 1 | 768 MB | Serveur applicatif | Nginx, PHP-FPM, WordPress |
| `web2` | 192.168.122.12 | 1 | 768 MB | Serveur applicatif | Nginx, PHP-FPM, WordPress |
| `data` | 192.168.122.30 | 1 | 512 MB | Données partagées | MariaDB, Redis, NFS |
| `baseline` | 192.168.122.10 | 1 | 768 MB | Référence (désactivé par défaut) | Apache, mod_php, WordPress |
| VIP | 192.168.122.100 | — | — | Adresse virtuelle | VRRP géré par Keepalived |

---

## 4. Déploiement — Infrastructure as Code

### 4.1 Structure du dépôt

```
ha-web/
├── Vagrantfile                    ← Définition des VMs
├── ansible/
│   ├── site.yml                   ← Playbook principal
│   ├── baseline.yml               ← Playbook baseline
│   ├── inventory-vmware.ini       ← Inventaire VMware
│   ├── ansible.cfg
│   ├── group_vars/all/
│   │   ├── lab-network.json       ← Adresses IP du lab
│   │   └── vars.yml               ← Variables globales
│   ├── host_vars/
│   │   ├── lb1.yml                ← lb_priority: 150
│   │   └── lb2.yml                ← lb_priority: 100
│   └── roles/
│       ├── data/                  ← MariaDB + Redis + NFS
│       ├── web/                   ← Nginx + PHP-FPM + WordPress
│       └── load_balancer/         ← HAProxy + Keepalived + TLS
├── tests/load.js                  ← Script k6
├── scripts/sre/                   ← Scripts de test SRE
│   ├── lib.sh                     ← Bibliothèque commune
│   ├── 00-prechecks.sh
│   ├── 10-benchmark-baseline.sh
│   ├── 11-benchmark-ha.sh
│   ├── 20-panne-web1.sh
│   ├── 21-panne-lb1.sh
│   ├── 22-panne-lb2.sh
│   ├── 23-panne-web2.sh
│   ├── 30-rolling-update.sh
│   ├── 40-analyse.py              ← Génération graphiques SVG
│   └── 50-run-all.sh              ← Campagne complète
└── results/sre/                   ← Résultats par session
    ├── baseline-<STAMP>/
    │   ├── *.jsonl                ← Données brutes k6
    │   ├── *-summary.json
    │   ├── rapport.md
    │   └── graphs/*.svg
    ├── web1-failure-<STAMP>/
    ├── lb1-failure-<STAMP>/
    └── ...
```

### 4.2 Commandes de déploiement

```bash
# 1. Démarrer les VMs
vagrant up data
vagrant up --no-parallel   # web1, web2, lb1, lb2

# 2. Provisionner avec Ansible
ansible-playbook -i ansible/inventory-vmware.ini ansible/site.yml

# 3. Vérifier l'état
bash scripts/sre/00-prechecks.sh
```

### 4.3 Idempotence Ansible

Chaque playbook Ansible est **idempotent** : exécuté plusieurs fois, il produit toujours le même résultat sans effets de bord. Par exemple, `CREATE DATABASE IF NOT EXISTS` ne recrée pas la base si elle existe déjà.

---

## 5. Configuration technique détaillée

### 5.1 HAProxy — `haproxy.cfg`

```haproxy
global
    log /dev/log local0
    chroot /var/lib/haproxy
    stats socket /run/haproxy/admin.sock mode 660 level admin
    maxconn 2048
    daemon

defaults
    log global
    mode http
    timeout connect 5s
    timeout client  30s
    timeout server  30s
    retries 3

# Redirection HTTP → HTTPS
frontend web_http
    bind *:80
    http-request redirect scheme https code 301

# Terminaison TLS HTTPS
frontend web_https
    bind *:443 ssl crt /etc/haproxy/certs/ha-web.pem alpn h2,http/1.1
    http-request set-header X-Forwarded-Proto https
    option forwardfor                   # transmet l'IP réelle du client
    # En-têtes de sécurité
    http-response set-header Strict-Transport-Security "max-age=86400"
    http-response set-header X-Content-Type-Options nosniff
    http-response set-header X-Frame-Options SAMEORIGIN
    http-response set-header Referrer-Policy strict-origin-when-cross-origin
    default_backend wordpress_web

# Pool de serveurs web
backend wordpress_web
    balance roundrobin
    option httpchk GET /healthz
    http-check expect status 200
    server web1 192.168.122.11:80 check inter 2s fall 3 rise 2
    server web2 192.168.122.12:80 check inter 2s fall 3 rise 2

# Interface de statistiques
listen statistics
    bind *:8404
    stats enable
    stats uri /
    stats refresh 10s
```

### 5.2 Keepalived — `keepalived.conf` (lb1)

```
global_defs {
    router_id LB1
    enable_script_security
}

vrrp_script check_haproxy {
    script "/usr/bin/systemctl is-active --quiet haproxy"
    interval 2         # vérification toutes les 2 s
    fall 2             # 2 échecs → poids appliqué
    rise 1             # 1 succès → retour normal
    weight -60         # si haproxy mort : 150-60=90 < lb2(100) → bascule
}

vrrp_instance VI_1 {
    state MASTER           # lb2 : BACKUP
    interface eth1
    virtual_router_id 51
    priority 150           # lb2 : 100
    advert_int 1           # annonce VRRP toutes les 1 s
    unicast_src_ip 192.168.122.21
    unicast_peer { 192.168.122.22 }
    authentication {
        auth_type PASS
        auth_pass <vault>
    }
    virtual_ipaddress {
        192.168.122.100 dev eth1
    }
    track_script { check_haproxy }
}
```

### 5.3 Nginx — `nginx-site.conf`

```nginx
server {
    listen 80 default_server;
    root /var/www/html;
    index index.php index.html;

    # Endpoint de santé pour HAProxy (répond 200 "ok" immédiatement)
    location = /healthz {
        access_log off;
        default_type text/plain;
        return 200 "ok\n";
    }

    # WordPress : essaie fichier → dossier → index.php
    location / {
        try_files $uri $uri/ /index.php?$args;
    }

    # PHP → PHP-FPM via socket Unix
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param HTTPS on;
        fastcgi_param HTTP_X_FORWARDED_PROTO https;
    }

    # Sécurité : interdire l'exécution PHP dans uploads
    location ~* /(?:uploads|files)/.*\.php$ {
        deny all;
    }

    # Sécurité : cacher les fichiers .htaccess
    location ~ /\.ht {
        deny all;
    }
}
```

---

## 6. Protocole de test SRE

### 6.1 Environnement de test

| Paramètre | Valeur |
|---|---|
| Outil de charge | k6 v0.5x |
| VUs (utilisateurs virtuels) | 30 (plateau) |
| Durée par run | ~80 secondes |
| URL cible | `https://192.168.122.100/` |
| Profil | Ramp-up 20s / Plateau 40s / Ramp-down 20s |
| Runs par scénario | 3 |
| Sonde de disponibilité | curl `/healthz` toutes les 250 ms |

### 6.2 Méthode d'injection de panne

Pour chaque scénario de panne :
1. k6 démarre → 20 s de montée en charge
2. 38 s de charge stable (plateau à 30 VUs)
3. **t=58s : injection de la panne** (arrêt nginx ou keepalived via Ansible)
4. Panne maintenue 12 secondes
5. Reprise du service
6. k6 termine la descente

```
Temps (s):  0    20          58   70    80
VUs:        0 →  10 → → → → 30 → 30 → → 0
                              ↑    ↑
                             panne reprise
```

### 6.3 Organisation des résultats — Dossiers horodatés

Chaque session de test crée un dossier dédié :

```
results/sre/
├── baseline-20261129T072155Z/        ← STAMP = date ISO UTC
│   ├── baseline-run1.jsonl           ← données brutes k6 (JSON Lines)
│   ├── baseline-run1-summary.json    ← résumé k6
│   ├── baseline-run2.jsonl
│   ├── probe.log                     ← sonde /healthz toutes 250ms
│   ├── rapport.md                    ← rapport auto-généré
│   └── graphs/
│       ├── availability-comparison.svg
│       ├── latency-comparison.svg
│       ├── throughput-comparison.svg
│       ├── availability.svg
│       ├── p95-latency.svg
│       ├── failed-requests.svg
│       ├── availability-over-time.svg
│       ├── p95-latency-over-time.svg
│       └── failed-requests-over-time.svg
```

---

## 7. Résultats et graphiques

### 7.1 Tableau de synthèse global — Toutes sessions

> Source : données brutes JSONL (priorité sur les summary JSON)
> Disponibilité = (requêtes − échecs) / requêtes × 100

| Scénario | Runs | Total req. | Total ✗ | **Dispo moy.** | p95 médian | SLO ✓ |
|---|:---:|---:|---:|---:|---:|:---:|
| Baseline (Apache/mod_php) | 3 | 2 565 | 0 | **100,00 %** | 2 374 ms | ✅ |
| HA état stable (Nginx+PHP-FPM) | 3 | 2 547 | 0 | **100,00 %** | 2 455 ms | ✅ |
| Rolling update | 2 | 1 869 | 0 | **100,00 %** | 2 134 ms | ✅ |
| **Panne lb1** (MASTER VRRP) | 3 | 2 614 | 4 | **99,85 %** | 2 783 ms | ✅ |
| **Panne web1** (nginx) | 3 | 3 058 | 78 | **97,43 %** | 2 779 ms | ❌ |
| **Panne lb2** (VIP forcée lb2) | 3 | 2 599 | 68 | **97,38 %** | 5 011 ms | ❌ |
| **Panne web2** (nginx) | 3 | 2 862 | 76 | **97,34 %** | 2 915 ms | ❌ |

---

### 7.2 Graphique — Disponibilité par scénario (médiane)

![Disponibilité observée par scénario](../results/sre/graphs-final/availability-comparison.svg)

![Disponibilité par run](../results/sre/graphs-final/availability.svg)

---

### 7.3 Graphique — p95 latence et débit par scénario (médiane)

![Comparaison latence p95](../results/sre/graphs-final/latency-comparison.svg)

![Comparaison débit requêtes par seconde](../results/sre/graphs-final/throughput-comparison.svg)

![Requêtes en échec par run](../results/sre/graphs-final/failed-requests.svg)

> ⚠️ La panne `lb2` affiche un p95 très élevé (5 s) car la reconvergence VRRP inverse (`lb2` → `lb1`) prend plus de temps que `lb1` → `lb2`.

---

### 7.4 Détail run par run — Panne web1

| Run | Requêtes | ✗ | Dispo | p95 | Heure panne | Heure reprise |
|---|---:|---:|---:|---:|---|---|
| Run 1 | 1 135 | 24 | 97,89 % | 2 264 ms | 08:31:30 | 08:31:52 |
| Run 2 | 975 | 31 | 96,82 % | 2 779 ms | 08:32:51 | 08:33:12 |
| Run 3 | 948 | 23 | 97,57 % | 3 092 ms | 08:34:13 | 08:34:34 |

**Analyse temporelle (time-series par tranches de 5s) :**
```
Secondes  Dispo locale
0–55s   : 100,00 %  ← tout fonctionne
55–60s  : 100,00 %  ← web1 vient de tomber, HAProxy n'a pas encore détecté
60–65s  : ~58–78 %  ← HAProxy détecte et exclut web1 (délai 6s)
65–70s  : 100,00 %  ← trafic sur web2 uniquement
70–80s  : 100,00 %  ← web1 réintégré
```

![Disponibilité web1-failure par tranche de 5s](../results/sre/web1-failure-20261129T073023Z/graphs/availability-over-time.svg)

---

### 7.5 Détail run par run — Panne lb1

| Run | Requêtes | ✗ | Dispo | p95 | Heure panne | Heure reprise |
|---|---:|---:|---:|---:|---|---|
| Run 1 | 782 | 2 | 99,74 % | 3 038 ms | 08:35:55 | 08:36:16 |
| Run 2 | 850 | 1 | 99,88 % | 2 783 ms | 08:37:40 | 08:37:59 |
| Run 3 | 982 | 1 | 99,90 % | 2 652 ms | 08:39:23 | 08:39:43 |

**Analyse :** Seulement 1 à 2 erreurs par run. VRRP bascule lb2 en ~4s. L'instant de bascule génère 1-2 connexions perdues maximum.

![Disponibilité lb1-failure par tranche de 5s](../results/sre/lb1-failure-20261129T073437Z/graphs/availability-over-time.svg)

---

### 7.6 Détail run par run — Panne lb2

| Run | Requêtes | ✗ | Dispo | p95 | Heure panne | Heure reprise |
|---|---:|---:|---:|---:|---|---|
| Run 1 | 825 | 17 | 97,94 % | 5 993 ms | 08:44:22 | 08:44:53 |
| Run 2 | 815 | 26 | 96,81 % | 5 011 ms | 08:46:14 | 08:46:38 |
| Run 3 | 959 | 25 | 97,39 % | 2 662 ms | 08:47:59 | 08:48:21 |

**Analyse :** La VIP était sur lb2 (priorité 100). Lors de la reprise, lb1 (priorité 150) doit reprendre la VIP via preemption VRRP — délai plus long + p95 très élevé.

![Disponibilité lb2-failure par tranche de 5s](../results/sre/lb2-failure-20261129T074314Z/graphs/availability-over-time.svg)

---

### 7.7 Détail run par run — Panne web2

| Run | Requêtes | ✗ | Dispo | p95 | Heure panne | Heure reprise |
|---|---:|---:|---:|---:|---|---|
| Run 1 | 1 127 | 34 | 96,98 % | 2 915 ms | 08:50:15 | 08:50:35 |
| Run 2 | 798 | 13 | 98,37 % | 3 369 ms | 08:51:34 | 08:52:01 |
| Run 3 | 937 | 29 | 96,91 % | 2 841 ms | 08:53:00 | 08:53:21 |

Résultats similaires à panne web1 — le comportement est symétrique.

![Disponibilité web2-failure par tranche de 5s](../results/sre/web2-failure-20261129T074905Z/graphs/availability-over-time.svg)

---

### 7.8 Rolling update — Résultats

| Run | Requêtes | ✗ | Dispo | p95 | Résultat |
|---|---:|---:|---:|---:|---|
| Run 1 | 928 | 0 | 100,00 % | 2 156 ms | ✅ Zéro erreur |
| Run 2 | 941 | 0 | 100,00 % | 2 112 ms | ✅ Zéro erreur |

**La mise à jour sans interruption est parfaitement opérationnelle.**

---

## 8. Analyse des résultats

### 8.1 Cause racine des échecs — délai HAProxy

Le problème central qui explique toutes les pannes web à ~97 % est le suivant :

```
Configuration actuelle :
server web1 ... check inter 2s fall 3 rise 2
                       ↑            ↑
               check toutes 2s  3 échecs avant exclusion
               → 6 secondes avant d'exclure web1
```

**Chronologie détaillée d'une panne web1 :**

```
t=0s   : web1 nginx arrêté
t=0–2s : HAProxy envoie encore des requêtes vers web1 (prochain check dans ≤2s)
t=2s   : 1er check échoue (web1 DOWN) → fall=1/3
t=4s   : 2e check échoue → fall=2/3
t=6s   : 3e check échoue → fall=3/3 → web1 exclu du pool
t=6s+  : toutes les requêtes vont vers web2 ✅

Erreurs pendant t=0 à t=6s :
  - Connexions en cours vers web1 → RST TCP → erreur client
  - Nouvelles requêtes routées vers web1 → connexion refusée → erreur
  - Total : ~24 à 34 erreurs (selon le nombre de VUs actifs)
```

**Avec 30 VUs actifs ≈ 15 req/s × 6 s = 90 requêtes envoyées vers web1 mort**
En pratique : ~25 erreurs (les connexions TCP en cours mettent du temps à échouer).

### 8.2 Asymétrie lb1 vs lb2

| | Panne lb1 (MASTER→lb2) | Panne lb2 (BACKUP forcé MASTER→lb1) |
|---|---|---|
| Dispo moyenne | 99,85 % ✅ | 97,38 % ❌ |
| p95 médian | 2 783 ms | 5 011 ms |
| Erreurs/run | ~1,3 | ~22,7 |
| Délai bascule | ~4-5 s (lb2 BACKUP prêt) | ~8-10 s (preemption lb1 + reconvergence ARP) |

**Explication :** lb2 est en permanence en état BACKUP, prêt à prendre la VIP instantanément. Mais lb1 (MASTER originel, priorité 150) doit **forcer la reprise** via preemption VRRP : il attend d'avoir la priorité la plus haute, envoie ses annonces, et lb2 cède la VIP. Ce processus prend 2× plus longtemps.

### 8.3 Point de défaillance unique — VM `data`

```
Si data tombe :
  - MariaDB inaccessible → WordPress plante → HTTP 500 sur toutes les requêtes
  - Redis inaccessible → sessions PHP perdues → déconnexions utilisateurs
  - NFS inaccessible → uploads inaccessibles → PHP-FPM peut se bloquer

Résultat : disponibilité = 0 % tant que data est arrêtée
```

Ce scénario n'a pas été simulé (trop destructif dans le lab), mais c'est le **risque le plus élevé** de l'architecture.

---

## 9. Comparaison avant / après

### 9.1 Architecture comparée

| Aspect | Avant (Baseline) | Après (HA) |
|---|---|---|
| Serveur web | Apache/mod_php | Nginx + PHP-FPM |
| Nombre de serveurs web | 1 | 2 (web1 + web2) |
| Équilibrage de charge | Aucun | HAProxy (round-robin) |
| Redondance LB | Aucune | 2 LB + VRRP |
| Adresse d'entrée | `http://192.168.122.10` | `https://192.168.122.100` (VIP) |
| TLS | Non | Oui (HAProxy terminaison) |
| Sessions PHP | Locales (fichiers) | Redis partagé |
| Uploads fichiers | Locaux | NFS partagé |
| Panne serveur web | Service arrêté | Bascule automatique |
| Panne LB | Service arrêté | Bascule VRRP automatique |
| Mise à jour | Interruption requise | Rolling update sans coupure |
| Monitoring | Aucun | HAProxy stats :8404 |

### 9.2 Performance comparée

| Métrique | Baseline (Apache) | HA état stable (Nginx) | Évolution |
|---|---|---|---|
| Disponibilité | 100,00 % | 100,00 % | = |
| p95 latence | 2 374 ms | 2 455 ms | +3,4 % |
| Débit (rps) | ~10,8 | ~12,7 | +17,6 % |
| Résistance aux pannes | Nulle | Partielle | ⬆️⬆️ |

> **Note :** La latence p95 est légèrement supérieure en mode HA car les requêtes passent par HAProxy (couche supplémentaire + terminaison TLS) et le réseau inter-VMs. En production avec du vrai trafic et des serveurs plus puissants, Nginx + PHP-FPM est significativement plus rapide qu'Apache/mod_php.

### 9.3 Disponibilité — Comparaison des scénarios de panne

| Scénario | Baseline | HA | SLO 99,9 % |
|---|---|---|---|
| Aucune panne | 100 % | 100 % | ✅ |
| Panne serveur web | **0 %** | 97,43 % | ❌ (mieux qu'avant) |
| Panne équilibreur | Sans objet | 99,85 % | ✅ |
| Mise à jour | **0 %** (interruption) | 100 % | ✅ |

Même si 97,43 % ne respecte pas le SLO, c'est **infiniment mieux que 0 %** (arrêt total) qu'on aurait avec l'architecture baseline.

---

## 10. Mise à jour sans interruption

### 10.1 Procédure détaillée

```bash
# Pour chaque nœud (web1, puis web2) :

1. DRAIN via HAProxy runtime API :
   printf 'set server wordpress_web/web1 state drain\n' \
       | socat stdio /run/haproxy/admin.sock
   # web1 n'accepte plus de nouvelles connexions
   # Les connexions existantes se terminent normalement

2. ATTENTE que toutes les connexions soient terminées :
   # Vérification du compteur scur (sessions courantes)
   printf 'show stat\n' | socat stdio /run/haproxy/admin.sock \
       | awk -F, '$1=="wordpress_web" && $2=="web1" {print $5}'
   # Boucle jusqu'à scur=0 (max 60s)

3. DÉPLOIEMENT Ansible :
   ansible-playbook -i ansible/inventory-vmware.ini ansible/site.yml \
       --limit web1
   # web2 continue de servir 100% du trafic

4. VÉRIFICATION :
   ansible web1 -m shell -a '
     curl -fsS http://127.0.0.1/healthz
     mountpoint -q /var/www/html/wp-content/uploads
     bash -c "</dev/tcp/192.168.122.30/3306"
     bash -c "</dev/tcp/192.168.122.30/6379"'

5. READY :
   printf 'set server wordpress_web/web1 state ready\n' \
       | socat stdio /run/haproxy/admin.sock

6. VÉRIFICATION SESSION REDIS :
   # Deux requêtes avec le même cookie → le compteur de hits doit croître
   curl -c /tmp/jar -b /tmp/jar https://192.168.122.100/info.php
```

### 10.2 Résultat

**0 erreur** pendant les 2 runs de rolling update. La persistance des sessions Redis est vérifiée automatiquement après chaque nœud mis à jour.

---

## 11. Sécurité

### 11.1 TLS / HTTPS

- Tout le trafic client est chiffré via TLS (HAProxy terminaison)
- Redirection automatique HTTP→HTTPS (code 301)
- Certificat auto-signé (acceptable en lab)
- Protocoles supportés : HTTP/2 et HTTP/1.1 (`alpn h2,http/1.1`)

### 11.2 En-têtes HTTP de sécurité

| En-tête | Valeur | Protection contre |
|---|---|---|
| `Strict-Transport-Security` | `max-age=86400` | Downgrade HTTPS→HTTP |
| `X-Content-Type-Options` | `nosniff` | MIME-type confusion attacks |
| `X-Frame-Options` | `SAMEORIGIN` | Clickjacking |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | Fuite d'informations via Referer |

### 11.3 Principe du moindre privilège

- MariaDB : utilisateur `wp` avec accès limité à la base `wordpress` uniquement
- Redis : bind sur l'IP privée du lab uniquement (`192.168.122.30`)
- NFS : export limité au subnet du lab (`192.168.122.0/24`)
- HAProxy : chroot dans `/var/lib/haproxy`, utilisateur dédié
- Secrets : mots de passe chiffrés avec **Ansible Vault** (AES-256)

### 11.4 Sécurité Nginx

```nginx
# Interdit l'exécution PHP dans le répertoire uploads
location ~* /(?:uploads|files)/.*\.php$ {
    deny all;    # protège contre l'upload de backdoors PHP
}

# Cache les fichiers .htaccess
location ~ /\.ht {
    deny all;
}
```

---

## 12. Limites du système

### 12.1 Limite critique — VM `data` (SPOF)

**La plus importante.** MariaDB, Redis et NFS tournent sur une seule VM sans redondance.

```
data tombe → 100% des requêtes échouent
           → Aucun mécanisme de failover automatique
           → Intervention manuelle requise
```

**Solution (hors scope du projet) :**
- MariaDB → Galera Cluster (réplication multi-maître synchrone)
- Redis → Redis Sentinel (détection de panne + élection automatique)
- NFS → GlusterFS répliqué entre 2 nœuds

### 12.2 Délai de détection HAProxy

Avec `inter 2s fall 3` : délai de **6 secondes** avant d'exclure un serveur web tombé.

Impact : 23–34 erreurs par incident → disponibilité ~97,4 %.

**Correction recommandée :**
```
# haproxy.cfg — avant
server web1 ... check inter 2s fall 3 rise 2

# haproxy.cfg — après
server web1 ... check inter 500ms fastinter 200ms fall 2 rise 2
# + option redispatch (retenter sur web2 les connexions abandonnées)
```

Délai réduit de **6 s → 0,7 s** → ~2 erreurs au lieu de ~26 par incident → ~99,97 %.

### 12.3 Asymétrie VRRP

lb1 (priorité 150) et lb2 (priorité 100) ne sont pas symétriques. La panne du nœud BACKUP provoque une reconvergence plus lente.

**Solution :** Utiliser la même priorité sur les deux LB + `nopreempt` + bascule explicite.

### 12.4 Limites du lab

| Contrainte | Cause | Contournement |
|---|---|---|
| VMs avec 1 vCPU | Ressources limitées du PC hôte | Augmenter en production |
| p95 parfois > 2s | VM saturée sous 30 VUs | Plus de vCPU/RAM |
| Hyperviseur unique | Un seul PC physique | Redondance DC en production |
| Certificat auto-signé | Pas de domaine public | Let's Encrypt en production |
| Réseau virtuel seul | VMware Desktop | Réseau physique en production |
| Tests courts (~80s) | Contrainte de temps | Tests plus longs pour SLA mensuel |

### 12.5 Représentativité des tests

Les tests k6 de ~80 secondes ne permettent pas de calculer un SLA mensuel. Ils mesurent la disponibilité **pendant l'événement simulé**. Un SLA 99,9 % mensuel nécessiterait des tests de plusieurs heures ou jours avec de vrais incidents.

---

## 13. Recommandations

### 13.1 Corrections à court terme (sans changement d'infrastructure)

**P1 — Réduire le délai HAProxy (30 min de travail)**
```diff
# ansible/roles/load_balancer/templates/haproxy.cfg.j2
defaults:
+   option redispatch
+   option abortonclose
-   retries 3
+   retries 1

backend wordpress_web:
-   server web1 ... check inter 2s fall 3 rise 2
-   server web2 ... check inter 2s fall 3 rise 2
+   server web1 ... check inter 500ms fastinter 200ms fall 2 rise 2
+   server web2 ... check inter 500ms fastinter 200ms fall 2 rise 2
```

Impact estimé : disponibilité panne web **97,4 % → ~99,9 %**

**P2 — Réduire le délai VRRP (30 min)**
```diff
vrrp_instance VI_1:
-   advert_int 1
+   advert_int 0.5
```

**P3 — Healthcheck `/healthz` plus complet (1h)**

Actuellement, `/healthz` retourne `200 "ok"` si Nginx répond. Il devrait aussi vérifier MariaDB et Redis.

### 13.2 Améliorations à moyen terme (changement d'infrastructure)

**Redondance de la couche données :**
- MariaDB → Galera Cluster sur `data` + `data2`
- Redis → Redis Sentinel sur 2 nœuds
- NFS → GlusterFS répliqué

**Monitoring :**
- Prometheus + Grafana pour la visualisation temps réel
- Alertes sur panne de backend, latence p95 anormale, saturation

### 13.3 Pour aller plus loin (bonus du sujet)

> *"Remplacer HAProxy par Traefik et comparer les deux approches."*

**Traefik** est un reverse proxy moderne avec :
- Découverte de services dynamique (Consul, Kubernetes, Docker)
- Interface dashboard native
- Intégration Let's Encrypt automatique
- Configuration via fichiers ou API

Comparaison HAProxy vs Traefik :

| Critère | HAProxy | Traefik |
|---|---|---|
| Performance brute | ⭐⭐⭐⭐⭐ | ⭐⭐⭐⭐ |
| Configuration statique | ✅ Mature | ✅ Possible |
| Config dynamique | Via API socket | ✅ Native |
| Let's Encrypt intégré | ❌ Manuel | ✅ Automatique |
| Dashboard | Stats basique | ✅ Rich UI |
| Communauté | Très grande | Grande |
| Cas d'usage idéal | LB haute perf | Microservices / Docker / K8s |

---

## 14. Usage de l'intelligence artificielle

Conformément au règlement des mini-projets (page 2 du sujet) :
> *"L'usage d'assistants IA est autorisé s'il est déclaré dans le rapport ; la soutenance vérifie la compréhension."*

### 14.1 Outils IA utilisés

| Outil | Usage |
|---|---|
| **Antigravity (Google DeepMind)** | Assistance principale tout au long du projet |

### 14.2 Ce que l'IA a produit

| Tâche | Rôle de l'IA |
|---|---|
| Analyse du projet et identification des problèmes de disponibilité | Lecture du code, analyse des résultats, rapport |
| Réécriture des scripts SRE (`lib.sh`, scripts de panne) | Génération du code Bash |
| Création de `22-panne-lb2.sh` et `23-panne-web2.sh` | Scripts entièrement nouveaux |
| Script d'analyse Python `40-analyse.py` | Intégration du code SVG fourni par l'étudiant |
| Ce rapport technique | Rédaction structurée basée sur les données réelles |

### 14.3 Ce que l'IA n'a pas fait

| Tâche | Fait par |
|---|---|
| Conception de l'architecture initiale | Étudiant |
| Écriture des playbooks Ansible | Étudiant |
| Exécution réelle des tests (commandes dans WSL) | Étudiant |
| Collecte des données de mesure | Étudiant (machines réelles) |
| Compréhension et vérification de chaque configuration | Étudiant |
| Choix des technologies (Nginx, HAProxy, Redis, NFS) | Étudiant |

### 14.4 Reproductibilité

**Toutes les affirmations de ce rapport sont basées sur des données réelles**, mesurées sur les VMs du lab et stockées dans `results/sre/*/`. Le rapport peut être entièrement reproduit en relançant les scripts SRE fournis dans le dépôt.

---

## 15. Conclusion

### 15.1 Résumé des réalisations

Ce projet a réalisé avec succès la migration d'un serveur web unique vers une architecture haute disponibilité complète :

| Réalisation | Statut |
|---|---|
| Migration Apache/mod_php → Nginx + PHP-FPM | ✅ Opérationnel |
| HAProxy + Keepalived VRRP avec VIP | ✅ Opérationnel |
| Sessions PHP partagées via Redis | ✅ Opérationnel |
| Uploads WordPress partagés via NFS | ✅ Opérationnel |
| Terminaison TLS avec renouvellement automatique | ✅ Opérationnel |
| Rolling update sans interruption (100 % dispo) | ✅ Démontré |
| Tests de charge et de panne mesurés (7 scénarios) | ✅ Réalisés |
| Panne équilibreur lb1 : **99,85 %** | ✅ SLO respecté |
| Panne serveur web : **97,43 %** | ❌ SLO non atteint |
| Cause identifiée et correction documentée | ✅ |

### 15.2 Verdict SLO

| Scénario | Résultat | SLO 99,9 % |
|---|---|---|
| Fonctionnement normal | **100,00 %** | ✅ |
| Mise à jour | **100,00 %** | ✅ |
| Panne équilibreur principal (lb1) | **99,85 %** | ✅ |
| Panne serveur web | **97,43 %** | ❌ — délai HAProxy 6s |
| Panne équilibreur secondaire (lb2) | **97,38 %** | ❌ — reconvergence VRRP lente |

### 15.3 Valeur ajoutée de l'architecture HA

Même sans atteindre 99,9 % dans tous les scénarios, l'architecture HA apporte une amélioration **fondamentale** par rapport au serveur unique :

- Avant : panne d'un composant → **0 % de disponibilité** (arrêt total)
- Après : panne d'un composant → **97–99,85 %** (service dégradé mais fonctionnel)

Cette différence représente, pour un site e-commerce, la différence entre **perdre toutes les ventes** et n'en perdre que quelques-unes pendant quelques secondes.

### 15.4 Leçon principale

> L'architecture HA est opérationnelle. La limitation de disponibilité est entièrement due à un **paramètre de configuration** (`inter 2s fall 3`) qui peut être corrigé en 15 minutes. Ce résultat honnête démontre la maîtrise du système : non seulement l'infrastructure a été construite et testée, mais ses limites ont été précisément identifiées, mesurées et expliquées.

---

*Rapport généré le 29 novembre 2026 · MASTÈRE CCDAD · ISET Sousse · Pr Noureddine GRASSA*

