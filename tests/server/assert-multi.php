<?php

declare(strict_types=1);

// The verdict of "tests/server/run.sh multi": reads the JSON that each of the two server processes wrote, checks what only
// the two together can show (exactly one server applied the migration steps, the counter is the sum, exactly one stale
// write, exactly one unique violation) and reads the final rows from MySQL (env LIBDB_MYSQL_*). Prints markdown and
// exits 1 unless everything holds.
// Usage: php assert-multi.php <result-A.json> <result-B.json>

$results = [];
foreach(["A" => $argv[1] ?? "", "B" => $argv[2] ?? ""] as $role => $file){
    if(!is_file($file)){
        fwrite(STDERR, "No result file for server $role ($file): that server did not finish\n");
        exit(1);
    }
    $result = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if(!is_array($result) || !isset($result["checks"], $result["numbers"])){
        fwrite(STDERR, "Malformed result file $file\n");
        exit(1);
    }
    $results[$role] = $result;
}

echo "### Two real servers on one MySQL (multi)\n\n";
echo $results["A"]["server"] . ", PHP " . $results["A"]["php"] . ", pmmpthread " . $results["A"]["pmmpthread"] . "\n\n";

$rows = [];
$failed = 0;
$check = static function(string $name, bool $ok, string $detail = "") use (&$rows, &$failed) : void{
    $rows[] = "| " . $name . " | " . ($ok ? "pass" : "**FAIL** " . str_replace(["\n", "|"], [" ", "/"], $detail)) . " |";
    if(!$ok){
        ++$failed;
    }
};

// what each server checked on its own
foreach($results as $role => $result){
    foreach($result["checks"] as $name => $one){
        $check("server $role: $name", (bool) $one["ok"], (string) $one["detail"]);
    }
    $check("server $role: wrote at least the checks of every scene", $result["passed"] >= 10, "only " . $result["passed"] . " checks passed");
}

$number = static function(string $role, string $name) use ($results) : string|int|float|null{
    return $results[$role]["numbers"][$name] ?? null;
};

// the final rows
mysqli_report(MYSQLI_REPORT_OFF);
$env = static function(string $name, string $default) : string{
    $value = getenv($name);
    return is_string($value) && $value !== "" ? $value : $default;
};
$db = @new mysqli(
    $env("LIBDB_MYSQL_HOST", "127.0.0.1"),
    $env("LIBDB_MYSQL_USER", "root"),
    $env("LIBDB_MYSQL_PASSWORD", ""),
    $env("LIBDB_MYSQL_SCHEMA", "libdb_test"),
    (int) $env("LIBDB_MYSQL_PORT", "3306")
);
if($db->connect_errno !== 0){
    fwrite(STDERR, "Cannot read the final state: " . $db->connect_error . "\n");
    exit(1);
}
$all = static function(string $sql) use ($db) : array{
    $result = $db->query($sql);
    if(!($result instanceof mysqli_result)){
        return [];
    }
    return $result->fetch_all(MYSQLI_ASSOC);
};

// 1. migrate(): one server applied both steps, once; the other waited and found them applied
$ran = (int) $number("A", "multi.migrate_steps_run_here") + (int) $number("B", "multi.migrate_steps_run_here");
$check("migrate: the steps ran 2 times in total on both servers", $ran === 2, "ran $ran times");
$log = $all("SELECT what, role FROM multi_log ORDER BY what");
$check("migrate: multi_log holds step1 and step2 once each", array_column($log, "what") === ["step1", "step2"], json_encode($log, JSON_THROW_ON_ERROR));
$check("migrate: the same server applied both", count($log) === 2 && $log[0]["role"] === $log[1]["role"], json_encode($log, JSON_THROW_ON_ERROR));
$applied = $all("SELECT name, version FROM libdb_migrations ORDER BY version");
$check("migrate: libdb_migrations has the 2 steps once", count($applied) === 2 && $applied[0]["name"] === "multi" && (int) $applied[1]["version"] === 2, json_encode($applied, JSON_THROW_ON_ERROR));
$winner = $log[0]["role"] ?? "";
$loser = $winner === "A" ? "B" : "A";
$waited = (float) $number($loser, "multi.migrate_ms");
$check("migrate: the server that did not get the lock waited for the other (at least 2 s)", in_array($winner, ["A", "B"], true) && $waited >= 2000.0, "waited " . $waited . " ms");
$check("migrate: the server that got the lock ran both steps, the other none", in_array($winner, ["A", "B"], true) && (int) $number($winner, "multi.migrate_steps_run_here") === 2 && (int) $number($loser, "multi.migrate_steps_run_here") === 0, "winner " . $winner);

// 2. the counter: both servers added their increments
$rounds = (int) $number("A", "multi.rounds");
$points = $all("SELECT points FROM multi_tally WHERE id = 1");
$check("counter: the row holds the increments of both servers (2 x $rounds)", $rounds > 0 && count($points) === 1 && (int) $points[0]["points"] === 2 * $rounds, json_encode($points, JSON_THROW_ON_ERROR));

// 3. #[Version]: exactly one write was refused, the row is the winner's
$stale = (int) $number("A", "multi.version_stale") + (int) $number("B", "multi.version_stale");
$check("version: exactly one server got StaleEntityException", $stale === 1, "stale writes: $stale");
$wallet = $all("SELECT version, note FROM multi_wallet WHERE id = 1");
$staleRole = (int) $number("A", "multi.version_stale") === 1 ? "A" : "B";
$writer = $staleRole === "A" ? "B" : "A";
$check("version: the row is at version 1 with the note of the server whose write was accepted", count($wallet) === 1
    && (int) $wallet[0]["version"] === 1 && $wallet[0]["note"] === "from " . $writer, json_encode($wallet, JSON_THROW_ON_ERROR));
$check("version: the refused server was reloaded with the accepted row", $number($staleRole, "multi.version_note_after") === "from " . $writer
    && (int) $number($staleRole, "multi.version_after") === 1, "note " . json_encode($number($staleRole, "multi.version_note_after")) . ", version " . json_encode($number($staleRole, "multi.version_after")));

// 4. findOrCreate on a unique key: one row, one violation, both servers hold that row
$violations = (int) $number("A", "multi.unique_violations") + (int) $number("B", "multi.unique_violations");
$check("findOrCreate: exactly one server met the unique violation", $violations === 1, "violations: $violations");
$players = $all("SELECT id FROM multi_player WHERE name = 'racer'");
$check("findOrCreate: one row", count($players) === 1, json_encode($players, JSON_THROW_ON_ERROR));
$id = $players[0]["id"] ?? null;
$check("findOrCreate: both servers ended with that row", $id !== null && (int) $number("A", "multi.player_id") === (int) $id && (int) $number("B", "multi.player_id") === (int) $id, "A " . json_encode($number("A", "multi.player_id")) . ", B " . json_encode($number("B", "multi.player_id")) . ", row " . json_encode($id));

echo "| Check | Result |\n|---|---|\n" . implode("\n", $rows) . "\n";
echo "\n| Measurement | Value |\n|---|---|\n";
foreach($results as $role => $result){
    foreach($result["numbers"] as $name => $value){
        echo "| server $role: $name | " . $value . (str_ends_with($name, "_ms") ? " ms" : "") . " |\n";
    }
}
echo "\n" . (count($rows) - $failed) . " passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
