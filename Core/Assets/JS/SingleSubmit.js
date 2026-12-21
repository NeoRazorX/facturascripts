/*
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
 * Evita el doble envío (doble clic, Intro y clic) de los formularios marcados con data-single-submit:
 * el segundo envío llevaría el mismo token y el servidor respondería "Petición duplicada".
 */
document.addEventListener('submit', function (event) {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-single-submit')) {
        return;
    }

    if (form.dataset.submitted === '1') {
        event.preventDefault();
        return;
    }

    form.dataset.submitted = '1';
    form.querySelectorAll('button[type="submit"]').forEach(function (button) {
        button.disabled = true;
    });
});

// al volver a la página con el botón atrás, el navegador puede restaurarla tal como quedó: la desbloqueamos
window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-single-submit]').forEach(function (form) {
        delete form.dataset.submitted;
        form.querySelectorAll('button[type="submit"]').forEach(function (button) {
            button.disabled = false;
        });
    });
});
