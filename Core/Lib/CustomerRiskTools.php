<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2020-2025 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Lib;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\DataSrc\Divisas;
use FacturaScripts\Core\Tools;

/**
 * Devuelve el riesgo actual de un cliente.
 *
 * Los importes se devuelven en la divisa de la empresa. Los de documentos en otra divisa se
 * convierten con la tasa de cada documento (ver companyAmountSql()).
 *
 * @author Jose Antonio Cuello Principal    <yopli2000@gmail.com>
 * @author Carlos García Gómez              <carlos@facturascripts.com>
 */
class CustomerRiskTools
{
    /** @var DataBase */
    private static $dataBase;

    /**
     * Devuelve el riesgo actual de un cliente, redondeado a los decimales configurados.
     *
     * @param string $codcliente
     * @param ?int $idempresa
     *
     * @return float
     */
    public static function getCurrent(string $codcliente, ?int $idempresa = null): float
    {
        return Tools::round(
            static::getInvoicesRisk($codcliente, $idempresa) +
            static::getDeliveryNotesRisk($codcliente, $idempresa) +
            static::getOrdersRisk($codcliente, $idempresa)
        );
    }

    /**
     * Devuelve el riesgo actual en albaranes del cliente.
     *
     * @param string $codcliente
     * @param ?int $idempresa
     *
     * @return float
     */
    public static function getDeliveryNotesRisk(string $codcliente, ?int $idempresa = null): float
    {
        // comprobamos que la tabla albaranescli existe
        if (!static::dataBase()->tableExists('albaranescli')) {
            return 0.0;
        }

        $sql = "SELECT SUM(" . static::companyAmountSql('total', 'albaranescli') . ") AS total FROM albaranescli"
            . " WHERE codcliente = " . static::database()->var2str($codcliente)
            . " AND editable = true";
        if (null !== $idempresa) {
            $sql .= " AND idempresa = " . static::database()->var2str($idempresa);
        }

        foreach (static::dataBase()->select($sql) as $item) {
            return (float)$item['total'];
        }

        return 0.0;
    }

    /**
     * Devuelve el riesgo actual de facturas del cliente.
     *
     * @param string $codcliente
     * @param ?int $idempresa
     *
     * @return float
     */
    public static function getInvoicesRisk(string $codcliente, ?int $idempresa = null): float
    {
        // comprobamos que las tablas facturascli y recibospagoscli existen
        if (
            !static::dataBase()->tableExists('facturascli') ||
            !static::dataBase()->tableExists('recibospagoscli')
        ) {
            return 0.0;
        }

        $unpaidInvoicesAmount = static::getUnpaidInvoices($codcliente, $idempresa);
        if ($unpaidInvoicesAmount == 0.0) {
            // si no hay facturas pendientes de cobro, no hay que calcular el riesgo.
            return 0.0;
        }

        // los recibos no guardan la tasa de conversión, así que usamos la divisa y la tasa de su factura
        $sqlReceipt = "SELECT SUM(" . static::companyAmountSql('recibospagoscli.importe', 'facturascli') . ") AS total"
            . " FROM recibospagoscli INNER JOIN facturascli ON facturascli.idfactura = recibospagoscli.idfactura"
            . " WHERE recibospagoscli.codcliente = " . static::database()->var2str($codcliente)
            . " AND recibospagoscli.pagado = true"
            . " AND facturascli.codcliente = " . static::database()->var2str($codcliente)
            . " AND facturascli.pagada = false";
        if (null !== $idempresa) {
            $sqlReceipt .= " AND recibospagoscli.idempresa = " . static::database()->var2str($idempresa)
                . " AND facturascli.idempresa = " . static::database()->var2str($idempresa);
        }

        foreach (static::dataBase()->select($sqlReceipt) as $item) {
            return (float)($unpaidInvoicesAmount - $item['total']);
        }

        return 0.0;
    }

    /**
     * Devuelve el importe total de las facturas pendientes de cobro de un cliente.
     *
     * @param string $codcliente
     * @param ?int $idempresa
     *
     * @return float
     */
    protected static function getUnpaidInvoices(string $codcliente, ?int $idempresa = null): float
    {
        $sql = "SELECT SUM(" . static::companyAmountSql('total', 'facturascli') . ") AS total FROM facturascli"
            . " WHERE codcliente = " . static::database()->var2str($codcliente)
            . " AND pagada = false";
        if (null !== $idempresa) {
            $sql .= " AND idempresa = " . static::database()->var2str($idempresa);
        }

        foreach (static::dataBase()->select($sql) as $item) {
            return (float)$item['total'];
        }

        return 0.0;
    }

    /**
     * Devuelve el riesgo actual de pedidos del cliente.
     *
     * @param string $codcliente
     * @param ?int $idempresa
     *
     * @return float
     */
    public static function getOrdersRisk(string $codcliente, ?int $idempresa = null): float
    {
        // comprobamos que la tabla pedidoscli existe
        if (!static::dataBase()->tableExists('pedidoscli')) {
            return 0.0;
        }

        $sql = "SELECT SUM(" . static::companyAmountSql('total', 'pedidoscli') . ") AS total FROM pedidoscli"
            . " WHERE codcliente = " . static::database()->var2str($codcliente)
            . " AND editable = true";
        if (null !== $idempresa) {
            $sql .= " AND idempresa = " . static::database()->var2str($idempresa);
        }

        foreach (static::dataBase()->select($sql) as $item) {
            return (float)$item['total'];
        }

        return 0.0;
    }

    /**
     * Devuelve la expresión SQL que convierte un importe a la divisa de la empresa.
     * Las tasas son respecto al euro, así que se divide entre la tasa del documento y se multiplica
     * por la de la divisa de la empresa (1 si es el euro).
     *
     * No se convierte si el documento está en la divisa de la empresa o su tasa está vacía, es 0 o negativa.
     *
     * @param string $amount columna con el importe
     * @param string $table tabla del documento, de donde se toman la divisa y la tasa
     *
     * @return string
     */
    protected static function companyAmountSql(string $amount, string $table): string
    {
        $company = Divisas::default();
        $companyRate = $company->tasaconv > 0 ? (float)$company->tasaconv : 1.0;

        return "CASE WHEN " . $table . ".coddivisa <> " . static::database()->var2str($company->coddivisa)
            . " AND " . $table . ".tasaconv > 0"
            . " THEN " . $amount . " * " . $companyRate . " / " . $table . ".tasaconv"
            . " ELSE " . $amount . " END";
    }

    protected static function database(): DataBase
    {
        if (null === self::$dataBase) {
            self::$dataBase = new DataBase();
            self::$dataBase->connect();
        }

        return self::$dataBase;
    }
}
