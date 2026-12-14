#!/usr/bin/env bash
# Crea un tenant de PRUEBA en <slug>.facturizate.com (vhost + BD + FS + certificado) con los wrappers ya instalados en rt-tpv-prod-01.
# Uso (root):  sudo bash crear-tenant-prueba-facturizate.sh [slug]      (por defecto: prueba-fz)
# Requisitos: DNS *.facturizate.com -> esta IP (ya creado) y release /home/ploi/fs-releases/fs-v2026.72-plug10.tar.gz(+.sha256).
set -Eeuo pipefail
[ "$(id -u)" -eq 0 ] || { echo "Ejecutalo con sudo."; exit 1; }
SLUG="${1:-prueba-fz}"; HOST="$SLUG.facturizate.com"; TAG="${RELEASE_TAG:-fs-v2026.72-plug10}"
ART="/home/ploi/fs-releases/$TAG.tar.gz"; S=/usr/local/sbin
[ -f "$ART" ] || { echo "Falta $ART"; exit 1; }
echo "DNS $HOST -> $(getent hosts "$HOST" | awk '{print $1}')  (debe ser $(curl -s -4 ifconfig.me))"
export FS_ADMIN_EMAIL="${FS_ADMIN_EMAIL:-info@facturizate.com}"
"$S/fs-provision-tenant" "$SLUG" "$HOST" "$ART"
"$S/fs-bootstrap-tenant" "$SLUG"
echo "--- comprobacion"
curl -s -o /dev/null -w "HTTPS $HOST -> %{http_code}\n" --max-time 20 "https://$HOST/login"
certbot certificates --cert-name "fs-$SLUG" 2>/dev/null | grep -E "Domains|Expiry" || echo "sin certificado fs-$SLUG"
echo "Credenciales de admin en /etc/fs/tenants/$SLUG.secrets (root). Borrado: ver README."
