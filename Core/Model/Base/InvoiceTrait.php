<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2013-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Model\Base;

use FacturaScripts\Core\Lib\RefundReason;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\Accounting\InvoiceToAccounting;
use FacturaScripts\Dinamic\Lib\ReceiptGenerator;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\AttachedFileRelation;

/**
 * Trait con la funcionalidad común de las facturas.
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
trait InvoiceTrait
{
    use AccEntryRelationTrait;

    /** @var string Código de la factura rectificada por esta factura. */
    public $codigorect;

    /** @var bool Indica si la factura se puede editar. */
    public $editable;

    /** @var string Fecha de emisión de la factura. */
    public $fecha;

    /** @var string Fecha de devengo de la factura. */
    public $fechadevengo;

    /** @var int Identificador único de la factura. */
    public $idfactura;

    /** @var int Identificador de la factura rectificada por esta factura. */
    public $idfacturarect;

    /** @var string|null Motivo de la rectificación (claves de RefundReason). Vacío si no es rectificativa o no se indica. */
    public $motivorect;

    /** @var bool Indica si la factura está completamente pagada. */
    public $pagada;

    /** @var array Facturas rectificativas asociadas, almacenadas temporalmente. */
    private $refunds;

    /** @var bool Indica si la factura tiene recibos vencidos pendientes de pago. */
    public $vencida;

    abstract public static function all(array $where = [], array $order = [], int $offset = 0, int $limit = 0): array;

    abstract public function getReceipts(): array;

    abstract public function testDate(): bool;

    public function delete(): bool
    {
        if (false === $this->editable) {
            Tools::log()->warning('non-editable-document');
            return false;
        }

        // si tiene rectificativas, no se puede eliminar
        if (!empty($this->getRefunds())) {
            Tools::log()->warning('cant-remove-invoice-refund');
            return false;
        }

        // los recibos y la contabilidad se eliminan en onDeleteBefore()
        return parent::delete();
    }

    /**
     * @return static[]
     */
    public function getRefunds(): array
    {
        if (empty($this->idfactura)) {
            return [];
        }

        if (!isset($this->refunds)) {
            $this->refunds = $this->allWhereEq('idfacturarect', $this->idfactura, ['idfactura' => 'DESC']);
        }

        return $this->refunds;
    }

    /**
     * Esta función se ejecuta al crear la tabla del modelo. Devuelve el SQL
     * que se ejecutará después de la creación de la tabla. Útil para insertar valores
     * por defecto.
     *
     * @return string
     */
    public function install(): string
    {
        $sql = parent::install();

        new Asiento();

        return $sql;
    }

    /**
     * Indica si es una factura rectificativa: tiene factura rectificada o su serie es de rectificativas.
     */
    public function isRefund(): bool
    {
        return false === empty($this->idfacturarect)
            || false === empty($this->codigorect)
            || $this->getSerie()->tipo === 'R';
    }

    /**
     * Indica si la factura está pagada. Una factura con la columna pagada a NULL
     * (facturas antiguas o importadas) se considera no pagada.
     */
    public function paid(): bool
    {
        return (bool)$this->pagada;
    }

    /**
     * Devuelve todos los documentos padre de este.
     *
     * @return TransformerDocument[]
     */
    public function parentDocuments(): array
    {
        $parents = parent::parentDocuments();
        foreach ($this->allWhereEq('idfactura', $this->idfacturarect, ['idfactura' => 'DESC']) as $invoice) {
            // ¿está esta factura en los padres?
            foreach ($parents as $parent) {
                if ($parent->primaryColumnValue() == $invoice->primaryColumnValue()) {
                    continue 2;
                }
            }

            $parents[] = $invoice;
        }

        return $parents;
    }

    public static function primaryColumn(): string
    {
        return 'idfactura';
    }

    protected function onChange(string $field): bool
    {
        if (false === parent::onChange($field)) {
            return false;
        }

        switch ($field) {
            case 'codcliente':
            case 'codproveedor':
                // evitamos eliminar recibos pagados
                foreach ($this->getReceipts() as $receipt) {
                    if ($receipt->pagado) {
                        Tools::log()->warning('paid-receipts-prevent-action');
                        return false;
                    }
                }
            // no break
            case 'codpago':
                // eliminamos los recibos no pagados
                foreach ($this->getReceipts() as $receipt) {
                    if (false === $receipt->pagado && false === $receipt->delete()) {
                        Tools::log()->warning('cant-remove-receipt');
                        return false;
                    }
                }
            // no break
            case 'fecha':
                if (false === $this->testDate()) {
                    return false;
                }
            // no break
            case 'fechadevengo':
            case 'operacion':
            case 'tasaconv':
            case 'total':
                // el asiento depende de estos campos (la tasa convierte sus importes a la divisa de la empresa)
                return $this->onChangeTotal();

            case 'codserie':
                if (false === $this->testDate()) {
                    return false;
                }
                break;
        }

        return true;
    }

    protected function onDeleteBefore(): bool
    {
        // eliminamos los recibos y la contabilidad aquí, y no en delete(),
        // para que se ejecuten antes las extensiones deleteBefore
        foreach ($this->getReceipts() as $receipt) {
            $receipt->disableInvoiceUpdate(true);
            if (false === $receipt->delete()) {
                Tools::log()->warning('cant-remove-receipt');
                return false;
            }
        }

        // eliminamos la contabilidad
        $acEntry = $this->getAccountingEntry();
        $acEntry->editable = true;
        if ($acEntry->exists() && false === $acEntry->delete()) {
            Tools::log()->warning('cant-remove-accounting-entry');
            return false;
        }

        return parent::onDeleteBefore();
    }

    protected function onChangeTotal(): bool
    {
        // guardamos los archivos adjuntos del asiento contable, para pasarlos al nuevo
        $asiento = $this->getAccountingEntry();
        $relations = [];
        if ($asiento->exists()) {
            new AttachedFileRelation();
            $relations = AttachedFileRelation::all([
                Where::eq('model', $asiento->modelClassName()),
                Where::eq('modelid|modelcode', $asiento->id())
            ], ['id' => 'ASC'], 0, 0);
        }

        // eliminamos el asiento contable
        $asiento->editable = true;
        if ($asiento->exists() && false === $asiento->delete()) {
            Tools::log()->warning('cant-remove-account-entry');
            return false;
        }

        // creamos un nuevo asiento contable
        $this->idasiento = null;
        $tool = new InvoiceToAccounting();
        $tool->generate($this);

        // pasamos los archivos adjuntos al nuevo asiento contable
        foreach ($relations as $relation) {
            if (empty($this->idasiento)) {
                break;
            }

            $newRelation = new AttachedFileRelation();
            $newRelation->creationdate = $relation->creationdate;
            $newRelation->idfile = $relation->idfile;
            $newRelation->model = $relation->model;
            $newRelation->modelcode = (string)$this->idasiento;
            $newRelation->modelid = (int)$this->idasiento;
            $newRelation->nick = $relation->nick;
            $newRelation->observations = $relation->observations;
            $newRelation->orden = $relation->orden;
            if (false === $newRelation->save()) {
                return false;
            }
        }

        // comprobamos los recibos
        $generator = new ReceiptGenerator();
        $generator->generate($this);
        $generator->update($this);

        return true;
    }

    /**
     * Comprueba que el motivo de rectificación, si se indica, es uno de los de RefundReason.
     * Solo se comprueba al cambiarlo: si un plugin quita un motivo, sus facturas se pueden seguir guardando.
     * Las facturas que no son rectificativas no guardan motivo.
     */
    protected function testRefundReason(): bool
    {
        if (empty($this->motivorect) || false === $this->isRefund()) {
            $this->motivorect = null;
            return true;
        }

        if ($this->motivorect === $this->getOriginal('motivorect')) {
            return true;
        }

        if (null === RefundReason::get($this->motivorect)) {
            Tools::log()->warning('invalid-refund-reason', ['%reason%' => $this->motivorect]);
            return false;
        }

        return true;
    }
}
