<?php
// Plantilla de factura de Facturizate: dibujo sobre Cezpdf sin base de datos (se prueba con datos sinteticos).
// Maqueta de flujo: cada bloque empieza donde acaba el anterior (alturas medidas, nunca posiciones fijas).
namespace FacturaScripts\Plugins\Facturalo\Lib\Pdf;

final class FacturaModerna
{
    const COLOR_DEFECTO = '#173D38';
    const GRIS = [0.38, 0.38, 0.38];
    const TINTA = [0.1, 0.1, 0.1];
    const PIE_ALTO = 62; // reserva inferior: pie de marca + numero de pagina

    /** '#RRGGBB' -> [r,g,b] de 0 a 1; si no es valido, el color de marca por defecto. */
    public static function color(?string $hex): array
    {
        if (!preg_match('/^#?([0-9a-f]{6})$/i', trim((string)$hex), $m)) {
            $m = [1 => ltrim(self::COLOR_DEFECTO, '#')];
        }
        return array_map(fn($c) => hexdec($c) / 255, str_split($m[1], 2));
    }

    /** Escribe texto ajustado al ancho [x, x+w] desde la altura $y y devuelve la Y donde acaba. */
    private static function texto($pdf, float $x, float $w, float $y, float $size, string $t, array $col, string $just = 'left'): float
    {
        if ('' === trim($t)) {
            return $y;
        }
        $pdf->setColor(...$col);
        $pdf->ezSetY($y);
        $pdf->ezText($t, $size, ['aleft' => $x, 'aright' => $x + $w, 'justification' => $just]);
        return $pdf->y;
    }

    /**
     * Cabecera: logo y emisor, banda de titulo, «Facturar a» y datos del documento.
     * $d: emisor{nombre,cifnif,lineas[],logo}, doc{titulo,codigo,datos[etiqueta=>valor]}, cliente{nombre,cifnif,lineas[]}, color.
     * $bloqueDcha = ancho reservado a la derecha para el QR VERI*FACTU.
     * Devuelve [Y donde seguir, Y donde puede empezar el QR].
     */
    public static function cabecera($pdf, array $d, float $bloqueDcha = 0): array
    {
        $c = self::color($d['color'] ?? null);
        $pdf->ez['bottomMargin'] = self::PIE_ALTO;
        $l = $pdf->ez['leftMargin'];
        $r = $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'];
        $w = $r - $l;
        $top = $pdf->ez['pageHeight'] - $pdf->ez['topMargin'];

        // emisor a la derecha
        $yE = self::texto($pdf, $r - 250, 250, $top, 12, '<b>' . $d['emisor']['nombre'] . '</b>', $c, 'right');
        $filas = array_filter(array_merge(empty($d['emisor']['cifnif']) ? [] : ['NIF ' . $d['emisor']['cifnif']], $d['emisor']['lineas']), 'strlen');
        $yE = self::texto($pdf, $r - 250, 250, $yE - 3, 9, implode("\n", $filas), self::GRIS, 'right');

        // logo a la izquierda (si no hay, el nombre grande)
        $yL = $top;
        if (!empty($d['emisor']['logo']) && function_exists('imagecreatefromstring') && is_file($d['emisor']['logo'])) {
            [$iw, $ih] = getimagesize($d['emisor']['logo']) ?: [0, 0];
            $fn = ['png' => 'addPngFromFile', 'jpg' => 'addJpegFromFile', 'jpeg' => 'addJpegFromFile', 'gif' => 'addGifFromFile'][strtolower(pathinfo($d['emisor']['logo'], PATHINFO_EXTENSION))] ?? null;
            if ($iw > 0 && $ih > 0 && $fn) {
                $esc = min(180 / $iw, 70 / $ih);
                $pdf->{$fn}($d['emisor']['logo'], $l, $top - $ih * $esc, $iw * $esc, $ih * $esc);
                $yL = $top - $ih * $esc;
            }
        }
        if ($yL == $top) {
            $yL = self::texto($pdf, $l, $w - 260, $top, 20, '<b>' . $d['emisor']['nombre'] . '</b>', $c);
        }
        $y = min($yE, $yL) - 30;

        // banda de marca: titulo y numero
        $pdf->setColor(...$c);
        $pdf->filledRectangle($l, $y - 36, $w, 36);
        $pdf->setColor(1, 1, 1);
        $pdf->addText($l + 14, $y - 24, 17, '<b>' . $d['doc']['titulo'] . '</b>');
        $num = 'N.º ' . $d['doc']['codigo'];
        $pdf->addText($r - 14 - $pdf->getTextWidth(13, '<b>' . $num . '</b>'), $y - 23, 13, '<b>' . $num . '</b>');
        $y -= 36 + 30;
        $yQr = $y + 10;

        // columnas: «Facturar a» | datos del documento | (hueco del QR)
        $util = $w - $bloqueDcha;
        $anchoC = $util * 0.5 - 15;
        $x2 = $l + $util * 0.5 + 5;
        $anchoD = $util * 0.5 - 5;
        $y1 = self::texto($pdf, $l, $anchoC, $y, 8.5, '<b>FACTURAR A</b>', $c);
        $y1 = self::texto($pdf, $l, $anchoC, $y1 - 4, 11.5, '<b>' . $d['cliente']['nombre'] . '</b>', self::TINTA);
        $lineas = array_filter(array_merge(empty($d['cliente']['cifnif']) ? [] : ['NIF ' . $d['cliente']['cifnif']], $d['cliente']['lineas']), 'strlen');
        $y1 = self::texto($pdf, $l, $anchoC, $y1 - 3, 9.5, implode("\n", $lineas), self::GRIS);

        // datos del documento en dos subcolumnas (la mitad en cada una)
        $mitad = (int)ceil(count($d['doc']['datos']) / 2);
        $y2 = $y;
        foreach (array_chunk($d['doc']['datos'], $mitad, true) as $i => $grupo) {
            $yy = $y;
            foreach ($grupo as $etq => $val) {
                $yy = self::texto($pdf, $x2 + $i * $anchoD / 2, $anchoD / 2 - 8, $yy, 8, '<b>' . mb_strtoupper($etq) . '</b>', $c);
                $yy = self::texto($pdf, $x2 + $i * $anchoD / 2, $anchoD / 2 - 8, $yy - 3, 10, (string)$val, self::TINTA) - 10;
            }
            $y2 = min($y2 == $y ? $yy : $y2, $yy);
        }
        return [min($y1, $y2) - 26, $yQr];
    }

    /** Tabla de lineas: cabecera tintada y filetes horizontales; las cabeceras se repiten en cada pagina. */
    public static function lineas($pdf, array $d, array $cabeceras, array $filas, array $dcha, array $anchos = []): void
    {
        $c = self::color($d['color'] ?? null);
        $cols = [];
        foreach ($dcha as $k) {
            $cols[$k]['justification'] = 'right';
        }
        foreach ($anchos as $k => $a) {
            $cols[$k]['width'] = $a;
        }
        $titulos = array_map(fn($t) => '<b>' . $t . '</b>', $cabeceras);
        $pdf->setColor(...self::TINTA);
        $pdf->ezTable($filas, $titulos, '', [
            'width' => $pdf->ez['pageWidth'] - $pdf->ez['leftMargin'] - $pdf->ez['rightMargin'],
            'fontSize' => 9.5, 'rowGap' => 6, 'colGap' => 7, 'splitRows' => 0, 'protectRows' => 2,
            'shaded' => 0, 'gridlines' => EZ_GRIDLINE_TABLE_H + EZ_GRIDLINE_ROWS,
            'lineCol' => [0.8, 0.8, 0.8], 'innerLineThickness' => 0.5, 'outerLineThickness' => 0.5,
            'shadeHeadingCol' => [1 - (1 - $c[0]) * 0.14, 1 - (1 - $c[1]) * 0.14, 1 - (1 - $c[2]) * 0.14],
            'textCol' => self::TINTA, 'cols' => array_combine(array_keys($cabeceras), array_map(fn($k) => $cols[$k] ?? [], array_keys($cabeceras))),
        ]);
    }

    /**
     * Pago (izquierda) y totales (derecha) desde la misma altura; despues recibos, notas y textos.
     * $d['totales']: [etiqueta, valor]; $d['total']: [etiqueta, valor]; $d['pago']: texto;
     * $d['recibos']: ['cab'=>[], 'filas'=>[]] o null; $d['notas']: texto; $d['textos']: lineas de pie de factura.
     */
    public static function totales($pdf, array $d): void
    {
        $c = self::color($d['color'] ?? null);
        $l = $pdf->ez['leftMargin'];
        $r = $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'];
        $x0 = $r - 255;
        $alto = 20 * count($d['totales']) + 14 + 40;
        $y = $pdf->y - 24;
        if ($y - $alto < self::PIE_ALTO) {
            $pdf->ezNewPage();
            $y = $pdf->ez['pageHeight'] - $pdf->ez['topMargin'];
        }

        // totales: una fila por concepto, la altura de cada una es fija pero la posicion se acumula
        $yt = $y;
        $pdf->setLineStyle(0.5);
        $pdf->setStrokeColor(0.8, 0.8, 0.8);
        foreach ($d['totales'] as [$etq, $val]) {
            $pdf->setColor(...self::GRIS);
            $pdf->addText($x0, $yt - 13, 9.5, $etq);
            $pdf->setColor(...self::TINTA);
            $pdf->addText($r - $pdf->getTextWidth(9.5, $val), $yt - 13, 9.5, $val);
            $yt -= 20;
            $pdf->line($x0, $yt, $r, $yt);
        }
        $yt -= 10; // aire entre la ultima fila y la banda del total
        $pdf->setColor(...$c);
        $pdf->filledRectangle($x0, $yt - 36, $r - $x0, 36);
        $pdf->setColor(1, 1, 1);
        $pdf->addText($x0 + 12, $yt - 23, 12, '<b>' . $d['total'][0] . '</b>');
        $t = '<b>' . $d['total'][1] . '</b>';
        $pdf->addText($r - 12 - $pdf->getTextWidth(14, $t), $yt - 24, 14, $t);
        $yt -= 36;

        // pago a la izquierda: solo si no hay recibos (la forma de pago ya sale en VENCIMIENTOS)
        $yp = $y;
        if ('' !== ($d['pago'] ?? '') && empty($d['recibos']['filas'])) {
            $yp = self::texto($pdf, $l, $x0 - $l - 25, $yp, 8.5, '<b>FORMA DE PAGO</b>', $c);
            $yp = self::texto($pdf, $l, $x0 - $l - 25, $yp - 3, 10, $d['pago'], self::TINTA);
        }
        $y = min($yt, $yp) - 28;

        // recibos / vencimientos (varios, pagado o pendiente)
        if (!empty($d['recibos']['filas'])) {
            $y = self::texto($pdf, $l, 300, $y, 8.5, '<b>VENCIMIENTOS</b>', $c) - 4;
            $pdf->ezSetY($y);
            $pdf->setColor(...self::TINTA);
            $pdf->ezTable($d['recibos']['filas'], array_map(fn($t) => '<b>' . $t . '</b>', $d['recibos']['cab']), '', [
                'width' => $r - $l, 'fontSize' => 9, 'rowGap' => 4, 'colGap' => 7, 'shaded' => 0,
                'gridlines' => EZ_GRIDLINE_TABLE_H + EZ_GRIDLINE_ROWS, 'lineCol' => [0.8, 0.8, 0.8],
                'innerLineThickness' => 0.5, 'outerLineThickness' => 0.5, 'textCol' => self::TINTA,
                'shadeHeadingCol' => [1 - (1 - $c[0]) * 0.14, 1 - (1 - $c[1]) * 0.14, 1 - (1 - $c[2]) * 0.14],
                'cols' => ['importe' => ['justification' => 'right']],
            ]);
            $y = $pdf->y - 22;
        }
        if ('' !== ($d['notas'] ?? '')) {
            $y = self::texto($pdf, $l, $r - $l, $y, 8.5, '<b>OBSERVACIONES</b>', $c);
            $y = self::texto($pdf, $l, $r - $l, $y - 3, 9.5, $d['notas'], self::GRIS) - 16;
        }
        if (!empty($d['textos'])) {
            $y = self::texto($pdf, $l, $r - $l, $y, 8, implode("\n", $d['textos']), self::GRIS);
        }
        $pdf->setColor(0, 0, 0);
        $pdf->ezSetY($y);
    }

    /** Pie en todas las paginas: filete de marca y linea de contacto de la empresa, centrada. */
    public static function pie($pdf, array $d, float $y, int $desde = 1): void
    {
        $c = self::color($d['color'] ?? null);
        $l = $pdf->ez['leftMargin'];
        $r = $pdf->ez['pageWidth'] - $pdf->ez['rightMargin'];
        foreach ($pdf->ezPages as $num => $id) { // como los numeros de pagina: se pinta tras maquetar, en cada pagina de esta factura
            if ($num < $desde) {
                continue;
            }
            $pdf->reopenObject($id);
            $pdf->setStrokeColor(...$c);
            $pdf->setLineStyle(1.5);
            $pdf->line($l, $y + 24, $r, $y + 24);
            $pdf->setColor(...$c);
            $t = implode('  ·  ', array_filter($d['pie'], 'strlen'));
            $pdf->addText(($l + $r) / 2 - $pdf->getTextWidth(8.5, $t) / 2, $y + 10, 8.5, $t);
            $pdf->setColor(0, 0, 0);
            $pdf->closeObject();
        }
    }
}
