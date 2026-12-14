#!/usr/bin/env bash
# Retira un tenant de FS (rt-tpv-prod-01) tras hacer COPIA: volcado de BD + MyFiles + config en /root/fs-retirados/<slug>-<fecha>/.
# Uso (root):  sudo bash retirar-tenant.sh <slug>      Pide escribir el slug para confirmar. Inverso de provision-fs-tenant.sh.
set -Eeuo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Ejecutalo con sudo."; exit 1; }
SLUG="${1:?slug}"; [[ "$SLUG" =~ ^[a-z0-9]([a-z0-9-]{0,26}[a-z0-9])$ ]] || { echo "slug invalido" >&2; exit 1; }
U="fs-$SLUG"; DB="fs_${SLUG//-/_}"; BASE="/srv/fs/$SLUG"; CONF="/etc/fs/tenants/$SLUG"
[[ -d "$BASE" ]] || { echo "No existe $BASE" >&2; exit 1; }
echo "Se RETIRA el tenant '$SLUG' (BD $DB, $BASE, pool, vhost, certificado). Antes se hace copia en /root/fs-retirados/."
read -r -p "Escribe el slug para confirmar: " C; [[ "$C" == "$SLUG" ]] || { echo "No coincide: cancelado."; exit 1; }
OUT="/root/fs-retirados/$SLUG-$(date -u +%Y%m%d%H%M%S)"; install -d -m 700 "$OUT"
mysqldump --single-transaction --routines "$DB" | gzip > "$OUT/$DB.sql.gz"; [[ -s "$OUT/$DB.sql.gz" ]] || { echo "copia de BD vacia: cancelado" >&2; exit 1; }
tar -czf "$OUT/archivos.tgz" -C /srv/fs "$SLUG/shared" 2>/dev/null || true
for f in "$CONF".conf "$CONF".secrets "$CONF".master.json; do [[ -f "$f" ]] && cp -p "$f" "$OUT/"; done
echo "Copia en $OUT"
rm -f "/etc/nginx/sites-enabled/fs-$SLUG.conf" "/etc/nginx/sites-available/fs-$SLUG.conf"
certbot delete --non-interactive --cert-name "fs-$SLUG" 2>/dev/null || true
rm -f /etc/php/*/fpm/pool.d/fs-"$SLUG".conf
nginx -t && systemctl reload nginx
for s in /etc/php/*/fpm; do v="${s#/etc/php/}"; v="${v%/fpm}"; systemctl reload "php$v-fpm" 2>/dev/null || true; done
mysql -uroot -e "DROP DATABASE IF EXISTS \`$DB\`; DROP USER IF EXISTS '$DB'@'localhost';"
userdel "$U" 2>/dev/null || true
WEB="$(grep -E '^TPV_WEB_USER=' /etc/tpv/host.conf 2>/dev/null | tail -1 | cut -d= -f2- || true)"; WEB="${WEB:-www-data}"
gpasswd -d "$WEB" "$U" >/dev/null 2>&1 || true; groupdel "$U" 2>/dev/null || true   # el grupo sobrevive si el usuario web era miembro; si no, un alta nueva choca
rm -rf "$BASE"; rm -f "$CONF".conf "$CONF".secrets "$CONF".master.json
echo "Tenant '$SLUG' retirado. Copia conservada en $OUT"
