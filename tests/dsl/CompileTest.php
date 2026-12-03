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

namespace kim\present\libdb\tests\dsl;

use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\dialect\MysqlDialect;
use kim\present\libdb\dialect\SqliteDialect;
use kim\present\libdb\expr\Op;
use kim\present\libdb\QueryMode;
use PHPUnit\Framework\TestCase;

final class CompileTest extends TestCase{
    private Users $users;
    private Posts $posts;

    protected function setUp() : void{
        $this->users = new Users();
        $this->posts = new Posts($this->users);
    }

    private function sqlite() : TestRunner{
        return new TestRunner(new SqliteDialect());
    }

    private function mysql() : TestRunner{
        return new TestRunner(new MysqlDialect());
    }

    public function testCreateTableSqlite() : void{
        $dialect = new SqliteDialect();
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS "users" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" TEXT NOT NULL UNIQUE, '
            . '"coins" INTEGER NOT NULL DEFAULT 0, "nick" TEXT, "active" INTEGER NOT NULL DEFAULT 1, '
            . '"rank" TEXT NOT NULL DEFAULT \'member\', "data" TEXT)',
            'CREATE INDEX IF NOT EXISTS "idx_users_coins" ON "users" ("coins")'
        ], $dialect->compileCreateTable($this->users));
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS "posts" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "user_id" INTEGER NOT NULL, '
            . '"title" TEXT NOT NULL, FOREIGN KEY ("user_id") REFERENCES "users" ("id") ON DELETE CASCADE)',
            'CREATE UNIQUE INDEX IF NOT EXISTS "uq_posts_user_id_title" ON "posts" ("user_id", "title")'
        ], $dialect->compileCreateTable($this->posts));
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS "scores" ("player" TEXT NOT NULL, "game" TEXT NOT NULL, '
            . '"score" INTEGER NOT NULL DEFAULT 0, PRIMARY KEY ("player", "game"))'
        ], $dialect->compileCreateTable(new Scores()));
    }

    public function testLongIndexNamesFitTheMysqlLimitAndStayDistinct() : void{
        $table = new class() extends \kim\present\libdb\schema\Table{
            public function __construct(){
                parent::__construct("player_inventory_snapshot_history");
                $first = $this->integer("last_modified_timestamp_in_seconds");
                $second = $this->integer("last_modified_timestamp_in_milliseconds");
                $short = $this->integer("slot");
                $this->index($first);
                $this->index($second);
                $this->uniqueIndex($short);
            }
        };
        $names = array_map(static fn($index) => $index->name, $table->getIndexes());
        foreach($names as $name){
            self::assertLessThanOrEqual(64, strlen($name));
        }
        self::assertCount(3, array_unique($names));
        // a name that fits is kept as it is; a longer one keeps its start and ends with the hash of the whole name
        self::assertSame("uq_player_inventory_snapshot_history_slot", $names[2]);
        $long = "idx_player_inventory_snapshot_history_last_modified_timestamp_in_seconds";
        self::assertSame(substr($long, 0, 55) . "_" . substr(sha1($long), 0, 8), $names[0]);
        self::assertSame(64, strlen($names[0]));
        // the worked example of docs/stability.md
        self::assertSame("idx_player_inventory_snapshot_history_last_modified_tim_fe7a3822", $names[0]);
    }

    public function testCreateTableMysql() : void{
        $dialect = new MysqlDialect();
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS `users` (`id` INT NOT NULL AUTO_INCREMENT, `name` VARCHAR(32) COLLATE utf8mb4_bin NOT NULL UNIQUE, '
            . '`coins` INT NOT NULL DEFAULT 0, `nick` VARCHAR(32) COLLATE utf8mb4_bin, `active` TINYINT(1) NOT NULL DEFAULT 1, '
            . '`rank` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL DEFAULT \'member\', `data` JSON, PRIMARY KEY (`id`), '
            . 'INDEX `idx_users_coins` (`coins`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        ], $dialect->compileCreateTable($this->users));
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS `posts` (`id` BIGINT NOT NULL AUTO_INCREMENT, `user_id` INT NOT NULL, '
            . '`title` VARCHAR(100) COLLATE utf8mb4_bin NOT NULL, PRIMARY KEY (`id`), UNIQUE INDEX `uq_posts_user_id_title` (`user_id`, `title`), '
            . 'FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        ], $dialect->compileCreateTable($this->posts));
    }

    /** Calls a method the way a script or a config-driven caller would, so that PHPStan cannot check the arguments. */
    private static function dynamic(object $object, string $method, mixed ...$arguments) : mixed{
        $callable = [$object, $method];
        return is_callable($callable) ? $callable(...$arguments) : throw new \LogicException($method . " is not callable");
    }

    public function testAValueOfTheWrongTypeNamesTheColumn() : void{
        $u = $this->users;
        $db = $this->sqlite();
        $cases = [
            [fn() => self::dynamic($db->update($u), "set", $u->coins, "abc"), "users.coins expects int, string given"],
            [fn() => self::dynamic($db->insert($u), "set", $u->name, 5), "users.name expects string, int given"],
            [fn() => self::dynamic($db->upsert($u, $u->name), "update", $u->coins, 1.5), "users.coins expects int, float given"],
            [fn() => self::dynamic($db->insert($u), "set", $u->active, 1), "users.active expects bool, int given"],
            [fn() => self::dynamic($db->insert($u), "set", $u->data, "x"), "users.data expects array|null, string given"],
            [fn() => self::dynamic($db->insert($u), "set", $u->rank, "admin"), "users.rank expects " . Rank::class . ", string given"],
            [fn() => self::dynamic($u->coins, "gt", "abc"), "users.coins expects int, string given"],
            [fn() => self::dynamic($u->coins, "inList", [1, "2"]), "users.coins expects int, string given"],
            [fn() => self::dynamic($u->coins, "between", 1, "9"), "users.coins expects int, string given"],
            [fn() => self::dynamic($u->coins, "plus", "9"), "users.coins expects int, string given"],
            [fn() => self::dynamic($u->coins, "default", "9"), "users.coins expects int, string given"],
        ];
        foreach($cases as [$action, $message]){
            try{
                $action();
                self::fail("expected a rejection: " . $message);
            }catch(\InvalidArgumentException $e){
                self::assertSame($message, $e->getMessage());
            }
        }
        // the right types still work, also NULL for a nullable column
        $db->insert($u)->set($u->nick, null)->set($u->data, ["a" => 1])->set($u->active, false)->compile();
        $db->update($u)->set($u->coins, $u->coins->plus(1))->all()->compile();
    }

    public function testCaseInsensitiveColumnsAndTheCaseSensitiveDefault() : void{
        $table = new class extends \kim\present\libdb\schema\Table{
            public function __construct(){
                parent::__construct("t");
                $this->varchar("exact", 16);
                $this->varchar("loose", 16)->caseInsensitive();
                $this->varchar("loose_null", 16)->caseInsensitive()->nullable();
                $this->text("note")->caseInsensitive();
                $this->integer("n")->caseInsensitive();
                $this->blob("raw");
            }
        };
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS "t" ("exact" TEXT NOT NULL, "loose" TEXT COLLATE NOCASE NOT NULL, '
            . '"loose_null" TEXT COLLATE NOCASE, "note" TEXT COLLATE NOCASE NOT NULL, "n" INTEGER NOT NULL, '
            . '"raw" BLOB NOT NULL)'
        ], (new SqliteDialect())->compileCreateTable($table));
        self::assertSame([
            'CREATE TABLE IF NOT EXISTS `t` (`exact` VARCHAR(16) COLLATE utf8mb4_bin NOT NULL, '
            . '`loose` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL, `loose_null` VARCHAR(16) COLLATE utf8mb4_unicode_ci, '
            . '`note` TEXT COLLATE utf8mb4_unicode_ci NOT NULL, `n` INT NOT NULL, `raw` LONGBLOB NOT NULL) '
            . 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        ], (new MysqlDialect())->compileCreateTable($table));
    }

    public function testMysqlRejectsDefaultOnTextColumn() : void{
        $table = new class extends \kim\present\libdb\schema\Table{
            public function __construct(){
                parent::__construct("t");
                $this->text("body")->default("x");
            }
        };
        $this->expectException(\LogicException::class);
        (new MysqlDialect())->compileCreateTable($table);
    }

    public function testNullableKeepsPositionAndAcceptsNull() : void{
        self::assertSame(["id", "name", "coins", "nick", "active", "rank", "data"], array_map(
            static fn(\kim\present\libdb\schema\Column $column) : string => $column->getName(),
            $this->users->getColumns()
        ));
        self::assertSame($this->users->nick, $this->users->getColumns()[3]);
        self::assertTrue($this->users->nick->getType()->isNullable());
        self::assertNull($this->users->nick->getType()->toDatabase(null));
    }

    public function testSelectSqlite() : void{
        $u = $this->users;
        $query = $this->sqlite()->select($u)
            ->where($u->coins->gt(5))
            ->where($u->name->eq("a"))
            ->orderBy($u->coins->desc(), $u->name)
            ->limit(10, 5)
            ->compile();
        self::assertSame(
            'SELECT "users"."id" AS c0, "users"."name" AS c1, "users"."coins" AS c2, "users"."nick" AS c3, '
            . '"users"."active" AS c4, "users"."rank" AS c5, "users"."data" AS c6 FROM "users" '
            . 'WHERE (("users"."coins" > ?) AND ("users"."name" = ?)) '
            . 'ORDER BY "users"."coins" DESC, "users"."name" ASC LIMIT 10 OFFSET 5',
            $query->sql
        );
        self::assertSame([5, "a"], $query->params);
        self::assertSame(QueryMode::SELECT, $query->mode);
    }

    public function testSelectTypedValuesAreConverted() : void{
        $u = $this->users;
        $query = $this->mysql()->select($u, $u->id)
            ->where(Op::and($u->rank->eq(Rank::ADMIN), $u->active->eq(true), $u->nick->isNull()))
            ->compile();
        self::assertSame(
            'SELECT `users`.`id` AS c0 FROM `users` '
            . 'WHERE ((`users`.`rank` = ?) AND (`users`.`active` = ?) AND (`users`.`nick` IS NULL))',
            $query->sql
        );
        self::assertSame(["admin", 1], $query->params);
    }

    public function testAggregateAndLock() : void{
        $u = $this->users;
        $select = static fn(TestRunner $runner) => $runner->select($u, $u->name, $u->coins->sum())
            ->groupBy($u->name)->having($u->coins->sum()->gt(3))->forUpdate()->compile();
        self::assertSame(
            'SELECT "users"."name" AS c0, SUM("users"."coins") AS c1 FROM "users" GROUP BY "users"."name" '
            . 'HAVING (SUM("users"."coins") > ?)',
            $select($this->sqlite())->sql
        );
        self::assertSame(
            'SELECT `users`.`name` AS c0, SUM(`users`.`coins`) AS c1 FROM `users` GROUP BY `users`.`name` '
            . 'HAVING (SUM(`users`.`coins`) > ?) FOR UPDATE',
            $select($this->mysql())->sql
        );
    }

    public function testInListBetweenAndEmptyList() : void{
        $u = $this->users;
        $query = $this->sqlite()->select($u, $u->id)->where(Op::or(
            $u->id->inList([1, 2]),
            $u->id->notInList([]),
            $u->coins->between(1, 3)
        ))->compile();
        self::assertSame(
            'SELECT "users"."id" AS c0 FROM "users" WHERE (("users"."id" IN (?, ?)) OR (1 = 1) OR ("users"."coins" BETWEEN ? AND ?))',
            $query->sql
        );
        self::assertSame([1, 2, 1, 3], $query->params);
        self::assertSame(
            'SELECT "users"."id" AS c0 FROM "users" WHERE (1 = 0)',
            $this->sqlite()->select($u, $u->id)->where($u->id->inList([]))->compile()->sql
        );
    }

    public function testJoin() : void{
        $query = $this->sqlite()->select($this->users, $this->users->name, $this->posts->title)
            ->innerJoin($this->posts, $this->posts->userId->eq($this->users->id))
            ->leftJoin($this->users, Op::raw("1 = 1"))
            ->compile();
        self::assertSame(
            'SELECT "users"."name" AS c0, "posts"."title" AS c1 FROM "users" '
            . 'INNER JOIN "posts" ON ("posts"."user_id" = "users"."id") LEFT JOIN "users" ON 1 = 1',
            $query->sql
        );
    }

    public function testInsertAndOrIgnore() : void{
        $u = $this->users;
        $sqlite = $this->sqlite()->insert($u)->set($u->name, "x")->set($u->data, ["a" => 1])->orIgnore()->compile();
        self::assertSame('INSERT OR IGNORE INTO "users" ("name", "data") VALUES (?, ?)', $sqlite->sql);
        self::assertSame(["x", '{"a":1}'], $sqlite->params);
        self::assertSame(QueryMode::INSERT, $sqlite->mode);
        self::assertSame(
            'INSERT IGNORE INTO `users` (`name`) VALUES (?)',
            $this->mysql()->insert($u)->set($u->name, "x")->orIgnore()->compile()->sql
        );
        self::assertSame('INSERT INTO `users` () VALUES ()', $this->mysql()->insert($u)->compile()->sql);
    }

    public function testUpsert() : void{
        $u = $this->users;
        $build = static fn(TestRunner $runner) => $runner->upsert($u, $u->name)
            ->set($u->name, "x")->set($u->coins, 5)->set($u->nick, "n")->update($u->coins, $u->coins->plus(Op::excluded($u->coins)))
            ->compile();
        $sqlite = $build($this->sqlite());
        self::assertSame(
            'INSERT INTO "users" ("name", "coins", "nick") VALUES (?, ?, ?) ON CONFLICT("name") DO UPDATE SET '
            . '"coins" = ("users"."coins" + excluded."coins"), "nick" = excluded."nick"',
            $sqlite->sql
        );
        self::assertSame(["x", 5, "n"], $sqlite->params);
        self::assertSame(QueryMode::CHANGE, $sqlite->mode);
        self::assertSame(
            'INSERT INTO `users` (`name`, `coins`, `nick`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE '
            . '`coins` = (`users`.`coins` + VALUES(`coins`)), `nick` = VALUES(`nick`)',
            $build($this->mysql())->sql
        );
    }

    public function testUpdateAndDeleteGuards() : void{
        $u = $this->users;
        $update = $this->sqlite()->update($u)->set($u->coins, $u->coins->plus(1))->where($u->id->eq(1))->compile();
        self::assertSame('UPDATE "users" SET "coins" = ("users"."coins" + ?) WHERE ("users"."id" = ?)', $update->sql);
        self::assertSame([1, 1], $update->params);
        self::assertSame('DELETE FROM "users"', $this->sqlite()->delete($u)->all()->compile()->sql);
        try{
            $this->sqlite()->delete($u)->compile();
            self::fail("Expected a LogicException");
        }catch(\LogicException){
        }
        $this->expectException(\LogicException::class);
        $this->sqlite()->update($u)->set($u->coins, 0)->compile();
    }

    public function testBatchInsertChunksAndChecksColumns() : void{
        $u = $this->users;
        $items = range(1, 1200);
        $queries = $this->sqlite()->batchInsert($u, $items, static function(\kim\present\libdb\query\InsertRow $row, int $item) use ($u) : void{
            $row->set($u->name, "p" . $item)->set($u->coins, $item);
        })->orIgnore()->compile();
        self::assertCount(3, $queries);
        self::assertCount(1000, $queries[0]->params);
        self::assertCount(400, $queries[2]->params);
        self::assertStringStartsWith('INSERT OR IGNORE INTO "users" ("name", "coins") VALUES (?, ?), (?, ?)', $queries[0]->sql);

        $this->expectException(\InvalidArgumentException::class);
        $this->sqlite()->batchInsert($u, [1, 2], static function(\kim\present\libdb\query\InsertRow $row, int $item) use ($u) : void{
            $row->set($u->name, "p");
            if($item === 1){
                $row->set($u->coins, 1);
            }
        })->compile();
    }
}
