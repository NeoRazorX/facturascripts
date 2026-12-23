<?php
/**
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

namespace FacturaScripts\Core\Controller;

use FacturaScripts\Core\Lib\ExtendedController\ListController;
use FacturaScripts\Core\Lib\Import\DataFileRestorer;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Lib\Import\CSVImport;
use FacturaScripts\Dinamic\Model\Ciudad;
use FacturaScripts\Dinamic\Model\CodigoPostal;
use FacturaScripts\Dinamic\Model\Pais;
use FacturaScripts\Dinamic\Model\Provincia;

/**
 * Controlador para listar los elementos del modelo Pais
 *
 * @author Carlos García Gómez           <carlos@facturascripts.com>
 * @author Jose Antonio Cuello Principal <yopli2000@gmail.com>
 */
class ListPais extends ListController
{
    public function getPageData(): array
    {
        $data = parent::getPageData();
        $data['menu'] = 'admin';
        $data['title'] = 'countries';
        $data['icon'] = 'fa-solid fa-globe-americas';
        return $data;
    }

    /**
     * Añade el botón para restaurar los registros del archivo de datos, solo para administradores
     * y si hay archivo para el país predeterminado.
     *
     * @param string $viewName
     * @param string $tableName tabla cuyo archivo de datos se restaura
     * @param string $action
     */
    protected function addRestoreButton(string $viewName, string $tableName, string $action): void
    {
        if (false === $this->user->admin || empty(CSVImport::getTableFilePath($tableName))) {
            return;
        }

        $this->tab($viewName)->addButton([
            'action' => $action,
            'color' => 'warning',
            'confirm' => true,
            'icon' => 'fa-solid fa-trash-restore',
            'label' => 'restore'
        ]);
    }

    protected function createViews()
    {
        $this->createViewsCountries();
        $this->createViewsProvinces();
        $this->createViewsCities();
        $this->createViewsZipCodes();
        $this->createViewsPOIs();
        $this->createViewsDivisas();
    }

    protected function createViewsCities(string $viewName = 'ListCiudad'): void
    {
        $this->addView($viewName, 'Ciudad', 'cities', 'fa-solid fa-city')
            ->addOrderBy(['ciudad'], 'name')
            ->addOrderBy(['idprovincia'], 'province')
            ->addSearchFields(['ciudad', 'alias'])
            ->addFilterAutocomplete('idprovincia', 'province', 'idprovincia', 'provincias', 'idprovincia', 'provincia')
            ->setSettings('btnNew', false);

        $this->addRestoreButton($viewName, Ciudad::tableName(), 'restore-cities');
    }

    protected function createViewsCountries(string $viewName = 'ListPais'): void
    {
        $this->addView($viewName, 'Pais', 'countries', 'fa-solid fa-globe-americas')
            ->addOrderBy(['codpais'], 'code')
            ->addOrderBy(['nombre'], 'name', 1)
            ->addOrderBy(['codiso'], 'codiso')
            ->addSearchFields(['nombre', 'codiso', 'codpais', 'alias']);

        $this->addRestoreButton($viewName, Pais::tableName(), 'restore-countries');
    }

    protected function createViewsDivisas(string $viewName = 'ListDivisa'): void
    {
        $this->addView($viewName, 'Divisa', 'currency', 'fa-solid fa-money-bill-alt')
            ->addOrderBy(['coddivisa'], 'code')
            ->addOrderBy(['descripcion'], 'description', 1)
            ->addOrderBy(['codiso'], 'codiso')
            ->addSearchFields(['descripcion', 'coddivisa']);
    }

    protected function createViewsPOIs(string $viewName = 'ListPuntoInteresCiudad'): void
    {
        $this->addView($viewName, 'PuntoInteresCiudad', 'points-of-interest', 'fa-solid fa-location-dot')
            ->addOrderBy(['name'], 'name')
            ->addOrderBy(['idciudad'], 'city')
            ->addSearchFields(['name', 'alias'])
            ->addFilterAutocomplete('idciudad', 'city', 'idciudad', 'ciudades', 'idciudad', 'ciudad')
            ->setSettings('btnNew', false);
    }

    protected function createViewsProvinces(string $viewName = 'ListProvincia'): void
    {
        $this->addView($viewName, 'Provincia', 'provinces', 'fa-solid fa-map-signs')
            ->addOrderBy(['provincia'], 'name')
            ->addOrderBy(['codpais'], 'country')
            ->addSearchFields(['provincia', 'codisoprov', 'alias'])
            ->addFilterAutocomplete('codpais', 'country', 'codpais', 'paises', 'codpais', 'nombre')
            ->setSettings('btnNew', false);

        $this->addRestoreButton($viewName, Provincia::tableName(), 'restore-provinces');
    }

    protected function createViewsZipCodes(string $viewName = 'ListCodigoPostal'): void
    {
        $this->addView($viewName, 'CodigoPostal', 'zip-codes', 'fa-solid fa-map-pin')
            ->addOrderBy(['number'], 'number')
            ->addOrderBy(['codpais'], 'country')
            ->addOrderBy(['idprovincia'], 'province')
            ->addOrderBy(['idciudad'], 'city')
            ->addSearchFields(['number'])
            ->addFilterAutocomplete('codpais', 'country', 'codpais', 'paises', 'codpais', 'nombre')
            ->addFilterAutocomplete('idprovincia', 'province', 'idprovincia', 'provincias', 'idprovincia', 'provincia')
            ->addFilterAutocomplete('idciudad', 'city', 'idciudad', 'ciudades', 'idciudad', 'ciudad');

        $this->addRestoreButton($viewName, CodigoPostal::tableName(), 'restore-zip-codes');
    }

    /**
     * @param string $action
     *
     * @return bool
     */
    protected function execPreviousAction($action)
    {
        switch ($action) {
            case 'restore-cities':
                $this->restoreAction(Ciudad::class);
                break;

            case 'restore-countries':
                $this->restoreAction(Pais::class);
                break;

            case 'restore-provinces':
                $this->restoreAction(Provincia::class);
                break;

            case 'restore-zip-codes':
                $this->restoreAction(CodigoPostal::class);
                break;
        }

        return parent::execPreviousAction($action);
    }

    /**
     * Avisa de los países, provincias o ciudades del archivo de datos que no se han podido añadir:
     * el total y, para cada motivo, cuántos son y cuáles.
     *
     * @param array $result resultado de DataFileRestorer::restore()
     */
    protected function logDiscardedRecords(array $result): void
    {
        Tools::log()->warning('restore-discarded', ['%num%' => $result['discarded']]);

        // número máximo de registros a mostrar por motivo
        $limits = [
            DataFileRestorer::DISCARD_MISSING_PARENT => 100,
            DataFileRestorer::DISCARD_OTHER_PARENT => 100,
            DataFileRestorer::DISCARD_ID_IN_USE => 100,
            DataFileRestorer::DISCARD_SIMILAR => 100,
            DataFileRestorer::DISCARD_REJECTED => 100,
            DataFileRestorer::DISCARD_DUPLICATED => 10,
            DataFileRestorer::DISCARD_INVALID_ROW => 10
        ];
        // el identificador puede estar vacío, porque hay archivos que no lo traen
        $label = function (array $item): string {
            return $item['name'] . ('' === $item['parent'] ? '' : ' (' . $item['parent'] . ')')
                . ('' === $item['id'] ? '' : ' #' . $item['id']);
        };
        foreach ($limits as $reason => $limit) {
            $details = array_filter($result['details'], function (array $detail) use ($reason): bool {
                return $detail['reason'] === $reason;
            });
            if (empty($details)) {
                continue;
            }

            $items = [];
            foreach (array_slice($details, 0, $limit) as $detail) {
                $found = implode(' / ', array_map($label, $detail['found']));
                $items[] = $label($detail) . ('' === $found ? '' : ' → ' . $found);
            }

            $more = count($details) - count($items);
            Tools::log()->warning('restore-discarded-' . $reason, [
                '%num%' => count($details),
                '%list%' => implode('; ', $items) . ($more > 0 ? '… (+' . $more . ')' : '')
            ]);
        }
    }

    /**
     * Avisa de los códigos postales descartados al restaurar: el total y, para cada motivo,
     * cuántos son y qué ciudades y provincias están afectadas.
     *
     * @param array $result resultado de CodigoPostal::restoreFromDataFile()
     */
    protected function logDiscardedZipCodes(array $result): void
    {
        Tools::log()->warning('zip-codes-discarded', ['%num%' => $result['discarded']]);

        // número máximo de ciudades a mostrar por motivo: si solo cambia el identificador bastan unos ejemplos
        $limits = [
            CodigoPostal::DISCARD_MISSING_PROVINCE => 100,
            CodigoPostal::DISCARD_MISSING_CITY => 100,
            CodigoPostal::DISCARD_OTHER_PROVINCE => 100,
            CodigoPostal::DISCARD_DIFFERENT_ID => 10,
            CodigoPostal::DISCARD_INVALID_ROW => 10
        ];
        foreach ($limits as $reason => $limit) {
            $details = array_values(array_filter($result['details'], function (array $detail) use ($reason): bool {
                return $detail['reason'] === $reason;
            }));
            if (empty($details)) {
                continue;
            }

            $items = [];
            foreach (array_slice($details, 0, $limit) as $detail) {
                $item = $detail['ciudad'] . ' (' . $detail['provincia'] . ')';
                if ($reason === CodigoPostal::DISCARD_DIFFERENT_ID) {
                    $found = array_map(function (array $city): string {
                        return $city['ciudad'] . ' #' . $city['idciudad'];
                    }, $detail['found']);
                    $item .= ' #' . $detail['idciudad'] . ' → ' . implode(' / ', $found);
                } elseif ($reason === CodigoPostal::DISCARD_OTHER_PROVINCE) {
                    $item .= ' → ' . implode(' / ', array_unique(array_column($detail['found'], 'provincia')));
                } elseif ($reason === CodigoPostal::DISCARD_INVALID_ROW) {
                    $item = trim($detail['ciudad'] . ' #' . $detail['idciudad']);
                }
                $items[] = $item;
            }

            $more = count($details) - count($items);
            Tools::log()->warning('zip-codes-discarded-' . $reason, [
                '%num%' => array_sum(array_column($details, 'codes')),
                '%cities%' => count($details),
                '%list%' => implode('; ', $items) . ($more > 0 ? '… (+' . $more . ')' : '')
            ]);
        }
    }

    /**
     * Añade los registros del archivo de datos que faltan e informa del resultado.
     *
     * @param string $modelClass clase del modelo, con el método restoreFromDataFile()
     */
    protected function restoreAction(string $modelClass): void
    {
        if (false === $this->user->admin) {
            Tools::log()->warning('not-allowed-modify');
            return;
        } elseif (false === $this->request->isMethod(Request::METHOD_POST)) {
            Tools::log()->warning('invalid-request');
            return;
        } elseif (false === $this->validateFormToken()) {
            return;
        }

        $result = $modelClass::restoreFromDataFile();
        if (null === $result) {
            Tools::log()->warning('no-data');
            return;
        }

        if ($result['error']) {
            Tools::log()->error('record-save-error');
        } else {
            Tools::log()->notice('items-added-correctly', ['%num%' => $result['added']]);
        }

        if ($result['discarded'] > 0) {
            $modelClass === CodigoPostal::class
                ? $this->logDiscardedZipCodes($result)
                : $this->logDiscardedRecords($result);
        }
    }
}
