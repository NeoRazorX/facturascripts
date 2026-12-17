<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2017-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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
use FacturaScripts\Core\Lib\Email\NewMail;
use FacturaScripts\Core\Model\EmailSent;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class EmailSentTest extends TestCase
{
    use LogErrorsTrait;

    /** @var int|null */
    public static $blockedId;

    public function testCreate(): void
    {
        // creamos un email enviado
        $emailSent = new EmailSent();
        $emailSent->addressee = 'test@example.com';
        $emailSent->email_from = 'sender@example.com';
        $emailSent->subject = 'Test Subject';
        $emailSent->body = 'Test body content';
        $this->assertTrue($emailSent->save());

        // comprobamos que existe en la base de datos
        $this->assertTrue($emailSent->exists());

        // comprobamos valores por defecto
        $this->assertFalse($emailSent->opened);
        $this->assertNotNull($emailSent->date);
        $this->assertNull($emailSent->notification);

        // eliminamos
        $this->assertTrue($emailSent->delete());
    }

    public function testNotification(): void
    {
        $emailSent = new EmailSent();
        $emailSent->addressee = 'notification@example.com';
        $emailSent->email_from = 'sender@example.com';
        $emailSent->notification = str_repeat('n', 100);
        $emailSent->subject = 'Test notification';
        $emailSent->body = 'Test body';
        $this->assertTrue($emailSent->save());

        $emailSent->reload();
        $this->assertSame(str_repeat('n', 100), $emailSent->notification);

        $this->assertTrue($emailSent->delete());
    }

    public function testNewMailSavesNotification(): void
    {
        $notificationName = 'test-new-mail-notification';
        $mailer = new class extends NewMail {
            public function saveTestMail(): void
            {
                $this->saveMailSent();
            }
        };
        $mailer->notification($notificationName)
            ->to('new-mail-notification@example.com')
            ->subject('Test NewMail notification')
            ->body('Test body');
        $mailer->saveTestMail();

        $where = [
            Where::eq('addressee', 'new-mail-notification@example.com'),
            Where::eq('notification', $notificationName),
        ];
        $emails = EmailSent::all($where);
        $this->assertCount(1, $emails);
        $this->assertSame($notificationName, $emails[0]->notification);

        foreach (EmailSent::allWhereEq('notification', $notificationName) as $email) {
            $this->assertTrue($email->delete());
        }

        $plainMailer = new class extends NewMail {
            public function saveTestMail(): void
            {
                $this->saveMailSent();
            }
        };
        $plainMailer->to('new-mail-without-notification@example.com')
            ->subject('Test NewMail without notification')
            ->body('Test body');
        $plainMailer->saveTestMail();

        $plainEmails = EmailSent::allWhereEq('addressee', 'new-mail-without-notification@example.com');
        $this->assertCount(1, $plainEmails);
        $this->assertNull($plainEmails[0]->notification);
        foreach (EmailSent::allWhereEq('uuid', $plainEmails[0]->uuid) as $email) {
            $this->assertTrue($email->delete());
        }
    }

    public function testClear(): void
    {
        // creamos un email y llamamos a clear
        $emailSent = new EmailSent();
        $emailSent->clear();

        // comprobamos valores por defecto después del clear
        $this->assertFalse($emailSent->opened);
        $this->assertEquals(Tools::dateTime(), $emailSent->date);
    }

    public function testVerify(): void
    {
        // creamos un email enviado
        $emailSent = new EmailSent();
        $emailSent->addressee = 'verify@example.com';
        $emailSent->email_from = 'sender@example.com';
        $emailSent->subject = 'Test Verify';
        $emailSent->body = 'Test body';
        $emailSent->verificode = 'test-verify-code';
        $this->assertTrue($emailSent->save());

        // verificamos que inicialmente no está abierto
        $this->assertFalse($emailSent->opened);

        // verificamos el email
        $this->assertTrue(EmailSent::verify('test-verify-code', 'verify@example.com'));

        // recargamos y comprobamos que está marcado como abierto
        $emailSent->reload();
        $this->assertTrue($emailSent->opened);

        // eliminamos
        $this->assertTrue($emailSent->delete());
    }

    public function testVerifyWithoutAddressee(): void
    {
        // creamos un email enviado
        $emailSent = new EmailSent();
        $emailSent->addressee = 'verify2@example.com';
        $emailSent->email_from = 'sender@example.com';
        $emailSent->subject = 'Test Verify 2';
        $emailSent->body = 'Test body 2';
        $emailSent->verificode = 'test-verify-code2';
        $this->assertTrue($emailSent->save());

        // verificamos sin especificar addressee
        $this->assertTrue(EmailSent::verify('test-verify-code2'));

        // recargamos y comprobamos que está marcado como abierto
        $emailSent->reload();
        $this->assertTrue($emailSent->opened);

        // eliminamos
        $this->assertTrue($emailSent->delete());
    }

    public function testDeleteBeforeExtensionKeepsAttachments(): void
    {
        // creamos un email enviado con un adjunto
        $emailSent = new EmailSent();
        $emailSent->addressee = 'test@example.com';
        $emailSent->attachment = true;
        $emailSent->body = 'Test body content';
        $emailSent->email_from = 'sender@example.com';
        $emailSent->subject = 'Test Subject';
        $emailSent->uuid = uniqid();
        $this->assertTrue($emailSent->save());

        $folder = FS_FOLDER . '/' . NewMail::getAttachmentPath($emailSent->email_from, 'Sent') . $emailSent->uuid;
        $this->assertTrue(Tools::folderCheckOrCreate($folder));
        $this->assertNotFalse(file_put_contents($folder . '/test.txt', 'test'));

        // añadimos una extensión que impide eliminar este email
        self::$blockedId = $emailSent->id;
        EmailSent::addExtension(new class {
            public function deleteBefore(): Closure
            {
                return function () {
                    if ($this instanceof EmailSent && $this->id == EmailSentTest::$blockedId) {
                        return false;
                    }
                };
            }
        });

        // el email no se puede eliminar y conserva su adjunto
        $this->assertFalse($emailSent->delete());
        $this->assertTrue($emailSent->exists());
        $this->assertTrue(file_exists($folder . '/test.txt'));

        // retiramos el bloqueo
        self::$blockedId = null;

        // eliminamos: también se elimina la carpeta de adjuntos
        $this->assertTrue($emailSent->delete());
        $this->assertFalse(is_dir($folder));
    }

    public function testCantSaveUnsafeAttachmentPath(): void
    {
        // el uuid y el remitente forman la ruta de la carpeta de adjuntos
        foreach (['../../../..', '..', 'a/b', 'a\\b', 'abc def', str_repeat('a', 14)] as $uuid) {
            $emailSent = new EmailSent();
            $emailSent->addressee = 'test@example.com';
            $emailSent->attachment = true;
            $emailSent->body = 'Test body content';
            $emailSent->email_from = 'sender@example.com';
            $emailSent->subject = 'Test Subject';
            $emailSent->uuid = $uuid;
            $this->assertFalse($emailSent->save(), 'uuid: ' . $uuid);
        }

        foreach (['../sender@example.com', 'a/../b@example.com', 'a\\b@example.com', '..'] as $emailFrom) {
            $emailSent = new EmailSent();
            $emailSent->addressee = 'test@example.com';
            $emailSent->attachment = true;
            $emailSent->body = 'Test body content';
            $emailSent->email_from = $emailFrom;
            $emailSent->subject = 'Test Subject';
            $emailSent->uuid = uniqid();
            $this->assertFalse($emailSent->save(), 'email_from: ' . $emailFrom);
        }
    }

    public function testDeleteIgnoresUnsafeAttachmentPath(): void
    {
        // creamos un email enviado con un adjunto
        $emailSent = new EmailSent();
        $emailSent->addressee = 'test@example.com';
        $emailSent->attachment = true;
        $emailSent->body = 'Test body content';
        $emailSent->email_from = 'sender@example.com';
        $emailSent->subject = 'Test Subject';
        $emailSent->uuid = uniqid();
        $this->assertTrue($emailSent->save());

        $sentFolder = FS_FOLDER . '/' . NewMail::getAttachmentPath($emailSent->email_from, 'Sent');
        $folder = $sentFolder . $emailSent->uuid;
        $this->assertTrue(Tools::folderCheckOrCreate($folder));
        $this->assertNotFalse(file_put_contents($folder . '/test.txt', 'test'));
        $this->assertCount(1, $emailSent->getAttachments());

        // un archivo fuera de la carpeta de adjuntos, en la del remitente
        $outsideFile = dirname($sentFolder) . '/outside-' . $emailSent->uuid . '.txt';
        $this->assertNotFalse(file_put_contents($outsideFile, 'test'));

        // simulamos un registro antiguo cuyo uuid apunta fuera de la carpeta de adjuntos
        $uuid = $emailSent->uuid;
        $emailSent->uuid = '..';
        $this->assertSame([], $emailSent->getAttachments());

        // al eliminarlo no se toca nada fuera de la carpeta de adjuntos
        $this->assertTrue($emailSent->delete());
        $this->assertTrue(file_exists($outsideFile));
        $this->assertTrue(file_exists($folder . '/test.txt'));

        // limpiamos
        $this->assertTrue(unlink($outsideFile));
        $this->assertTrue(unlink($folder . '/test.txt'));
        $this->assertTrue(rmdir($folder));
        $this->assertFalse(is_dir($sentFolder . $uuid));
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
