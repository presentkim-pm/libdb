-- #! sqlite
-- #{ homes
-- #  { init
CREATE TABLE IF NOT EXISTS homes (
    owner TEXT NOT NULL,
    name  TEXT NOT NULL,
    world TEXT NOT NULL,
    x     REAL NOT NULL,
    y     REAL NOT NULL,
    z     REAL NOT NULL,
    PRIMARY KEY (owner, name)
);
-- #  }
-- #  { set
-- #    :owner string
-- #    :name string
-- #    :world string
-- #    :x float
-- #    :y float
-- #    :z float
INSERT OR REPLACE INTO homes (owner, name, world, x, y, z) VALUES (:owner, :name, :world, :x, :y, :z);
-- #  }
-- #  { get
-- #    :owner string
-- #    :name string
SELECT world, x, y, z FROM homes WHERE owner = :owner AND name = :name;
-- #  }
-- #}
