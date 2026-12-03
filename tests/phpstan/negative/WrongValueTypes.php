<?php

declare(strict_types=1);

namespace kim\present\libdb\tests\phpstan\negative;

use kim\present\libdb\Database;
use kim\present\libdb\tests\dsl\Users;

/** Every marked line must be rejected by PHPStan: see PhpstanTypesTest. */
final class WrongValueTypes{
    public function check(Database $db, Users $u) : void{
        $db->insert($u)->set($u->name, 5); // error
        $db->update($u)->set($u->coins, "abc"); // error
        $db->upsert($u, $u->name)->set($u->coins, 1.5)->update($u->coins, true); // two errors
        $db->select($u)->where($u->coins->gt("abc")); // error
        $db->insert($u)->set($u->name, "ok")->set($u->coins, 3)->set($u->nick, null); // fine
    }
}
