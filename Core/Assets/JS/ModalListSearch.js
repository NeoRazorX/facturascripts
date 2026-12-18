/*!
 * This file is part of FacturaScripts
 * Copyright (C) 2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

/**
 * Buscador que filtra un listado dentro de un modal: lo que se escribe en el campo
 * sustituye las filas de la tabla por las que devuelve el servidor.
 * Con intro se elige la fila marcada y con las flechas se cambia de fila.
 *
 * Opciones: input, list y button (selectores), action y url.
 */
function modalListSearch(options) {
    var last = "";
    var timer = null;
    var requestNum = 0;
    var pending = false;
    var selectOnLoad = false;

    function rows() {
        return $(options.list).find("tr.clickableRow");
    }

    function setActive(row) {
        rows().removeClass("table-active");
        if (row.length) {
            row.addClass("table-active");
            row[0].scrollIntoView({block: "nearest"});
        }
    }

    function pick() {
        var row = rows().filter(".table-active").first();
        if (row.length) {
            row[0].click();
        }
    }

    function search(query) {
        clearTimeout(timer);
        timer = null;

        if (query === last) {
            // ya tenemos (o estamos esperando) los resultados de esta búsqueda
            if (false === pending && selectOnLoad) {
                selectOnLoad = false;
                pick();
            }
            return;
        }

        last = query;
        pending = true;
        var num = ++requestNum;
        $.ajax({
            method: "POST",
            url: options.url,
            data: {action: options.action, query: query},
            dataType: "json",
            success: function (data) {
                if (num !== requestNum) {
                    // ha llegado tarde: ya hay una búsqueda posterior
                    return;
                }

                pending = false;
                $(options.list).html(data.html);
                if (query !== "") {
                    setActive(rows().first());
                }
                if (selectOnLoad) {
                    selectOnLoad = false;
                    pick();
                }
            },
            error: function (msg) {
                if (num === requestNum) {
                    pending = false;
                    selectOnLoad = false;
                }
                console.error('ModalListSearch AJAX error:', msg.status, msg.responseText);
                setAjaxErrorToast(msg);
            }
        });
    }

    $(document).on("input", options.input, function () {
        var query = this.value.trim();
        clearTimeout(timer);
        timer = setTimeout(function () {
            search(query);
        }, 300);
    });

    $(document).on("keydown", options.input, function (event) {
        if (event.key === "Enter") {
            // el campo está dentro del formulario del documento: no debe enviarlo
            event.preventDefault();
            var query = this.value.trim();
            if (query !== last || pending) {
                // se ha pulsado intro antes de recibir los resultados: elegimos al llegar
                selectOnLoad = true;
                search(query);
            } else {
                pick();
            }
        } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            var list = rows();
            var index = list.index(list.filter(".table-active"));
            index += event.key === "ArrowDown" ? 1 : -1;
            setActive(list.eq(Math.max(0, Math.min(index, list.length - 1))));
        }
    });

    if (options.button) {
        $(document).on("click", options.button, function () {
            var input = $(options.input);
            search(input.val().trim());
            input.focus();
        });
    }
}
