-- #! sqlite
-- #{ test
-- #  { init
CREATE TABLE IF NOT EXISTS named_rows (
    k TEXT NOT NULL PRIMARY KEY,
    v INTEGER NOT NULL
);
-- #  }
-- #  { put
-- #    :k string
-- #    :v int
INSERT OR REPLACE INTO named_rows (k, v) VALUES (:k, :v);
-- #  }
-- #  { get
-- #    :k string
SELECT v FROM named_rows WHERE k = :k;
-- #  }
-- #}
