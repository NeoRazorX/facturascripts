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

namespace FacturaScripts\Test\Core\Controller;

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Controller\EditProducto;
use FacturaScripts\Core\Model\CodeModel;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Model\AttachedFile;
use FacturaScripts\Dinamic\Model\Producto;
use FacturaScripts\Dinamic\Model\ProductoImagen;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class EditProductoTest extends TestCase
{
    use LogErrorsTrait;
    use RandomDataTrait;

    public function testSortImagesChecksPermissionTokenAndProduct(): void
    {
        if (false === function_exists('imagepng')) {
            $this->markTestSkipped('gd-not-available');
        }

        // un producto con dos imágenes y otro con una
        $product = $this->getRandomProduct();
        $this->assertTrue($product->save());
        $other = $this->getRandomProduct();
        $this->assertTrue($other->save());
        $first = $this->newImage($product, 1);
        $second = $this->newImage($product, 2);
        $foreign = $this->newImage($other, 5);

        try {
            $query = ['code' => $product->idproducto, 'action' => 'sort-images'];
            $input = ['orden' => [$second->id, $foreign->id, $first->id]];

            // sin permiso de modificación no se ordena
            $result = $this->sortImages($query, $input, false, true);
            $this->assertSame('error', $result['status']);
            $this->assertOrder([1, 2, 5], [$first, $second, $foreign]);

            // sin token tampoco
            $result = $this->sortImages($query, $input, true, false);
            $this->assertSame('error', $result['status']);
            $this->assertOrder([1, 2, 5], [$first, $second, $foreign]);

            // con permiso y token se ordenan las imágenes del producto, pero no las de otro
            $result = $this->sortImages($query, $input, true, true);
            $this->assertSame('ok', $result['status']);
            $this->assertOrder([2, 1, 5], [$first, $second, $foreign]);
        } finally {
            foreach ([$first, $second, $foreign] as $image) {
                $file = $image->getFile();
                $image->delete();
                $file->delete();
            }
            $product->delete();
            $other->delete();
        }
    }

    public function testStockTabsAreGroupedInWarehouse(): void
    {
        // createViews() cambia el límite estático de CodeModel, lo restauramos al terminar
        $limit = CodeModel::getLimit();

        try {
            $controller = new EditProducto('EditProducto', '/EditProducto');
            $controller->user = new User();
            $controller->user->admin = true;
            $method = new ReflectionMethod(EditProducto::class, 'createViews');
            $method->invoke($controller);

            $groups = $controller->getTabGroups();
        } finally {
            CodeModel::setLimit($limit);
        }

        // la definición del producto queda sin grupo y el stock, las reservas y lo pendiente de recibir, en almacén
        $this->assertSame(['', 'warehouse'], array_keys($groups));
        $this->assertSame(
            ['EditProducto', 'EditVariante', 'EditProductoImagen', 'docfiles', 'EditProductoProveedor'],
            array_keys($groups[''])
        );
        $this->assertSame(
            ['EditStock', 'ListLineaPedidoCliente', 'ListLineaPedidoProveedor'],
            array_keys($groups['warehouse'])
        );
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }

    private function assertOrder(array $expected, array $images): void
    {
        $current = [];
        foreach ($images as $image) {
            $this->assertTrue($image->reload());
            $current[] = (int)$image->orden;
        }

        $this->assertSame($expected, $current);
    }

    private function newImage(Producto $product, int $order): ProductoImagen
    {
        $name = 'edit-producto-test-' . uniqid() . '.png';
        $this->assertTrue(imagepng(imagecreatetruecolor(2, 2), FS_FOLDER . '/MyFiles/' . $name));
        $file = new AttachedFile();
        $file->path = $name;
        $this->assertTrue($file->save(), 'can-not-save-file');

        $image = new ProductoImagen();
        $image->idfile = $file->idfile;
        $image->idproducto = $product->idproducto;
        $image->orden = $order;
        $this->assertTrue($image->save(), 'can-not-save-image');

        return $image;
    }

    private function sortImages(array $query, array $input, bool $allowUpdate, bool $withToken): array
    {
        $controller = new EditProducto('EditProducto', '/EditProducto');
        $controller->user = new User();
        $controller->user->nick = 'test';

        if ($withToken) {
            $controller->multiRequestProtection->clearSeed();
            $controller->multiRequestProtection->addSeed($controller->user->nick);
            $input['multireqtoken'] = $controller->multiRequestProtection->newToken();
        }
        $controller->request = new Request(['query' => $query, 'request' => $input]);

        $controller->permissions = new ControllerPermissions();
        $controller->permissions->set(true, 1, false, $allowUpdate);

        $response = new Response();
        $response->disableSend(true);
        $property = new \ReflectionProperty(EditProducto::class, 'response');
        $property->setAccessible(true);
        $property->setValue($controller, $response);

        $method = new ReflectionMethod(EditProducto::class, 'sortImagesAction');
        $method->setAccessible(true);
        $this->assertFalse($method->invoke($controller));

        return json_decode($response->getContent(), true);
    }
}
