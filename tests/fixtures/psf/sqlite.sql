-- #! sqlite
-- #{ homes
-- #  { init
CREATE TABLE IF NOT EXISTS homes (
    owner   TEXT NOT NULL COLLATE NOCASE,
    name    TEXT NOT NULL COLLATE NOCASE,
    world   TEXT NOT NULL,
    x       REAL NOT NULL,
    y       REAL NOT NULL,
    z       REAL NOT NULL,
    created INTEGER NOT NULL,
    PRIMARY KEY (owner, name)
);
-- #&
CREATE INDEX IF NOT EXISTS homes_world ON homes (world);
-- #  }
-- #  { set
-- #    :owner string
-- #    :name string
-- #    :world string
-- #    :x float
-- #    :y float
-- #    :z float
INSERT OR REPLACE INTO homes (owner, name, world, x, y, z, created)
VALUES (:owner, :name, :world, :x, :y, :z, strftime('%s', 'now'));
-- #  }
-- #  { get
-- #    :owner string
-- #    :name string
SELECT name, world, x, y, z FROM homes WHERE owner = :owner AND name = :name;
-- #  }
-- #  { list
-- #    :owner string
SELECT name FROM homes WHERE owner = :owner ORDER BY name;
-- #  }
-- #  { count
-- #    :owner string
SELECT COUNT(*) AS cnt FROM homes WHERE owner = :owner;
-- #  }
-- #  { delete
-- #    :owner string
-- #    :name string
DELETE FROM homes WHERE owner = :owner AND name = :name;
-- #  }
-- #  { rename
-- #    :owner string
-- #    :old string
-- #    :new string
UPDATE homes SET name = :new WHERE owner = :owner AND name = :old;
-- #  }
-- #}
-- #{ warps
-- #  { init
CREATE TABLE IF NOT EXISTS warps (
    id    INTEGER PRIMARY KEY AUTOINCREMENT,
    name  TEXT NOT NULL UNIQUE COLLATE NOCASE,
    world TEXT NOT NULL,
    x     REAL NOT NULL,
    y     REAL NOT NULL,
    z     REAL NOT NULL,
    uses  INTEGER NOT NULL DEFAULT 0
);
-- #  }
-- #  { add
-- #    :name string
-- #    :world string
-- #    :x float
-- #    :y float
-- #    :z float
INSERT INTO warps (name, world, x, y, z) VALUES (:name, :world, :x, :y, :z);
-- #  }
-- #  { get
-- #    :name string
SELECT id, name, world, x, y, z, uses FROM warps WHERE name = :name;
-- #  }
-- #  { use
-- #    :id int
UPDATE warps SET uses = uses + 1 WHERE id = :id;
-- #  }
-- #  { top
-- #    :limit int 5
SELECT name, uses FROM warps ORDER BY uses DESC, name LIMIT :limit;
-- #  }
-- #  { by-names
-- #    :names list:string
SELECT name, uses FROM warps WHERE name IN :names ORDER BY name;
-- #  }
-- #}
