/* Facturalo · panel de inicio: tarjetas y gráficas por periodo (mes / trimestre / año). Datos de FacturaloStats (JSON). Cada gráfica lleva su tabla alternativa. */
(function () {
    'use strict';
    var BLUE = '#152D56', RED = '#D60000', GREY = '#8C97AB', GREEN = '#1A7F37', INK = '#1C1C1C';
    var root = document.getElementById('flCharts');
    if (!root || typeof Chart === 'undefined') { return; }

    function eur(v, cur, compact, decimals) {
        try { return new Intl.NumberFormat('es-ES', {style: 'currency', currency: cur || 'EUR', maximumFractionDigits: decimals || 0, notation: compact ? 'compact' : 'standard'}).format(v); }
        catch (e) { return Math.round(v) + ' ' + cur; }
    }
    function el(id) { return document.getElementById(id); }
    function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function empty(card, msg) {
        card.querySelector('.fl-canvas').hidden = true;
        var p = card.querySelector('.fl-empty');
        p.textContent = msg || 'Aún no hay facturas';
        p.hidden = false;
    }
    function show(card) {
        card.querySelector('.fl-canvas').hidden = false;
        card.querySelector('.fl-empty').hidden = true;
    }
    // head = [título, col1, col2, ...]; rows = [[etiqueta, v1, v2, ...]]
    function table(id, head, rows) {
        el(id).innerHTML = '<caption>' + head[0] + '</caption><thead><tr>' + head.slice(1).map(function (h) {
            return '<th scope="col">' + h + '</th>';
        }).join('') + '</tr></thead><tbody>' + rows.map(function (r) {
            return '<tr><th scope="row">' + r[0] + '</th>' + r.slice(1).map(function (c) { return '<td>' + c + '</td>'; }).join('') + '</tr>';
        }).join('') + '</tbody>';
    }
    var MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    var NOMBRE = {month: ['Este mes', 'Mes anterior'], quarter: ['Este trimestre', 'Trimestre anterior'], year: ['Este año', 'Año anterior']};
    var BOXES = [
        ['sales', 'Ventas', 'border-success'],
        ['purchases', 'Compras', 'border-danger'],
        ['vatOut', 'IVA repercutido', 'border-primary'],
        ['vatIn', 'IVA soportado', 'border-secondary'],
        ['vatResult', 'Resultado IVA', 'border-warning']
    ];
    Chart.defaults.global.defaultFontFamily = getComputedStyle(document.body).fontFamily;
    Chart.defaults.global.defaultFontColor = INK;

    var charts = {};
    function draw(id, config) {
        if (charts[id]) { charts[id].destroy(); }
        charts[id] = new Chart(el(id), config);
    }
    function kill(id) {
        if (charts[id]) { charts[id].destroy(); delete charts[id]; }
    }

    function boxes(d) {
        var cur = d.currency, names = NOMBRE[d.period];
        BOXES.forEach(function (b) {
            var host = el('flBox-' + b[0]), t = d.totals[b[0]];
            if (!host) { return; }
            if (!t) { host.hidden = true; return; }
            host.hidden = false;
            var change = Math.abs(t.prev) > 0.00001 ? ((t.cur - t.prev) / Math.abs(t.prev)) * 100 : null;
            host.innerHTML = '<div class="card shadow-sm h-100"><div class="card-body border-top border-4 ' + b[2] + '">' +
                '<div class="d-flex justify-content-between align-items-start"><h2 class="h6 text-muted mb-2">' + b[1] + '</h2>' +
                (change === null ? '' : '<span class="badge bg-light text-dark"><i class="fa-solid fa-arrow-' + (change >= 0 ? 'up' : 'down') + ' me-1" aria-hidden="true"></i>' +
                    new Intl.NumberFormat('es-ES', {maximumFractionDigits: 1}).format(Math.abs(change)) + '%</span>') +
                '</div><div class="h4 mb-0' + (t.cur < 0 ? ' text-danger' : '') + '">' + eur(t.cur, cur, false, 2) + '</div>' +
                '<small class="text-muted">' + names[0] + '</small></div>' +
                '<div class="card-footer bg-transparent d-flex justify-content-between"><small class="text-muted">' + names[1] + '</small>' +
                '<small>' + eur(t.prev, cur, false, 2) + '</small></div></div>';
        });
    }

    function labelsOf(d) {
        return d.keys.map(function (k) { return d.group === 'day' ? k : MESES[+k.slice(5) - 1] + ' ' + k.slice(2, 4); });
    }

    function render(d) {
        var cur = d.currency, labels = labelsOf(d), s = d.series, hasBuy = !!s.purchases;
        var unit = d.group === 'day' ? 'Día' : 'Mes';
        boxes(d);

        // 1) ventas y compras (sin IVA)
        var c1 = el('flChartMonthly').closest('.fl-chart');
        var any = s.sales.concat(s.purchases || []).some(function (x) { return x !== 0; });
        if (!any) {
            kill('flChartMonthly'); empty(c1);
        } else {
            show(c1);
            var ds = [{label: 'Ventas', data: s.sales, backgroundColor: BLUE}];
            if (hasBuy) { ds.push({label: 'Compras', data: s.purchases, backgroundColor: GREY}); }
            draw('flChartMonthly', {
                type: 'bar',
                data: {labels: labels, datasets: ds},
                options: {maintainAspectRatio: false, legend: {display: hasBuy, position: 'bottom'},
                    scales: {yAxes: [{ticks: {beginAtZero: true, callback: function (v) { return eur(v, cur, true); }}}]},
                    tooltips: {callbacks: {label: function (t, data) { return data.datasets[t.datasetIndex].label + ': ' + eur(t.yLabel, cur, false, 2); }}}}
            });
            table('flTableMonthly', ['Ventas' + (hasBuy ? ' y compras' : '') + ' (sin IVA)', unit, 'Ventas'].concat(hasBuy ? ['Compras'] : []),
                labels.map(function (l, i) { return [l, eur(s.sales[i], cur)].concat(hasBuy ? [eur(s.purchases[i], cur)] : []); }));
        }

        // 2) IVA repercutido, soportado y resultado
        var cv = el('flChartVat').closest('.fl-chart');
        var anyVat = s.vatOut.concat(s.vatIn || []).some(function (x) { return x !== 0; });
        if (!anyVat) {
            kill('flChartVat'); empty(cv, 'Aún no hay IVA en este periodo');
        } else {
            show(cv);
            var dv = [{label: 'IVA repercutido', data: s.vatOut, backgroundColor: BLUE}];
            if (hasBuy) {
                dv.push({label: 'IVA soportado', data: s.vatIn, backgroundColor: GREY});
                dv.push({label: 'Resultado IVA', data: s.vatResult, type: 'line', borderColor: RED, backgroundColor: RED, fill: false, lineTension: 0, pointRadius: 3});
            }
            draw('flChartVat', {
                type: 'bar',
                data: {labels: labels, datasets: dv},
                options: {maintainAspectRatio: false, legend: {position: 'bottom'},
                    scales: {yAxes: [{ticks: {beginAtZero: true, callback: function (v) { return eur(v, cur, true); }}}]},
                    tooltips: {callbacks: {label: function (t, data) { return data.datasets[t.datasetIndex].label + ': ' + eur(t.yLabel, cur, false, 2); }}}}
            });
            table('flTableVat', ['IVA repercutido, soportado y resultado', unit, 'Repercutido'].concat(hasBuy ? ['Soportado', 'Resultado'] : []),
                labels.map(function (l, i) {
                    return [l, eur(s.vatOut[i], cur)].concat(hasBuy ? [eur(s.vatIn[i], cur), eur(s.vatResult[i], cur)] : []);
                }));
        }

        // 3) estado de facturas
        var st = d.status, c2 = el('flChartStatus').closest('.fl-chart');
        var vals = [st.paid, st.pending, st.overdue], names = ['Cobradas', 'Pendientes', 'Vencidas'];
        if (!(vals[0] + vals[1] + vals[2])) {
            kill('flChartStatus'); empty(c2);
        } else {
            show(c2);
            draw('flChartStatus', {
                type: 'doughnut',
                data: {labels: names, datasets: [{data: vals, backgroundColor: [BLUE, GREY, RED], borderWidth: 2}]},
                options: {maintainAspectRatio: false, cutoutPercentage: 62, legend: {position: 'bottom'}}
            });
            table('flTableStatus', ['Facturas por estado', 'Estado', 'Facturas'],
                names.map(function (n, i) { return [n, vals[i]]; }));
        }

        // 4) top clientes
        var t = d.top, c3 = el('flChartTop').closest('.fl-chart');
        if (!t.length) {
            kill('flChartTop'); empty(c3);
        } else {
            show(c3);
            draw('flChartTop', {
                type: 'horizontalBar',
                data: {labels: t.map(function (x) { return x.name.length > 20 ? x.name.slice(0, 19) + '…' : x.name; }), datasets: [{data: t.map(function (x) { return x.total; }), backgroundColor: BLUE}]},
                options: {maintainAspectRatio: false, legend: {display: false},
                    scales: {xAxes: [{ticks: {beginAtZero: true, callback: function (v) { return eur(v, cur, true); }}}]},
                    tooltips: {callbacks: {label: function (x) { return eur(x.xLabel, cur); }}}}
            });
            table('flTableTop', ['Top 5 clientes por facturación', 'Cliente', 'Facturado'],
                t.map(function (x) { return [esc(x.name), eur(x.total, cur)]; }));
        }
    }

    function fail() {
        root.querySelectorAll('.fl-chart').forEach(function (c) { empty(c, 'No se han podido cargar los datos. Recarga la página.'); });
    }

    function load(period) {
        document.querySelectorAll('#flPeriod button').forEach(function (b) {
            var on = b.getAttribute('data-period') === period;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        fetch('FacturaloStats?period=' + encodeURIComponent(period), {credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
            .then(function (d) { try { render(d); } catch (e) { fail(); } })
            .catch(fail);
    }

    document.querySelectorAll('#flPeriod button').forEach(function (b) {
        b.addEventListener('click', function () { load(b.getAttribute('data-period')); });
    });
    load('month');
})();
