<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\libdb;

use Closure;
use Generator;
use InvalidArgumentException;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\dialect\MysqlDialect;
use kim\present\libdb\dialect\SqliteDialect;
use kim\present\libdb\driver\DriverFactory;
use kim\present\libdb\entity\Entity;
use kim\present\libdb\entity\EntityContext;
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\entity\FlushScheduler;
use kim\present\libdb\entity\StaleEntityException;
use kim\present\libdb\migration\Migrator;
use kim\present\libdb\query\QueryBuilderTrait;
use kim\present\libdb\psf\NamedQueries;
use kim\present\libdb\query\RawQuery;
use kim\present\libdb\thread\DirectExecutor;
use kim\present\libdb\thread\Executor;
use kim\present\libdb\thread\InstrumentedExecutor;
use kim\present\libdb\thread\LogThrottle;
use kim\present\libdb\thread\ThreadedExecutor;
use LogicException;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\scheduler\TaskHandler;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * An async database. Queries run on worker threads and are awaited from await-generator coroutines:
 * `$rows = yield from $db->raw("SELECT * FROM t")->fetchAll();`.
 *
 * Open it with {@link create()} in `onEnable()` and call {@link close()} in `onDisable()`. Use it only on the server
 * thread: callbacks and generators run there, and entities and repositories must not be passed to other threads.
 *
 * The query builders `select()`, `insert()`, `upsert()`, `batchInsert()`, `update()` and `delete()` and the schema
 * method `createMissing()` are shared with {@link Transaction} (they come from {@link QueryBuilderTrait}) and are
 * listed at the end of this class in the API reference.
 */
final class Database implements QueryRunner{
    use QueryBuilderTrait;

    private readonly Dialect $dialect;
    /** @var list<array{Closure(int) : void, Closure(Throwable) : void}> transactions waiting for a free slot: resume, fail */
    private array $slotWaiters = [];
    private bool $closed = false;
    /** The slot of the transaction whose body is being stepped right now, null outside of any transaction body. */
    private ?int $bodySlot = null;
    /** @var TaskHandler<ClosureTask>|null checks the workers regularly, only on a threaded database */
    private ?TaskHandler $watchdog = null;
    private readonly EntityContext $entityContext;
    /** Decides when the entities are flushed, null without a plugin. Set in the constructor after the entity context, which its callbacks read. */
    private ?FlushScheduler $scheduler = null;

    private readonly Executor $executor;
    private readonly Telemetry $telemetry;
    private ?NamedQueries $namedQueries = null;

    private function __construct(
        Executor $executor,
        DialectType $type,
        private readonly ?PluginBase $plugin = null,
        ?Telemetry $telemetry = null
    ){
        $this->telemetry = $telemetry ?? self::createTelemetry(null, false);
        $this->executor = new InstrumentedExecutor(
            $executor,
            $this->telemetry,
            static fn() : float => hrtime(true) / 1e6
        );
        $this->dialect = match($type){
            DialectType::SQLITE => new SqliteDialect(),
            DialectType::MYSQL => new MysqlDialect()
        };
        $this->entityContext = new EntityContext(
            $this,
            fn() => $this->scheduler?->requestSoon(),
            true,
            onRetry: fn(int $ticks) => $this->scheduler?->retryAfter($ticks),
            onError: $plugin === null ? null : fn(Throwable $e) => $this->telemetry->reportError($e),
            lockGuard: $this->assertNotInsideTransactionBody(...),
            waitGuard: $this->assertNotInTransactionBody(...)
        );
        $this->scheduler = $plugin === null ? null : new FlushScheduler(
            static fn(int $ticks, Closure $run) : Closure => self::scheduleTask($plugin, $ticks, $run),
            fn() => $this->flushOfTheTick(),
            static fn() : float => hrtime(true) / 1e9,
            fn() : bool => $this->isBackingOff()
        );
    }

    /**
     * Opens a database on worker threads. Call it from `onEnable()`. The tables are not created yet: create the
     * tables of your entities with `$db->entities(Player::class)->createTable()` (finders and writes of that entity
     * class wait for it, so you do not need to wait yourself), and the tables of your own `Table` classes with
     * `$db->createMissing(...)`, which you must wait for before you use them. The connection is opened by the worker
     * threads, so a wrong host or password is reported by the first query, not by this method.
     *
     * @param mixed $config a {@link DatabaseConfig}, or the config section of the plugin as read from its config
     *                      (the sqlite file is resolved against the plugin data folder); anything else, such as a
     *                      missing section (null), is rejected
     *
     * @throws InvalidArgumentException if the config section is invalid
     */
    public static function create(PluginBase $plugin, mixed $config) : self{
        if(!$config instanceof DatabaseConfig){
            $unknown = DatabaseConfig::unknownKeys($config);
            $config = DatabaseConfig::fromArray($config, $plugin->getDataFolder());
            foreach($unknown as $path){
                $plugin->getLogger()->warning("libdb: unknown key \"$path\" in the database config is ignored, check the spelling");
            }
        }
        $telemetry = self::createTelemetry($plugin, $config->debugLog);
        $executor = new ThreadedExecutor(
            $config,
            static function(string $message, ?Throwable $error) use ($telemetry) : void{
                $telemetry->warn($message, $error);
            }
        );
        $database = new self($executor, $config->type, $plugin, $telemetry);
        //a crashed worker never wakes the server, so look for it twice a second
        $database->watchdog = $plugin->getScheduler()->scheduleRepeatingTask(
            new ClosureTask(static function() use ($executor) : void{
                $executor->poll();
            }),
            10
        );
        return $database;
    }

    /**
     * Opens a database that runs every query synchronously in the current thread. For tests and tools. Unlike
     * {@link create()} it does not resolve a relative SQLite path against a data folder, has no tick flush (call
     * {@link flush()} or {@link waitAll()}) and no worker watchdog.
     *
     * @throws SqlException if the connection cannot be established
     */
    public static function createDirect(DatabaseConfig $config) : self{
        return new self(new DirectExecutor(DriverFactory::create($config)), $config->type);
    }

    /**
     * Builds the collector of statistics, which writes to the logger of the plugin, if there is one.
     */
    private static function createTelemetry(?PluginBase $plugin, bool $debugLog) : Telemetry{
        $logger = $plugin?->getLogger();
        return new Telemetry(
            $logger === null ? null : static function(string $message, ?Throwable $error) use ($logger) : void{
                $logger->warning($message);
                if($error !== null){
                    $logger->logException($error);
                }
            },
            $logger === null ? null : static function(string $line) use ($logger) : void{
                $logger->info($line);
            },
            static fn() : float => microtime(true),
            new LogThrottle(static fn() : float => hrtime(true) / 1e9),
            $debugLog
        );
    }

    /**
     * @internal
     */
    public function getDialect() : Dialect{
        return $this->dialect;
    }

    /**
     * Runs a compiled query on any free connection. Plugins use the builders ({@link raw()}, `select()`, ...) instead.
     *
     * @internal
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the query
     * @throws DatabaseClosedException if the database is closed
     */
    public function run(CompiledQuery $query) : Generator{
        $this->assertOpen();
        $this->assertNotInsideTransactionBody();
        $result = yield from Await::promise(
            function(Closure $resolve, Closure $reject) use ($query) : void{
                $this->executor->submit($query, null, $resolve, $reject);
            }
        );
        return $result instanceof QueryResult ? $result : throw new LogicException("The executor returned no result");
    }

    /**
     * Runs the queries in order on one free connection, in their own transaction, with one round trip to the worker.
     * If one of them fails, every change of the batch is rolled back. Plugins use {@link namedBatch()} or
     * {@link transaction()} instead.
     *
     * @internal
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>> the result of each query, in the same order
     * @throws SqlException when the database rejects one of the queries
     * @throws DatabaseClosedException if the database is closed
     */
    public function runBatch(array $queries) : Generator{
        $this->assertOpen();
        $this->assertNotInsideTransactionBody();
        if(count($queries) === 0){
            return [];
        }
        $results = yield from Await::promise(
            function(Closure $resolve, Closure $reject) use ($queries) : void{
                $this->executor->submitBatch($queries, true, null, $resolve, $reject);
            }
        );
        return self::toResults($results, count($queries));
    }

    /**
     * Creates a raw SQL query. Nothing is sent until you run it with one of its terminals (`fetchAll()`, `execute()`,
     * `insertId()`, `fetchValue()`, `run()`).
     *
     * @param string|array<string, string>                  $sql    one SQL, or a map keyed by dialect name
     *                                                              (`["sqlite" => "...", "mysql" => "..."]`)
     * @param array<int|string, int|float|string|bool|null|list<int|float|string|bool|null>> $params list for `?`, map for
     *                                                         `:name`; a list value expands to `(?, ?, ?)` for `IN :ids`
     *
     * @throws InvalidArgumentException if the parameters do not match the SQL (a map for `?` or a list for `:name`, or a
     *                                  missing or unknown name) or no SQL fits the dialect
     */
    public function raw(string|array $sql, array $params = []) : RawQuery{
        return RawQuery::create($this, $sql, $params);
    }

    /**
     * Loads named queries from SQL files in the format of libasynql (`-- #{ group`, `-- #  { name`,
     * `-- #    :variable type [default]`, `-- #&`), so that a plugin can keep its SQL out of PHP.
     * Only the file of the dialect of this database is read. Use the queries with {@link named()} and
     * {@link namedBatch()}. Can be called again to add more queries; a name must not be loaded twice.
     *
     * ```php
     * $db->loadQueries([
     *     "sqlite" => $this->getResource("sqlite.sql"),
     *     "mysql" => $this->getResource("mysql.sql"),
     * ]);
     * $rows = yield from $db->named("homes.get", ["owner" => "Steve", "name" => "base"])->fetchAll();
     * ```
     *
     * @param array<string, string|resource|null> $files the text of each file, or an open stream such as the result of
     *                                                   `PluginBase::getResource()`, by dialect name
     *                                                   (`sqlite`, `mysql`)
     *
     * @throws InvalidArgumentException if a file is malformed (the message names the line), or there is no file for
     *                                  the dialect of this database
     */
    public function loadQueries(array $files) : void{
        $this->namedQueries ??= new NamedQueries($this->dialect->getType());
        $this->namedQueries->load($files);
    }

    /**
     * Returns the query that {@link loadQueries()} loaded under the name, with its variables filled in. Run it like a
     * raw query: `fetchAll()` for libasynql's executeSelect, `execute()` for executeChange, `insertId()` for
     * executeInsert and `run()` for executeGeneric. Use `->using($tx)` to run it on a transaction.
     *
     * Values are checked against the declared types, and a variable with a default may be left out.
     *
     * @param array<string, mixed> $args value of each variable by name
     *
     * @throws InvalidArgumentException if the query is unknown or has several statements (see {@link namedBatch()}), a
     *                                  variable is unknown or missing, or a value has the wrong type
     */
    public function named(string $name, array $args = []) : RawQuery{
        $queries = $this->namedQueries ?? throw new InvalidArgumentException(
            "No query named \"" . $name . "\" was loaded (call loadQueries() first)"
        );
        $query = $queries->get($name);
        $bound = $query->bind($args);
        if(count($query->statements) !== 1){
            throw new InvalidArgumentException(
                "The query " . $name . " has " . count($query->statements) . " statements: run it with namedBatch()"
            );
        }
        return new RawQuery($this, $query->statements[0], $bound, true);
    }

    /**
     * Runs every statement of a loaded query (the ones separated by `-- #&`) in order, in one transaction, like
     * {@link runBatch()}. For the `init` queries that create a table and its indexes. Works for a query with one
     * statement as well.
     *
     * @param array<string, mixed> $args value of each variable by name
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>> one {@link QueryResult} per statement, in order; the
     *                                                           results are empty (see {@link QueryResult})
     * @throws InvalidArgumentException as {@link named()}
     * @throws SqlException when a statement fails; the others are rolled back (on MySQL DDL cannot be rolled back)
     */
    public function namedBatch(string $name, array $args = []) : Generator{
        $queries = $this->namedQueries ?? throw new InvalidArgumentException(
            "No query named \"" . $name . "\" was loaded (call loadQueries() first)"
        );
        $query = $queries->get($name);
        $bound = $query->bind($args);
        $compiled = [];
        foreach($query->statements as $sql){
            $raw = new RawQuery($this, $sql, $bound, true);
            $compiled[] = new CompiledQuery($raw->getSql(), $raw->getParams(), QueryMode::GENERIC);
        }
        return yield from $this->runBatch($compiled);
    }

    /**
     * Runs the body in a transaction on one connection. The transaction commits when the body returns and rolls back
     * when it throws, and then the exception is rethrown. The body must run its queries through the given
     * {@link Transaction}. A transaction started with this method from inside the body of another one always throws
     * a LogicException, whether or not a connection is free (it would be a second, unrelated transaction on another
     * connection, or wait for the first one forever). A plain query sent to this database from inside the body throws
     * only when it would have to wait for a connection; if one is free it runs outside the transaction.
     *
     * The body runs on the server thread between yields. SQLite takes the write lock when the transaction begins
     * (`BEGIN IMMEDIATE`), so other connections wait until it ends; MySQL uses `BEGIN` and the isolation level of the
     * server (REPEATABLE READ by default). Use `select(...)->forUpdate()` to lock rows on MySQL. If the connection is
     * lost or MySQL reports a deadlock, the transaction cannot continue: later statements and the COMMIT throw. A
     * {@link SqlException} with {@link SqlException::isOutcomeUnknown()} means the COMMIT may or may not have been
     * applied.
     *
     * @template T
     *
     * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T> the value returned by the body
     * @throws SqlException when BEGIN or COMMIT fails
     * @throws EntityFlushException if the entity changes that are sent before the COMMIT could not be written
     * @throws StaleEntityException if an entity of that batch was changed by someone else (see {@link entity\attribute\Version})
     * @throws DatabaseClosedException if the database is closed
     * @throws LogicException if this is called from the body of a transaction
     * @throws \Throwable whatever the body throws, after the rollback
     */
    public function transaction(Closure $body) : Generator{
        $this->assertOpen();
        if($this->bodySlot !== null){
            throw new LogicException(
                "A transaction cannot be started from the body of another transaction: "
                . "run the statements on the Transaction that was given to transaction() inside its body"
            );
        }
        while(true){
            // the transaction sees everything that was queued before it: the writes of the entities are sent first
            yield from $this->entityContext->syncForRead();
            $this->assertOpen();
            $slot = $this->executor->reserve();
            if($slot === null){
                $this->assertNotInsideTransactionBody();
                $waited = yield from Await::promise(function(Closure $resolve, Closure $reject) : void{
                    $this->slotWaiters[] = [$resolve, $reject];
                });
                $slot = is_int($waited) ? $waited : throw new LogicException("No slot was handed over");
            }
            if(!$this->entityContext->hasQueuedWork()){
                break;
            }
            // more was queued while the transaction waited for its connection: that has to go first
            $this->releaseSlot($slot);
        }
        return yield from $this->transactionOnSlot($slot, $body, fn() => $this->releaseSlot($slot));
    }

    /**
     * Runs the body in a transaction on a connection that is reserved already: BEGIN, the body, the entity flush and
     * COMMIT, or ROLLBACK when something throws.
     *
     * @template T
     *
     * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
     * @param (Closure() : void)|null                                  $release gives the connection back, after the
     *                                                                 transaction ended and before the coroutines that
     *                                                                 wait for it go on; null when the caller keeps it
     *
     * @return Generator<mixed, mixed, mixed, T>
     */
    private function transactionOnSlot(int $slot, Closure $body, ?Closure $release = null) : Generator{
        $session = new TransactionSession($this->executor, $this->dialect, $slot, $this->entityContext);
        $transaction = new Transaction($session);
        try{
            $begin = $this->dialect->getType() === DialectType::SQLITE ? "BEGIN IMMEDIATE" : "BEGIN";
            yield from $session->run(new CompiledQuery($begin, [], QueryMode::GENERIC));
            try{
                $result = yield from $this->guardBody($body($transaction), $slot);
                yield from $session->flushEntities();
                yield from $session->run(new CompiledQuery("COMMIT", [], QueryMode::GENERIC));
                $session->markCommitted();
                return $result;
            }catch(Throwable $e){
                try{
                    yield from $session->run(new CompiledQuery("ROLLBACK", [], QueryMode::GENERIC));
                }catch(SqlException){
                    //the original error is the one worth reporting
                }
                throw $e;
            }
        }finally{
            try{
                $session->finish();
            }finally{
                if($release !== null){
                    $release();
                }
                $session->resumeWaiters();
            }
        }
    }

    /**
     * Runs the body with one connection of its own, which stays reserved until the body ends. The body gets a
     * {@link PinnedConnection}: it runs plain statements on that connection (for a session lock such as `GET_LOCK`) and
     * transactions on it, one after the other. Used by {@link migrate()}; a transaction started with
     * {@link transaction()} from the body would wait for a second connection, which a pool of one never has.
     *
     * @internal
     *
     * @template T
     *
     * @param Closure(PinnedConnection) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T>
     * @throws DatabaseClosedException if the database is closed
     * @throws LogicException if this is called from the body of a transaction
     */
    public function pinned(Closure $body) : Generator{
        $this->assertOpen();
        if($this->bodySlot !== null){
            throw new LogicException("A pinned connection cannot be requested from the body of a transaction");
        }
        while(true){
            yield from $this->entityContext->syncForRead();
            $this->assertOpen();
            $slot = $this->executor->reserve();
            if($slot === null){
                $this->assertNotInsideTransactionBody();
                $waited = yield from Await::promise(function(Closure $resolve, Closure $reject) : void{
                    $this->slotWaiters[] = [$resolve, $reject];
                });
                $slot = is_int($waited) ? $waited : throw new LogicException("No slot was handed over");
            }
            if(!$this->entityContext->hasQueuedWork()){
                break;
            }
            $this->releaseSlot($slot);
        }
        try{
            $connection = new PinnedConnection(
                function(CompiledQuery $query) use ($slot) : Generator{
                    $result = yield from Await::promise(
                        function(Closure $resolve, Closure $reject) use ($query, $slot) : void{
                            $this->executor->submit($query, $slot, $resolve, $reject);
                        }
                    );
                    return $result instanceof QueryResult ? $result : throw new LogicException("The executor returned no result");
                },
                fn(Closure $transactionBody) : Generator => $this->transactionOnSlot($slot, $transactionBody)
            );
            return yield from $this->guardBody($body($connection), $slot);
        }finally{
            $this->releaseSlot($slot);
        }
    }

    /**
     * Applies the steps that were not applied yet, each in its own transaction, in ascending version order.
     * Applied versions are remembered in the `libdb_migrations` table, per name.
     *
     * **Two servers at once.** On MySQL the whole run happens under a named lock (`GET_LOCK('libdb_migrate_<schema>_<name>')`,
     * released with `RELEASE_LOCK`) on one connection. A second server that calls `migrate()` with the same name waits
     * for the first, then finds every step applied and does nothing. If the lock is not free within `$lockTimeout`
     * seconds it throws {@link MigrationLockException}. The waiting connection counts as one of the `worker-limit`
     * connections for that time. Keep `$lockTimeout` below the `read-timeout` of the MySQL config (60 s by default), or
     * the client gives up first. Pass null to run without the lock. On SQLite there is no lock option: a step starts
     * with `BEGIN IMMEDIATE`, which takes the write lock of the file and waits for it up to the busy timeout (5 s), and
     * the step is skipped when the other process applied it meanwhile.
     *
     * Note that MySQL commits implicitly after DDL statements, so a failing step may leave its DDL applied and a rerun
     * starts that step again: write steps so that running them twice does no harm (`IF NOT EXISTS`,
     * `addMissingColumns()`, an `INSERT IGNORE`). See docs/schema.md.
     *
     * @param string                              $name  identifies the owner of the steps, e.g. the plugin name
     * @param array<int, Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>> $steps version (1 or more) => step
     * @param int|null                            $lockTimeout MySQL only: seconds to wait for the lock (0 does not wait),
     *                                                         null for no lock
     *
     * @return Generator<mixed, mixed, mixed, int> the highest applied version
     * @throws SqlException when a step or the bookkeeping fails
     * @throws MigrationLockException on MySQL, when the lock is held by another server for longer than $lockTimeout, or
     *                                is lost while the steps run (the connection dropped)
     * @throws InvalidArgumentException if the name is empty or longer than 64 characters, a version is lower than 1, or
     *                                  $lockTimeout is negative
     * @throws DatabaseClosedException if the database is closed
     */
    public function migrate(string $name, array $steps, ?int $lockTimeout = 30) : Generator{
        return yield from Migrator::migrate($this, $name, $steps, $lockTimeout);
    }

    /**
     * Returns the repository of an entity class. Changes made to its entities and entities added with `persist()`
     * are sent, in one batch with those of every other repository, at the end of the server tick when the database
     * was opened with {@link create()}; a database from {@link createDirect()} sends them when you call {@link flush()},
     * `$repo->flush()`, `$repo->save()`, {@link waitAll()} or {@link close()}.
     * Repositories of one class share their loaded entities, so the same row is always the same object.
     *
     * @template E of Entity
     *
     * @param class-string<E> $entityClass
     *
     * @return EntityRepository<E>
     * @throws InvalidArgumentException if the class does not extend {@link Entity}
     * @throws LogicException if the entity class cannot be mapped to a table (the message names the property)
     * @throws DatabaseClosedException if the database is closed
     */
    public function entities(string $entityClass) : EntityRepository{
        return $this->entityContext->repository($entityClass);
    }

    /**
     * Sends the unsaved changes and the queued new entities of every repository now, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws DatabaseClosedException if the database is closed
     * @throws EntityFlushException if an entity could not be written; it names the entities. A new entity that the
     *                              database rejected is dropped, an entity that failed because of a temporary error
     *                              (a lock timeout, a lost connection) is queued again and retried after a growing
     *                              delay, and the changes of an entity whose UPDATE was rejected stay unsaved
     */
    public function flush() : Generator{
        $start = hrtime(true);
        try{
            yield from $this->entityContext->flush();
        }finally{
            $this->telemetry->flushFinished((hrtime(true) - $start) / 1e6);
        }
    }

    /**
     * Wraps a generator of this library (a query, a transaction, `flush()`, ...) to run it with callbacks:
     * `$db->async($db->raw("SELECT 1 AS v")->fetchAll())->then(function(array $rows) : void{ ... })`.
     * For plugins that do not use await-generator. The query starts when `then()` is called.
     *
     * @template T
     *
     * @param Generator<mixed, mixed, mixed, T> $generator
     *
     * @return Async<T> an error that no error callback handles is logged and given to {@link onError()}
     */
    public function async(Generator $generator) : Async{
        return new Async($generator, fn(Throwable $e) => $this->telemetry->reportError($e));
    }

    /**
     * Calls the handler for every query that takes at least that many milliseconds, from the moment it is sent until
     * its answer is read on the server thread, so a long wait for a free connection counts as well. Replaces the
     * handler that was set before. A handler that throws is logged and does not disturb the query.
     *
     * @param float                         $thresholdMs 0 or more
     * @param Closure(string, float) : void $handler     receives the SQL (the first statement and "(+N more)" for a
     *                                                   batch) and the time in milliseconds
     */
    public function onSlowQuery(float $thresholdMs, Closure $handler) : void{
        $this->telemetry->setSlowQueryHandler($thresholdMs, $handler);
    }

    /**
     * Calls the handler for failures that nobody awaits: the tick flush that could not write entities, a flush
     * that a finder started, a query started with {@link async()} whose `then()` has no error callback. They are logged as well (at most once every 30 seconds for
     * the same message). Use it to alert, count or keep a copy of the entities that were dropped. Only a database that
     * was opened with {@link create()} has such failures.
     *
     * @param Closure(DatabaseException) : void $handler may be added several times
     */
    public function onError(Closure $handler) : void{
        $this->telemetry->addErrorHandler($handler);
    }

    /**
     * Returns a snapshot of the queues, the entities that wait to be written and the history of the database.
     */
    public function getStats() : DatabaseStats{
        [$run, $failed, $flushes, $averageMs, $lastError, $lastErrorAt] = $this->telemetry->snapshot();
        $load = $this->executor->getWorkerLoad();
        [$dirty, $pending] = $this->entityContext->countStates();
        return new DatabaseStats(
            $this->executor->getWaitingCount(),
            array_sum($load),
            $load,
            $dirty,
            $pending,
            $run,
            $failed,
            $flushes,
            $averageMs,
            $lastError,
            $lastErrorAt
        );
    }

    /**
     * Blocks the server thread until every query has finished and its callback ran. Unsaved entity changes are sent
     * first. Only for shutdown or tests: the server does not tick while it waits. There is no timeout, so it waits
     * as long as the queries take (a worker that dies fails its queries and does not block it forever).
     *
     * @throws DatabaseException the failure that stopped the last flush of the entities (an
     *                           {@link EntityFlushException}, or an exception of the connection), after everything else
     *                           has finished
     */
    public function waitAll() : void{
        $error = $this->startFlush();
        $this->executor->waitAll();
        if($error() !== null){
            throw $error();
        }
    }

    /**
     * Saves the unsaved entity changes, waits for the pending queries and closes the connections. Call it in
     * `onDisable()`. It blocks the server thread like {@link waitAll()} (no timeout) and may throw, so catch and log
     * the {@link DatabaseException}. Safe to call twice; sending a query afterwards throws a
     * {@link DatabaseClosedException}, and so do transactions that still waited for a connection.
     *
     * After this, the loaded entities can still be read, but changing, persisting or saving one throws a
     * {@link DatabaseClosedException}.
     *
     * @throws DatabaseException an {@link EntityFlushException} if entities could not be saved (it names them), or the
     *                           failure that stopped the last flush; the database is closed anyway
     */
    public function close() : void{
        if($this->closed){
            return;
        }
        $error = $this->startFlush();
        $this->executor->waitAll();
        if($this->entityContext->hasPending()){
            // a temporary failure put work back into the queue: one more try before giving up
            $error = $this->startFlush();
            $this->executor->waitAll();
        }
        $unsaved = $this->entityContext->describePending();
        $this->executor->close();
        $this->closed = true;
        $this->entityContext->close();
        $this->watchdog?->cancel();
        $this->watchdog = null;
        $this->scheduler?->stop();
        //transactions that waited for a slot will never get one
        $waiters = $this->slotWaiters;
        $this->slotWaiters = [];
        foreach($waiters as [, $reject]){
            $reject(new DatabaseClosedException());
        }
        if($unsaved !== []){
            throw new EntityFlushException(
                "The database was closed while " . count($unsaved) . " entities were not saved: "
                . implode(", ", array_map(static fn(array $item) : string => $item[1], array_slice($unsaved, 0, 5)))
                . (count($unsaved) > 5 ? " and more" : ""),
                $unsaved,
                [],
                [],
                [],
                [],
                $error()
            );
        }
        if($error() !== null){
            throw $error();
        }
    }

    /**
     * Starts flushing the entities and returns a reader of the failure, if any.
     *
     * @return Closure() : ?Throwable
     */
    private function startFlush() : Closure{
        $error = null;
        if(!$this->closed){
            Await::g2c($this->flush(), null, static function(Throwable $e) use (&$error) : void{
                $error = $e;
            });
        }
        return static function() use (&$error) : ?Throwable{
            return $error;
        };
    }

    private function isBackingOff() : bool{
        return $this->entityContext->isBackingOff();
    }

    /** The scheduled flush: entities whose last UPDATE was rejected are left alone, or every tick would fail again. */
    private function flushOfTheTick() : void{
        if($this->closed){
            return;
        }
        $start = hrtime(true);
        Await::g2c(
            $this->entityContext->flush(),
            function() use ($start) : void{
                $this->telemetry->flushFinished((hrtime(true) - $start) / 1e6);
            },
            function(Throwable $e) use ($start) : void{
                $this->telemetry->flushFinished((hrtime(true) - $start) / 1e6);
                $this->telemetry->reportError($e);
            }
        );
    }

    /**
     * Runs the callback after the ticks on the server thread.
     *
     * @param Closure() : void $run
     *
     * @return Closure() : void cancels the task
     */
    private static function scheduleTask(PluginBase $plugin, int $ticks, Closure $run) : Closure{
        if(!$plugin->isEnabled()){
            // the scheduler of a disabled plugin refuses tasks; whatever changes now is written by close()
            return static function() : void{
            };
        }
        $task = new ClosureTask(static function() use ($run) : void{
            $run();
        });
        $handler = $ticks > 0
            ? $plugin->getScheduler()->scheduleDelayedTask($task, $ticks)
            : $plugin->getScheduler()->scheduleTask($task);
        return static function() use ($handler) : void{
            $handler->cancel();
        };
    }

    /**
     * @return list<QueryResult>
     */
    private static function toResults(mixed $results, int $expected) : array{
        $list = [];
        if(is_array($results)){
            foreach($results as $result){
                if(!$result instanceof QueryResult){
                    throw new LogicException("The executor returned a malformed batch result");
                }
                $list[] = $result;
            }
        }
        return count($list) === $expected ? $list : throw new LogicException("The executor returned a malformed batch result");
    }

    private function assertOpen() : void{
        if($this->closed){
            throw new DatabaseClosedException();
        }
    }

    /**
     * Rejects a query that would wait for a slot while the body of a transaction is running and no other slot is
     * free: the body is waiting for this query, so the query would wait for the body forever.
     */
    private function assertNotInsideTransactionBody() : void{
        if($this->bodySlot !== null && !$this->executor->hasFreeSlot()){
            throw new LogicException(
                "This query would wait for the running transaction, which waits for it: "
                . "use the Transaction that was given to transaction() inside its body"
            );
        }
    }

    /**
     * Rejects waiting for a transaction while the body of one is running: the body is waiting for this very call.
     */
    private function assertNotInTransactionBody() : void{
        if($this->bodySlot !== null){
            throw new LogicException(
                "This would wait for a transaction to end, but it is called from the body of a transaction: "
                . "use the Transaction that was given to transaction() inside its body"
            );
        }
    }

    /**
     * Runs the body of a transaction and remembers, while its code runs (between its yields), which transaction
     * it is. Everything else that runs on the server thread in the meantime, such as other coroutines, is outside.
     *
     * @template T
     *
     * @param Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T>
     */
    private function guardBody(Generator $body, int $slot) : Generator{
        $step = function(Closure $advance) use ($slot) : void{
            $before = $this->bodySlot;
            $this->bodySlot = $slot;
            try{
                $advance();
            }finally{
                $this->bodySlot = $before;
            }
        };
        $step(static fn() => $body->current());
        while($body->valid()){
            try{
                $sent = yield $body->current();
            }catch(Throwable $e){
                $step(static fn() => $body->throw($e));
                continue;
            }
            $step(static fn() => $body->send($sent));
        }
        return $body->getReturn();
    }

    private function releaseSlot(int $slot) : void{
        $this->executor->release($slot);
        if($this->closed){
            return;
        }
        while(count($this->slotWaiters) > 0 && ($next = $this->executor->reserve()) !== null){
            [$resume] = array_shift($this->slotWaiters);
            try{
                $resume($next);
            }catch(Throwable $e){
                // the code of the waiting coroutine failed: it is not the business of the coroutine that hands over
                $this->telemetry->reportError($e);
            }
        }
    }
}
