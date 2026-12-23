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

use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Controller\About;
use FacturaScripts\Core\Tools;
use FacturaScripts\Dinamic\Model\AttachedFile;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class AboutTest extends TestCase
{
    public function testStorageTotalMatchesDetails(): void
    {
        $_SERVER['SERVER_SOFTWARE'] = $_SERVER['SERVER_SOFTWARE'] ?? 'test';

        // un total obsoleto en la caché no debe mostrarse
        Cache::set(AttachedFile::STORAGE_USED_KEY, 5000000000.5);

        $file = Tools::folder('MyFiles', 'about_storage_test.txt');
        file_put_contents($file, str_repeat('x', 1000));

        try {
            $method = new ReflectionMethod(About::class, 'getData');
            $method->setAccessible(true);
            $data = $method->invoke(new About('About', '/About'));
        } finally {
            unlink($file);
            Cache::delete(AttachedFile::STORAGE_USED_KEY);
        }

        $dbSize = 0;
        foreach (AttachedFile::all() as $attached) {
            $dbSize += $attached->size;
        }

        // el total es la suma del detalle, salvo que la base de datos registre un tamaño mayor
        $details = array_sum(array_column($data['storage_details'], 'size'));
        $this->assertGreaterThanOrEqual(1000, $data['storage_details']['files']['size']);
        $this->assertEquals(max($dbSize, $details), $data['storage_used']);
    }
}
