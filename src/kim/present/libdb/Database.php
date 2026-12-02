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
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\migration\Migrator;
use kim\present\libdb\query\QueryBuilderTrait;
use kim\present\libdb\query\RawQuery;
use kim\present\libdb\thread\DirectExecutor;
use kim\present\libdb\thread\Executor;
use kim\present\libdb\thread\ThreadedExecutor;
use LogicException;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * An async database. Queries run on worker threads and are awaited from await-generator coroutines:
 * `$rows = yield from $db->raw("SELECT * FROM t")->fetchAll();`.
 */
final class Database implements QueryRunner{
    use QueryBuilderTrait;

    private readonly Dialect $dialect;
    /** @var list<Closure(int) : void> transactions waiting for a free slot */
    private array $slotWaiters = [];
    private bool $closed = false;
    private readonly EntityContext $entityContext;
    private bool $flushScheduled = false;

    private function __construct(
        private readonly Executor $executor,
        DialectType $type,
        private readonly ?PluginBase $plugin = null
    ){
        $this->dialect = match($type){
            DialectType::SQLITE => new SqliteDialect(),
            DialectType::MYSQL => new MysqlDialect()
        };
        $this->entityContext = new EntityContext($this, $this->scheduleFlush(...), true);
    }

    /**
     * Opens a database on worker threads.
     *
     * @param array<mixed>|DatabaseConfig $config a config object, or the config section of the plugin
     *                                            (the sqlite file is resolved against the plugin data folder)
     *
     * @throws InvalidArgumentException if the config section is invalid
     */
    public static function create(PluginBase $plugin, DatabaseConfig|array $config) : self{
        if(is_array($config)){
            $config = DatabaseConfig::fromArray($config, $plugin->getDataFolder());
        }
        return new self(new ThreadedExecutor($config), $config->type, $plugin);
    }

    /**
     * Opens a database that runs every query synchronously in the current thread. For tests and tools.
     *
     * @throws SqlException if the connection cannot be established
     */
    public static function createDirect(DatabaseConfig $config) : self{
        return new self(new DirectExecutor(DriverFactory::create($config)), $config->type);
    }

    public function getDialect() : Dialect{
        return $this->dialect;
    }

    /**
     * Runs the query on any free connection.
     *
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the query
     * @throws LogicException if the database is closed
     */
    public function run(CompiledQuery $query) : Generator{
        $this->assertOpen();
        $result = yield from Await::promise(
            function(Closure $resolve, Closure $reject) use ($query) : void{
                $this->executor->submit($query, null, $resolve, $reject);
            }
        );
        return $result instanceof QueryResult ? $result : throw new LogicException("The executor returned no result");
    }

    /**
     * Runs the queries in order on one free connection, in their own transaction, with one round trip to the worker.
     * If one of them fails, every change of the batch is rolled back.
     *
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>> the result of each query, in the same order
     * @throws SqlException when the database rejects one of the queries
     * @throws LogicException if the database is closed
     */
    public function runBatch(array $queries) : Generator{
        $this->assertOpen();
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
     * Creates a raw SQL query.
     *
     * @param string|array<string, string>                  $sql    one SQL, or a map keyed by dialect name
     *                                                              (`["sqlite" => "...", "mysql" => "..."]`)
     * @param array<int|string, int|float|string|bool|null> $params list for `?`, map for `:name`
     *
     * @throws InvalidArgumentException if the parameters do not match the SQL or no SQL fits the dialect
     */
    public function raw(string|array $sql, array $params = []) : RawQuery{
        return RawQuery::create($this, $sql, $params);
    }

    /**
     * Runs the body in a transaction on one connection. The transaction commits when the body returns and rolls back
     * when it throws, and then the exception is rethrown. The body must run its queries through the given
     * {@link Transaction}: a query sent to this database from inside it may have to wait for the transaction.
     *
     * @template T
     *
     * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T> the value returned by the body
     * @throws SqlException when BEGIN or COMMIT fails
     * @throws LogicException if the database is closed
     */
    public function transaction(Closure $body) : Generator{
        $this->assertOpen();
        $slot = $this->executor->reserve();
        if($slot === null){
            $waited = yield from Await::promise(function(Closure $resolve) : void{
                $this->slotWaiters[] = $resolve;
            });
            $slot = is_int($waited) ? $waited : throw new LogicException("No slot was handed over");
        }
        $transaction = new Transaction($this->executor, $this->dialect, $slot);
        try{
            $begin = $this->dialect->getType() === DialectType::SQLITE ? "BEGIN IMMEDIATE" : "BEGIN";
            yield from $transaction->run(new CompiledQuery($begin, [], QueryMode::GENERIC));
            try{
                $result = yield from $body($transaction);
                yield from $transaction->flushEntities();
                yield from $transaction->run(new CompiledQuery("COMMIT", [], QueryMode::GENERIC));
                return $result;
            }catch(Throwable $e){
                try{
                    yield from $transaction->run(new CompiledQuery("ROLLBACK", [], QueryMode::GENERIC));
                }catch(SqlException){
                    //the original error is the one worth reporting
                }
                throw $e;
            }
        }finally{
            $transaction->finish();
            $this->releaseSlot($slot);
        }
    }

    /**
     * Applies the steps that were not applied yet, each in its own transaction, in ascending version order.
     * Applied versions are remembered in the `libdb_migrations` table, per name.
     * Note that MySQL commits implicitly after DDL statements, so a failing step may leave its DDL applied.
     *
     * @param string                              $name  identifies the owner of the steps, e.g. the plugin name
     * @param array<int, Closure(Transaction) : Generator<mixed, mixed, mixed, mixed>> $steps version (1 or more) => step
     *
     * @return Generator<mixed, mixed, mixed, int> the highest applied version
     * @throws SqlException when a step or the bookkeeping fails
     * @throws InvalidArgumentException if a version is lower than 1
     */
    public function migrate(string $name, array $steps) : Generator{
        return yield from Migrator::migrate($this, $name, $steps);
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
     * @throws LogicException if the entity class cannot be mapped to a table
     */
    public function entities(string $entityClass) : EntityRepository{
        return $this->entityContext->repository($entityClass);
    }

    /**
     * Sends the unsaved changes and the queued new entities of every repository now, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws SqlException the first failure. A failed INSERT is dropped from the queue, a failed UPDATE stays pending
     */
    public function flush() : Generator{
        yield from $this->entityContext->flush();
    }

    /**
     * Blocks the server thread until every query has finished and its callback ran. Unsaved entity changes are sent
     * first. Only for shutdown or tests.
     *
     * @throws SqlException if saving an entity failed, after everything else has finished
     */
    public function waitAll() : void{
        $error = $this->startFlush();
        $this->executor->waitAll();
        if($error() !== null){
            throw $error();
        }
    }

    /**
     * Saves the unsaved entity changes, waits for the pending queries and closes the connections.
     * Safe to call twice; running queries afterwards throws.
     *
     * @throws SqlException if saving an entity failed, the database is closed anyway
     */
    public function close() : void{
        if($this->closed){
            return;
        }
        $error = $this->startFlush();
        $this->executor->waitAll();
        $this->executor->close();
        $this->closed = true;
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

    /** Schedules one flush for the next tick, if there is a plugin and none is scheduled yet. */
    private function scheduleFlush() : void{
        if($this->plugin === null || $this->flushScheduled || $this->closed){
            return;
        }
        $plugin = $this->plugin;
        $this->flushScheduled = true;
        $plugin->getScheduler()->scheduleTask(new ClosureTask(function() use ($plugin) : void{
            $this->flushScheduled = false;
            if($this->closed){
                return;
            }
            Await::g2c($this->flush(), null, static function(Throwable $e) use ($plugin) : void{
                $plugin->getLogger()->logException($e);
            });
        }));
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
            throw new LogicException("The database is closed");
        }
    }

    private function releaseSlot(int $slot) : void{
        $this->executor->release($slot);
        while(count($this->slotWaiters) > 0 && ($next = $this->executor->reserve()) !== null){
            $resolve = array_shift($this->slotWaiters);
            $resolve($next);
        }
    }
}
