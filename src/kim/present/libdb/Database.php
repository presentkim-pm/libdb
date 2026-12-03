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
use kim\present\libdb\migration\Migrator;
use kim\present\libdb\query\QueryBuilderTrait;
use kim\present\libdb\query\RawQuery;
use kim\present\libdb\thread\DirectExecutor;
use kim\present\libdb\thread\Executor;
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
    /** Decides when the entities are flushed, null without a plugin. */
    private readonly ?FlushScheduler $scheduler;

    private function __construct(
        private readonly Executor $executor,
        DialectType $type,
        private readonly ?PluginBase $plugin = null
    ){
        $this->dialect = match($type){
            DialectType::SQLITE => new SqliteDialect(),
            DialectType::MYSQL => new MysqlDialect()
        };
        $this->scheduler = $plugin === null ? null : new FlushScheduler(
            static fn(int $ticks, Closure $run) : Closure => self::scheduleTask($plugin, $ticks, $run),
            fn() => $this->flushOfTheTick($plugin),
            static fn() : float => hrtime(true) / 1e9,
            fn() : bool => $this->isBackingOff()
        );
        $this->entityContext = new EntityContext(
            $this,
            fn() => $this->scheduler?->requestSoon(),
            true,
            onRetry: fn(int $ticks) => $this->scheduler?->retryAfter($ticks),
            onError: $plugin === null ? null : static function(Throwable $e) use ($plugin) : void{
                $plugin->getLogger()->logException($e);
            },
            lockGuard: $this->assertNotInsideTransactionBody(...),
            waitGuard: $this->assertNotInTransactionBody(...)
        );
    }

    /**
     * Opens a database on worker threads.
     *
     * @param mixed $config a {@link DatabaseConfig}, or the config section of the plugin as read from its config
     *                      (the sqlite file is resolved against the plugin data folder); anything else, such as a
     *                      missing section (null), is rejected
     *
     * @throws InvalidArgumentException if the config section is invalid
     */
    public static function create(PluginBase $plugin, mixed $config) : self{
        if(!$config instanceof DatabaseConfig){
            $config = DatabaseConfig::fromArray($config, $plugin->getDataFolder());
        }
        $logger = $plugin->getLogger();
        $executor = new ThreadedExecutor(
            $config,
            static function(string $message, ?Throwable $error) use ($logger) : void{
                $logger->warning($message);
                if($error !== null){
                    $logger->logException($error);
                }
            }
        );
        $database = new self($executor, $config->type, $plugin);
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
     * {@link Transaction}. A query (or a nested transaction) sent to this database from inside the body would have to
     * wait for the very transaction that is waiting for it, so it throws a LogicException instead of hanging.
     *
     * @template T
     *
     * @param Closure(Transaction) : Generator<mixed, mixed, mixed, T> $body
     *
     * @return Generator<mixed, mixed, mixed, T> the value returned by the body
     * @throws SqlException when BEGIN or COMMIT fails
     * @throws LogicException if the database is closed, or this is called from the body of a transaction
     */
    public function transaction(Closure $body) : Generator{
        $this->assertOpen();
        $slot = $this->executor->reserve();
        if($slot === null){
            $this->assertNotInsideTransactionBody();
            $waited = yield from Await::promise(function(Closure $resolve, Closure $reject) : void{
                $this->slotWaiters[] = [$resolve, $reject];
            });
            $slot = is_int($waited) ? $waited : throw new LogicException("No slot was handed over");
        }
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
            $session->finish();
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
     * @throws InvalidArgumentException if the class does not extend {@link Entity}
     * @throws LogicException if the entity class cannot be mapped to a table, or the database is closed
     */
    public function entities(string $entityClass) : EntityRepository{
        return $this->entityContext->repository($entityClass);
    }

    /**
     * Sends the unsaved changes and the queued new entities of every repository now, in one batch.
     *
     * @return Generator<mixed, mixed, mixed, void>
     * @throws EntityFlushException if an entity could not be written; it names the entities. A new entity that the
     *                              database rejected is dropped, an entity that failed because of a temporary error
     *                              (a lock timeout, a lost connection) is queued again and retried after a growing
     *                              delay, and the changes of an entity whose UPDATE was rejected stay unsaved
     */
    public function flush() : Generator{
        yield from $this->entityContext->flush();
    }

    /**
     * Blocks the server thread until every query has finished and its callback ran. Unsaved entity changes are sent
     * first. Only for shutdown or tests.
     *
     * @throws EntityFlushException if saving an entity failed, after everything else has finished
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
     * After this, the loaded entities can still be read, but changing, persisting or saving one throws a
     * LogicException.
     *
     * @throws EntityFlushException if entities could not be saved, naming them; the database is closed anyway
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
            $reject(new SqlException("The database is closed", "", null, "closed"));
        }
        if($unsaved !== []){
            throw new EntityFlushException(
                "The database was closed while " . count($unsaved) . " entities were not saved: "
                . implode(", ", array_slice($unsaved, 0, 5)) . (count($unsaved) > 5 ? " and more" : ""),
                $unsaved,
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
    private function flushOfTheTick(PluginBase $plugin) : void{
        if($this->closed){
            return;
        }
        Await::g2c($this->entityContext->flush(false), null, static function(Throwable $e) use ($plugin) : void{
            $plugin->getLogger()->logException($e);
        });
    }

    /**
     * Runs the callback after the ticks on the server thread.
     *
     * @param Closure() : void $run
     *
     * @return Closure() : void cancels the task
     */
    private static function scheduleTask(PluginBase $plugin, int $ticks, Closure $run) : Closure{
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
            throw new LogicException("The database is closed");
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
            $resume($next);
        }
    }
}
