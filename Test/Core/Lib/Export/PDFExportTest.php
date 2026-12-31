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

use Closure;
use FacturaScripts\Core\Lib\Export\PDFExport;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

final class PDFExportTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
        self::installAccountingPlan();
        self::removeTaxRegularization();

        // la librería PDF guarda en caché las métricas de las fuentes
        Tools::folderCheckOrCreate(Tools::folder('MyFiles', 'Cache'));
    }

    public function testCustomerInvoiceWithLineOptions(): void
    {
        // factura de venta con numero2 y una línea sin precio ni cantidad y con salto de página
        $invoice = $this->getRandomCustomerInvoice();
        $invoice->numero2 = 'PED-1234';
        $this->assertTrue($invoice->save());

        foreach ($invoice->getLines() as $line) {
            $this->assertTrue($line->hasColumn('mostrar_precio'));
            $line->mostrar_cantidad = false;
            $line->mostrar_precio = false;
            $line->salto_pagina = true;
            $this->assertTrue($line->save());
        }

        $export = new PDFExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addBusinessDocPage($invoice);
        $this->assertStringStartsWith('%PDF', $export->getDoc());

        // eliminamos
        $this->assertTrue($invoice->delete());
        $this->assertTrue($invoice->getSubject()->delete());
    }

    public function testPipesAddColumnsAndText(): void
    {
        // dos extensiones para cada pipe, como si fueran de dos plugins distintos
        PDFExport::addExtension($this->getColumnsExtension('uno'));
        PDFExport::addExtension($this->getColumnsExtension('dos'));

        $invoice = $this->getRandomCustomerInvoice();

        try {
            $export = new class extends PDFExport {
                public function getRawDoc(): string
                {
                    return $this->pdf->ezOutput(true);
                }
            };
            $export->newDoc('test', 0, 'es_ES');
            $export->addBusinessDocPage($invoice);
            $raw = $export->getRawDoc();
        } finally {
            foreach (['businessDocLineHeaders', 'businessDocLineRow', 'businessDocTotals'] as $name) {
                PDFExport::removeExtension($name);
            }
        }

        // se aplican las dos, no solo la primera
        foreach (['uno', 'dos'] as $key) {
            $this->assertStringContainsString('head-' . $key, $raw);
            $this->assertStringContainsString('cell-' . $key, $raw);
            $this->assertStringContainsString('total-' . $key, $raw);
            $this->assertStringContainsString('value-' . $key, $raw);
        }

        // eliminamos
        $this->assertTrue($invoice->delete());
        $this->assertTrue($invoice->getSubject()->delete());
    }

    public function testPngWithAlphaDoesNotShowDeprecations(): void
    {
        // la librería PDF usa imagedestroy(), obsoleta desde PHP 8.5, con los PNG con transparencia
        $filePath = Tools::folder('MyFiles', 'Cache', 'test-alpha.png');
        $image = imagecreatetruecolor(10, 10);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 255, 0, 0, 60));
        $this->assertTrue(imagepng($image, $filePath));

        $document = new class extends PDFExport {
            public function addTestImage(string $filePath): void
            {
                $this->newPage();
                $this->addImageFromFile($filePath, 10, 10, 20, 20);
            }
        };

        $level = error_reporting();
        $deprecations = [];
        set_error_handler(function (int $errno, string $message) use (&$deprecations): bool {
            if (error_reporting() & $errno) {
                $deprecations[] = $message;
            }
            return true;
        }, E_DEPRECATED);

        try {
            $document->addTestImage($filePath);
        } finally {
            restore_error_handler();
            unlink($filePath);
        }

        $this->assertSame([], $deprecations);
        $this->assertSame($level, error_reporting());
    }

    public function testSupplierInvoiceWithoutLineOptions(): void
    {
        // las líneas de compra no tienen mostrar_precio, mostrar_cantidad ni salto_pagina
        $invoice = $this->getRandomSupplierInvoice();
        $invoice->numproveedor = 'PROV-1234';
        $this->assertTrue($invoice->save());

        foreach ($invoice->getLines() as $line) {
            $this->assertFalse($line->hasColumn('mostrar_precio'));
            $this->assertFalse($line->hasColumn('salto_pagina'));
        }

        $export = new PDFExport();
        $export->newDoc('test', 0, 'es_ES');
        $export->addBusinessDocPage($invoice);
        $this->assertStringStartsWith('%PDF', $export->getDoc());

        // eliminamos
        $this->assertTrue($invoice->delete());
        $this->assertTrue($invoice->getSubject()->delete());
    }

    /**
     * Devuelve una extensión que añade una columna a las líneas y otra a los totales.
     *
     * @param string $key
     *
     * @return object
     */
    private function getColumnsExtension(string $key): object
    {
        return new class ($key) {
            /** @var string */
            private $key;

            public function __construct(string $key)
            {
                $this->key = $key;
            }

            public function businessDocLineHeaders(): Closure
            {
                $key = $this->key;
                return function ($headers) use ($key) {
                    $headers[$key] = ['type' => 'text', 'title' => 'head-' . $key];
                };
            }

            public function businessDocLineRow(): Closure
            {
                $key = $this->key;
                return function ($row, $line, $model) use ($key) {
                    $row[$key] = 'cell-' . $key;
                };
            }

            public function businessDocTotals(): Closure
            {
                $key = $this->key;
                return function ($headers, $row, $cols, $model) use ($key) {
                    $headers[$key] = 'total-' . $key;
                    $row[$key] = 'value-' . $key;
                    $cols[$key] = ['justification' => 'right'];
                };
            }
        };
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
