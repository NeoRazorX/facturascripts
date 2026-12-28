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

namespace FacturaScripts\Test\Core\Lib;

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Controller\EditProducto;
use FacturaScripts\Core\Lib\VariantGenerator;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\Atributo;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class VariantGeneratorTest extends TestCase
{
    use LogErrorsTrait;

    /** @var Atributo[] */
    private $attributes = [];

    /** @var Producto[] */
    private $products = [];

    public function testAddsOnlyMissingCombinations(): void
    {
        $product = $this->newProduct('VG-CAM');
        $size = $this->newAttribute('VG talla', ['S', 'M']);
        $color = $this->newAttribute('VG color', ['Rojo', 'Azul marino']);
        $generator = new VariantGenerator($product);

        // la primera combinación aprovecha la variante principal
        $rows = $generator->combinations(array_merge($size, [$color[0]]));
        $this->assertSame(['VG-CAM', 'VG-CAM-ROJO-M'], array_column($rows, 'reference'));
        $this->assertCount(2, $generator->generate($rows, 10, 50, 0));

        $variants = $product->getVariants();
        $this->assertCount(2, $variants);
        foreach ($variants as $variant) {
            $this->assertEquals(10, $variant->coste);
            $this->assertEquals(15, $variant->precio);
            $this->assertNotEmpty($variant->idatributovalor1);
            $this->assertNotEmpty($variant->idatributovalor2);
        }

        // el producto se actualiza con el precio de la variante principal
        $this->assertTrue($product->reload());
        $this->assertSame('VG-CAM', $product->referencia);
        $this->assertEquals(15, $product->precio);

        // intercambiamos los selectores de una variante: sigue siendo la misma combinación
        $variant = $variants[0];
        [$variant->idatributovalor1, $variant->idatributovalor2] = [$variant->idatributovalor2, $variant->idatributovalor1];
        $this->assertTrue($variant->save());

        // al añadir un color solo faltan las suyas
        $rows = $generator->combinations(array_merge($size, $color));
        $this->assertCount(4, $rows);
        $missing = array_values(array_filter($rows, fn($row) => !$row['exists']));
        $this->assertSame(
            ['VG-CAM-AZUL-MARINO-S', 'VG-CAM-AZUL-MARINO-M'],
            array_column($missing, 'reference')
        );
        $this->assertCount(2, $generator->generate($rows));
        $this->assertCount(4, $product->getVariants());

        // repetir la petición no duplica nada
        $this->assertSame([], $generator->generate($rows));
        $this->assertCount(4, $product->getVariants());
        Tools::log()::clear();
    }

    public function testControllerChecksPermissionAndToken(): void
    {
        $product = $this->newProduct('VG-CTRL');
        $values = $this->newAttribute('VG talla', ['S', 'M']);

        $result = $this->request($product, 'variant-combinations', ['values' => json_encode($values)], false, false);
        $this->assertSame('error', $result['status']);

        $result = $this->request($product, 'variant-combinations', ['values' => json_encode($values)], true, false);
        $this->assertSame('ok', $result['status']);
        $input = ['rows' => json_encode($result['rows']), 'coste' => '', 'margen' => '', 'precio' => '5'];

        $result = $this->request($product, 'generate-variants', $input, false, true);
        $this->assertSame('error', $result['status']);
        $result = $this->request($product, 'generate-variants', $input, true, false);
        $this->assertSame('error', $result['status']);
        $this->assertCount(1, $product->getVariants());

        $result = $this->request($product, 'generate-variants', $input, true, true);
        $this->assertSame(['status' => 'ok', 'count' => 2], $result);
        $this->assertCount(2, $product->getVariants());
        Tools::log()::clear();
    }

    public function testFixedSelectors(): void
    {
        $product = $this->newProduct('VG-SEL');
        $fixed = $this->newAttribute('VG fijo', ['F'], 1);
        $generic = $this->newAttribute('VG a genérico', ['G']);
        $generator = new VariantGenerator($product);

        // el genérico va al hueco libre, aunque su nombre sea anterior
        $rows = $generator->combinations(array_merge($generic, $fixed));
        $this->assertCount(1, $generator->generate($rows));
        $variant = $product->getVariants()[0];
        $this->assertEquals($fixed[0], $variant->idatributovalor1);
        $this->assertEquals($generic[0], $variant->idatributovalor2);

        // dos atributos con el mismo selector no se pueden combinar
        $other = $this->newAttribute('VG otro fijo', ['O'], 1);
        $this->assertSame([], $generator->combinations(array_merge($fixed, $other)));
        $this->assertSame([], $generator->generate([['values' => array_merge($fixed, $other), 'reference' => 'VG-X']]));
        $this->assertCount(1, $product->getVariants());
        Tools::log()::clear();
    }

    public function testGenerateIsAllOrNothing(): void
    {
        $this->newProduct('VG-OCUPADA');
        $product = $this->newProduct('VG-TODO');
        $values = $this->newAttribute('VG talla', ['S', 'M', 'L']);
        $generator = new VariantGenerator($product);

        $rows = $generator->combinations($values);
        $rows[2]['reference'] = 'VG-OCUPADA';
        $this->assertSame([], $generator->generate($rows, 0, 0, 9));

        // no se ha creado ninguna y la principal sigue sin atributos
        $variants = $product->getVariants();
        $this->assertCount(1, $variants);
        $this->assertEmpty($variants[0]->idatributovalor1);
        $this->assertEquals(0, $variants[0]->precio);
        Tools::log()::clear();
    }

    public function testKeepsMainVariantWithStock(): void
    {
        $product = $this->newProduct('VG-STOCK', 5);
        $values = $this->newAttribute('VG talla', ['S', 'M']);
        $generator = new VariantGenerator($product);

        $rows = $generator->combinations($values);
        $this->assertSame(['VG-STOCK-S', 'VG-STOCK-M'], array_column($rows, 'reference'));
        $this->assertCount(2, $generator->generate($rows));
        $this->assertCount(3, $product->getVariants());
        $this->assertEmpty($generator->getMainVariant()->idatributovalor1);
    }

    public function testLimits(): void
    {
        $generator = new VariantGenerator($this->newProduct('VG-LIM'));
        $this->assertSame([], $generator->combinations([]));
        $this->assertSame([], $generator->combinations([-1]));

        // demasiados atributos
        $ids = [];
        for ($num = 1; $num <= VariantGenerator::MAX_ATTRIBUTES + 1; $num++) {
            $ids = array_merge($ids, $this->newAttribute('VG ' . $num, ['A']));
        }
        $this->assertSame([], $generator->combinations($ids));
        $this->assertCount(1, $generator->combinations(array_slice($ids, 1)));

        // demasiadas combinaciones
        $ids = [];
        for ($num = 1; $num <= 3; $num++) {
            $ids = array_merge($ids, $this->newAttribute('VG n' . $num, range(1, 8)));
        }
        $this->assertSame([], $generator->combinations($ids));
        Tools::log()::clear();
    }

    public function testReferencesFitAndAreUnique(): void
    {
        $this->newProduct('VG-UNI-M');
        $product = $this->newProduct('VG-UNI');
        $values = $this->newAttribute('VG talla', ['S', 'M']);
        $rows = (new VariantGenerator($product))->combinations($values);
        $this->assertSame(['VG-UNI', 'VG-UNI-M-2'], array_column($rows, 'reference'));

        $product = $this->newProduct('VG-REFERENCIA-MUY-LARGA-123456');
        $ids = array_merge(
            $this->newAttribute('VG a', ['Extragrande 1', 'Extragrande 2']),
            $this->newAttribute('VG b', ['Verde botella', 'Verde bosque']),
            $this->newAttribute('VG c', ['Algodón']),
            $this->newAttribute('VG d', ['日本'])
        );
        $generator = new VariantGenerator($product);
        $rows = $generator->combinations($ids);
        $references = array_column($rows, 'reference');
        $this->assertCount(4, array_unique($references));
        foreach ($references as $reference) {
            $this->assertLessThanOrEqual(30, mb_strlen($reference));
        }
        $this->assertCount(4, $generator->generate($rows));
    }

    protected function tearDown(): void
    {
        foreach ($this->products as $product) {
            $product->delete();
        }
        foreach ($this->attributes as $attribute) {
            $attribute->delete();
        }

        $this->logErrors();
    }

    /** Crea un atributo y devuelve los ids de sus valores. */
    private function newAttribute(string $name, array $values, int $selector = 0): array
    {
        $attribute = new Atributo();
        $attribute->nombre = $name;
        $attribute->num_selector = $selector;
        $this->assertTrue($attribute->save(), 'can-not-save-attribute');
        $this->attributes[] = $attribute;

        $ids = [];
        foreach ($values as $value) {
            $attValue = $attribute->getNewValue((string)$value);
            $this->assertTrue($attValue->save(), 'can-not-save-attribute-value');
            $ids[] = (int)$attValue->id;
        }

        return $ids;
    }

    private function newProduct(string $reference, float $stock = 0): Producto
    {
        $product = new Producto();
        $product->referencia = $reference;
        $product->stockfis = $stock;
        $this->assertTrue($product->save(), 'can-not-save-product');
        $this->products[] = $product;

        return $product;
    }

    private function request(Producto $product, string $action, array $input, bool $allowUpdate, bool $withToken): array
    {
        Tools::log()::clear();
        $controller = new EditProducto('EditProducto', '/EditProducto');
        $controller->user = new User();
        $controller->user->nick = 'test';
        if ($withToken) {
            $controller->multiRequestProtection->clearSeed();
            $controller->multiRequestProtection->addSeed($controller->user->nick);
            $input['multireqtoken'] = $controller->multiRequestProtection->newToken();
        }
        $controller->request = new Request(['query' => ['code' => $product->idproducto], 'request' => $input]);
        $controller->permissions = new ControllerPermissions();
        $controller->permissions->set(true, 1, false, $allowUpdate);

        $response = new Response();
        $response->disableSend(true);
        (new ReflectionProperty(EditProducto::class, 'response'))->setValue($controller, $response);

        $method = new ReflectionMethod(EditProducto::class, 'execPreviousAction');
        $this->assertFalse($method->invoke($controller, $action));

        return json_decode($response->getContent(), true);
    }
}
