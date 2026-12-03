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
use kim\present\libdb\entity\EntityFlushException;
use kim\present\libdb\entity\StaleEntityException;
use kim\present\libdb\Transaction;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use SOFe\AwaitGenerator\Await;

/**
 * One of the two server processes of "tests/server/run.sh multi". Both run this class at the same time against one MySQL
 * schema (role A and role B, started by the same script, with their own data folder and port), and wait for each other at
 * the barriers: a file in the folder of env LIBDB_MULTI_SYNC per barrier and role. Each writes its own JSON result; the
 * final state of the database and the sum over both servers are checked by tests/server/assert-multi.php.
 *
 * The scenes are the claims of docs/multi-server.md: `migrate()` started on both servers at once applies each step
 * once, the `#[Counter]` deltas of both add up, two `#[Version]` writes of the same row give one StaleEntityException,
 * and two `findOrCreate()` of one unique key give one row and one handled unique violation.
 */
final class Multi{
    /** Increments of the counter per server; the final value must be twice this. */
    public const ROUNDS = 100;

    private readonly string $other;

    public function __construct(
        private readonly PluginBase $plugin,
        private readonly Database $db,
        private readonly Report $report,
        private readonly string $role,
        private readonly string $syncDir
    ){
        $this->other = $role === "A" ? "B" : "A";
    }

    /** @return Generator<mixed, mixed, mixed, void> */
    public function run() : Generator{
        $r = $this->report;
        $db = $this->db;
        $role = $this->role;
        $r->check("multi: this is server $role of two", true);
        $r->number("multi.rounds", self::ROUNDS);
        $tallies = $db->entities(MultiTally::class);
        $wallets = $db->entities(MultiWallet::class);
        $players = $db->entities(MultiPlayer::class);

        // 1. one server prepares empty tables, both wait for it
        if($role === "A"){
            foreach(["multi_log", "multi_tally", "multi_wallet", "multi_player", "libdb_migrations"] as $table){
                yield from $db->raw("DROP TABLE IF EXISTS $table")->run();
            }
            yield from $db->raw("CREATE TABLE multi_log (id INT AUTO_INCREMENT PRIMARY KEY, what VARCHAR(32) NOT NULL, role VARCHAR(8) NOT NULL)")->run();
            yield from $tallies->createTable();
            yield from $wallets->createTable();
            yield from $players->createTable();
            $tally = new MultiTally();
            $tally->id = 1;
            yield from $tallies->add($tally);
            $wallet = new MultiWallet();
            $wallet->id = 1;
            yield from $wallets->add($wallet);
        }
        yield from $this->barrier("prepared");

        // 2. migrate() on both servers at the same moment. Every step takes 2 seconds, so the one that does not get the
        // lock must wait for the other to be done with both steps and find them applied
        $ran = 0;
        $steps = [];
        foreach([1, 2] as $version){
            $steps[$version] = function(Transaction $tx) use ($version, $role, &$ran) : Generator{
                ++$ran;
                yield from $tx->raw("INSERT INTO multi_log (what, role) VALUES (:w, :r)", ["w" => "step" . $version, "r" => $role])->run();
                yield from $tx->raw("SELECT SLEEP(2)")->run();
            };
        }
        yield from $this->barrier("migrate-ready");
        $this->rendezvous("migrate-go");
        $t = hrtime(true);
        $highest = yield from $db->migrate("multi", $steps, lockTimeout: 60);
        $r->number("multi.migrate_ms", (hrtime(true) - $t) / 1e6);
        $r->number("multi.migrate_steps_run_here", $ran);
        $r->check("multi: migrate() returns the highest version on both servers", $highest === 2, "got " . var_export($highest, true));

        // 3. both count on one row, one tick at a time
        yield from $this->barrier("migrated");
        $tally = yield from $tallies->findById(1);
        $r->check("multi: the counter row is loaded", $tally instanceof MultiTally);
        if($tally instanceof MultiTally){
            yield from $this->barrier("counter-start");
            for($i = 0; $i < self::ROUNDS; ++$i){
                $tally->points += 1;
                yield from $this->ticks(1);
            }
            yield from $db->flush();
        }
        yield from $this->barrier("counter-done");
        $total = (int) (yield from $db->raw("SELECT points FROM multi_tally WHERE id = 1")->fetchValue());
        $r->number("multi.counter_total", $total);
        $r->check("multi: the counter deltas of both servers add up", $total === 2 * self::ROUNDS, "got $total, expected " . (2 * self::ROUNDS));

        // 4. both hold version 0 of one row and write it in the same moment
        $wallet = yield from $wallets->findById(1, fresh: true);
        $r->check("multi: the versioned row is loaded at version 0", $wallet instanceof MultiWallet && $wallet->version === 0);
        if($wallet instanceof MultiWallet){
            yield from $this->barrier("version-loaded");
            $this->rendezvous("version-go");
            $stale = 0;
            $wallet->note = "from " . $role;
            try{
                yield from $wallets->save($wallet);
            }catch(StaleEntityException){
                $stale = 1;
            }
            $r->number("multi.version_stale", $stale);
            $r->number("multi.version_note_after", $wallet->note);
            $r->number("multi.version_after", $wallet->version);
        }
        yield from $this->barrier("version-done");

        // 5. both look for the same unique name, find nothing, and insert it in the same moment
        $mine = yield from $players->findOrCreate(["name" => "racer"]);
        $this->rendezvous("racer-go"); // no tick passes between the find and the INSERT: the flush has not sent it
        $violations = 0;
        try{
            yield from $players->save($mine);
        }catch(EntityFlushException $e){
            if(!$e->isUniqueViolation()){
                throw $e;
            }
            $violations = 1;
            $mine = (yield from $players->findOneBy(["name" => "racer"])) ?? $mine;
        }
        $r->number("multi.unique_violations", $violations);
        $r->number("multi.player_id", $mine->id);
        $r->check("multi: the player of this server is a stored row", $players->isPersisted($mine) && $mine->id > 0);
        // the only statement that may fail is the INSERT that lost the race (the stats count it once per level: the
        // statement and the batch that held it)
        $stats = $db->getStats();
        $error = (string) $stats->lastError;
        $r->check(
            "multi: no query failed except the INSERT that lost the race",
            $violations === 0 ? $stats->queriesFailed === 0 : ($stats->queriesFailed >= 1 && str_contains($error, "Duplicate entry")),
            $stats->queriesFailed . " failed, " . $violations . " lost INSERT: " . $error
        );
        yield from $this->barrier("end");
    }

    /**
     * Waits (a tick at a time) until the other server has reached the barrier too.
     *
     * @return Generator<mixed, mixed, mixed, void>
     */
    private function barrier(string $name) : Generator{
        file_put_contents($this->syncDir . "/" . $name . "." . $this->role, "1");
        $deadline = hrtime(true) + 90_000_000_000;
        while(!is_file($this->syncDir . "/" . $name . "." . $this->other)){
            if(hrtime(true) > $deadline){
                throw new \RuntimeException("The other server did not reach barrier $name within 90 s");
            }
            yield from $this->ticks(1);
        }
    }

    /**
     * Like barrier(), but it holds the thread of this server (a few milliseconds, at most 20 s) so that no tick runs in
     * between: the statements that follow leave both servers at the same moment.
     */
    private function rendezvous(string $name) : void{
        file_put_contents($this->syncDir . "/" . $name . "." . $this->role, "1");
        $deadline = hrtime(true) + 20_000_000_000;
        while(!is_file($this->syncDir . "/" . $name . "." . $this->other)){
            if(hrtime(true) > $deadline){
                throw new \RuntimeException("The other server did not reach the rendezvous $name within 20 s");
            }
            usleep(200);
        }
    }

    /** @return Generator<mixed, mixed, mixed, void> */
    private function ticks(int $ticks) : Generator{
        yield from Await::promise(function(Closure $resolve) use ($ticks) : void{
            $this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(static function() use ($resolve) : void{
                $resolve(null);
            }), $ticks);
        });
    }
}
