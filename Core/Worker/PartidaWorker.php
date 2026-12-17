<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2023-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Worker;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Template\WorkerClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\Asiento;
use FacturaScripts\Dinamic\Model\Partida;
use FacturaScripts\Dinamic\Model\Subcuenta;

/**
 * Recalcula los saldos de las partidas y los totales de la subcuenta asociada.
 *
 * El saldo de cada partida es el acumulado de la subcuenta por orden de fecha, número de asiento
 * e identificador. Un cambio en una partida solo altera los saldos desde la fecha de su asiento,
 * así que se recalculan desde esa fecha y no desde el principio. Si el asiento ya no existe
 * no se conoce la fecha, y se recalcula la subcuenta completa.
 *
 * También atiende el evento Model.Subcuenta.Recalculate, que indica la subcuenta y la fecha
 * desde la que recalcular: se envía al renumerar los asientos o al cambiar la fecha de uno.
 *
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class PartidaWorker extends WorkerClass
{
    /** Número de partidas que se leen en cada consulta. */
    const PAGE_SIZE = 10000;

    public function run(WorkEvent $event): bool
    {
        // detenemos la generación de eventos
        $this->preventNewEvents(['Model.Partida.Save']);

        // cargamos la subcuenta
        $subcuenta = new Subcuenta();
        if (false === $subcuenta->load($event->param('idsubcuenta'))) {
            return $this->done();
        }

        // recalculamos los saldos de las partidas desde la fecha del evento o, si no la tiene,
        // desde la fecha del asiento de la partida
        $date = $event->param('fecha');
        if (empty($date)) {
            $asiento = new Asiento();
            $date = $asiento->load($event->param('idasiento')) ? $asiento->fecha : null;
        }
        $this->updateBalances((int)$subcuenta->idsubcuenta, $date);

        // calculamos los totales de la subcuenta
        $db = new DataBase();
        $sql = 'SELECT SUM(debe) AS debe, SUM(haber) AS haber FROM ' . Partida::tableName()
            . ' WHERE idsubcuenta = ' . $db->var2str($subcuenta->idsubcuenta);
        $totals = $db->select($sql);
        $debe = (float)($totals[0]['debe'] ?? 0);
        $haber = (float)($totals[0]['haber'] ?? 0);
        $saldo = $debe - $haber;

        // actualizamos la subcuenta
        $diffDebe = abs($subcuenta->debe - $debe);
        $diffHaber = abs($subcuenta->haber - $haber);
        $diffSaldo = abs($subcuenta->saldo - $saldo);
        if ($diffDebe >= 0.009 || $diffHaber >= 0.009 || $diffSaldo >= 0.009) {
            $subcuenta->debe = Tools::round($debe);
            $subcuenta->haber = Tools::round($haber);
            $subcuenta->saldo = Tools::round($saldo);
            $subcuenta->disableAdditionalTest(true);
            $subcuenta->save();
        }

        return $this->done();
    }

    /**
     * Recalcula el saldo acumulado de las partidas de la subcuenta desde la fecha indicada,
     * o de todas si no se indica fecha.
     */
    protected function updateBalances(int $idsubcuenta, ?string $date): void
    {
        $db = new DataBase();
        $from = ' FROM ' . Partida::tableName() . ' p'
            . ' INNER JOIN ' . Asiento::tableName() . ' a ON p.idasiento = a.idasiento'
            . ' WHERE p.idsubcuenta = ' . $db->var2str($idsubcuenta);

        // el saldo inicial es la suma de las partidas anteriores a la fecha
        $saldo = 0.0;
        if ($date !== null) {
            $rows = $db->select('SELECT SUM(p.debe - p.haber) AS saldo' . $from . ' AND a.fecha < ' . $db->var2str($date));
            $saldo = (float)($rows[0]['saldo'] ?? 0);
            $from .= ' AND a.fecha >= ' . $db->var2str($date);
        }

        // leemos las partidas por bloques, continuando desde la última leída
        $last = null;
        do {
            $sql = 'SELECT p.idpartida, p.debe, p.haber, p.saldo, a.fecha, a.numero' . $from;
            if ($last !== null) {
                $fecha = $db->var2str($last['fecha']);
                $numero = $db->var2str($last['numero']);
                $sql .= ' AND (a.fecha > ' . $fecha
                    . ' OR (a.fecha = ' . $fecha . ' AND a.numero > ' . $numero . ')'
                    . ' OR (a.fecha = ' . $fecha . ' AND a.numero = ' . $numero
                    . ' AND p.idpartida > ' . $db->var2str($last['idpartida']) . '))';
            }
            $sql .= ' ORDER BY a.fecha ASC, a.numero ASC, p.idpartida ASC';

            $rows = $db->selectLimit($sql, static::PAGE_SIZE, 0);
            foreach ($rows as $row) {
                $last = $row;

                // calculamos y comprobamos el saldo
                $saldo += (float)$row['debe'] - (float)$row['haber'];
                if (abs((float)$row['saldo'] - $saldo) < 0.009) {
                    continue;
                }

                // actualizamos la partida
                $partida = new Partida();
                if ($partida->load($row['idpartida'])) {
                    $partida->saldo = Tools::round($saldo);
                    $partida->disableAdditionalTest(true);
                    $partida->save();
                }
            }
        } while (count($rows) === static::PAGE_SIZE);
    }
}
