# Facturizate · web comercial (estática)

Landing única `index.html` + `aviso-legal.html`, `privacidad.html`, `cookies.html`, `gracias.html`. CSS en `style.css` (tokens del sistema de diseño), JS mínimo en `app.js` (conmutador de precios, validación, barra CTA móvil), formulario en `contratar.php`. Sin frameworks, sin fuentes ni scripts de terceros, sin cookies. Alexandria autoalojada (`fonts/`, licencia en `fonts/OFL.txt`).

Precios (sin IVA): Esencial 10 €/mes (100 €/año), Profesional 15 € (150 €), Completo 25 € (250 €); anual = 2 meses gratis; módulos extra 5 €/mes. Están en `index.html` (tarjetas con `data-m`/`data-a`, JSON-LD) y en `app.js` (`PRICES`).

## Previsualizar
```
php -S 127.0.0.1:8099 -t C:\Users\Propietario\facturacion\web\facturizate\sitio
```
y abrir http://127.0.0.1:8099/. Sin modo prueba, `contratar.php` llama a `mail()` (en local normalmente falla con 500: es lo esperado, no envía nada). Para probar el formulario sin enviar correo, usa el modo prueba:
```
php -S 127.0.0.1:8099 -t sitio -d auto_prepend_file=sitio/tests/prepend.php
```
El modo prueba (`MODO_PRUEBA`, definido solo en `tests/prepend.php`; por defecto `false` en `contratar.php`) escribe el correo en `tests/mail-prueba.log` y los contadores en `tests/_datos/`. En producción no existe `tests/`, así que nunca se activa.

## Desplegar en Hostinger (hosting compartido, PHP 8)
1. Subir el **contenido** de `sitio/` a `public_html/`, **excepto** `tests/`, `PENDIENTES.md` y `README.md`.
2. Comprobar que existe el buzón/remitente `info@facturizate.com` (constante `REMITENTE` al inicio de `contratar.php`; destinatario en `DESTINO`).
3. `.htaccess` ya bloquea `_datos/` (se crea solo, con permisos 750) y `tests/`.
4. Antes de publicar, resolver `PENDIENTES.md` (quitar noindex y `Disallow: /`).
5. Enviar una solicitud real de prueba y comprobar entrega y spam.

## Pruebas realizadas (local, `bash sitio/tests/test.sh`, PHP 8.5 y `php -S`)
| Prueba | Resultado |
|---|---|
| 15 recursos (5 páginas, css, js, robots, sitemap, logo, favicon, imágenes, fuente) responden 200 | OK |
| Enlaces/recursos internos de todas las páginas, sin roturas | OK |
| `noindex,nofollow` en las 5 páginas; `Disallow: /` en robots.txt | OK |
| `contratar.php`: POST válido (JSON) 200; GET 405 | OK |
| Rechazo 422: sin privacidad, NIF inválido, correo inválido, plan inventado, CRLF en correo | OK |
| Inyección de cabeceras en `empresa` (asunto): se sanea, sin `Bcc` en la cabecera | OK |
| Nombre con tilde (UTF-8) aceptado | OK |
| Honeypot relleno: responde 200 sin registrar correo | OK |
| Sin JS: POST normal redirige 303 a `gracias.html` | OK |
| Límite por IP: 3 correctos y la 4.ª recibe 429 | OK |
| Ningún correo real enviado (todo a `tests/mail-prueba.log`) | OK |
| `php -l contratar.php`, `node --check app.js` | OK |
| `html-validate`: 0 errores estructurales (solo avisos de estilo por `style=""` en línea) | OK |
| Peso (gzip, sin imágenes): HTML 7 KB + CSS 6 KB + JS 3 KB + 2 fuentes 58 KB ≈ 74 KB (< 300 KB) | OK |

No verificado: renderizado en navegador real (responsive, foco, barra móvil, conmutador, fetch del formulario), Lighthouse/axe, entrega real con `mail()` en Hostinger, contraste calculado solo por el sistema de diseño (no re-medido).
