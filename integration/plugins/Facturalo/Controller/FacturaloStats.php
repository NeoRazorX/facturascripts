<?php
namespace FacturaScripts\Plugins\Facturalo\Controller;

use FacturaScripts\Core\Base\Controller;
use FacturaScripts\Core\Response;

/**
 * Datos agregados para las gráficas del inicio (JSON). Solo usuarios con acceso a las facturas de cliente;
 * siempre filtrado por la empresa del usuario y, si su rol es «solo sus datos», por su nick.
 */
class FacturaloStats extends Controller
{
    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'reports';
        $data['title'] = 'Facturizate stats';
        $data['icon'] = 'fa-solid fa-chart-column';
        $data['showonmenu'] = false;
        return $data;
    }

    public function privateCore(&$response, $user, $permissions)
    {
        // El permiso real es el de ver facturas (no exigimos una fila propia en los roles).
        $this->response = &$response;
        $this->user = $user;
        $this->setTemplate(false);
        $this->setCompany($user->idempresa);
        $response->header('Cache-Control', 'no-store');

        if (false === $user->can('ListFacturaCliente')) {
            $response->setHttpCode(Response::HTTP_FORBIDDEN)->json(['error' => 'forbidden']);
            return;
        }

        try {
            $response->json($this->build());
        } catch (\Throwable $e) {
            $response->setHttpCode(Response::HTTP_INTERNAL_SERVER_ERROR)->json(['error' => 'stats-failed']);
        }
    }

    /** Filtro de empresa y, si el rol es «solo sus datos», de nick, para una página de listado. */
    private function whereFor(string $page): string
    {
        $db = $this->dataBase;
        $where = 'f.idempresa = ' . $db->var2str($this->empresa->idempresa);
        if ($this->user->can($page, 'only-owner-data')) {
            $where .= ' AND f.nick = ' . $db->var2str($this->user->nick);
        }
        return $where;
    }

    /**
     * Neto e IVA (+ recargo) por día (periodo mensual) o por mes, dentro de [$from, $to).
     * @return array<string, array{net: float, tax: float}>
     */
    private function grouped(string $table, string $where, string $from, string $to, bool $byDay): array
    {
        $db = $this->dataBase;
        $rows = $db->select('SELECT EXTRACT(YEAR FROM f.fecha) AS y, EXTRACT(MONTH FROM f.fecha) AS m, EXTRACT(DAY FROM f.fecha) AS d,'
            . ' SUM(f.neto) AS n, SUM(f.totaliva + f.totalrecargo) AS t FROM ' . $table . ' f WHERE ' . $where
            . ' AND f.fecha >= ' . $db->var2str($from) . ' AND f.fecha < ' . $db->var2str($to)
            . ' GROUP BY EXTRACT(YEAR FROM f.fecha), EXTRACT(MONTH FROM f.fecha), EXTRACT(DAY FROM f.fecha)');
        $out = [];
        foreach ($rows as $r) {
            $key = $byDay ? (string)(int)$r['d'] : sprintf('%04d-%02d', $r['y'], $r['m']);
            $out[$key] = [
                'net' => ($out[$key]['net'] ?? 0) + (float)$r['n'],
                'tax' => ($out[$key]['tax'] ?? 0) + (float)$r['t'],
            ];
        }
        return $out;
    }

    private function build(): array
    {
        $db = $this->dataBase;
        $where = $this->whereFor('ListFacturaCliente');

        // periodo elegido: mes, trimestre o año en curso, y el anterior para comparar
        $period = $this->request->query('period', 'month');
        if ('quarter' === $period) {
            $from = date('Y-') . sprintf('%02d-01', intdiv((int)date('n') - 1, 3) * 3 + 1);
            $to = date('Y-m-d', strtotime($from . ' +3 months'));
            $prevFrom = date('Y-m-d', strtotime($from . ' -3 months'));
        } elseif ('year' === $period) {
            $from = date('Y-01-01');
            $to = date('Y-01-01', strtotime('+1 year'));
            $prevFrom = date('Y-01-01', strtotime('-1 year'));
        } else {
            $period = 'month';
            $from = date('Y-m-01');
            $to = date('Y-m-01', strtotime('+1 month'));
            $prevFrom = date('Y-m-01', strtotime('-1 month'));
        }

        $byDay = 'month' === $period;
        $keys = [];
        if ($byDay) {
            for ($d = 1, $n = (int)date('t', strtotime($from)); $d <= $n; $d++) {
                $keys[] = (string)$d;
            }
        } else {
            for ($t = strtotime($from); $t < strtotime($to); $t = strtotime(date('Y-m-d', $t) . ' +1 month')) {
                $keys[] = date('Y-m', $t);
            }
        }

        $canBuy = $this->user->can('ListFacturaProveedor');
        $sources = ['sales' => ['facturascli', $where]];
        if ($canBuy) {
            $sources['purchases'] = ['facturasprov', $this->whereFor('ListFacturaProveedor')];
        }

        $cur = $prev = [];
        foreach ($sources as $name => [$table, $w]) {
            $cur[$name] = $this->grouped($table, $w, $from, $to, $byDay);
            $prev[$name] = $this->grouped($table, $w, $prevFrom, $from, false);
        }
        $sum = function (array $rows, string $field): float {
            return round(array_sum(array_column($rows, $field)), 2);
        };
        $serie = function (string $name, string $field) use ($keys, $cur): array {
            return array_map(function ($k) use ($name, $field, $cur) {
                return round($cur[$name][$k][$field] ?? 0, 2);
            }, $keys);
        };

        $series = ['sales' => $serie('sales', 'net'), 'vatOut' => $serie('sales', 'tax')];
        $totals = [
            'sales' => ['cur' => $sum($cur['sales'], 'net'), 'prev' => $sum($prev['sales'], 'net')],
            'vatOut' => ['cur' => $sum($cur['sales'], 'tax'), 'prev' => $sum($prev['sales'], 'tax')],
        ];
        if ($canBuy) {
            $series['purchases'] = $serie('purchases', 'net');
            $series['vatIn'] = $serie('purchases', 'tax');
            $series['vatResult'] = array_map(function ($o, $i) {
                return round($o - $i, 2);
            }, $series['vatOut'], $series['vatIn']);
            $totals['purchases'] = ['cur' => $sum($cur['purchases'], 'net'), 'prev' => $sum($prev['purchases'], 'net')];
            $totals['vatIn'] = ['cur' => $sum($cur['purchases'], 'tax'), 'prev' => $sum($prev['purchases'], 'tax')];
            $totals['vatResult'] = [
                'cur' => round($totals['vatOut']['cur'] - $totals['vatIn']['cur'], 2),
                'prev' => round($totals['vatOut']['prev'] - $totals['vatIn']['prev'], 2),
            ];
        }

        // estado y top clientes del mismo periodo
        $today = date('Y-m-d');
        $period_sql = ' AND f.fecha >= ' . $db->var2str($from) . ' AND f.fecha < ' . $db->var2str($to);

        // estado de las facturas: cobrada / vencida (algún recibo impagado ya vencido) / pendiente
        $st = $db->select('SELECT SUM(CASE WHEN f.pagada THEN 1 ELSE 0 END) AS paid,'
            . ' SUM(CASE WHEN f.pagada THEN 0 WHEN EXISTS (SELECT 1 FROM recibospagoscli r WHERE r.idfactura = f.idfactura'
            . ' AND r.pagado = FALSE AND r.vencimiento < ' . $db->var2str($today) . ') THEN 1 ELSE 0 END) AS overdue,'
            . ' COUNT(*) AS total FROM facturascli f WHERE ' . $where . $period_sql)[0] ?? [];
        $paid = (int)($st['paid'] ?? 0);
        $overdue = (int)($st['overdue'] ?? 0);
        $total = (int)($st['total'] ?? 0);

        // top 5 clientes por facturación (neto)
        $top = [];
        foreach ($db->select('SELECT f.codcliente, MAX(f.nombrecliente) AS nombre, SUM(f.neto) AS t FROM facturascli f WHERE '
            . $where . $period_sql . ' GROUP BY f.codcliente ORDER BY t DESC LIMIT 5') as $r) {
            $top[] = ['name' => (string)$r['nombre'], 'total' => round((float)$r['t'], 2)];
        }

        return [
            'currency' => $this->empresa->coddivisa ?? 'EUR',
            'period' => $period,
            'group' => $byDay ? 'day' : 'month',
            'keys' => $keys,
            'series' => $series,
            'totals' => $totals,
            'status' => ['paid' => $paid, 'overdue' => $overdue, 'pending' => max(0, $total - $paid - $overdue)],
            'top' => $top,
        ];
    }
}
