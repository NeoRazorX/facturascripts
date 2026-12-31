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
use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Request;
use FacturaScripts\Core\Response;
use FacturaScripts\Dinamic\Controller\ConfigEmail;
use FacturaScripts\Dinamic\Controller\ListAttachedFile;
use FacturaScripts\Dinamic\Lib\Email\NewMail;
use FacturaScripts\Dinamic\Model\AttachedFile;
use FacturaScripts\Dinamic\Model\EmailSent;
use FacturaScripts\Dinamic\Model\ProductoImagen;
use FacturaScripts\Dinamic\Model\User;
use FacturaScripts\Test\Traits\DefaultSettingsTrait;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use FacturaScripts\Test\Traits\RandomDataTrait;
use PHPUnit\Framework\TestCase;

/**
 * Los ficheros de un registro solo se eliminan cuando su borrado queda confirmado.
 */
final class DeleteFilesTest extends TestCase
{
    use DefaultSettingsTrait;
    use LogErrorsTrait;
    use RandomDataTrait;

    /** @var EmailSent[] */
    private $emails = [];

    /** @var AttachedFile[] */
    private $files = [];

    /** @var User */
    private $user;

    public static function setUpBeforeClass(): void
    {
        self::setDefaultSettings();

        // las tablas no se pueden crear dentro de las transacciones que abren los tests
        new AttachedFile();
        new ProductoImagen();
        new EmailSent();
    }

    public function testAttachedFileInReadOnlyFolderIsNotDeleted(): void
    {
        $this->skipIfRoot();
        $file = $this->newFile();
        $folder = dirname($file->getFullPath());

        chmod($folder, 0555);
        try {
            $deleted = $file->delete();
        } finally {
            chmod($folder, 0755);
        }

        $this->assertFalse($deleted);
        $this->assertTrue($file->exists());
        $this->assertFileExists($file->getFullPath());
        $this->assertContains('cant-delete-file', $this->warnings());
    }

    public function testAttachedFileRecreatedInTheSameTransactionIsKept(): void
    {
        $name = uniqid('test') . '.txt';
        $file = $this->newFile($name);
        $idfile = $file->idfile;

        $db = new DataBase();
        $db->beginTransaction();
        $this->assertTrue($file->delete());
        $new = $this->newFile($name, $idfile);
        $db->commit();

        $this->assertSame($file->path, $new->path);
        $this->assertFileExists($new->getFullPath());
    }

    public function testAttachedFileRecreatedWithAnotherNameLosesTheOldOne(): void
    {
        $file = $this->newFile();
        $idfile = $file->idfile;

        // mismo idfile, pero otra ruta: el archivo anterior ya no es de nadie
        $db = new DataBase();
        $db->beginTransaction();
        $this->assertTrue($file->delete());
        $new = $this->newFile('', $idfile);
        $db->commit();

        $this->assertFileDoesNotExist($file->getFullPath());
        $this->assertFileExists($new->getFullPath());
    }

    public function testAttachedFilesAreDeleted(): void
    {
        $single = $this->newFile();
        $this->delete(ListAttachedFile::class, 'ListAttachedFile', ['code' => $single->idfile]);
        $this->assertFalse($single->exists());
        $this->assertFileDoesNotExist($single->getFullPath());

        $first = $this->newFile();
        $second = $this->newFile();
        $this->delete(ListAttachedFile::class, 'ListAttachedFile', ['codes' => [$first->idfile, $second->idfile]]);
        foreach ([$first, $second] as $file) {
            $this->assertFalse($file->exists());
            $this->assertFileDoesNotExist($file->getFullPath());
        }
    }

    public function testAttachedFilesAreKeptOnRollback(): void
    {
        $first = $this->newFile();
        $second = $this->newFile();

        // la segunda fila ya no existe (borrada desde otra pestaña), así que se deshace todo
        $this->delete(ListAttachedFile::class, 'ListAttachedFile', ['codes' => [$first->idfile, 999999, $second->idfile]]);

        foreach ([$first, $second] as $file) {
            $this->assertTrue($file->exists());
            $this->assertFileExists($file->getFullPath());
        }
    }

    public function testAttachedFileSharingThePathWithAnotherRecordIsDeleted(): void
    {
        $file = $this->newFile();
        $other = $this->newFile();
        AttachedFile::table()->whereEq('idfile', $other->idfile)->update(['path' => $file->path]);

        // solo cuenta el registro borrado, como hasta ahora
        $this->assertTrue($file->delete());
        $this->assertFileDoesNotExist($file->getFullPath());
        unlink($other->getFullPath());
    }

    public function testAttachedFileThatCannotBeRemovedAfterCommitIsLogged(): void
    {
        $this->skipIfRoot();
        $file = $this->newFile();
        $folder = dirname($file->getFullPath());

        // la carpeta deja de admitir cambios entre el borrado del registro y la confirmación
        $db = new DataBase();
        $db->beginTransaction();
        $this->assertTrue($file->delete());
        chmod($folder, 0555);
        try {
            $db->commit();
        } finally {
            chmod($folder, 0755);
        }

        $this->assertFalse($file->exists());
        $this->assertFileExists($file->getFullPath());
        $this->assertContains('cant-delete-file', $this->warnings());
        unlink($file->getFullPath());
    }

    public function testEmailAttachmentsAreDeleted(): void
    {
        $first = $this->newEmail();
        $second = $this->newEmail();
        // dos correos que comparten carpeta de adjuntos
        $third = $this->newEmail($second->uuid);

        $this->delete(ConfigEmail::class, 'ListEmailSent', ['codes' => [$first->id, $second->id, $third->id]]);

        foreach ([$first, $second, $third] as $email) {
            $this->assertFalse($email->exists());
            $this->assertDirectoryDoesNotExist(dirname($this->emailFile($email)));
        }
        $this->assertNotContains('cant-delete-file', $this->warnings());
        $this->assertEmpty(MiniLog::read('', ['error']));
    }

    public function testEmailAttachmentsAreKeptOnRollback(): void
    {
        $first = $this->newEmail();
        $second = $this->newEmail();

        $this->delete(ConfigEmail::class, 'ListEmailSent', ['codes' => [$first->id, 999999, $second->id]]);

        foreach ([$first, $second] as $email) {
            $this->assertTrue($email->exists());
            $this->assertFileExists($this->emailFile($email));
        }
    }

    public function testEmailFolderThatCannotBeRemovedIsLogged(): void
    {
        $this->skipIfRoot();
        $email = $this->newEmail();
        $folder = dirname($this->emailFile($email));

        chmod($folder, 0555);
        try {
            $this->assertTrue($email->delete());
        } finally {
            chmod($folder, 0755);
        }

        $this->assertFileExists($this->emailFile($email));
        $this->assertContains('cant-delete-file', $this->warnings());

        unlink($this->emailFile($email));
        rmdir($folder);
    }

    public function testEmailRecreatedInTheSameTransactionKeepsItsAttachments(): void
    {
        $email = $this->newEmail();

        $db = new DataBase();
        $db->beginTransaction();
        $this->assertTrue($email->delete());
        $new = $this->newEmail($email->uuid, $email->id);
        $db->commit();

        $this->assertFileExists($this->emailFile($new));
    }

    public function testEmailRecreatedWithAnotherFolderLosesTheOldOne(): void
    {
        $email = $this->newEmail();

        $db = new DataBase();
        $db->beginTransaction();
        $this->assertTrue($email->delete());
        $new = $this->newEmail('', $email->id);
        $db->commit();

        $this->assertDirectoryDoesNotExist(dirname($this->emailFile($email)));
        $this->assertFileExists($this->emailFile($new));
    }

    public function testEmailSharingTheFolderWithAnotherRecordDeletesIt(): void
    {
        $email = $this->newEmail();
        $this->newEmail($email->uuid);

        // solo cuenta el registro borrado, como hasta ahora
        $this->assertTrue($email->delete());
        $this->assertDirectoryDoesNotExist(dirname($this->emailFile($email)));
    }

    private function delete(string $controllerClass, string $tab, array $input): void
    {
        $pageName = substr(strrchr($controllerClass, '\\'), 1);
        $controller = new $controllerClass($pageName, '/' . $pageName);
        $controller->multiRequestProtection->clearSeed();
        $controller->multiRequestProtection->addSeed($this->user->nick);
        $input['multireqtoken'] = $controller->multiRequestProtection->newToken();
        $controller->multiRequestProtection->clearSeed();
        $controller->request = new Request(['request' => $input + ['action' => 'delete', 'activetab' => $tab]]);
        $controller->active = $tab;

        // al cargar el listado tras la acción, el controlador consulta el método HTTP
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $permissions = new ControllerPermissions();
        $permissions->set(true, 1, true, true, false);

        $response = new Response();
        $response->disableSend(true);
        $controller->privateCore($response, $this->user, $permissions);
    }

    private function emailFile(EmailSent $email): string
    {
        return FS_FOLDER . '/' . NewMail::getAttachmentPath($email->email_from, 'Sent') . $email->uuid . '/test.txt';
    }

    private function newEmail(string $uuid = '', ?int $id = null): EmailSent
    {
        $email = new EmailSent();
        $email->id = $id;
        $email->addressee = 'to@example.com';
        $email->attachment = true;
        $email->body = 'test';
        $email->email_from = 'from@example.com';
        $email->subject = 'test';
        $email->uuid = $uuid ?: substr(uniqid(), -13);
        $email->verificode = substr(uniqid(), -10);
        $this->assertTrue($email->save());

        $path = $this->emailFile($email);
        if (false === is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, 'test');

        $this->emails[] = $email;
        return $email;
    }

    private function newFile(string $name = '', ?int $idfile = null): AttachedFile
    {
        $name = $name ?: uniqid('test') . '.txt';
        file_put_contents(FS_FOLDER . '/MyFiles/' . $name, 'test');

        $file = new AttachedFile();
        $file->idfile = $idfile;
        $file->path = $name;
        $this->assertTrue($file->save());

        $this->files[] = $file;
        return $file;
    }

    protected function setUp(): void
    {
        MiniLog::clear();

        $this->user = $this->getRandomUser();
        $this->assertTrue($this->user->save());
    }

    private function skipIfRoot(): void
    {
        // root puede escribir en una carpeta sin permiso de escritura
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignora los permisos de la carpeta');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if ($file->exists()) {
                $file->delete();
            }
        }
        foreach ($this->emails as $email) {
            if ($email->exists()) {
                $email->delete();
            }
        }
        $this->files = [];
        $this->emails = [];
        $this->user->delete();

        $this->logErrors();
    }

    private function warnings(): array
    {
        return array_column(MiniLog::read('', ['warning']), 'original');
    }
}
