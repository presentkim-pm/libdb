<?php

/**
 * Micro-benchmark of libdb on SQLite or MySQL, for docs/performance.md: what the library costs on top of the database,
 * measured with `Database::createDirect()` (no worker threads, no inter-thread copy: a real server adds the thread
 * hand-over, which these numbers do not include).
 *
 *   php tools/benchmark.php                    SQLite: prints a markdown report
 *   php tools/benchmark.php --quick            fewer iterations, for a smoke test
 *   php tools/benchmark.php --mysql            MySQL instead of SQLite (the table `bench_players` of the schema is
 *                                              dropped and created)
 *
 * `--mysql` reads the same environment variables as tests/TestDatabase.php: LIBDB_MYSQL_HOST (default 127.0.0.1),
 * LIBDB_MYSQL_USER (root), LIBDB_MYSQL_PASSWORD (empty) and LIBDB_MYSQL_SCHEMA (libdb_test). It needs ext-mysqli and
 * a schema that exists. The MySQL numbers include the network round trip to that server.
 *
 * Each scenario runs several rounds and reports the median. The numbers are indicative: they depend on the CPU, the
 * PHP build (opcache and JIT are off for the CLI by default) and the SQLite version, so compare scenarios with each
 * other, not with another machine.
 */

declare(strict_types=1);

namespace kim\present\libdb\bench;

use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\DatabaseConfig;
use kim\present\libdb\entity\attribute\AutoIncrement;
use kim\present\libdb\entity\attribute\Id;
use kim\present\libdb\entity\attribute\Index;
use kim\present\libdb\entity\attribute\TableName;
use kim\present\libdb\entity\attribute\Unique;
use kim\present\libdb\entity\attribute\Varchar;
use kim\present\libdb\entity\Entity;
use kim\present\libdb\entity\EntityRepository;
use kim\present\libdb\schema\Column;
use kim\present\libdb\schema\Table;
use SOFe\AwaitGenerator\Await;
use Throwable;

require dirname(__DIR__) . "/vendor/autoload.php";

#[TableName("bench_players")]
final class BenchPlayer extends Entity{
    #[Id, AutoIncrement]
    public int $id;
    #[Varchar(32), Unique]
    public string $name;
    #[Index]
    public int $coins = 0;
    /** not indexed */
    public int $score = 0;
}

final class BenchTable extends Table{
    /** @var Column<int> */
    public readonly Column $id;
    /** @var Column<string> */
    public readonly Column $name;
    /** @var Column<int> */
    public readonly Column $coins;
    /** @var Column<int> */
    public readonly Column $score;

    public function __construct(){
        parent::__construct("bench_players");
        $this->id = $this->integer("id")->primaryKey()->autoIncrement();
        $this->name = $this->varchar("name", 32)->unique();
        $this->coins = $this->integer("coins")->default(0);
        $this->score = $this->integer("score")->default(0);
    }
}

/**
 * Runs a coroutine on a direct database, which finishes synchronously.
 *
 * @template T
 *
 * @param Generator<mixed, mixed, mixed, T> $generator
 *
 * @return T
 */
function run(Generator $generator) : mixed{
    $result = null;
    $error = null;
    $done = false;
    Await::g2c($generator, function(mixed $value) use (&$result, &$done) : void{
        $result = $value;
        $done = true;
    }, function(Throwable $e) use (&$error, &$done) : void{
        $error = $e;
        $done = true;
    });
    if($error !== null){
        throw $error;
    }
    if(!$done){
        throw new \LogicException("the coroutine did not finish synchronously");
    }
    return $result;
}

/**
 * Runs the scenario $rounds times and returns the median of the seconds per round.
 *
 * @param \Closure(int) : void $scenario receives the round number
 */
function median(int $rounds, \Closure $scenario) : float{
    $times = [];
    for($round = 0; $round < $rounds; $round++){
        $start = hrtime(true);
        $scenario($round);
        $times[] = (hrtime(true) - $start) / 1e9;
    }
    sort($times);
    return $times[intdiv(count($times), 2)];
}

function fmt(float $seconds, int $operations) : string{
    $micro = $seconds / $operations * 1e6;
    return $micro >= 1000 ? sprintf("%.2f ms", $micro / 1000) : sprintf("%.1f us", $micro);
}

/** The config of the MySQL server of a `--mysql` run, from the LIBDB_MYSQL_* variables that the tests use. */
function mysqlConfig() : DatabaseConfig{
    $env = static function(string $name, string $default) : string{
        $value = getenv($name);
        return $value === false || $value === "" ? $default : $value;
    };
    return DatabaseConfig::mysql(
        host: $env("LIBDB_MYSQL_HOST", "127.0.0.1"),
        username: $env("LIBDB_MYSQL_USER", "root"),
        password: $env("LIBDB_MYSQL_PASSWORD", ""),
        schema: $env("LIBDB_MYSQL_SCHEMA", "libdb_test")
    );
}

/** @param string $target a SQLite file name (or ":memory:"), or "mysql" for the server of mysqlConfig() */
function openDatabase(string $target) : Database{
    if($target === "mysql"){
        $db = Database::createDirect(mysqlConfig());
        run($db->raw("DROP TABLE IF EXISTS bench_players")->run());
    }else{
        $db = Database::createDirect(DatabaseConfig::sqlite($target));
    }
    run($db->entities(BenchPlayer::class)->createTable());
    return $db;
}

/** @param EntityRepository<BenchPlayer> $players */
function fill(Database $db, EntityRepository $players, int $rows) : void{
    for($i = 1; $i <= $rows; $i++){
        $player = new BenchPlayer();
        $player->name = "player" . $i;
        $player->coins = $i % 500;
        $player->score = $i;
        $players->persist($player);
    }
    run($db->flush());
}

/**
 * @return list<array{string, string, string}> scenario, time, per operation
 */
function scenarios(string $target, bool $quick) : array{
    $rows = $quick ? 1000 : 10000;
    $rounds = $quick ? 3 : 7;
    $db = openDatabase($target);
    $players = $db->entities(BenchPlayer::class);
    fill($db, $players, $rows);
    $table = new BenchTable();
    $out = [];

    // findById: the entity is loaded and held, so the identity map answers without a query
    $held = [];
    for($i = 1; $i <= 100; $i++){
        $held[] = run($players->findById($i));
    }
    $n = $quick ? 5000 : 50000;
    $t = median($rounds, function() use ($players, $n) : void{
        for($i = 0; $i < $n; $i++){
            run($players->findById(1 + $i % 100));
        }
    });
    $out[] = ["findById, entity already loaded (identity map hit)", fmt($t, $n), "per call"];

    $n = $quick ? 500 : 5000;
    $t = median($rounds, function() use ($players, $n, $rows) : void{
        for($i = 0; $i < $n; $i++){
            run($players->findById(201 + $i % ($rows - 300)));   // not held: loaded again every time
        }
    });
    $out[] = ["findById, row not loaded (query + hydrate)", fmt($t, $n), "per call"];

    $t = median($rounds, function() use ($players, $n, $rows) : void{
        for($i = 0; $i < $n; $i++){
            run($players->findById($rows + 1 + $i));
        }
    });
    $out[] = ["findById, no such row (query, null)", fmt($t, $n), "per call"];

    // 1000 updates in one flush
    $batch = [];
    foreach(run($players->findBy([], ["id" => "ASC"], 1000)) as $player){
        $batch[] = $player;
    }
    $t = median($rounds, function(int $round) use ($db, $batch) : void{
        foreach($batch as $player){
            $player->score = $player->score + 1 + $round;
        }
        run($db->flush());
    });
    $out[] = ["1000 entities changed, one flush (UPDATE per row, one batch)", fmt($t, 1000), "per entity (" . sprintf("%.1f ms", $t * 1000) . " per flush)"];
    unset($batch, $held);

    // 1000 persists, multi-row INSERT
    $next = 1000000;
    $t = median($rounds, function() use ($db, $players, &$next) : void{
        for($i = 0; $i < 1000; $i++){
            $player = new BenchPlayer();
            $player->name = "new" . (++$next);
            $player->coins = $i;
            $players->persist($player);
        }
        run($db->flush());
    });
    $out[] = ["1000 persist() calls, one flush (multi-row INSERT)", fmt($t, 1000), "per entity (" . sprintf("%.1f ms", $t * 1000) . " per flush)"];

    // reads
    $n = $quick ? 200 : 2000;
    $t = median($rounds, function() use ($db, $table, $n) : void{
        for($i = 0; $i < $n; $i++){
            run($db->select($table, $table->id, $table->name)->where($table->coins->eq($i % 500))->limit(20)->fetchAll());
        }
    });
    $out[] = ["DSL select by indexed column, 20 rows", fmt($t, $n), "per query"];

    $t = median($rounds, function() use ($db, $n) : void{
        for($i = 0; $i < $n; $i++){
            run($db->raw("SELECT id, name FROM bench_players WHERE coins = ? LIMIT 20", [$i % 500])->fetchAll());
        }
    });
    $out[] = ["raw select by indexed column, 20 rows", fmt($t, $n), "per query"];

    $t = median($rounds, function() use ($players, $n) : void{
        for($i = 0; $i < $n; $i++){
            run($players->findBy(["coins" => $i % 500], limit: 20));
        }
    });
    $out[] = ["findBy on an indexed property, 20 entities", fmt($t, $n), "per call"];

    $m = $quick ? 20 : 200;
    $t = median($rounds, function() use ($players, $m, $rows) : void{
        for($i = 0; $i < $m; $i++){
            run($players->findBy(["score" => 1 + $i % $rows], limit: 20));
        }
    });
    $out[] = ["findBy on a property WITHOUT an index, " . $rows . " rows (full scan)", fmt($t, $m), "per call"];

    $t = median(max(1, intdiv($rounds, 2)), function() use ($players) : void{
        run($players->findAll());
    });
    $out[] = ["findAll(), " . $rows . " rows hydrated into entities", sprintf("%.1f ms", $t * 1000), "per call (" . fmt($t, $rows) . " per entity)"];

    if($target === "mysql"){
        run($db->raw("DROP TABLE IF EXISTS bench_players")->run());
    }
    $db->close();
    return $out;
}

/** Memory held per loaded entity, and what is released when nothing refers to it. */
function memory(string $target) : string{
    $db = openDatabase($target);
    $players = $db->entities(BenchPlayer::class);
    fill($db, $players, 10000);
    gc_collect_cycles();
    $before = memory_get_usage();
    $held = run($players->findAll());
    $during = memory_get_usage();
    $perEntity = ($during - $before) / count($held);
    unset($held);
    gc_collect_cycles();
    $after = memory_get_usage();
    if($target === "mysql"){
        run($db->raw("DROP TABLE IF EXISTS bench_players")->run());
    }
    $db->close();
    return sprintf(
        "10000 entities loaded and held: +%.1f MB (%.0f bytes per entity); after dropping the references: %+.2f MB relative to before the load",
        ($during - $before) / 1048576,
        $perEntity,
        ($after - $before) / 1048576
    );
}

$quick = in_array("--quick", $argv, true);
$mysql = in_array("--mysql", $argv, true);
$cpu = "unknown CPU";
if(is_readable("/proc/cpuinfo") && preg_match('/model name\s*:\s*(.+)/', (string) file_get_contents("/proc/cpuinfo"), $m) === 1){
    $cpu = trim($m[1]);
}
$opcache = function_exists("opcache_get_status") && ini_get("opcache.enable_cli") ? "on" : "off";

/** @var array<string, string> $targets what to run: the target given to openDatabase() => its heading */
$targets = [];
$file = sys_get_temp_dir() . "/libdb-bench-" . getmypid() . ".sqlite";
if($mysql){
    if(!extension_loaded("mysqli")){
        fwrite(STDERR, "--mysql needs ext-mysqli\n");
        exit(1);
    }
    $probe = Database::createDirect(mysqlConfig());
    $rows = run($probe->raw("SELECT VERSION() AS version")->fetchAll());
    $version = is_array($rows) && isset($rows[0]["version"]) && is_string($rows[0]["version"]) ? $rows[0]["version"] : "unknown";
    $probe->close();
    $database = "MySQL " . $version . " (one connection, direct mode)";
    $targets["mysql"] = "MySQL";
}else{
    $database = "SQLite " . (new \SQLite3(":memory:"))->version()["versionString"];
    $targets[":memory:"] = "SQLite :memory:";
    $targets[$file] = "SQLite file (WAL, synchronous=NORMAL)";
}

echo "Machine: " . $cpu . ", " . php_uname("s") . " " . php_uname("r") . "\n";
echo "PHP " . PHP_VERSION . " (opcache " . $opcache . "), " . $database . "\n";
echo "Mode: " . ($quick ? "quick (1000 rows)" : "full (10000 rows, median of 7 rounds)") . "\n\n";

foreach($targets as $target => $label){
    echo "### " . $label . "\n\n| Scenario | Time | Unit |\n|---|---|---|\n";
    foreach(scenarios((string) $target, $quick) as [$name, $time, $unit]){
        echo "| " . $name . " | " . $time . " | " . $unit . " |\n";
    }
    echo "\n";
}
foreach(["", "-wal", "-shm"] as $suffix){
    if(file_exists($file . $suffix)){
        unlink($file . $suffix);
    }
}
echo "### Memory\n\n" . memory($mysql ? "mysql" : ":memory:") . "\n";
