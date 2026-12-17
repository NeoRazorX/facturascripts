<?php
/**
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

namespace FacturaScripts\Test\Core\Lib\AjaxForms;

use FacturaScripts\Core\Lib\AjaxForms\PurchasesHeaderHTML;
use FacturaScripts\Core\Lib\AjaxForms\SalesHeaderHTML;
use FacturaScripts\Core\Model\Ciudad;
use FacturaScripts\Core\Model\PresupuestoCliente;
use FacturaScripts\Core\Model\PresupuestoProveedor;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class DocumentCityFieldTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var Ciudad */
    private $city;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    public function testPurchasesHeaderDoesNotPreloadCities(): void
    {
        $html = PurchasesHeaderHTML::render(new PresupuestoProveedor());

        // el campo pide las sugerencias al escribir y el listado se entrega vacío
        $this->assertStringContainsString('name="ciudad"', $html);
        $this->assertStringContainsString('oninput="return documentCitySearch(this);"', $html);
        $this->assertStringContainsString('<datalist id="purchases-ciudades"></datalist>', $html);
        $this->assertStringNotContainsString($this->city->ciudad, $html);
    }

    public function testSalesHeaderDoesNotPreloadCities(): void
    {
        $html = SalesHeaderHTML::render(new PresupuestoCliente());

        // el campo pide las sugerencias al escribir y el listado se entrega vacío
        $this->assertStringContainsString('name="ciudad"', $html);
        $this->assertStringContainsString('oninput="return documentCitySearch(this);"', $html);
        $this->assertStringContainsString('<datalist id="ciudades"></datalist>', $html);
        $this->assertStringNotContainsString($this->city->ciudad, $html);
    }

    public function testSalesHeaderWithoutListWhenCityIsNotEditable(): void
    {
        // con una dirección de facturación asignada, la ciudad no se puede cambiar
        $doc = new PresupuestoCliente();
        $doc->idcontactofact = 1;
        $doc->direccion = 'Calle Falsa 123';
        $html = SalesHeaderHTML::render($doc);

        $this->assertStringNotContainsString('name="ciudad"', $html);
        $this->assertStringNotContainsString('documentCitySearch', $html);
        $this->assertStringNotContainsString('<datalist id="ciudades">', $html);
    }

    protected function setUp(): void
    {
        // nos aseguramos de que hay al menos una ciudad
        $country = $this->getRandomCountry();
        $this->assertTrue($country->save(), 'country-cant-save');
        $province = $this->getRandomProvince($country->codpais);
        $this->assertTrue($province->save(), 'province-cant-save');

        $this->city = new Ciudad();
        $this->city->ciudad = 'Zzfield' . mt_rand(1000, 9999);
        $this->city->idprovincia = $province->idprovincia;
        $this->assertTrue($this->city->save(), 'city-cant-save');
    }

    protected function tearDown(): void
    {
        // al borrar la provincia se borran sus ciudades
        $province = $this->city->getProvince();
        $country = $province->getCountry();
        $this->assertTrue($province->delete(), 'province-cant-delete');
        $this->assertTrue($country->delete(), 'country-cant-delete');

        $this->logErrors();
    }
}
