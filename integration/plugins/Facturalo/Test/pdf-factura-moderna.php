<?php
// Prueba de la plantilla de factura con datos SINTETICOS (varios escenarios; un PDF por escenario). Uso:
//   php -d extension=gd -d extension=mbstring Test/pdf-factura-moderna.php <carpeta de rospdf/pdf-php/src> [carpeta de salida]
require __DIR__ . '/../Lib/Pdf/FacturaModerna.php';
use FacturaScripts\Plugins\Facturalo\Lib\Pdf\FacturaModerna as F;

$src = $argv[1] ?? getenv('ROSPDF_SRC');
if (!$src || !is_file($src . '/Cezpdf.php')) { fwrite(STDERR, "falta la ruta de rospdf (src)\n"); exit(2); }
require_once $src . '/Cezpdf.php';
$out = rtrim($argv[2] ?? sys_get_temp_dir(), '/\\');
$fallos = 0;
$ok = function (bool $c, string $m) use (&$fallos) { echo ($c ? 'OK   ' : 'FALLO ') . $m . "\n"; if (!$c) { $fallos++; } };

$ok(abs(F::color('#173D38')[0] - 0x17 / 255) < 1e-9 && F::color('173D38') === F::color('#173D38'), 'color con y sin almohadilla');
$ok(F::color('rojo; x') === F::color(F::COLOR_DEFECTO) && F::color(null) === F::color(F::COLOR_DEFECTO), 'color invalido -> marca por defecto');

$logo = sys_get_temp_dir() . '/fl-logo-sintetico.png';
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(300, 90); imagefill($im, 0, 0, imagecolorallocate($im, 23, 61, 56));
    imagefilledellipse($im, 45, 45, 60, 60, imagecolorallocate($im, 240, 240, 240)); imagepng($im, $logo);
} else { $logo = null; }

$n = fn($v) => number_format($v, 2, ',', '.');
$linea = fn($t, $q, $p, $iva = 21, $dto = 0, $irpf = 0) => ['descripcion' => $t, 'cantidad' => $n($q), 'pvpunitario' => $n($p), 'dtopor' => $dto ? $n($dto) . '%' : '', 'iva' => $n($iva) . '%', 'irpf' => $irpf ? $n($irpf) . '%' : '', 'pvptotal' => $n($q * $p * (1 - $dto / 100))];

function pinta(array $d, array $filas, int $qr = 0): array {
    $pdf = new Cezpdf('a4', 'portrait'); $pdf->tempPath = sys_get_temp_dir();
    $pdf->ezStartPageNumbers(30, 10, 9, 'left', '{PAGENUM} / {TOTALPAGENUM}');
    [$y, $yQr] = F::cabecera($pdf, $d, $qr ? 595.28 * 0 + 130 : 0);
    $pdf->ezSetY($y);
    $cab = ['descripcion' => 'Referencia - Descripción', 'cantidad' => 'Cant.', 'pvpunitario' => 'Precio', 'dtopor' => 'Dto.', 'iva' => 'IVA', 'irpf' => 'IRPF', 'pvptotal' => 'Importe'];
    foreach (['dtopor', 'irpf'] as $k) { if ('' === implode('', array_column($filas, $k))) { unset($cab[$k]); } }
    $an = []; foreach ($cab as $k => $_) { if ('descripcion' !== $k) { $an[$k] = in_array($k, ['pvptotal', 'pvpunitario']) ? 70 : 52; } }
    F::lineas($pdf, $d, $cab, $filas, array_keys($an), $an);
    F::totales($pdf, $d);
    F::pie($pdf, $d, 20);
    return [$pdf, $pdf->ezOutput(), $pdf->y];
}

$base = [
    'color' => '#173D38',
    'emisor' => ['nombre' => 'Empresa Sintetica S.L.', 'cifnif' => 'B00000000', 'logo' => $logo, 'lineas' => ['Calle Ficticia 1', '28000 Madrid (Madrid)', 'facturas@ejemplo.invalid', '600 000 000']],
    'doc' => ['titulo' => 'FACTURA', 'codigo' => 'A2026-000005', 'datos' => ['Fecha de factura' => '14-12-2026', 'Vencimiento' => '13-01-2027', 'Serie' => 'Serie A', 'Divisa' => 'Euros']],
    'cliente' => ['nombre' => 'Cliente de Prueba S.A.', 'cifnif' => 'A00000000', 'lineas' => ['Avenida Inventada 2, 3.º B', '08000, Barcelona (Barcelona), España']],
    'totales' => [['Base imponible', '750,00 EUR'], ['IVA 21,00% s/ 750,00', '157,50 EUR'], ['Retención IRPF 15,00%', '-112,50 EUR']],
    'total' => ['TOTAL', '795,00 EUR'],
    'pago' => 'Transferencia bancaria: ES00 0000 0000 0000 0000 0000',
    'recibos' => null, 'notas' => '', 'textos' => [],
    'pie' => ['Empresa Sintetica S.L.', 'NIF B00000000', 'facturas@ejemplo.invalid', '600 000 000'],
];

$esc = [];
$esc['01-una-linea-retencion'] = [$base, [$linea('Servicios de consultoría', 1, 750, 21, 0, 15)]];
$d = $base; $d['emisor']['logo'] = null;
$esc['02-sin-logo'] = [$d, [$linea('Servicio', 2, 100)]];
$filas = []; for ($i = 1; $i <= 30; $i++) { $filas[] = $linea("Línea $i: descripción de prueba algo larga para comprobar el ajuste del texto en la columna", $i, 12.5); }
$d = $base; $d['recibos'] = ['cab' => ['numero' => 'Recibo', 'bank' => 'Forma de pago', 'importe' => 'Importe', 'vencimiento' => 'Vencimiento', 'estado' => 'Estado'], 'filas' => [['numero' => '1', 'bank' => 'Transferencia', 'importe' => '400,00 EUR', 'vencimiento' => '13-01-2027', 'estado' => 'Pagado'], ['numero' => '2', 'bank' => 'Transferencia', 'importe' => '395,00 EUR', 'vencimiento' => '13-02-2027', 'estado' => 'Pendiente']]];
$d['notas'] = "Pago a 30 días.\nGracias por su confianza.";
$esc['03-treinta-lineas-recibos'] = [$d, $filas];
$d = $base; $d['totales'] = [['Subtotal', '1.000,00 EUR'], ['Descuento global', '10,00%'], ['Base imponible', '900,00 EUR'], ['IVA 21,00% s/ 600,00', '126,00 EUR'], ['Recargo eq. 5,20%', '31,20 EUR'], ['IVA 10,00% s/ 300,00', '30,00 EUR'], ['Suplidos', '25,00 EUR']]; $d['total'] = ['TOTAL', '1.112,20 EUR'];
$esc['04-dos-iva-recargo-descuento'] = [$d, [$linea('Producto A', 6, 100, 21, 10), $linea('Producto B', 3, 100, 10, 0)]];
$d = $base; $d['doc']['titulo'] = 'FACTURA RECTIFICATIVA'; $d['doc']['datos'] += ['Rectifica a' => 'A2026-000001, 01-12-2026', 'Motivo' => 'Error en el importe facturado']; $d['cliente']['lineas'] = [];
$esc['05-rectificativa-sin-direccion'] = [$d, [$linea('Abono parcial', -1, 100)]];
$esc['06-con-hueco-qr'] = [$base, [$linea('Servicio con QR', 1, 100)], 1];

foreach ($esc as $nombre => $e) {
    [$pdf, $pdfOut, $yFin] = pinta($e[0], $e[1], $e[2] ?? 0);
    $ok(str_starts_with($pdfOut, '%PDF'), "$nombre: PDF generado, " . $pdf->ezPageCount . ' pagina(s)');
    file_put_contents("$out/$nombre.pdf", $pdfOut);
}
$ok((pinta($esc['03-treinta-lineas-recibos'][0], $esc['03-treinta-lineas-recibos'][1])[0])->ezPageCount >= 2, '30 lineas: pasa a otra pagina');
exit($fallos ? 1 : 0);
