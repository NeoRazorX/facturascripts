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
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Controller\EditUser;
use FacturaScripts\Core\KernelException;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class EditUserTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    /**
     * Un administrador puede cerrar las sesiones de otro usuario sin perder la suya.
     */
    public function testAdminCanCloseSessionsOfAnotherUser(): void
    {
        $admin = $this->getRandomUser();
        $admin->admin = true;
        $admin->newLogkey('127.0.0.1', 'phpunit');
        $adminLogkey = $admin->logkey;
        $user = $this->getRandomUser();
        $user->newLogkey('127.0.0.1', 'phpunit');
        $userLogkey = $user->logkey;

        $this->assertTrue($admin->save());
        $this->assertTrue($user->save());

        try {
            $controller = $this->runController($admin, ['code' => $user->nick], [
                'action' => 'close-sessions',
                'code' => $user->nick,
            ]);

            // el administrador no debe recibir la clave del otro usuario
            $this->assertNull($this->getLogkeyCookie($controller));

            $user->load($user->nick);
            $this->assertNotEmpty($user->logkey);
            $this->assertFalse($user->verifyLogkey($userLogkey));

            $admin->load($admin->nick);
            $this->assertTrue($admin->verifyLogkey($adminLogkey));
        } finally {
            $this->deleteUser($user->nick);
            $this->deleteUser($admin->nick);
        }
    }

    public function testAdminCannotDeleteItself(): void
    {
        $admin = $this->getRandomUser();
        $admin->admin = true;
        $this->assertTrue($admin->save());

        try {
            $this->runController($admin, ['code' => $admin->nick], [
                'action' => 'delete',
                'code' => $admin->nick,
            ]);

            $admin->load($admin->nick);
            $this->assertTrue($admin->exists());
        } finally {
            $this->deleteUser($admin->nick);
        }
    }

    public function testCannotDisplayExistingTwoFactorSecret(): void
    {
        $user = $this->getRandomUser();
        $user->enableTwoFactor('ABCDEFGHIJKLMNOP');
        $this->assertTrue($user->save());

        try {
            $controller = $this->runController($user, ['code' => $user->nick], [
                'action' => 'two-factor-enable',
                'code' => $user->nick,
            ]);

            $this->assertNotSame('EditUserTwoFactor', $controller->getTemplate());
        } finally {
            $this->deleteUser($user->nick);
        }
    }

    public function testPageOptionsOpenWithTheUserSelected(): void
    {
        $user = $this->getRandomUser();
        $this->assertTrue($user->save());

        try {
            $controller = $this->runController($user, ['code' => $user->nick], []);

            $settings = $controller->views['ListPageOption']->settings;
            $this->assertSame([
                'nick' => $user->nick,
                'url' => 'EditUser?code=' . rawurlencode($user->nick) . '&activetab=ListPageOption',
            ], $settings['rowUrlParams']);
        } finally {
            $this->deleteUser($user->nick);
        }
    }

    public function testUserCannotEditOrDisableTwoFactorForAnotherUser(): void
    {
        $user = $this->getRandomUser();
        $victim = $this->getRandomUser();
        $victim->enableTwoFactor('ABCDEFGHIJKLMNOP');
        $victimEmail = $victim->email;

        $this->assertTrue($user->save());
        $this->assertTrue($victim->save());

        try {
            $this->runController($user, ['code' => $user->nick], [
                'action' => 'edit',
                'code' => $victim->nick,
                'nick' => $victim->nick,
                'email' => 'modified@example.com',
                'newPassword' => 'modified-password-123',
                'newPassword2' => 'modified-password-123',
                'admin' => 'TRUE',
                'enabled' => 'TRUE',
                'level' => '99',
            ]);

            $victim->load($victim->nick);
            $this->assertSame($victimEmail, $victim->email);
            $this->assertFalse($victim->verifyPassword('modified-password-123'));

            $this->runController($user, ['code' => $user->nick], [
                'action' => 'two-factor-disable',
                'code' => $victim->nick,
            ]);

            $victim->load($victim->nick);
            $this->assertTrue($victim->two_factor_enabled);
            $this->assertSame('ABCDEFGHIJKLMNOP', $victim->two_factor_secret_key);
        } finally {
            $this->deleteUser($victim->nick);
            $this->deleteUser($user->nick);
        }
    }

    public function testUserCannotViewAnotherUser(): void
    {
        $user = $this->getRandomUser();
        $victim = $this->getRandomUser();
        $this->assertTrue($user->save());
        $this->assertTrue($victim->save());

        try {
            // el registro se puede indicar en code o en nick, y no siempre coinciden
            $requests = [
                [['code' => $victim->nick], []],
                [[], ['nick' => $victim->nick]],
                [[], ['nick' => $victim->nick, 'code' => $user->nick]],
                [['code' => $victim->nick], ['nick' => $user->nick, 'code' => $user->nick]],
            ];
            foreach ($requests as [$query, $request]) {
                $denied = false;
                try {
                    $this->runController($user, $query, $request);
                } catch (KernelException $exception) {
                    $denied = true;
                }
                $this->assertTrue($denied, json_encode([array_keys($query), array_keys($request)]));
            }

            // su propio perfil sí
            $controller = $this->runController($user, ['code' => $user->nick], []);
            $this->assertSame($user->nick, $controller->tab('EditUser')->model->nick);
        } finally {
            $this->deleteUser($victim->nick);
            $this->deleteUser($user->nick);
        }
    }

    public function testUserCannotModifyRestrictedFields(): void
    {
        $user = $this->getRandomUser();
        $user->lastip = '10.0.0.1';
        $this->assertTrue($user->save());

        $originalLevel = $user->level;
        try {
            $this->runController($user, ['code' => $user->nick], [
                'action' => 'edit',
                'code' => $user->nick,
                'nick' => $user->nick,
                'email' => $user->email,
                'langcode' => $user->langcode,
                'enabled' => 'TRUE',
                'level' => '99',
                'lastip' => '203.0.113.10',
                'lastbrowser' => 'modified',
            ]);

            $user->load($user->nick);
            $this->assertSame($originalLevel, $user->level);
            $this->assertSame('10.0.0.1', $user->lastip);
            $this->assertNotSame('modified', $user->lastbrowser);
        } finally {
            $this->deleteUser($user->nick);
        }
    }

    /**
     * Un usuario puede cerrar sus sesiones, pero no las de otro.
     */
    public function testUserCanOnlyCloseOwnSessions(): void
    {
        $user = $this->getRandomUser();
        $user->newLogkey('127.0.0.1', 'phpunit');
        $userLogkey = $user->logkey;
        $victim = $this->getRandomUser();
        $victim->newLogkey('127.0.0.1', 'phpunit');
        $victimLogkey = $victim->logkey;

        $this->assertTrue($user->save());
        $this->assertTrue($victim->save());

        try {
            // ni enviando el código de otro usuario en el formulario, ni también en la url
            foreach ([$user->nick, $victim->nick] as $queryCode) {
                try {
                    $this->runController($user, ['code' => $queryCode], [
                        'action' => 'close-sessions',
                        'code' => $victim->nick,
                    ]);
                } catch (KernelException $exception) {
                    // la ficha de otro usuario no se puede mostrar
                    $this->assertSame($victim->nick, $queryCode);
                }

                $victim->load($victim->nick);
                $this->assertTrue($victim->verifyLogkey($victimLogkey));
            }

            // las suyas sí: la clave anterior deja de servir en los otros dispositivos
            $controller = $this->runController($user, ['code' => $user->nick], [
                'action' => 'close-sessions',
                'code' => $user->nick,
            ]);
            $user->load($user->nick);
            $this->assertNotEmpty($user->logkey);
            $this->assertFalse($user->verifyLogkey($userLogkey));

            // pero este dispositivo recibe la clave nueva y mantiene la sesión
            $this->assertTrue($user->verifyLogkey($this->getLogkeyCookie($controller) ?? ''));
        } finally {
            $this->deleteUser($victim->nick);
            $this->deleteUser($user->nick);
        }
    }

    private function deleteUser(string $nick): void
    {
        $user = new User();
        if ($user->load($nick)) {
            $this->assertTrue($user->delete());
        }
    }

    /**
     * Devuelve la clave de sesión que el controlador envía al navegador, o null si no envía ninguna.
     */
    private function getLogkeyCookie(EditUser $controller): ?string
    {
        $response = (new ReflectionProperty(EditUser::class, 'response'))->getValue($controller);
        $cookies = (new ReflectionProperty(Response::class, 'cookies'))->getValue($response);
        return $cookies['fsLogkey']['value'] ?? null;
    }

    private function runController(User $user, array $query, array $request): EditUser
    {
        $controller = new EditUser('EditUser', '/EditUser');
        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($user->nick);
        $request['multireqtoken'] = $controller->multiRequestProtection->newToken();
        $controller->multiRequestProtection->clearSeed();
        $controller->request = new Request([
            'query' => $query,
            'request' => $request,
        ]);

        $permissions = new ControllerPermissions();
        $permissions->set(true, $user->admin ? 99 : 1, $user->admin, true);

        $response = new Response();
        $controller->privateCore($response, $user, $permissions);
        return $controller;
    }

    protected function setUp(): void
    {
        MiniLog::clear();
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
