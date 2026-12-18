/*!
 * This file is part of FacturaScripts
 * Copyright (C) 2017-2026 Carlos Garcia Gomez  <carlos@facturascripts.com>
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

function listFilterAutocompleteGetData(formId, formData, term) {
    var rawForm = $("form[id=" + formId + "]").serializeArray();
    $.each(rawForm, function (i, input) {
        formData[input.name] = input.value;
    });
    formData["action"] = "autocomplete";
    formData["term"] = term;
    return formData;
}

function listFilterAutocompleteHighlight(container, text, term) {
    // resalta en negrita las coincidencias con el texto buscado, sin interpretar HTML
    text = String(text);
    var search = String(term || "").trim().toLowerCase();
    var lower = text.toLowerCase();
    var pos = 0;
    var idx = search === "" ? -1 : lower.indexOf(search, pos);
    while (idx !== -1) {
        container.append(document.createTextNode(text.substring(pos, idx)));
        container.append($("<strong>").text(text.substring(idx, idx + search.length)));
        pos = idx + search.length;
        idx = lower.indexOf(search, pos);
    }
    container.append(document.createTextNode(text.substring(pos)));
    return container;
}

function listFilterAutocompleteRenderItem(ul, item, term) {
    // la descripción a la izquierda y el código, más discreto, a la derecha
    var wrapper = $("<div>").addClass("d-flex justify-content-between align-items-center gap-3");
    if (item.key === null) {
        wrapper.append($("<span>").addClass("opacity-75").text(item.value));
        return $("<li>").append(wrapper).appendTo(ul);
    }

    wrapper.append(listFilterAutocompleteHighlight($("<span>"), item.value, term));
    if (String(item.key) !== String(item.value)) {
        wrapper.append(listFilterAutocompleteHighlight($("<span>").addClass("small opacity-75 text-nowrap"), item.key, term));
    }
    return $("<li>").append(wrapper).appendTo(ul);
}

$(document).ready(function () {
    $(".filter-autocomplete").each(function () {
        var data = {
            field: $(this).attr("data-field"),
            fieldcode: $(this).attr("data-fieldcode"),
            fieldsign: $(this).attr("data-fieldsign"),
            fieldtitle: $(this).attr("data-fieldtitle"),
            name: $(this).attr("data-name"),
            source: $(this).attr("data-source")
        };
        var formId = $(this).closest("form").attr("id");
        $(this).autocomplete({
            source: function (request, response) {
                $.ajax({
                    method: "POST",
                    url: window.location.href,
                    data: listFilterAutocompleteGetData(formId, data, request.term),
                    dataType: "json",
                    success: function (results) {
                        if (false === Array.isArray(results)) {
                            console.error('filter-autocomplete: invalid response', results);
                            setAjaxErrorToast({status: 200});
                            response([]);
                            return;
                        }

                        response(results);
                    },
                    error: function (msg, textStatus, errorThrown) {
                        // siempre hay que responder, o el campo se queda esperando resultados
                        response([]);

                        // una petición cancelada (al salir de la página, por ejemplo) no es un error
                        if (textStatus === 'abort') {
                            return;
                        }

                        console.error('filter-autocomplete AJAX error:', msg.status, textStatus, errorThrown, msg.responseText);
                        setAjaxErrorToast(msg);
                    }
                });
            },
            select: function (event, ui) {
                $("form[id=" + formId + "] input[name=" + data.name + "]").val(ui.item.key);
                // .form() era un método de jQuery UI que ya no existe
                $(this.form).trigger("submit");
            }
        }).autocomplete("instance")._renderItem = function (ul, item) {
            return listFilterAutocompleteRenderItem(ul, item, this.term);
        };
    });
});