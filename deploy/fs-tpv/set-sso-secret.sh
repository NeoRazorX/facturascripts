#!/usr/bin/env bash
# Guarda el secreto SSO compartido con Teleco (FACTURALO_SSO_SECRET) y lo pone en el pool PHP-FPM de cada tenant.
# El secreto se pega AQUI (entrada oculta, >= 32 caracteres, el mismo que tiene Teleco en node02). Uso (root en rt-tpv):
#   sudo bash set-sso-secret.sh [slug ...]      (sin slugs: todos los de /srv/fs/*)
set -euo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Ejecutalo con sudo."; exit 1; }
read -rsp "FACTURALO_SSO_SECRET (no se muestra): " S </dev/tty; echo
[ ${#S} -ge 32 ] || { echo "Minimo 32 caracteres; abortado."; exit 1; }
[[ "$S" =~ ^[A-Za-z0-9._~+/=-]+$ ]] || { echo "Solo caracteres A-Za-z0-9 . _ ~ + / = -"; exit 1; }
install -d -m 700 /etc/fs; ( umask 077; printf '%s' "$S" > /etc/fs/sso.secret )
PHP=$(ls /etc/php | sort -V | tail -1)
[ $# -gt 0 ] && SLUGS=("$@") || SLUGS=($(ls /srv/fs))
for s in "${SLUGS[@]}"; do
  P="/etc/php/$PHP/fpm/pool.d/fs-$s.conf"; [ -f "$P" ] || { echo "== $s: sin pool (omitido)"; continue; }
  grep -v '^env\[FACTURALO_SSO_SECRET\]' "$P" > "$P.new"; printf 'env[FACTURALO_SSO_SECRET] = %s\n' "$S" >> "$P.new"
  chown --reference="$P" "$P.new"; chmod --reference="$P" "$P.new"; mv "$P.new" "$P"; echo "== $s: secreto en el pool"
done
unset S
php-fpm"$PHP" -t && systemctl reload "php$PHP-fpm" && echo "PHP-FPM recargado."
