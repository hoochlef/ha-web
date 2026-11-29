#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$ROOT"

echo '=== Montage uploads sur web1 et web2 ==='
ansible web -i "$INVENTORY" -f 2 -m command \
  -a "findmnt -n -T /var/www/html/wp-content/uploads -o SOURCE,FSTYPE"

echo '=== Sonde PHP identique au bouton du tableau de bord ==='
ansible web1 -i "$INVENTORY" -b -m command \
  -a "runuser -u www-data -- wp eval 'echo wp_json_encode(ccdshop_supervision_test_filesystem());' --path=/var/www/html"
echo '=== Rendu CSS administration ==='
ansible web1 -i "$INVENTORY" -b -m command \
  -a "runuser -u www-data -- wp eval '\$_GET[\"page\"]=\"ccdshop-supervision\"; ob_start(); ccdshop_supervision_styles(); \$css=ob_get_clean(); echo wp_json_encode([\"style_blocks\"=>substr_count(\$css, \"<style>\"), \"header_rules\"=>strpos(\$css, \".ccdshop-head\") !== false]);' --path=/var/www/html"
echo '=== Connexion SQL et catalogue persistant ==='
ansible web1 -i "$INVENTORY" -b -m command \
  -a "runuser -u www-data -- wp eval 'echo ccdshop_supervision_database_state(), \" / catalogue: \", count(ccdshop_supervision_products()), \" ligne(s)\";' --path=/var/www/html"

echo '=== Ecriture NFS depuis web1 puis lecture du meme fichier sur web2 ==='
probe="ccdshop-nfs-check-$(date -u +%Y%m%dT%H%M%S)-$$.txt"
marker="$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')"
probe_path="/var/www/html/wp-content/uploads/ccdshop-supervision/$probe"
cleanup() {
  ansible web1 -i "$INVENTORY" -b -m command \
    -a "runuser -u www-data -- rm -f $probe_path" >/dev/null 2>&1 || true
}
trap cleanup EXIT

ansible web1 -i "$INVENTORY" -b -m shell \
  -a "runuser -u www-data -- sh -c 'echo $marker > $probe_path'"
ansible web1 -i "$INVENTORY" -b -m command \
  -a "runuser -u www-data -- grep -qx $marker $probe_path"
ansible web2 -i "$INVENTORY" -b -m command \
  -a "runuser -u www-data -- grep -qx $marker $probe_path"
echo 'NFS partagé : écriture web1, lecture web1 et web2, contenu identique.'
