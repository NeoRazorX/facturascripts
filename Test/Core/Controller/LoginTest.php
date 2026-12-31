<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2024-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\Controller\Login;
use FacturaScripts\Core\DataSrc\Empresas;
use FacturaScripts\Core\Lib\MultiRequestProtection;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class LoginTest extends TestCase
{
    use RandomDataTrait;

    /** @var Login */
    private $controller;

    public function testBlockIP(): void
    {
        // bloqueamos la IP MAX_INCIDENT_COUNT - 1 veces y comprobamos que no se bloquea
        $ip = $this->getRandomIp();
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT - 1; $i++) {
            $this->controller->saveIncident($ip);
            $this->assertFalse($this->controller->userHasManyIncidents($ip));
        }

        // alcanzamos el umbral exacto y comprobamos que se bloquea
        $this->controller->saveIncident($ip);
        $this->assertTrue($this->controller->userHasManyIncidents($ip));

        // un incidente adicional sigue bloqueado
        $this->controller->saveIncident($ip);
        $this->assertTrue($this->controller->userHasManyIncidents($ip));

        // limpiamos la lista de IP bloqueadas
        $this->controller->clearIncidents();

        // comprobamos que la IP ya no está bloqueada
        $this->assertFalse($this->controller->userHasManyIncidents($ip));
    }

    public function testBlockIPExpired(): void
    {
        // bloqueamos la IP 10 veces con fecha de hace 2 horas y comprobamos que no se bloquea
        $ip = $this->getRandomIp();
        for ($i = 0; $i < 10; $i++) {
            $this->controller->saveIncident($ip, '', strtotime('-2 hours'));
            $this->assertFalse($this->controller->userHasManyIncidents($ip));
        }

        // bloqueamos la IP MAX_INCIDENT_COUNT - 1 veces más, con fecha actual, y comprobamos que no se bloquea
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT - 1; $i++) {
            $this->controller->saveIncident($ip);
            $this->assertFalse($this->controller->userHasManyIncidents($ip));
        }

        // bloqueamos la IP una vez más, con fecha actual, y comprobamos que se bloquea
        $this->controller->saveIncident($ip);
        $this->assertTrue($this->controller->userHasManyIncidents($ip));
    }

    public function testBlockUser(): void
    {
        // bloqueamos el usuario MAX_INCIDENT_COUNT - 1 veces, con IPs distintas, y comprobamos que no se bloquea
        $user = 'user1';
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT - 1; $i++) {
            $ip = $this->getRandomIp();
            $this->controller->saveIncident($ip, $user);
            $this->assertFalse($this->controller->userHasManyIncidents($ip, $user));
        }

        // alcanzamos el umbral exacto y comprobamos que se bloquea
        $ip = $this->getRandomIp();
        $this->controller->saveIncident($ip, $user);
        $this->assertTrue($this->controller->userHasManyIncidents($ip, $user));

        // un incidente adicional sigue bloqueado
        $ip = $this->getRandomIp();
        $this->controller->saveIncident($ip, $user);
        $this->assertTrue($this->controller->userHasManyIncidents($ip, $user));
    }

    public function testBlockUserExpired(): void
    {
        // bloqueamos el usuario 10 veces, con IPs distintas y fecha de hace 2 horas
        $user = 'user2';
        for ($i = 0; $i < 10; $i++) {
            $ip = $this->getRandomIp();
            $this->controller->saveIncident($ip, $user, strtotime('-2 hours'));
            $this->assertFalse($this->controller->userHasManyIncidents($ip, $user));
        }

        // bloqueamos el usuario MAX_INCIDENT_COUNT - 1 veces más, con IPs distintas y fecha actual
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT - 1; $i++) {
            $ip = $this->getRandomIp();
            $this->controller->saveIncident($ip, $user);
            $this->assertFalse($this->controller->userHasManyIncidents($ip, $user));
        }

        // alcanzamos el umbral exacto y comprobamos que se bloquea
        $ip = $this->getRandomIp();
        $this->controller->saveIncident($ip, $user);
        $this->assertTrue($this->controller->userHasManyIncidents($ip, $user));
    }

    public function testChangePasswordNeedsSecret(): void
    {
        // el sufijo numérico garantiza que la contraseña cumple la política aunque el hex no traiga dígitos
        $oldPassword = 'Old-password-' . bin2hex(random_bytes(4)) . '1';
        $newPassword = 'New-password-' . bin2hex(random_bytes(4)) . '2';
        $user = $this->getRandomUser();
        $user->setPassword($oldPassword);
        $this->assertTrue($user->save());

        $previousIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $ip = $this->getRandomIp();
        $_SERVER['REMOTE_ADDR'] = $ip;

        try {
            // sin contraseña de base de datos ni clave de recuperación, nunca se cambia la contraseña
            $controller = new TestableLogin('Login', '/login');
            $controller->recoverySecret = '';
            for ($i = 0; $i <= Login::MAX_INCIDENT_COUNT; $i++) {
                $this->changePassword($controller, $user->nick, $newPassword, '');
            }
            $this->assertTrue($this->reloadUser($user)->verifyPassword($oldPassword), 'changed-with-empty-secret');

            // y esos intentos no cuentan como incidentes, porque no hay secreto que adivinar
            $this->assertFalse($controller->userHasManyIncidents($ip, $user->nick));

            // con clave de recuperación, una clave vacía o incorrecta no sirve
            $controller->recoverySecret = 'recovery-' . bin2hex(random_bytes(4));
            $this->changePassword($controller, $user->nick, $newPassword, '');
            $this->changePassword($controller, $user->nick, $newPassword, 'wrong-key');
            $this->assertTrue($this->reloadUser($user)->verifyPassword($oldPassword), 'changed-with-wrong-secret');

            // la clave correcta sí cambia la contraseña
            $this->changePassword($controller, $user->nick, $newPassword, $controller->recoverySecret);
            $this->assertTrue(
                $this->reloadUser($user)->verifyPassword($newPassword),
                'not-changed-with-secret: ' . json_encode(array_column(Tools::log()->read(), 'original'))
            );
        } finally {
            if (null === $previousIp) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previousIp;
            }
            $user->delete();
        }
    }

    public function testClearIncidentsRemovesBothLists(): void
    {
        $ip = $this->getRandomIp();
        $user = 'carol';
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT; $i++) {
            $this->controller->saveIncident($ip, $user);
        }
        $this->assertTrue($this->controller->userHasManyIncidents($ip));
        $this->assertTrue($this->controller->userHasManyIncidents($ip, $user));

        $this->controller->clearIncidents();

        $this->assertFalse($this->controller->userHasManyIncidents($ip));
        $this->assertFalse($this->controller->userHasManyIncidents($ip, $user));
    }

    public function testFormTokenIgnoresStaleNickCookie(): void
    {
        // el formulario de login genera el token sin nick
        $token = $this->newToken('');

        // aunque el navegador conserve la cookie fsNick de una sesión anterior, el token es válido
        $request = new Request([
            'cookies' => ['fsNick' => 'admin'],
            'request' => ['multireqtoken' => $token],
        ]);
        $this->assertTrue($this->invoke('validateFormToken', [$request]));
    }

    public function testIncidentsAreIndependentBetweenUsers(): void
    {
        // un usuario acumula incidentes hasta justo por debajo del umbral
        $ip = $this->getRandomIp();
        $userA = 'alice';
        $userB = 'bob';
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT - 1; $i++) {
            $this->controller->saveIncident($this->getRandomIp(), $userA);
        }

        // otro usuario, consultado desde una IP nueva, no debe verse afectado
        $this->assertFalse($this->controller->userHasManyIncidents($ip, $userB));
    }

    public function testLoginOnlyCountsFailedAttempts(): void
    {
        // usuario con 2FA, para que el login correcto termine sin redirigir
        $password = 'test-password-' . bin2hex(random_bytes(4));
        $user = $this->getRandomUser();
        $user->setPassword($password);
        $user->enableTwoFactor('ABCDEFGHIJKLMNOP');
        $this->assertTrue($user->save());

        $previousIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $ip = $this->getRandomIp();
        $_SERVER['REMOTE_ADDR'] = $ip;

        try {
            // los logins correctos liberan el intento reservado y no cuentan como incidentes
            for ($i = 0; $i < Login::MAX_INCIDENT_COUNT; $i++) {
                $this->login($user->nick, $password);
            }
            $this->assertFalse($this->controller->userHasManyIncidents($ip, $user->nick));
            $this->assertSame($user->nick, $this->controller->two_factor_user);

            // los fallidos sí cuentan, hasta bloquear la IP y el usuario
            for ($i = 0; $i < Login::MAX_INCIDENT_COUNT; $i++) {
                $this->login($user->nick, 'wrong-password');
            }
            $this->assertTrue($this->controller->userHasManyIncidents($ip));
            $this->assertTrue($this->controller->userHasManyIncidents($this->getRandomIp(), $user->nick));
        } finally {
            if (null === $previousIp) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previousIp;
            }
            $user->delete();
        }
    }

    public function testLogoutIsIdempotent(): void
    {
        $user = $this->getRandomUser();
        $user->setPassword('test-password-' . bin2hex(random_bytes(4)));
        $user->newLogkey('127.0.0.1', 'phpunit');
        $this->assertTrue($user->save());
        $logkey = $user->logkey;

        // sin permitir varias sesiones, cerrar la sesión invalida la logkey
        $previous = Tools::settings('default', 'multi_session', false);
        Tools::settingsSet('default', 'multi_session', false);

        try {
            $controller = new TestableLogin('Login', '/login');
            $request = new Request([
                'cookies' => ['fsNick' => $user->nick, 'fsLogkey' => $logkey],
                'query' => ['action' => 'logout', 'multireqtoken' => $this->newToken($user->nick)],
            ]);

            // la primera petición cierra la sesión: invalida la logkey, borra las cookies y redirige al login
            $this->invokeOn($controller, 'logoutAction', [$request]);
            $this->assertFalse($this->reloadUser($user)->verifyLogkey($logkey));
            $this->assertSame(1, $controller->cookiesCleared);
            $this->assertSame(1, $controller->redirects);

            // la misma petición repetida con las cookies aún puestas (doble clic) termina igual, sin avisos
            Tools::log()->clear();
            $this->invokeOn($controller, 'logoutAction', [$request]);
            $this->assertSame(2, $controller->cookiesCleared);
            $this->assertSame(2, $controller->redirects);
            $this->assertEmpty(Tools::log()->read('', ['warning', 'error']));

            // y repetida ya sin cookies (recarga, botón atrás) solo redirige al login
            $request = new Request([
                'query' => ['action' => 'logout', 'multireqtoken' => $request->query('multireqtoken')],
            ]);
            $this->invokeOn($controller, 'logoutAction', [$request]);
            $this->assertSame(2, $controller->cookiesCleared);
            $this->assertSame(3, $controller->redirects);
            $this->assertEmpty(Tools::log()->read('', ['warning', 'error']));
        } finally {
            Tools::settingsSet('default', 'multi_session', $previous);
            $user->delete();
        }
    }

    public function testLogoutTokenRequiresNick(): void
    {
        // el enlace de cerrar sesión se genera en páginas con sesión, con el nick en la semilla
        $request = new Request([
            'cookies' => ['fsNick' => 'admin'],
            'query' => ['multireqtoken' => $this->newToken('admin')],
        ]);
        $this->assertTrue($this->invoke('checkFormToken', [$request, 'admin']));

        // un token sin el nick no sirve para cerrar la sesión de ese usuario
        $request = new Request([
            'cookies' => ['fsNick' => 'admin'],
            'query' => ['multireqtoken' => $this->newToken('')],
        ]);
        $this->assertFalse($this->invoke('checkFormToken', [$request, 'admin']));
    }

    public function testLogoutWithInvalidTokenKeepsSession(): void
    {
        $user = $this->getRandomUser();
        $user->setPassword('test-password-' . bin2hex(random_bytes(4)));
        $user->newLogkey('127.0.0.1', 'phpunit');
        $this->assertTrue($user->save());

        try {
            // un token sin el nick (CSRF) no cierra la sesión
            $controller = new TestableLogin('Login', '/login');
            $request = new Request([
                'cookies' => ['fsNick' => $user->nick, 'fsLogkey' => $user->logkey],
                'query' => ['action' => 'logout', 'multireqtoken' => $this->newToken('')],
            ]);
            $this->invokeOn($controller, 'logoutAction', [$request]);
            $this->assertTrue($this->reloadUser($user)->verifyLogkey($user->logkey));
            $this->assertSame(0, $controller->cookiesCleared);
            $this->assertSame(0, $controller->redirects);
        } finally {
            $user->delete();
        }
    }

    /**
     * Con varias sesiones permitidas, cerrar la sesión solo afecta al dispositivo que la cierra.
     */
    public function testLogoutWithMultiSessionKeepsOtherDevices(): void
    {
        $user = $this->getRandomUser();
        $user->newLogkey('127.0.0.1', 'phpunit');
        $this->assertTrue($user->save());

        $previous = Tools::settings('default', 'multi_session', false);
        Tools::settingsSet('default', 'multi_session', true);

        try {
            $controller = new TestableLogin('Login', '/login');
            $request = new Request([
                'cookies' => ['fsNick' => $user->nick, 'fsLogkey' => $user->logkey],
                'query' => ['action' => 'logout', 'multireqtoken' => $this->newToken($user->nick)],
            ]);
            $this->invokeOn($controller, 'logoutAction', [$request]);

            // este dispositivo pierde las cookies, pero la clave sigue siendo válida en los demás
            $this->assertSame(1, $controller->cookiesCleared);
            $this->assertSame(1, $controller->redirects);
            $this->assertTrue($this->reloadUser($user)->verifyLogkey($user->logkey));
        } finally {
            Tools::settingsSet('default', 'multi_session', $previous);
            $user->delete();
        }
    }

    public function testMissingUserNameDoesNotFail(): void
    {
        $previousIp = $_SERVER['REMOTE_ADDR'] ?? null;
        $ip = $this->getRandomIp();
        $_SERVER['REMOTE_ADDR'] = $ip;

        try {
            // un formulario sin el nombre de usuario no debe provocar un TypeError
            foreach (['changePasswordAction', 'twoFactorValidationAction'] as $action) {
                $request = new Request([
                    'request' => ['multireqtoken' => $this->newToken('')],
                ]);
                $this->invoke($action, [$request]);
            }

            // la verificación en dos pasos sin usuario cuenta como incidente de la IP
            $incidents = array_filter($this->invoke('getIpList', []), function ($item) use ($ip) {
                return $item['ip'] === $ip;
            });
            $this->assertNotEmpty($incidents);
        } finally {
            if (null === $previousIp) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previousIp;
            }
        }
    }

    public function testRecoverySecretIsDbPasswordWhenSet(): void
    {
        // con contraseña de base de datos, el secreto es esa contraseña
        $dbPassword = (string)Tools::config('db_pass', '');
        if ('' === $dbPassword) {
            $this->markTestSkipped('database-without-password');
        }

        $this->assertSame($dbPassword, $this->invoke('getRecoverySecret', []));
    }

    public function testReleaseAttemptOnlyRemovesThatAttempt(): void
    {
        // dejamos la IP y el usuario a un incidente del umbral
        $ip = $this->getRandomIp();
        $user = 'dave';
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT - 1; $i++) {
            $this->controller->saveIncident($ip, $user);
        }

        // el intento reservado alcanza el umbral
        $attempt = $this->controller->reserveAttempt($ip, $user);
        $this->assertNotNull($attempt);
        $this->assertTrue($this->controller->userHasManyIncidents($ip, $user));

        // al liberarlo, los incidentes anteriores se mantienen
        $this->controller->releaseAttempt($attempt);
        $this->assertFalse($this->controller->userHasManyIncidents($ip, $user));

        // un identificador vacío no libera los incidentes sin reserva
        $this->controller->releaseAttempt('');
        $this->controller->saveIncident($ip, $user);
        $this->assertTrue($this->controller->userHasManyIncidents($ip, $user));
    }

    public function testReservedAttemptsCountWhileInFlight(): void
    {
        // los intentos simultáneos se reservan antes de verificar la contraseña,
        // así que los que siguen en curso ya cuentan para el umbral
        $ip = $this->getRandomIp();
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT; $i++) {
            $this->assertNotNull($this->controller->reserveAttempt($ip, 'user' . $i));
        }

        // el siguiente intento se bloquea, aunque ninguno de los anteriores haya terminado
        $this->assertNull($this->controller->reserveAttempt($ip, 'another-user'));
        $this->assertTrue($this->controller->userHasManyIncidents($ip));
    }

    public function testSaveIncidentWithoutUserOnlyAffectsIpList(): void
    {
        // varios incidentes sin usuario no deben acumular contador por usuario
        $ip = $this->getRandomIp();
        $user = 'ghost';
        for ($i = 0; $i < Login::MAX_INCIDENT_COUNT; $i++) {
            $this->controller->saveIncident($ip);
        }

        // la IP sí está bloqueada
        $this->assertTrue($this->controller->userHasManyIncidents($ip));

        // pero un usuario no relacionado consultado desde otra IP no
        $this->assertFalse($this->controller->userHasManyIncidents($this->getRandomIp(), $user));
    }

    public function testTitleBeforeAndAfterWizard(): void
    {
        $homepage = Tools::settings('default', 'homepage');

        try {
            // antes del asistente no se muestra el nombre provisional de la empresa
            Tools::settingsSet('default', 'homepage', null);
            $this->runController();
            $this->assertSame('FacturaScripts', $this->controller->title);

            // después del asistente se muestra el nombre de la empresa
            Tools::settingsSet('default', 'homepage', 'Root');
            $this->runController();
            $this->assertSame(Empresas::default()->nombrecorto, $this->controller->title);
        } finally {
            Tools::settingsSet('default', 'homepage', $homepage);
        }
    }

    private function changePassword(Login $controller, string $nick, string $password, string $secret): void
    {
        $request = new Request([
            'request' => [
                'fsNewUserPasswd' => $nick,
                'fsNewPasswd' => $password,
                'fsNewPasswd2' => $password,
                'fsDbPasswd' => $secret,
                'multireqtoken' => $this->newToken(''),
            ],
        ]);
        (new ReflectionMethod(Login::class, 'changePasswordAction'))->invokeArgs($controller, [$request]);
    }

    private function getRandomIp(): string
    {
        return rand(1, 255) . '.' . rand(1, 255) . '.' . rand(1, 255) . '.' . rand(1, 255);
    }

    private function invoke(string $method, array $args)
    {
        return (new ReflectionMethod(Login::class, $method))->invokeArgs($this->controller, $args);
    }

    private function invokeOn(Login $controller, string $method, array $args)
    {
        return (new ReflectionMethod(Login::class, $method))->invokeArgs($controller, $args);
    }

    private function login(string $nick, string $password): void
    {
        $request = new Request([
            'request' => [
                'fsNick' => $nick,
                'fsPassword' => $password,
                'multireqtoken' => $this->newToken(''),
            ],
        ]);
        $this->invoke('loginAction', [$request]);
    }

    private function newToken(string $seed): string
    {
        $multiRequestProtection = new MultiRequestProtection();
        $multiRequestProtection->clearSeed();
        $multiRequestProtection->addSeed($seed);
        return $multiRequestProtection->newToken();
    }

    private function reloadUser(User $user): User
    {
        $reloaded = new User();
        $this->assertTrue($reloaded->load($user->nick));
        return $reloaded;
    }

    private function runController(): void
    {
        // run() imprime la página de login, que no necesitamos
        ob_start();
        $this->controller->run();
        ob_end_clean();
    }

    protected function setUp(): void
    {
        $this->controller = new Login('Login', '/login');
        $this->controller->clearIncidents();
    }

    protected function tearDown(): void
    {
        $this->controller->clearIncidents();
        (new MultiRequestProtection())->clearSeed();
    }
}

final class TestableLogin extends Login
{
    /** @var int */
    public $cookiesCleared = 0;

    /** @var string */
    public $recoverySecret = '';

    /** @var int */
    public $redirects = 0;

    protected function clearCookies(Request $request): void
    {
        $this->cookiesCleared++;
    }

    protected function getRecoverySecret(): string
    {
        return $this->recoverySecret;
    }

    protected function redirectToLogin(): void
    {
        $this->redirects++;
    }
}
