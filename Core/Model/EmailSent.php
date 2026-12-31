<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2019-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

namespace FacturaScripts\Core\Model;

use FacturaScripts\Core\Lib\MyFilesToken;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Where;
use FacturaScripts\Dinamic\Lib\Email\NewMail;

/**
 * Model EmailSent
 *
 * @author Raul Jimenez         <raljopa@gmail.com>
 * @author Carlos García Gómez  <carlos@facturascripts.com>
 */
class EmailSent extends ModelClass
{
    use ModelTrait;

    /** @var string Dirección de correo electrónico del destinatario. */
    public $addressee;

    /** @var bool Indica si el correo contiene archivos adjuntos. */
    public $attachment;

    /** @var string Cuerpo del correo en texto sin formato. */
    public $body;

    /** @var string Fecha y hora de envío del correo. */
    public $date;

    /** @var string Dirección de correo electrónico del remitente. */
    public $email_from;

    /** @var string Cuerpo del correo en formato HTML. */
    public $html;

    /** @var string Identificador único del correo enviado. */
    public $id;

    /** @var string Nombre del usuario que envió el correo. */
    public $nick;

    /** @var bool Indica si el destinatario ha abierto o verificado el correo. */
    public $opened;

    /** @var string|null Nombre de la notificación que originó el correo. */
    public $notification;

    /** @var string Asunto del correo enviado. */
    public $subject;

    /** @var string Identificador utilizado para agrupar el correo y sus archivos adjuntos. */
    public $uuid;

    /** @var string Código utilizado para verificar la interacción del destinatario. */
    public $verificode;

    public function clear(): void
    {
        parent::clear();
        $this->date = Tools::dateTime();
        $this->opened = false;
    }

    public function getAttachments(): array
    {
        // leemos la carpeta de adjuntos
        $folderPath = $this->attachmentFolder();
        if (null === $folderPath) {
            return [];
        }

        // devolvemos los archivos
        $files = [];
        foreach (scandir(FS_FOLDER . '/' . $folderPath) as $file) {
            if ('.' === $file || '..' === $file) {
                continue;
            }

            $filePath = $folderPath . '/' . $file;
            $files[] = [
                'name' => $file,
                'size' => filesize($filePath),
                'path' => $filePath . '?myft=' . MyFilesToken::get($filePath, false),
            ];
        }

        return $files;
    }

    public function install(): string
    {
        // dependencias
        new User();

        return parent::install();
    }

    public static function tableName(): string
    {
        return 'emails_sent';
    }

    public function test(): bool
    {
        $body = Tools::noHtml($this->body);
        $this->body = mb_strlen($body ?? '', 'UTF-8') > 5000 ? mb_substr($body, 0, 4997, 'UTF-8') . '...' : $body;

        $this->html = Tools::noHtml($this->html);
        $this->notification = Tools::noHtml($this->notification);
        $this->subject = Tools::noHtml($this->subject);

        // email_from y uuid forman la ruta de la carpeta de adjuntos: no pueden salir de ella
        if (false === $this->isSafeEmailFrom()) {
            Tools::log()->warning('invalid-email-from', ['%email%' => Tools::noHtml($this->email_from)]);
            return false;
        } elseif (false === $this->isSafeUuid()) {
            Tools::log()->warning('invalid-alphanumeric-code', [
                '%value%' => Tools::noHtml($this->uuid),
                '%column%' => 'uuid',
                '%min%' => '1',
                '%max%' => '13',
            ]);
            return false;
        }

        return parent::test();
    }

    public function url(string $type = 'auto', string $list = 'ConfigEmail?activetab=List'): string
    {
        return parent::url($type, $list);
    }

    public static function verify(string $verificode, string $addressee = ''): bool
    {
        $where = [Where::eq('verificode', $verificode)];
        if (!empty($addressee)) {
            $where[] = Where::eq('addressee', $addressee);
        }

        foreach (static::all($where) as $item) {
            $item->opened = true;
            $item->save();

            return true;
        }

        return false;
    }

    /**
     * Devuelve la carpeta de adjuntos de este email, relativa a FS_FOLDER, o null si no existe
     * o si queda fuera de MyFiles/Email. Los registros anteriores a la validación de test()
     * pueden tener un email_from o un uuid que apunten a otra carpeta.
     */
    protected function attachmentFolder(): ?string
    {
        if (
            empty($this->uuid) || empty($this->email_from) ||
            false === $this->isSafeEmailFrom() || false === $this->isSafeUuid()
        ) {
            return null;
        }

        $folderPath = NewMail::getAttachmentPath($this->email_from, 'Sent') . $this->uuid;
        $realPath = realpath(FS_FOLDER . '/' . $folderPath);
        $basePath = realpath(FS_FOLDER . '/MyFiles/Email');
        if (
            false === $realPath || false === $basePath || false === is_dir($realPath) ||
            false === str_starts_with($realPath, $basePath . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        return $folderPath;
    }

    protected function isSafeEmailFrom(): bool
    {
        $email = (string)$this->email_from;
        foreach (['/', '\\', "\0", '..'] as $unsafe) {
            if (str_contains($email, $unsafe)) {
                return false;
            }
        }

        return true;
    }

    protected function isSafeUuid(): bool
    {
        return empty($this->uuid) || 1 === preg_match('/^[A-Za-z0-9_-]{1,13}$/D', (string)$this->uuid);
    }

    protected function onDelete(): void
    {
        // eliminamos los archivos adjuntos si existen, cuando el borrado del registro está confirmado
        $folderPath = $this->attachment ? $this->attachmentFolder() : null;
        if (null !== $folderPath) {
            $where = [Where::eq('id', $this->id), Where::eq('uuid', $this->uuid)];
            static::db()->afterCommit(static function () use ($folderPath, $where) {
                // si al confirmar este registro sigue existiendo, la carpeta es suya
                if (static::count($where) > 0) {
                    return;
                }

                // otro correo con la misma carpeta ha podido eliminarla en la misma transacción
                $fullPath = FS_FOLDER . '/' . $folderPath;
                if (false === is_dir($fullPath)) {
                    return;
                }

                // eliminar todos los archivos del directorio
                foreach (scandir($fullPath) as $file) {
                    $filePath = $fullPath . '/' . $file;
                    if (is_file($filePath)) {
                        @unlink($filePath);
                    }
                }

                // eliminar el directorio. Falla si ha quedado algún archivo dentro
                if (false === @rmdir($fullPath)) {
                    Tools::log()->warning('cant-delete-file', ['%fileName%' => $folderPath]);
                }
            });
        }

        parent::onDelete();
    }
}
