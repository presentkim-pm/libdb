<?php

declare(strict_types=1);

// Packs a plugin folder (plugin.yml, resources/, src/ and vendor/) into a .phar that PocketMine-MP can load.
// Usage: php -d phar.readonly=0 build.php <plugin folder> <output.phar>
$folder = $argv[1] ?? "";
$output = $argv[2] ?? "";
if($folder === "" || !str_ends_with($output, ".phar")){
    fwrite(STDERR, "Usage: php -d phar.readonly=0 build.php <plugin folder> <output.phar>\n");
    exit(1);
}
$root = realpath($folder);
if($root === false || !is_file($root . "/plugin.yml")){
    fwrite(STDERR, "There is no plugin.yml in " . $folder . "\n");
    exit(1);
}
if(is_file($output)){
    unlink($output);
}
$phar = new Phar($output);
$phar->startBuffering();
$phar->buildFromDirectory($root);
$phar->stopBuffering();
echo $output . ": " . count($phar) . " files, plugin.yml and vendor/autoload.php included: "
    . (isset($phar["plugin.yml"]) && isset($phar["vendor/autoload.php"]) ? "yes" : "no") . "\n";
