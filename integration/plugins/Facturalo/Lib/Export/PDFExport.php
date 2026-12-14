<?php
// Marca blanca de RED TELECOM: metadatos del PDF, pie de factura con filete de marca y, por tenant, plantilla de factura moderna.
namespace FacturaScripts\Plugins\Facturalo\Lib\Export;

use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\AttachedFile;
use FacturaScripts\Dinamic\Model\Contacto;
use FacturaScripts\Dinamic\Model\Divisa;
use FacturaScripts\Dinamic\Model\Empresa;
use FacturaScripts\Plugins\Facturalo\Lib\Pdf\FacturaModerna;

class PDFExport extends \FacturaScripts\Core\Lib\Export\PDFExport
{
    /** Ajuste por tenant: facturalo.pdf_plantilla = 'moderna' activa la plantilla; facturalo.pdf_color = '#RRGGBB' (marca, por defecto #173D38). */
    private bool $moderna = false;
    private int $paginaInicial = 1;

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

        $this->paginaInicial = $this->pdf->ezPageCount;
        $ancho = $this->pdf->ez['pageWidth'] - $this->pdf->ez['leftMargin'] - $this->pdf->ez['rightMargin'];
        $datos = $this->datos($model);
        [$y, $yQr] = FacturaModerna::cabecera($this->pdf, $datos, empty($qrImage) ? 0 : $ancho * 0.23);
        $this->pdf->ezSetY($y);
        $this->renderQRimage($qrImage, $qrTitle, $qrSubtitle, $this->pdf->ez['leftMargin'], $yQr, $ancho * 0.77, $ancho * 0.23);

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

        // mismas columnas que el nucleo; las de descuento, recargo e IRPF solo si alguna linea las usa
        $cab = ['descripcion' => 'Referencia - Descripción', 'cantidad' => 'Cant.', 'pvpunitario' => 'Precio', 'dtopor' => 'Dto.', 'dtopor2' => 'Dto. 2', 'iva' => 'IVA', 'recargo' => 'R.E.', 'irpf' => 'IRPF', 'pvptotal' => 'Importe'];
        $filas = [];
        foreach ($model->getLines() as $line) {
            $precio = !(property_exists($line, 'mostrar_precio') && false === $line->mostrar_precio);
            $filas[] = [
                'descripcion' => empty($line->referencia) ? Tools::fixHtml($line->descripcion) : Tools::fixHtml($line->referencia . ' - ' . $line->descripcion),
                'cantidad' => property_exists($line, 'mostrar_cantidad') && !$line->mostrar_cantidad ? '' : Tools::number($line->cantidad),
                'pvpunitario' => $precio ? Tools::number($line->pvpunitario) : '',
                'dtopor' => $precio && !empty($line->dtopor) ? Tools::number($line->dtopor) . '%' : '',
                'dtopor2' => $precio && !empty($line->dtopor2) ? Tools::number($line->dtopor2) . '%' : '',
                'iva' => $precio ? Tools::number($line->iva) . '%' : '',
                'recargo' => $precio && !empty($line->recargo) ? Tools::number($line->recargo) . '%' : '',
                'irpf' => $precio && !empty($line->irpf) ? Tools::number($line->irpf) . '%' : '',
                'pvptotal' => $precio ? Tools::number($line->pvptotal) : '',
            ];
        }
        foreach (['dtopor', 'dtopor2', 'recargo', 'irpf'] as $k) {
            if ('' === implode('', array_column($filas, $k))) {
                unset($cab[$k]);
            }
        }
        $anchos = [];
        foreach (array_keys($cab) as $k) {
            if ('descripcion' !== $k) {
                $anchos[$k] = in_array($k, ['pvptotal', 'pvpunitario'], true) ? 70 : 52;
            }
        }
        FacturaModerna::lineas($this->pdf, $this->datos($model), $cab, $filas, array_keys($anchos), $anchos);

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
        $datos = $this->datos($model, true);
        FacturaModerna::totales($this->pdf, $datos);
        FacturaModerna::pie($this->pdf, $datos, 20, $this->paginaInicial); // tras maquetar: llega a todas las paginas de la factura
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

    /** Dirección del cliente: la del documento y, si el documento no la trae, la de facturación de la ficha del cliente. */
    private function direccionCliente($model, $cliente): array
    {
        $origen = $model;
        if (empty($model->direccion)) {
            $contacto = new Contacto();
            $ficha = !empty($model->idcontactofact) && $contacto->load($model->idcontactofact) ? $contacto : $cliente->getDefaultAddress();
            if (!empty($ficha->direccion)) {
                $origen = $ficha;
            }
        }
        return array_values(array_filter(explode("\n", $this->combineAddress($origen)), fn($t) => '' !== trim($t, " ,")));
    }

    /** Datos de la factura (emisor, cliente, fechas, totales, pagos) en el formato que pinta FacturaModerna. $completo añade lo del pie de factura. */
    private function datos($model, bool $completo = false): array
    {
        $empresa = new Empresa();
        $empresa->load($model->idempresa ?? Tools::settings('default', 'idempresa', ''));
        $cliente = $model->getSubject();
        $divisa = new Divisa();
        $simbolo = $divisa->load($model->coddivisa) ? $divisa->simbolo : $model->coddivisa;
        $eur = fn($v) => $this->fixValue(trim($v . ' ' . $simbolo));

        $dir = trim(Tools::fixHtml($empresa->direccion) . "\n" . trim(($empresa->codpostal ?? '') . ' ' . ($empresa->ciudad ?? '') . (empty($empresa->provincia) ? '' : ' (' . Tools::fixHtml($empresa->provincia) . ')')));
        $logo = new AttachedFile();
        $idlogo = $this->format->idlogo ?? $empresa->idlogo;
        $contacto = array_values(array_filter([$empresa->email, $empresa->telefono1, $empresa->web], 'strlen'));

        $recibos = $model->getReceipts();
        $vencimientos = array_map(fn($r) => $r->vencimiento, $recibos);
        $serie = $model->getSerie();
        $datos = [
            'Fecha de factura' => $model->fecha,
            'Vencimiento' => $vencimientos ? min($vencimientos) : $model->fecha,
            'Serie' => $serie->descripcion ?: $model->codserie,
            'Divisa' => $this->getDivisaName($model->coddivisa) ?: $model->coddivisa,
        ];
        if (!empty($model->codigorect)) {
            $original = new $model();
            $datos['Rectifica a'] = $model->codigorect . ($original->loadWhereEq('codigo', $model->codigorect) ? ', ' . $original->fecha : '');
            if (!empty($model->motivorect)) {
                $datos['Motivo'] = Tools::fixHtml($model->motivorect);
            }
        }
        if (!empty($model->numero2)) {
            $datos['Número 2'] = $model->numero2;
        }

        // totales: descuentos de documento, base, cada tipo de IVA / recargo / IRPF y suplidos
        $totales = [];
        if ($model->netosindto != $model->neto) {
            $totales[] = ['Subtotal', $eur(Tools::number($model->netosindto))];
        }
        foreach (['dtopor1', 'dtopor2'] as $k) {
            if (!empty($model->{$k})) {
                $totales[] = ['Descuento global', Tools::number($model->{$k}) . '%'];
            }
        }
        $totales[] = ['Base imponible', $eur(Tools::number($model->neto))];
        foreach ($this->getTaxesRows($model) as $key => $fila) {
            if (0 === strpos((string)$key, 'irpf_')) {
                $totales[] = ['Retención IRPF ' . $fila['taxp'], $eur($fila['taxamount'])];
                continue;
            }
            $totales[] = ['IVA ' . $fila['taxp'] . ' s/ ' . $fila['taxbase'], $eur($fila['taxamount'])];
            if (!empty($fila['taxsurcharge']) && Tools::number(0) !== $fila['taxsurcharge']) {
                $totales[] = ['Recargo eq. ' . $fila['taxsurchargep'], $eur($fila['taxsurcharge'])];
            }
        }
        if (!empty($model->totalsuplidos)) {
            $totales[] = ['Suplidos', $eur(Tools::number($model->totalsuplidos))];
        }

        $filasRecibos = [];
        foreach ($completo ? $recibos : [] as $recibo) {
            $filasRecibos[] = [
                'numero' => $recibo->numero,
                'bank' => $this->fixValue($this->getBankData($recibo)),
                'importe' => $eur(Tools::number($recibo->importe)),
                'vencimiento' => $recibo->vencimiento,
                'estado' => $recibo->pagado ? 'Pagado' : 'Pendiente',
            ];
        }

        $textos = array_map(fn($e) => '- ' . $e, $completo ? $this->getTaxExceptions($model) : []);
        if ($completo && !empty($this->format->texto)) {
            $textos[] = Tools::fixHtml($this->format->texto);
        }

        return [
            'color' => Tools::settings('facturalo', 'pdf_color', FacturaModerna::COLOR_DEFECTO),
            'emisor' => [
                'nombre' => Tools::fixHtml($empresa->nombre),
                'cifnif' => $empresa->cifnif,
                'logo' => !empty($idlogo) && $logo->load($idlogo) && is_file($logo->path) ? $logo->path : null,
                'lineas' => array_merge(explode("\n", $dir), $contacto),
            ],
            'doc' => ['titulo' => empty($this->format->titulo) ? 'FACTURA' : mb_strtoupper(Tools::fixHtml($this->format->titulo)), 'codigo' => $model->codigo, 'datos' => $datos],
            'cliente' => ['nombre' => Tools::fixHtml($model->nombrecliente), 'cifnif' => $model->cifnif, 'lineas' => $this->direccionCliente($model, $cliente)],
            'totales' => $totales,
            'total' => ['TOTAL', $eur(Tools::number($model->total))],
            'pago' => $this->fixValue($this->getBankData($model)),
            'recibos' => $filasRecibos ? ['cab' => ['numero' => 'Recibo', 'bank' => 'Forma de pago', 'importe' => 'Importe', 'vencimiento' => 'Vencimiento', 'estado' => 'Estado'], 'filas' => $filasRecibos] : null,
            'notas' => Tools::fixHtml((string)$model->observaciones),
            'textos' => $textos,
            'pie' => array_merge([Tools::fixHtml($empresa->nombre), $empresa->cifnif ? 'NIF ' . $empresa->cifnif : ''], $contacto),
        ];
    }
}
