<?php

declare(strict_types=1);

namespace kim\present\libdb\tests\phpstan;

use kim\present\libdb\Database;
use kim\present\libdb\tests\dsl\Users;
use function PHPStan\Testing\assertType;

/** Checked by PHPStan only (never run): right types are accepted, and the results keep their types. */
final class ValueTypes{
    public function check(Database $db, Users $u) : void{
        assertType("kim\\present\\libdb\\schema\\Column<int>", $u->coins);
        assertType("kim\\present\\libdb\\expr\\Expression<bool>", $u->coins->gt(5));
        assertType("kim\\present\\libdb\\expr\\Expression<bool>", $u->coins->gt($u->id));
        $db->insert($u)->set($u->name, "ok")->set($u->coins, 3)->set($u->nick, null)->set($u->nick, "x");
        $db->update($u)->set($u->coins, $u->coins->plus(1))->set($u->active, false)->all();
        $db->upsert($u, $u->name)->set($u->name, "a")->update($u->coins, 1);
    }

    /** @return \Generator<mixed, mixed, mixed, void> */
    public function results(Database $db, Users $u) : \Generator{
        assertType("Generator<mixed, mixed, mixed, int>", $db->insert($u)->set($u->name, "a")->execute());
        assertType("Generator<mixed, mixed, mixed, int>", $db->insert($u)->set($u->name, "a")->insertId());
        assertType("Generator<mixed, mixed, mixed, float|int|string|null>", $db->raw("SELECT 1")->fetchValue());
        assertType("Generator<mixed, mixed, mixed, mixed>", $db->select($u, $u->name)->fetchValue());
        assertType("Generator<mixed, mixed, mixed, int|null>", $db->select($u, $u->coins)->fetchValue($u->coins));
        yield from [];
    }

    public function callbacks(Database $db, Users $u) : void{
        assertType("kim\\present\\libdb\\Async<list<array<string, float|int|string|null>>>", $db->async($db->raw("SELECT 1")->fetchAll()));
        assertType("kim\\present\\libdb\\Async<int>", $db->async($db->update($u)->set($u->coins, 1)->all()->execute()));
        $db->async($db->raw("SELECT 1")->fetchAll())->then(
            static function(array $rows) : void{
                assertType("list<array<string, float|int|string|null>>", $rows);
            },
            static function(\Throwable $e) : void{
            }
        );
        $db->async($db->select($u)->where($u->coins->gt(1))->fetchAll())->then(
            static function(array $rows) : void{
                assertType("list<kim\\present\\libdb\\query\\ResultRow>", $rows);
            }
        );
    }
}
