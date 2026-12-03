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
use FacturaScripts\Core\DbQuery;
use FacturaScripts\Core\Model\WorkEvent;
use FacturaScripts\Core\Template\WorkerClass;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Core\WorkQueue;
use FacturaScripts\Dinamic\Model\Partida;
use FacturaScripts\Dinamic\Model\Subcuenta;

/**
 * Recalcula los saldos de las partidas y los totales de la subcuenta asociada.
 *
 * Como cada recálculo recorre todas las partidas de la subcuenta, los eventos pendientes
 * de la misma subcuenta que ya estaban en la cola al empezar se marcan como realizados
 * al terminar: el recálculo ya incluye sus cambios.
 *
 * @author Daniel Fernández Giménez <contacto@danielfg.es>
 */
class PartidaWorker extends WorkerClass
{
    /** Eventos que procesa este worker y que se pueden agrupar por subcuenta. */
    const EVENT_NAMES = ['Model.Partida.Delete', 'Model.Partida.Save'];

    /** Número máximo de eventos pendientes que se agrupan en cada ejecución. */
    const MAX_MERGED_EVENTS = 5000;

    /** Número de partidas que se leen o corrigen en cada consulta. */
    const PAGE_SIZE = 1000;

    /** @var DataBase */
    private $db;

    public function run(WorkEvent $event): bool
    {
        // detenemos la generación de eventos
        $this->preventNewEvents(['Model.Partida.Save']);

        // cargamos la subcuenta
        $subcuenta = new Subcuenta();
        if (false === $subcuenta->load($event->param('idsubcuenta'))) {
            return $this->done();
        }

        $this->db = new DataBase();

        // buscamos los eventos pendientes de esta misma subcuenta que ya están en la cola.
        // Hay que leerlos ANTES de recalcular, para que solo se den por hechos los eventos
        // cuyos cambios ya estaban guardados cuando empezamos a leer las partidas
        $pendingIds = $this->getPendingEventIds($event, (int)$subcuenta->idsubcuenta);

        // recalculamos los saldos de las partidas
        $this->supportsWindowFunctions() ?
            $this->updateBalancesSql((int)$subcuenta->idsubcuenta) :
            $this->updateBalancesLoop((int)$subcuenta->idsubcuenta);

        // calculamos los totales de la subcuenta
        $sql = 'SELECT SUM(debe) AS debe, SUM(haber) AS haber FROM partidas'
            . ' WHERE idsubcuenta = ' . $this->db->var2str($subcuenta->idsubcuenta);
        $totals = $this->db->select($sql);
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

        // los eventos pendientes de esta subcuenta ya están incluidos en este recálculo
        $this->markEventsDone($pendingIds);

        return $this->done();
    }

    /**
     * Devuelve true si los eventos de las partidas solamente los procesa este worker.
     * Si algún plugin ha añadido otro worker para esos eventos, no podemos darlos por hechos.
     */
    protected function canMergeEvents(): bool
    {
        foreach (WorkQueue::getWorkersList() as $info) {
            foreach (self::EVENT_NAMES as $name) {
                if (WorkQueue::matchEvent($info['event'], $name) && $info['name'] !== 'PartidaWorker') {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Devuelve los id de los eventos pendientes de las partidas de esta subcuenta,
     * sin incluir el evento actual.
     */
    protected function getPendingEventIds(WorkEvent $event, int $idsubcuenta): array
    {
        if (false === $this->canMergeEvents()) {
            return [];
        }

        // filtramos en la base de datos por el texto del parámetro idsubcuenta (puede estar
        // guardado como número o como texto) y luego lo comprobamos decodificando el json
        $rows = DbQuery::table(WorkEvent::tableName())
            ->select('id, params')
            ->whereEq('done', false)
            ->whereNotEq('id', $event->id)
            ->whereIn('name', self::EVENT_NAMES)
            ->where([
                Where::sub([
                    Where::like('params', '%"idsubcuenta":' . $idsubcuenta . ',%'),
                    Where::orLike('params', '%"idsubcuenta":' . $idsubcuenta . '}%'),
                    Where::orLike('params', '%"idsubcuenta":"' . $idsubcuenta . '"%'),
                ])
            ])
            ->orderBy('id', 'ASC')
            ->limit(self::MAX_MERGED_EVENTS)
            ->get();

        $ids = [];
        foreach ($rows as $row) {
            $params = json_decode($row['params'] ?? '', true);
            if (is_array($params) && (int)($params['idsubcuenta'] ?? 0) === $idsubcuenta) {
                $ids[] = (int)$row['id'];
            }
        }

        return $ids;
    }

    /** Marca como realizados los eventos indicados. */
    protected function markEventsDone(array $ids): void
    {
        foreach (array_chunk($ids, self::PAGE_SIZE) as $chunk) {
            DbQuery::table(WorkEvent::tableName())
                ->whereIn('id', $chunk)
                ->whereEq('done', false)
                ->update([
                    'done' => true,
                    'done_date' => Tools::dateTime(),
                    'execution_time' => 0,
                    'workers' => 1,
                    'worker_list' => 'PartidaWorker',
                ]);
        }
    }

    /**
     * Las funciones de ventana (SUM() OVER) están disponibles en PostgreSQL,
     * MySQL 8.0 o superior y MariaDB 10.2 o superior.
     */
    protected function supportsWindowFunctions(): bool
    {
        if ($this->db->type() === 'postgresql') {
            return true;
        }

        $version = $this->db->version();
        if (preg_match('/(\d+\.\d+\.\d+)-mariadb/i', $version, $matches)) {
            return version_compare($matches[1], '10.2.0', '>=');
        }

        if (preg_match('/^(\d+\.\d+\.\d+)/', $version, $matches)) {
            return version_compare($matches[1], '8.0.0', '>=');
        }

        return false;
    }

    /** Guarda el nuevo saldo de una partida. */
    protected function updateBalance(int $idpartida, float $saldo): bool
    {
        $partida = new Partida();
        if (false === $partida->load($idpartida)) {
            return false;
        }

        $partida->saldo = Tools::round($saldo);
        $partida->disableAdditionalTest(true);
        return $partida->save();
    }

    /**
     * Recorre todas las partidas de la subcuenta en orden y calcula el saldo acumulado en PHP.
     * Para bases de datos sin funciones de ventana. Pagina por la clave de ordenación
     * (fecha, numero, idpartida) en lugar de usar OFFSET.
     */
    protected function updateBalancesLoop(int $idsubcuenta): void
    {
        $saldo = 0.0;
        $last = null;

        do {
            $sql = 'SELECT p.idpartida, p.debe, p.haber, p.saldo, a.fecha, a.numero'
                . ' FROM partidas p LEFT JOIN asientos a ON p.idasiento = a.idasiento'
                . ' WHERE p.idsubcuenta = ' . $this->db->var2str($idsubcuenta);
            if ($last !== null) {
                $fecha = $this->db->var2str($last['fecha']);
                $numero = $this->db->var2str($last['numero']);
                $id = $this->db->var2str($last['idpartida']);
                $sql .= ' AND (a.fecha > ' . $fecha
                    . ' OR (a.fecha = ' . $fecha . ' AND a.numero > ' . $numero . ')'
                    . ' OR (a.fecha = ' . $fecha . ' AND a.numero = ' . $numero . ' AND p.idpartida > ' . $id . '))';
            }
            $sql .= ' ORDER BY a.fecha ASC, a.numero ASC, p.idpartida ASC';

            $rows = $this->db->selectLimit($sql, self::PAGE_SIZE, 0);
            foreach ($rows as $row) {
                $saldo += (float)$row['debe'] - (float)$row['haber'];
                if (abs((float)$row['saldo'] - $saldo) >= 0.009) {
                    $this->updateBalance((int)$row['idpartida'], $saldo);
                }
                $last = $row;
            }
        } while (count($rows) === self::PAGE_SIZE);
    }

    /**
     * La base de datos calcula el saldo acumulado de todas las partidas en una sola consulta
     * y devuelve únicamente las que tienen un saldo incorrecto.
     */
    protected function updateBalancesSql(int $idsubcuenta): void
    {
        $sql = 'SELECT t.idpartida, t.saldo_calc FROM ('
            . 'SELECT p.idpartida, COALESCE(p.saldo, 0) AS saldo,'
            . ' SUM(p.debe - p.haber) OVER (ORDER BY a.fecha ASC, a.numero ASC, p.idpartida ASC'
            . ' ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW) AS saldo_calc'
            . ' FROM partidas p LEFT JOIN asientos a ON p.idasiento = a.idasiento'
            . ' WHERE p.idsubcuenta = ' . $this->db->var2str($idsubcuenta)
            . ') t WHERE ABS(t.saldo - t.saldo_calc) >= 0.009'
            . ' ORDER BY t.idpartida ASC';

        // corregimos las partidas por bloques, hasta que no quede ninguna mal
        // o hasta que en un bloque no se haya podido corregir ninguna
        do {
            $updated = 0;
            $rows = $this->db->selectLimit($sql, self::PAGE_SIZE, 0);
            foreach ($rows as $row) {
                if ($this->updateBalance((int)$row['idpartida'], (float)$row['saldo_calc'])) {
                    $updated++;
                }
            }
        } while (count($rows) === self::PAGE_SIZE && $updated > 0);
    }
}
