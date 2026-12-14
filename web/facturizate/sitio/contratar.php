<?php
declare(strict_types=1);

/* Facturizate · solicitud de contratacion. Hosting compartido (PHP 8, mail()). Sin dependencias. */
const DESTINO   = 'info@telecoasesores.com';   // destinatario de las solicitudes
const REMITENTE = 'info@facturizate.com';      // From (debe ser un buzon/dominio del hosting)
const LIMITE_N  = 3;                           // max. solicitudes por IP...
const LIMITE_S  = 600;                         // ...en esta ventana (segundos)
// MODO PRUEBA: en produccion NO se define nada y queda desactivado (se envia con mail()).
// Para activarlo en local: definir MODO_PRUEBA=true y DIR_DATOS antes de este fichero
// (php -S ... -d auto_prepend_file=tests/prepend.php). En ese modo NO se envia correo:
// se escribe en tests/mail-prueba.log (carpeta tests/ no se sube ni se sirve).
defined('MODO_PRUEBA') || define('MODO_PRUEBA', false);
defined('DIR_DATOS') || define('DIR_DATOS', __DIR__ . '/_datos');   // contadores de limite (protegido por .htaccess)

const PLANES  = ['esencial' => 'Esencial', 'profesional' => 'Profesional', 'completo' => 'Completo'];
const PERIODO = ['mensual' => 'mensual', 'anual' => 'anual (2 meses gratis)'];
const MODULOS = ['impagos' => 'Impagos', 'sepa' => 'SEPA', 'cobros' => 'Cobros', 'trimestral' => 'Trimestral',
                 'presupuestos' => 'Aceptación de presupuestos', 'anticipos' => 'Anticipos', 'recurrentes' => 'Facturas recurrentes'];

$json = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

function responder(bool $json, int $codigo, array $datos): never
{
    if ($json) {
        http_response_code($codigo);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    } elseif (!empty($datos['ok'])) {
        header('Location: gracias.html', true, 303);
    } else {
        http_response_code($codigo);
        header('Content-Type: text/html; charset=utf-8');
        $items = $datos['errors'] ?? [];
        $items[] = $datos['error'] ?? '';
        $li = '';
        foreach (array_filter($items) as $m) { $li .= '<li>' . htmlspecialchars($m, ENT_QUOTES, 'UTF-8') . '</li>'; }
        echo '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>No se ha podido enviar · Facturizate</title>'
           . '<body style="font:16px/1.6 system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem"><h1>No se ha podido enviar la solicitud</h1><ul>' . $li . '</ul>'
           . '<p><a href="index.html#contratar">Volver al formulario</a> o escribe a <a href="mailto:' . DESTINO . '">' . DESTINO . '</a>.</p></body></html>';
    }
    exit;
}

function limpiar(mixed $v, int $max): string
{   // texto de una linea: sin control chars ni saltos (evita inyeccion de cabeceras)
    $v = is_string($v) ? $v : '';
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '';
    $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
    return strlen($v) > $max ? rtrim(substr($v, 0, $max)) : $v;
}

function nif_valido(string $v): bool
{
    $v = strtoupper(preg_replace('/[\s-]/', '', $v) ?? '');
    $L = 'TRWAGMYFPDXBNJZSQVHLCKE';
    if (preg_match('/^(\d{8})([A-Z])$/', $v, $m)) { return $L[(int)$m[1] % 23] === $m[2]; }
    if (preg_match('/^([XYZ])(\d{7})([A-Z])$/', $v, $m)) { return $L[(int)(strpos('XYZ', $m[1]) . $m[2]) % 23] === $m[3]; }
    return (bool)preg_match('/^[ABCDEFGHJNPQRSUVW]\d{7}[0-9A-J]$/', $v);   // CIF: solo formato
}

function ip_cliente(): string
{   // REMOTE_ADDR: no se confia en X-Forwarded-For (falsificable)
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : 'desconocida';
}

function limite_superado(string $ip): bool
{   // contador por IP (hash) en fichero; shortcut: sin BD, suficiente para trafico bajo
    if (!is_dir(DIR_DATOS) && !@mkdir(DIR_DATOS, 0750, true)) { return false; }
    @file_put_contents(DIR_DATOS . '/.htaccess', "Require all denied\n", LOCK_EX);
    $f = DIR_DATOS . '/rl-' . hash('sha256', $ip) . '.json';
    $ahora = time();
    $h = @fopen($f, 'c+');
    if (!$h) { return false; }
    flock($h, LOCK_EX);
    $t = json_decode(stream_get_contents($h) ?: '[]', true);
    $t = array_values(array_filter(is_array($t) ? $t : [], fn($x) => is_int($x) && $x > $ahora - LIMITE_S));
    $sup = count($t) >= LIMITE_N;
    if (!$sup) { $t[] = $ahora; }
    ftruncate($h, 0); rewind($h); fwrite($h, json_encode($t));
    flock($h, LOCK_UN); fclose($h);
    return $sup;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    responder($json, 405, ['ok' => false, 'error' => 'Método no permitido.']);
}

// Honeypot: un bot lo rellena; respondemos "ok" sin enviar nada.
if (trim((string)($_POST['web_url'] ?? '')) !== '') {
    responder($json, 200, ['ok' => true]);
}

$d = [
    'nombre'   => limpiar($_POST['nombre'] ?? '', 120),
    'empresa'  => limpiar($_POST['empresa'] ?? '', 120),
    'nif'      => strtoupper(preg_replace('/[\s-]/', '', limpiar($_POST['nif'] ?? '', 12)) ?? ''),
    'email'    => limpiar($_POST['email'] ?? '', 160),
    'telefono' => limpiar($_POST['telefono'] ?? '', 25),
    'plan'     => limpiar($_POST['plan'] ?? '', 20),
    'periodo'  => limpiar($_POST['periodo'] ?? '', 20),
];
$mensaje = is_string($_POST['mensaje'] ?? null) ? $_POST['mensaje'] : '';
$mensaje = trim(str_replace(["\r\n", "\r"], "\n", preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $mensaje) ?? ''));
$mensaje = strlen($mensaje) > 2000 ? substr($mensaje, 0, 2000) : $mensaje;

$err = [];
if (strlen($d['nombre']) < 2) { $err['nombre'] = 'Escribe tu nombre y apellidos.'; }
if (strlen($d['empresa']) < 2) { $err['empresa'] = 'Escribe el nombre de tu empresa o nombre comercial.'; }
if (!nif_valido($d['nif'])) { $err['nif'] = 'Revisa el NIF/CIF: el formato no es válido.'; }
if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) { $err['email'] = 'Escribe un correo válido.'; }
if ($d['telefono'] !== '' && (strlen(preg_replace('/\D/', '', $d['telefono'])) < 6 || !preg_match('/^[+\d][\d\s().-]*$/', $d['telefono']))) { $err['telefono'] = 'Revisa el teléfono o déjalo en blanco.'; }
if (!isset(PLANES[$d['plan']])) { $err['plan'] = 'Elige un plan válido.'; }
if (!isset(PERIODO[$d['periodo']])) { $err['periodo'] = 'Elige mensual o anual.'; }
if (($_POST['privacidad'] ?? '') !== '1') { $err['privacidad'] = 'Debes aceptar la política de privacidad.'; }

$mods = [];
if ($d['plan'] === 'esencial' || $d['plan'] === 'profesional') {   // Completo ya los incluye todos
    $sel = is_array($_POST['modulos'] ?? null) ? $_POST['modulos'] : [];
    foreach ($sel as $m) { if (is_string($m) && isset(MODULOS[$m])) { $mods[$m] = MODULOS[$m]; } }
}

if ($err) {
    responder($json, 422, ['ok' => false, 'errors' => $err, 'error' => 'Revisa los campos marcados.']);
}

$ip = ip_cliente();
if (limite_superado($ip)) {
    header('Retry-After: ' . LIMITE_S);
    responder($json, 429, ['ok' => false, 'error' => 'Demasiadas solicitudes seguidas. Inténtalo en unos minutos o escribe a ' . DESTINO . '.']);
}

$asunto = 'Nueva solicitud Facturizate · ' . PLANES[$d['plan']] . ' · ' . $d['empresa'];
$cuerpo = implode("\n", [
    'Nueva solicitud de alta en Facturizate',
    'Fecha: ' . date('Y-m-d H:i:s T'),
    'Nombre: ' . $d['nombre'],
    'Empresa: ' . $d['empresa'],
    'NIF/CIF: ' . $d['nif'],
    'Correo: ' . $d['email'],
    'Teléfono: ' . ($d['telefono'] ?: '(no indicado)'),
    'Plan: ' . PLANES[$d['plan']] . ', facturación ' . PERIODO[$d['periodo']],
    'Módulos: ' . ($mods ? implode(', ', $mods) : ($d['plan'] === 'completo' ? 'todos (incluidos en Completo)' : '(ninguno)')),
    'Mensaje: ' . ($mensaje !== '' ? "\n" . $mensaje : '(sin mensaje)'),
    'Privacidad aceptada: sí',
    'IP: ' . $ip,
]) . "\n";

$cabeceras = [
    'From' => REMITENTE,
    'Reply-To' => $d['email'],   // ya validado y sin CR/LF
    'MIME-Version' => '1.0',
    'Content-Type' => 'text/plain; charset=UTF-8',
    'Content-Transfer-Encoding' => '8bit',
    'X-Mailer' => 'facturizate-contratar',
];
$asuntoCod = '=?UTF-8?B?' . base64_encode($asunto) . '?=';

if (MODO_PRUEBA) {
    $ok = false !== file_put_contents(__DIR__ . '/tests/mail-prueba.log',
        "=== " . date('c') . "\nTo: " . DESTINO . "\n" . implode("\n", array_map(fn($k, $v) => "$k: $v", array_keys($cabeceras), $cabeceras))
        . "\nSubject: $asunto\n\n$cuerpo\n", FILE_APPEND | LOCK_EX);
} else {
    $ok = mail(DESTINO, $asuntoCod, $cuerpo, $cabeceras);
}

if (!$ok) {
    responder($json, 500, ['ok' => false, 'error' => 'No hemos podido enviarla. Inténtalo de nuevo o escribe a ' . DESTINO . '.']);
}
responder($json, 200, ['ok' => true]);
