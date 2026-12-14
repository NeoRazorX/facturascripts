<?php
// Plantilla de factura de Facturizate: dibujo puro sobre Cezpdf (sin base de datos) para poder probarlo con datos sinteticos.
namespace FacturaScripts\Plugins\Facturalo\Lib\Pdf;

final class FacturaModerna
{
    const COLOR_DEFECTO = '#173D38';
    const GRIS = [0.35, 0.35, 0.35];

    /** '#RRGGBB' -> [r,g,b] de 0 a 1; si no es valido, el color de marca por defecto. */
    public static function color(?string $hex): array
    {
        if (!preg_match('/^#?([0-9a-f]{6})$/i', trim((string)$hex), $m)) {
            $m = [1 => ltrim(self::COLOR_DEFECTO, '#')];
        }
        return array_map(fn($c) => hexdec($c) / 255, str_split($m[1], 2));
    }

    /**
     * Cabecera: logo y datos del emisor, banda FACTURA + numero, «Facturar a» y fechas.
     * $d: emisor{nombre,cifnif,lineas[],logo}, doc{titulo,codigo,fechas[etiqueta=>valor]}, cliente{nombre,cifnif,lineas[]}, color.
     * $bloqueDcha = ancho que se reserva a la derecha (QR VERI*FACTU).
     * Devuelve [Y inferior ocupada, Y donde puede empezar el QR].
     */
    public static function cabecera($pdf, array $d, float $bloqueDcha = 0): array
    {
        $c = self::color($d['color'] ?? null);
        $l = $pdf->ez['leftMargin'];
        $r = $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'];
        $w = $r - $l;
        $top = $pdf->ez['pageHeight'] - $pdf->ez['topMargin'];

        // emisor a la derecha
        $y = $top - 8;
        $pdf->setColor(...$c);
        $pdf->addText($r - $pdf->getTextWidth(11, '<b>' . $d['emisor']['nombre'] . '</b>'), $y, 11, '<b>' . $d['emisor']['nombre'] . '</b>');
        $pdf->setColor(...self::GRIS);
        $filas = array_filter(array_merge(empty($d['emisor']['cifnif']) ? [] : ['NIF ' . $d['emisor']['cifnif']], $d['emisor']['lineas']), 'strlen');
        foreach ($filas as $t) {
            $y -= 11;
            $pdf->addText($r - $pdf->getTextWidth(8.5, $t), $y, 8.5, $t);
        }

        // logo a la izquierda (o el nombre si no hay)
        $alto = 0;
        if (!empty($d['emisor']['logo']) && function_exists('imagecreatefromstring') && is_file($d['emisor']['logo'])) {
            [$iw, $ih] = getimagesize($d['emisor']['logo']) ?: [0, 0];
            if ($iw > 0 && $ih > 0) {
                $esc = min(170 / $iw, 60 / $ih);
                $alto = $ih * $esc;
                $fn = ['png' => 'addPngFromFile', 'jpg' => 'addJpegFromFile', 'jpeg' => 'addJpegFromFile', 'gif' => 'addGifFromFile'][strtolower(pathinfo($d['emisor']['logo'], PATHINFO_EXTENSION))] ?? null;
                if ($fn) {
                    $pdf->{$fn}($d['emisor']['logo'], $l, $top - $alto, $iw * $esc, $alto);
                } else {
                    $alto = 0;
                }
            }
        }
        if (0 == $alto) {
            $pdf->setColor(...$c);
            $pdf->addText($l, $top - 22, 20, '<b>' . $d['emisor']['nombre'] . '</b>');
            $alto = 24;
        }
        $y = min($y, $top - $alto) - 18;

        // banda de marca: FACTURA + numero
        $pdf->setColor(...$c);
        $pdf->filledRectangle($l, $y - 24, $w, 28);
        $pdf->setColor(1, 1, 1);
        $pdf->addText($l + 12, $y - 16, 15, '<b>' . $d['doc']['titulo'] . '</b>');
        $num = 'N.º ' . $d['doc']['codigo'];
        $pdf->addText($r - 12 - $pdf->getTextWidth(12, '<b>' . $num . '</b>'), $y - 15, 12, '<b>' . $num . '</b>');
        $y -= 44;

        // «Facturar a» (izquierda) y fechas (centro); a la derecha queda libre el hueco del QR
        $anchoUtil = $w - $bloqueDcha;
        $x2 = $l + $anchoUtil * ($bloqueDcha > 0 ? 0.55 : 0.58);
        $y1 = $y;
        $pdf->setColor(...$c);
        $pdf->addText($l, $y1, 8.5, '<b>FACTURAR A</b>');
        $pdf->setColor(0.1, 0.1, 0.1);
        $y1 -= 14;
        $pdf->addText($l, $y1, 10.5, '<b>' . $d['cliente']['nombre'] . '</b>');
        foreach (array_filter(array_merge(empty($d['cliente']['cifnif']) ? [] : ['NIF ' . $d['cliente']['cifnif']], $d['cliente']['lineas']), 'strlen') as $t) {
            $y1 -= 12;
            $pdf->setColor(...self::GRIS);
            $pdf->addText($l, $y1, 9, $t);
        }
        $y2 = $y;
        foreach ($d['doc']['fechas'] as $etq => $val) {
            $pdf->setColor(...$c);
            $pdf->addText($x2, $y2, 8.5, '<b>' . mb_strtoupper($etq) . '</b>');
            $pdf->setColor(0.1, 0.1, 0.1);
            $pdf->addText($x2, $y2 - 12, 10, $val);
            $y2 -= 30;
        }
        return [min($y1, $y2 + 18) - 8, $y + 10];
    }

    /** Tabla de lineas: cabecera tintada con el color de marca y solo filetes horizontales. */
    public static function lineas($pdf, array $d, array $cabeceras, array $filas, array $alineadasDcha): void
    {
        $c = self::color($d['color'] ?? null);
        $cols = [];
        foreach ($alineadasDcha as $k) {
            $cols[$k] = ['justification' => 'right'];
        }
        $pdf->setColor(0.1, 0.1, 0.1);
        $pdf->ezTable($filas, $cabeceras, '', [
            'width' => $pdf->ez['pageWidth'] - $pdf->ez['leftMargin'] - $pdf->ez['rightMargin'],
            'fontSize' => 9, 'rowGap' => 4, 'colGap' => 6,
            'shaded' => 0, 'gridlines' => EZ_GRIDLINE_TABLE_H + EZ_GRIDLINE_ROWS,
            'lineCol' => [0.82, 0.82, 0.82], 'innerLineThickness' => 0.5, 'outerLineThickness' => 0.5,
            'shadeHeadingCol' => [1 - (1 - $c[0]) * 0.12, 1 - (1 - $c[1]) * 0.12, 1 - (1 - $c[2]) * 0.12],
            'textCol' => [0.1, 0.1, 0.1], 'cols' => $cols,
        ]);
    }

    /**
     * Totales a la derecha (base, IVA, retenciones, total) y forma de pago a la izquierda.
     * $d['totales']: filas [etiqueta, valor]; $d['total']: [etiqueta, valor]; $d['pago']: texto o ''; $d['notas']: texto o ''.
     */
    public static function totales($pdf, array $d): void
    {
        $c = self::color($d['color'] ?? null);
        $l = $pdf->ez['leftMargin'];
        $r = $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'];
        $necesario = 30 + 16 * count($d['totales']) + 40;
        if ($pdf->y - 24 < $necesario + 40) {
            $pdf->ezNewPage();
        }
        $top = $pdf->y - 24;
        $x0 = $r - 230;
        $y = $top;
        foreach ($d['totales'] as [$etq, $val]) {
            $pdf->setColor(...self::GRIS);
            $pdf->addText($x0, $y, 9.5, $etq);
            $pdf->setColor(0.1, 0.1, 0.1);
            $pdf->addText($r - $pdf->getTextWidth(9.5, $val), $y, 9.5, $val);
            $y -= 16;
        }
        $pdf->setColor(...$c);
        $pdf->filledRectangle($x0 - 8, $y - 8, 238, 26);
        $pdf->setColor(1, 1, 1);
        $pdf->addText($x0, $y, 11, '<b>' . $d['total'][0] . '</b>');
        $t = '<b>' . $d['total'][1] . '</b>';
        $pdf->addText($r - 8 - $pdf->getTextWidth(12, $t), $y, 12, $t);
        $fin = $y - 8;

        // forma de pago a la izquierda
        $yp = $top;
        if ('' !== ($d['pago'] ?? '')) {
            $pdf->setColor(...$c);
            $pdf->addText($l, $yp, 8.5, '<b>FORMA DE PAGO</b>');
            $pdf->setColor(0.1, 0.1, 0.1);
            foreach (explode("\n", wordwrap($d['pago'], 62, "\n", true)) as $linea) {
                $yp -= 13;
                $pdf->addText($l, $yp, 9.5, $linea);
            }
        }
        if ('' !== ($d['notas'] ?? '')) {
            $yp -= 22;
            $pdf->setColor(...$c);
            $pdf->addText($l, $yp, 8.5, '<b>NOTAS</b>');
            $pdf->setColor(...self::GRIS);
            foreach (explode("\n", wordwrap($d['notas'], 70, "\n", true)) as $linea) {
                $yp -= 12;
                $pdf->addText($l, $yp, 8.5, $linea);
            }
        }
        $pdf->setColor(0, 0, 0);
        $pdf->ezSetY(min($fin, $yp) - 10);
    }

    /** Pie en todas las paginas: filete de marca y linea de contacto de la empresa, centrada. */
    public static function pie($pdf, array $d, float $y): void
    {
        $c = self::color($d['color'] ?? null);
        $l = $pdf->ez['leftMargin'];
        $r = $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'];
        $obj = $pdf->openObject();
        $pdf->setStrokeColor(...$c);
        $pdf->setLineStyle(1.5);
        $pdf->line($l, $y + 24, $r, $y + 24);
        $pdf->setColor(...$c);
        $t = implode('  ·  ', array_filter($d['pie'], 'strlen'));
        $pdf->addText(($l + $r) / 2 - $pdf->getTextWidth(8, $t) / 2, $y + 12, 8, $t);
        $pdf->setColor(0, 0, 0);
        $pdf->closeObject();
        $pdf->addObject($obj, 'all');
    }
}
