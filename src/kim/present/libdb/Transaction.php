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

use Generator;
use InvalidArgumentException;
use kim\present\libdb\dialect\Dialect;
use kim\present\libdb\entity\Entity;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\query\QueryBuilderTrait;
use kim\present\libdb\query\RawQuery;
use LogicException;

/**
 * The queries of one database transaction, all running on the same connection.
 * It is handed to the body of {@link Database::transaction()} and stops working when the body ends.
 * Nested transactions are not supported.
 */
final class Transaction implements QueryRunner{
    use QueryBuilderTrait;

    /**
     * @internal created by {@link Database::transaction()}
     */
    public function __construct(private readonly TransactionSession $session){}

    /** @internal */
    public function getDialect() : Dialect{
        return $this->session->getDialect();
    }

    /**
     * Runs a compiled query on the connection of this transaction. Plugins use the builders (`raw()`, `select()`, ...)
     * instead.
     *
     * @internal
     *
     * @return Generator<mixed, mixed, mixed, QueryResult>
     * @throws SqlException when the database rejects the query
     * @throws LogicException if the transaction has already finished
     */
    public function run(CompiledQuery $query) : Generator{
        return yield from $this->session->run($query);
    }

    /**
     * Runs the queries in order on the connection of this transaction with one round trip to the worker. They are
     * part of this transaction: if one of them fails, the error is thrown and the body decides whether the
     * transaction rolls back (an uncaught error does).
     *
     * @internal
     * @param list<CompiledQuery> $queries
     *
     * @return Generator<mixed, mixed, mixed, list<QueryResult>> the result of each query, in the same order
     * @throws SqlException when the database rejects one of the queries
     * @throws LogicException if the transaction has already finished
     */
    public function runBatch(array $queries) : Generator{
        return yield from $this->session->runBatch($queries);
    }

    /**
     * Creates a raw SQL query that runs inside this transaction. Like every query of a transaction it can throw a
     * {@link SqlException} when it is run, and a LogicException once the transaction has finished.
     *
     * @param string|array<string, string>                  $sql    one SQL, or a map keyed by dialect name
     * @param array<int|string, int|float|string|bool|null|list<int|float|string|bool|null>> $params list for `?`, map for
     *                                                         `:name`; a list value expands to `(?, ?, ?)` for `IN :ids`
     *
     * @throws \InvalidArgumentException if the parameters do not match the SQL or no SQL fits the dialect
     */
    public function raw(string|array $sql, array $params = []) : RawQuery{
        return RawQuery::create($this, $sql, $params);
    }

    /**
     * Returns the repository of an entity class that runs on this transaction. It shares the loaded objects with
     * `$db->entities()`: a row that is already loaded is the same object here. What you change through this
     * repository, and the entities you persist, are written inside the transaction, in one batch right before COMMIT
     * (never at the end of the tick). If the transaction is rolled back, the entities it touched get the values they
     * had before the transaction; entities that it loaded or inserted are detached, and removed ones are alive again.
     * When it commits, nothing else is needed: the objects are the same ones.
     *
     * @template E of Entity
     *
     * @param class-string<E> $entityClass
     *
     * @return EntityRepository<E>
     * @throws InvalidArgumentException if the class does not extend {@link Entity}
     * @throws LogicException if the entity or its table cannot be used, or the transaction has finished
     */
    public function entities(string $entityClass) : EntityRepository{
        return $this->session->getEntityContext()->repository($entityClass);
    }
}
