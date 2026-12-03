# Queries

**What you will learn:** how to describe a table with a `Table` class, run typed `select`, `insert`, `update`, `delete`
and `upsert` queries, build joins and aggregates, and write raw SQL (with list parameters) when the DSL is not enough.

[Entities](entities.md) cover the common case. Use the query DSL for joins, aggregates, upserts, an existing schema or
raw SQL. Both ways share the same connections, dialects and transactions, and both work on the same table. All
examples run inside a generator, for example the body of `Await::f2c()` ([Getting started](getting-started.md#await-generator-in-2-minutes)),
with `$db` being your `Database`. Inside a transaction body use the `$tx` you were given instead of `$db`.

## Define a table

A table is a class whose properties are its columns. Define it once and share the instance.

```php
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\ReferenceOption;
use kim\present\libdb\schema\Table;

final class Users extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<string> */
    public readonly Column $name;
    /** @var Column<int> */
    public readonly Column $coins;
    /** @var Column<string|null> */
    public readonly Column $nick;

    public function __construct(){
        parent::__construct("users");
        $this->id = $this->integer("id")->autoIncrement()->primaryKey();
        $this->name = $this->varchar("name", 32)->unique();
        $this->coins = $this->integer("coins")->default(0);
        $this->nick = $this->varchar("nick", 32)->nullable();
        $this->index($this->coins);
    }
}

final class Posts extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<int> */
    public readonly Column $userId;
    /** @var Column<string> */
    public readonly Column $title;

    public function __construct(Users $users){
        parent::__construct("posts");
        $this->id = $this->long("id")->autoIncrement()->primaryKey();
        $this->userId = $this->integer("user_id")->references($users->id, ReferenceOption::CASCADE);
        $this->title = $this->varchar("title", 100);
    }
}
```

(`Column<int>` is PHPDoc, not PHP syntax. It tells PHPStan which PHP type the column holds.)

- Column types: `integer`, `long` (64 bit), `float` (single precision `FLOAT` on MySQL), `double`, `bool`,
  `varchar($name, $length)`, `text`, `blob`, `json` (stored as JSON, read as an array) and `enum($name, MyEnum::class)`
  for backed enums.
- Column options: `primaryKey()`, `autoIncrement()`, `unique()`, `default($value)`, `nullable()`, `caseInsensitive()`,
  `references($column, ReferenceOption::CASCADE)`. `nullable()` returns a plain `Column`, so call it last in a chain.
- Table options: `index(...$columns)`, `uniqueIndex(...$columns)` and `primaryKey(...$columns)` for composite keys.
- `ReferenceOption` is what happens to a row when the row it points to is deleted: `CASCADE`, `SET_NULL`, `RESTRICT`
  (the default) or `NO_ACTION`. libdb turns on foreign keys on SQLite, so they are enforced there too.
- Create the tables with `createMissing()` ([Schema](schema.md)).

Values are typed with the column: `$u->coins->gt("abc")`, `->set($u->coins, "abc")` and `->set($u->name, 5)` are PHPStan
errors, because `$u->coins` is a `Column<int>`. A value of the wrong type that gets through anyway (it came from an
untyped place) throws `InvalidArgumentException` naming the column: `users.coins expects int, string given`. `Column` is
invariant in its type, so a function that takes any column declares `Column<covariant mixed>`.

## Select

```php
$u = $users;

// every column, filtered, sorted and limited
$rows = yield from $db->select($u)
    ->where($u->coins->gte(100))
    ->where($u->nick->isNotNull())   // a second where() must hold as well
    ->orderBy($u->coins->desc(), $u->name)
    ->limit(10, 20)                  // 10 rows, skipping 20
    ->fetchAll();

foreach($rows as $row){
    $name = $row->get($u->name);     // string
    $nick = $row->get($u->nick);     // string|null
}

$one    = yield from $db->select($u, $u->name)->where($u->id->eq(1))->fetchOne();      // ResultRow|null
$count  = yield from $db->select($u)->where($u->coins->gt(0))->count();                // int
$exists = yield from $db->select($u)->where($u->name->eq("Steve"))->exists();         // bool
$names  = yield from $db->select($u, $u->name)->distinct()->fetchAll();                // no duplicate rows
```

- `select($table, ...$columns)`: without columns, every column of the table.
- `ResultRow::get($expression)` returns the value converted to its PHP type. `toArray()` returns the selected *columns* by
  column name, as the database returned them (expressions that are not columns are left out).
- `fetchOne()` and `fetchValue()` run the query with `LIMIT 1`. `count()` counts the rows the query returns, after its
  `limit()` and `offset()`. `fetchValue()` takes the expression to read, or the first one.
- `forUpdate()` locks the selected rows until the end of the transaction (`FOR UPDATE` on MySQL). It does nothing on
  SQLite, where a transaction locks the whole database from its start. Use it for read-modify-write in a
  [transaction](transactions.md#read-modify-write):

```php
$row = yield from $tx->select($u, $u->coins)->where($u->name->eq("Steve"))->forUpdate()->fetchOne();
```

### Conditions

Conditions are built from the column (or any expression):

| Method | SQL |
|--------|-----|
| `eq`, `neq`, `lt`, `lte`, `gt`, `gte` | `=`, `<>`, `<`, `<=`, `>`, `>=` |
| `between($low, $high)` | `BETWEEN` |
| `inList([...])`, `notInList([...])` | `IN`, `NOT IN`. An empty list is always false (`inList`) or always true (`notInList`) |
| `isNull()`, `isNotNull()` | `IS NULL`, `IS NOT NULL` |
| `like($pattern, $escape = null)` | `LIKE`. `%` and `_` in the pattern are wildcards |
| `plus`, `minus`, `times`, `div` | arithmetic |
| `count()`, `countDistinct()`, `sum()`, `avg()`, `min()`, `max()` | aggregates |
| `asc()`, `desc()` | sort terms for `orderBy()` |

Combine with `Op::and(...)`, `Op::or(...)` and `Op::not($condition)` from `kim\present\libdb\expr\Op`. `Op::and()` of
nothing is true, `Op::or()` of nothing is false.

**User text in `LIKE`.** `%` and `_` in text that a player typed would act as wildcards. Escape it with
`Op::escapeLike()` and tell `like()` the escape character:

```php
$cond = $u->name->like(Op::escapeLike($typed) . "%", escape: "\\");  // names that start with exactly what was typed
```

Case: SQLite's `LIKE` ignores the case of ASCII letters whatever the column says, MySQL's follows the collation of the
column ([Schema](schema.md#text-and-collation)).

Other `Op` helpers: `Op::literal($value)` binds a PHP value as a parameter, `Op::countAll()` is `COUNT(*)`, and
`Op::raw("coins * ? > ?", [2, 100])` writes a fragment of SQL by hand (`?` is a placeholder for the value at the same
position). Its result is not typed: the value comes back as the database returned it.

**Long lists.** A DSL `inList()` is sent as one statement with a placeholder per value. SQLite allows 32766 values in
a statement, MySQL 65535 placeholders, so split lists beyond a few thousand values yourself.

## Insert, update, delete

```php
// insertId() returns the generated id, execute() the number of inserted rows
$id = yield from $db->insert($u)->set($u->name, "Steve")->set($u->coins, 100)->insertId();

// execute() of update() and delete() (and of every builder) returns the number of changed rows
$changed = yield from $db->update($u)
    ->set($u->coins, $u->coins->plus(50))   // coins = coins + 50, done in the database
    ->where($u->id->eq($id))
    ->execute();

yield from $db->delete($u)->where($u->coins->lt(0))->execute();
```

`update()` and `delete()` without a `where()` throw a `LogicException`, so a forgotten condition cannot wipe a table.
Say it on purpose with `->all()`. `insert()` has `->orIgnore()` too: a row that violates a unique constraint is skipped
(`INSERT OR IGNORE` on SQLite, `INSERT IGNORE` on MySQL; MySQL's version also hides other errors, such as a value that
is too long, as warnings).

## Upsert and batch insert

```php
use kim\present\libdb\expr\Op;
use kim\present\libdb\query\InsertRow;

// insert, or add to the existing row when the name is taken
yield from $db->upsert($u, $u->name)               // the column(s) that decide "taken"
    ->set($u->name, "Steve")
    ->set($u->coins, 10)
    ->update($u->coins, $u->coins->plus(Op::excluded($u->coins))) // excluded = the value that was not inserted
    ->execute();

// many rows, split into statements of at most 30000 parameters. Returns the number of inserted rows
$inserted = yield from $db->batchInsert($u, ["Alex", "Alice"], function(InsertRow $row, string $name) use ($u) : void{
    $row->set($u->name, $name);
})->orIgnore()->execute();                          // orIgnore() skips rows that already exist
```

Without `update()`, an upsert leaves the existing row as it is. Every row of a batch insert must set the same columns.
The conflict columns of an upsert need a unique index or primary key.

## Joins and aggregates

```php
$p = $posts;

$rows = yield from $db->select($u, $u->name, $p->title)
    ->innerJoin($p, $p->userId->eq($u->id))
    ->orderBy($p->title)
    ->fetchAll();
// $row->get($u->name), $row->get($p->title)

// aggregates are expressions: keep them in a variable to read them back
$postCount = $p->id->count();
$rows = yield from $db->select($u, $u->name, $postCount)
    ->leftJoin($p, $p->userId->eq($u->id))
    ->groupBy($u->name)
    ->having($postCount->gt(0))
    ->fetchAll();
echo $rows[0]->get($postCount); // int

$total = $u->coins->sum();
$sum = yield from $db->select($u, $total)->fetchValue();   // int|null, the first column of the first row, typed
$all = yield from $db->select($u, Op::countAll())->fetchValue();
```

## Raw SQL

When the DSL is not enough, write SQL yourself. Use `?` for a list of parameters or `:name` for a map, never both in one
query. Parameters are always bound, never pasted into the SQL. What is still your job (identifiers, SQL built by
concatenation): [Injection-safe queries](security.md). The same `:name` may appear several times.

```php
$rows = yield from $db->raw("SELECT name, coins FROM users WHERE coins >= :min ORDER BY coins DESC", ["min" => 100])->fetchAll();
// list<array<string, int|float|string|null>>, e.g. [["name" => "Steve", "coins" => 150]]

$row     = yield from $db->raw("SELECT * FROM users WHERE id = ?", [1])->fetchOne();               // array|null
$changed = yield from $db->raw("UPDATE users SET coins = 0 WHERE id = ?", [1])->execute();         // affected rows
$id      = yield from $db->raw("INSERT INTO users (name) VALUES (?)", ["Steve"])->insertId();      // generated id
$total   = yield from $db->raw("SELECT COUNT(*) FROM users")->fetchValue();                        // first column of the first row
yield from $db->raw("DELETE FROM users")->run();                                                  // no result needed

// a list expands to a parenthesized list of placeholders (like libasynql's `list:` variables):
// write IN :names, not IN (:names)
$rows = yield from $db->raw("SELECT * FROM users WHERE name IN :names", ["names" => ["Steve", "Alex"]])->fetchAll();
// sent as: ... WHERE name IN (?, ?)

// one SQL per dialect, picked by the connected database
$rows = yield from $db->raw([
    "sqlite" => "SELECT name FROM users WHERE name LIKE ? || '%'",
    "mysql" => "SELECT name FROM users WHERE name LIKE CONCAT(?, '%')",
], ["St"])->fetchAll();
```

- The six endings: `fetchAll()` (every row), `fetchOne()` (the first row or `null`; add a `LIMIT` yourself),
  `execute()` (the number of affected rows), `insertId()` (the generated id, `0` if no row was inserted), `fetchValue()`
  (the first column of the first row, `null` if there is no row) and `run()` (no result, for DDL).
- Rows are `array<string, int|float|string|null>` as the driver returned them. A MySQL `DECIMAL` or a very large
  integer can arrive as a string. Use the typed DSL (`ResultRow::get()`) if you need PHP types.
- An **empty list** becomes `IN (NULL)`, which matches nothing, and `NOT IN (NULL)` matches nothing too. Check for an
  empty list first when that matters.
- A statement that mixes `?` and `:name`, or that has a different number of placeholders and values, throws
  `InvalidArgumentException` when you build it, before anything is sent.
- In a transaction body use `$tx->raw(...)`.

## Query files (libasynql format)

If your SQL lives in libasynql query files, keep them. `loadQueries()` reads the same format, and `named()` returns a raw
query for one of them:

```sql
-- #! sqlite
-- #{ homes
-- #  { get
-- #    :owner string
-- #    :name string
SELECT name, world, x, y, z FROM homes WHERE owner = :owner AND name = :name;
-- #  }
-- #  { init
CREATE TABLE IF NOT EXISTS homes (
    owner TEXT NOT NULL,
    name TEXT NOT NULL,
    world TEXT NOT NULL,
    x REAL NOT NULL,
    y REAL NOT NULL,
    z REAL NOT NULL,
    PRIMARY KEY (owner, name)
);
-- #&
CREATE INDEX IF NOT EXISTS homes_world ON homes (world);
-- #  }
-- #}
```

```php
$db->loadQueries([
    "sqlite" => $this->getResource("sqlite.sql"), // the text or an open stream
    "mysql" => $this->getResource("mysql.sql"),
]);
yield from $db->namedBatch("homes.init");                                    // all statements, in one batch
$rows = yield from $db->named("homes.get", ["owner" => "Steve", "name" => "base"])->fetchAll();
```

| libasynql | libdb |
|-----------|-------|
| `executeSelect("homes.get", $args)` | `$db->named("homes.get", $args)->fetchAll()` |
| `executeChange` | `$db->named(...)->execute()` |
| `executeInsert` | `$db->named(...)->insertId()` |
| `executeGeneric` | `$db->named(...)->run()`, or `$db->namedBatch(...)` for a query with several `-- #&` statements |

Supported: the `-- #! dialect` header, nested `-- #{ name` groups (the query is `group.name`), `-- #&` statement
separators, and the variables `-- #    :name type [default]` with the types `string`, `int`, `float` and `bool`, a `list:`
prefix for a list (`:ids list:int`, used as `WHERE id IN :ids`) and a `?` prefix for NULL (`?string`). Values are checked
against the declared types, a variable with a default may be left out, and an unknown or missing one throws
`InvalidArgumentException`. A malformed file is rejected with the file and the line. Only the file of the connected dialect
is read. The dialect is chosen per file, not inside a query (use one file for each dialect), and any other `-- #` directive is
rejected as unknown. `-- #*` documentation lines, `timestamp` variables, the `list?` type and defaults of lists are not supported. In a transaction body use `$db->named(...)->using($tx)`.

## Without await-generator

`$db->async()` runs any libdb generator with callbacks, for a plugin that does not use await-generator. The callbacks are
typed, so PHPStan level 9 knows what `$rows` is:

```php
$db->async($db->select($users)->where($users->coins->gte(100))->fetchAll())->then(
    function(array $rows) : void{
        $this->getLogger()->info(count($rows) . " rich players");
    },
    function(\Throwable $e) : void{
        $this->getLogger()->error($e->getMessage());
    }
);
```

The query starts when `then()` is called, and an `Async` can only be started once (a second call throws
`LogicException`). Without an error callback a failure is logged and given to the handlers of `$db->onError()` (see
[Observability](observability.md)), not thrown into the void. Exceptions thrown by your own callbacks are not caught.
To do several steps, write one generator with `Await::f2c()` instead of nesting callbacks.

## Next

- Keeping player text out of SQL: [Injection-safe queries](security.md)
- Several statements that belong together: [Transactions](transactions.md)
- Creating the tables: [Schema](schema.md)
- A failure: [Errors](errors.md)
