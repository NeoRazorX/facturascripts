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

namespace FacturaScripts\Test\Core\Lib\ExtendedController;

use FacturaScripts\Core\Base\ControllerPermissions;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Controller\ListFormaPago;
use FacturaScripts\Dinamic\Model\FormaPago;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * El borrado múltiple es todo o nada: si una fila falla, no se anuncia ningún borrado.
 */
final class DeleteActionTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var FormaPago[] */
    private $methods = [];

    /** @var User */
    private $user;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    public function testDeleteAllRows(): void
    {
        $this->deleteRows([$this->methods[0]->codpago, $this->methods[1]->codpago]);

        $this->assertFalse($this->methods[0]->exists());
        $this->assertFalse($this->methods[1]->exists());
        $this->assertContains('record-deleted-correctly', $this->messages('notice'));
        $this->assertNotContains('record-deleted-error', $this->messages('warning'));
    }

    public function testFailureOnFirstRow(): void
    {
        $this->assertNothingDeleted([$this->defaultCode(), $this->methods[0]->codpago, $this->methods[1]->codpago]);
    }

    public function testFailureOnMiddleRow(): void
    {
        $this->assertNothingDeleted([$this->methods[0]->codpago, $this->defaultCode(), $this->methods[1]->codpago]);
    }

    private function assertNothingDeleted(array $codes): void
    {
        $this->deleteRows($codes);

        // la forma de pago predeterminada no se puede eliminar, así que se deshace todo
        $this->assertTrue($this->methods[0]->exists());
        $this->assertTrue($this->methods[1]->exists());
        $this->assertNotContains('record-deleted-correctly', $this->messages('notice'));
        $this->assertContains('record-deleted-error', $this->messages('warning'));
    }

    private function defaultCode(): string
    {
        return Tools::settings('default', 'codpago');
    }

    private function deleteRows(array $codes): void
    {
        $controller = new ListFormaPago('ListFormaPago', '/ListFormaPago');
        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($this->user->nick);
        $token = $controller->multiRequestProtection->newToken();
        $controller->multiRequestProtection->clearSeed();
        $controller->request = new Request(['request' => [
            'action' => 'delete',
            'activetab' => 'ListFormaPago',
            'codes' => $codes,
            'multireqtoken' => $token,
        ]]);
        $controller->active = 'ListFormaPago';

        // al cargar el listado tras la acción, el controlador consulta el método HTTP
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $permissions = new ControllerPermissions();
        $permissions->set(true, 1, true, true, false);

        $response = new Response();
        $response->disableSend(true);
        $controller->privateCore($response, $this->user, $permissions);
    }

    private function messages(string $level): array
    {
        return array_column(MiniLog::read('', [$level]), 'original');
    }

    protected function setUp(): void
    {
        MiniLog::clear();

        $this->user = $this->getRandomUser();
        $this->assertTrue($this->user->save());

        $this->methods = [];
        foreach (['A', 'B'] as $suffix) {
            $method = new FormaPago();
            $method->codpago = 'TEST' . $suffix . mt_rand(1, 999);
            $method->descripcion = 'Delete test ' . $suffix;
            $this->assertTrue($method->save());
            $this->methods[] = $method;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->methods as $method) {
            if ($method->exists()) {
                $method->delete();
            }
        }
        $this->user->delete();

        $this->logErrors();
    }
}
