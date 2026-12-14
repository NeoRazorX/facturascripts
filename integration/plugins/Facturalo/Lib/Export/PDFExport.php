<?php
// Marca blanca de RED TELECOM: metadatos del PDF, pie de factura con filete de marca y, por tenant, plantilla de factura moderna.
namespace FacturaScripts\Plugins\Facturalo\Lib\Export;

use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\AttachedFile;
use FacturaScripts\Dinamic\Model\Divisa;
use FacturaScripts\Dinamic\Model\Empresa;
use FacturaScripts\Plugins\Facturalo\Lib\Pdf\FacturaModerna;

class PDFExport extends \FacturaScripts\Core\Lib\Export\PDFExport
{
    /** Ajuste por tenant: facturalo.pdf_plantilla = 'moderna' activa la plantilla; facturalo.pdf_color = '#RRGGBB' (marca, por defecto #173D38). */
    private bool $moderna = false;
    private bool $pieHecho = false;

    public function addBusinessDocPage($model): bool
    {
        // solo facturas de cliente; el resto de documentos y los listados conservan el diseño del nucleo
        $this->moderna = 'FacturaCliente' === $model->modelClassName() && 'moderna' === Tools::settings('facturalo', 'pdf_plantilla', '');
        return parent::addBusinessDocPage($model);
    }

    public function newPage(string $orientation = 'portrait', bool $forceNewPage = false)
    {
        parent::newPage($orientation, $forceNewPage);
        $this->pdf->addInfo('Creator', 'Facturizate');
        $this->pdf->addInfo('Producer', 'Facturizate');
    }

    protected function insertHeader($idempresa = null)
    {
        // en la plantilla moderna los datos del emisor los pinta la cabecera de la factura
        if ($this->moderna) {
            $this->insertedHeader = true;
        }
        parent::insertHeader($idempresa);
    }

    protected function insertBusinessDocHeader($model)
    {
        if (false === $this->moderna) {
            parent::insertBusinessDocHeader($model);
            return;
        }

        // el QR y la leyenda VERI*FACTU los aportan las extensiones (VerifactuFacturalo) por los mismos pipes del nucleo
        $qrTitle = $this->pipe('qrTitleHeader', $model);
        $qrImage = $this->pipe('qrImageHeader', $model);
        $qrSubtitle = $this->pipe('qrSubtitleHeader', $model);

        $ancho = $this->pdf->ez['pageWidth'] - $this->pdf->ez['leftMargin'] - $this->pdf->ez['rightMargin'];
        [$y, $yQr] = FacturaModerna::cabecera($this->pdf, $this->datos($model), empty($qrImage) ? 0 : $ancho * 0.23);
        $this->pdf->ezSetY($y);
        $this->renderQRimage($qrImage, $qrTitle, $qrSubtitle, $this->pdf->ez['leftMargin'], $yQr, $ancho * 0.77, $ancho * 0.23);
        if (false === $this->pieHecho) {
            $this->pieHecho = true; // un pie por PDF aunque se exporten varias facturas a la vez
            FacturaModerna::pie($this->pdf, $this->datos($model), self::FOOTER_Y + 10);
        }

        if (!empty($model->idcontactoenv) && ($model->idcontactoenv != $model->idcontactofact || !empty($model->codtrans))) {
            $this->insertBusinessDocShipping($model);
        }
    }

    protected function insertBusinessDocBody($model)
    {
        if (false === $this->moderna) {
            parent::insertBusinessDocBody($model);
            return;
        }

        $qrTitle = $this->pipe('qrTitleAfterLines', $model);
        $qrImage = $this->pipe('qrImageAfterLines', $model);
        $qrSubtitle = $this->pipe('qrSubtitleAfterLines', $model);

        $filas = [];
        foreach ($model->getLines() as $line) {
            $filas[] = [
                'descripcion' => empty($line->referencia) ? Tools::fixHtml($line->descripcion) : Tools::fixHtml($line->referencia . ' - ' . $line->descripcion),
                'cantidad' => Tools::number($line->cantidad),
                'pvpunitario' => Tools::number($line->pvpunitario),
                'dto' => empty($line->dtopor) ? '' : Tools::number($line->dtopor) . '%',
                'iva' => Tools::number($line->iva) . '%',
                'pvptotal' => Tools::number($line->pvptotal),
            ];
        }
        $cab = ['descripcion' => 'Descripción', 'cantidad' => 'Cant.', 'pvpunitario' => 'Precio', 'dto' => 'Dto.', 'iva' => 'IVA', 'pvptotal' => 'Importe'];
        if ('' === implode('', array_column($filas, 'dto'))) {
            unset($cab['dto']);
        }
        FacturaModerna::lineas($this->pdf, $this->datos($model), $cab, $filas, ['cantidad', 'pvpunitario', 'dto', 'iva', 'pvptotal']);

        if (!empty($qrImage)) {
            $this->pdf->y -= 10;
            $ancho = $this->pdf->ez['pageWidth'] - $this->pdf->ez['leftMargin'] - $this->pdf->ez['rightMargin'];
            $this->renderQRimage($qrImage, $qrTitle, $qrSubtitle, $this->pdf->ez['leftMargin'], $this->pdf->y, $ancho * 0.77, $ancho * 0.23);
        }
    }

    protected function insertBusinessDocFooter($model)
    {
        if (false === $this->moderna) {
            parent::insertBusinessDocFooter($model);
            return;
        }
        FacturaModerna::totales($this->pdf, $this->datos($model));

        // excepciones de IVA y texto del formato de documento, como en el diseño del nucleo
        $texto = array_map(fn($e) => '- ' . $e, $this->getTaxExceptions($model));
        if (!empty($this->format->texto)) {
            $texto[] = Tools::fixHtml($this->format->texto);
        }
        if ($texto) {
            $this->pdf->setColor(0.35, 0.35, 0.35);
            $this->pdf->ezText(implode("\n", $texto), 8);
            $this->pdf->setColor(0, 0, 0);
        }
    }

    protected function insertFooter()
    {
        $left = self::CONTENT_X;
        $right = $this->tableWidth + self::CONTENT_X;
        $y = self::FOOTER_Y;

        // filete rojo de marca encima del pie
        $this->pdf->setStrokeColor(1, 0, 0);
        $this->pdf->setLineStyle(1.5);
        $this->pdf->line($left, $y + 14, $right, $y + 14);

        // datos fiscales de la empresa (de la ficha de empresa, no fijos: cada instalación pone los suyos)
        $company = new Empresa();
        if ($company->load(Tools::settings('default', 'idempresa', ''))) {
            $legal = trim(Tools::fixHtml($company->nombre) . ($company->cifnif ? ' · NIF ' . $company->cifnif : ''));
            $this->pdf->setColor(0.082, 0.176, 0.337);
            $this->pdf->addText($left, $y, self::FONT_SIZE - 1, $legal);
            $this->pdf->setColor(0, 0, 0);
        }

        $now = $this->i18n->trans('generated-at', ['%when%' => date('d-m-Y H:i')]);
        $this->pdf->addText($right, $y, self::FONT_SIZE - 1, $now, 0, 'right');
    }

    /** Datos de la factura (emisor, cliente, fechas, totales, pago) en el formato que pinta FacturaModerna. */
    private function datos($model): array
    {
        $empresa = new Empresa();
        $empresa->load($model->idempresa ?? Tools::settings('default', 'idempresa', ''));
        $cliente = $model->getSubject();
        $divisa = new Divisa();
        $simbolo = $divisa->load($model->coddivisa) ? $divisa->simbolo : $model->coddivisa;
        $eur = fn($v) => $this->fixValue(trim($v . ' ' . $simbolo));

        $dir = trim(Tools::fixHtml($empresa->direccion) . ', ' . trim(($empresa->codpostal ?? '') . ' ' . ($empresa->ciudad ?? '')), ' ,');
        $logo = new AttachedFile();
        $idlogo = $this->format->idlogo ?? $empresa->idlogo;
        $contacto = array_filter([$empresa->email, $empresa->telefono1, $empresa->web], 'strlen');

        $vencimientos = [];
        foreach ($model->getReceipts() as $recibo) {
            $vencimientos[] = $recibo->vencimiento;
        }
        $fechas = ['Fecha de factura' => $model->fecha];
        $fechas['Vencimiento'] = $vencimientos ? min($vencimientos) : $model->fecha;

        $totales = [['Base imponible', $eur(Tools::number($model->neto))]];
        if ($model->netosindto != $model->neto) {
            array_unshift($totales, ['Subtotal', $eur(Tools::number($model->netosindto))]);
        }
        foreach ($this->getTaxesRows($model) as $key => $fila) {
            if (0 === strpos((string)$key, 'irpf_')) {
                $totales[] = ['Retención IRPF ' . $fila['taxp'], $eur($fila['taxamount'])];
                continue;
            }
            $totales[] = ['IVA ' . $fila['taxp'], $eur($fila['taxamount'])];
            if (!empty($fila['taxsurcharge']) && Tools::number(0) !== $fila['taxsurcharge']) {
                $totales[] = ['Recargo eq. ' . $fila['taxsurchargep'], $eur($fila['taxsurcharge'])];
            }
        }

        return [
            'color' => Tools::settings('facturalo', 'pdf_color', FacturaModerna::COLOR_DEFECTO),
            'emisor' => [
                'nombre' => Tools::fixHtml($empresa->nombre),
                'cifnif' => $empresa->cifnif,
                'logo' => !empty($idlogo) && $logo->load($idlogo) && is_file($logo->path) ? $logo->path : null,
                'lineas' => array_merge([$dir], $contacto),
            ],
            'doc' => ['titulo' => empty($this->format->titulo) ? 'FACTURA' : mb_strtoupper(Tools::fixHtml($this->format->titulo)), 'codigo' => $model->codigo, 'fechas' => $fechas],
            'cliente' => [
                'nombre' => Tools::fixHtml($model->nombrecliente),
                'cifnif' => $model->cifnif,
                'lineas' => array_filter(explode("\n", $this->getDocAddress($cliente, $model)), 'strlen'),
            ],
            'totales' => $totales,
            'total' => ['TOTAL', $eur(Tools::number($model->total))],
            'pago' => $this->getBankData($model),
            'notas' => Tools::fixHtml((string)$model->observaciones),
            'pie' => array_merge([Tools::fixHtml($empresa->nombre), $empresa->cifnif ? 'NIF ' . $empresa->cifnif : ''], $contacto),
        ];
    }
}
