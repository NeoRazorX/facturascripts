<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2023-2025 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\DbQuery;
use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Template\WorkerClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Model\Partida;
use FacturaScripts\Dinamic\Model\Subcuenta;

/**
 * Recalcula los saldos de las partidas y los totales de la subcuenta asociada.
 *
 * El recálculo recorre la subcuenta completa, así que antes de empezar marca como realizados el resto de
 * eventos pendientes de la misma subcuenta: N cambios en una subcuenta suponen un solo recálculo.
 *
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class PartidaWorker extends WorkerClass
{
    /** @var int Número de partidas que se leen en cada bloque. */
    const LIMIT = 1000;

    /**
     * Recalcula el saldo acumulado de cada partida de la subcuenta del evento y sus totales.
     *
     * @param WorkEvent $event
     *
     * @return bool
     */
    public function run(WorkEvent $event): bool
    {
        // detenemos la generación de eventos
        $this->preventNewEvents(['Model.Partida.Save']);

        // cargamos la subcuenta
        $subcuenta = new Subcuenta();
        if (false === $subcuenta->load($event->param('idsubcuenta'))) {
            return $this->done();
        }

        // el recálculo es completo, así que cubre los demás eventos pendientes de esta subcuenta
        $this->mergePendingEvents($event, ['Model.Partida.Save', 'Model.Partida.Delete'], ['idsubcuenta']);

        // inicializamos las variables
        $debe = 0.0;
        $haber = 0.0;
        $saldo = 0.0;

        // leemos las partidas de la subcuenta por bloques, continuando desde la última leída
        $last = null;
        do {
            $rows = $this->getPartidas($subcuenta->idsubcuenta, $last);
            foreach ($rows as $row) {
                // sumamos el debe y el haber
                $debe += (float)$row['debe'];
                $haber += (float)$row['haber'];

                // calculamos y comprobamos el saldo
                $saldo += (float)$row['debe'] - (float)$row['haber'];
                if (abs((float)$row['saldo'] - $saldo) < 0.009) {
                    continue;
                }

                // actualizamos la partida
                $partida = new Partida();
                if (false === $partida->load($row['idpartida'])) {
                    continue;
                }
                $partida->saldo = Tools::round($saldo);
                $partida->disableAdditionalTest(true);
                $partida->save();
            }

            $last = empty($rows) ? $last : end($rows);
        } while (count($rows) === static::LIMIT);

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
     * Devuelve el siguiente bloque de partidas de la subcuenta, ordenadas por fecha, número de asiento e id.
     *
     * En lugar de paginar con OFFSET (que obliga a la base de datos a recorrer y ordenar todas las partidas
     * anteriores en cada bloque), continúa a partir de la última partida leída: (fecha, numero, idpartida) > último.
     *
     * @param int $idsubcuenta
     * @param array|null $last última partida leída o null para empezar desde el principio.
     *
     * @return array
     */
    protected function getPartidas(int $idsubcuenta, ?array $last): array
    {
        $where = [Where::eq('partidas.idsubcuenta', $idsubcuenta)];
        if (null !== $last) {
            $where[] = Where::sub([
                Where::gt('asientos.fecha', $last['fecha']),
                Where::orSub([
                    Where::eq('asientos.fecha', $last['fecha']),
                    Where::gt('asientos.numero', (int)$last['numero']),
                ]),
                Where::orSub([
                    Where::eq('asientos.fecha', $last['fecha']),
                    Where::eq('asientos.numero', (int)$last['numero']),
                    Where::gt('partidas.idpartida', (int)$last['idpartida']),
                ]),
            ]);
        }

        return DbQuery::table('partidas')
            ->select('partidas.idpartida, partidas.debe, partidas.haber, partidas.saldo, asientos.fecha, asientos.numero')
            ->join('asientos', 'partidas.idasiento', 'asientos.idasiento')
            ->where($where)
            ->orderMulti(['asientos.fecha' => 'ASC', 'asientos.numero' => 'ASC', 'partidas.idpartida' => 'ASC'])
            ->limit(static::LIMIT)
            ->get();
    }
}
