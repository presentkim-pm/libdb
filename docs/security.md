# Writing injection-safe queries

**What you will learn:** which parts of libdb are safe whatever a player types, the few places where you can still write an
injection yourself (identifiers, interpolated raw SQL), how to match user text in `LIKE`, and what libdb writes to the log
(and what it never writes). To report a flaw in libdb itself, see [SECURITY.md](../SECURITY.md).

SQL injection means text that a player controls ends up as SQL instead of as a value. libdb has one rule that prevents almost
all of it: **a value is always sent as a bound parameter, never pasted into the SQL text.** What is left for you is to
keep user text out of the parts of a statement that cannot be parameters.

## The short version

| What the player controls | Safe? | What to do |
|--------------------------|-------|------------|
| A **value**: a name, a number, a message (`where($u->name->eq($typed))`, `raw("... WHERE name = ?", [$typed])`, `:name` in a query file, an entity property) | Yes | Nothing. It is bound |
| A **list of values** (`inList($names)`, `IN :names`, `list:string` in a query file) | Yes | Nothing. One bound placeholder for each element |
| The **text of a `LIKE` pattern** | Yes for injection, no for meaning: `%` and `_` are wildcards | `Op::escapeLike($typed)`, see [below](#like-patterns) |
| A **table or column name** (a sort column, a "field" argument, a table per world) | **No** | Map the word to your own column with `match`, see [below](#identifiers-are-never-user-input) |
| A piece of **SQL** that you build by string concatenation or `sprintf` (`raw("... WHERE name = '$typed'")`, `Op::raw("... " . $typed)`) | **No** | Use `?` or `:name` and pass the text as a parameter |
| The **content of your own `.sql` file** | Yes, if it is a file of your plugin | Never write a query file from user input |

## Values are always parameters

Every way of passing a value to libdb ends in a `?` placeholder with the value sent beside the SQL:

- The query DSL (`select`, `insert`, `update`, `delete`, `upsert`, `batchInsert`): `$u->name->eq($typed)` compiles to
  `name = ?` and the value goes in the parameter list. Values are also type-checked against the column.
- `raw()` and `named()`: `?` and `:name` become `?`, and the values follow. A `:name` or `?` inside a quoted string or a
  comment of your SQL is not a placeholder.
- Entities: the statements are built from the table, and every property value is a parameter. `findBy()`, `findOneBy()`,
  `count()`, `deleteBy()` and `findOrCreate()` take the **property names** as array keys. Those must be properties of the
  entity class, and an unknown one throws `InvalidArgumentException` before anything is sent, so a key from user input
  cannot name an arbitrary column. `orderBy` takes a property name and `ASC` or `DESC`, and checks both the same way.
- `limit()` and `offset()` take `int` and are written as numbers.

The snippet below is a real search command: it takes text and a sort word from a player, and it is analysed by PHPStan and
run with hostile input by the tests (`DocsSnippetsTest::testHostileTextIsDataInTheSafeSearch`):

```php
/**
 * `/top <prefix> [name|coins]`: the names that start with what the player typed, sorted by a column the player picked.
 *
 * @return Generator<mixed, mixed, mixed, list<string>>
 */
public static function byPrefix(Database $db, Users $users, string $typed, string $sortBy) : Generator{
    // an identifier is never data: the player picks a word, your code picks the column
    $column = match($sortBy){
        "name" => $users->name,
        "coins" => $users->coins,
        default => throw new InvalidArgumentException("Sort by name or coins")
    };
    $rows = yield from $db->select($users)
        // the text is a bound value, and escapeLike() makes "%" and "_" match themselves
        ->where($users->name->like(Op::escapeLike($typed) . "%", escape: "\\"))
        ->orderBy($column->asc())
        ->limit(10)
        ->fetchAll();
    $names = [];
    foreach($rows as $row){
        $names[] = $row->get($users->name);
    }
    return $names;
}
```

With `$typed = "'; DROP TABLE users; --"` the statement is still
`SELECT ... WHERE (name LIKE ? ESCAPE ?) ORDER BY ... LIMIT 10`, and the text is the first parameter. Nothing is dropped.

## Identifiers are never user input

A table or column name cannot be a parameter, so libdb **quotes** it: the DSL writes every table and column name inside
backticks on MySQL and double quotes on SQLite, and doubles a quote character inside the name
(`MysqlDialect::quoteIdentifier()`, `SqliteDialect::quoteIdentifier()`). A name with a quote in it therefore cannot end the
identifier. That is protection against a mistake, **not a feature to feed user text through**:

- libdb does not check that a name is sensible. `new MyTable($typed)` creates and queries a table with whatever name it is
  given, and a player who can choose the name can choose which of your tables a query reads.
- Table and column names normally come from your `Table` subclasses and your entity classes, which are code. Keep it so. No
  table per player or per world named from user input; use one table with a column.
- If a command must let a player pick a column or a direction, accept a **word** and map it with `match` as the snippet above
  does, so the identifier in the SQL is a constant of your plugin.

## Raw SQL: the part you can still get wrong

`$db->raw()`, `named()`, `Op::raw()` and `migrate()` steps send the SQL that you give them. If that SQL contains text from a
player, it is your injection, and libdb cannot see it:

```php
// NEVER: the quote in $typed ends the string, and "' OR '1'='1" is always true
yield from $db->raw("SELECT name FROM users WHERE name = '" . $typed . "'")->fetchAll();

// NEVER: Op::raw() puts its first argument into the statement as it is
$db->select($users)->where(Op::raw("name = '" . $typed . "'"));

// Right: the text is a parameter
yield from $db->raw("SELECT name FROM users WHERE name = ?", [$typed])->fetchAll();
$db->select($users)->where(Op::raw("name = ?", [$typed]));
```

The test `testInterpolatedRawSqlIsTheDangerAndABoundParameterIsNot` runs the first and the third form with
`x' OR '1'='1`: the first returns every row, the third none.

Rules of thumb:

- The SQL string of `raw()` and `Op::raw()` should be a **literal** in your source (or a constant). If a variable is in
  it, ask where the variable comes from.
- Use `Op::literal($value)` or a parameter for a value inside an expression, never string concatenation.
- A `list` is safe: `raw("... WHERE name IN :names", ["names" => $typed])` is sent as `IN (?, ?, ?)`, one placeholder for
  each element, and the elements are bound. `IN (:names)` with your own parentheses is wrong, write `IN :names`. An empty
  list becomes `IN (NULL)`, which matches nothing ([Queries](queries.md#raw-sql)).
- `init-commands` (config) and `migrate()` steps are SQL that **you or the server owner** write. They are not a place for
  user input either.

## Query files (PSF)

A `.sql` file in the libasynql format is part of your plugin, like code:

- The SQL between the `-- #` lines is sent as written. Do not generate a file from user input, and do not read one that a
  player can upload.
- The variables (`-- #    :owner string`) are **parameters**: `named("homes.get", ["owner" => $typed])` binds the value.
  The type of the variable is checked first (an `int` variable rejects a string), and a `list:` variable is one bound
  placeholder per element.
- libdb has no substitution of identifiers into a query file. This differs from libasynql, which writes numbers, and on
  SQLite also strings, into the SQL text of its statements (`SQLite3::escapeString` for strings). libdb binds them all, so
  a plugin that moves over does not become less safe ([Moving from libasynql](libasynql.md)).

## `LIKE` patterns

A value in `LIKE` is bound like any other, so it cannot inject. It can still **mean** something you did not intend: `%`
matches anything and `_` any single character, so a player who types `%` as a prefix lists every row, and a name with `_`
in it matches more than itself. Escape the text and say which character escapes:

```php
$u->name->like(Op::escapeLike($typed) . "%", escape: "\\");   // starts with exactly what was typed
```

`Op::escapeLike($text, $escape = "\\")` puts the escape character before `%`, `_` and the escape character itself. The
`escape:` argument is sent as a bound parameter (`ESCAPE ?`). Without `escape:`, SQLite has no escape character at all and
MySQL uses the backslash, so always pass both. Case rules differ between SQLite and MySQL, see
[SQLite and MySQL differences](dialects.md).

## What is logged

| What | Where | Contains the bound values? |
|------|-------|----------------------------|
| `debug-log: true`: one line per query, `[libdb] 0.42 ms: SELECT ...` | the plugin logger, at **info** level, whitespace collapsed, at most 200 characters | **No.** It is the SQL with its `?` placeholders. A value that you pasted into the SQL yourself is in it, of course |
| `SqlException::getMessage()` | wherever you log the exception: `... [SQL: ...]` | **No** for the SQL part (the statement with `?`, at most 120 characters). The **driver message** can: MySQL writes `Duplicate entry 'Steve' for key ...` and a data-too-long error names the column, so an unfiltered exception message in chat or a public log can show a player name or an id |
| `SqlException::getSql()` and the handler of `Database::onSlowQuery()` | your code | The full statement, with `?` placeholders. No parameters |
| The error hook `Database::onError()` and the rate-limited warnings | the plugin logger | The exception message as above, and the stack trace |

libdb never logs, stores or puts into an exception the **parameter values** of a statement, The database password stays out of messages too: a failed connection is reported without its stack trace (which
holds the connection arguments), and `var_dump()` of a `DatabaseConfig` shows `***`. The full parameters are only in the `CompiledQuery` that `RawQuery::getParams()` returns, which is in
your hands. If you log those yourself, remember that they can be player text, tokens or an IP address. libasynql, for
comparison, logs the SQL **and** the arguments of every query (`json_encode($args)`) at debug level, on by default when it
is not shaded, and the arguments again when a query fails.

## Checklist before a release

- `grep -n 'raw(' src` and `grep -n 'Op::raw' src`: every SQL string is a literal or a constant, and every value is `?` or
  `:name`.
- No `Table` is created with a name that came from a player, a world name or a config you do not control.
- Every `LIKE` with player text goes through `Op::escapeLike()` with an `escape:`.
- A command that takes a column or direction word maps it with `match`.
- Exception messages are not sent to players. Log them, and tell the player "could not save".

## Next

- The query DSL and raw SQL: [Queries](queries.md)
- What an exception tells you: [Errors](errors.md)
- Reporting a flaw in libdb: [SECURITY.md](../SECURITY.md)
