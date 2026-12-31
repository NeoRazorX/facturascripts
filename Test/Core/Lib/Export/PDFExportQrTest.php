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

use Cezpdf;
use Closure;
use FacturaScripts\Core\Lib\Export\PDFExport;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Comprueba que, cuando varios plugins dan una imagen (QR, firma...) para el mismo hueco del PDF, se imprimen todas,
 * cada una con su título y su subtítulo, sin encogerse ni taparse.
 */
final class PDFExportQrTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** Lado, en puntos, con el que se imprimen las imágenes. */
    const QR_SIZE = 110;

    /** Huecos del PDF en los que los plugins pueden poner imágenes. */
    const SLOTS = ['Header', 'AfterLines'];

    /** @var string[] Rutas de las imágenes de prueba. */
    private static $images = [];

    public static function setUpBeforeClass(): void
    {
        // cargamos los modelos del core para crear sus tablas fuera de cualquier transacción
        self::loadCoreModels();
        self::setDefaultSettings();
        self::installAccountingPlan();
        self::removeTaxRegularization();

        // la librería PDF guarda en caché las métricas de las fuentes
        Tools::folderCheckOrCreate(Tools::folder('MyFiles', 'Cache'));

        // imágenes distintas entre sí, para saber cuál se imprime
        for ($num = 1; $num <= 6; $num++) {
            self::$images[$num] = Tools::folder('MyFiles', 'Cache', 'test-qr-' . $num . '.png');
            $image = imagecreatetruecolor(10, 10);
            imagefill($image, 0, 0, imagecolorallocate($image, $num * 40, 0, 0));
            imagepng($image, self::$images[$num]);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$images as $filePath) {
            unlink($filePath);
        }
        self::$images = [];
    }

    /**
     * Con muchas imágenes, las que no caben en la página pasan a la siguiente en lugar de salirse.
     */
    public function testManyPlugins(): void
    {
        for ($num = 1; $num <= 6; $num++) {
            PDFExport::addExtension($this->getPlugin(self::$images[$num], 'T' . $num, 'S' . $num));
        }

        $pdf = $this->printInvoices(1)['pdf'];
        $this->assertSame(
            array_merge(array_values(self::$images), array_values(self::$images)),
            array_column($pdf->images, 'file')
        );
        $this->checkLayout($pdf);
    }

    /**
     * Un plugin con más prioridad que da título, pero no imagen, no impide que salga la imagen del otro ni le cambia
     * los textos.
     */
    public function testPluginWithoutImage(): void
    {
        PDFExport::addExtension($this->getPlugin(null, 'huerfano', null), 200);
        PDFExport::addExtension($this->getPlugin(self::$images[1], 'T1', 'S1'));

        $pdf = $this->printInvoices(1)['pdf'];
        $this->assertSame([self::$images[1], self::$images[1]], array_column($pdf->images, 'file'));
        $this->checkTexts($pdf, $pdf->images[0], ['T1Header', 'S1Header']);
        $this->checkTexts($pdf, $pdf->images[1], ['T1AfterLines', 'S1AfterLines']);
        foreach (self::SLOTS as $slot) {
            $this->assertNotContains('huerfano' . $slot, array_column($pdf->texts, 'text'));
        }
    }

    /**
     * La prioridad con la que se registra la extensión decide qué imagen va primero.
     */
    public function testPriority(): void
    {
        PDFExport::addExtension($this->getPlugin(self::$images[1], 'T1', 'S1'));
        PDFExport::addExtension($this->getPlugin(self::$images[2], 'T2', 'S2'), 200);

        $pdf = $this->printInvoices(1)['pdf'];
        $this->assertSame(
            [self::$images[2], self::$images[1], self::$images[2], self::$images[1]],
            array_column($pdf->images, 'file')
        );

        // la primera va a la izquierda de la segunda
        $this->assertLessThan($pdf->images[1]['x'], $pdf->images[0]['x']);
        $this->assertLessThan($pdf->images[3]['x'], $pdf->images[2]['x']);
    }

    /**
     * Varias facturas en un mismo PDF, como al imprimirlas desde el listado: cada una lleva su QR y su firma, y
     * ninguna imagen de las demás.
     */
    public function testSeveralInvoices(): void
    {
        $this->checkSeveralInvoices([[1, 4], [2, 5], [3, 6]]);
    }

    /**
     * Si una de las facturas del PDF no tiene firma, no hereda la de la anterior.
     */
    public function testSeveralInvoicesOneWithoutSignature(): void
    {
        $this->checkSeveralInvoices([[1, 4], [2, null], [3, 6]]);
    }

    /**
     * Con una sola imagen, el tamaño y la posición son los de siempre, y los textos que no da su extensión los puede
     * dar otra.
     */
    public function testSinglePlugin(): void
    {
        PDFExport::addExtension($this->getPlugin(self::$images[1], null, 'S1'));
        PDFExport::addExtension($this->getPlugin(null, 'otro', null));

        $pdf = $this->printInvoices(1)['pdf'];
        $this->assertCount(2, $pdf->images);
        foreach ($pdf->images as $num => $image) {
            // centrada en el 20% derecho de la página
            $this->assertEqualsWithDelta(461.75, $image['x'], 0.1);
            $this->checkTexts($pdf, $image, ['otro' . self::SLOTS[$num], 'S1' . self::SLOTS[$num]]);
        }
        $this->checkLayout($pdf);
    }

    /**
     * Dos plugins en los mismos huecos: salen las dos imágenes, cada una con sus textos.
     */
    public function testTwoPlugins(): void
    {
        PDFExport::addExtension($this->getPlugin(self::$images[1], 'T1', 'S1'));
        PDFExport::addExtension($this->getPlugin(self::$images[2], null, 'S2'));

        $pdf = $this->printInvoices(1)['pdf'];
        $this->assertSame(
            [self::$images[1], self::$images[2], self::$images[1], self::$images[2]],
            array_column($pdf->images, 'file')
        );
        $this->checkTexts($pdf, $pdf->images[0], ['T1Header', 'S1Header']);
        $this->checkTexts($pdf, $pdf->images[1], ['S2Header']);
        $this->checkTexts($pdf, $pdf->images[2], ['T1AfterLines', 'S1AfterLines']);
        $this->checkTexts($pdf, $pdf->images[3], ['S2AfterLines']);
        $this->checkLayout($pdf);
    }

    /**
     * Los textos largos se parten para no invadir la imagen de al lado.
     */
    public function testTwoPluginsWithLongTexts(): void
    {
        $long = 'Firmado por una persona con un nombre muy largo el 31-12-2026 a las 10:30 ';
        PDFExport::addExtension($this->getPlugin(self::$images[1], 'T1', $long));
        PDFExport::addExtension($this->getPlugin(self::$images[2], 'T2', $long));

        $pdf = $this->printInvoices(1)['pdf'];
        $this->assertCount(4, $pdf->images);
        $this->checkLayout($pdf);

        // ningún texto pintado bajo una imagen es más ancho que ella
        $found = 0;
        foreach ($pdf->texts as $text) {
            if ($text['justification'] === 'center' && $text['size'] === PDFExport::FONT_SIZE) {
                $this->assertLessThanOrEqual(self::QR_SIZE, $text['width'], $text['text']);
                ++$found;
            }
        }
        $this->assertGreaterThan(8, $found);
    }

    /**
     * Sin plugins no se imprime ninguna imagen.
     */
    public function testWithoutPlugins(): void
    {
        $this->assertSame([], $this->printInvoices(1)['pdf']->images);
    }

    /**
     * Comprueba que todas las imágenes tienen su tamaño, están dentro de la página y no tapan a otra imagen ni a los
     * datos del documento.
     *
     * @param Cezpdf $pdf PDF espía de getExport().
     */
    private function checkLayout($pdf): void
    {
        foreach ($pdf->images as $num => $image) {
            $this->assertSame([self::QR_SIZE, self::QR_SIZE], [$image['w'], $image['h']]);
            $this->assertGreaterThanOrEqual(0, $image['x']);
            $this->assertGreaterThanOrEqual(0, $image['y']);
            $this->assertLessThanOrEqual($pdf->ez['pageWidth'], $image['x'] + $image['w']);
            $this->assertLessThanOrEqual($pdf->ez['pageHeight'], $image['y'] + $image['h']);

            // contra las demás imágenes
            foreach (array_slice($pdf->images, $num + 1) as $other) {
                $this->assertFalse($this->overlap($image, $other), $image['file'] . ' / ' . $other['file']);
            }

            // contra los textos, salvo los de las propias imágenes, que van centrados
            foreach ($pdf->texts as $text) {
                if ($text['justification'] === 'center') {
                    continue;
                }

                $box = ['page' => $text['page'], 'x' => $text['x'], 'y' => $text['y'], 'w' => $text['width'], 'h' => 5];
                $this->assertFalse($this->overlap($image, $box), $image['file'] . ' / ' . $text['text']);
            }
        }
    }

    /**
     * Imprime varias facturas en un mismo PDF y comprueba las imágenes de cada una.
     *
     * @param array<int, array{?int, ?int}> $numbers Número de la imagen que hace de QR y de la que hace de firma en
     * cada factura, o null si no tiene.
     */
    private function checkSeveralInvoices(array $numbers): void
    {
        $qrs = $signatures = [];
        PDFExport::addExtension($this->getPluginByInvoice($qrs));
        PDFExport::addExtension($this->getPluginByInvoice($signatures));

        $result = $this->printInvoices(count($numbers), function ($invoices) use (&$qrs, &$signatures, $numbers) {
            foreach ($invoices as $num => $invoice) {
                [$qr, $signature] = $numbers[$num];
                $qrs[$invoice->codigo] = $qr ? self::$images[$qr] : null;
                $signatures[$invoice->codigo] = $signature ? self::$images[$signature] : null;
            }
        });

        foreach ($result['codes'] as $num => $code) {
            $page = $num + 1;
            $images = array_values(array_filter($result['pdf']->images, function ($image) use ($page) {
                return $image['page'] === $page;
            }));

            // las mismas en la cabecera y después de las líneas
            $expected = array_values(array_filter([$qrs[$code], $signatures[$code]]));
            $this->assertSame(array_merge($expected, $expected), array_column($images, 'file'), 'invoice-' . $num);
            foreach ($images as $image) {
                $this->checkTexts($result['pdf'], $image, [$code]);
            }
        }
        $this->checkLayout($result['pdf']);
    }

    /**
     * Comprueba que los textos centrados sobre una imagen, de arriba abajo, son los indicados y ninguno más.
     *
     * @param Cezpdf $pdf PDF espía de getExport().
     * @param array $image
     * @param string[] $expected
     */
    private function checkTexts($pdf, array $image, array $expected): void
    {
        $found = [];
        foreach ($pdf->texts as $text) {
            if (
                $text['justification'] === 'center' &&
                $text['page'] === $image['page'] &&
                abs($text['x'] - $image['x'] - $image['w'] / 2) < 0.1 &&
                $text['y'] < $image['y'] + $image['h'] &&
                $text['y'] > $image['y'] - 10
            ) {
                $found[] = $text['text'];
            }
        }

        $this->assertSame($expected, $found, $image['file']);
    }

    /**
     * Devuelve un exportador cuyo PDF apunta las imágenes y los textos que se pintan.
     */
    private function getExport(): PDFExport
    {
        return new class extends PDFExport {
            /** Devuelve el PDF espía. */
            public function getPdf(): Cezpdf
            {
                return $this->pdf;
            }

            public function newPage(string $orientation = 'portrait', bool $forceNewPage = false)
            {
                $new = $this->pdf === null;
                parent::newPage($orientation, $forceNewPage);
                if (false === $new) {
                    return;
                }

                // cambiamos el PDF recién creado, todavía vacío, por el espía
                $this->pdf = new class ('a4', $orientation) extends Cezpdf {
                    /** @var array[] Imágenes pintadas. */
                    public $images = [];

                    /** @var array[] Textos pintados. */
                    public $texts = [];

                    public function addPngFromFile($file, $x, $y, $w = 0, $h = 0, $angle = 0)
                    {
                        // el logotipo de la empresa no cuenta
                        if (str_starts_with(basename($file), 'test-qr-')) {
                            $page = $this->ezPageCount;
                            $this->images[] = compact('page', 'file', 'x', 'y', 'w', 'h');
                        }
                        parent::addPngFromFile($file, $x, $y, $w, $h, $angle);
                    }

                    public function addText($x, $y, $size, $text, $width = 0, $justification = 'left', $angle = 0, $wordSpaceAdjust = 0, $test = 0)
                    {
                        if (!$test && $angle === 0) {
                            $this->texts[] = [
                                'page' => $this->ezPageCount,
                                'text' => $text,
                                'x' => $x,
                                'y' => $y,
                                'size' => $size,
                                'width' => $this->getTextWidth($size, $text),
                                'justification' => $width == 0 ? $justification : 'left',
                            ];
                        }
                        return parent::addText($x, $y, $size, $text, $width, $justification, $angle, $wordSpaceAdjust, $test);
                    }
                };
                $this->pdf->tempPath = FS_FOLDER . '/MyFiles/Cache';
            }
        };
    }

    /**
     * Devuelve la extensión de un plugin que usa los dos huecos. A los textos se les añade el nombre del hueco.
     */
    private function getPlugin(?string $image, ?string $title, ?string $subtitle): object
    {
        return new class ($image, $title, $subtitle) {
            /** @var ?string */
            private $image;

            /** @var ?string */
            private $subtitle;

            /** @var ?string */
            private $title;

            public function __construct(?string $image, ?string $title, ?string $subtitle)
            {
                $this->image = $image;
                $this->title = $title;
                $this->subtitle = $subtitle;
            }

            public function qrImageAfterLines(): Closure
            {
                $image = $this->image;
                return function ($model) use ($image) {
                    return $image;
                };
            }

            public function qrImageHeader(): Closure
            {
                $image = $this->image;
                return function ($model) use ($image) {
                    return $image;
                };
            }

            public function qrSubtitleAfterLines(): Closure
            {
                $text = $this->subtitle;
                return function ($model) use ($text) {
                    return $text === null ? null : $text . 'AfterLines';
                };
            }

            public function qrSubtitleHeader(): Closure
            {
                $text = $this->subtitle;
                return function ($model) use ($text) {
                    return $text === null ? null : $text . 'Header';
                };
            }

            public function qrTitleAfterLines(): Closure
            {
                $text = $this->title;
                return function ($model) use ($text) {
                    return $text === null ? null : $text . 'AfterLines';
                };
            }

            public function qrTitleHeader(): Closure
            {
                $text = $this->title;
                return function ($model) use ($text) {
                    return $text === null ? null : $text . 'Header';
                };
            }
        };
    }

    /**
     * Devuelve la extensión de un plugin que da una imagen distinta para cada factura, con su código como subtítulo.
     *
     * @param array<string, ?string> $images Ruta de la imagen por código de factura.
     */
    private function getPluginByInvoice(array &$images): object
    {
        return new class ($images) {
            /** @var array<string, ?string> */
            private $images;

            public function __construct(array &$images)
            {
                $this->images = &$images;
            }

            public function qrImageAfterLines(): Closure
            {
                $images = &$this->images;
                return function ($model) use (&$images) {
                    return $images[$model->codigo];
                };
            }

            public function qrImageHeader(): Closure
            {
                $images = &$this->images;
                return function ($model) use (&$images) {
                    return $images[$model->codigo];
                };
            }

            public function qrSubtitleAfterLines(): Closure
            {
                return function ($model) {
                    return $model->codigo;
                };
            }

            public function qrSubtitleHeader(): Closure
            {
                return function ($model) {
                    return $model->codigo;
                };
            }
        };
    }

    /**
     * Indica si dos rectángulos de la misma página se pisan.
     */
    private function overlap(array $one, array $two): bool
    {
        return $one['page'] === $two['page']
            && $one['x'] < $two['x'] + $two['w'] && $two['x'] < $one['x'] + $one['w']
            && $one['y'] < $two['y'] + $two['h'] && $two['y'] < $one['y'] + $one['h'];
    }

    /**
     * Crea varias facturas, las imprime en un mismo PDF, como hace ListView::export(), y las elimina.
     *
     * @param int $count Número de facturas.
     * @param ?Closure $before Se llama con las facturas antes de imprimirlas.
     *
     * @return array{pdf: Cezpdf, codes: string[]} El PDF espía y los códigos de las facturas.
     */
    private function printInvoices(int $count, ?Closure $before = null): array
    {
        $invoices = [];
        for ($num = 0; $num < $count; $num++) {
            $invoices[] = $this->getRandomCustomerInvoice();
        }
        if ($before) {
            $before($invoices);
        }

        $export = $this->getExport();
        $export->newDoc('test', 0, 'es_ES');
        foreach ($invoices as $invoice) {
            $export->addBusinessDocPage($invoice);
        }
        $this->assertStringStartsWith('%PDF', $export->getDoc());

        $codes = array_column($invoices, 'codigo');
        foreach (array_reverse($invoices) as $invoice) {
            $subject = $invoice->getSubject();
            $this->assertTrue($invoice->delete());
            $this->assertTrue($subject->delete());
        }

        return ['pdf' => $export->getPdf(), 'codes' => $codes];
    }

    /**
     * Quita las extensiones de otros plugins, para que solo pinten las de cada test.
     */
    protected function setUp(): void
    {
        PDFExport::clearExtensions();
    }

    protected function tearDown(): void
    {
        PDFExport::clearExtensions();
        $this->logErrors();
    }
}
