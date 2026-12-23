<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2025-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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
use FacturaScripts\Core\Lib\Import\CSVImport;
use FacturaScripts\Core\Model\Ciudad;
use FacturaScripts\Core\Model\CodigoPostal;
use FacturaScripts\Core\Model\Pais;
use FacturaScripts\Core\Model\Provincia;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class CodigoPostalTest extends TestCase
{
    use LogErrorsTrait;

    private const SPAIN_DATA = FS_FOLDER . '/Core/Data/Codpais/ESP/';

    private static $ciudad;

    private static $pais;

    private static $provincia;

    public static function setUpBeforeClass(): void
    {
        $num = rand(1, 99);

        // Crear país para las pruebas
        self::$pais = new Pais();
        self::$pais->codpais = 'T' . $num;
        self::$pais->nombre = 'Test Country ' . $num;
        self::$pais->save();

        // Crear provincia para las pruebas
        self::$provincia = new Provincia();
        self::$provincia->provincia = 'Test Province ' . $num;
        self::$provincia->codpais = self::$pais->codpais;
        self::$provincia->save();

        // Crear ciudad para las pruebas
        self::$ciudad = new Ciudad();
        self::$ciudad->ciudad = 'Test City ' . $num;
        self::$ciudad->idprovincia = self::$provincia->idprovincia;
        self::$ciudad->save();
    }

    public static function tearDownAfterClass(): void
    {
        // Limpiar datos de prueba
        if (self::$ciudad) {
            self::$ciudad->delete();
        }
        if (self::$provincia) {
            self::$provincia->delete();
        }
        if (self::$pais) {
            self::$pais->delete();
        }
    }

    public function testAlphanumeric(): void
    {
        // creamos un código postal con letras y espacios exteriores
        $codigoPostal = new CodigoPostal();
        $codigoPostal->number = '  SW1A 1AA ';
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = self::$pais->codpais;
        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-save');
        $this->assertSame('SW1A 1AA', $codigoPostal->number, 'codigo-postal-not-trimmed');

        // al volver a cargarlo conserva el valor
        $loaded = new CodigoPostal();
        $this->assertTrue($loaded->load($codigoPostal->id), 'codigo-postal-cant-load');
        $this->assertSame('SW1A 1AA', $loaded->number, 'codigo-postal-alphanumeric-changed');

        // eliminamos
        $this->assertTrue($codigoPostal->delete(), 'codigo-postal-cant-delete');
    }

    public function testCantSaveEmptyOrTooLong(): void
    {
        $codigoPostal = new CodigoPostal();
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = self::$pais->codpais;

        // vacío
        $codigoPostal->number = '';
        $this->assertFalse($codigoPostal->save(), 'empty-codigo-postal-saved');

        // solo espacios
        $codigoPostal->number = '   ';
        $this->assertFalse($codigoPostal->save(), 'blank-codigo-postal-saved');

        // más de 10 caracteres
        $codigoPostal->number = '12345678901';
        $this->assertFalse($codigoPostal->save(), 'too-long-codigo-postal-saved');

        // el html escapado también puede superar los 10 caracteres
        $codigoPostal->number = '<b>28001';
        $this->assertFalse($codigoPostal->save(), 'html-codigo-postal-saved');
    }

    public function testColombiaDataFiles(): void
    {
        // DIVIPOLA incluye 1.103 municipios, 18 áreas no municipalizadas y la isla de San Andrés.
        [$departments, $cities, $codes, $postalCodes] = $this->checkAddressFiles('COL', 33, 1122, 6);
        $this->assertEmpty(array_diff_key($cities, $postalCodes));

        // Los dos primeros dígitos de ambos códigos identifican el departamento.
        $prefixes = [];
        foreach ($codes as $cityId => $code) {
            $this->assertMatchesRegularExpression('/^[0-9]{5}$/', $code);
            $prefix = substr($code, 0, 2);
            $provinceId = $cities[$cityId];
            $prefixes[$provinceId] ??= $prefix;
            $this->assertSame($prefixes[$provinceId], $prefix);
        }
        $this->assertCount(count($departments), array_unique($prefixes));
        foreach ($postalCodes as $cityId => $numbers) {
            foreach (array_keys($numbers) as $number) {
                $this->assertStringStartsWith($prefixes[$cities[$cityId]], (string)$number);
            }
        }

        $byDivipola = array_flip($codes);
        $this->assertArrayHasKey('050001', $postalCodes[$byDivipola['05001']]);
        $this->assertArrayHasKey('277017', $postalCodes[$byDivipola['27493']]);
    }

    public function testCreate(): void
    {
        // Crear un código postal
        $codigoPostal = new CodigoPostal();
        $codigoPostal->number = 28001;
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = 'ESP';

        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-save');
        $this->assertTrue($codigoPostal->exists(), 'codigo-postal-cant-persist');
        $this->assertNotEmpty($codigoPostal->id, 'codigo-postal-empty-id');

        // Verificar que se establecieron los campos automáticos
        $this->assertNotEmpty($codigoPostal->creation_date, 'codigo-postal-empty-creation-date');

        // Eliminar
        $this->assertTrue($codigoPostal->delete(), 'codigo-postal-cant-delete');
    }

    public function testDefaultValues(): void
    {
        $codigoPostal = new CodigoPostal();

        // Verificar valores por defecto
        $defaultCountry = Tools::settings('default', 'codpais', 'ESP');
        $this->assertEquals($defaultCountry, $codigoPostal->codpais, 'codigo-postal-wrong-default-country');
    }

    public function testDominicanRepublicDataFiles(): void
    {
        [$provinces, $cities, $codes, $postalCodes] = $this->checkAddressFiles('DOM', 32, 158, 5);
        foreach ($codes as $cityId => $code) {
            $this->assertMatchesRegularExpression('/^[0-9]{4}$/', $code);
            $this->assertStringStartsWith($provinces[$cities[$cityId]], $code);
        }
        $this->assertEmpty(array_diff_key($codes, $postalCodes));
    }

    public function testExplainDiscarded(): void
    {
        $idprovincia = (int)self::$provincia->idprovincia;
        $names = [901 => 'Villa Uno', 902 => 'Villa Dos', 903 => 'Campezo'];
        $provinces = [901 => $idprovincia, 902 => $idprovincia + 1, 903 => $idprovincia];

        // cada caso: ciudad, provincia, fila válida, motivo esperado y ciudades encontradas
        $cases = [
            ['Villa Uno', $idprovincia, true, CodigoPostal::DISCARD_DIFFERENT_ID, [901]],
            ['Campezo/Kanpezu', $idprovincia, true, CodigoPostal::DISCARD_DIFFERENT_ID, [903]],
            ['Villa Dos', $idprovincia, true, CodigoPostal::DISCARD_OTHER_PROVINCE, [902]],
            ['Zurgena', $idprovincia, true, CodigoPostal::DISCARD_MISSING_CITY, []],
            ['Zurgena', 99999999, true, CodigoPostal::DISCARD_MISSING_PROVINCE, []],
            ['', $idprovincia, false, CodigoPostal::DISCARD_INVALID_ROW, []],
        ];
        $cities = [];
        foreach ($cases as $num => [$name, $province, $valid]) {
            $cities[] = [
                'idciudad' => $num + 1,
                'idprovincia' => $province,
                'ciudad' => $name,
                'valid' => $valid,
                'codes' => 2
            ];
        }

        $method = new \ReflectionMethod(CodigoPostal::class, 'explainDiscarded');
        $details = $method->invoke(null, $cities, $names, $provinces);
        $this->assertCount(count($cases), $details);
        foreach ($cases as $num => [$name, , , $reason, $found]) {
            $this->assertSame($reason, $details[$num]['reason'], 'zip-codes-bad-reason: ' . $name);
            $this->assertSame($found, array_column($details[$num]['found'], 'idciudad'));
            $this->assertSame($name, $details[$num]['ciudad']);
            $this->assertSame(2, $details[$num]['codes']);
        }
    }

    public function testFindPlaces(): void
    {
        // creamos una segunda ciudad, con html en el nombre, en la misma provincia
        $ciudad2 = new Ciudad();
        $ciudad2->ciudad = "A d'Test " . mt_rand(1, 9999);
        $ciudad2->idprovincia = self::$provincia->idprovincia;
        $this->assertTrue($ciudad2->save(), 'city-cant-save');

        // el mismo código postal para las dos ciudades y otro distinto solo para la primera
        $zipCodes = [];
        foreach ([[self::$ciudad, '09901'], [$ciudad2, '09901'], [self::$ciudad, '09902']] as [$ciudad, $number]) {
            $zipCode = new CodigoPostal();
            $zipCode->number = $number;
            $zipCode->idciudad = $ciudad->idciudad;
            $zipCode->idprovincia = self::$provincia->idprovincia;
            $zipCode->codpais = self::$pais->codpais;
            $this->assertTrue($zipCode->save(), 'codigo-postal-cant-save');
            $zipCodes[] = $zipCode;
        }

        // un código con una sola ciudad
        $places = CodigoPostal::findPlaces(' 09902 ', self::$pais->codpais);
        $this->assertCount(1, $places, 'zip-code-places-not-found');
        $this->assertEquals(self::$ciudad->ciudad, $places[0]['ciudad']);
        $this->assertEquals(self::$provincia->provincia, $places[0]['provincia']);

        // un código con dos ciudades: vienen ordenadas y sin html escapado
        $places = CodigoPostal::findPlaces('09901', self::$pais->codpais);
        $this->assertCount(2, $places, 'zip-code-places-bad-count');
        $this->assertStringStartsWith("A d'Test ", $places[0]['ciudad'], 'zip-code-places-html-not-fixed');
        $this->assertEquals(self::$ciudad->ciudad, $places[1]['ciudad']);

        // sin país busca en todos
        $this->assertCount(2, CodigoPostal::findPlaces('09901'), 'zip-code-places-without-country');

        // otro país, un código que no existe o vacío no devuelven nada
        $this->assertSame([], CodigoPostal::findPlaces('09901', 'XXX'));
        $this->assertSame([], CodigoPostal::findPlaces('09903', self::$pais->codpais));
        $this->assertSame([], CodigoPostal::findPlaces('   '));

        // eliminamos
        foreach ($zipCodes as $zipCode) {
            $this->assertTrue($zipCode->delete(), 'codigo-postal-cant-delete');
        }
        $this->assertTrue($ciudad2->delete(), 'city-cant-delete');
    }

    public function testIsSameCityName(): void
    {
        $method = new \ReflectionMethod(CodigoPostal::class, 'isSameCityName');

        // cambios de nombre habituales entre versiones del archivo de datos
        $same = [
            ['Zurgena', 'Zurgena'],
            ['ZURGENA', 'zurgena'],
            ['Cañiza', 'A Caniza'],
            ['Medina-Sidonia', 'Medina Sidonia'],
            ['Torre del Campo', 'Torredelcampo'],
            ['Palma de Mallorca', 'Palma'],
            ['Elche (Elx)', 'Elx/Elche'],
            ['Oso', 'El Oso'],
            ['Iza', 'Iza/Itza'],
            ['Benasal', 'Benassal'],
            ['L&#39;Eliana', "l'Eliana"],
            ['Don Matías', 'Donmatías'],
        ];
        foreach ($same as [$installed, $file]) {
            $this->assertTrue($method->invoke(null, $installed, $file), $installed . ' != ' . $file);
        }

        // ciudades distintas, como una creada por el usuario con el identificador de una ciudad nueva del archivo
        $different = [
            ['Mi urbanización', 'Oza Cesuras'],
            ['Santo Domingo Este', 'Santo Domingo Norte'],
            ['Gea de Albarracín', 'Torres de Albarracín'],
            ['Teruel', 'Estercuel'],
            ['', 'Zurgena'],
            ['Zurgena', ''],
        ];
        foreach ($different as [$installed, $file]) {
            $this->assertFalse($method->invoke(null, $installed, $file), $installed . ' == ' . $file);
        }
    }

    public function testKeepsLeadingZeros(): void
    {
        // creamos un código postal con ceros a la izquierda
        $codigoPostal = new CodigoPostal();
        $codigoPostal->number = '08001';
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = self::$pais->codpais;
        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-save');

        // al volver a cargarlo conserva los ceros
        $loaded = new CodigoPostal();
        $this->assertTrue($loaded->load($codigoPostal->id), 'codigo-postal-cant-load');
        $this->assertSame('08001', $loaded->number, 'codigo-postal-lost-leading-zeros');

        // eliminamos
        $this->assertTrue($codigoPostal->delete(), 'codigo-postal-cant-delete');
    }

    public function testMultiplePostalCodesForSameCity(): void
    {
        // Crear primer código postal
        $codigoPostal1 = new CodigoPostal();
        $codigoPostal1->number = 28006;
        $codigoPostal1->idciudad = self::$ciudad->idciudad;
        $codigoPostal1->idprovincia = self::$provincia->idprovincia;
        $codigoPostal1->codpais = self::$pais->codpais;
        $this->assertTrue($codigoPostal1->save(), 'first-codigo-postal-cant-save');

        // Crear segundo código postal para la misma ciudad
        $codigoPostal2 = new CodigoPostal();
        $codigoPostal2->number = 28007;
        $codigoPostal2->idciudad = self::$ciudad->idciudad;
        $codigoPostal2->idprovincia = self::$provincia->idprovincia;
        $codigoPostal2->codpais = self::$pais->codpais;
        $this->assertTrue($codigoPostal2->save(), 'second-codigo-postal-cant-save');

        // Verificar que ambos existen
        $this->assertTrue($codigoPostal1->exists(), 'first-codigo-postal-not-exists');
        $this->assertTrue($codigoPostal2->exists(), 'second-codigo-postal-not-exists');
        $this->assertNotEquals($codigoPostal1->id, $codigoPostal2->id, 'codigo-postales-same-id');

        // Eliminar
        $this->assertTrue($codigoPostal1->delete(), 'first-codigo-postal-cant-delete');
        $this->assertTrue($codigoPostal2->delete(), 'second-codigo-postal-cant-delete');
    }

    public function testNumericValueIsStoredAsText(): void
    {
        // un entero, como los que puede enviar la API, se guarda como texto
        $codigoPostal = new CodigoPostal();
        $codigoPostal->number = 28010;
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = self::$pais->codpais;
        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-save');
        $this->assertSame('28010', $codigoPostal->number, 'codigo-postal-not-text');

        // eliminamos
        $this->assertTrue($codigoPostal->delete(), 'codigo-postal-cant-delete');
    }

    public function testRestoreFromDataFile(): void
    {
        // necesitamos las ciudades de España instaladas y la tabla de códigos postales vacía
        $db = new DataBase();
        $cities = Ciudad::table()
            ->whereEq('ciudad', 'Zurgena')
            ->whereEq('idciudad', 8140)
            ->count();
        if ($cities !== 1 || Tools::settings('default', 'codpais') !== 'ESP') {
            $this->markTestSkipped('Spain cities are not installed.');
        }

        $rows = CSVImport::readFile(self::SPAIN_DATA . 'codigos_postales.csv')->data;
        $total = count($rows);
        $before = CodigoPostal::count();

        // ciudad del archivo con códigos postales, distinta de la primera
        $renamedId = 0;
        foreach ($rows as $row) {
            if ((int)$row['idciudad'] !== 1) {
                $renamedId = (int)$row['idciudad'];
                break;
            }
        }

        // lo hacemos dentro de una transacción para no dejar datos, partiendo de la tabla vacía
        $db->beginTransaction();
        $db->exec('DELETE FROM ' . CodigoPostal::tableName());

        // cambiamos de provincia la primera ciudad: sus códigos postales se deben descartar
        $db->exec('UPDATE ' . Ciudad::tableName() . ' SET idprovincia = 1 WHERE idciudad = 1');

        // cambiamos el nombre de otra ciudad, como si fuera una ciudad creada por el usuario
        // con el identificador que el archivo asigna a otra: también se deben descartar
        $db->exec('UPDATE ' . Ciudad::tableName() . " SET ciudad = 'Test user city' WHERE idciudad = " . $renamedId);

        $first = CodigoPostal::restoreFromDataFile();
        $count = CodigoPostal::count();
        $wrongCity = CodigoPostal::count([Where::eq('idciudad', 1)]);
        $renamedCity = CodigoPostal::count([Where::eq('idciudad', $renamedId)]);

        // al repetir no se añade nada, porque ya existen
        $second = CodigoPostal::restoreFromDataFile();
        $countAfter = CodigoPostal::count();

        // le ponemos a la primera ciudad un nombre que no existe: ahora falta en todas las provincias
        $db->exec('UPDATE ' . Ciudad::tableName() . " SET ciudad = 'Test user city 2' WHERE idciudad = 1");
        $third = CodigoPostal::restoreFromDataFile();

        $db->rollback();

        $this->assertGreaterThan(0, $renamedId, 'zip-codes-city-to-rename-not-found');

        $this->assertIsArray($first, 'zip-codes-data-file-not-found');
        $this->assertGreaterThan(0, $first['discarded'], 'zip-codes-wrong-city-not-discarded');
        $this->assertEquals($total, $first['added'] + $first['discarded'], 'zip-codes-bad-totals');
        $this->assertEquals($first['added'], $count, 'zip-codes-bad-count');
        $this->assertEquals(0, $wrongCity, 'zip-codes-added-to-wrong-city');
        $this->assertEquals(0, $renamedCity, 'zip-codes-added-to-renamed-city');
        $this->assertEquals(0, $second['added'], 'zip-codes-added-twice');
        $this->assertEquals($first['discarded'], $second['discarded'], 'zip-codes-bad-discarded');
        $this->assertEquals($count, $countAfter, 'zip-codes-duplicated');
        $this->assertEquals($before, CodigoPostal::count(), 'zip-codes-not-rolled-back');

        // el detalle cuadra con el total e indica el motivo, la ciudad y la provincia
        $this->assertEquals($first['discarded'], array_sum(array_column($first['details'], 'codes')));
        $details = array_column($first['details'], null, 'idciudad');
        $this->assertEquals('Ababuj', $details[1]['ciudad']);
        $this->assertEquals('Teruel', $details[1]['provincia']);
        $this->assertEquals(CodigoPostal::DISCARD_OTHER_PROVINCE, $details[1]['reason']);
        $this->assertEquals(1, $details[1]['found'][0]['idciudad']);
        $this->assertNotEmpty($details[$renamedId]['ciudad']);

        $details = array_column($third['details'], null, 'idciudad');
        $this->assertEquals(CodigoPostal::DISCARD_MISSING_CITY, $details[1]['reason']);
        $this->assertSame([], $details[1]['found']);
    }

    public function testSpainDataFile(): void
    {
        // cargamos las ciudades de España del archivo de datos
        $cities = [];
        foreach (CSVImport::readFile(self::SPAIN_DATA . 'ciudades.csv')->data as $row) {
            $cities[$row['idciudad']] = $row['idprovincia'];
        }
        $this->assertNotEmpty($cities, 'spain-cities-file-empty');

        // cada código postal debe apuntar a una ciudad del archivo y a su provincia
        $keys = [];
        $rows = CSVImport::readFile(self::SPAIN_DATA . 'codigos_postales.csv')->data;
        $this->assertNotEmpty($rows, 'spain-zip-codes-file-empty');
        foreach ($rows as $row) {
            $this->assertEquals('ESP', $row['codpais'], 'zip-code-bad-country');
            $this->assertMatchesRegularExpression('/^[0-9]{5}$/', $row['number'], 'zip-code-bad-number');
            $this->assertArrayHasKey($row['idciudad'], $cities, 'zip-code-city-not-found: ' . $row['number']);
            $this->assertEquals(
                $cities[$row['idciudad']],
                $row['idprovincia'],
                'zip-code-bad-province: ' . $row['number']
            );
            $keys[$row['idprovincia'] . '|' . $row['idciudad'] . '|' . $row['number']] = true;
        }

        // no puede haber filas repetidas, la tabla tiene una restricción única
        $this->assertCount(count($rows), $keys, 'zip-code-duplicated-rows');
    }

    public function testSpainDataFileCanBeImported(): void
    {
        // necesitamos las ciudades de España instaladas y la tabla de códigos postales vacía
        $db = new DataBase();
        $rows = CSVImport::readFile(self::SPAIN_DATA . 'codigos_postales.csv')->data;
        $cityIds = array_unique(array_map('intval', array_column($rows, 'idciudad')));

        // una instalación antigua puede no tener las últimas ciudades añadidas al archivo
        $installed = array_map('intval', array_column(Ciudad::table()->select('idciudad')->get(), 'idciudad'));
        if (count(array_diff($cityIds, $installed)) > 0 || CodigoPostal::count() > 0) {
            $this->markTestSkipped('Spain cities are not installed or there are zip codes.');
        }

        // importamos el archivo dentro de una transacción para no dejar datos
        $sql = CSVImport::importFileSQL(CodigoPostal::tableName(), self::SPAIN_DATA . 'codigos_postales.csv');
        $this->assertNotEmpty($sql, 'spain-zip-codes-empty-sql');

        $db->beginTransaction();
        $imported = $db->exec($sql);
        $total = CodigoPostal::count();
        $barcelona = CodigoPostal::findWhere([Where::eq('number', '08001')]);
        $db->rollback();

        $this->assertTrue($imported, 'spain-zip-codes-cant-import');
        $this->assertGreaterThan(10000, $total, 'spain-zip-codes-not-imported');
        $this->assertNotNull($barcelona, 'zip-code-08001-not-found');
        $this->assertSame('08001', $barcelona->number, 'zip-code-lost-leading-zeros');
        $this->assertEquals(0, CodigoPostal::count(), 'spain-zip-codes-not-rolled-back');
    }

    public function testUpdate(): void
    {
        // Crear un código postal
        $codigoPostal = new CodigoPostal();
        $codigoPostal->number = 28002;
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = self::$pais->codpais;
        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-save');

        $originalDate = $codigoPostal->creation_date;
        $originalNick = $codigoPostal->nick;

        // Actualizar
        $codigoPostal->number = 28003;
        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-update');

        // Verificar que se actualizaron los campos
        $this->assertEquals($originalDate, $codigoPostal->creation_date, 'codigo-postal-creation-date-changed');
        $this->assertEquals($originalNick, $codigoPostal->nick, 'codigo-postal-nick-changed');
        $this->assertNotEmpty($codigoPostal->last_update, 'codigo-postal-empty-last-update');

        // Eliminar
        $this->assertTrue($codigoPostal->delete(), 'codigo-postal-cant-delete');
    }

    public function testUrl(): void
    {
        $codigoPostal = new CodigoPostal();
        $codigoPostal->number = '09910';
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $codigoPostal->idprovincia = self::$provincia->idprovincia;
        $codigoPostal->codpais = self::$pais->codpais;

        // sin guardar, el listado es el de países
        $this->assertEquals('ListPais?activetab=ListCodigoPostal', $codigoPostal->url('list'));

        // una vez guardado, el listado es la pestaña de códigos postales de su ciudad
        $this->assertTrue($codigoPostal->save(), 'codigo-postal-cant-save');
        $this->assertEquals(
            'EditCiudad?code=' . self::$ciudad->idciudad . '&activetab=ListCodigoPostal',
            $codigoPostal->url('list')
        );
        $this->assertEquals('EditCodigoPostal?code=' . $codigoPostal->id, $codigoPostal->url());

        // eliminamos
        $this->assertTrue($codigoPostal->delete(), 'codigo-postal-cant-delete');
    }

    public function testWithoutRequiredFields(): void
    {
        // Intentar crear sin campos requeridos
        $codigoPostal = new CodigoPostal();
        $this->assertFalse($codigoPostal->save(), 'codigo-postal-saved-without-required-fields');

        // Solo con número
        $codigoPostal->number = 28005;
        $this->assertFalse($codigoPostal->save(), 'codigo-postal-saved-without-city');

        // Con número y ciudad
        $codigoPostal->idciudad = self::$ciudad->idciudad;
        $this->assertFalse($codigoPostal->save(), 'codigo-postal-saved-without-province');
    }

    /**
     * Comprueba las referencias de los CSV y devuelve provincias, ciudades, códigos geográficos
     * y códigos postales indexados por los identificadores internos de provincia o ciudad.
     */
    private function checkAddressFiles(string $country, int $provinceCount, int $codeCount, int $postalLength): array
    {
        $path = FS_FOLDER . '/Core/Data/Codpais/' . $country . '/';
        $provinces = [];
        foreach (CSVImport::readFile($path . 'provincias.csv')->data as $row) {
            $this->assertSame($country, $row['codpais']);
            $this->assertArrayNotHasKey($row['idprovincia'], $provinces);
            $provinces[$row['idprovincia']] = $row['codisoprov'];
        }
        $this->assertCount($provinceCount, $provinces);
        $this->assertCount($provinceCount, array_unique($provinces));

        $cities = [];
        $names = [];
        $codes = [];
        foreach (CSVImport::readFile($path . 'ciudades.csv')->data as $row) {
            $this->assertArrayHasKey($row['idprovincia'], $provinces);
            $this->assertArrayNotHasKey($row['idciudad'], $cities);
            $this->assertNotEmpty($row['ciudad']);
            $this->assertArrayNotHasKey($row['ciudad'], $names[$row['idprovincia']] ?? []);
            $names[$row['idprovincia']][$row['ciudad']] = true;
            $cities[$row['idciudad']] = $row['idprovincia'];
            if ($row['codeid'] !== '') {
                $codes[$row['idciudad']] = $row['codeid'];
            }
        }
        $this->assertCount($codeCount, $codes);
        $this->assertCount($codeCount, array_unique($codes));

        $postalCodes = [];
        foreach (CSVImport::readFile($path . 'codigos_postales.csv')->data as $row) {
            $this->assertSame($country, $row['codpais']);
            $this->assertMatchesRegularExpression('/^[0-9]{' . $postalLength . '}$/', $row['number']);
            $this->assertArrayHasKey($row['idciudad'], $cities);
            $this->assertSame($cities[$row['idciudad']], $row['idprovincia']);
            $this->assertArrayNotHasKey($row['number'], $postalCodes[$row['idciudad']] ?? []);
            $postalCodes[$row['idciudad']][$row['number']] = true;
        }

        return [$provinces, $cities, $codes, $postalCodes];
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
