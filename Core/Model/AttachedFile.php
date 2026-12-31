<?php
/**
 * This file is part of FacturaScripts
 * Copyright (C) 2018-2026 Carlos Garcia Gomez <carlos@facturascripts.com>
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

use FacturaScripts\Core\Cache;
use FacturaScripts\Core\Lib\MyFilesToken;
use FacturaScripts\Core\Template\ModelClass;
use FacturaScripts\Core\Template\ModelTrait;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\UploadedFile;
use FacturaScripts\Core\Where;
use finfo;

/**
 * Class to manage attached files.
 *
 * @author Carlos García Gómez      <carlos@facturascripts.com>
 * @author Francesc Pineda Segarra  <francesc.pineda.segarra@gmail.com>
 */
class AttachedFile extends ModelClass
{
    use ModelTrait;

    const MAX_FILENAME_LEN = 100;
    const STORAGE_USED_KEY = 'storage-used';

    /** @var string Fecha en la que se adjuntó el archivo. */
    public $date;

    /** @var string Nombre original del archivo. */
    public $filename;

    /** @var string Hora en la que se adjuntó el archivo. */
    public $hour;

    /** @var int Identificador único del archivo adjunto. */
    public $idfile;

    /** @var string Tipo MIME del archivo. */
    public $mimetype;

    /** @var string Ruta relativa donde se almacena el archivo. */
    public $path;

    /** @var int Tamaño del archivo en bytes. */
    public $size;

    public function clear(): void
    {
        parent::clear();
        $this->date = Tools::date();
        $this->hour = Tools::hour();
        $this->size = 0;
    }

    public function delete(): bool
    {
        // onDeleteBefore() consulta las imágenes de productos dentro de la transacción,
        // donde no se pueden crear tablas: nos aseguramos de que ya existan
        new ProductoImagen();

        // eliminamos el registro de la base de datos. El archivo y las relaciones
        // con los productos se eliminan en onDeleteBefore()
        if (false === parent::delete()) {
            return false;
        }

        // eliminamos el registro de la caché
        Cache::delete(self::STORAGE_USED_KEY);

        return true;
    }

    public function getExtension(): string
    {
        $parts = explode('.', strtolower($this->filename));
        return count($parts) > 1 ? end($parts) : '';
    }

    public function getFullPath(): string
    {
        return FS_FOLDER . '/' . $this->path;
    }

    /**
     * Devuelve el límite de almacenamiento en bytes, o 0 si no hay límite.
     * En sistemas de 32 bits es float a partir de 2 GB.
     */
    public static function getStorageLimit(): int|float
    {
        return Tools::config('storage_limit', 0);
    }

    /**
     * Devuelve el espacio ocupado en bytes. En sistemas de 32 bits es float a partir de 2 GB,
     * igual que Tools::folderSize(). Solo se guarda en caché el total sin exclusiones.
     */
    public static function getStorageUsed(array $exclude = []): int|float
    {
        if ($exclude) {
            return max(self::getDatabaseSize($exclude), Tools::folderSize(Tools::folder('MyFiles')));
        }

        return Cache::remember(self::STORAGE_USED_KEY, function () {
            return max(self::getDatabaseSize(), Tools::folderSize(Tools::folder('MyFiles')));
        });
    }

    public function isArchive(): bool
    {
        return in_array($this->mimetype, ['application/zip', 'application/x-rar-compressed']);
    }

    public function isImage(): bool
    {
        return in_array($this->mimetype, ['image/jpeg', 'image/png', 'image/gif', 'image/webp']);
    }

    public function isPdf(): bool
    {
        return $this->mimetype === 'application/pdf';
    }

    public function isVideo(): bool
    {
        return in_array($this->mimetype, ['video/mp4', 'video/ogg', 'video/webm']);
    }

    public static function primaryColumn(): string
    {
        return 'idfile';
    }

    public function primaryDescriptionColumn(): string
    {
        return 'filename';
    }

    public function save(): bool
    {
        if (false === parent::save()) {
            return false;
        }

        // eliminamos el registro de la caché
        Cache::delete(self::STORAGE_USED_KEY);

        return true;
    }

    public function shortFileName(int $length = 20): string
    {
        if (mb_strlen($this->filename ?? '', 'UTF-8') <= $length) {
            return $this->filename ?? '';
        }

        $parts = explode('.', $this->filename);
        $extension = count($parts) > 1 ? end($parts) : '';
        $name = mb_substr($this->filename, 0, $length - mb_strlen('...' . $extension, 'UTF-8'), 'UTF-8');
        return $name . '...' . $extension;
    }

    public static function tableName(): string
    {
        return 'attached_files';
    }

    public function test(): bool
    {
        // un registro nuevo siempre pasa por setFile(), aunque llegue con un idfile ya asignado:
        // es lo que valida el path y mueve el archivo a su carpeta definitiva
        if (empty($this->idfile) || false === $this->exists()) {
            if (empty($this->idfile)) {
                $this->idfile = $this->getNextCode();
            }
            return $this->setFile() && parent::test();
        }

        $this->filename = Tools::noHtml($this->filename);
        $this->mimetype = Tools::noHtml($this->mimetype);
        $this->path = Tools::noHtml($this->path);

        return parent::test();
    }

    public function url(string $type = 'auto', string $list = 'List'): string
    {
        switch ($type) {
            case 'download':
                return $this->path . '?myft=' . MyFilesToken::get($this->path ?? '', false);

            case 'download-permanent':
                return $this->path . '?myft=' . MyFilesToken::get($this->path ?? '', true);

            default:
                return parent::url($type, $list);
        }
    }

    protected function fixFileName(string $original): string
    {
        $fixed = Tools::noHtml($original);
        if (mb_strlen($fixed, 'UTF-8') <= static::MAX_FILENAME_LEN) {
            return empty($fixed) ? '' : strtolower($fixed);
        }

        $parts = explode('.', strtolower($fixed));
        $extension = count($parts) > 1 ? end($parts) : '';
        $name = mb_substr($fixed, 0, static::MAX_FILENAME_LEN - mb_strlen('.' . $extension, 'UTF-8'), 'UTF-8');
        return $name . '.' . $extension;
    }

    protected function getNextCode(): int
    {
        switch (Tools::config('db_type')) {
            case 'mysql':
                $sql = "SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . Tools::config('db_name')
                    . "' AND TABLE_NAME = '" . static::tableName() . "';";
                foreach (static::db()->select($sql) as $row) {
                    return max($this->newCode(), $row['AUTO_INCREMENT']);
                }
                break;

            case 'postgresql':
                $sql = "SELECT nextval('" . static::tableName() . "_idfile_seq');";
                foreach (static::db()->select($sql) as $row) {
                    return max($this->newCode(), $row['nextval']);
                }
                break;
        }

        return $this->newCode();
    }

    protected function onChange(string $field): bool
    {
        switch ($field) {
            case 'path':
                if (false === $this->checkNewFilePath()) {
                    return false;
                }

                $originalPath = FS_FOLDER . '/' . $this->getOriginal('path');
                if ($this->getOriginal('path') && $this->isInsideMyFiles($originalPath)) {
                    // remove old file
                    unlink($originalPath);
                }
                return $this->setFile();

            default:
                return parent::onChange($field);
        }
    }

    protected function onDelete(): void
    {
        // el archivo no se puede recuperar, así que solo lo eliminamos cuando el borrado está confirmado.
        // Copiamos los valores, porque para entonces este objeto puede estar cargado con otro registro
        $fullPath = $this->getFullPath();
        $path = $this->path;
        $where = [Where::eq('idfile', $this->idfile), Where::eq('path', $path)];
        static::db()->afterCommit(function () use ($fullPath, $path, $where) {
            // si en la misma transacción se ha vuelto a crear este registro, el archivo es el suyo
            if (static::count($where) > 0) {
                return;
            }

            if (file_exists($fullPath) && $this->isInsideMyFiles($fullPath) && false === @unlink($fullPath)) {
                Tools::log()->warning('cant-delete-file', ['%fileName%' => $path]);
            }

            Cache::delete(self::STORAGE_USED_KEY);
        });

        parent::onDelete();
    }

    protected function onDeleteBefore(): bool
    {
        // eliminamos las relaciones con los productos
        foreach (ProductoImagen::allWhereEq('idfile', $this->idfile) as $productoImage) {
            $productoImage->delete();
        }

        // si no vamos a poder eliminar el archivo, no eliminamos el registro
        $fullPath = $this->getFullPath();
        if (file_exists($fullPath) && $this->isInsideMyFiles($fullPath) && false === is_writable(dirname($fullPath))) {
            Tools::log()->warning('cant-delete-file', ['%fileName%' => $this->path]);
            return false;
        }

        return parent::onDeleteBefore();
    }

    /**
     * Examine and move new file set.
     *
     * @return bool
     */
    protected function setFile(): bool
    {
        if (false === $this->checkNewFilePath()) {
            return false;
        }

        // la extensión se comprueba sobre el nombre ya normalizado, que es el que se guarda en disco
        $this->filename = $this->fixFileName($this->path);
        if (UploadedFile::isBlockedFileName($this->filename)) {
            Tools::log()->error('unsafe-file');
            unlink(FS_FOLDER . '/MyFiles/' . $this->path);
            return false;
        }

        $newFolder = 'MyFiles/' . date('Y/m', strtotime($this->date));
        $newFolderPath = FS_FOLDER . '/' . $newFolder;
        if (false === Tools::folderCheckOrCreate($newFolderPath)) {
            Tools::log()->critical('cant-create-folder', ['%folderName%' => $newFolder]);
            return false;
        }

        $currentPath = FS_FOLDER . '/MyFiles/' . $this->path;
        if ($this->getStorageLimit() > 0) {
            // el archivo nuevo ya está en MyFiles, así que solo hay que sumarlo al tamaño de la base de datos
            $used = max(
                self::getDatabaseSize([$this->idfile]) + filesize($currentPath),
                Tools::folderSize(Tools::folder('MyFiles'))
            );
            if ($used > $this->getStorageLimit()) {
                Tools::log()->critical('storage-limit-reached');
                unlink($currentPath);
                return false;
            }
        }

        // nombre con el que se guarda en disco: {idfile}_{slug}.{ext}
        $storedName = $this->buildStoredName();
        if (
            empty($this->path) ||
            false === rename($currentPath, $newFolderPath . '/' . $storedName)
        ) {
            return false;
        }

        $this->path = $newFolder . '/' . $storedName;
        $info = new finfo();
        $this->mimetype = $info->file($this->getFullPath(), FILEINFO_MIME_TYPE);
        if (strlen($this->mimetype) > 100) {
            $this->mimetype = substr($this->mimetype, 0, 100);
        }

        // Strip EXIF and embedded metadata from image files to prevent privacy leaks
        // (GPS coordinates, device info, author names, etc.)
        $this->stripImageMetadata($this->getFullPath(), $this->mimetype);

        $this->size = filesize($this->getFullPath());

        return true;
    }

    /**
     * Construye el nombre con el que se guarda el archivo en disco, conservando parte del
     * nombre original como slug tras el identificador: {idfile}_{slug}.{ext}. El idfile va
     * primero para garantizar un nombre único aunque el slug se repita o quede vacío.
     */
    protected function buildStoredName(): string
    {
        $extension = $this->getExtension();
        $slug = Tools::slug(pathinfo($this->filename, PATHINFO_FILENAME), '_', static::MAX_FILENAME_LEN);
        $base = empty($slug) ? (string)$this->idfile : $this->idfile . '_' . $slug;
        return empty($extension) ? $base : $base . '.' . $extension;
    }

    /**
     * Re-encodes an image using GD to strip all embedded metadata (EXIF, XMP, IPTC, GPS, etc.).
     * Only processes JPEG, PNG, and WebP formats. GIF is skipped to preserve animation support.
     */
    protected function stripImageMetadata(string $filePath, string $mimeType): void
    {
        if (false === function_exists('imagecreatefromjpeg')) {
            return;
        }

        switch ($mimeType) {
            case 'image/jpeg':
                $image = @imagecreatefromjpeg($filePath);
                if ($image) {
                    imagejpeg($image, $filePath, 95);
                }
                break;

            case 'image/png':
                $image = @imagecreatefrompng($filePath);
                if ($image) {
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    imagepng($image, $filePath, 6);
                }
                break;

            case 'image/webp':
                if (false === function_exists('imagecreatefromwebp')) {
                    break;
                }
                $image = @imagecreatefromwebp($filePath);
                if ($image) {
                    imagealphablending($image, false);
                    imagesavealpha($image, true);
                    imagewebp($image, $filePath, 95);
                }
                break;
        }
    }

    /**
     * Comprueba que path sea el nombre de un archivo situado directamente en MyFiles,
     * sin carpetas ni recorrido de directorios, antes de moverlo a su carpeta definitiva.
     *
     * @return bool
     */
    private function checkNewFilePath(): bool
    {
        $name = (string)$this->path;
        if (
            $name === '' || $name !== basename($name) || in_array($name, ['.', '..'], true) ||
            str_contains($name, '\\') || str_contains($name, "\0")
        ) {
            Tools::log()->error('unsafe-file');
            return false;
        }

        if (false === is_file(FS_FOLDER . '/MyFiles/' . $name)) {
            Tools::log()->error('file-not-found', ['%fileName%' => $name]);
            return false;
        }

        return true;
    }

    /**
     * Devuelve la suma en bytes de los tamaños registrados en la base de datos.
     */
    private static function getDatabaseSize(array $exclude = []): int|float
    {
        $sql = 'SELECT SUM(size) as size FROM ' . static::tableName();
        if ($exclude) {
            $sql .= ' WHERE idfile NOT IN (' . implode(',', $exclude) . ')';
        }

        foreach (static::db()->select($sql) as $row) {
            return (int)$row['size'];
        }

        return 0;
    }

    private function isInsideMyFiles(string $filePath): bool
    {
        $realPath = realpath($filePath);
        $folder = realpath(FS_FOLDER . '/MyFiles');
        return $realPath !== false && $folder !== false && str_starts_with($realPath, $folder . DIRECTORY_SEPARATOR);
    }
}
