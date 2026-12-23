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

namespace FacturaScripts\Test\Core\Model;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Lib\Import\DataFileRestorer;
use FacturaScripts\Core\Model\Ciudad;
use FacturaScripts\Core\Model\Provincia;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class CiudadTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    public function testCreate(): void
    {
        // creamos un país
        $country = $this->getRandomCountry();
        $this->assertTrue($country->save());

        // creamos una provincia
        $province = $this->getRandomProvince($country->codpais);
        $this->assertTrue($province->save());

        // creamos una ciudad
        $city = new Ciudad();
        $city->ciudad = 'Test';
        $city->idprovincia = $province->idprovincia;
        $this->assertTrue($city->save());

        // comprobamos que existe en la base de datos
        $this->assertTrue($city->exists());

        // comprobamos que la provincia es la correcta
        $this->assertEquals($province->idprovincia, $city->getProvince()->idprovincia);

        // eliminamos
        $this->assertTrue($city->delete());
        $this->assertTrue($province->delete());
        $this->assertTrue($country->delete());
    }

    public function testCreateHtml(): void
    {
        // creamos un país
        $country = $this->getRandomCountry();
        $this->assertTrue($country->save());

        // creamos una provincia
        $province = $this->getRandomProvince($country->codpais);
        $this->assertTrue($province->save());

        // creamos una ciudad con un nombre con html
        $city = new Ciudad();
        $city->ciudad = '<b>Test</b>';
        $city->idprovincia = $province->idprovincia;
        $this->assertTrue($city->save());

        // comprobamos que el html ha sido escapado
        $noHtml = Tools::noHtml('<b>Test</b>');
        $this->assertEquals($noHtml, $city->ciudad);

        // eliminamos
        $this->assertTrue($city->delete());
        $this->assertTrue($province->delete());
        $this->assertTrue($country->delete());
    }

    public function testCreateWithoutProvince(): void
    {
        // creamos una ciudad sin provincia
        $city = new Ciudad();
        $city->ciudad = 'Test';
        $this->assertFalse($city->save(), 'city-must-have-province');

        // asignamos una provincia que no existe
        $city->idprovincia = -1;
        $this->assertFalse($city->save(), 'city-must-exist-province');
    }

    public function testDeleteProvince(): void
    {
        // creamos un país
        $country = $this->getRandomCountry();
        $this->assertTrue($country->save());

        // creamos una provincia
        $province = $this->getRandomProvince($country->codpais);
        $this->assertTrue($province->save());

        // creamos una ciudad
        $city = new Ciudad();
        $city->ciudad = 'Test';
        $city->idprovincia = $province->idprovincia;
        $this->assertTrue($city->save());

        // eliminamos la provincia
        $this->assertTrue($province->delete());

        // comprobamos que la ciudad ya no existe
        $this->assertFalse($city->exists());

        // eliminamos
        $this->assertTrue($country->delete());
    }

    public function testFindNames(): void
    {
        // creamos un país con dos provincias
        $country = $this->getRandomCountry();
        $this->assertTrue($country->save());
        $province1 = $this->getRandomProvince($country->codpais);
        $this->assertTrue($province1->save());
        $province2 = $this->getRandomProvince($country->codpais);
        $this->assertTrue($province2->save());

        // la misma ciudad en las dos provincias, otra con un apóstrofo y otra que no empieza por el texto
        $prefix = 'Zzfind' . mt_rand(1000, 9999);
        $cities = [
            ['Aa ' . $prefix, $province1],
            [$prefix . ' Alta', $province1],
            [$prefix . ' Alta', $province2],
            [$prefix . " d'Baja", $province1],
        ];
        foreach ($cities as $item) {
            $city = new Ciudad();
            $city->ciudad = $item[0];
            $city->idprovincia = $item[1]->idprovincia;
            $this->assertTrue($city->save(), 'city-cant-save');
        }

        // sin repetidos, sin html escapado, sin distinguir mayúsculas y primero las que empiezan por el texto
        $this->assertSame(
            [$prefix . ' Alta', $prefix . " d'Baja", 'Aa ' . $prefix],
            Ciudad::findNames(' ' . strtoupper($prefix) . ' ')
        );
        $this->assertSame([$prefix . " d'Baja"], Ciudad::findNames($prefix . " d'"));

        // se respeta el límite
        $this->assertSame([$prefix . ' Alta'], Ciudad::findNames($prefix, 1));

        // con menos de 2 caracteres, sin coincidencias o sin límite no devuelve nada
        $this->assertSame([], Ciudad::findNames('z'));
        $this->assertSame([], Ciudad::findNames('  '));
        $this->assertSame([], Ciudad::findNames('%%%'));
        $this->assertSame([], Ciudad::findNames($prefix . ' no existe'));
        $this->assertSame([], Ciudad::findNames($prefix, 0));

        // eliminamos: al borrar el país se borran sus provincias y ciudades
        $this->assertTrue($province1->delete());
        $this->assertTrue($province2->delete());
        $this->assertTrue($country->delete());
    }

    public function testRestoreFromDataFile(): void
    {
        $db = new DataBase();
        $installed = $db->select("SELECT * FROM ciudades WHERE idciudad = 8140 AND ciudad = 'Zurgena'");
        if (empty($installed) || Tools::settings('default', 'codpais') !== 'ESP') {
            $this->markTestSkipped('Spain cities are not installed.');
        }

        // dentro de una transacción, para no dejar datos
        $db->beginTransaction();
        $first = Ciudad::restoreFromDataFile();

        // la ciudad 1 (Teruel) falta, la 2 (Segovia) está en otra provincia y el identificador de la 8140 lo usa otra
        $db->exec('DELETE FROM ciudades WHERE idciudad = 1');
        $db->exec('UPDATE ciudades SET idprovincia = 1 WHERE idciudad = 2');
        $db->exec("UPDATE ciudades SET ciudad = 'Test Yolandia' WHERE idciudad = 8140");
        $second = Ciudad::restoreFromDataFile();
        $restored = $db->select('SELECT * FROM ciudades WHERE idciudad = 1');

        // la provincia de la ciudad 1 ya no es la del archivo, así que no se puede añadir
        $db->exec('DELETE FROM ciudades WHERE idciudad = 1');
        $db->exec("UPDATE provincias SET provincia = 'Test Yolandia' WHERE idprovincia = 44");
        (new Provincia())->clearCache();
        $third = Ciudad::restoreFromDataFile();
        $db->rollback();
        (new Ciudad())->clearCache();
        (new Provincia())->clearCache();

        $this->assertSame([], $first['details'], 'cities-discarded');
        $this->assertFalse($second['error']);
        $this->assertSame(1, $second['added']);
        $this->assertSame('Ababuj', $restored[0]['ciudad']);
        $this->assertSame(2, $second['discarded']);

        $details = array_column($second['details'], null, 'id');
        $this->assertSame(DataFileRestorer::DISCARD_OTHER_PARENT, $details['2']['reason']);
        $this->assertSame('Segovia', $details['2']['parent']);
        $this->assertSame(DataFileRestorer::DISCARD_ID_IN_USE, $details['8140']['reason']);
        $this->assertSame('Test Yolandia', $details['8140']['found'][0]['name']);

        $details = array_column($third['details'], null, 'id');
        $this->assertSame(0, $third['added']);
        $this->assertSame(DataFileRestorer::DISCARD_MISSING_PARENT, $details['1']['reason']);
        $this->assertSame('Teruel', $details['1']['parent']);
    }

    public function testRestoreFromDataFileSimilar(): void
    {
        $db = new DataBase();
        $installed = $db->select("SELECT * FROM ciudades WHERE idciudad = 8140 AND ciudad = 'Zurgena'");
        if (empty($installed) || Tools::settings('default', 'codpais') !== 'ESP') {
            $this->markTestSkipped('Spain cities are not installed.');
        }

        // La Zaida está con el nombre y el identificador de una versión anterior del archivo, y falta Píñar,
        // que se parece a El Pinar, de la misma provincia, pero los dos están en el archivo
        $db->beginTransaction();
        $zaida = $db->select("SELECT * FROM ciudades WHERE ciudad = 'La Zaida'");
        $db->exec("UPDATE ciudades SET idciudad = 99999, ciudad = 'Zaida' WHERE ciudad = 'La Zaida'");
        $db->exec("DELETE FROM ciudades WHERE ciudad = 'Píñar' AND idprovincia = 18");
        $result = Ciudad::restoreFromDataFile();
        $restored = $db->select("SELECT * FROM ciudades WHERE ciudad = 'Píñar' AND idprovincia = 18");
        $duplicated = $db->select("SELECT * FROM ciudades WHERE ciudad = 'La Zaida'");
        $db->rollback();
        (new Ciudad())->clearCache();

        $this->assertCount(1, $zaida);
        $this->assertSame(1, $result['added']);
        $this->assertCount(1, $restored);
        $this->assertSame([], $duplicated);
        $this->assertSame(1, $result['discarded']);
        $this->assertSame(DataFileRestorer::DISCARD_SIMILAR, $result['details'][0]['reason']);
        $this->assertSame('La Zaida', $result['details'][0]['name']);
        $this->assertSame('99999', $result['details'][0]['found'][0]['id']);
        $this->assertSame('Zaida', $result['details'][0]['found'][0]['name']);
    }

    public function testRestoreFromDataFileWithoutId(): void
    {
        // el archivo de ciudades de México no tiene la columna idciudad: se restaura en una tabla vacía
        $db = new DataBase();
        $codpais = Tools::settings('default', 'codpais');
        $db->beginTransaction();
        $db->exec('DELETE FROM provincias');
        (new Provincia())->clearCache();
        Tools::settingsSet('default', 'codpais', 'MEX');
        try {
            $provinces = Provincia::restoreFromDataFile();
            $first = Ciudad::restoreFromDataFile();
            $second = Ciudad::restoreFromDataFile();

            // falta una ciudad y otra tiene un nombre parecido
            $db->exec("DELETE FROM ciudades WHERE ciudad = 'Abasolo' AND idprovincia = 11");
            $db->exec("UPDATE ciudades SET ciudad = 'Acacoyagua' WHERE ciudad = 'Acacoyagua Municipality'");
            $third = Ciudad::restoreFromDataFile();
            $restored = $db->select("SELECT * FROM ciudades WHERE ciudad = 'Abasolo' AND idprovincia = 11");
            $total = $db->select('SELECT COUNT(*) AS num FROM ciudades');
        } finally {
            Tools::settingsSet('default', 'codpais', $codpais);
            $db->rollback();
            (new Ciudad())->clearCache();
            (new Provincia())->clearCache();
        }

        $this->assertSame(32, $provinces['added']);
        $this->assertSame([], $first['details'], 'cities-discarded');
        $this->assertSame(937, $first['added']);
        $this->assertSame(0, $second['added']);
        $this->assertSame(0, $second['discarded']);

        $this->assertSame(1, $third['added']);
        $this->assertCount(1, $restored);
        $this->assertSame(937, (int)$total[0]['num']);
        $this->assertSame(1, $third['discarded']);
        $this->assertSame(DataFileRestorer::DISCARD_SIMILAR, $third['details'][0]['reason']);
        $this->assertSame('', $third['details'][0]['id']);
        $this->assertSame('Acacoyagua', $third['details'][0]['found'][0]['name']);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
