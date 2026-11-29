#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
cd "$ROOT"
INVENTORY="$ROOT/ansible/inventory-vmware.ini"
PLUGIN_DIR="/var/www/html/wp-content/plugins/ccdshop-supervision"
UPLOAD_DIR="/var/www/html/wp-content/uploads/ccdshop-supervision"

command -v ansible >/dev/null || { echo 'ERREUR: ansible absent (lancer depuis WSL).' >&2; exit 127; }
echo 'Installation du plugin localement dans les fichiers de web1 et web2; activation WordPress ensuite.'
ansible web -i "$INVENTORY" -b -m ansible.builtin.file \
  -a "path=$PLUGIN_DIR state=directory owner=root group=www-data mode=0755"
ansible web -i "$INVENTORY" -b -m ansible.builtin.copy \
  -a "src=wordpress-plugins/ccdshop-supervision/monitoring.php dest=$PLUGIN_DIR/ccdshop-supervision.php owner=root group=www-data mode=0644"
ansible web -i "$INVENTORY" -b -m ansible.builtin.copy \
  -a "src=wordpress-plugins/ccdshop-supervision/config.php dest=$PLUGIN_DIR/config.php owner=root group=www-data mode=0644"
ansible web -i "$INVENTORY" -b -m ansible.builtin.command \
  -a "runuser -u www-data -- install -d -m 0755 $UPLOAD_DIR"
ansible web1 -i "$INVENTORY" -b -m ansible.builtin.command \
  -a 'wp plugin activate ccdshop-supervision --path=/var/www/html --allow-root'
ansible web -i "$INVENTORY" -b -m ansible.builtin.command \
  -a 'wp plugin is-active ccdshop-supervision --path=/var/www/html --allow-root'
