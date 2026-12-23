<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2022-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use Closure;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Model\AttachedFile;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class AttachedFileTest extends TestCase
{
    use LogErrorsTrait;

    /** @var int|null */
    public static $blockedId;

    public function testSaveFile(): void
    {
        $original = 'xss_img_src_onerror_alert(123).jpeg';
        $originalPath = FS_FOLDER . '/Test/__files/' . $original;
        $this->assertTrue(file_exists($originalPath), 'File not found: ' . $originalPath);

        // copiamos el archivo a MyFiles y renombramos
        $name = 'xss"\'><img src=x onerror=alert(123)>.jpeg';
        if (PHP_OS_FAMILY == 'Windows') {
            $name = 'file_upload_xss_attack_not_possible_on_windows_os.jpeg';
        }
        $this->assertTrue(copy($originalPath, FS_FOLDER . '/MyFiles/' . $name), 'File not copied');

        $model = new AttachedFile();
        $model->path = $name;
        $this->assertTrue($model->save(), 'can-not-save-file');

        // filename no puede contener html
        $fileNameNoHtml = Tools::noHtml($name);
        $this->assertEquals($fileNameNoHtml, $model->filename);

        // si forzamos el html en el filename, debe quitar el html
        $model->filename = $name;
        $this->assertTrue($model->save(), 'can-not-update-file');
        $this->assertEquals($fileNameNoHtml, $model->filename);

        // podemos eliminar
        $this->assertTrue($model->delete(), 'can-not-delete-file');

        // el archivo ya no está en el path
        $this->assertFalse(file_exists($model->path));
    }

    public function testDontReuseIds(): void
    {
        $file1 = 'product_image.jpg';
        $file1Path = FS_FOLDER . '/Test/__files/' . $file1;
        $this->assertTrue(file_exists($file1Path), 'File not found: ' . $file1Path);

        // copiamos el archivo a MyFiles, sin renombrar
        $this->assertTrue(copy($file1Path, FS_FOLDER . '/MyFiles/' . $file1), 'File not copied');

        $att1 = new AttachedFile();
        $att1->path = $file1;
        $this->assertTrue($att1->save(), 'can-not-save-file');

        // nos guardamos el identificador
        $id = $att1->idfile;

        // eliminamos el archivo
        $this->assertTrue($att1->delete(), 'can-not-delete-file');

        $file2 = 'product_image.gif';
        $file2Path = FS_FOLDER . '/Test/__files/' . $file2;
        $this->assertTrue(file_exists($file2Path), 'File not found: ' . $file2Path);

        // copiamos el archivo a MyFiles, sin renombrar
        $this->assertTrue(copy($file2Path, FS_FOLDER . '/MyFiles/' . $file2), 'File not copied');

        $att2 = new AttachedFile();
        $att2->path = $file2;
        $this->assertTrue($att2->save(), 'can-not-save-file');

        // comprobamos que el identificador es distinto
        $this->assertNotEquals($id, $att2->idfile);

        // eliminamos el archivo
        $this->assertTrue($att2->delete(), 'can-not-delete-file');
    }

    public function testStoredNameKeepsOriginal(): void
    {
        $source = FS_FOLDER . '/Test/__files/product_image.jpg';
        $this->assertTrue(file_exists($source), 'File not found: ' . $source);

        // copiamos el archivo a MyFiles con un nombre con espacios, acentos y mayúsculas
        $original = 'Cámara Fotos.JPG';
        $this->assertTrue(copy($source, FS_FOLDER . '/MyFiles/' . $original), 'File not copied');

        $model = new AttachedFile();
        $model->path = $original;
        $this->assertTrue($model->save(), 'can-not-save-file');

        // se guarda como {idfile}_{slug}.{ext}, conservando parte del nombre original
        $this->assertEquals(
            $model->idfile . '_camara_fotos.jpg',
            basename($model->path),
            'stored-name-without-slug'
        );

        // el archivo físico existe en esa ruta
        $this->assertTrue(file_exists($model->getFullPath()), 'stored-file-not-found');

        // podemos eliminar
        $this->assertTrue($model->delete(), 'can-not-delete-file');
        $this->assertFalse(file_exists($model->getFullPath()));
    }

    public function testStoredNameFallbackWhenSlugEmpty(): void
    {
        $source = FS_FOLDER . '/Test/__files/product_image.jpg';
        $this->assertTrue(file_exists($source), 'File not found: ' . $source);

        // un nombre sin caracteres alfanuméricos deja el slug vacío
        $original = '___.jpg';
        $this->assertTrue(copy($source, FS_FOLDER . '/MyFiles/' . $original), 'File not copied');

        $model = new AttachedFile();
        $model->path = $original;
        $this->assertTrue($model->save(), 'can-not-save-file');

        // sin slug, se usa solo el identificador: {idfile}.{ext}
        $this->assertEquals($model->idfile . '.jpg', basename($model->path), 'stored-name-fallback');
        $this->assertTrue(file_exists($model->getFullPath()), 'stored-file-not-found');

        $this->assertTrue($model->delete(), 'can-not-delete-file');
    }

    public function testRejectsBlockedExtensionAfterNormalizingName(): void
    {
        // el nombre se recorta al guardarlo, así que "shell.php " acabaría siendo un .php real
        foreach (['shell.php ', 'Shell.PHP ', 'shell.phtml ', 'shell.php'] as $name) {
            $this->assertNotFalse(file_put_contents(FS_FOLDER . '/MyFiles/' . $name, 'test'), 'File not created');

            $model = new AttachedFile();
            $model->path = $name;
            $this->assertFalse($model->save(), 'blocked-extension-saved: ' . json_encode($name));
            $this->assertFalse($model->exists());

            // el archivo no se queda en MyFiles
            $this->assertFileDoesNotExist(FS_FOLDER . '/MyFiles/' . $name);
        }

        // no queda ningún .php en la carpeta de adjuntos
        $this->assertSame([], glob(FS_FOLDER . '/MyFiles/' . date('Y/m') . '/*_shell.ph*'));
    }

    public function testRejectsPathOutsideMyFiles(): void
    {
        // archivo fuera de MyFiles que no se debe mover
        $outsideName = 'attached_outside_' . Tools::randomString(6) . '.txt';
        $outsidePath = FS_FOLDER . '/' . $outsideName;
        $this->assertNotFalse(file_put_contents($outsidePath, 'secret'), 'File not created');

        foreach (['../' . $outsideName, '..\\' . $outsideName, 'Tmp/../../' . $outsideName, $outsidePath, '..'] as $path) {
            $model = new AttachedFile();
            $model->path = $path;
            $this->assertFalse($model->save(), 'path-outside-myfiles-saved: ' . $path);
            $this->assertFileExists($outsidePath, 'outside-file-moved: ' . $path);
        }

        // tampoco al cambiar el path de un archivo existente
        $model = $this->createFile();
        $storedPath = $model->path;
        $model->path = '../' . $outsideName;
        $this->assertFalse($model->save(), 'path-outside-myfiles-updated');
        $this->assertFileExists($outsidePath, 'outside-file-moved-on-update');
        $this->assertFileExists(FS_FOLDER . '/' . $storedPath, 'stored-file-removed-on-update');
        $this->assertTrue($model->reload());
        $this->assertSame($storedPath, $model->path);

        $this->assertTrue($model->delete(), 'can-not-delete-file');
        unlink($outsidePath);
    }

    public function testCustomIdDoesNotSkipPathValidation(): void
    {
        // archivo fuera de MyFiles que no se debe poder registrar como adjunto
        $outsideName = 'attached_outside_' . Tools::randomString(6) . '.txt';
        $outsidePath = FS_FOLDER . '/' . $outsideName;
        $this->assertNotFalse(file_put_contents($outsidePath, 'secret'), 'File not created');

        // un idfile elegido por el cliente no evita la validación del path
        $id = 900000 + mt_rand(1, 99999);
        foreach ([$outsideName, '../' . basename(FS_FOLDER) . '/' . $outsideName, 'MyFiles/routes.json'] as $path) {
            $model = new AttachedFile();
            $model->idfile = $id;
            $model->path = $path;
            $model->filename = 'invoice.pdf';
            $this->assertFalse($model->save(), 'unsafe-path-saved-with-custom-id: ' . $path);
            $this->assertFalse($model->exists(), 'unsafe-record-created: ' . $path);
        }
        $this->assertFileExists($outsidePath, 'outside-file-moved');
        unlink($outsidePath);

        // con un archivo válido en MyFiles se guarda, conserva el idfile y se mueve a su carpeta
        $name = 'attached_' . Tools::randomString(6) . '.jpg';
        $this->assertTrue(copy(FS_FOLDER . '/Test/__files/product_image.jpg', FS_FOLDER . '/MyFiles/' . $name), 'File not copied');
        $model = new AttachedFile();
        $model->idfile = $id;
        $model->path = $name;
        $this->assertTrue($model->save(), 'can-not-save-file-with-custom-id');
        $this->assertEquals($id, $model->idfile);
        $this->assertStringStartsWith('MyFiles/' . date('Y/m') . '/', $model->path);
        $this->assertFileDoesNotExist(FS_FOLDER . '/MyFiles/' . $name);
        $this->assertTrue($model->delete(), 'can-not-delete-file');
    }

    public function testDeleteDoesNotRemoveFilesOutsideMyFiles(): void
    {
        $outsideName = 'attached_outside_' . Tools::randomString(6) . '.txt';
        $outsidePath = FS_FOLDER . '/' . $outsideName;
        $this->assertNotFalse(file_put_contents($outsidePath, 'secret'), 'File not created');

        // simulamos un registro cuyo path apunta fuera de MyFiles
        $model = $this->createFile();
        $storedPath = $model->path;
        AttachedFile::table()->whereEq('idfile', $model->idfile)->update(['path' => $outsideName]);
        $this->assertTrue($model->reload());
        $this->assertSame($outsideName, $model->path);

        // se elimina el registro, pero no el archivo externo
        $this->assertTrue($model->delete(), 'can-not-delete-file');
        $this->assertFalse($model->exists());
        $this->assertFileExists($outsidePath, 'outside-file-deleted');

        unlink($outsidePath);
        unlink(FS_FOLDER . '/' . $storedPath);
    }

    private function createFile(): AttachedFile
    {
        $name = 'attached_' . Tools::randomString(6) . '.jpg';
        $this->assertTrue(copy(FS_FOLDER . '/Test/__files/product_image.jpg', FS_FOLDER . '/MyFiles/' . $name), 'File not copied');

        $model = new AttachedFile();
        $model->path = $name;
        $this->assertTrue($model->save(), 'can-not-save-file');
        return $model;
    }

    public function testMissingFileShowsName(): void
    {
        // un adjunto cuyo archivo no está en MyFiles
        $name = 'test_missing_file_' . mt_rand(1, 999999) . '.pdf';
        $model = new AttachedFile();
        $model->path = $name;

        MiniLog::clear();
        $this->assertFalse($model->save(), 'can-save-missing-file');

        // el error indica el nombre del archivo
        $messages = array_column(MiniLog::read('', ['error']), 'message');
        $this->assertNotEmpty(array_filter($messages, function (string $message) use ($name) {
            return str_contains($message, $name);
        }), 'file-not-found-without-name');
    }

    public function testDeleteBeforeExtensionKeepsFile(): void
    {
        // copiamos una imagen y la guardamos
        $original = 'xss_img_src_onerror_alert(123).jpeg';
        $originalPath = FS_FOLDER . '/Test/__files/' . $original;
        $this->assertTrue(copy($originalPath, FS_FOLDER . '/MyFiles/' . $original), 'File not copied');
        $file = new AttachedFile();
        $file->path = $original;
        $this->assertTrue($file->save(), 'can-not-save-file');
        $this->assertTrue(file_exists($file->getFullPath()), 'file-not-found');

        // añadimos una extensión que impide eliminar este archivo
        self::$blockedId = $file->idfile;
        AttachedFile::addExtension(new class {
            public function deleteBefore(): Closure
            {
                return function () {
                    if ($this instanceof AttachedFile && $this->idfile == AttachedFileTest::$blockedId) {
                        return false;
                    }
                };
            }
        });

        // el registro no se puede eliminar y el archivo sigue en el disco
        $this->assertFalse($file->delete(), 'file-should-not-be-deleted');
        $this->assertTrue($file->exists(), 'file-record-should-exist');
        $this->assertTrue(file_exists($file->getFullPath()), 'file-should-not-be-removed');

        // retiramos el bloqueo
        self::$blockedId = null;

        // eliminamos
        $this->assertTrue($file->delete(), 'can-not-delete-file');
        $this->assertFalse(file_exists($file->getFullPath()), 'file-not-removed');
    }

    public function testStorageLimitCountsNewFileOnce(): void
    {
        $source = FS_FOLDER . '/Test/__files/product_image.jpg';
        $name = 'storage_limit_test.jpg';
        $path = FS_FOLDER . '/MyFiles/' . $name;

        $model = new AttachedFileWithLimit();

        // el espacio ocupado con el archivo ya copiado es exactamente el necesario
        $this->assertTrue(copy($source, $path), 'File not copied');
        $dbSize = 0;
        foreach (AttachedFile::all() as $file) {
            $dbSize += $file->size;
        }
        Cache::delete(AttachedFile::STORAGE_USED_KEY);
        $needed = max($dbSize + filesize($path), Tools::folderSize(Tools::folder('MyFiles')));

        // con un byte menos se rechaza
        AttachedFileWithLimit::$limit = $needed - 1;
        $model->path = $name;
        $this->assertFalse($model->save(), 'file-should-exceed-the-limit');
        $this->assertFileDoesNotExist($path);
        MiniLog::clear();

        // con el espacio justo se acepta (dejamos margen para los archivos de caché)
        $this->assertTrue(copy($source, $path), 'File not copied');
        AttachedFileWithLimit::$limit = $needed + (int)(filesize($path) / 2);
        $model->clear();
        $model->path = $name;
        $this->assertTrue($model->save(), 'can-not-save-file');
        $this->assertTrue($model->delete(), 'can-not-delete-file');
    }

    public function testStorageUsedWithExclusionsSkipsCache(): void
    {
        // un cálculo con exclusiones no lee la caché del total ni la sobrescribe
        Cache::set(AttachedFile::STORAGE_USED_KEY, 5000000000.5);
        $this->assertNotSame(5000000000.5, AttachedFile::getStorageUsed([1]));
        $this->assertSame(5000000000.5, AttachedFile::getStorageUsed());
        Cache::delete(AttachedFile::STORAGE_USED_KEY);
    }

    public function testStorageUsedAcceptsFloat(): void
    {
        // en sistemas de 32 bits el tamaño es float a partir de 2 GB: no debe provocar un TypeError
        Cache::set(AttachedFile::STORAGE_USED_KEY, 5000000000.5);
        $this->assertSame(5000000000.5, AttachedFile::getStorageUsed());

        // sin caché se calcula de nuevo
        Cache::delete(AttachedFile::STORAGE_USED_KEY);
        $this->assertGreaterThanOrEqual(0, AttachedFile::getStorageUsed());
        Cache::delete(AttachedFile::STORAGE_USED_KEY);
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}

/**
 * Adjunto con un límite de almacenamiento configurable desde los tests.
 */
class AttachedFileWithLimit extends AttachedFile
{
    /** @var int|float */
    public static $limit = 0;

    public static function getStorageLimit(): int|float
    {
        return self::$limit;
    }
}
