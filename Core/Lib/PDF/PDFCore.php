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

namespace FacturaScripts\Core\Lib\PDF;

use Cezpdf;
use FacturaScripts\Core\Lib\Export\ExportBase;
use FacturaScripts\Core\Tools;
use FacturaScripts\Core\Translator;
use FacturaScripts\Dinamic\Model\AttachedFile;

/**
 * Description of PDFCore
 *
 * @author Carlos García Gómez <carlos@facturascripts.com>
 */
abstract class PDFCore extends ExportBase
{
    /**
     * X position to start writing.
     */
    const CONTENT_X = 30;

    /**
     * Font size.
     */
    const FONT_SIZE = 9;

    /**
     * Y position to start footer
     */
    const FOOTER_Y = 10;

    /**
     * Maximum title length
     */
    const MAX_TITLE_LEN = 12;

    /**
     * Translator object
     *
     * @var Translator
     */
    protected $i18n;

    /**
     * @var bool
     */
    protected $insertedHeader = false;

    /**
     * PDF object.
     *
     * @var Cezpdf
     */
    protected $pdf;

    /**
     * PDF table width.
     *
     * @var int|float
     */
    protected $tableWidth = 0.0;

    /**
     * PDFExport constructor.
     */
    public function __construct()
    {
        $this->i18n = new Translator();
    }

    public function getOrientation()
    {
        return $this->pdf->ez['orientation'] ?? 'portrait';
    }

    /**
     * Adds a new page.
     *
     * @param string $orientation
     * @param bool $forceNewPage
     */
    public function newPage(string $orientation = 'portrait', bool $forceNewPage = false)
    {
        if ($this->pdf === null) {
            $this->pdf = new Cezpdf('a4', $orientation);
            $this->pdf->addInfo('Creator', 'FacturaScripts');
            $this->pdf->addInfo('Producer', 'FacturaScripts');
            $this->pdf->addInfo('Title', $this->getFileName());
            $this->pdf->tempPath = FS_FOLDER . '/MyFiles/Cache';

            $this->tableWidth = $this->pdf->ez['pageWidth'] - self::CONTENT_X * 2;

            $this->pdf->ezStartPageNumbers(self::CONTENT_X, self::FOOTER_Y, self::FONT_SIZE, 'left', '{PAGENUM} / {TOTALPAGENUM}');
        } elseif ($forceNewPage || $this->pdf->y < 200) {
            $this->pdfNewPage();
            $this->insertedHeader = false;
        } else {
            $this->pdfText("\n");
        }
    }

    /**
     * Sets default orientation.
     *
     * @param string $orientation
     */
    public function setOrientation(string $orientation)
    {
        $this->newPage($orientation);
    }

    /**
     * @param AttachedFile $file
     * @param int|float $xPos
     * @param int|float $yPos
     * @param int|float $width
     * @param int|float $height
     */
    protected function addImageFromAttachedFile(AttachedFile $file, $xPos, $yPos, $width, $height)
    {
        switch ($file->mimetype) {
            case 'image/gif':
                $this->pdf->addGifFromFile($file->path, $xPos, $yPos, $width, $height);
                break;

            case 'image/jpeg':
            case 'image/jpg':
                $this->pdf->addJpegFromFile($file->path, $xPos, $yPos, $width, $height);
                break;

            case 'image/png':
                $this->addPngFromFile($file->path, $xPos, $yPos, $width, $height);
                break;
        }
    }

    /**
     * @param string $filePath
     * @param int|float $xPos
     * @param int|float $yPos
     * @param int|float $width
     * @param int|float $height
     */
    protected function addImageFromFile(string $filePath, $xPos, $yPos, $width, $height)
    {
        $parts = explode('.', $filePath);
        $extension = strtolower(end($parts));
        switch ($extension) {
            case 'gif':
                $this->pdf->addGifFromFile($filePath, $xPos, $yPos, $width, $height);
                break;

            case 'jpeg':
            case 'jpg':
                $this->pdf->addJpegFromFile($filePath, $xPos, $yPos, $width, $height);
                break;

            case 'png':
                $this->addPngFromFile($filePath, $xPos, $yPos, $width, $height);
                break;
        }
    }

    /**
     * Añade una imagen PNG silenciando los avisos de funciones obsoletas de la librería PDF,
     * que llama a imagedestroy() (obsoleta desde PHP 8.5) con las imágenes con transparencia.
     *
     * @param string $filePath
     * @param int|float $xPos
     * @param int|float $yPos
     * @param int|float $width
     * @param int|float $height
     */
    protected function addPngFromFile(string $filePath, $xPos, $yPos, $width, $height): void
    {
        $level = error_reporting();
        error_reporting($level & ~E_DEPRECATED);

        try {
            $this->pdf->addPngFromFile($filePath, $xPos, $yPos, $width, $height);
        } finally {
            error_reporting($level);
        }
    }

    /**
     * Calculate image size and return as array of width and height
     *
     * @param string $filePath
     *
     * @return array
     */
    protected function calcImageSize(string $filePath): array
    {
        $imageSize = $size = getimagesize($filePath);
        if ($size[0] > 200) {
            $imageSize[0] = 200;
            $imageSize[1] = $imageSize[1] * $imageSize[0] / $size[0];
            $size[0] = $imageSize[0];
            $size[1] = $imageSize[1];
        }
        if ($size[1] > 80) {
            $imageSize[1] = 80;
            $imageSize[0] = $imageSize[0] * $imageSize[1] / $size[1];
        }
        return [
            'width' => $imageSize[0],
            'height' => $imageSize[1]
        ];
    }

    protected function fixValue(string $value): string
    {
        return str_replace(
            ['€', '₡', '₲', '£', '&nbsp;'],
            ['EUR', 'SVC', 'PYG', 'GBP', ' '],
            Tools::fixHtml($value)
        );
    }

    /**
     * Returns the table data
     *
     * @param array $cursor
     * @param array $tableCols
     * @param array $tableOptions
     *
     * @return array
     */
    protected function getTableData(array $cursor, array $tableCols, array $tableOptions): array
    {
        $tableData = [];

        // Extracts the data from the cursos
        foreach ($cursor as $key => $row) {
            foreach ($tableCols as $col) {
                $value = $tableOptions['cols'][$col]['widget']->plainText($row);
                $tableData[$key][$col] = $this->fixValue($value);
            }
        }

        return $tableData;
    }

    /**
     * Generate a table with two key => value per row.
     *
     * @param array $tableData
     * @param string $title
     * @param array $options
     */
    protected function insertParallelTable(array $tableData, string $title = '', array $options = [])
    {
        $headers = ['data1' => 'data1', 'data2' => 'data2'];
        $rows = $this->parallelTableData($tableData);
        $this->pdfTable($rows, $headers, $title, $options);
    }

    /**
     * Adds a new line to the PDF.
     */
    protected function newLine()
    {
        $posY = $this->pdf->y + 5;
        $this->pdfLine(self::CONTENT_X, $posY, $this->tableWidth + self::CONTENT_X, $posY);
    }

    /**
     * Adds a description of long titles to the PDF.
     *
     * @param array $titles
     * @param array $columns
     */
    protected function newLongTitles(array &$titles, array $columns)
    {
        $txt = '';
        foreach ($titles as $key => $value) {
            if (!in_array('*' . $key, $columns)) {
                continue;
            }

            if ($txt !== '') {
                $txt .= ', ';
            }

            $txt .= '*' . $key . ' = ' . $value;
        }

        if ($txt !== '') {
            $this->pdfText($txt);
        }
    }

    /**
     * Returns a new table with 2 columns. Each column with colName1: colName2
     *
     * @param array $table
     * @param string $colName1
     * @param string $colName2
     * @param string $finalColName1
     * @param string $finalColName2
     *
     * @return array
     */
    protected function parallelTableData(array $table, string $colName1 = 'key', string $colName2 = 'value', string $finalColName1 = 'data1', string $finalColName2 = 'data2'): array
    {
        $tableData = [];
        $key = 0;
        foreach ($table as $value) {
            $txt = '<b>' . $value[$colName1] . '</b>: ' . $value[$colName2];

            if (isset($tableData[$key])) {
                $tableData[$key][$finalColName2] = $txt;
                ++$key;
                continue;
            }

            $tableData[$key][$finalColName1] = $txt;
            $tableData[$key][$finalColName2] = '';
        }

        return $tableData;
    }

    /**
     * Remove the empty columns to save space.
     *
     * @param array $tableData
     * @param array $tableColsTitle
     * @param mixed $customEmptyValue
     */
    protected function removeEmptyCols(array &$tableData, array &$tableColsTitle, $customEmptyValue = '0')
    {
        $emptyValues = ['-', '0%', $customEmptyValue, $customEmptyValue . '%'];
        foreach (array_keys($tableColsTitle) as $key) {
            $remove = true;
            foreach ($tableData as $row) {
                if (!empty($row[$key]) && !in_array($row[$key], $emptyValues)) {
                    $remove = false;
                    break;
                }
            }

            if ($remove) {
                unset($tableColsTitle[$key]);
            }
        }
    }

    /**
     * Adds to $longTitles, and replace all long titles from $titles
     *
     * @param array $longTitles
     * @param array $titles
     */
    protected function removeLongTitles(array &$longTitles, array &$titles)
    {
        $num = 1;
        foreach ($titles as $key => $value) {
            if (mb_strlen($value) > self::MAX_TITLE_LEN) {
                $longTitles[$num] = $value;
                $titles[$key] = '*' . $num;
                ++$num;
            }
        }
    }

    /**
     * Set the table content.
     *
     * @param array $columns
     * @param array $tableCols
     * @param array $tableColsTitle
     * @param array $tableOptions
     */
    protected function setTableColumns(array &$columns, array &$tableCols, array &$tableColsTitle, array &$tableOptions)
    {
        foreach ($columns as $col) {
            if (is_string($col)) {
                $tableCols[$col] = $col;
                $tableColsTitle[$col] = $col;
                continue;
            }

            if (isset($col->columns)) {
                $this->setTableColumns($col->columns, $tableCols, $tableColsTitle, $tableOptions);
                continue;
            }

            if (!$col->hidden()) {
                $tableCols[$col->widget->fieldname] = $col->widget->fieldname;
                $tableColsTitle[$col->widget->fieldname] = $this->i18n->trans($col->title);
                $tableOptions['cols'][$col->widget->fieldname] = [
                    'justification' => $col->display,
                    'widget' => $col->widget,
                ];
            }
        }
    }

    protected function pdfText(string $text, int $size = self::FONT_SIZE, array $options = []): void
    {
        $this->pdf->ezText($text, $size, $options);
    }

    protected function pdfTable(array $rows, array $headers, string $title = '', array $options = []): void
    {
        $this->pdf->ezTable($rows, $headers, $title, $options);
    }

    protected function pdfNewPage(): void
    {
        $this->pdf->ezNewPage();
    }

    protected function pdfAddText(float $x, float $y, int $size, string $text, float $width = 0, string $justification = 'left', float $angle = 0): void
    {
        $this->pdf->addText($x, $y, $size, $text, $width, $justification, $angle);
    }

    protected function pdfLine(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->pdf->line($x1, $y1, $x2, $y2);
    }

    protected function pdfOutput(): string
    {
        return $this->pdf->ezOutput();
    }
}
