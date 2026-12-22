<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2021-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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
use FacturaScripts\Core\Model\Pais;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class PaisTest extends TestCase
{
    use LogErrorsTrait;

    public function testCreate(): void
    {
        $pais = new Pais();
        $pais->codpais = 'YOL';
        $pais->nombre = 'Yolandia';
        $this->assertTrue($pais->save(), 'pais-can-not-create');
        $this->assertTrue($pais->exists(), 'pais-do-not-persists');
        $this->assertTrue($pais->delete(), 'pais-can-not-delete');
    }

    public function testCreateNoCode(): void
    {
        $pais = new Pais();
        $pais->nombre = 'Wolandia';
        $this->assertFalse($pais->save(), 'pais-can-not-create');
    }

    public function testDataInstalled(): void
    {
        $pais = new Pais();
        $this->assertNotEmpty($pais->all(), 'pais-data-not-installed-from-csv');
    }

    public function testRestoreFromDataFile(): void
    {
        // dentro de una transacción, para no dejar datos
        $db = new DataBase();
        $db->beginTransaction();
        $first = Pais::restoreFromDataFile();

        // quitamos dos países y damos el código ISO de uno de ellos a otro país
        $db->exec("DELETE FROM paises WHERE codpais IN ('ABW', 'AFG')");
        $db->exec("INSERT INTO paises (codpais, codiso, nombre) VALUES ('YOL', 'AF', 'Yolandia')");
        $db->exec("UPDATE paises SET nombre = 'Test' WHERE codpais = 'AGO'");
        $second = Pais::restoreFromDataFile();
        $aruba = $db->select("SELECT * FROM paises WHERE codpais = 'ABW'");
        $angola = $db->select("SELECT * FROM paises WHERE codpais = 'AGO'");
        $db->rollback();
        (new Pais())->clearCache();

        $this->assertSame([], $first['details'], 'countries-discarded');

        // se añade el que falta, sin tocar los existentes, y se explica el que no se puede añadir
        $this->assertFalse($second['error']);
        $this->assertSame(1, $second['added']);
        $this->assertSame('AW', $aruba[0]['codiso']);
        $this->assertSame('Test', $angola[0]['nombre']);
        $this->assertSame(1, $second['discarded']);
        $this->assertSame(DataFileRestorer::DISCARD_DUPLICATED, $second['details'][0]['reason']);
        $this->assertSame('AFG', $second['details'][0]['id']);
        $this->assertSame('YOL', $second['details'][0]['found'][0]['id']);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
