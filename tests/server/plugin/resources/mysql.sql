-- #! mysql
-- #{ test
-- #  { init
CREATE TABLE IF NOT EXISTS named_rows (
    k VARCHAR(32) NOT NULL PRIMARY KEY,
    v INT NOT NULL
);
-- #  }
-- #  { put
-- #    :k string
-- #    :v int
INSERT INTO named_rows (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v);
-- #  }
-- #  { get
-- #    :k string
SELECT v FROM named_rows WHERE k = :k;
-- #  }
-- #}
