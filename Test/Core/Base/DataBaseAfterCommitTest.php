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

namespace FacturaScripts\Test\Core\Base;

use Exception;
use FacturaScripts\Core\Base\DataBase;
use FacturaScripts\Core\Base\MiniLog;
use FacturaScripts\Core\Tools;
use FacturaScripts\Test\Traits\LogErrorsTrait;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Contrato de DataBase::afterCommit(): lo pendiente solo se ejecuta si la transacción se confirma.
 */
final class DataBaseAfterCommitTest extends TestCase
{
    use LogErrorsTrait;

    /** @var DataBase */
    private $db;

    /** @var int */
    private $runs = 0;

    public function testAbortedTransactionDoesNotRunTasks(): void
    {
        $this->db->beginTransaction();
        $this->register();
        $this->assertFalse($this->db->exec('SELECT * FROM missing_table_for_test;'));
        $this->db->commit();

        // en PostgreSQL el COMMIT responde bien pero deshace; en MySQL y MariaDB la transacción se confirma
        $this->assertSame(Tools::config('db_type') === 'postgresql' ? 0 : 1, $this->runs);
    }

    public function testCloseDiscardsTasks(): void
    {
        $this->db->beginTransaction();
        $this->register();
        $this->assertTrue($this->db->close());

        $this->assertTrue($this->db->connect());
        $this->db->commit();
        $this->assertSame(0, $this->runs);
    }

    public function testCommitAfterATransactionEndedElsewhereDiscardsTasks(): void
    {
        $this->db->beginTransaction();
        $this->register();

        // la transacción se deshace sin pasar por rollback(), y después se llama a commit()
        $property = new ReflectionProperty(DataBase::class, 'link');
        $property->setAccessible(true);
        $this->db->getEngine()->rollback($property->getValue());

        $this->db->commit();
        $this->assertSame(0, $this->runs);
    }

    public function testCommitRunsTasksOnce(): void
    {
        $this->db->beginTransaction();
        $this->register();
        $this->assertSame(0, $this->runs);

        $this->assertTrue($this->db->commit());
        $this->assertSame(1, $this->runs);

        $this->db->beginTransaction();
        $this->db->commit();
        $this->assertSame(1, $this->runs);
    }

    public function testFailedCommitDoesNotRunTasks(): void
    {
        $this->db->beginTransaction();
        $this->register();

        // sustituimos el motor por uno cuyo COMMIT falla
        $property = new ReflectionProperty(DataBase::class, 'engine');
        $property->setAccessible(true);
        $engine = $property->getValue();
        $broken = $this->createPartialMock(get_class($engine), ['commit', 'inTransaction', 'isAborted']);
        $broken->method('commit')->willReturn(false);
        $broken->method('inTransaction')->willReturn(true);
        $property->setValue(null, $broken);

        try {
            $this->assertFalse($this->db->commit());
        } finally {
            $property->setValue(null, $engine);
        }

        $this->db->commit();
        $this->assertSame(0, $this->runs);
    }

    public function testInnerBeginJoinsTheOpenTransaction(): void
    {
        $this->db->beginTransaction();
        $this->register();
        $this->db->beginTransaction();
        $this->assertSame(0, $this->runs);

        $this->db->commit();
        $this->assertSame(1, $this->runs);
    }

    public function testRollbackDiscardsTasks(): void
    {
        $this->db->beginTransaction();
        $this->register();
        $this->db->rollback();

        // ni al confirmar otra transacción, aunque se abra directamente en el motor
        $property = new ReflectionProperty(DataBase::class, 'link');
        $property->setAccessible(true);
        $this->db->getEngine()->beginTransaction($property->getValue());
        $this->db->commit();
        $this->assertSame(0, $this->runs);
    }

    public function testTaskCanUseTheDatabase(): void
    {
        $this->db->beginTransaction();
        $this->db->afterCommit(function () {
            $this->assertFalse($this->db->inTransaction());
            $this->db->beginTransaction();
            $this->assertNotEmpty($this->db->select('SELECT 1 AS num;'));
            $this->db->commit();
            $this->runs++;
        });
        $this->register();

        $this->assertTrue($this->db->commit());
        $this->assertSame(2, $this->runs);
    }

    public function testTaskExceptionDoesNotStopTheOthers(): void
    {
        $this->db->beginTransaction();
        $this->db->afterCommit(function () {
            throw new Exception('task-failed');
        });
        $this->register();

        $this->assertTrue($this->db->commit());
        $this->assertSame(1, $this->runs);
        $this->assertContains('task-failed', array_column(MiniLog::read('', ['error']), 'original'));
    }

    public function testTasksOfATransactionEndedElsewhereAreDiscarded(): void
    {
        $this->db->beginTransaction();
        $this->register();

        // la transacción termina sin pasar por commit() ni rollback()
        $property = new ReflectionProperty(DataBase::class, 'link');
        $property->setAccessible(true);
        $this->db->getEngine()->rollback($property->getValue());

        $this->db->beginTransaction();
        $this->db->commit();
        $this->assertSame(0, $this->runs);
    }

    public function testWithoutTransactionRunsAtOnce(): void
    {
        $this->register();
        $this->assertSame(1, $this->runs);
    }

    private function register(): void
    {
        $this->db->afterCommit(function () {
            $this->runs++;
        });
    }

    protected function setUp(): void
    {
        $this->db = new DataBase();
        $this->db->connect();
        $this->runs = 0;
        MiniLog::clear();
    }

    protected function tearDown(): void
    {
        $this->logErrors();
    }
}
