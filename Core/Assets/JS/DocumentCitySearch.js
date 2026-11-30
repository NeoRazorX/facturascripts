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


// Sugiere ciudades en el campo ciudad de los documentos de venta y compra mientras
// se escribe. Necesita que el controlador responda a la acción find-city.

let documentCityTimer = null;

function documentCitySearch(input) {
    const datalist = document.getElementById(input.getAttribute('list') || '');
    const query = input.value.trim();

    clearTimeout(documentCityTimer);
    if (datalist === null || query.length < 2) {
        return true;
    }

    // esperamos a que se deje de escribir para no lanzar una petición por cada tecla
    documentCityTimer = setTimeout(function () {
        let data = new FormData();
        data.append('action', 'find-city');
        data.append('query', query);

        fetch(window.location.href, {
            method: 'POST',
            body: data
        }).then(function (response) {
            return response.ok ? response.json() : Promise.reject(response);
        }).then(function (cities) {
            // si el texto ha cambiado mientras tanto, no tocamos nada
            if (false === Array.isArray(cities) || input.value.trim() !== query) {
                return;
            }

            datalist.innerHTML = '';
            cities.forEach(function (city) {
                const option = document.createElement('option');
                option.value = city;
                datalist.appendChild(option);
            });
        }).catch(function (error) {
            console.error(error);
        });
    }, 250);

    return true;
}
