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

namespace FacturaScripts\Test\Core\Lib\Export;

use FacturaScripts\Core\Lib\Export\CSVExport;
use FacturaScripts\Core\Lib\Export\PDFExport;
use FacturaScripts\Core\Lib\Export\XLSExport;
use FacturaScripts\Core\Lib\ExportManager;
use FacturaScripts\Core\Tools;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Comprueba el guardado en archivo de los documentos exportados.
 *
 * @author Esteban Sánchez Martínez <esteban@factura.city>
 */
final class ExportSaveTest extends TestCase
{
    /** @var string Carpeta temporal, exclusiva de cada test. */
    private $folder;

    /**
     * Prepara la carpeta donde la librería PDF guarda en caché las métricas de las fuentes.
     */
    public static function setUpBeforeClass(): void
    {
        Tools::folderCheckOrCreate(Tools::folder('MyFiles', 'Cache'));
    }

    /**
     * El CSV guardado es idéntico al documento generado, y se crean las carpetas que falten.
     */
    public function testSaveCsvCreatesFolder(): void
    {
        $export = new CSVExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addTablePage(['nombre'], [['Camión']]);

        $path = $this->folder . '/sub/carpeta/test.csv';
        $this->assertTrue($export->save($path));
        $this->assertSame($export->getDoc(), file_get_contents($path));
    }

    /**
     * El manager guarda el documento del motor seleccionado.
     */
    public function testSaveFromManager(): void
    {
        $manager = new ExportManager();
        $manager->newDoc('CSV', 'test');
        $manager->addTablePage(['nombre'], [['nombre' => 'prueba']]);

        $path = $this->folder . '/manager.csv';
        $this->assertTrue($manager->save($path));
        $this->assertSame($manager->getDoc(), file_get_contents($path));
    }

    /**
     * Sin documento iniciado no hay nada que guardar.
     */
    public function testSaveFromManagerWithoutEngine(): void
    {
        // redeclaramos el motor para no depender del que hayan dejado otros tests
        $manager = new class extends ExportManager {
            /** @var null Motor sin iniciar. */
            protected static $engine;
        };

        $path = $this->folder . '/no-engine.pdf';
        $this->assertFalse($manager->save($path));
        $this->assertFileDoesNotExist($path);
    }

    /**
     * Si el archivo ya existe, se reemplaza todo su contenido.
     */
    public function testSaveOverwritesFile(): void
    {
        $path = $this->folder . '/test.csv';
        $this->assertTrue(Tools::folderCheckOrCreate($this->folder));
        file_put_contents($path, str_repeat('contenido anterior', 100));

        $export = new CSVExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addTablePage(['nombre'], [['prueba']]);

        $this->assertTrue($export->save($path));
        $this->assertSame($export->getDoc(), file_get_contents($path));
    }

    /**
     * El PDF guardado es un PDF válido.
     */
    public function testSavePdf(): void
    {
        $export = new PDFExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addTablePage(['nombre' => 'nombre'], [['nombre' => 'prueba']]);

        $path = $this->folder . '/test.pdf';
        $this->assertTrue($export->save($path));
        $this->assertStringStartsWith('%PDF', file_get_contents($path));
    }

    /**
     * Un documento vacío no crea ningún archivo.
     */
    public function testSaveWithEmptyDoc(): void
    {
        $export = new class extends CSVExport {
            /**
             * Simula los formatos que no generan documento, como los tickets.
             *
             * @return string
             */
            public function getDoc()
            {
                return '';
            }
        };

        $path = $this->folder . '/empty.csv';
        $this->assertFalse($export->save($path));
        $this->assertFileDoesNotExist($path);
    }

    /**
     * Devuelve false si la ruta está vacía o no se puede escribir en ella.
     */
    public function testSaveWithInvalidPath(): void
    {
        $export = new CSVExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addTablePage(['nombre'], [['prueba']]);

        $this->assertFalse($export->save(''));

        // la ruta es una carpeta
        $this->assertTrue(Tools::folderCheckOrCreate($this->folder));
        $this->assertFalse($export->save($this->folder));

        // la carpeta de destino es en realidad un archivo
        file_put_contents($this->folder . '/file', 'test');
        $this->assertFalse($export->save($this->folder . '/file/test.csv'));
    }

    /**
     * El XLS guardado se puede abrir y contiene los datos.
     */
    public function testSaveXls(): void
    {
        $export = new XLSExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addTablePage(['nombre'], [['prueba']]);

        $path = $this->folder . '/test.xlsx';
        $this->assertTrue($export->save($path));

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('<t>prueba</t>', $sheet);
    }

    /**
     * Prepara una ruta temporal única; la carpeta la crea cada test.
     */
    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/fs-export-save-' . Tools::randomString(10);
    }

    /**
     * Elimina la carpeta temporal del test.
     */
    protected function tearDown(): void
    {
        if (is_dir($this->folder)) {
            Tools::folderDelete($this->folder);
        }
    }
}
