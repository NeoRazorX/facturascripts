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

namespace FacturaScripts\Test\Core\Model;

use FacturaScripts\Core\Lib\AjaxForms\PurchasesFooterHTML;
use FacturaScripts\Core\Lib\AjaxForms\SalesFooterHTML;
use FacturaScripts\Core\Lib\BusinessDocumentGenerator;
use FacturaScripts\Core\Model\Base\BusinessDocument;
use FacturaScripts\Core\Model\Base\SalesDocument;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Comprueba las notas privadas de los documentos de compra y venta.
 *
 * @author Esteban Sánchez Martínez <esteban@factura.city>
 */
final class DocumentPrivateNotesTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var array Modelos a comprobar => modelo que generan al convertirse. */
    const MODELS = [
        'PresupuestoCliente' => 'PedidoCliente',
        'PedidoCliente' => 'AlbaranCliente',
        'AlbaranCliente' => 'FacturaCliente',
        'FacturaCliente' => null,
        'PresupuestoProveedor' => 'PedidoProveedor',
        'PedidoProveedor' => 'AlbaranProveedor',
        'AlbaranProveedor' => 'FacturaProveedor',
        'FacturaProveedor' => null,
    ];

    /** @var string Texto de las notas privadas. */
    const NOTES = 'nota-privada-de-prueba';

    /** @var string Texto de las observaciones. */
    const OBSERVATIONS = 'observacion-publica-de-prueba';

    /** @var array Registros a eliminar al terminar, en orden inverso. */
    private $toDelete = [];

    /**
     * Devuelve los documentos a comprobar.
     *
     * @return array
     */
    public static function documentsProvider(): array
    {
        $data = [];
        foreach (self::MODELS as $name => $next) {
            $data[$name] = [$name, $next];
        }

        return $data;
    }

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    /**
     * @dataProvider documentsProvider
     */
    public function testForm(string $name): void
    {
        $doc = $this->createDocument($name);
        $footer = $doc instanceof SalesDocument ? SalesFooterHTML::class : PurchasesFooterHTML::class;

        // al aplicar el formulario se asignan las notas
        $footer::apply($doc, ['observacionespriv' => 'cambiada']);
        $this->assertEquals('cambiada', $doc->observacionespriv);

        // si el formulario no trae el campo, se conservan
        $footer::apply($doc, []);
        $this->assertEquals('cambiada', $doc->observacionespriv);

        // en un documento editable el campo se puede modificar, y está debajo del total
        $doc->editable = true;
        $html = $footer::render($doc);
        $this->assertStringContainsString('<textarea name="observacionespriv"', $html);
        $this->assertGreaterThan(strpos($html, 'name="observaciones"'), strpos($html, 'name="observacionespriv"'));

        // en un documento no editable se muestra, pero desactivado
        $doc->editable = false;
        $html = $footer::render($doc);
        $this->assertStringNotContainsString('name="observacionespriv"', $html);
        $this->assertStringContainsString('>cambiada</textarea>', $html);
        $doc->editable = true;
    }

    /**
     * @dataProvider documentsProvider
     */
    public function testNotCopiedToOtherDocuments(string $name, ?string $next): void
    {
        $doc = $this->createDocument($name);

        // las rectificativas excluyen estos campos al copiar la factura original
        $this->assertContains('observacionespriv', $doc::dontCopyFields());
        $className = get_class($doc);
        $copy = new $className();
        $copy->loadFromData($doc->toArray(), $doc::dontCopyFields());
        $this->assertNull($copy->observacionespriv);
        $this->assertEquals(self::OBSERVATIONS, $copy->observaciones);

        if (null === $next) {
            return;
        }

        // convertimos el documento en el siguiente
        $generator = new BusinessDocumentGenerator();
        $this->assertTrue($generator->generate($doc, $next), $name . '-cant-generate');
        $newDoc = $generator->getLastDocs()[0];
        $this->toDelete[] = $newDoc;

        // las observaciones pasan al nuevo documento, pero las notas privadas no
        $this->assertTrue($newDoc->reload());
        $this->assertEquals($next, $newDoc->modelClassName());
        $this->assertEquals(self::OBSERVATIONS, $newDoc->observaciones);
        $this->assertEmpty($newDoc->observacionespriv);

        // el original conserva las suyas
        $this->assertTrue($doc->reload());
        $this->assertEquals(self::NOTES, $doc->observacionespriv);
    }

    /**
     * @dataProvider documentsProvider
     */
    public function testSaveAndEscapeHtml(string $name): void
    {
        $doc = $this->createDocument($name);
        $doc->observacionespriv = '<b>' . self::NOTES . '</b>';
        $this->assertTrue($doc->save(), $name . '-cant-save');

        // comprobamos el valor guardado en la base de datos
        $this->assertTrue($doc->reload());
        $this->assertEquals('&lt;b&gt;' . self::NOTES . '&lt;/b&gt;', $doc->observacionespriv);
        $this->assertEquals(self::OBSERVATIONS, $doc->observaciones);
    }

    /**
     * Crea y guarda un documento con observaciones y notas privadas.
     *
     * @param string $name
     *
     * @return BusinessDocument
     */
    private function createDocument(string $name): BusinessDocument
    {
        $className = '\\FacturaScripts\\Core\\Model\\' . $name;
        $doc = new $className();

        $subject = $doc instanceof SalesDocument ? $this->getRandomCustomer() : $this->getRandomSupplier();
        $this->assertTrue($subject->save(), 'subject-cant-save');
        $this->toDelete[] = $subject->getDefaultAddress();
        $this->toDelete[] = $subject;

        $this->assertTrue($doc->setSubject($subject));
        $doc->observacionespriv = self::NOTES;
        $doc->observaciones = self::OBSERVATIONS;
        $this->assertTrue($doc->save(), $name . '-cant-save');
        $this->toDelete[] = $doc;

        return $doc;
    }

    protected function tearDown(): void
    {
        // eliminamos cada registro por separado, aunque falle alguno
        foreach (array_reverse($this->toDelete) as $item) {
            try {
                $item->reload() && $item->delete();
            } catch (\Throwable $e) {
                error_log($e->getMessage());
            }
        }

        $this->toDelete = [];
        $this->logErrors();
    }
}
