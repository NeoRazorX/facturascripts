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

namespace FacturaScripts\Test\Core\Lib\AjaxForms;

use FacturaScripts\Core\Lib\AjaxForms\SalesHeaderHTML;
use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Session;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class CheckLevelTest extends TestCase
{
    use LogErrorsTrait;

    public function testAdminAlwaysPasses(): void
    {
        $user = new User();
        $user->nick = 'check-level-admin';
        $user->admin = true;
        $user->level = 0;
        Session::set('user', $user);

        $this->assertTrue(SalesHeaderHTML::checkLevel(0));
        $this->assertTrue(SalesHeaderHTML::checkLevel(99));
    }

    public function testUserLevel(): void
    {
        // el usuario de la sesión no se vuelve a buscar en la base de datos: basta con sus datos
        $user = new User();
        $user->nick = 'check-level-user';
        $user->admin = false;
        $user->level = 5;
        Session::set('user', $user);

        $this->assertTrue(SalesHeaderHTML::checkLevel(0));
        $this->assertTrue(SalesHeaderHTML::checkLevel(5));
        $this->assertFalse(SalesHeaderHTML::checkLevel(6));
    }

    public function testWithoutUser(): void
    {
        Session::set('user', new User());

        $this->assertFalse(SalesHeaderHTML::checkLevel(0));
        $this->assertFalse(SalesHeaderHTML::checkLevel(99));
    }

    protected function tearDown(): void
    {
        Session::set('user', new User());

        $this->logErrors();
    }
}
