<?php

declare(strict_types=1);

namespace migrated;

use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseException;

/** The homes of the old plugin, kept as SQL files: the libasynql queries now run through `named()`. */
final class NamedHomes{
    public function __construct(private readonly Database $db){
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function init() : Generator{
        yield from $this->db->namedBatch("homes.init");
    }

    /**
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseException
     */
    public function set(string $owner, string $name, string $world, float $x, float $y, float $z) : Generator{
        yield from $this->db->named("homes.set", [
            "owner" => $owner, "name" => $name, "world" => $world, "x" => $x, "y" => $y, "z" => $z
        ])->execute();
    }

    /**
     * @return Generator<mixed, mixed, mixed, array{world: string, x: float, y: float, z: float}|null>
     * @throws DatabaseException
     */
    public function get(string $owner, string $name) : Generator{
        $rows = yield from $this->db->named("homes.get", ["owner" => $owner, "name" => $name])->fetchAll();
        if($rows === []){
            return null;
        }
        // a row is a map of column name to the value as the driver returned it: convert it yourself
        $row = $rows[0];
        return ["world" => (string) $row["world"], "x" => (float) $row["x"], "y" => (float) $row["y"], "z" => (float) $row["z"]];
    }
}
