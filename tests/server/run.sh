#!/usr/bin/env bash
# Runs libdb on a real PocketMine-MP server (CI job "Real server (PocketMine)" runs exactly this).
#
#   tests/server/run.sh [quick|shaded|docs]     default: shaded
#
# "docs" does not run the checks: it builds tests/docs/coinshomes (the plugin of docs/getting-started.md) with the exact
# commands of section 6 B and starts it, to prove that the packaging steps of the docs work.
#
# 1. downloads (and caches) the PocketMine PHP 8.4 binary, the Axolotl-PM server phar and, for "shaded", php-scoper
# 2. builds tests/server/plugin as a phar the way docs/getting-started.md section 6 describes: "quick" is the phar with
#    vendor/ (A), "shaded" runs php-scoper over src/ and vendor/ first (B)
# 3. starts the server headless; the plugin runs the checks on SQLite (and on MySQL when LIBDB_MYSQL_HOST is set),
#    writes a JSON file and stops the server
# 4. prints the result as markdown and exits 1 unless every check passed
#
# Environment: LIBDB_MYSQL_HOST/PORT/USER/PASSWORD/SCHEMA (optional), LIBDB_SERVER_WORK (default tests/server/.work),
# LIBDB_SERVER_TIMEOUT seconds (default 170), LIBDB_PHP_URL, LIBDB_SERVER_URL, LIBDB_SCOPER_URL.
set -euo pipefail

MODE="${1:-shaded}"
case "$MODE" in quick|shaded|docs) ;; *) echo "Usage: $0 [quick|shaded|docs]" >&2; exit 2 ;; esac

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
WORK="${LIBDB_SERVER_WORK:-$HERE/.work}"
CACHE="$WORK/cache"
TIMEOUT="${LIBDB_SERVER_TIMEOUT:-170}"
PHP_URL="${LIBDB_PHP_URL:-https://github.com/pmmp/PHP-Binaries/releases/download/pm5-php-8.4-latest/PHP-8.4-Linux-x86_64-PM5.tar.gz}"
SERVER_URL="${LIBDB_SERVER_URL:-https://github.com/axolotl-pm/PocketMine-MP/releases/latest/download/PocketMine-MP.phar}"
SCOPER_URL="${LIBDB_SCOPER_URL:-https://github.com/humbug/php-scoper/releases/latest/download/php-scoper.phar}"
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1

mkdir -p "$CACHE"
fetch(){ # url, file
    if [ ! -s "$2" ]; then
        echo "Downloading $1"
        curl -fsSL --retry 3 -o "$2.part" "$1"
        mv "$2.part" "$2"
    fi
}

# 1. the tools ----------------------------------------------------------------------------------------------------
fetch "$PHP_URL" "$CACHE/php.tar.gz"
fetch "$SERVER_URL" "$CACHE/PocketMine-MP.phar"
[ "$MODE" != quick ] && fetch "$SCOPER_URL" "$CACHE/php-scoper.phar"
if [ ! -x "$WORK/php/bin/php7/bin/php" ]; then
    rm -rf "$WORK/php"
    mkdir -p "$WORK/php"
    tar xzf "$CACHE/php.tar.gz" -C "$WORK/php"
fi
PHPDIR="$WORK/php/bin/php7"
# The binary was built in another folder: its php.ini points at an extension folder that is not here, and the
# child processes of the server (console reader) read the same ini. Point it at the right folder, drop opcache.
EXTDIR="$(ls -d "$PHPDIR"/lib/php/extensions/no-debug-zts-*)"
sed -i -e '/^zend_extension=opcache.so/d' -e '/^extension_dir=/d' -e '/^opcache\./d' "$PHPDIR/bin/php.ini"
echo "extension_dir=$EXTDIR" >> "$PHPDIR/bin/php.ini"
PHP="$PHPDIR/bin/php"
"$PHP" -v | head -1
"$PHP" -m | grep -q pmmpthread || { echo "The PHP binary has no pmmpthread" >&2; exit 1; }

# 1b. the docs: the commands of docs/getting-started.md section 6 B, run on tests/docs/coinshomes ---------------------
if [ "$MODE" = docs ]; then
    LIB="$WORK/libdb"
    rm -rf "$LIB" "$WORK/docs" "$WORK/data" "$WORK/plugins"
    mkdir -p "$LIB" "$WORK/docs" "$WORK/data" "$WORK/plugins"
    cp -r "$ROOT/src" "$ROOT/composer.json" "$LIB/"
    COMPOSER="$(command -v composer)"
    composer(){ "$PHP" "$COMPOSER" "$@"; }
    php-scoper(){ "$PHP" "$CACHE/php-scoper.phar" "$@"; }
    cp -r "$ROOT/tests/docs/coinshomes" "$WORK/docs/CoinsHomes"
    cp "$ROOT/tests/docs/packaging/build.php" "$ROOT/tests/docs/packaging/scoper.inc.php" "$WORK/docs/"
    cd "$WORK/docs"
    # Step 0: the only difference to the docs is the path repository (libdb has no release to download yet)
    cat > CoinsHomes/composer.json <<JSON
{
  "name": "yourname/coinshomes",
  "repositories": [
    {"type": "path", "url": "$LIB", "options": {"symlink": false, "versions": {"presentkim/libdb": "1.0.0"}}}
  ],
  "require": {"presentkim/libdb": "1.0.0"},
  "replace": {"pocketmine/pocketmine-mp": "*"}
}
JSON
    composer install --no-dev --ignore-platform-req='ext-*' --working-dir=CoinsHomes --no-progress
    cp scoper.inc.php CoinsHomes/
    # B: the commands of the docs, in the folder of the plugin
    cd CoinsHomes
    rm -rf build && mkdir build
    cp -r plugin.yml resources src composer.json composer.lock scoper.inc.php build/
    composer install --no-dev --ignore-platform-req='ext-*' --working-dir=build --no-progress
    cd build
    php-scoper add-prefix --output-dir=../scoped --force --quiet      # reads scoper.inc.php of the current folder
    cd ..
    composer dump-autoload --working-dir=scoped --classmap-authoritative --no-dev
    "$PHP" -d phar.readonly=0 ../build.php scoped CoinsHomes.phar
    cp CoinsHomes.phar "$WORK/plugins/"
    printf 'motd=libdb docs\nserver-port=19132\nserver-portv6=19133\nenable-ipv6=off\n' > "$WORK/data/server.properties"
    LOG="$WORK/server-docs.log"
    set +e
    (sleep 25; echo stop) | timeout "$TIMEOUT" "$PHP" "$CACHE/PocketMine-MP.phar" --no-wizard --disable-ansi --data="$WORK/data" \
        --plugins="$WORK/plugins" 2>&1 | tee "$LOG"
    set -e
    grep -q "Enabling CoinsHomes" "$LOG" || { echo "CoinsHomes was not enabled" >&2; exit 1; }
    if grep -E 'CRITICAL|ERROR|SQL worker|not found' "$LOG"; then
        echo "The log of the docs plugin has errors" >&2
        exit 1
    fi
    grep -q "Disabling CoinsHomes" "$LOG" || { echo "The server did not stop cleanly" >&2; exit 1; }
    "$PHP" -r '$d = new SQLite3($argv[1]); $n = $d->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN (\"player_data\", \"home\", \"homes\")"); if($n < 2){ fwrite(STDERR, "tables missing\n"); exit(1); } echo "tables created by the shaded plugin on worker threads: $n\n";' \
        "$WORK/data/plugin_data/CoinsHomes/data.sqlite"
    echo "docs build verified"
    exit 0
fi

# 2. the plugin ----------------------------------------------------------------------------------------------------
# a clean copy of libdb (src/ only), so that Composer does not mirror vendor/ and tests/ into the plugin
LIB="$WORK/libdb"
rm -rf "$LIB" "$WORK/build" "$WORK/scoped" "$WORK/plugins" "$WORK/data"
mkdir -p "$LIB" "$WORK/plugins" "$WORK/data"
cp -r "$ROOT/src" "$ROOT/composer.json" "$LIB/"
cp -r "$HERE/plugin" "$WORK/build"
cat > "$WORK/build/composer.json" <<JSON
{
  "name": "libdb/server-test",
  "repositories": [
    {"type": "path", "url": "$LIB", "options": {"symlink": false, "versions": {"presentkim/libdb": "1.0.0"}}}
  ],
  "require": {"presentkim/libdb": "1.0.0"},
  "replace": {"pocketmine/pocketmine-mp": "*"}
}
JSON
COMPOSER="$(command -v composer)"
composer(){ "$PHP" "$COMPOSER" "$@"; }
composer install --no-dev --ignore-platform-req='ext-*' --working-dir="$WORK/build" --no-progress

PHAR="$WORK/plugins/LibdbServerTest.phar"
if [ "$MODE" = shaded ]; then
    cp "$HERE/scoper.inc.php" "$WORK/build/"
    (cd "$WORK/build" && "$PHP" "$CACHE/php-scoper.phar" add-prefix --output-dir="$WORK/scoped" --force --quiet)
    composer dump-autoload --working-dir="$WORK/scoped" --classmap-authoritative --no-dev
    "$PHP" -d phar.readonly=0 "$ROOT/tests/docs/packaging/build.php" "$WORK/scoped" "$PHAR"
else
    "$PHP" -d phar.readonly=0 "$ROOT/tests/docs/packaging/build.php" "$WORK/build" "$PHAR"
fi

# 3. the server ----------------------------------------------------------------------------------------------------
cat > "$WORK/data/server.properties" <<'PROPS'
motd=libdb test
server-port=19132
server-portv6=19133
enable-ipv6=off
max-players=2
PROPS
RESULT="$WORK/result-$MODE.json"
rm -f "$RESULT"
export LIBDB_RESULT="$RESULT"
set +e
timeout "$TIMEOUT" "$PHP" "$CACHE/PocketMine-MP.phar" --no-wizard --disable-ansi --data="$WORK/data" --plugins="$WORK/plugins" \
    < /dev/null 2>&1 | tee "$WORK/server-$MODE.log"
STATUS="${PIPESTATUS[0]}"
set -e
echo "server exit status: $STATUS"
grep -q "Enabling LibdbServerTest" "$WORK/server-$MODE.log" || { echo "The plugin was not enabled" >&2; exit 1; }

# 4. the verdict ---------------------------------------------------------------------------------------------------
ASSERT=("$PHP" "$HERE/assert.php" "$RESULT" "$MODE")
[ -n "${LIBDB_MYSQL_HOST:-}" ] && ASSERT+=(--need-mysql)
"${ASSERT[@]}" | tee "$WORK/result-$MODE.md"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    cat "$WORK/result-$MODE.md" >> "$GITHUB_STEP_SUMMARY"
fi
