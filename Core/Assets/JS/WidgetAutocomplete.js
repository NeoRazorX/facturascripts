/*!
 * This file is part of FacturaScripts
 * Copyright (C) 2017-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

function widgetAutocompleteClear(button) {
    // quita el valor seleccionado sin enviar el formulario
    var group = button.closest(".input-group");
    var input = group.querySelector("input[data-field]");
    button.form.elements[input.dataset.field].value = "";
    input.value = "";

    // sin valor, en lugar del botón se muestra la lupa
    var icon = document.createElement("span");
    icon.className = "input-group-text";
    icon.innerHTML = '<i class="fa-solid fa-search fa-fw"></i>';
    group.replaceChild(icon, button);

    input.focus();
    return false;
}

function widgetAutocompleteGetData(formId, formData, term) {
    var rawForm = $("form[id=" + formId + "]").serializeArray();
    $.each(rawForm, function (i, input) {
        formData[input.name] = input.value;
    });
    formData["action"] = "autocomplete";
    formData["term"] = term;
    return formData;
}

function widgetAutocompleteHighlight(container, text, term) {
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

function widgetAutocompleteRenderItem(ul, item, term, codeFirst) {
    // la descripción a la izquierda y el código, más discreto, a la derecha
    var wrapper = $("<div>").addClass("d-flex justify-content-between align-items-center gap-3");
    if (item.key === null) {
        wrapper.append($("<span>").addClass("opacity-75").text(item.value));
        return $("<li>").append(wrapper).appendTo(ul);
    }

    if (codeFirst) {
        // para descripciones largas: primero el código y después la descripción recortada,
        // con un ancho máximo para que no ocupe toda la pantalla
        ul.css("max-width", "min(40rem, 95vw)");
        wrapper.removeClass("justify-content-between");
        wrapper.append(widgetAutocompleteHighlight($("<span>").addClass("text-nowrap"), item.key, term));
        if (item.extra) {
            // dato adicional, como la referencia del proveedor
            var extra = $("<span>").addClass("badge text-bg-light border fw-normal text-nowrap");
            if (item.extraIcon) {
                extra.append($("<i>").addClass(item.extraIcon + " me-1").attr("aria-hidden", "true"));
            }
            wrapper.append(widgetAutocompleteHighlight(extra, item.extra, term));
        }
        if (String(item.key) !== String(item.value)) {
            wrapper.append(widgetAutocompleteHighlight(
                $("<span>").addClass("small opacity-75 text-truncate").css("min-width", 0).attr("title", item.value),
                item.value,
                term
            ));
        }
        return $("<li>").append(wrapper).appendTo(ul);
    }

    wrapper.append(widgetAutocompleteHighlight($("<span>"), item.value, term));
    if (String(item.key) !== String(item.value)) {
        wrapper.append(widgetAutocompleteHighlight($("<span>").addClass("small opacity-75 text-nowrap"), item.key, term));
    }
    return $("<li>").append(wrapper).appendTo(ul);
}

$(document).ready(function () {
    $(".widget-autocomplete").each(function () {
        var data = {
            field: $(this).attr("data-field"),
            fieldcode: $(this).attr("data-fieldcode"),
            fieldfilter: $(this).attr("data-fieldfilter"),
            fieldsign: $(this).attr("data-fieldsign"),
            fieldtitle: $(this).attr("data-fieldtitle"),
            source: $(this).attr("data-source"),
            strict: $(this).attr("data-strict")
        };
        var formId = $(this).closest("form").attr("id");
        $(this).autocomplete({
            source: function (request, response) {
                $.ajax({
                    method: "POST",
                    url: window.location.href,
                    data: widgetAutocompleteGetData(formId, data, request.term),
                    dataType: "json",
                    success: function (results) {
                        if (false === Array.isArray(results)) {
                            console.error('widget-autocomplete: invalid response', results);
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

                        console.error('widget-autocomplete AJAX error:', msg.status, textStatus, errorThrown, msg.responseText);
                        setAjaxErrorToast(msg);
                    }
                });
            },
            select: function (event, ui) {
                if (ui.item.key === null) {
                    // el aviso de que no hay resultados no es un valor seleccionable
                    return false;
                }
                $("form[id=" + formId + "] input[name=" + data.field + "]").val(ui.item.key);
            },
            focus: function (event, ui) {
                // al recorrer la lista con el teclado no escribimos el aviso en el campo
                return ui.item.key !== null;
            },
            open: function (event, ui) {
                $(this).autocomplete('widget').css('z-index', 1500);
                return false;
            }
        }).autocomplete("instance")._renderItem = function (ul, item) {
            return widgetAutocompleteRenderItem(ul, item, this.term);
        };

        // si el usuario vacía el campo, también quitamos el valor seleccionado
        // para que al guardar no se conserve el anterior
        $(this).on("input", function (event) {
            if (event.target.value === "") {
                $("form[id=" + formId + "] input[name=" + data.field + "]").val("");
            }
        });

        // cuando el modo estricto se encuentra deshabilitado
        // actualizamos el valor del input mientras escribe
        // por si el usuario no encuentra ningún item en el select
        // pueda pulsar tab o cambiar a otro input sin tener que
        // seleccionar ninguna opcion(ni si quiera la opción de su propia busqueda)
        $(this).on("keyup", function (event) {
            if(data.strict === "0" && event.key !== "Enter") {
                $("form[id=" + formId + "] input[name=" + data.field + "]").val(event.target.value);
            }
        });
    });
});
