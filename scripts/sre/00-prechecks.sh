#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"
for tool in ansible ansible-playbook k6 python3 curl; do
  command -v "$tool" >/dev/null || { echo "ERREUR: $tool absent" >&2; exit 127; }
done
[[ -r "$ANSIBLE_VAULT_PASSWORD_FILE" ]] || {
  echo "ERREUR: fichier de mot de passe Vault illisible: $ANSIBLE_VAULT_PASSWORD_FILE" >&2
  exit 1
}
echo '=== Inventaire Ansible ==='
ansible-inventory -i "$INVENTORY" --list >/dev/null
echo 'Inventaire lisible.'
echo '=== VM joignables ==='
ansible 'data:web:load_balancers' -i "$INVENTORY" -m ansible.builtin.ping -o
echo '=== VIP HTTPS (healthz ou accueil) ==='
curl -kfsS --connect-timeout 3 https://192.168.122.100/healthz || \
  curl -kfsS --connect-timeout 3 https://192.168.122.100/ >/dev/null
echo '=== HAProxy actif ==='
ansible load_balancers -i "$INVENTORY" -b -m ansible.builtin.command \
  -a 'systemctl is-active haproxy' -o
echo '=== Stats HAProxy via socket ==='
haproxy_runtime lb1 'show stat'
echo 'Précontrôles terminés.'
