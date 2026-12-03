-- #! mysql
-- #{ homes
-- #  { init
CREATE TABLE IF NOT EXISTS homes (
    owner VARCHAR(36) NOT NULL,
    name  VARCHAR(32) NOT NULL,
    world VARCHAR(64) NOT NULL,
    x     DOUBLE NOT NULL,
    y     DOUBLE NOT NULL,
    z     DOUBLE NOT NULL,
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
INSERT INTO homes (owner, name, world, x, y, z) VALUES (:owner, :name, :world, :x, :y, :z)
ON DUPLICATE KEY UPDATE world = VALUES(world), x = VALUES(x), y = VALUES(y), z = VALUES(z);
-- #  }
-- #  { get
-- #    :owner string
-- #    :name string
SELECT world, x, y, z FROM homes WHERE owner = :owner AND name = :name;
-- #  }
-- #}
