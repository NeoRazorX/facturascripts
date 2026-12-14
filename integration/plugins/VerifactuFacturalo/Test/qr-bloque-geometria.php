<?php
if (!function_exists('mb_strlen')) { function mb_strlen($s) { return strlen($s); } function mb_str_split($s) { return str_split($s); } }
// Prueba de geometria del bloque QR: extrae las funciones REALES de PDFDocument.php y las ejecuta con un PDF espia.
$src = file_get_contents(__DIR__ . '/../../../../Core/Lib/PDF/PDFDocument.php');
$i = strpos($src, '    protected function renderQRimage(');
if (false === $i) { fwrite(STDERR, "no se encuentra renderQRimage\n"); exit(2); }
$cuerpo = rtrim(substr($src, $i));
$cuerpo = substr($cuerpo, 0, -1); // quita el } de cierre de la clase original
eval('class Harness { const FONT_SIZE = 9; public $pdf; ' . str_replace('catch (Exception $e)', 'catch (\Exception $e)', $cuerpo) . ' }');

final class Espia
{
    public array $ez = ['pageWidth' => 595.28, 'pageHeight' => 841.89, 'leftMargin' => 28.0, 'rightMargin' => 28.0];
    public float $y = 700.0;
    public array $textos = [];
    public array $imagenes = [];
    public function getTextWidth($size, $text) { return mb_strlen($text) * $size * 0.52; } // Helvetica ~0,52 em de media
    public function addText($x, $y, $size, $text, $angle = 0, $just = 'left') { $this->textos[] = ['x' => $x, 'y' => $y, 'size' => $size, 'text' => $text]; }
    public function addPngFromFile($f, $x, $y, $w, $h) { $this->imagenes[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h]; }
    public function addJpegFromFile($f, $x, $y, $w, $h) { $this->imagenes[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h]; }
}

$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==';
$fallos = 0;
$ok = function (bool $c, string $m) use (&$fallos) { echo ($c ? 'OK   ' : 'FALLO ') . $m . "\n"; if (!$c) { $fallos++; } };

$casos = [
    'factura de pruebas' => ['VERI*FACTU (PRUEBAS)', 'Factura verificable en la sede electrónica de la AEAT'],
    'factura real' => ['VERI*FACTU', 'Factura verificable en la sede electrónica de la AEAT'],
    'sin leyendas' => [null, null],
];
foreach ($casos as $nombre => [$titulo, $sub]) {
    echo "== $nombre\n";
    $h = new Harness();
    $h->pdf = new Espia();
    $pageW = 595.28 - 28 - 28; $left = $pageW * 0.77; $right = $pageW * 0.23;
    $startY = 700.0;
    $h->pdf->y = 640.0; // el cursor ya esta por debajo del bloque izquierdo corto
    $m = new ReflectionMethod($h, 'renderQRimage'); 
    $m->invoke($h, $png, $titulo, $sub, 28.0, $startY, $left, $right);
    $e = $h->pdf;
    $ok(1 === count($e->imagenes), 'se dibuja el QR una vez');
    $q = $e->imagenes[0];
    $qrTop = $q['y'] + $q['h']; $qrBottom = $q['y']; $qrL = $q['x']; $qrR = $q['x'] + $q['w'];
    $ok(abs($q['w'] - 110) < 0.01 && abs($q['h'] - 110) < 0.01, 'tamano 110 pt (3,9 cm)');
    $ok($qrR <= 595.28 - 28 + 0.5, 'el QR cabe dentro del margen derecho');
    foreach ($e->textos as $t) {
        $asc = $t['size'] * 0.75; $desc = $t['size'] * 0.25;           // caja aproximada del texto
        $tTop = $t['y'] + $asc; $tBot = $t['y'] - $desc;
        $anchoT = mb_strlen($t['text']) * $t['size'] * 0.52; $cx = $t['x'];
        $solapaH = ($cx + $anchoT / 2 > $qrL) && ($cx - $anchoT / 2 < $qrR);
        $solapaV = ($tTop > $qrBottom) && ($tBot < $qrTop);
        $ok(!($solapaH && $solapaV), 'texto «' . $t['text'] . '» NO toca el QR');
        $ok($cx + $anchoT / 2 <= 595.28 - 28 + 1, 'texto «' . $t['text'] . '» dentro de la pagina');
        // zona de silencio: al menos 4 pt de aire entre el texto y la imagen
        $aire = $tBot >= $qrTop ? $tBot - $qrTop : ($tTop <= $qrBottom ? $qrBottom - $tTop : -1);
        $ok($aire >= 4, 'texto «' . $t['text'] . '» con aire >= 4 pt (' . round($aire, 1) . ')');
    }
    $minTexto = $qrBottom; foreach ($e->textos as $t) { $minTexto = min($minTexto, $t['y'] - $t['size'] * 0.25); }
    $ok($e->y <= $minTexto - 5, 'cursor del PDF por debajo de TODO el bloque (' . round($e->y, 1) . ' <= ' . round($minTexto - 5, 1) . ')');
}
echo $fallos ? "HAY FALLOS\n" : "TODO OK\n";
exit($fallos ? 1 : 0);
