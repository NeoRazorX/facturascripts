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

namespace FacturaScripts\Test\Core\Lib\API;

use FacturaScripts\Core\Lib\API\APIModel;
use FacturaScripts\Core\Lib\Calculator;
use FacturaScripts\Core\Model\ApiKey;
use FacturaScripts\Core\Model\Base\ModelClass as BaseModelClass;
use FacturaScripts\Core\Model\Base\ModelTrait as BaseModelTrait;
use FacturaScripts\Core\Model\Contacto;
use FacturaScripts\Core\Model\Divisa;
use FacturaScripts\Core\Model\PedidoProveedor;
use FacturaScripts\Core\Model\Settings;
use FacturaScripts\Core\Model\User;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class APIModelTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();
    }

    public function testUserHidesSensitiveFieldsOnGet(): void
    {
        $user = $this->createUser();

        $body = $this->callApi('User', 'GET', [$user->nick]);

        $this->assertArrayHasKey('nick', $body);
        $this->assertEquals($user->nick, $body['nick']);
        $this->assertArrayNotHasKey('password', $body);
        $this->assertArrayNotHasKey('logkey', $body);
        $this->assertArrayNotHasKey('two_factor_secret_key', $body);

        $this->assertTrue($user->delete());
    }

    public function testUserHidesSensitiveFieldsOnList(): void
    {
        $user = $this->createUser();

        $body = $this->callApi('User', 'GET', []);

        $this->assertNotEmpty($body);
        foreach ($body as $row) {
            $this->assertArrayNotHasKey('password', $row);
            $this->assertArrayNotHasKey('logkey', $row);
            $this->assertArrayNotHasKey('two_factor_secret_key', $row);
        }

        $this->assertTrue($user->delete());
    }

    public function testUserHidesSensitiveFieldsOnSchema(): void
    {
        $body = $this->callApi('User', 'GET', ['schema']);

        $this->assertNotEmpty($body);
        $this->assertArrayHasKey('nick', $body);
        $this->assertArrayNotHasKey('password', $body);
        $this->assertArrayNotHasKey('logkey', $body);
        $this->assertArrayNotHasKey('two_factor_secret_key', $body);
    }

    public function testUserHidesSensitiveFieldsOnDuplicatePost(): void
    {
        $user = $this->createUser();

        $body = $this->callApi('User', 'POST', [], ['nick' => $user->nick]);

        $this->assertArrayHasKey('error', $body);
        $this->assertArrayHasKey('data', $body);
        $this->assertSame($user->nick, $body['data']['nick']);
        $this->assertArrayNotHasKey('password', $body['data']);
        $this->assertArrayNotHasKey('logkey', $body['data']);
        $this->assertArrayNotHasKey('two_factor_secret_key', $body['data']);

        $this->assertTrue($user->delete());
    }

    public function testApiKeyHidesApikeyField(): void
    {
        $key = new ApiKey();
        $key->description = 'test-apimodel';
        $this->assertTrue($key->save());

        $body = $this->callApi('ApiKey', 'GET', [(string)$key->id]);
        $this->assertArrayHasKey('description', $body);
        $this->assertArrayNotHasKey('apikey', $body);

        $listBody = $this->callApi('ApiKey', 'GET', []);
        foreach ($listBody as $row) {
            $this->assertArrayNotHasKey('apikey', $row);
        }

        $schemaBody = $this->callApi('ApiKey', 'GET', ['schema']);
        $this->assertArrayNotHasKey('apikey', $schemaBody);
        $this->assertArrayHasKey('description', $schemaBody);

        $this->assertTrue($key->delete());
    }

    public function testPutRejectsHiddenFields(): void
    {
        $user = $this->createUser();
        $user->newLogkey('127.0.0.1');
        $this->assertTrue($user->save());
        $originalPassword = $user->password;
        $originalLogkey = $user->logkey;

        foreach (['PUT', 'PATCH'] as $method) {
            $response = new Response();
            $body = $this->callApi('User', $method, [$user->nick], [
                'email' => 'changed@test.local',
                'logkey' => 'attacker-logkey',
                'password' => password_hash('attacker', PASSWORD_DEFAULT),
            ], [], $response);
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'hidden-fields-not-rejected-' . $method);
            $this->assertStringContainsString('fields not allowed: logkey, password', $body['error'] ?? '');
        }

        // no se ha modificado nada, ni siquiera los campos permitidos
        $this->assertTrue($user->reload());
        $this->assertSame($originalPassword, $user->password);
        $this->assertSame($originalLogkey, $user->logkey);
        $this->assertNotSame('changed@test.local', $user->email);

        // los campos permitidos se siguen pudiendo actualizar
        $response = new Response();
        $body = $this->callApi('User', 'PUT', [$user->nick], ['email' => 'changed@test.local'], [], $response);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode(), 'allowed-field-not-updated');
        $this->assertArrayNotHasKey('password', $body['data'] ?? []);
        $this->assertTrue($user->reload());
        $this->assertSame('changed@test.local', $user->email);

        $this->assertTrue($user->delete());
    }

    public function testPutNewPasswordIsHashed(): void
    {
        $user = $this->createUser();

        $response = new Response();
        $body = $this->callApi('User', 'PUT', [$user->nick], [
            'newPassword' => 'ChangedPassword456',
            'newPassword2' => 'ChangedPassword456',
        ], [], $response);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode(), 'password-not-updated');
        $this->assertArrayNotHasKey('password', $body['data'] ?? []);

        // se guarda el hash, nunca la contraseña en claro
        $this->assertTrue($user->reload());
        $this->assertNotSame('ChangedPassword456', $user->password);
        $this->assertNotEmpty(password_get_info($user->password)['algo'], 'password-not-hashed');
        $this->assertTrue($user->verifyPassword('ChangedPassword456'), 'new-password-not-valid');
        $this->assertFalse($user->verifyPassword('TestPassword123!'), 'old-password-still-valid');

        $this->assertTrue($user->delete());
    }

    public function testPostRejectsHiddenFields(): void
    {
        $nick = 'apimodel_' . Tools::randomString(6);

        $response = new Response();
        $body = $this->callApi('User', 'POST', [], [
            'nick' => $nick,
            'email' => $nick . '@test.local',
            'two_factor_secret_key' => 'ATTACKERSECRET',
        ], [], $response);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'hidden-field-not-rejected');
        $this->assertStringContainsString('fields not allowed: two_factor_secret_key', $body['error'] ?? '');
        $this->assertFalse((new User())->load($nick), 'user-created-with-hidden-field');

        $response = new Response();
        $body = $this->callApi('ApiKey', 'POST', [], [
            'description' => 'test-apimodel',
            'apikey' => 'attacker-chosen-key',
        ], [], $response);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'apikey-not-rejected');
        $this->assertStringContainsString('fields not allowed: apikey', $body['error'] ?? '');
        $this->assertFalse((new ApiKey())->loadWhereEq('apikey', 'attacker-chosen-key'), 'apikey-created');
    }

    public function testPutCastsNumericFields(): void
    {
        // creamos un pedido de proveedor con una línea
        $supplier = $this->getRandomSupplier();
        $this->assertTrue($supplier->save(), 'can-not-save-supplier');

        $doc = new PedidoProveedor();
        $doc->setSubject($supplier);
        $this->assertTrue($doc->save(), 'can-not-create-order');

        $line = $doc->getNewLine();
        $line->pvpunitario = 100;
        $this->assertTrue($line->save(), 'can-not-save-line');

        $lines = $doc->getLines();
        $this->assertTrue(Calculator::calculate($doc, $lines, true), 'can-not-update-order');
        $total = $doc->total;

        // un importe vacío o no numérico no debe llegar como cadena a la suma de los totales
        foreach (['', 'abc'] as $value) {
            $response = new Response();
            $body = $this->callApi('PedidoProveedor', 'PUT', [(string)$doc->idpedido], [
                'observaciones' => 'test-' . $value,
                'totalsuplidos' => $value,
            ], [], $response);
            $this->assertEquals(Response::HTTP_OK, $response->getHttpCode(), 'order-not-updated-' . $value);
            $this->assertNull($body['data']['totalsuplidos'], 'totalsuplidos-not-null-' . $value);

            $this->assertTrue($doc->reload());
            $this->assertSame('test-' . $value, $doc->observaciones);
            $this->assertEquals($total, $doc->total);
        }

        // un importe numérico se convierte a float y un entero, a int
        $response = new Response();
        $body = $this->callApi('PedidoProveedor', 'PUT', [(string)$doc->idpedido], [
            'dtopor1' => '0',
            'numdocs' => '3',
        ], [], $response);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode(), 'order-not-updated-numeric');
        $this->assertSame(3, $body['data']['numdocs']);
        $this->assertTrue($doc->reload());
        $this->assertSame(0.0, $doc->dtopor1);
        $this->assertSame(3, $doc->numdocs);

        // la cadena 'null' sigue asignando null
        $response = new Response();
        $this->callApi('PedidoProveedor', 'PUT', [(string)$doc->idpedido], ['numdocs' => 'null'], [], $response);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode(), 'order-not-updated-null');
        $this->assertTrue($doc->reload());
        $this->assertNull($doc->numdocs);

        // eliminamos
        $this->assertTrue($doc->delete());
        $this->assertTrue($supplier->getDefaultAddress()->delete());
        $this->assertTrue($supplier->delete());
    }

    public function testPostCastsNumericFields(): void
    {
        $code = 'T' . mt_rand(10, 99);
        $divisa = new Divisa();
        if ($divisa->load($code)) {
            $this->assertTrue($divisa->delete());
        }

        // tasaconv no admite nulos: un valor no numérico pasa a 0.0 y el modelo lo rechaza
        $response = new Response();
        $this->callApi('Divisa', 'POST', [], [
            'coddivisa' => $code,
            'descripcion' => 'test-apimodel',
            'tasaconv' => 'abc',
        ], [], $response);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'bad-rate-not-rejected');
        $this->assertFalse($divisa->load($code), 'currency-created-with-bad-rate');

        // tasaconvcompra admite nulos: un valor vacío pasa a null
        $response = new Response();
        $body = $this->callApi('Divisa', 'POST', [], [
            'coddivisa' => $code,
            'descripcion' => 'test-apimodel',
            'tasaconv' => '1.5',
            'tasaconvcompra' => '',
        ], [], $response);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode(), 'currency-not-created');
        $this->assertSame(1.5, $body['data']['tasaconv']);
        $this->assertNull($body['data']['tasaconvcompra']);

        $this->assertTrue($divisa->load($code));
        $this->assertSame(1.5, $divisa->tasaconv);
        $this->assertTrue($divisa->delete());
    }

    public function testPostCantOverwriteWithEquivalentKey(): void
    {
        // la clave entera se convierte después de buscar duplicados
        $contact = new Contacto();
        $contact->nombre = 'test-apimodel';
        $this->assertTrue($contact->save());
        foreach (['', '.0', '.4', '.9', 'e0'] as $suffix) {
            $response = new Response();
            $this->callApi('Contacto', 'POST', [], [
                'idcontacto' => $contact->idcontacto . $suffix,
                'nombre' => 'changed',
            ], [], $response);
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'key-suffix: ' . $suffix);
            $this->assertTrue($contact->reload());
            $this->assertEquals('test-apimodel', $contact->nombre, 'key-suffix: ' . $suffix);
        }
        $this->assertTrue($contact->delete());

        // la clave de texto se recorta en el test() del modelo
        $serie = $this->getRandomSerie();
        $this->assertTrue($serie->save());
        $description = $serie->descripcion;
        foreach ([' %s', '%s ', "\t%s"] as $format) {
            $response = new Response();
            $this->callApi('Serie', 'POST', [], [
                'codserie' => sprintf($format, $serie->codserie),
                'descripcion' => 'changed',
            ], [], $response);
            $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'key-format: ' . $format);
            $this->assertTrue($serie->reload());
            $this->assertEquals($description, $serie->descripcion, 'key-format: ' . $format);
        }
        $this->assertTrue($serie->delete());
    }

    public function testPutNeverCreatesRecords(): void
    {
        $contact = new Contacto();
        $contact->nombre = 'test-apimodel';
        $this->assertTrue($contact->save());

        // MySQL encuentra el registro 2 con la clave 2abc y PostgreSQL no lo encuentra
        $count = Contacto::count();
        $this->callApi('Contacto', 'PUT', [], ['idcontacto' => $contact->idcontacto . 'abc', 'nombre' => 'changed']);
        $this->assertEquals($count, Contacto::count());

        // con la clave correcta se modifica
        $response = new Response();
        $this->callApi('Contacto', 'PUT', [(string)$contact->idcontacto], ['nombre' => 'changed'], [], $response);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode());
        $this->assertTrue($contact->reload());
        $this->assertEquals('changed', $contact->nombre);

        $this->assertTrue($contact->delete());
    }

    public function testListRejectsInjectedOperation(): void
    {
        $user = $this->createUser();

        // el conector de un filtro no puede llevar SQL
        $response = new Response();
        $body = $this->callApi('User', 'GET', [], [], [
            'filter' => ['nick' => $user->nick, 'email' => 'none'],
            'operation' => ['email' => 'OR 1=1 --'],
        ], $response);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'injected-operation-not-rejected');
        $this->assertStringContainsString('operation not allowed', $body['error'] ?? '');

        // AND y OR siguen funcionando
        $body = $this->callApi('User', 'GET', [], [], [
            'filter' => ['nick' => $user->nick, 'email' => 'none'],
            'operation' => ['email' => 'or'],
        ]);
        $this->assertEquals([$user->nick], array_column($body, 'nick'), 'or-operation-not-applied');

        $this->assertTrue($user->delete());
    }

    public function testListRejectsInjectedSortDirection(): void
    {
        $user = $this->createUser();

        // la dirección del orden no puede llevar SQL
        $response = new Response();
        $body = $this->callApi('User', 'GET', [], [], [
            'filter' => ['nick' => $user->nick],
            'sort' => ['nick' => 'ASC,(SELECT 1)'],
        ], $response);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'injected-sort-not-rejected');
        $this->assertStringContainsString('fields not allowed: nick', $body['error'] ?? '');

        // ASC y DESC siguen funcionando, sin distinguir mayúsculas
        $body = $this->callApi('User', 'GET', [], [], [
            'filter' => ['nick' => $user->nick],
            'sort' => ['nick' => 'desc'],
        ]);
        $this->assertEquals([$user->nick], array_column($body, 'nick'), 'desc-sort-not-applied');

        $this->assertTrue($user->delete());
    }

    public function testListRejectsFilterAndSortOnColumnWithHiddenKeys(): void
    {
        // grupo de configuración con una clave oculta (properties.password)
        $settings = new Settings();
        $settings->name = 'apimodel_' . Tools::randomString(6);
        $settings->setProperty('host', 'smtp.test.local');
        $settings->setProperty('password', 'S3cretApiTest');
        $this->assertTrue($settings->save());

        try {
            // la respuesta normal no incluye la clave oculta
            $body = $this->callApi('Settings', 'GET', [], [], ['filter' => ['name' => $settings->name]]);
            $this->assertEquals([$settings->name], array_column($body, 'name'));
            $this->assertStringNotContainsString('S3cretApiTest', json_encode($body));

            // filtrar por la columna que contiene la clave oculta permitiría adivinarla
            foreach (['properties_like', 'properties', 'properties_gt', 'settings.properties_like'] as $key) {
                $response = new Response();
                $body = $this->callApi('Settings', 'GET', [], [], [
                    'filter' => ['name' => $settings->name, $key => '%"password":"S%'],
                ], $response);
                $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'hidden-filter-not-rejected: ' . $key);
                $this->assertStringContainsString('fields not allowed', $body['error'] ?? '');
            }

            // ordenar por ella, también
            foreach (['properties', 'lower:properties'] as $key) {
                $response = new Response();
                $this->callApi('Settings', 'GET', [], [], [
                    'filter' => ['name' => $settings->name],
                    'sort' => [$key => 'ASC'],
                ], $response);
                $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'hidden-sort-not-rejected: ' . $key);
            }
        } finally {
            $this->assertTrue($settings->delete());
        }
    }

    public function testListSortDirectionReachesLegacyModelNormalized(): void
    {
        // los modelos que extienden Core/Model/Base/ModelClass concatenan la dirección en el SQL
        $model = new class extends BaseModelClass {
            use BaseModelTrait;

            /** @var array */
            public static $lastOrder;

            public function __construct(array $data = [])
            {
            }

            public static function all(array $where = [], array $order = [], int $offset = 0, int $limit = 50): array
            {
                static::$lastOrder = $order;
                return [];
            }

            public function count(array $where = []): int
            {
                return 0;
            }

            public function getModelFields(): array
            {
                return ['coddivisa' => [], 'descripcion' => []];
            }

            public static function primaryColumn(): string
            {
                return 'coddivisa';
            }

            public static function tableName(): string
            {
                return 'divisas';
            }
        };

        // valor inyectado: se rechaza y no llega al modelo
        $model::$lastOrder = null;
        $response = $this->callListAll($model, ['sort' => ['descripcion' => 'ASC,(SELECT 1)']]);
        $this->assertEquals(Response::HTTP_BAD_REQUEST, $response->getHttpCode(), 'injected-sort-not-rejected');
        $this->assertNull($model::$lastOrder, 'injected-sort-reached-model');

        // un valor válido llega normalizado
        $response = $this->callListAll($model, ['sort' => ['descripcion' => ' desc', 'coddivisa' => 'Asc']]);
        $this->assertEquals(Response::HTTP_OK, $response->getHttpCode());
        $this->assertSame(['descripcion' => 'DESC', 'coddivisa' => 'ASC'], $model::$lastOrder);
    }

    public function testModelWithoutHiddenFieldsExposesAll(): void
    {
        // Divisa no oculta nada: comprobamos que su schema sigue devolviendo todos los campos.
        $body = $this->callApi('Divisa', 'GET', ['schema']);
        $this->assertNotEmpty($body);
        $this->assertArrayHasKey('coddivisa', $body);
    }

    public function testGetApiFieldsToHideDefaults(): void
    {
        $this->assertSame([], (new Divisa())->getApiFieldsToHide());
        $this->assertSame(['password', 'logkey', 'two_factor_secret_key'], (new User())->getApiFieldsToHide());
        $this->assertSame(['apikey'], (new ApiKey())->getApiFieldsToHide());
    }

    public function testModelsWithOwnControllerAreNotExposed(): void
    {
        // attachedfiles y productoimagenes solo se atienden desde su controlador
        $api = new APIModel(new Response(), new Request(), []);
        $resources = $api->getResources();

        $this->assertArrayNotHasKey('attachedfiles', $resources);
        $this->assertArrayNotHasKey('productoimagenes', $resources);
    }

    public function testExcludeModel(): void
    {
        $request = new Request();
        $response = new Response();
        $api = new APIModel($response, $request, []);

        $this->assertArrayHasKey('divisas', $api->getResources());

        $excludedModels = new ReflectionProperty(APIModel::class, 'excluded_models');
        $previousValue = $excludedModels->getValue();

        try {
            APIModel::excludeModel('Divisa');
            APIModel::excludeModel('Divisa');

            $this->assertArrayNotHasKey('divisas', $api->getResources());
        } finally {
            $excludedModels->setValue(null, $previousValue);
        }
    }

    private function callApi(
        string $resource,
        string $method,
        array $params,
        array $requestData = [],
        array $queryData = [],
        ?Response $response = null
    ): array {
        $_SERVER['REQUEST_METHOD'] = $method;

        $request = new Request(['request' => $requestData, 'query' => $queryData]);
        $response = $response ?? new Response();
        $response->disableSend(true);

        $api = new APIModel($response, $request, $params);
        $api->processResource($resource);

        $decoded = json_decode($response->getContent(), true);
        return is_array($decoded) ? $decoded : [];
    }

    private function callListAll(object $model, array $queryData): Response
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $request = new Request(['query' => $queryData]);
        $response = new Response();
        $response->disableSend(true);

        $api = new APIModel($response, $request, []);
        (new ReflectionProperty(APIModel::class, 'model'))->setValue($api, $model);
        (new ReflectionMethod(APIModel::class, 'listAll'))->invoke($api);

        return $response;
    }

    private function createUser(): User
    {
        $user = new User();
        $user->nick = 'apimodel_' . Tools::randomString(6);
        $user->email = $user->nick . '@test.local';
        $user->setPassword('TestPassword123!');
        $this->assertTrue($user->save());

        return $user;
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
