<?php

declare(strict_types=1);

namespace migrated;

use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;

/** The same three operations as NamedHomes, written with an entity: no SQL files, no row arrays. */
final class EntityHomes{
    public function __construct(private readonly Database $db){
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function init() : Generator{
        yield from $this->db->entities(MigratedHome::class)->createTable();
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function set(string $owner, string $name, string $world, float $x, float $y, float $z) : Generator{
        $repo = $this->db->entities(MigratedHome::class);
        $home = yield from $repo->findOrCreate(["owner" => $owner, "name" => $name]); // found, or new and queued
        $home->world = $world;
        $home->x = $x;
        $home->y = $y;
        $home->z = $z;
        yield from $repo->save($home); // wait until it is written, like the callback of executeChange()
    }

    /**
     * @return Generator<mixed, mixed, mixed, MigratedHome|null>
     * @throws DatabaseException
     */
    public function get(string $owner, string $name) : Generator{
        return yield from $this->db->entities(MigratedHome::class)->findOneBy(["owner" => $owner, "name" => $name]);
    }
}
