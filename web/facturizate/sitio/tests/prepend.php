<?php
// SOLO PRUEBAS LOCALES: php -S 127.0.0.1:8099 -t sitio -d auto_prepend_file=sitio/tests/prepend.php
// Activa el modo prueba de contratar.php (no envia correo: escribe tests/mail-prueba.log).
define('MODO_PRUEBA', true);
define('DIR_DATOS', __DIR__ . '/_datos');
