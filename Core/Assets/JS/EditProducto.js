/*!
 * This file is part of FacturaScripts
 * Copyright (C) 2020-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

$(document).ready(function () {
    $(".calc-cost").change(function () {
        const coste = parseFloat($(this).val());
        const margen = parseFloat($(this.form.margen).val());
        if (margen > 0) {
            $(this.form.precio).val(coste * (100 + margen) / 100);
        }
    });
    $(".calc-margin").change(function () {
        const coste = parseFloat($(this.form.coste).val());
        const margen = parseFloat($(this).val());
        if (margen > 0) {
            $(this.form.precio).val(coste * (100 + margen) / 100);
        }
    });
    $(".calc-price").change(function () {
        $(this.form.margen).val(0);
    });

    $('#images-container').sortable({
        cursor: "move",
        tolerance: "pointer",
        opacity: 0.65,
        stop: (event, ui) => {

            const orden = Array.from(event.target.children).map(image => image.dataset.imageId);

            if (orden.length > 0) {

                const url = new URL(window.location.href);
                url.searchParams.append('action', 'sort-images');

                $.ajax({
                    method: "POST",
                    url,
                    data: {orden, multireqtoken: $('input[name="multireqtoken"]').first().val()},
                    dataType: "json",
                    success: function (data) {
                        if (data.status !== 'ok') {
                            alert(data.message);
                        }
                    },
                    error: function (msg) {
                        console.error('EditProducto AJAX error:', msg.status, msg.responseText);
                        setAjaxErrorToast(msg);
                    }
                });
            }
        },
    });
});


/* Generador de variantes */

function variantGeneratorOpen() {
    variantGeneratorStep(1);
    $('#variantGeneratorSearch').val('');
    $('#variantGeneratorAttributes').empty();
    variantGeneratorCount();
    bootstrap.Modal.getOrCreateInstance(document.getElementById('modalVariantGenerator')).show();

    variantGeneratorRequest('variant-attributes', {}, function (data) {
        const form = document.getElementById('formVariantGenerator');
        form.coste.value = data.coste;
        form.margen.value = data.margen;
        form.precio.value = data.precio;
        data.attributes.forEach(variantGeneratorAddAttribute);
        variantGeneratorCount();
    });
}

function variantGeneratorAddAttribute(attribute) {
    const container = $('#variantGeneratorAttributes');
    const header = $('<div class="d-flex align-items-center mb-2">')
        .append($('<strong class="me-auto">').text(attribute.name))
        .append($('<button type="button" class="btn btn-sm btn-link py-0" data-variant-check="1">').text(container.data('label-all')))
        .append($('<button type="button" class="btn btn-sm btn-link py-0" data-variant-check="0">').text(container.data('label-none')));

    const values = $('<div class="d-flex flex-wrap gap-1">');
    attribute.values.forEach(function (value) {
        const id = 'variantValue' + value.id;
        const item = $('<span class="variant-value">').data('search', value.name.toLowerCase());
        item.append($('<input type="checkbox" class="btn-check" autocomplete="off">')
            .attr('id', id).val(value.id).prop('checked', value.used));
        item.append($('<label class="btn btn-sm btn-outline-primary">').attr('for', id).text(value.name));
        values.append(item);
    });

    $('<div class="variant-attribute border rounded p-2 mb-2">')
        .data('search', attribute.name.toLowerCase())
        .append(header, values)
        .appendTo(container);
}

// en el paso 1 cuenta las combinaciones posibles; en el 2, las que se van a crear
function variantGeneratorCount() {
    if ($('#variantGeneratorNext').hasClass('d-none')) {
        const selected = $('#variantGeneratorRows input[type="checkbox"]:checked').length;
        $('#variantGeneratorCount').text(selected);
        $('#variantGeneratorSave').prop('disabled', selected === 0);
        return;
    }

    const counts = [];
    $('#variantGeneratorAttributes .variant-attribute').each(function () {
        const checked = $(this).find('.btn-check:checked').length;
        $(this).toggleClass('border-primary', checked > 0);
        if (checked > 0) {
            counts.push(checked);
        }
    });

    const form = $('#formVariantGenerator');
    const total = counts.length ? counts.reduce((a, b) => a * b, 1) : 0;
    const valid = total > 0 && total <= form.data('max-combinations') && counts.length <= form.data('max-attributes');
    $('#variantGeneratorCount')
        .text(counts.length > 1 ? counts.join(' × ') + ' = ' + total : total)
        .toggleClass('text-danger', total > 0 && !valid);
    $('#variantGeneratorNext').prop('disabled', !valid);
}

function variantGeneratorError(message) {
    $('#variantGeneratorError').text(message).toggleClass('d-none', !message);
    if (message) {
        $('#modalVariantGenerator .modal-body').scrollTop(0);
    }
}

function variantGeneratorRequest(action, data, success) {
    const form = $('#formVariantGenerator');
    const url = new URL(form.attr('action'), window.location.href);
    url.searchParams.set('action', action);

    variantGeneratorError('');
    const buttons = form.find('.modal-footer button').prop('disabled', true);
    $.ajax({
        method: 'POST',
        url: url,
        data: data,
        dataType: 'json',
        success: function (result) {
            buttons.prop('disabled', false);
            if (result.status === 'ok') {
                success(result);
                return;
            }
            variantGeneratorCount();
            variantGeneratorError(result.message);
        },
        error: function (msg) {
            buttons.prop('disabled', false);
            variantGeneratorCount();
            setAjaxErrorToast(msg);
        }
    });
}

function variantGeneratorRows(rows) {
    const body = $('#variantGeneratorRows').empty();
    rows.forEach(function (row) {
        const check = $('<input type="checkbox" class="form-check-input">')
            .prop({checked: !row.exists, disabled: row.exists})
            .attr('aria-label', row.description);
        const description = $('<td>').text(row.description);
        const reference = $('<input type="text" class="form-control form-control-sm" maxlength="30">')
            .val(row.reference).prop('disabled', row.exists);
        if (row.exists) {
            description.append($('<span class="badge bg-secondary ms-2">').text(body.data('label-exists')));
        }

        $('<tr>').data('values', row.values)
            .append($('<td>').append(check), description, $('<td>').append(reference))
            .appendTo(body);
    });
    $('#variantGeneratorAll').prop('checked', true);
}

function variantGeneratorStep(step) {
    $('#modalVariantGenerator [data-variant-step]').each(function () {
        $(this).toggleClass('d-none', $(this).data('variant-step') !== step);
    });
    variantGeneratorError('');
    variantGeneratorCount();
}

$(document).ready(function () {
    $('#variantGeneratorSearch').on('input', function () {
        const query = this.value.trim().toLowerCase();
        $('#variantGeneratorAttributes .variant-attribute').each(function () {
            // si coincide el atributo se muestran todos sus valores
            const all = $(this).data('search').includes(query);
            let visible = all;
            $(this).find('.variant-value').each(function () {
                const match = all || $(this).data('search').includes(query);
                $(this).toggleClass('d-none', !match);
                visible = visible || match;
            });
            $(this).toggleClass('d-none', !visible);
        });
    }).on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
        }
    });

    $('#variantGeneratorAttributes').on('change', '.btn-check', variantGeneratorCount)
        .on('click', '[data-variant-check]', function () {
            // solo los valores visibles, para poder combinarlo con el buscador
            $(this).closest('.variant-attribute').find('.variant-value:not(.d-none) .btn-check')
                .prop('checked', $(this).data('variant-check') === 1);
            variantGeneratorCount();
        });

    $('#variantGeneratorNext').click(function () {
        const values = $('#variantGeneratorAttributes .btn-check:checked').map((i, input) => parseInt(input.value)).get();
        variantGeneratorRequest('variant-combinations', {values: JSON.stringify(values)}, function (data) {
            variantGeneratorRows(data.rows);
            variantGeneratorStep(2);
        });
    });

    $('#variantGeneratorBack').click(() => variantGeneratorStep(1));

    $('#variantGeneratorAll').change(function () {
        $('#variantGeneratorRows input[type="checkbox"]:enabled').prop('checked', this.checked);
        variantGeneratorCount();
    });

    $('#variantGeneratorRows').on('change', 'input[type="checkbox"]', variantGeneratorCount);

    $('#formVariantGenerator').submit(function (event) {
        event.preventDefault();
        if ($('#variantGeneratorSave').hasClass('d-none') || $('#variantGeneratorSave').prop('disabled')) {
            return;
        }

        const rows = [];
        $('#variantGeneratorRows tr').each(function () {
            if ($(this).find('input[type="checkbox"]').is(':checked')) {
                rows.push({values: $(this).data('values'), reference: $(this).find('input[type="text"]').val()});
            }
        });

        variantGeneratorRequest('generate-variants', {
            coste: this.coste.value,
            margen: this.margen.value,
            multireqtoken: this.multireqtoken.value,
            precio: this.precio.value,
            rows: JSON.stringify(rows)
        }, () => {
            const url = new URL(this.action, window.location.href);
            url.searchParams.set('activetab', 'EditVariante');
            url.searchParams.set('action', 'save-ok');
            window.location.href = url.href;
        });
    });
});
