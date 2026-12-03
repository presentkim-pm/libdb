<?php

declare(strict_types=1);

// Reads the JSON that the test plugin wrote, prints it as markdown and exits 1 unless every check passed.
// Usage: php assert.php <result.json> [<label>]
$file = $argv[1] ?? "";
$label = $argv[2] ?? "";
if(!is_file($file)){
    fwrite(STDERR, "No result file $file: the plugin did not finish\n");
    exit(1);
}
$result = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
if(!is_array($result) || !isset($result["checks"], $result["numbers"])){
    fwrite(STDERR, "Malformed result file $file\n");
    exit(1);
}
echo "### Real server" . ($label !== "" ? " ($label)" : "") . "\n\n";
echo $result["server"] . ", PHP " . $result["php"] . ", pmmpthread " . $result["pmmpthread"] . ", SQLite " . $result["sqlite"] . ", " . ($result["opcache"] ?? "opcache unknown") . "\n\n";
echo "| Check | Result |\n|---|---|\n";
foreach($result["checks"] as $name => $check){
    echo "| " . $name . " | " . ($check["ok"] ? "pass" : "**FAIL** " . str_replace(["\n", "|"], [" ", "/"], (string) $check["detail"])) . " |\n";
}
echo "\n| Measurement | Value |\n|---|---|\n";
foreach($result["numbers"] as $name => $value){
    echo "| " . $name . " | " . $value . (str_ends_with($name, "_ms") ? " ms" : "") . " |\n";
}
echo "\n" . $result["passed"] . " passed, " . $result["failed"] . " failed\n";
if(($argv[3] ?? "") === "--need-mysql"){
    $ran = false;
    foreach($result["checks"] as $name => $check){
        $ran = $ran || str_starts_with((string) $name, "mysql:");
    }
    if(!$ran){
        fwrite(STDERR, "The MySQL part did not run\n");
        exit(1);
    }
}
exit($result["failed"] === 0 && $result["passed"] > 0 ? 0 : 1);
