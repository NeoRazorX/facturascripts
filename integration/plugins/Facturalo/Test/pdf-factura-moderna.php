<?php
// Prueba de la plantilla de factura con datos SINTETICOS. Uso:
//   php -d extension=gd -d extension=mbstring Test/pdf-factura-moderna.php <carpeta de rospdf/pdf-php/src> [salida.pdf]
require __DIR__ . '/../Lib/Pdf/FacturaModerna.php';
use FacturaScripts\Plugins\Facturalo\Lib\Pdf\FacturaModerna as F;

$src = $argv[1] ?? getenv('ROSPDF_SRC');
if (!$src || !is_file($src . '/Cezpdf.php')) { fwrite(STDERR, "falta la ruta de rospdf (src)\n"); exit(2); }
require_once $src . '/Cezpdf.php';
$fallos = 0;
$ok = function (bool $c, string $m) use (&$fallos) { echo ($c ? 'OK   ' : 'FALLO ') . $m . "\n"; if (!$c) { $fallos++; } };

// color: valido, sin almohadilla, invalido
$ok(abs(F::color('#173D38')[0] - 0x17 / 255) < 1e-9, 'color #173D38');
$ok(F::color('173D38') === F::color('#173D38'), 'color sin almohadilla');
$ok(F::color('rojo; x') === F::color(F::COLOR_DEFECTO) && F::color(null) === F::color(F::COLOR_DEFECTO), 'color invalido -> marca por defecto');

// logo sintetico
$logo = sys_get_temp_dir() . '/fl-logo-sintetico.png';
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(300, 90); imagefill($im, 0, 0, imagecolorallocate($im, 23, 61, 56));
    imagefilledellipse($im, 45, 45, 60, 60, imagecolorallocate($im, 240, 240, 240)); imagepng($im, $logo);
} else { $logo = null; }

$lineas = [];
foreach (['Servicio de consultoria (hora)' => [10, 60], 'Mantenimiento mensual del sistema' => [1, 120.5], 'Descripcion larga de prueba para comprobar que el texto se ajusta al ancho de la columna y no se sale del papel ni pisa los importes' => [3, 33.33]] as $t => [$q, $p]) {
    $lineas[] = ['descripcion' => $t, 'cantidad' => number_format($q, 2, ',', '.'), 'pvpunitario' => number_format($p, 2, ',', '.'), 'iva' => '21,00%', 'pvptotal' => number_format($q * $p, 2, ',', '.')];
}
$d = [
    'color' => '#173D38',
    'emisor' => ['nombre' => 'Empresa Sintetica S.L.', 'cifnif' => 'B00000000', 'logo' => $logo,
        'lineas' => ['Calle Ficticia 1, 28000 Madrid (Madrid)', 'facturas@ejemplo.invalid', '600 000 000']],
    'doc' => ['titulo' => 'FACTURA', 'codigo' => 'FAC2026A-0001', 'fechas' => ['Fecha de factura' => '14-12-2026', 'Vencimiento' => '13-01-2027']],
    'cliente' => ['nombre' => 'Cliente de Prueba S.A.', 'cifnif' => 'A00000000', 'lineas' => ['Avenida Inventada 2', '08000, Barcelona (Barcelona), España']],
    'totales' => [['Base imponible', '1.234,56 €'], ['IVA 21%', '259,26 €'], ['Retención IRPF 15%', '-185,18 €']],
    'total' => ['TOTAL', '1.308,64 €'],
    'pago' => 'Transferencia bancaria: ES00 0000 0000 0000 0000 0000',
    'notas' => 'Factura de ejemplo con datos ficticios.',
    'pie' => ['Empresa Sintetica S.L.', 'NIF B00000000', 'facturas@ejemplo.invalid', '600 000 000'],
];

$pdf = new Cezpdf('a4', 'portrait');
$pdf->tempPath = sys_get_temp_dir();
[$y, $yQr] = F::cabecera($pdf, $d);
$ok($y < $pdf->ez['pageHeight'] - 100 && $y > 300, 'la cabecera deja sitio a la tabla (y=' . round($y) . ')');
$pdf->ezSetY($y);
F::lineas($pdf, $d, ['descripcion' => 'Descripción', 'cantidad' => 'Cant.', 'pvpunitario' => 'Precio', 'iva' => 'IVA', 'pvptotal' => 'Importe'], $lineas, ['cantidad', 'pvpunitario', 'iva', 'pvptotal']);
F::totales($pdf, $d);
F::pie($pdf, $d, 10);
$out = $pdf->ezOutput();
$ok(str_starts_with($out, '%PDF') && strlen($out) > 2000, 'PDF generado (' . strlen($out) . ' bytes)');
$dest = $argv[2] ?? sys_get_temp_dir() . '/factura-moderna-sintetica.pdf';
file_put_contents($dest, $out);
echo "PDF: $dest\n";

// con QR reservado y sin logo: no debe fallar
$d['emisor']['logo'] = null;
$pdf2 = new Cezpdf('a4', 'portrait'); $pdf2->tempPath = sys_get_temp_dir();
[$y2, $yQr2] = F::cabecera($pdf2, $d, 110);
$ok($y2 > 300 && $yQr2 > $y2, 'cabecera con hueco para QR y sin logo');

// muchas lineas: pagina nueva, y los totales no se parten
$pdf3 = new Cezpdf('a4', 'portrait'); $pdf3->tempPath = sys_get_temp_dir();
[$y3] = F::cabecera($pdf3, $d); $pdf3->ezSetY($y3);
F::lineas($pdf3, $d, ['descripcion' => 'D', 'cantidad' => 'C', 'pvpunitario' => 'P', 'iva' => 'I', 'pvptotal' => 'T'], array_merge(...array_fill(0, 12, $lineas)), ['cantidad', 'pvpunitario', 'iva', 'pvptotal']);
F::totales($pdf3, $d); F::pie($pdf3, $d, 10);
$ok($pdf3->ezPageCount >= 2 && str_starts_with($pdf3->ezOutput(), '%PDF'), 'factura larga: ' . $pdf3->ezPageCount . ' paginas');
exit($fallos ? 1 : 0);
