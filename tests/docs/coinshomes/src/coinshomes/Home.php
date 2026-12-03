<?php

declare(strict_types=1);

namespace coinshomes;

use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\UniqueIndex;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

/** Many rows per player: the id is a number that the database makes up, a player owns the homes with their uuid. */
#[TableName("homes")]
final class Home extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    // one unique index over both columns: a player cannot have two homes with the same name, and the index also
    // serves "all homes of this owner" because owner is its first column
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
