# SQLite and MySQL differences

**What you will learn:** where the two databases behave differently, so that a test that passes on SQLite does not
surprise you on MySQL. libdb hides the syntax (`AUTOINCREMENT` or `AUTO_INCREMENT`, quoting, `upsert()`), but it cannot
make the engines equal. Test on MySQL before you release, see [Compatibility](compatibility.md) for the tested versions.

Every row below was checked against the dialect code in `src/kim/present/libdb/dialect` and `schema/type`.

| Topic | SQLite | MySQL | What to do |
|-------|--------|-------|------------|
| **String length** (`#[Varchar(n)]`, `varchar()`) | The column is `TEXT`: `n` is **not enforced**, a 10 000 character value is stored | `VARCHAR(n)`: a longer value is an error in strict mode (the default of MySQL 8), see [strict mode](mysql.md#strict-mode-and-key-length) | Check lengths in your code, or test with a long value on MySQL. Counted in characters on MySQL |
| **Integer width** | `int` and `#[Long]` are both `INTEGER`, 64 bit | `int` is `INT` (32 bit, up to 2 147 483 647), `#[Long]` and `long()` are `BIGINT` | Use `#[Long]` for anything that can pass 2.1 billion (timestamps in ms, big counters). An out-of-range value is an error on MySQL in strict mode |
| **Floats** | `REAL` (64 bit) for every float | an entity `float` is `DOUBLE`; a DSL `float()` column is `FLOAT` (32 bit, about 7 digits), `double()` is `DOUBLE` | Use `double()` in table classes unless you want single precision |
| **Booleans** | `INTEGER` holding 0 and 1 | `TINYINT(1)` holding 0 and 1 | Nothing: libdb converts to `bool` on read. In raw SQL compare with `1` and `0` |
| **JSON** | `TEXT`: the text you stored comes back as it was, and libdb does not validate raw writes | `JSON` type: the server validates it and **normalizes** it (object keys are re-ordered, spaces dropped, a repeated key keeps one value) | Do not depend on key order in an array property. Raw SQL that writes invalid JSON fails only on MySQL |
| **Text collation** | `BINARY` (case-sensitive); `#[CaseInsensitive]` is `NOCASE`, which folds ASCII letters only | `utf8mb4_bin`; `#[CaseInsensitive]` is `utf8mb4_unicode_ci`, which also folds accents (`e` equals `é`) | See [Text and collation](schema.md#text-and-collation). A table that already exists keeps its collation |
| **`LIKE`** | ignores the case of ASCII letters **whatever the column's collation**; non-ASCII letters are compared exactly | follows the collation of the column, so it is case-sensitive on a default libdb column | Escape user text with `Op::escapeLike()`. Lower-case both sides if you need the same result on both |
| **Upsert** (`upsert()`) | `INSERT ... ON CONFLICT (keys) DO UPDATE SET ...`; with nothing to update, `DO NOTHING`. Only a conflict on the named keys is handled | `INSERT ... ON DUPLICATE KEY UPDATE ...` with `VALUES(col)`: a conflict on **any** unique index is handled, the keys you name are not sent. With nothing to update libdb assigns the first key to itself | Give the table one unique key to be safe. `VALUES()` is deprecated since 8.0.20, see [MySQL versions](mysql.md#server-versions-80-84-9x-and-mariadb) |
| **`orIgnore()`** | `INSERT OR IGNORE` | `INSERT IGNORE`, which also turns some other errors into warnings | Prefer `upsert()` when you only want to skip duplicates |
| **Generated ids** | `INTEGER PRIMARY KEY AUTOINCREMENT`: ids grow and are not reused | `AUTO_INCREMENT`: a **rolled-back or failed INSERT, an ignored duplicate or an upsert that updates uses up ids**, so ids have gaps. Rows of a multi-row insert are not guaranteed to be consecutive | Never rely on ids being gap-free or consecutive. libdb sends each new row that needs an id as its own statement on MySQL ([Entities](entities.md#auto-increment-ids-of-queued-rows)) |
| **Foreign keys** | libdb turns on `PRAGMA foreign_keys` for each connection, so they are enforced. A table may reference a table that does not exist yet; the INSERT fails later | enforced by InnoDB (libdb creates `ENGINE=InnoDB`). `CREATE TABLE` fails if the referenced table does not exist | Create the referenced table first (`createMissing()` takes the tables in the order you list them) |
| **DDL in a transaction** | `CREATE` and `ALTER` are part of the transaction: a failed `migrate()` step is rolled back whole | every DDL statement **commits implicitly**: a failed step keeps its DDL and runs again at the next start | One DDL statement per `migrate()` step and steps that can run twice, see [Migrations](schema.md#migrations) |
| **Locking** | `BEGIN IMMEDIATE`: one writer at a time, the others wait up to 5 s ("database is locked"). `forUpdate()` adds nothing | `BEGIN`: row locks, deadlocks (1213) and lock waits (1205) are possible. `forUpdate()` adds `FOR UPDATE` | See [Transactions](transactions.md) and [lock waits](mysql.md) |
| **`IN` lists** (`inList()`, `IN :names`) | at most 32 766 values in one statement | at most 65 535 placeholders in one statement (prepared statements) | Split lists beyond a few thousand values. An empty list is a constant false (`NOT IN` true) in the DSL |
| **Index and identifier length** | no limit, but libdb uses the same generated names | 64 characters; a generated `idx_` or `uq_` name that is longer is cut to 55 characters, `_` and 8 hex digits of its SHA-1 on **both** databases. An indexed `VARCHAR` may be at most 768 characters (3072 bytes per key) | Name indexes yourself in a migration with the same rule, see [Names of indexes](schema.md#names-of-indexes) and [key length](mysql.md#strict-mode-and-key-length) |
| **Empty insert** | `INSERT INTO t DEFAULT VALUES` | `INSERT INTO t () VALUES ()` | Nothing: libdb writes the right form |
| **Table checks** | `PRAGMA table_info` | `information_schema.COLUMNS` (needs a privilege on the table, see [the account](mysql.md#a-least-privilege-account)) | Nothing |

## Next

- Table classes, the start-up check and migrations: [Schema](schema.md)
- What MySQL needs from the server and the account: [Operating on MySQL and SQLite](mysql.md)
- Which versions are tested: [Compatibility](compatibility.md)
