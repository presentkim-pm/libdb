<?php

declare(strict_types=1);

namespace migrated;

use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\UniqueIndex;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

/** The homes as an entity. An entity needs a single id, so the (owner, name) key of the old table becomes a unique index. */
#[TableName("player_homes")]
final class MigratedHome extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(36), UniqueIndex("owner_name")]
    public string $owner;
    #[Varchar(32), UniqueIndex("owner_name")]
    public string $name;
    #[Varchar(64)]
    public string $world = "world";
    public float $x = 0.0;
    public float $y = 0.0;
    public float $z = 0.0;
}
