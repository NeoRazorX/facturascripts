/*!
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

function widgetVarianteDraw(id, results) {
    const rows = [];

    results.forEach(function (element) {
        let descripcion = widgetVarianteDecodeHtml(element.descripcion || '');
        if (descripcion.length > 300) {
            descripcion = descripcion.substring(0, 300) + '...';
        }

        // Determinar la clase de color para el precio
        let priceClass = '';
        if (element.precio < 0) {
            priceClass = ' text-danger';
        } else if (element.precio == 0) {
            priceClass = ' text-warning';
        }

        // Determinar la clase de color para el stock
        let stockClass = '';
        if (element.stock < 0) {
            stockClass = ' text-danger';
        } else if (element.stock == 0) {
            stockClass = ' text-warning';
        }

        const match = widgetVarianteDecodeHtml(element.match);
        const referencia = widgetVarianteDecodeHtml(element.referencia || '');
        const $row = $('<tr/>', {
            class: 'clickableRow widget-variante-option'
        }).data('widget-variante-id', id)
            .data('widget-variante-value', match);

        const $link = $('<a/>', {
            class: 'widget-variante-link',
            href: element.url || '#',
            target: '_blank'
        }).append($('<i/>', {
            class: 'fa-solid fa-external-link-alt fa-fw'
        }));

        $row.append($('<td/>', {
            class: 'text-center'
        }).append($link));

        $row.append($('<td/>')
            .append($('<b/>').text(referencia))
            .append(document.createTextNode(' ' + descripcion)));

        $row.append($('<td/>', {
            class: 'text-end text-nowrap' + priceClass
        }).text(element.precio_str || ''));

        $row.append($('<td/>', {
            class: 'text-end text-nowrap' + stockClass
        }).text(element.stock_str || ''));

        rows.push($row[0]);
    });

    $("#list_" + id).empty().append(rows);
}

function widgetVarianteDecodeHtml(value) {
    if (value === null || value === undefined) {
        return '';
    }

    const textarea = document.createElement('textarea');
    textarea.innerHTML = String(value);
    return textarea.value;
}

// Objeto para almacenar la búsqueda en curso de cada instancia del widget
let widgetVarianteSearchRequests = {};

function widgetVarianteSearch(id, selected) {
    $("#list_" + id).empty().append(
        $('<tr/>').append($('<td/>', {
            class: 'text-center',
            colspan: 4
        }).append($('<div/>', {
            class: 'spinner-border spinner-border-sm text-primary',
            role: 'status'
        })))
    );

    let input = $("#" + id);
    let data = {
        action: 'widget-variante-search',
        active_tab: input.closest('form').find('input[name="activetab"]').val(),
        col_name: input.attr("name"),
        query: $("#modal_" + id + "_q").val(),
        codfabricante: $("#modal_" + id + "_fab").val(),
        codfamilia: $("#modal_" + id + "_fam").val(),
        sort: $("#modal_" + id + "_s").val(),
    };

    // en la carga inicial enviamos el valor actual para mostrarlo el primero
    if (selected) {
        data.selected = selected;
    }

    // cancelamos la búsqueda anterior para que no sobrescriba los resultados nuevos
    if (widgetVarianteSearchRequests[id]) {
        widgetVarianteSearchRequests[id].abort();
    }

    widgetVarianteSearchRequests[id] = $.ajax({
        method: "POST",
        url: window.location.href,
        data: data,
        dataType: "json",
        success: function (results) {
            widgetVarianteDraw(id, results);
        },
        error: function (msg, status) {
            if (status === 'abort') {
                return;
            }
            console.error('WidgetVariante AJAX error:', msg.status, msg.responseText);
            setAjaxErrorToast(msg);
        }
    });
}

// Objeto para almacenar los timeouts de cada instancia del widget
let widgetVarianteSearchTimeouts = {};

function widgetVarianteSearchKp(id, event) {
    // al cambiar el texto, la fila marcada ya no corresponde a la búsqueda
    $("#list_" + id).find("tr.table-active").removeClass("table-active");

    // Limpiar el timeout anterior si existe
    if (widgetVarianteSearchTimeouts[id]) {
        clearTimeout(widgetVarianteSearchTimeouts[id]);
    }

    // Crear un nuevo timeout para buscar después de 400ms
    widgetVarianteSearchTimeouts[id] = setTimeout(function() {
        widgetVarianteSearch(id);
    }, 400);
}

// En el buscador del modal: las flechas cambian la fila marcada e intro elige la marcada,
// o busca si no hay ninguna marcada
function widgetVarianteKeyDown(id, event) {
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        const $rows = $("#list_" + id).find("tr.widget-variante-option");
        let index = $rows.index($rows.filter(".table-active"));
        index += event.key === 'ArrowDown' ? 1 : -1;
        const $row = $rows.eq(Math.max(0, Math.min(index, $rows.length - 1)));
        $rows.removeClass("table-active");
        if ($row.length) {
            $row.addClass("table-active");
            $row[0].scrollIntoView({block: "nearest"});
        }
        return;
    }

    if (event.key !== 'Enter' || event.isComposing) {
        return;
    }

    // el campo está dentro del formulario: intro no debe enviarlo
    event.preventDefault();
    const $active = $("#list_" + id).find("tr.widget-variante-option.table-active").first();
    if ($active.length) {
        $active[0].click();
        return;
    }

    widgetVarianteSearch(id);
}

function widgetVarianteSelect(id, value) {
    $("#" + id).val(value);
    $("#modal_" + id).modal("hide");
    $("#modal_span_" + id).text(value);
}

// cargamos la lista la primera vez que se abre cada modal
$(document).on('show.bs.modal', '.widget-variante-modal', function () {
    const $modal = $(this);
    if ($modal.data('widget-variante-loaded')) {
        return;
    }

    $modal.data('widget-variante-loaded', true);
    const id = $modal.data('widget-variante-id');
    widgetVarianteSearch(id, $("#" + id).val());
});

$(document).on('click', '.widget-variante-option', function () {
    const value = $(this).data('widget-variante-value');
    widgetVarianteSelect(
        $(this).data('widget-variante-id'),
        (value === null || value === undefined) ? '' : String(value)
    );
});

$(document).on('click', '.widget-variante-link', function (event) {
    event.stopPropagation();
});
