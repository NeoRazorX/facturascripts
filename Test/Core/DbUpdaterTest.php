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

namespace FacturaScripts\Test\Core;

use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\DataBase\PostgresqlQueries;
use FacturaScripts\Core\DbUpdater;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;

final class DbUpdaterTest extends TestCase
{
    use LogErrorsTrait;

    /** @var DataBase */
    private $db;

    public function testTableXmlFileCanBeRead(): void
    {
        // leemos el xml
        $file_path = Tools::folder('Test', '__files', 'test_table.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $this->assertNotEmpty($structure, 'empty-table-structure');
        $this->assertArrayHasKey('columns', $structure, 'columns-structure-not-found');
        $this->assertCount(10, $structure['columns'], 'missing-columns');

        // comprobamos la primera columna
        $this->assertArrayHasKey('debaja', $structure['columns'], 'column-debaja-not-found');
        $this->assertEquals('boolean', $structure['columns']['debaja']['type'], 'bad-column-debaja-type');
        $this->assertEquals('YES', $structure['columns']['debaja']['null'], 'bad-column-debaja-null');
        $this->assertEquals('false', $structure['columns']['debaja']['default'], 'bad-column-debaja-default');

        // comprobamos otra columna
        $this->assertEquals('NO', $structure['columns']['importe']['null'], 'bad-column-importe-null');
        $this->assertEquals('', $structure['columns']['email']['default'], 'bad-column-email-default');

        // comprobamos las restricciones y claves ajenas
        $this->assertArrayHasKey('constraints', $structure, 'constraints-structure-not-found');
        $this->assertCount(1, $structure['constraints'], 'missing-constraints');
        $this->assertArrayHasKey('test_table_pkey', $structure['constraints'], 'first-constraint-not-found');
    }

    public function testCanCreateAndDropTable(): void
    {
        // comprobamos que la tabla no exista
        $table_name = 'test_table';
        $found = $this->db()->tableExists($table_name);
        $this->assertFalse($found, 'test-table-found-before-create');

        // creamos la tabla
        $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $created = DbUpdater::createTable($table_name, $structure);
        $this->assertTrue($created, 'test-table-not-created');

        // comprobamos que existe
        $exists = $this->db()->tableExists($table_name);
        $this->assertTrue($exists, 'test-table-not-exists');

        // comprobamos las columnas
        $columns = $this->db()->getColumns($table_name);
        $this->assertNotEmpty($columns, 'test-table-empty-columns');
        $this->assertArrayHasKey('debaja', $columns, 'column-debaja-not-found');
        $this->assertTrue(in_array($columns['debaja']['type'], ['boolean', 'tinyint(1)']), 'column-debaja-bad-type');
        $this->assertEquals('YES', $columns['debaja']['is_nullable'], 'column-debaja-bad-nullable');
        $this->assertTrue(in_array($columns['debaja']['default'], ['false', '0']), 'column-debaja-bad-default');

        $this->assertArrayHasKey('email', $columns, 'column-email-not-found');
        $this->assertArrayHasKey('fechaalta', $columns, 'column-fechaalta-not-found');
        $this->assertArrayHasKey('fechabaja', $columns, 'column-fechabaja-not-found');
        $this->assertArrayHasKey('hora', $columns, 'column-hora-not-found');
        $this->assertArrayHasKey('id', $columns, 'column-id-not-found');
        $this->assertArrayHasKey('importe', $columns, 'column-importe-not-found');
        $this->assertArrayHasKey('lastactivity', $columns, 'column-lastactivity-not-found');
        $this->assertArrayHasKey('numero', $columns, 'column-numero-not-found');
        $this->assertArrayHasKey('observaciones', $columns, 'column-observaciones-not-found');

        // eliminamos
        $dropped = DbUpdater::dropTable($table_name);
        $this->assertTrue($dropped, 'test-table-not-dropped');
    }

    public function testCanAddColumnsAndConstraintsToTable(): void
    {
        if ($this->db()->type() === 'sqlite') {
            $this->markTestSkipped('SQLite support keeps schema updates limited to create, rename and index changes.');
        }

        // creamos la tabla
        $table_name = 'test_table';
        $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $created = DbUpdater::createTable($table_name, $structure);
        $this->assertTrue($created, 'test-table-not-created');

        // la actualizamos
        DbUpdater::rebuild();
        $new_file_path = Tools::folder('Test', '__files', $table_name . '_update_1.xml');
        $new_structure = DbUpdater::readTableXml($new_file_path);
        $updated = DbUpdater::updateTable($table_name, $new_structure);
        $this->assertTrue($updated, 'test-table-not-updated');

        // comprobamos las columnas
        $columns = $this->db()->getColumns($table_name);
        $this->assertNotEmpty($columns, 'empty-columns');
        $this->assertCount(11, $columns, 'missing-columns');
        $this->assertArrayHasKey('email2', $columns, 'column-email2-not-found');
        $this->assertTrue(in_array($columns['email2']['type'], ['varchar(130)', 'character varying(130)']), 'column-email2-bad-type');
        $this->assertEquals('NO', $columns['email2']['is_nullable'], 'column-email2-bad-nullable');
        $this->assertNull($columns['email2']['default'], 'column-email2-bad-default');

        // comprobamos las restricciones
        $constraints = $this->db()->getConstraints($table_name);
        $this->assertNotEmpty($constraints, 'empty-constraints');
        $this->assertCount(2, $constraints, 'missing-constraints');

        // eliminamos
        $dropped = DbUpdater::dropTable($table_name);
        $this->assertTrue($dropped, 'test-table-not-dropped');
    }

    public function testCanUpdateTableColumnNullAndDefault(): void
    {
        if ($this->db()->type() === 'sqlite') {
            $this->markTestSkipped('SQLite support keeps schema updates limited to create, rename and index changes.');
        }

        // creamos la tabla
        $table_name = 'test_table';
        $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $created = DbUpdater::createTable($table_name, $structure);
        $this->assertTrue($created, 'test-table-not-created');

        // la actualizamos
        DbUpdater::rebuild();
        $new_file_path = Tools::folder('Test', '__files', $table_name . '_update_2.xml');
        $new_structure = DbUpdater::readTableXml($new_file_path);
        $updated = DbUpdater::updateTable($table_name, $new_structure);
        $this->assertTrue($updated, 'test-table-not-updated');

        // comprobamos las columnas
        $columns = $this->db()->getColumns($table_name);
        $this->assertNotEmpty($columns, 'empty-columns');
        $this->assertCount(10, $columns, 'missing-columns');

        // comprobamos la columna hora
        $this->assertArrayHasKey('hora', $columns, 'column-hora-not-found');
        $this->assertEquals(0, strpos($columns['hora']['type'], 'time'), 'column-hora-bad-type');
        $this->assertEquals('NO', $columns['hora']['is_nullable'], 'column-hora-bad-nullable');
        $this->assertNull($columns['hora']['default'], 'column-hora-bad-default');

        // comprobamos la columna importe
        $this->assertArrayHasKey('importe', $columns, 'column-importe-not-found');
        $this->assertEquals(0, strpos($columns['importe']['type'], 'double'), 'column-importe-bad-type');
        $this->assertEquals('YES', $columns['importe']['is_nullable'], 'column-importe-bad-nullable');

        // comprobamos la columna numero
        $this->assertArrayHasKey('numero', $columns, 'column-numero-not-found');
        $this->assertEquals(0, strpos($columns['numero']['type'], 'int'), 'column-numero-bad-type');
        $this->assertEquals('NO', $columns['numero']['is_nullable'], 'column-numero-bad-nullable');
        $this->assertEquals('7', $columns['numero']['default'], 'column-numero-bad-default');

        // eliminamos
        $dropped = DbUpdater::dropTable($table_name);
        $this->assertTrue($dropped, 'test-table-not-dropped');
    }

    public function testCanSetNotNullOnColumnWithNullValues(): void
    {
        if ($this->db()->type() === 'sqlite') {
            $this->markTestSkipped('SQLite support keeps schema updates limited to create, rename and index changes.');
        }

        // creamos la tabla
        $table_name = 'test_table';
        $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $created = DbUpdater::createTable($table_name, $structure);
        $this->assertTrue($created, 'test-table-not-created');

        // añadimos una fila con debaja a NULL y otra con debaja a true
        $sql = 'INSERT INTO ' . $table_name . ' (debaja, numero) VALUES (NULL, 1);'
            . 'INSERT INTO ' . $table_name . ' (debaja, numero) VALUES (true, 2);';
        $this->assertTrue($this->db()->exec($sql), 'test-rows-not-inserted');

        // actualizamos la tabla para que debaja no admita nulos
        DbUpdater::rebuild();
        $new_file_path = Tools::folder('Test', '__files', $table_name . '_update_5.xml');
        $new_structure = DbUpdater::readTableXml($new_file_path);
        $updated = DbUpdater::updateTable($table_name, $new_structure);
        $this->assertTrue($updated, 'test-table-not-updated');

        // comprobamos la columna debaja
        $columns = $this->db()->getColumns($table_name);
        $this->assertArrayHasKey('debaja', $columns, 'column-debaja-not-found');
        $this->assertEquals('NO', $columns['debaja']['is_nullable'], 'column-debaja-bad-nullable');

        // la fila con NULL ha tomado el valor por defecto y la otra conserva su valor
        $sql = 'SELECT numero FROM ' . $table_name . ' WHERE debaja = false;';
        $rows = $this->db()->select($sql);
        $this->assertCount(1, $rows, 'null-row-without-default-value');
        $this->assertEquals(1, $rows[0]['numero'], 'bad-row-with-default-value');

        $sql = 'SELECT numero FROM ' . $table_name . ' WHERE debaja = true;';
        $rows = $this->db()->select($sql);
        $this->assertCount(1, $rows, 'true-row-modified');
        $this->assertEquals(2, $rows[0]['numero'], 'bad-row-with-true-value');

        // eliminamos
        $dropped = DbUpdater::dropTable($table_name);
        $this->assertTrue($dropped, 'test-table-not-dropped');
    }

    public function testCanUseMysqlTypes(): void
    {
        $table_name = 'test_table_mysql_types';

        try {
            // creamos la tabla con tipos propios de MySQL (mediumtext, longtext, datetime...)
            $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
            $structure = DbUpdater::readTableXml($file_path);
            $created = DbUpdater::createTable($table_name, $structure);
            $this->assertTrue($created, 'test-table-not-created');

            // comprobamos las columnas
            $columns = $this->db()->getColumns($table_name);
            $this->assertCount(11, $columns, 'missing-columns');

            // los tipos de la base de datos deben coincidir con los del XML, para no modificar la tabla en cada comprobación
            foreach ($structure['columns'] as $name => $xmlColumn) {
                $this->assertTrue(
                    $this->db()->getEngine()->compareDataTypes($columns[$name]['type'], $xmlColumn['type']),
                    'column-' . $name . '-bad-type: ' . $columns[$name]['type']
                );
            }

            // guardamos un texto de más de 64 KB, que no cabe en un campo text de MySQL
            $body = str_repeat('a', 70000);
            $sql = 'INSERT INTO ' . $table_name . ' (cantidad, creado, cuerpo, importe, nivel, notas, resumen) VALUES ('
                . '1000, ' . $this->db()->var2str('2026-01-01 10:00:00') . ', ' . $this->db()->var2str($body) . ', '
                . '12.5, 3, ' . $this->db()->var2str($body) . ', ' . $this->db()->var2str('resumen') . ');';
            $this->assertTrue($this->db()->exec($sql), 'insert-mysql-types-failed');

            $rows = $this->db()->select('SELECT cuerpo, notas FROM ' . $table_name . ';');
            $this->assertCount(1, $rows, 'row-not-found');
            $this->assertSame(70000, strlen($rows[0]['cuerpo']), 'cuerpo-truncated');
            $this->assertSame(70000, strlen($rows[0]['notas']), 'notas-truncated');

            // volvemos a comprobar la tabla con el mismo XML, sin que haya que modificarla
            DbUpdater::rebuild();
            $changes = $this->countChangeLog();
            $updated = DbUpdater::updateTable($table_name, $structure);
            $this->assertTrue($updated, 'test-table-not-updated');
            $this->assertSame($changes, $this->countChangeLog(), 'test-table-modified-again');
        } finally {
            if ($this->db()->tableExists($table_name)) {
                DbUpdater::dropTable($table_name);
            }
        }
    }

    public function testPostgresqlTranslatesMysqlTypes(): void
    {
        $sqlTool = new PostgresqlQueries();
        $types = [
            'datetime' => 'timestamp',
            'datetime(0)' => 'timestamp(0)',
            'datetime(6)' => 'timestamp(6)',
            'double' => 'double precision',
            'double(10,2)' => 'double precision',
            'longtext' => 'text',
            'mediumint' => 'integer',
            'mediumint(9) unsigned' => 'integer',
            'mediumtext' => 'text',
            'tinyint' => 'smallint',
            'tinyint(1)' => 'smallint',
            'tinyint unsigned zerofill' => 'smallint',
            'tinytext' => 'text',
            // los tipos que no son propios de MySQL no se modifican
            'boolean' => 'boolean',
            'character varying(50)' => 'character varying(50)',
            'double precision' => 'double precision',
            'integer' => 'integer',
            'numeric(10,2)' => 'numeric(10,2)',
            'serial' => 'serial',
            'timestamp' => 'timestamp',
        ];
        foreach ($types as $type => $expected) {
            $this->assertSame($expected, $sqlTool->sqlColumnType($type), 'bad-translation-' . $type);
        }
    }

    public function testCanRenameColumns(): void
    {
        // creamos la tabla
        $table_name = 'test_table';
        $file_path = Tools::folder('Test', '__files', $table_name . '_update_2.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $created = DbUpdater::createTable($table_name, $structure);
        $this->assertTrue($created, 'test-table-not-created');

        // comprobamos las columnas
        $columns = $this->db()->getColumns($table_name);
        $this->assertCount(10, $columns, 'missing-columns');

        // existe la columna observaciones, pero no la columna notas
        $this->assertArrayHasKey('observaciones', $columns, 'column-observaciones-not-found');
        $this->assertArrayNotHasKey('notas', $columns, 'column-notas-found');

        // actualizamos la tabla para que se renombre la columna observaciones
        DbUpdater::rebuild();
        $new_file_path = Tools::folder('Test', '__files', $table_name . '_update_3.xml');
        $new_structure = DbUpdater::readTableXml($new_file_path);
        $updated = DbUpdater::updateTable($table_name, $new_structure);
        $this->assertTrue($updated, 'test-table-not-updated');

        // comprobamos las columnas
        $columns = $this->db()->getColumns($table_name);
        $this->assertCount(10, $columns, 'missing-columns');

        // ahora existe la columna notas, pero no la de observaciones
        $this->assertArrayHasKey('notas', $columns, 'column-notas-not-found');
        $this->assertArrayNotHasKey('observaciones', $columns, 'column-observaciones-found');

        // eliminamos
        $dropped = DbUpdater::dropTable($table_name);
        $this->assertTrue($dropped, 'test-table-not-dropped');
    }

    public function testIndexes(): void
    {
        // creamos la tabla
        $table_name = 'test_table';
        $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
        $structure = DbUpdater::readTableXml($file_path);
        $created = DbUpdater::createTable($table_name, $structure);
        $this->assertTrue($created, 'test-table-not-created');

        // comprobamos que no hay índices
        $indexes = $this->db()->getIndexes($table_name);
        $this->assertEmpty($indexes, 'empty-indexes');

        // actualizamos la tabla
        DbUpdater::rebuild();
        $new_file_path = Tools::folder('Test', '__files', $table_name . '_update_4.xml');
        $new_structure = DbUpdater::readTableXml($new_file_path);
        $updated = DbUpdater::updateTable($table_name, $new_structure);
        $this->assertTrue($updated, 'test-table-not-updated');

        // comprobamos que ahora hay un índice
        $indexes = $this->db()->getIndexes($table_name);
        $this->assertCount(1, $indexes, 'missing-indexes');

        // eliminamos
        $dropped = DbUpdater::dropTable($table_name);
        $this->assertTrue($dropped, 'test-table-not-dropped');
    }

    public function testCanRemoveIndexes(): void
    {
        $table_name = 'test_table';

        try {
            // creamos la tabla con un índice compuesto
            $file_path = Tools::folder('Test', '__files', $table_name . '.xml');
            $structure = DbUpdater::readTableXml($file_path);
            $structure['indexes']['test_idx'] = [
                'name' => 'test_idx',
                'columns' => 'fechaalta, email',
            ];
            $created = DbUpdater::createTable($table_name, $structure);
            $this->assertTrue($created, 'test-table-not-created');

            $indexes = $this->db()->getIndexes($table_name);
            $this->assertCount(2, $indexes, 'missing-indexes');

            // actualizamos la tabla con una estructura sin índices
            DbUpdater::rebuild();
            $new_structure = DbUpdater::readTableXml($file_path);
            $updated = DbUpdater::updateTable($table_name, $new_structure);
            $this->assertTrue($updated, 'test-table-not-updated');

            // comprobamos que se ha eliminado el índice
            $indexes = $this->db()->getIndexes($table_name);
            $this->assertEmpty($indexes, 'indexes-not-removed');
        } finally {
            if ($this->db()->tableExists($table_name)) {
                DbUpdater::dropTable($table_name);
            }
        }
    }

    public function testMissingXmlDoesNotModifyTable(): void
    {
        $table_name = 'test_table';

        try {
            // creamos la tabla con un índice
            $file_path = Tools::folder('Test', '__files', $table_name . '_update_4.xml');
            $structure = DbUpdater::readTableXml($file_path);
            $created = DbUpdater::createTable($table_name, $structure);
            $this->assertTrue($created, 'test-table-not-created');
            $this->assertCount(1, $this->db()->getIndexes($table_name), 'missing-indexes');

            // intentamos actualizar sin que exista el XML de la tabla
            DbUpdater::rebuild();
            $xml_path = DbUpdater::getTableXmlLocation($table_name);
            $this->assertFileDoesNotExist($xml_path, 'unexpected-table-xml-found');

            $updated = DbUpdater::updateTable($table_name);
            $this->assertFalse($updated, 'table-updated-without-xml');
            $this->assertSame(
                'Invalid or empty structure for table ' . $table_name,
                DbUpdater::getLastError(),
                'wrong-error-without-xml'
            );

            // la estructura existente no debe modificarse
            $this->assertCount(1, $this->db()->getIndexes($table_name), 'indexes-removed-without-xml');
        } finally {
            if ($this->db()->tableExists($table_name)) {
                DbUpdater::dropTable($table_name);
            }
        }
    }

    public function testCreateTableDefersForeignKeyToMissingTable(): void
    {
        if ($this->db()->type() === 'sqlite') {
            $this->markTestSkipped('SQLite support keeps schema updates limited to create, rename and index changes.');
        }

        if (false === Tools::config('db_foreign_keys')) {
            $this->markTestSkipped('Foreign keys are disabled.');
        }

        $parent = 'test_fk_parent';
        $child = 'test_fk_child';
        DbUpdater::dropTable($child);
        DbUpdater::dropTable($parent);

        // creamos la tabla hija antes de que exista la tabla a la que apunta su clave ajena
        $created = DbUpdater::createTable($child, $this->foreignKeyChildStructure());
        $this->assertTrue($created, 'child-table-not-created');
        $this->assertTrue($this->db()->tableExists($child), 'child-table-not-exists');
        $this->assertSame(0, $this->countForeignKeys($child), 'foreign-key-not-deferred');

        // no se vuelve a comprobar en esta ejecución, pero no queda guardada como comprobada
        $this->assertTrue(DbUpdater::isTableChecked($child), 'child-table-checked-again');
        $this->assertNotContains($child, $this->savedTables(), 'deferred-table-saved');

        // creamos la tabla padre
        $created = DbUpdater::createTable($parent, $this->foreignKeyParentStructure());
        $this->assertTrue($created, 'parent-table-not-created');

        // en la siguiente comprobación se añade la clave ajena pendiente
        DbUpdater::rebuild();
        $updated = DbUpdater::updateTable($child, $this->foreignKeyChildStructure());
        $this->assertTrue($updated, 'child-table-not-updated');
        $this->assertSame(1, $this->countForeignKeys($child), 'foreign-key-not-added');
        $this->assertContains($child, $this->savedTables(), 'child-table-not-saved');

        // eliminamos
        $this->assertTrue(DbUpdater::dropTable($child), 'child-table-not-dropped');
        $this->assertTrue(DbUpdater::dropTable($parent), 'parent-table-not-dropped');
    }

    public function testUpdateTableDefersForeignKeyToMissingTable(): void
    {
        if ($this->db()->type() === 'sqlite') {
            $this->markTestSkipped('SQLite support keeps schema updates limited to create, rename and index changes.');
        }

        if (false === Tools::config('db_foreign_keys')) {
            $this->markTestSkipped('Foreign keys are disabled.');
        }

        $parent = 'test_fk_parent';
        $child = 'test_fk_child';
        DbUpdater::dropTable($child);
        DbUpdater::dropTable($parent);

        // creamos la tabla hija sin la clave ajena
        $structure = $this->foreignKeyChildStructure();
        unset($structure['constraints']['ca_test_fk_child_parent']);
        $created = DbUpdater::createTable($child, $structure);
        $this->assertTrue($created, 'child-table-not-created');
        $this->assertContains($child, $this->savedTables(), 'child-table-not-saved');

        // añadimos la clave ajena (como haría un plugin) cuando la otra tabla todavía no existe
        DbUpdater::rebuild();
        $updated = DbUpdater::updateTable($child, $this->foreignKeyChildStructure());
        $this->assertTrue($updated, 'child-table-not-updated');
        $this->assertSame(0, $this->countForeignKeys($child), 'foreign-key-not-deferred');
        $this->assertTrue(DbUpdater::isTableChecked($child), 'child-table-checked-again');
        $this->assertNotContains($child, $this->savedTables(), 'deferred-table-saved');

        // creamos la tabla padre
        $created = DbUpdater::createTable($parent, $this->foreignKeyParentStructure());
        $this->assertTrue($created, 'parent-table-not-created');

        // en la siguiente comprobación se añade la clave ajena pendiente
        DbUpdater::rebuild();
        $updated = DbUpdater::updateTable($child, $this->foreignKeyChildStructure());
        $this->assertTrue($updated, 'child-table-not-updated-again');
        $this->assertSame(1, $this->countForeignKeys($child), 'foreign-key-not-added');
        $this->assertContains($child, $this->savedTables(), 'child-table-not-saved-again');

        // eliminamos
        $this->assertTrue(DbUpdater::dropTable($child), 'child-table-not-dropped');
        $this->assertTrue(DbUpdater::dropTable($parent), 'parent-table-not-dropped');
    }

    private function countChangeLog(): int
    {
        $file = Tools::folder('MyFiles', DbUpdater::CHANGELOG_FILE);
        if (false === file_exists($file)) {
            return 0;
        }

        return count(json_decode(file_get_contents($file), true) ?? []);
    }

    private function countForeignKeys(string $table_name): int
    {
        $count = 0;
        foreach ($this->db()->getConstraints($table_name) as $constraint) {
            if ($constraint['type'] === 'FOREIGN KEY') {
                $count++;
            }
        }

        return $count;
    }

    private function db(): DataBase
    {
        if (null === $this->db) {
            $this->db = new DataBase();
        }

        return $this->db;
    }

    private function foreignKeyChildStructure(): array
    {
        return [
            'columns' => [
                'id' => ['name' => 'id', 'type' => 'serial', 'null' => 'NO', 'default' => null, 'rename' => ''],
                'idparent' => ['name' => 'idparent', 'type' => 'integer', 'null' => 'YES', 'default' => '', 'rename' => ''],
            ],
            'constraints' => [
                'test_fk_child_pkey' => ['name' => 'test_fk_child_pkey', 'constraint' => 'PRIMARY KEY (id)'],
                'ca_test_fk_child_parent' => [
                    'name' => 'ca_test_fk_child_parent',
                    'constraint' => 'FOREIGN KEY (idparent) REFERENCES test_fk_parent (id) ON DELETE CASCADE ON UPDATE CASCADE',
                ],
            ],
            'indexes' => [],
        ];
    }

    private function foreignKeyParentStructure(): array
    {
        return [
            'columns' => [
                'id' => ['name' => 'id', 'type' => 'serial', 'null' => 'NO', 'default' => null, 'rename' => ''],
            ],
            'constraints' => [
                'test_fk_parent_pkey' => ['name' => 'test_fk_parent_pkey', 'constraint' => 'PRIMARY KEY (id)'],
            ],
            'indexes' => [],
        ];
    }

    private function savedTables(): array
    {
        $file = Tools::folder('MyFiles', DbUpdater::FILE_NAME);
        if (false === file_exists($file)) {
            return [];
        }

        return json_decode(file_get_contents($file), true) ?? [];
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
