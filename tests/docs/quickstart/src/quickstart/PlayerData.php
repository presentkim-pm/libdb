<?php

declare(strict_types=1);

namespace quickstart;

use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;

#[TableName("player_data")]
final class PlayerData extends Entity{
    #[Id, Varchar(36)]
    public string $uuid;
    public int $coins = 0;
}
