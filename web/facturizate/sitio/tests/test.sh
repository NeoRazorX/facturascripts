#!/usr/bin/env bash
# Pruebas locales. Uso: bash sitio/tests/test.sh  (desde web/facturizate)
# Arranca php -S con el modo prueba (SIN envio de correo real) y comprueba paginas, enlaces y contratar.php.
cd "$(dirname "$0")/.." || exit 1
S=$(pwd); PORT=8099; U=http://127.0.0.1:$PORT; FAIL=0
rm -rf tests/_datos tests/mail-prueba.log
php -S 127.0.0.1:$PORT -t "$S" -d auto_prepend_file="$S/tests/prepend.php" >/dev/null 2>&1 &
PID=$!; sleep 1.5
t(){ if [ "$2" = "$3" ]; then echo "OK   $1"; else echo "FALLO $1 (esperado $3, obtenido $2)"; FAIL=1; fi; }
code(){ curl -s -o /dev/null -w '%{http_code}' "$@"; }
for p in "" index.html aviso-legal.html privacidad.html cookies.html gracias.html style.css app.js robots.txt sitemap.xml logo.svg favicon.ico img/horizontal-logo.png img/icon.png fonts/alexandria-latin-wght-normal.woff2; do t "GET /$p" "$(code $U/$p)" 200; done
# enlaces internos (href/src locales) de todas las paginas
for f in *.html; do
  grep -oE '(href|src)="[^"#:]+"' "$f" | sed -E 's/^[a-z]+="//;s/"$//;s/\?.*//' | sort -u | while read -r l; do
    [ -e "$l" ] || { echo "FALLO enlace roto en $f: $l"; echo x >> tests/.rotos; }; done
done
[ -e tests/.rotos ] && { FAIL=1; rm tests/.rotos; } || echo "OK   enlaces internos sin roturas"
for f in *.html; do if [ "$f" = gracias.html ]; then grep -q 'name="robots" content="noindex,nofollow"' "$f" && echo "OK   noindex en $f" || { echo "FALLO: gracias.html debe llevar noindex"; FAIL=1; }; else grep -q 'name="robots"' "$f" && { echo "FALLO: $f no debe llevar meta robots (indexable)"; FAIL=1; } || echo "OK   indexable $f"; fi; done
J='-H Accept:application/json'
V=(--data-urlencode nombre="Ana Perez" --data-urlencode empresa="Mi Empresa SL" --data-urlencode nif=B19918630 --data-urlencode email=ana@example.com --data-urlencode telefono="600 123 456" --data-urlencode plan=profesional --data-urlencode periodo=anual --data-urlencode "modulos[]=sepa" --data-urlencode "modulos[]=cobros" --data-urlencode mensaje="Hola" --data-urlencode privacidad=1)
t "POST valido (JSON)" "$(code $J "${V[@]}" $U/contratar.php)" 200
t "GET contratar.php = 405" "$(code $U/contratar.php)" 405
t "sin privacidad = 422" "$(code $J "${V[@]/privacidad=1/privacidad=0}" $U/contratar.php)" 422
t "NIF malo = 422" "$(code $J "${V[@]/nif=B19918630/nif=12345678A}" $U/contratar.php)" 422
t "email malo = 422" "$(code $J "${V[@]/ana@example.com/no-es-email}" $U/contratar.php)" 422
t "plan inventado = 422" "$(code $J "${V[@]/plan=profesional/plan=hack}" $U/contratar.php)" 422
t "inyeccion de cabeceras en email = 422" "$(code $J "${V[@]}" -d 'email=a@b.com%0D%0ABcc:%20x@y.com' $U/contratar.php)" 422
# inyeccion en empresa (va al asunto): se sanea y no crea cabecera
code $J "${V[@]}" -d 'empresa=Acme%0D%0ABcc:%20evil@x.com' $U/contratar.php >/dev/null
t "nombre con tilde UTF-8 = 200" "$(code $J "${V[@]}" -d 'nombre=Ana+P%C3%A9rez' $U/contratar.php)" 200
grep -q '^Bcc:' tests/mail-prueba.log && { echo "FALLO inyeccion Bcc en log"; FAIL=1; } || echo "OK   sin cabecera Bcc inyectada"
rm -rf tests/_datos
t "honeypot = 200 sin enviar" "$(code $J "${V[@]}" -d web_url=spam $U/contratar.php)" 200
n1=$(grep -c '^=== ' tests/mail-prueba.log);
t "sin JS: POST normal redirige (303)" "$(code "${V[@]}" $U/contratar.php)" 303
rm -rf tests/_datos
r=""; for i in 1 2 3 4; do r="$r $(code $J "${V[@]}" $U/contratar.php)"; done
t "limite por IP (3x200 y luego 429)" "$r" " 200 200 200 429"
echo "Correos de prueba registrados: $(grep -c '^=== ' tests/mail-prueba.log) (ninguno enviado de verdad)"
kill $PID 2>/dev/null; rm -rf tests/_datos
[ $FAIL = 0 ] && echo "TODO OK" || echo "HAY FALLOS"; exit $FAIL
