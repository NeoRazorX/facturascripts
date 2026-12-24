<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2021-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace FacturaScripts\Core\Lib\AjaxForms;

use FacturaScripts\Core\DataSrc\Impuestos;
use FacturaScripts\Core\DataSrc\Retenciones;
use FacturaScripts\Core\DataSrc\Series;
use FacturaScripts\Core\Lib\ProductType;
use FacturaScripts\Core\Lib\RegimenIVA;
use FacturaScripts\Core\Lib\TaxExceptions;
use FacturaScripts\Core\Model\Base\BusinessDocument;
use FacturaScripts\Core\Model\Base\BusinessDocumentLine;
use FacturaScripts\Core\Model\Base\TransformerDocument;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Stock;
use FacturaScripts\Dinamic\Model\Variante;

/**
 * Reúne el código común para generar el HTML de las líneas de los documentos de
 * compra y de venta: referencia, descripción, cantidad, impuesto, descuentos,
 * IRPF, recargo de equivalencia, excepciones de IVA, suplidos y totales de línea.
 * Lo utilizan SalesLineHTML y PurchasesLineHTML, que aportan las particularidades
 * de cada ámbito. Cachea las variantes y el stock de los productos empleados para
 * evitar consultas repetidas, y tiene en cuenta el régimen de IVA del cliente o
 * proveedor a la hora de mostrar los impuestos disponibles.
 */
trait CommonLineHTML
{
    /** @var string */
    protected static $columnView;

    /** @var int */
    protected static $num = 0;

    /** @var int */
    protected static $numlines = 0;

    /** @var string */
    protected static $regimeniva;

    /** @var array */
    private static $variants = [];

    /** @var array */
    private static $stocks = [];

    /**
     * Botón junto a la cantidad que resume el estado de la línea (falta stock, queda cantidad
     * por servir o hay stock suficiente) y que, al pulsarlo, despliega el detalle.
     */
    private static function cantidadEstado(BusinessDocumentLine $line, TransformerDocument $model, ?Stock $stock = null): string
    {
        $served = $line->servido > 0 && $model->editable;
        if (false === $served && null === $stock) {
            return '';
        }

        $items = '';
        if ($served) {
            $items .= '<div class="px-3 py-2">'
                . self::cantidadEstadoFila(Tools::trans('quantity-served'), $line->servido)
                . self::cantidadEstadoFila(Tools::trans('quantity-remaining'), $line->cantidad - $line->servido, 'fw-bold')
                . '</div>'
                . '<a class="dropdown-item border-top py-2" href="DocumentStitcher?model=' . $model->modelClassName()
                . '&codes=' . $model->id() . '"><i class="fa-solid fa-truck fa-fw me-1"></i>' . Tools::trans('group-or-split') . '</a>';
        }

        $stockOk = true;
        if (null !== $stock) {
            $stockOk = self::stockSuficiente($line, $stock);
            $items .= '<h6 class="dropdown-header' . ($served ? ' border-top' : '') . '">' . Tools::trans('stock') . '</h6>'
                . '<div class="px-3 pb-2">'
                . self::cantidadEstadoFila(Tools::trans('physical-stock'), $stock->cantidad)
                . self::cantidadEstadoFila(Tools::trans('reserved'), $stock->reservada)
                . ($stock->pterecibir > 0 ? self::cantidadEstadoFila(Tools::trans('pending-reception'), $stock->pterecibir) : '')
                . self::cantidadEstadoFila(Tools::trans('available'), $stock->disponible, $stockOk ? 'fw-bold' : 'fw-bold text-danger')
                . '</div>'
                . '<a class="dropdown-item border-top py-2" href="' . $stock->url() . '" target="_blank">'
                . '<i class="fa-solid fa-cube fa-fw me-1"></i>' . Tools::noHtml($line->referencia) . '</a>';
        }

        if (false === $stockOk) {
            [$css, $icon, $title] = ['btn-outline-danger', 'fa-solid fa-triangle-exclamation', Tools::trans('stock')];
        } elseif ($served) {
            [$css, $icon, $title] = ['btn-outline-primary', 'fa-solid fa-truck', Tools::trans('quantity-remaining')];
        } else {
            [$css, $icon, $title] = ['btn-outline-success', 'fa-solid fa-check', Tools::trans('stock')];
        }

        return '<button type="button" class="btn ' . $css . ' rounded-end doc-line-status" data-bs-toggle="dropdown"'
            . ' aria-expanded="false" title="' . $title . '" aria-label="' . $title . '">'
            . '<i class="' . $icon . ' fa-fw"></i></button>'
            . '<div class="dropdown-menu dropdown-menu-end shadow-sm p-0 small" style="min-width: 15rem;">' . $items . '</div>';
    }

    private static function cantidadEstadoFila(string $label, float $value, string $css = ''): string
    {
        return '<div class="d-flex justify-content-between gap-3 ' . $css . '">'
            . '<span>' . $label . '</span><span>' . $value . '</span>'
            . '</div>';
    }

    private static function codimpuesto(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $jsFunc): string
    {
        // comprobamos el régimen de IVA del cliente o proveedor
        if (!isset(self::$regimeniva)) {
            self::$regimeniva = $model->getSubject()->regimeniva;
        }

        // necesitamos una opción vacía para cuando el sujeto está exento de impuestos
        $options = ['<option value="">------</option>'];
        foreach (Impuestos::all() as $imp) {
            // si el impuesto no está activo o seleccionado, lo saltamos
            if (!$imp->activo && $line->codimpuesto != $imp->codimpuesto) {
                continue;
            }

            $options[] = $line->codimpuesto == $imp->codimpuesto ?
                '<option value="' . $imp->codimpuesto . '" selected>' . $imp->descripcion . '</option>' :
                '<option value="' . $imp->codimpuesto . '">' . $imp->descripcion . '</option>';
        }

        // solamente se puede cambiar el impuesto si el documento es editable,
        // el sujeto no está exento de impuestos, la serie tiene impuestos
        // y la línea no tiene suplidos
        $editable = $model->editable && self::$regimeniva != RegimenIVA::TAX_SYSTEM_EXEMPT
            && false == Series::get($model->codserie)->siniva && false == $line->suplido;

        $attributes = $editable ?
            'name="codimpuesto_' . $idlinea . '" onchange="return ' . $jsFunc . '(\'recalculate-line\', \'0\');"' :
            'disabled=""';
        return '<div class="col-5 col-sm col-lg-1 order-6">'
            . '<div class="d-lg-none mt-2 small">' . Tools::trans('tax') . '</div>'
            . '<select ' . $attributes . ' class="form-select form-select-sm border-0">' . implode('', $options) . '</select>'
            . '<input type="hidden" name="iva_' . $idlinea . '" value="' . $line->iva . '"/>'
            . '</div>';
    }

    private static function descripcion(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model): string
    {
        $attributes = $model->editable ? 'name="descripcion_' . $idlinea . '"' : 'disabled=""';

        $rows = 0;
        foreach (explode("\n", $line->descripcion) as $desLine) {
            $rows += mb_strlen($desLine) < 90 ? 1 : ceil(mb_strlen($desLine) / 90);
        }

        $columnMd = empty($line->referencia) ? 12 : 8;
        $columnSm = empty($line->referencia) ? 10 : 8;
        return '<div class="col-sm-' . $columnSm . ' col-md-' . $columnMd . ' col-lg order-2">'
            . '<div class="d-lg-none mt-2 small">' . Tools::trans('description') . '</div>'
            . '<textarea ' . $attributes . ' class="form-control form-control-sm border-0 doc-line-desc" rows="' . $rows . '">'
            . $line->descripcion . '</textarea></div>';
    }

    private static function dtopor(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $jsFunc): string
    {
        $attributes = $model->editable ?
            'name="dtopor_' . $idlinea . '" min="0" max="100" step="1" onkeyup="return ' . $jsFunc . '(\'recalculate-line\', \'0\', event);"' :
            'disabled=""';
        return '<div class="col-4 col-sm col-lg-1 order-5">'
            . '<div class="d-lg-none mt-2 small">' . Tools::trans('percentage-discount') . '</div>'
            . '<input type="number" ' . $attributes . ' value="' . $line->dtopor . '" class="form-control form-control-sm text-lg-center border-0"/>'
            . '</div>';
    }

    private static function dtopor2(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $field, string $jsFunc): string
    {
        $attributes = $model->editable ?
            'name="' . $field . '_' . $idlinea . '" min="0" max="100" step="1" onkeyup="return ' . $jsFunc . '(\'recalculate-line\', \'0\', event);"' :
            'disabled=""';
        return '<div class="col-6">'
            . '<div class="mb-2">' . Tools::trans('percentage-discount') . ' 2'
            . '<input type="number" ' . $attributes . ' value="' . $line->{$field} . '" class="form-control"/>'
            . '</div>'
            . '</div>';
    }

    private static function excepcioniva(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $field, string $jsFunc): string
    {
        $attributes = $model->editable ?
            'name="excepcioniva_' . $idlinea . '" onchange="return ' . $jsFunc . '(\'recalculate-line\', \'0\');"' :
            'disabled=""';

        $options = '<option value="" selected>------</option>';
        $product = $line->getProducto();
        $excepcionIva = empty($line->idlinea) && empty($line->{$field}) ? $product->{$field} : $line->{$field};

        foreach (TaxExceptions::all() as $key => $value) {
            $selected = $excepcionIva === $key ? 'selected' : '';
            $options .= '<option value="' . $key . '" ' . $selected . '>' . Tools::trans($value) . '</option>';
        }

        return '<div class="col-6">'
            . '<div class="mb-2">' . Tools::trans('vat-exception')
            . '<select ' . $attributes . ' class="form-select">' . $options . '</select>'
            . '</div>'
            . '</div>';
    }

    private static function genericBool(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $field, string $label): string
    {
        $attributes = $model->editable ? 'name="' . $field . '_' . $idlinea . '"' : 'disabled=""';
        $options = $line->{$field} ?
            ['<option value="0">' . Tools::trans('no') . '</option>', '<option value="1" selected>' . Tools::trans('yes') . '</option>'] :
            ['<option value="0" selected>' . Tools::trans('no') . '</option>', '<option value="1">' . Tools::trans('yes') . '</option>'];
        return '<div class="col-6">'
            . '<div class="mb-2">' . Tools::trans($label)
            . '<select ' . $attributes . ' class="form-select">' . implode('', $options) . '</select>'
            . '</div>'
            . '</div>';
    }

    private static function irpf(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $jsFunc): string
    {
        // las líneas antiguas no tienen código de retención, así que buscamos la de su porcentaje
        $selected = $line->codretencion ?? $model->getRetentionFromPercentage((float)$line->irpf)?->codretencion;

        $options = ['<option value="" data-irpf="0">------</option>'];
        foreach (Retenciones::all() as $ret) {
            // si la retención no está activa o seleccionada, la saltamos
            if (!$ret->activa && $selected !== $ret->codretencion) {
                continue;
            }

            $options[] = '<option value="' . $ret->codretencion . '" data-irpf="' . $ret->porcentaje . '"'
                . ($selected === $ret->codretencion ? ' selected' : '') . '>' . $ret->descripcion . '</option>';
        }

        $attributes = $model->editable && false === $line->suplido ?
            'name="codretencion_' . $idlinea . '" onchange="return ' . $jsFunc . '(\'recalculate-line\', \'0\', event);"' :
            'disabled=""';
        return '<div class="col-6">'
            . '<div class="mb-2"><a href="ListImpuesto?activetab=ListRetencion">' . Tools::trans('retention') . '</a>'
            . '<select ' . $attributes . ' class="form-select">' . implode('', $options) . '</select>'
            . '</div>'
            . '</div>';
    }

    private static function lineTotal(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $jsSubtotal, string $jsNeto): string
    {
        if ('subtotal' === self::$columnView) {
            $cssSubtotal = '';
            $cssNeto = 'd-none';
        } else {
            $cssSubtotal = 'd-none';
            $cssNeto = '';
        }

        $onclickSubtotal = $model->editable ?
            ' onclick="' . $jsSubtotal . '(\'' . $idlinea . '\')"' :
            '';

        $onclickNeto = $model->editable ?
            ' onclick="' . $jsNeto . '(\'' . $idlinea . '\')"' :
            '';

        $nf0 = Tools::settings('default', 'decimals', 2);
        $subtotal = self::subtotalValue($line, $model);
        return '<div class="col col-lg-1 order-7 columSubtotal ' . $cssSubtotal . '">'
            . '<div class="d-lg-none mt-2 small">' . Tools::trans('subtotal') . '</div>'
            . '<input type="number" name="linetotal_' . $idlinea . '"  value="' . number_format($subtotal, $nf0, '.', '')
            . '" class="form-control form-control-sm text-lg-end border-0"' . $onclickSubtotal . ' readonly/></div>'
            . '<div class="col col-lg-1 order-7 columNeto ' . $cssNeto . '">'
            . '<div class="d-lg-none mt-2 small">' . Tools::trans('net') . '</div>'
            . '<input type="number" name="lineneto_' . $idlinea . '"  value="' . number_format($line->pvptotal, $nf0, '.', '')
            . '" class="form-control form-control-sm text-lg-end border-0"' . $onclickNeto . ' readonly/></div>';
    }

    private static function loadProducts(array $lines, BusinessDocument $model): void
    {
        // cargamos las referencias
        $references = [];
        foreach ($lines as $line) {
            if (!empty($line->referencia)) {
                $references[] = $line->referencia;
            }
        }
        if (empty($references)) {
            return;
        }

        // cargamos las variantes
        $whereVariant = [Where::in('referencia', $references)];
        foreach (Variante::all($whereVariant, [], 0, 0) as $variante) {
            self::$variants[$variante->referencia] = $variante;
        }

        // cargamos los stocks
        $whereStock = [
            Where::eq('codalmacen', $model->codalmacen),
            Where::in('referencia', $references),
        ];
        foreach (Stock::all($whereStock, [], 0, 0) as $stock) {
            self::$stocks[$stock->referencia] = $stock;
        }
    }

    private static function recargo(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $jsFunc): string
    {
        // comprobamos el régimen de IVA del cliente o proveedor
        if (!isset(self::$regimeniva)) {
            self::$regimeniva = $model->getSubject()->regimeniva;
        }

        // solamente se puede cambiar el recargo si el documento es editable,
        // la línea no es un suplido, la serie no es sin IVA y el régimen de IVA es recargo de equivalencia
        $editable = $model->editable
            && false === $line->suplido
            && false === Series::get($model->codserie)->siniva
            && (self::$regimeniva === RegimenIVA::TAX_SYSTEM_SURCHARGE || $model->getCompany()->regimeniva === RegimenIVA::TAX_SYSTEM_SURCHARGE);

        $attributes = $editable ?
            'name="recargo_' . $idlinea . '" min="0" max="100" step="1" onkeyup="return ' . $jsFunc . '(\'recalculate-line\', \'0\', event);"' :
            'disabled=""';
        return '<div class="col-6">'
            . '<div class="mb-2"><a href="ListImpuesto">' . Tools::trans('percentage-surcharge') . '</a>'
            . '<input type="number" ' . $attributes . ' value="' . $line->recargo . '" class="form-control"/>'
            . '</div>'
            . '</div>';
    }

    private static function referencia(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model): string
    {
        $sortable = $model->editable ?
            '<input type="hidden" name="orden_' . $idlinea . '" value="' . $line->orden . '"/>' :
            '';
        $numlinea = self::$numlines > 10 ? self::$num . '. ' : '';

        if (empty($line->referencia)) {
            // en móvil ocultamos la columna si no hay nada que mostrar
            $css = empty($numlinea) ? ' d-none d-sm-block' : '';
            return '<div class="col-sm-2 col-lg-1 order-1' . $css . '">' . $sortable . '<div class="small text-break">' . $numlinea . '</div></div>';
        }

        $link = isset(self::$variants[$line->referencia]) ?
            $numlinea . '<a href="' . self::$variants[$line->referencia]->url() . '" target="_blank">' . $line->referencia . '</a>' :
            $line->referencia;

        return '<div class="col-sm-2 col-lg-1 order-1">'
            . '<div class="small text-break"><div class="d-lg-none mt-2 text-truncate">' . Tools::trans('reference') . '</div>'
            . $sortable . $link . '<input type="hidden" name="referencia_' . $idlinea . '" value="' . $line->referencia . '"/>'
            . '</div>'
            . '</div>';
    }

    private static function renderExpandButton(string $idlinea, TransformerDocument $model, string $jsName): string
    {
        if ($model->editable) {
            return '<div class="col-auto order-9">'
                . '<button type="button" data-bs-toggle="modal" data-bs-target="#lineModal-' . $idlinea . '" class="btn btn-sm btn-light me-2" title="'
                . Tools::trans('more') . '"><i class="fa-solid fa-ellipsis-h"></i></button>'
                . '<button class="btn btn-sm btn-outline-danger btn-spin-action" type="button" title="' . Tools::trans('delete') . '"'
                . ' onclick="return ' . $jsName . '(\'rm-line\', \'' . $idlinea . '\');">'
                . '<i class="fa-solid fa-trash-alt"></i></button>'
                . '</div>';
        }

        return '<div class="col-auto order-9"><button type="button" data-bs-toggle="modal" data-bs-target="#lineModal-'
            . $idlinea . '" class="btn btn-sm btn-outline-secondary" title="'
            . Tools::trans('more') . '"><i class="fa-solid fa-ellipsis-h"></i></button></div>';
    }

    /**
     * Indica si hay stock suficiente para la línea: si la línea resta o reserva stock, ya está
     * descontada del disponible; si no, se compara la cantidad con el stock físico.
     */
    private static function stockSuficiente(BusinessDocumentLine $line, Stock $stock): bool
    {
        return in_array((int)$line->actualizastock, [-1, -2], true) ?
            $stock->disponible > 0 :
            $line->cantidad <= $stock->cantidad;
    }

    private static function subtotalValue(BusinessDocumentLine $line, TransformerDocument $model): float
    {
        if (
            $model->subjectColumn() === 'codcliente'
            && $model->getCompany()->regimeniva === RegimenIVA::TAX_SYSTEM_USED_GOODS
            && $line->getProducto()->tipo === ProductType::SECOND_HAND
        ) {
            $profit = $line->pvpunitario - $line->coste;
            $tax = $profit * ($line->iva + $line->recargo - $line->irpf) / 100;
            return ($line->coste + $profit + $tax) * $line->cantidad;
        }

        return $line->pvptotal * $model->getEUDiscount()
            * (100 + $line->iva + $line->recargo - $line->irpf) / 100;
    }

    private static function suplido(string $idlinea, BusinessDocumentLine $line, TransformerDocument $model, string $jsFunc): string
    {
        $attributes = $model->editable ?
            'name="suplido_' . $idlinea . '" onchange="return ' . $jsFunc . '(\'recalculate-line\', \'0\', event);"' :
            'disabled=""';
        $options = $line->suplido ?
            ['<option value="0">' . Tools::trans('no') . '</option>', '<option value="1" selected>' . Tools::trans('yes') . '</option>'] :
            ['<option value="0" selected>' . Tools::trans('no') . '</option>', '<option value="1">' . Tools::trans('yes') . '</option>'];
        return '<div class="col-6">'
            . '<div class="mb-2">' . Tools::trans('supplied')
            . '<select ' . $attributes . ' class="form-select">' . implode('', $options) . '</select>'
            . '</div>'
            . '</div>';
    }

    private static function titleActionsButton(TransformerDocument $model): string
    {
        $width = $model->editable ? 68 : 32;
        return '<div class="col-lg-auto order-8"><div style="min-width: ' . $width . 'px;"></div></div>';
    }

    private static function titleCantidad(): string
    {
        return '<div class="col-lg-1 text-end order-3">' . Tools::trans('quantity') . '</div>';
    }

    private static function titleCodimpuesto(): string
    {
        return '<div class="col-lg-1 order-6"><a href="ListImpuesto">' . Tools::trans('tax') . '</a></div>';
    }

    private static function titleDescripcion(): string
    {
        return '<div class="col-lg order-2">' . Tools::trans('description') . '</div>';
    }

    private static function titleDtopor(): string
    {
        return '<div class="col-lg-1 text-center order-5">' . Tools::trans('percentage-discount') . '</div>';
    }

    private static function titlePrecio(): string
    {
        return '<div class="col-lg-1 text-end order-4">' . Tools::trans('price') . '</div>';
    }

    private static function titleReferencia(): string
    {
        return '<div class="col-lg-1 order-1">' . Tools::trans('reference') . '</div>';
    }

    private static function titleTotal(): string
    {
        if ('subtotal' === self::$columnView) {
            $cssSubtotal = '';
            $cssNeto = 'd-none';
        } else {
            $cssSubtotal = 'd-none';
            $cssNeto = '';
        }

        return '<div class="col-lg-1 text-end order-7 columSubtotal ' . $cssSubtotal . '">' . Tools::trans('subtotal') . '</div>'
            . '<div class="col-lg-1 text-end order-7 columNeto ' . $cssNeto . '">' . Tools::trans('net') . '</div>';
    }
}
