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

namespace FacturaScripts\Test\Core\Internal;

use FacturaScripts\Core\Internal\PluginsDeploy;
use FacturaScripts\Core\Tools;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PluginsDeployTest extends TestCase
{
    private const FOLDER = 'PluginsDeployTest';

    public function testGetClassTypeAbstractClass(): void
    {
        $this->assertSame('abstract class', $this->getClassType("<?php\nabstract class Foo\n{\n}\n"));
        $this->assertSame('abstract class', $this->getClassType("<?php\nabstract\nCLASS Foo {}\n"));
        $this->assertSame('abstract class', $this->getClassType(
            "<?php\nfunction bar() {}\nabstract class Foo { public function name() { return static::class; } }\n"
        ));
    }

    public function testGetClassTypeClass(): void
    {
        $this->assertSame('class', $this->getClassType("<?php\nclass Foo\n{\n}\n"));
        $this->assertSame('class', $this->getClassType("<?php\nfinal class Foo {}\nabstract class Bar {}\n"));
        $this->assertSame('class', $this->getClassType(
            "<?php\nclass Foo { abstract public function bar(); }\n"
        ));
    }

    public function testGetClassTypeIgnoresCommentsAndStrings(): void
    {
        // la palabra class en comentarios, cadenas, variables o propiedades no es una declaración
        $code = "<?php\n/**\n * Class Foo, the best class\n */\n// class\n# class\n"
            . "\$class = 'class';\n\$text = \"class \$class\";\n\$doc = <<<EOT\nclass\nEOT;\n"
            . "\$obj->class = classy();\n";

        $this->assertSame('', $this->getClassType($code));
        $this->assertSame('abstract class', $this->getClassType($code . "abstract class Foo {}\n"));
        $this->assertSame('class', $this->getClassType($code . "class Foo {}\n"));
    }

    public function testGetClassTypeManyFalsePositives(): void
    {
        // con muchas apariciones previas de la palabra, se analiza el archivo completo
        $code = "<?php\n" . str_repeat("/* class */\n", 20);

        $this->assertSame('', $this->getClassType($code));
        $this->assertSame('abstract class', $this->getClassType($code . "abstract class Foo {}\n"));
        $this->assertSame('class', $this->getClassType($code . "class Foo {}\n"));
    }

    public function testGetClassTypeNoClass(): void
    {
        $this->assertSame('', $this->getClassType(''));
        $this->assertSame('', $this->getClassType("<?php\nreturn ['a' => 1];\n"));
        $this->assertSame('', $this->getClassType("<?php\ninterface Foo {}\ntrait Bar {}\n"));
        $this->assertSame('', $this->getClassType("<?php\n/* unterminated class"));
    }

    protected function setUp(): void
    {
        Tools::folderCheckOrCreate(Tools::folder('MyFiles', 'Tmp', self::FOLDER));
    }

    protected function tearDown(): void
    {
        Tools::folderDelete(Tools::folder('MyFiles', 'Tmp', self::FOLDER));
    }

    private function getClassType(string $code): string
    {
        $fileName = 'Sample.php';
        file_put_contents(Tools::folder('MyFiles', 'Tmp', self::FOLDER, $fileName), $code);

        $method = new ReflectionMethod(PluginsDeploy::class, 'getClassType');
        $method->setAccessible(true);

        return $method->invoke(null, $fileName, self::FOLDER, 'MyFiles', 'Tmp');
    }
}
