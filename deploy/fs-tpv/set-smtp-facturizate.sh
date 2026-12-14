#!/usr/bin/env bash
# Configura el correo saliente info@facturizate.com (SMTP de Hostinger) en los tenants de FS.
# La contrasena se teclea AQUI (entrada oculta): no va en argumentos, ni en el historial, ni en el chat.
# Uso (en rt-tpv-prod-01, como ploi):  bash set-smtp-facturizate.sh [slug ...]   (sin slugs: todos los de /srv/fs/*)
# Prueba de envio opcional:            TEST_TO=tu@correo.com bash set-smtp-facturizate.sh teleco-test
set -euo pipefail

CUENTA=info@facturizate.com
[ $# -gt 0 ] && SLUGS=("$@") || SLUGS=($(ls /srv/fs 2>/dev/null))
[ ${#SLUGS[@]} -gt 0 ] || { echo "No hay tenants en /srv/fs"; exit 1; }

read -rsp "Contrasena de $CUENTA (no se muestra): " SMTP_PASS </dev/tty; echo
[ ${#SMTP_PASS} -ge 8 ] || { echo "Contrasena demasiado corta; abortado."; exit 1; }
export SMTP_PASS CUENTA TEST_TO="${TEST_TO:-}"

PHP=$(mktemp /tmp/smtp-XXXX.php); trap 'rm -f "$PHP"; unset SMTP_PASS' EXIT
cat > "$PHP" <<'PHPEOF'
<?php
use FacturaScripts\Core\Kernel;
use FacturaScripts\Core\Plugins;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Lib\Email\NewMail;
chdir($argv[1]); define('FS_FOLDER', getcwd());
require FS_FOLDER . '/vendor/autoload.php';
require FS_FOLDER . '/config.php';
date_default_timezone_set(Tools::config('timezone', 'Europe/Madrid'));
Kernel::init(); Plugins::init();
$c = getenv('CUENTA');
foreach (['mailer' => 'smtp', 'host' => 'smtp.hostinger.com', 'port' => 465, 'enc' => 'ssl', 'email' => $c, 'user' => $c, 'password' => getenv('SMTP_PASS'), 'lowsecure' => false] as $k => $v) {
    Tools::settingsSet('email', $k, $v);
}
echo Tools::settingsSave() ? "  ajustes guardados\n" : "  ERROR al guardar\n";
if (getenv('TEST_TO')) {
    $m = NewMail::create();
    $m->to(getenv('TEST_TO'))->subject('Prueba de correo de Facturizate')->body('Si lees esto, el correo saliente de info@facturizate.com funciona.');
    echo $m->send() ? "  prueba enviada a " . getenv('TEST_TO') . "\n" : "  FALLO el envio de prueba\n";
}
PHPEOF

for s in "${SLUGS[@]}"; do
  d=/srv/fs/$s/current
  [ -d "$d" ] || { echo "== $s: no existe $d (omitido)"; continue; }
  echo "== $s"
  # La cache de Twig (envio de prueba) solo la puede escribir el usuario del tenant: se ejecuta como el dueno de MyFiles.
  dueno=$(stat -c %U "$d/MyFiles/" 2>/dev/null || id -un)
  if [ -n "${TEST_TO}" ] && [ "$dueno" != "$(id -un)" ]; then
    chmod 644 "$PHP"
    sudo -n --preserve-env=SMTP_PASS,CUENTA,TEST_TO -u "$dueno" php "$PHP" "$d" 2>&1 | grep -v "PHP Warning" | cut -c1-300
  else
    php "$PHP" "$d" 2>&1 | grep -v "PHP Warning" | cut -c1-300
  fi
done
echo "Hecho. Para probar un tenant: TEST_TO=tu@correo.com bash $0 <slug>  (o desde el panel: Administrador > Email > Probar)"
