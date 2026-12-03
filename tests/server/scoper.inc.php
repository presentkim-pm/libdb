<?php

declare(strict_types=1);

// Settings for humbug/php-scoper, the same as tests/docs/packaging/scoper.inc.php (getting-started.md, "Build it and run it" and "Publishing your plugin") with
// the namespace of the test plugin: the libraries move into "libdbtest\libs", the server and the plugin stay where they are.
return [
    "prefix" => "libdbtest\\libs",
    "exclude-namespaces" => ["pocketmine", "pmmp", "libdbtest"]
];
