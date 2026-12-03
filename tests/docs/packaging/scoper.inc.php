<?php

declare(strict_types=1);

// Settings for humbug/php-scoper (see docs/getting-started.md, "B. A release"): the libraries move into the
// namespace "coinshomes\libs", the server's own classes and the plugin itself stay where they are.
return [
    "prefix" => "coinshomes\\libs",
    "exclude-namespaces" => ["pocketmine", "pmmp", "coinshomes"]
];
