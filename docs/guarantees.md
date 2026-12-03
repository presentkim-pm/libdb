# Guarantees at a glance

**What you will learn:** every promise libdb makes about threads, ordering, transactions, entity writes, failures,
shutdown, several servers and TLS, in one table: whether it is **guaranteed**, where it is explained, and which test (or
CI job) proves it. A row without a test says so.

How to read the columns:

- **Guaranteed**: `yes` is a promise of the [stability policy](stability.md#the-public-api). `no` is something you must not
  rely on (the page says what to do instead). `partly` has a condition, named in the row.
- **Proof**: the test class and method, `CI job` for the jobs of
  [`ci.yml`](https://github.com/presentkim-pm/libdb/blob/main/.github/workflows/ci.yml), and **none** when the
  statement follows from the code and the page only argues it. Tests of the `mysql` group run in the MySQL jobs
  and are skipped on SQLite.

## Threads and ordering

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| `Database`, `Transaction`, repositories and entities are used from the server thread only; callbacks and your `yield from` continuations run there | yes | [Transactions: Threads](transactions.md#threads) | CI job "Real server (PocketMine)" (`tests/server/run.sh`: worker threads, tick flush, `async()`) |
| Queries that you `yield from` one after the other run in that order | yes (it follows from awaiting) | [Transactions: Ordering](transactions.md#ordering) | no test asserts the general rule; `EntityIntegrityTest::testFindersWaitForTheInsertInFlight` (stepped executor) shows a finder waiting for the write before it, and `DatabaseDirectTest::testSecondTransactionWaitsForTheFirst` a transaction waiting for another |
| Two queries started without waiting run in start order on a MySQL pool | **no** | [Transactions: Ordering](transactions.md#ordering) | none (documented as not guaranteed; `yield from` the first, or use a transaction) |
| A transaction sees everything queued before it | yes | [Transactions: Ordering](transactions.md#ordering) | `EntityConcurrencyTest::testACommittedTransactionIsNotOverwrittenByTheFlushQueuedBeforeIt` |
| A finder sees your own unsent entity changes (it sends them first) | yes | [Entities: Guarantees](entities.md#guarantees) | `EntityIntegrityTest::testTheQueryOfARepositorySeesQueuedEntities`, `testFindersWaitForTheInsertInFlight` |
| Raw queries and the DSL see unsent entity changes | **no** | [Entities: Guarantees](entities.md#guarantees) | none (call `flush()` first) |

## Transactions

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| Commit when the body returns, rollback and rethrow when it throws | yes | [Transactions](transactions.md) | `DatabaseDirectTest::testTransactionCommits`, `testTransactionRollsBackAndRethrows`, `testFailedStatementRollsBackTheTransaction`; `DocsSnippetsTest::testTheSpendExampleRollsBackAndTheExceptionReachesTheCaller` |
| `$tx` cannot be used after the transaction ended | yes | [Transactions](transactions.md) | `DatabaseDirectTest::testTransactionCannotBeUsedAfterItFinished` |
| `$db->transaction()` inside a transaction body always throws `LogicException` | yes | [Transactions](transactions.md) | `DatabaseLifecycleTest::testNestedTransactionThrowsInsteadOfHanging` (one connection), `testNestedTransactionThrowsEvenWhenAnotherConnectionIsFree` (a free connection) |
| A query, finder or flush on `$db` that would wait for the running transaction throws instead of hanging | yes | [Transactions](transactions.md) | `DatabaseLifecycleTest::testQueryOnTheDatabaseInsideATransactionBodyThrowsInsteadOfHanging`, `testBatchOnTheDatabaseInsideATransactionBodyThrows`; `EntityConcurrencyTest::testAFlushOrAnotherRepositoryCallInTheBodyThrowsAtTheEntryPoint` |
| A query on `$db` that finds a **free** MySQL connection runs outside the transaction | **no** (a hazard, not a feature) | [Transactions](transactions.md) | none: libdb cannot tell it from a query of another coroutine. Use `$tx` |
| A failure of the entity batch before `COMMIT` rolls back and is thrown from `transaction()`, not into the body | yes | [Transactions: Failures](transactions.md#failures-inside-a-transaction) | `EntityFeatureTest::testAFailureOfTheBatchBeforeCommitIsThrownFromTransactionNotIntoTheBody` |
| A deadlock (1213) or a lost connection poisons the transaction: later statements and `COMMIT` fail, nothing runs in autocommit | yes | [Transactions: Failures](transactions.md#failures-inside-a-transaction) | `ConnectionStateTest::testALostConnectionPoisonsTheTransactionUntilItIsRolledBack`, `testADeadlockPoisonsTheTransactionLikeALostConnection` |
| Rollback restores the entities the transaction touched | yes | [Entities](entities.md#entities-in-transactions) | `EntityIntegrityTest::testARolledBackTransactionRestoresTheValues`, `testARolledBackRemoveBringsTheEntityBack` |
| SQLite takes the write lock at `BEGIN` (`BEGIN IMMEDIATE`), MySQL uses the isolation level of the server | yes | [Transactions: Isolation](transactions.md#isolation-and-locks) | none (the `BEGIN` text is not asserted by a test) |
| A transaction has a time limit | **no** | [Transactions: How long](transactions.md#how-long-can-a-transaction-last) | none. Bounded per statement by `read-timeout`, per lock wait by `innodb_lock_wait_timeout`; not between statements |
| The queue limit never rejects the statements of a running transaction | yes | [Configuration](configuration.md#queue-limit) | `ConnectionStateTest::testTheQueueLimitNeverRejectsWorkOfAReservedSlot` |

## Entity writes

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| A change is sent by the **tick flush**: a task that runs at the start of the next tick, and everything changed before it runs shares one batch, changed columns only | yes | [Entities: Guarantees](entities.md#guarantees) | `EntityConcurrencyTest::testAChangeSchedulesOneTaskWithADelayOfZeroTicksAndEveryChangeBeforeItRunsSharesIt` (the task has a delay of 0 ticks; that PocketMine runs it at the start of the next tick is the behaviour of its scheduler, seen in the "Real server" job: the property change of `runDialect` is not visible in the same tick and is visible three ticks later); `EntityTest::testFlushSendsOnlyChangedColumnsInOneBatch`, `testPersistAndFlushInsertManyRowsWithIds` |
| A rejected row does not block the rest; it is dropped (INSERT) or reverted (UPDATE) and named | yes | [Errors: When a flush fails](errors.md#when-a-flush-fails) | `EntityTest::testAFailedInsertDoesNotBlockTheOtherWrites`, `EntityIntegrityTest::testARejectedUpdateIsRevertedAndNeverBlocksLaterFlushes` |
| A temporary failure keeps the work and retries with a growing delay (20, 40, 80, at most 100 ticks) | yes | [Errors: When a flush fails](errors.md#when-a-flush-fails) | `EntityIntegrityTest::testATemporaryFailureQueuesInsertsAgainWithGrowingDelay`, `testATemporaryFailureKeepsChangesAndRetriesThem`; `EntityConcurrencyTest::testANewChangeDuringTheBackoffBringsTheFlushForwardButNotToTheNextTick` |
| An INSERT of unknown outcome is dropped and named, never repeated | yes | [Errors: Outcome unknown](errors.md#outcome-unknown) | `EntityIntegrityTest::testAnInsertWithUnknownOutcomeIsDroppedAndReported` |
| An UPDATE of a `#[Counter]` or `#[Version]` entity of unknown outcome is reverted in memory and not sent again | yes | [Errors](errors.md#an-unknown-outcome-for-counters-and-versions) | `EntityFeatureTest::testAnUpdateOfACounterWithAnUnknownOutcomeIsRevertedAndNotSentAgain` |
| libdb's own multi-row statements stay below the parameter limit of the database (999 on SQLite before 3.32) | yes | [Dialects](dialects.md#sqlite-and-mysql-differences) | `ParamLimitTest` (the old limit is simulated; no CI job runs a real SQLite older than 3.32) |
| Your own `IN` lists and raw SQL are split below the parameter limit | **no** | [Dialects](dialects.md#sqlite-and-mysql-differences) | none (libdb sends what you wrote) |
| Unsent changes survive a crash of the server | **no** | [Entities: When is SQL sent](entities.md#when-is-sql-sent) | none (a batch is written whole or not at all; the unsent ones are lost). `save()` what must not be lost |

## Errors and retries

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| Every failure is a `DatabaseException` (or an `InvalidArgumentException` / `LogicException` for misuse) | yes | [Errors: The hierarchy](errors.md#the-hierarchy) | `SqlExceptionTest::testEveryFailureIsADatabaseException` |
| `isTransient()`, `isOutcomeUnknown()` and `isUniqueViolation()` classify the codes of the table | yes | [Errors: Error codes](errors.md#error-codes-at-a-glance) | `SqlExceptionTest::testSqliteCodes`, `testMysqlCodes`, `testIsUniqueViolation`, `testRealUniqueViolationOnSqlite` |
| An outcome-unknown error is never also transient | yes | [Errors: Outcome unknown](errors.md#outcome-unknown) | `SqlExceptionTest::testMysqlCodes` |
| libdb never re-runs your transaction body; the retry loop is yours | yes | [Transactions: Retrying](transactions.md#retrying) | `DocsSnippetsTest::testTheRetryLoopRunsATransientFailureAgainAndNothingElse` and `testTheRetryLoopGivesUpAfterTheAttemptsAndKeepsThePermanentErrorsAndUnknownOutcomes` run the loop of the page; `DatabaseDirectTest::testTransactionRollsBackAndRethrows` (a failed body is rolled back and rethrown, not run again) |
| A write that finds a dead MySQL connection is not run again; only a `SELECT` outside a transaction is, once | yes | [Errors: Connection failures](errors.md#connection-failures-mysql) | `ConnectionLossPolicyTest::testDecision`; `MysqlDatabaseTest::testAWriteOnAKilledConnectionIsNotRunAgain`, `testASelectOnAKilledConnectionIsRunAgain` |
| A statement that ran into `read-timeout` is error 2013 and is not run again | yes | [Errors: Error codes](errors.md#error-codes-at-a-glance) | `ConnectionLossPolicyTest::testAReadTimeoutIsAlwaysA2013`; `MysqlDatabaseTest::testReadTimeoutEndsAStatementThatTakesTooLong` |
| `read-timeout` (60 s) is longer than the default `innodb_lock_wait_timeout` (50 s), so a lock wait ends as the transient 1205 | yes (while you keep both defaults) | [Configuration: MySQL timeouts](configuration.md#mysql-timeouts) | `DatabaseConfigTest::testTheDefaultReadTimeoutIsLongerThanTheDefaultLockWaitOfMysql` |
| The recipe for a lost `COMMIT` (idempotency key) moves coins exactly once | yes | [Errors: After an outcome-unknown write](errors.md#what-to-do-after-an-outcome-unknown-write) | `DocsSnippetsTest::testALostCommitThatWasAppliedIsRecognisedByTheRowOfTheOperation`, `testALostCommitThatWasNotAppliedIsRunAgainWithTheSameKeyAndHappensOnce`, `testRepeatingACommittedOperationFailsWithAUniqueViolationAndMovesNothing` |

## Shutdown

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| `close()` flushes unsaved entities, waits for the queries and closes the connections | yes | [Errors: Shutdown](errors.md#shutdown) | `EntityTest::testCloseFlushesPendingWork` |
| `close()` throws a `DatabaseException` naming what could not be saved, and the database is closed anyway | yes | [Errors: Shutdown](errors.md#shutdown) | `EntityIntegrityTest::testCloseNamesTheEntitiesThatCouldNotBeSaved`; `DocsSnippetsTest::testTheShutdownSnippetLogsWhatCloseThrowsAndStaysQuietOtherwise` |
| Work that waits for a connection when the database closes, and work sent afterwards, fails with `DatabaseClosedException` | yes | [Errors: Shutdown](errors.md#shutdown) | `DatabaseLifecycleTest::testCloseFailsWorkThatWaitsForASlot`; `EntityIntegrityTest::testAClosedDatabaseRefusesEntityWork` |
| A second `close()` does nothing | yes | [Errors: Shutdown](errors.md#shutdown) | `DocsSnippetsTest::testTheShutdownSnippetLogsWhatCloseThrowsAndStaysQuietOtherwise` |
| Shutdown takes at most about 4 minutes against a MySQL that accepts connections and does not answer (default timeouts) | partly (derived from `connect-timeout` and `read-timeout`) | [Errors: How long can shutdown take](errors.md#how-long-can-shutdown-take) | none (the numbers are computed from the timeouts, not measured) |

## Several servers

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| A stale `#[Version]` write is rejected and reported, the entity is reloaded | yes | [Several servers](multi-server.md#two-servers-change-the-same-row) | **two server processes:** CI job "Real server (PocketMine, PHP 8.4)", step `tests/server/run.sh multi` (both write the same row at once: exactly one `StaleEntityException`, the row is the other's); in one process: `MultiServerTest::testAStaleVersionedWriteOfServerBIsRejectedAndBIsReloaded`, `testTheStaleWriteOfServerBIsReportedByTheSaveToo` (two `Database` instances) |
| `#[Counter]` deltas of two servers add up | yes | [Several servers](multi-server.md#two-servers-change-the-same-row) | **two server processes:** the same `run.sh multi` step (100 increments each through tick flushes: the row holds 200); in one process: `MultiServerTest::testCounterDeltasOfBothServersAddUp` |
| `invalidate()`, `refresh()` and `fresh: true` see another server's write | yes (proven with two connections in one process) | [Several servers](multi-server.md#loaded-entities-are-a-cache-of-this-process) | `MultiServerTest::testInvalidateAndFreshReadsSeeTheOtherServersWrite` (two `Database` instances; no two-process test) |
| A plain finder sees another server's change | **no** (the cache is stale by design) | [Several servers](multi-server.md#loaded-entities-are-a-cache-of-this-process) | `MultiServerTest::testInvalidateAndFreshReadsSeeTheOtherServersWrite` (asserts the stale value, in one process) |
| `findOrCreate` is atomic | **no**; the unique index decides and the recipe recovers | [Several servers](multi-server.md#findorcreate-is-not-atomic) | **two server processes:** the same `run.sh multi` step (both save at once: one row, exactly one unique violation, recovered); in one process: `MultiServerTest::testFindOrCreateRacingOnAUniqueIndexOneServerLosesAndRecovers`; `DocsSnippetsTest::testLoadOrCreateReturnsTheRowThatTheOtherServerInsertedFirst` |
| `migrate()` started on two servers at once applies each step once (MySQL, with the default lock) | yes, for `lockTimeout` not `null` and both servers connected to **one MySQL server** (the lock is not replicated across Galera nodes or Group Replication members, see [Several servers](multi-server.md#schema-changes-and-migrate)); **not** if the lock is off or lost | [Schema: Two servers at once](schema.md#two-servers-at-once) | **two server processes:** the same `run.sh multi` step (both call `migrate()` at once: one applies both steps, the other waits and applies none); scripted driver: `MigrateLockTest::testMysqlTakesTheLockAroundTheStepsOnOneConnectionAndReleasesIt`, `testALockThatTheConnectionLostStopsTheMigrationBeforeTheNextStep`; two instances: `testASecondServerWaitsForTheLockThenFindsEverythingApplied` (`mysql` group) |
| `migrate()` of two processes on one SQLite file applies a step once | yes (`BEGIN IMMEDIATE` and a second look) | [Schema: Two servers at once](schema.md#two-servers-at-once) | `MigrateLockTest::testAStepThatAnotherProcessAppliedWhileThisOneWaitedForTheWriteLockIsSkipped` |
| A `migrate()` step with MySQL DDL is atomic | **no**: DDL commits at once, a step can half-apply; write it to run twice | [Schema](schema.md#mysql-ddl-commits-at-once-so-a-step-can-half-apply) | `MigrateLockTest::testTheStepThatDocsShowForRunningTwiceWorksOnMysqlAndAHalfAppliedStepRunsAgain` (`mysql` group), `DocsSnippetsTest::testTheMigrationStepThatAddsAColumnOnlyWhenItIsMissingCanRunTwice` |
| Anything else about two real PocketMine processes (a transaction finder, row locks that block, `fresh: true`, other libdb versions on the two servers, two machines) | not tested | [Several servers](multi-server.md#what-the-tests-prove-and-what-they-do-not) | none: only the four scenes of the `run.sh multi` step run in two processes, the rest in two instances in one PHP process |

## Connection and configuration

| Guarantee | Guaranteed | Where | Proof |
|-----------|:----------:|-------|-------|
| `ssl: true` verifies the server certificate against the system CA bundle and checks the host name | yes | [Configuration: TLS to MySQL](configuration.md#tls-to-mysql) | `MysqlSslTest` (choice of CA files), `DatabaseConfigTest::testMysqlNetworkOptionsAreRead`; CI job "MySQL over TLS" (`MysqlTlsTest`) |
| `ssl.ca` is the only trusted authority when given; an unrelated or missing CA refuses the connection | yes | [Configuration: TLS to MySQL](configuration.md#tls-to-mysql) | `MysqlTlsTest::testTheRightCaConnectsAndTheConnectionIsEncrypted`, `testAnUnrelatedCaIsRefused`, `testAVerifiedConnectionWithoutTheCaIsRefusedBecauseTheSystemDoesNotTrustThePrivateCa` (CI job "MySQL over TLS") |
| `verify: false` encrypts but accepts any certificate | yes, **and it is unsafe** | [Configuration: TLS to MySQL](configuration.md#tls-to-mysql) | `MysqlTlsTest::testVerifyFalseStillEncryptsButTrustsAnyCertificate` (CI job "MySQL over TLS") |
| A bad config key value is rejected, an unknown key warns | yes | [Configuration](configuration.md#the-section) | `DatabaseConfigTest` |
| A wrong password or an unreachable host is reported by the first query, not by `create()` | yes | [Errors: Where a bad config shows up](errors.md#where-a-bad-config-or-connection-shows-up) | CI job "Real server (PocketMine)" for the worker start; `MysqlSslTest::testAMissingCaFileFailsTheConnectionWithAClearMessage` for the message of a failed connect |
| Text columns that libdb creates are case-sensitive (`utf8mb4_bin` / `BINARY`) unless `#[CaseInsensitive]` | yes | [Schema: Text and collation](schema.md#text-and-collation) | `CompileTest::testCaseInsensitiveColumnsAndTheCaseSensitiveDefault`, `EntityFeatureTest::testCaseInsensitiveColumnsAndDateTimes` |
| The versions on [Compatibility](compatibility.md) are what CI runs | yes | [Compatibility](compatibility.md) | `CompatibilityDocsTest` |

## Known limitations

Gaps that cannot be closed today, and why. They are limitations of the evidence, not known bugs.

| Gap | Why it is open | What to do meanwhile |
|-----|----------------|----------------------|
| The **two-process test covers four scenes only** (`migrate()` at once, `#[Counter]`, `#[Version]`, `findOrCreate`), on **one MySQL server** on one host, on PHP 8.4 | The step starts two real PocketMine processes at the same moment, but not a Galera or Group Replication cluster, not two machines, not mixed libdb versions. The other several-servers rows (`invalidate()`, `fresh: true`, transaction finders) are proven with two `Database` instances in one PHP process, in a fixed order (`MultiServerTest`), and say so in their Proof column | Treat those rows as "tested for each ordering that the test lists", and run your own two-server test before you depend on them across servers; with Galera or Group Replication use one writer node ([MySQL](mysql.md#galera-and-group-replication)) |
| No measurement over a **real network** to MySQL (WAN or a LAN with latency) | Shared CI runners have MySQL on the same host, and adding latency (`tc netem`) needs privileges that those jobs do not have. The latency formulas on the [Performance](performance.md#network-latency-to-mysql) page are computed, not measured | Use `ping` and `onSlowQuery()` on your own setup |
| No **libasynql comparison** benchmark | A fair one needs the same server job, the same schema and the same pool sizes for both libraries, and libasynql would have to be added to CI; none exists, so [Moving from libasynql](libasynql.md#libdb-compared-with-libasynql) compares behaviour, not speed | Measure your own hot query before and after the move |
| No run on **stock PocketMine**, **MariaDB on the real-server job** (the `mysql` group runs on MariaDB in its own CI job), an **SQLite older than the one in the binary**, or a **SQLite compiled with another `SQLITE_MAX_VARIABLE_NUMBER`** | CI pins one server build and one PHP binary per job, and old SQLite builds are not in the images; the weekly job only floats the newest versions | See [Compatibility](compatibility.md); test on a copy of your server |
| `plugin reload` and **disable then enable** in one process are covered by a unit test and one step of the real-server job, not by a long-running soak | A leak over many cycles needs a long job; the static state of libdb was read through instead (see [Lifecycle](errors.md#lifecycle-disable-enable-and-reload)) | Restart the server for updates, as PocketMine recommends |

## What the proof column does not say

A green test is evidence for what it asserts, not for everything near it. The honest gaps are the rows marked **none**
and the limits on the [Several servers](multi-server.md#what-the-tests-prove-and-what-they-do-not) and
[Compatibility](compatibility.md) pages. If your plugin depends on a guarantee that has no proof here, test it in your own
setup.

## Next

- The policy behind "guaranteed": [Stability](stability.md)
- Where each guarantee is explained: [Transactions](transactions.md), [Entities](entities.md), [Errors](errors.md), [Several servers](multi-server.md)
