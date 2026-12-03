<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\libdb\tests;

use kim\present\libdb\dialect\MysqlDialect;
use kim\present\libdb\dialect\SqliteDialect;
use kim\present\libdb\entity\EntityMetadata;
use kim\present\libdb\entity\EntityStatements;
use kim\present\libdb\query\InsertRow;
use kim\present\libdb\tests\dsl\Rank;
use kim\present\libdb\tests\dsl\Sync;
use kim\present\libdb\tests\dsl\TestRunner;
use kim\present\libdb\tests\dsl\User;
use kim\present\libdb\tests\dsl\Users;
use PHPUnit\Framework\TestCase;
use SQLite3;

/**
 * The statements that libdb builds stay below the parameter limit of the database: 999 on SQLite before 3.32, 32766
 * from 3.32, 65535 on MySQL. The old limit is simulated by giving the dialect a limit, because the SQLite of the test
 * machine is newer.
 */
final class ParamLimitTest extends TestCase{
    public function testTheLimitFollowsTheVersionOfSqlite() : void{
        self::assertSame(999, SqliteDialect::maxParamsOfVersion(3024000));
        self::assertSame(999, SqliteDialect::maxParamsOfVersion(3031001));
        self::assertSame(32766, SqliteDialect::maxParamsOfVersion(3032000));
        self::assertSame(32766, SqliteDialect::maxParamsOfVersion(3045001));
        self::assertSame(SqliteDialect::maxParamsOfVersion(SQLite3::version()["versionNumber"]), (new SqliteDialect())->getMaxParams());
        self::assertSame(999, (new SqliteDialect(999))->getMaxParams());
        self::assertSame(65535, (new MysqlDialect())->getMaxParams());
    }

    public function testStatementsOfLibdbBindAtMost30000ParametersAndNeverMoreThanTheLimit() : void{
        self::assertSame(30000, (new SqliteDialect(32766))->getBatchParams());
        self::assertSame(30000, (new MysqlDialect())->getBatchParams());
        self::assertSame(999, (new SqliteDialect(999))->getBatchParams());
        self::assertSame(100, (new SqliteDialect(100))->getBatchParams());
    }

    public function testABatchInsertIsSplitBelowTheOldSqliteLimit() : void{
        $users = new Users();
        $sqlite = new SQLite3(":memory:");
        $runner = new TestRunner(new SqliteDialect(999), $sqlite);
        foreach((new SqliteDialect(999))->compileCreateTable($users) as $sql){
            $sqlite->exec($sql);
        }
        $queries = $runner->batchInsert($users, range(1, 1200), static function(InsertRow $row, int $i) use ($users) : void{
            $row->set($users->name, "p" . $i)->set($users->coins, $i);
        })->compile();
        // 999 / 2 columns = 499 rows per statement
        self::assertCount(3, $queries);
        self::assertCount(998, $queries[0]->params);
        self::assertCount(998, $queries[1]->params);
        self::assertCount(404, $queries[2]->params);
        foreach($queries as $query){
            self::assertLessThanOrEqual(999, count($query->params));
        }
        self::assertSame(1200, Sync::run($runner->batchInsert($users, range(1, 1200), static function(InsertRow $row, int $i) use ($users) : void{
            $row->set($users->name, "p" . $i)->set($users->coins, $i);
        })->execute()));
        // five columns leave 199 rows per statement
        $wide = (new TestRunner(new SqliteDialect(999)))->batchInsert($users, range(1, 250), static function(InsertRow $row, int $i) use ($users) : void{
            $row->set($users->name, "p" . $i)->set($users->coins, $i)->set($users->nick, "n")->set($users->active, true)->set($users->rank, Rank::MEMBER);
        })->compile();
        foreach($wide as $query){
            self::assertLessThanOrEqual(999, count($query->params));
        }
        self::assertCount(2, $wide);
    }

    public function testTheBatchInsertOfANewerSqliteStillUsesTheFullChunk() : void{
        $users = new Users();
        $queries = (new TestRunner(new SqliteDialect(32766)))->batchInsert($users, range(1, 1200), static function(InsertRow $row, int $i) use ($users) : void{
            $row->set($users->name, "p" . $i)->set($users->coins, $i);
        })->compile();
        self::assertCount(3, $queries);
        self::assertCount(1000, $queries[0]->params);
    }

    public function testTheEntityBatchesRespectTheLimit() : void{
        $meta = EntityMetadata::of(User::class);
        $names = ["name", "coins", "nick", "active", "rank"];
        $rows = [];
        for($i = 0; $i < 400; ++$i){
            $rows[] = ["name" => "p" . $i, "coins" => $i, "nick" => null, "active" => true, "rank" => Rank::MEMBER];
        }

        $old = new EntityStatements($meta, new TestRunner(new SqliteDialect(999)));
        $statements = $old->insertMany($names, $rows);
        // 999 / 5 columns = 199 rows
        self::assertCount(3, $statements);
        $total = 0;
        foreach($statements as [$query, $count]){
            self::assertLessThanOrEqual(999, count($query->params));
            $total += $count;
        }
        self::assertSame(400, $total);
        self::assertSame(199, $statements[0][1]);

        $new = new EntityStatements($meta, new TestRunner(new SqliteDialect(32766)));
        self::assertCount(1, $new->insertMany($names, $rows));

        // a grouped UPDATE binds two values per changed column and entity, plus the id
        self::assertSame(200, $new->updateGroupSize(3));
        self::assertSame(142, $old->updateGroupSize(3)); // 999 / 7
        self::assertSame(1, (new EntityStatements($meta, new TestRunner(new SqliteDialect(5))))->updateGroupSize(3));
        // the lookup of several ids binds one value per id
        self::assertSame(30000, $new->lookupSize());
        self::assertSame(999, $old->lookupSize());
    }
}
