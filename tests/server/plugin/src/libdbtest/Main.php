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

namespace libdbtest;

use Closure;
use Generator;
use kim\present\libdb\Database;
use kim\present\libdb\Transaction;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use SOFe\AwaitGenerator\Await;
use Throwable;

/**
 * Runs libdb on a real server: worker threads, the tick flush of entities, the packaging. It writes a JSON file
 * (env LIBDB_RESULT, or result.json in the data folder) and stops the server. See tests/server/run.sh.
 */
final class Main extends PluginBase{
    private Report $report;
    /** @var list<Database> */
    private array $databases = [];
    private bool $finished = false;

    protected function onEnable() : void{
        // libdb and await-generator are in vendor/ of the plugin, which the server does not know (getting-started.md, section 6)
        require_once $this->getFile() . "vendor/autoload.php";
        $this->report = new Report();
        $this->report->check("plugin enabled", true);
        // never let a hang block the run: the job that starts the server has its own timeout too
        $this->getScheduler()->scheduleDelayedTask(new ClosureTask(function() : void{
            $this->report->check("finished before the 150 s timeout", false);
            $this->finish();
        }), 20 * 150);
        $role = $this->env("LIBDB_MULTI_ROLE", "");
        if($role !== ""){
            $this->runMulti($role);
            return;
        }
        Await::f2c(function() : Generator{
            try{
                $this->checkClassLoading();
                yield from $this->runDialect("sqlite", ["type" => "sqlite", "sqlite" => ["file" => "data.sqlite"]], 1);
                if($this->env("LIBDB_MYSQL_HOST", "") !== ""){
                    // the same section as the "database:" part of a plugin's config.yml
                    yield from $this->runDialect("mysql", $this->mysqlConfig(), 3);
                }else{
                    $this->getLogger()->notice("LIBDB_MYSQL_HOST is not set: the MySQL part is skipped");
                }
            }catch(Throwable $e){
                $this->report->check("run did not throw", false, $e::class . ": " . $e->getMessage() . "\n" . $e->getTraceAsString());
            }
            $this->finish();
        });
    }

    /** @return array<string, mixed> the "database:" section for the MySQL server of the LIBDB_MYSQL_* variables */
    private function mysqlConfig() : array{
        return [
            "type" => "mysql",
            "mysql" => [
                "host" => $this->env("LIBDB_MYSQL_HOST", ""),
                "port" => (int) $this->env("LIBDB_MYSQL_PORT", "3306"),
                "username" => $this->env("LIBDB_MYSQL_USER", "root"),
                "password" => $this->env("LIBDB_MYSQL_PASSWORD", ""),
                "schema" => $this->env("LIBDB_MYSQL_SCHEMA", "libdb_test")
            ],
            "worker-limit" => 3
        ];
    }

    /**
     * One of the two server processes of "tests/server/run.sh multi": the scenes of {@link Multi} instead of the checks of
     * runDialect(). The checks of a server that failed to start are missing in its JSON, which assert-multi.php reports.
     */
    private function runMulti(string $role) : void{
        Await::f2c(function() use ($role) : Generator{
            try{
                $this->checkClassLoading();
                $dir = $this->env("LIBDB_MULTI_SYNC", "");
                if($dir === "" || $this->env("LIBDB_MYSQL_HOST", "") === ""){
                    throw new \RuntimeException("LIBDB_MULTI_SYNC and LIBDB_MYSQL_HOST are needed for LIBDB_MULTI_ROLE");
                }
                $db = Database::create($this, $this->mysqlConfig());
                $this->databases[] = $db;
                yield from (new Multi($this, $db, $this->report, $role, $dir))->run();
            }catch(Throwable $e){
                $this->report->check("run did not throw", false, $e::class . ": " . $e->getMessage() . "\n" . $e->getTraceAsString());
            }
            $this->finish();
        });
    }

    protected function onDisable() : void{
        foreach($this->databases as $db){
            try{
                $db->close();
            }catch(Throwable $e){
                $this->getLogger()->error("close failed: " . $e->getMessage());
            }
        }
        // the server stops by itself, so the file is written here at the latest
        $this->write();
    }

    private function checkClassLoading() : void{
        $file = (new \ReflectionClass(Database::class))->getFileName();
        $this->report->check("libdb is loaded from " . ($file === false ? "?" : (str_starts_with($file, "phar://") ? "a phar" : "the file system")), $file !== false);
        $this->report->check("SqlWorker class is declared", class_exists(\kim\present\libdb\thread\SqlWorker::class));
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function runDialect(string $label, array $config, int $workers) : Generator{
        $r = $this->report;
        $db = Database::create($this, $config);
        $this->databases[] = $db;
        $r->check("$label: Database::create() on worker threads", true);

        // the first query is the proof that the worker thread found libdb's classes (SqlWorker, JobCodec, the drivers)
        $v = yield from $db->raw("SELECT 1 AS v")->fetchValue();
        $r->check("$label: raw query ran on a worker thread (classes resolved there)", $v === 1, "got " . var_export($v, true));
        $stats = $db->getStats();
        $r->check("$label: worker count is $workers", count($stats->workerLoad) === $workers);

        foreach(["named_rows", "items", "counter"] as $table){
            yield from $db->raw("DROP TABLE IF EXISTS $table")->run();
        }

        // createTable of an entity, persist, change a property, the tick flush
        $repo = $db->entities(Counter::class);
        yield from $repo->createTable();
        $c = new Counter();
        $c->id = 1;
        $c->value = 1;
        yield from $repo->add($c);
        $r->check("$label: entity inserted by add()", ((int) (yield from $db->raw("SELECT value FROM counter WHERE id = 1")->fetchValue())) === 1);

        $c->value = 42;
        $immediate = yield from $db->raw("SELECT value FROM counter WHERE id = 1")->fetchValue();
        $r->check("$label: a property change is not sent at once (read in the same tick)", (int) $immediate === 1, "got " . var_export($immediate, true));
        yield from $this->ticks(3);
        $later = yield from $db->raw("SELECT value FROM counter WHERE id = 1")->fetchValue();
        $r->check("$label: the tick flush wrote the change (read 3 ticks later)", (int) $later === 42, "got " . var_export($later, true));

        // a DSL table, an insert, a select, a transaction that commits and one that rolls back
        $items = new Items();
        yield from $db->createMissing($items);
        yield from $db->insert($items)->set($items->name, "apple")->set($items->qty, 3)->execute();
        $rows = yield from $db->select($items)->where($items->name->eq("apple"))->fetchAll();
        $r->check("$label: DSL select", count($rows) === 1 && $rows[0]->get($items->qty) === 3, "rows: " . count($rows));

        $result = yield from $db->transaction(function(Transaction $tx) use ($items) : Generator{
            yield from $tx->insert($items)->set($items->name, "pear")->set($items->qty, 1)->execute();
            yield from $tx->update($items)->set($items->qty, $items->qty->plus(10))->where($items->name->eq("apple"))->execute();
            return 7;
        });
        $apple = yield from $db->select($items, $items->qty)->where($items->name->eq("apple"))->fetchValue();
        $r->check("$label: transaction commits", $result === 7 && $apple === 13, "result " . var_export($result, true) . ", apple " . var_export($apple, true));
        $rolledBack = false;
        try{
            yield from $db->transaction(function(Transaction $tx) use ($items) : Generator{
                yield from $tx->insert($items)->set($items->name, "plum")->set($items->qty, 1)->execute();
                throw new \DomainException("rollback me");
            });
        }catch(\DomainException){
            $rolledBack = true;
        }
        $plums = yield from $db->select($items)->where($items->name->eq("plum"))->count();
        $r->check("$label: transaction rolls back", $plums === 0, "plums $plums");
        $r->check("$label: the exception of a rolled back transaction reaches the caller", $rolledBack);

        // a raw query with parameters, async()->then, named() from a PSF file
        $row = yield from $db->raw("SELECT qty FROM items WHERE name = :n", ["n" => "pear"])->fetchOne();
        $r->check("$label: raw query with a parameter", $row !== null && (int) $row["qty"] === 1);
        $asyncValue = yield from Await::promise(function(Closure $resolve, Closure $reject) use ($db) : void{
            $db->async($db->raw("SELECT 5 AS v")->fetchValue())->then($resolve, $reject);
        });
        $r->check("$label: async()->then", $asyncValue === 5, var_export($asyncValue, true));
        $db->loadQueries([
            "sqlite" => $this->requireResource("sqlite.sql"),
            "mysql" => $this->requireResource("mysql.sql")
        ]);
        yield from $db->namedBatch("test.init");
        yield from $db->named("test.put", ["k" => "answer", "v" => 42])->execute();
        $named = yield from $db->named("test.get", ["k" => "answer"])->fetchValue();
        $r->check("$label: named() query of a PSF file", (int) $named === 42, var_export($named, true));

        // round trip of an awaited SELECT, from the call to the result
        $samples = [];
        for($i = 0; $i < 220; ++$i){
            $t = hrtime(true);
            yield from $db->raw("SELECT value FROM counter WHERE id = 1")->fetchValue();
            if($i >= 20){ // the first 20 warm up the connection
                $samples[] = (hrtime(true) - $t) / 1e6;
            }
        }
        $r->number("$label.roundtrip_median_ms", Report::median($samples));
        $r->number("$label.roundtrip_p95_ms", Report::percentile($samples, 0.95));
        $r->number("$label.roundtrip_max_ms", $samples === [] ? 0.0 : max($samples));
        $r->check("$label: round trip measured", count($samples) === 200);

        // 1000 entities: insert, then one flush of 1000 changed entities, then the tick flush path
        $many = [];
        for($i = 0; $i < 1000; ++$i){
            $e = new Counter();
            $e->id = 1000 + $i;
            $e->value = 0;
            $repo->persist($e);
            $many[] = $e;
        }
        $t = hrtime(true);
        yield from $db->flush();
        $r->number("$label.insert_flush_1000_ms", (hrtime(true) - $t) / 1e6);
        foreach($many as $e){
            $e->value = 1;
        }
        $t = hrtime(true);
        yield from $db->flush();
        $r->number("$label.update_flush_1000_ms", (hrtime(true) - $t) / 1e6);
        $sum = (int) (yield from $db->raw("SELECT SUM(value) FROM counter WHERE id >= 1000")->fetchValue());
        $r->check("$label: flush of 1000 changed entities", $sum === 1000, "sum $sum");

        foreach($many as $e){
            $e->value = 2;
        }
        $t = hrtime(true);
        $ticks = 0;
        $seen = 0;
        while($ticks < 40){
            yield from $this->ticks(1);
            ++$ticks;
            $seen = (int) (yield from $db->raw("SELECT COUNT(*) FROM counter WHERE id >= 1000 AND value = 2")->fetchValue());
            if($seen === 1000){
                break;
            }
        }
        $r->number("$label.endoftick_1000_visible_ms", (hrtime(true) - $t) / 1e6);
        $r->number("$label.endoftick_1000_visible_ticks", $ticks);
        $r->check("$label: tick flush of 1000 changed entities", $seen === 1000, "seen $seen after $ticks ticks");

        // The same on a busy server: a repeating task that busy-waits about 40 ms in every tick, like a plugin that is
        // slow or a world that is busy. Results of the workers are delivered when the running tick ends, so the task
        // also sends one SELECT from inside the busy tick: the answer is ready after the statement time, and waits for
        // the end of the tick.
        $busyTicks = 0;
        /** @var list<float> $busySamples */
        $busySamples = [];
        $busyHandler = $this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() use (&$busyTicks, &$busySamples, $db) : void{
            ++$busyTicks;
            if($busyTicks > 5 && count($busySamples) < 75){ // the first ticks settle the load
                $t = hrtime(true);
                Await::f2c(function() use ($db, $t, &$busySamples) : Generator{
                    yield from $db->raw("SELECT value FROM counter WHERE id = 1")->fetchValue();
                    $busySamples[] = (hrtime(true) - $t) / 1e6;
                });
            }
            $end = hrtime(true) + 40_000_000;
            while(hrtime(true) < $end){
            }
        }), 1);
        $busyStart = hrtime(true);
        for($i = 0; $i < 400 && count($busySamples) < 75; ++$i){
            yield from $this->ticks(1);
        }
        $r->number("$label.busy_roundtrip_median_ms", Report::median($busySamples));
        $r->number("$label.busy_roundtrip_p95_ms", Report::percentile($busySamples, 0.95));
        $r->number("$label.busy_roundtrip_max_ms", $busySamples === [] ? 0.0 : max($busySamples));

        foreach($many as $e){
            $e->value = 3;
        }
        $t = hrtime(true);
        $ticks = 0;
        $seen = 0;
        while($ticks < 40){
            yield from $this->ticks(1);
            ++$ticks;
            $seen = (int) (yield from $db->raw("SELECT COUNT(*) FROM counter WHERE id >= 1000 AND value = 3")->fetchValue());
            if($seen === 1000){
                break;
            }
        }
        $r->number("$label.busy_endoftick_1000_visible_ms", (hrtime(true) - $t) / 1e6);
        $r->number("$label.busy_endoftick_1000_visible_ticks", $ticks);
        $busyHandler->cancel();
        $busyMs = (hrtime(true) - $busyStart) / 1e6;
        $r->number("$label.busy_tick_mean_ms", $busyTicks === 0 ? 0.0 : $busyMs / $busyTicks);
        $r->check("$label: the busy task ran (about 40 ms of every tick)", $busyTicks >= 40, "ticks $busyTicks");
        $r->check("$label: awaited SELECT measured on a busy server", count($busySamples) === 75);
        $r->check("$label: tick flush of 1000 changed entities on a busy server", $seen === 1000, "seen $seen after $ticks ticks");

        $r->check("$label: no query failed", $db->getStats()->queriesFailed === 0, (string) $db->getStats()->lastError);
        $db->close();
        $r->check("$label: close() with nothing left unsaved", true);

        // disable then enable in a plugin manager is close() and create() again: new workers, nothing left over
        $again = Database::create($this, $config);
        $this->databases[] = $again;
        $v = yield from $again->raw("SELECT 1 AS v")->fetchValue();
        $r->check("$label: a second create() after close() runs a query on new workers", $v === 1, "got " . var_export($v, true));
        $r->check("$label: the second database has $workers workers of its own", count($again->getStats()->workerLoad) === $workers);
        $copy = yield from $again->entities(Counter::class)->findById(1);
        $r->check("$label: the second database finds a row the first one wrote", $copy instanceof Counter);
        $again->close();
    }

    /** @return Generator<mixed, mixed, mixed, void> */
    private function ticks(int $ticks) : Generator{
        yield from Await::promise(function(Closure $resolve) use ($ticks) : void{
            $this->getScheduler()->scheduleDelayedTask(new ClosureTask(static function() use ($resolve) : void{
                $resolve(null);
            }), $ticks);
        });
    }

    private function env(string $name, string $default) : string{
        $value = getenv($name);
        return is_string($value) && $value !== "" ? $value : $default;
    }

    /** @return string the text of a file in resources/ */
    private function requireResource(string $name) : string{
        $stream = $this->getResource($name) ?? throw new \RuntimeException("Missing resource $name");
        $text = stream_get_contents($stream);
        fclose($stream);
        return $text === false ? throw new \RuntimeException("Cannot read $name") : $text;
    }

    private function write() : void{
        file_put_contents($this->env("LIBDB_RESULT", $this->getDataFolder() . "result.json"), $this->report->toJson());
    }

    private function finish() : void{
        if($this->finished){
            return;
        }
        $this->finished = true;
        $this->write();
        $this->getLogger()->info("Result: " . $this->report->failed() . " checks failed, written. Stopping the server");
        $this->getServer()->shutdown();
    }
}
