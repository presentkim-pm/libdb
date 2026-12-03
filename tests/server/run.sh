#!/usr/bin/env bash
# Runs libdb on a real PocketMine-MP server (CI job "Real server (PocketMine)" runs exactly this).
#
#   tests/server/run.sh [quick|shaded|docs|multi]     default: shaded
#
# "docs" does not run the checks: it builds tests/docs/coinshomes (the plugin of docs/getting-started.md) with the exact
# commands of "Publishing your plugin", B and starts it, to prove that the packaging steps of the docs work.
#
# "multi" needs LIBDB_MYSQL_*. It builds the shaded plugin and starts TWO server processes at once (data folders data-A and
# data-B, ports 19132 and 19142), against the same MySQL schema. Each runs tests/server/plugin/src/libdbtest/Multi.php in its
# role and writes its own JSON; tests/server/assert-multi.php checks both and the final rows. This is the evidence for the
# multi-server rows of docs/guarantees.md that name the two-process test.
#
# 1. downloads (and caches) the PocketMine PHP binary, the Axolotl-PM server phar and, for "shaded", php-scoper. The
#    versions are PINNED (see "Pinned inputs" below), so that a green run says the same thing every time
# 2. builds tests/server/plugin as a phar the way docs/getting-started.md "Build it and run it" and "Publishing your plugin" describes: "quick" is the phar with
#    vendor/ (A), "shaded" runs php-scoper over src/ and vendor/ first (B)
# 3. starts the server headless; the plugin runs the checks on SQLite (and on MySQL when LIBDB_MYSQL_HOST is set),
#    writes a JSON file and stops the server
# 4. prints the result as markdown and exits 1 unless every check passed
#
# Pinned inputs (the versions that docs/compatibility.md names; change them here and there together):
#   PocketMine PHP binary  pmmp/PHP-Binaries release tag php-build-524 (the commit that pm5-php-8.4-latest and
#                          pm5-php-8.5-latest pointed to on 2026-12-03: PHP 8.4.16 and 8.5.x ZTS with pmmpthread 6.3.0)
#   server                 axolotl-pm/PocketMine-MP 5.51.3
#   php-scoper             humbug/php-scoper 0.18.20
# LIBDB_INPUTS=latest uses the floating "latest" of all three instead (the scheduled drift job of ci.yml).
#
# Environment: LIBDB_MYSQL_HOST/PORT/USER/PASSWORD/SCHEMA (optional), LIBDB_SERVER_WORK (default tests/server/.work),
# LIBDB_SERVER_TIMEOUT seconds (default 170), LIBDB_INPUTS (pinned|latest), LIBDB_PHP_MINOR (8.4|8.5, the PHP of the
# server, default 8.4), LIBDB_PHP_TAG, LIBDB_SERVER_VERSION, LIBDB_SCOPER_VERSION (override one pin), LIBDB_PHP_URL,
# LIBDB_SERVER_URL, LIBDB_SCOPER_URL (override a whole URL), LIBDB_OPCACHE=0 (run without opcache), LIBDB_JIT (the
# value of opcache.jit, e.g. tracing; the binary ships with it off).
set -euo pipefail

MODE="${1:-shaded}"
case "$MODE" in quick|shaded|docs|multi) ;; *) echo "Usage: $0 [quick|shaded|docs|multi]" >&2; exit 2 ;; esac
if [ "$MODE" = multi ] && [ -z "${LIBDB_MYSQL_HOST:-}" ]; then
    echo "multi needs a MySQL server: set LIBDB_MYSQL_HOST (and the other LIBDB_MYSQL_* variables)" >&2
    exit 2
fi

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
WORK="${LIBDB_SERVER_WORK:-$HERE/.work}"
CACHE="$WORK/cache"
TIMEOUT="${LIBDB_SERVER_TIMEOUT:-170}"
INPUTS="${LIBDB_INPUTS:-pinned}"
PHP_MINOR="${LIBDB_PHP_MINOR:-8.4}"
case "$INPUTS" in
    pinned)
        PHP_TAG="${LIBDB_PHP_TAG:-php-build-524}"
        SERVER_VERSION="${LIBDB_SERVER_VERSION:-5.51.3}"
        SCOPER_VERSION="${LIBDB_SCOPER_VERSION:-0.18.20}"
        SERVER_PATH="download/$SERVER_VERSION"
        SCOPER_PATH="download/$SCOPER_VERSION"
        ;;
    latest)
        PHP_TAG="${LIBDB_PHP_TAG:-pm5-php-$PHP_MINOR-latest}"
        SERVER_VERSION=latest
        SCOPER_VERSION=latest
        SERVER_PATH="latest/download"
        SCOPER_PATH="latest/download"
        ;;
    *) echo "LIBDB_INPUTS must be pinned or latest" >&2; exit 2 ;;
esac
PHP_URL="${LIBDB_PHP_URL:-https://github.com/pmmp/PHP-Binaries/releases/download/$PHP_TAG/PHP-$PHP_MINOR-Linux-x86_64-PM5.tar.gz}"
SERVER_URL="${LIBDB_SERVER_URL:-https://github.com/axolotl-pm/PocketMine-MP/releases/$SERVER_PATH/PocketMine-MP.phar}"
SCOPER_URL="${LIBDB_SCOPER_URL:-https://github.com/humbug/php-scoper/releases/$SCOPER_PATH/php-scoper.phar}"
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
# the files are named after what they are, so that changing a pin never reuses an older download. "latest" is fetched
# again on every run
KEY="$INPUTS-$PHP_TAG-$PHP_MINOR"
PHP_TAR="$CACHE/php-$PHP_TAG-$PHP_MINOR.tar.gz"
SERVER_PHAR="$CACHE/PocketMine-MP-$SERVER_VERSION.phar"
SCOPER_PHAR="$CACHE/php-scoper-$SCOPER_VERSION.phar"
if [ "$INPUTS" = latest ] && [ -z "${LIBDB_KEEP_CACHE:-}" ]; then
    rm -f "$PHP_TAR" "$SERVER_PHAR" "$SCOPER_PHAR"
    rm -rf "$WORK/php-$KEY"
fi
fetch "$PHP_URL" "$PHP_TAR"
fetch "$SERVER_URL" "$SERVER_PHAR"
[ "$MODE" != quick ] && fetch "$SCOPER_URL" "$SCOPER_PHAR"
PHPROOT="$WORK/php-$KEY"
if [ ! -x "$PHPROOT/bin/php7/bin/php" ]; then
    rm -rf "$PHPROOT"
    mkdir -p "$PHPROOT"
    tar xzf "$PHP_TAR" -C "$PHPROOT"
fi
PHPDIR="$PHPROOT/bin/php7"
# The binary was built in another folder: its php.ini points at an extension folder that is not here, and the
# child processes of the server (console reader) read the same ini. Point it at the right folder. opcache is
# loaded (the PM5 binaries ship it, with the JIT off); LIBDB_OPCACHE=0 removes it, LIBDB_JIT sets opcache.jit.
EXTDIR="$(ls -d "$PHPDIR"/lib/php/extensions/no-debug-zts-*)"
sed -i -e '/^extension_dir=/d' "$PHPDIR/bin/php.ini"
echo "extension_dir=$EXTDIR" >> "$PHPDIR/bin/php.ini"
if [ "${LIBDB_OPCACHE:-1}" = 0 ]; then
    sed -i -e '/^zend_extension=opcache.so/d' -e '/^opcache\./d' "$PHPDIR/bin/php.ini"
elif [ -n "${LIBDB_JIT:-}" ]; then
    sed -i -e '/^opcache\.jit=/d' "$PHPDIR/bin/php.ini"
    echo "opcache.jit=$LIBDB_JIT" >> "$PHPDIR/bin/php.ini"
fi
PHP="$PHPDIR/bin/php"
"$PHP" -v | head -1
echo "Inputs ($INPUTS): PHP binary $PHP_TAG ($PHP_MINOR), server $SERVER_VERSION, php-scoper $SCOPER_VERSION"
"$PHP" -m | grep -q pmmpthread || { echo "The PHP binary has no pmmpthread" >&2; exit 1; }

# 1b. the docs: the commands of docs/getting-started.md "Publishing your plugin", B, run on tests/docs/coinshomes ---------------------
if [ "$MODE" = docs ]; then
    LIB="$WORK/libdb"
    rm -rf "$LIB" "$WORK/docs" "$WORK/data" "$WORK/plugins"
    mkdir -p "$LIB" "$WORK/docs" "$WORK/data" "$WORK/plugins"
    cp -r "$ROOT/src" "$ROOT/composer.json" "$LIB/"
    COMPOSER="$(command -v composer)"
    composer(){ "$PHP" "$COMPOSER" "$@"; }
    php-scoper(){ "$PHP" "$SCOPER_PHAR" "$@"; }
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
    (sleep 25; echo stop) | timeout "$TIMEOUT" "$PHP" "$SERVER_PHAR" --no-wizard --disable-ansi --data="$WORK/data" \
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
rm -rf "$LIB" "$WORK/build" "$WORK/scoped" "$WORK/plugins" "$WORK/data" "$WORK/data-A" "$WORK/data-B" "$WORK/sync"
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
if [ "$MODE" != quick ]; then
    cp "$HERE/scoper.inc.php" "$WORK/build/"
    (cd "$WORK/build" && "$PHP" "$SCOPER_PHAR" add-prefix --output-dir="$WORK/scoped" --force --quiet)
    composer dump-autoload --working-dir="$WORK/scoped" --classmap-authoritative --no-dev
    "$PHP" -d phar.readonly=0 "$ROOT/tests/docs/packaging/build.php" "$WORK/scoped" "$PHAR"
else
    "$PHP" -d phar.readonly=0 "$ROOT/tests/docs/packaging/build.php" "$WORK/build" "$PHAR"
fi

# 3b. two servers at once (multi) ----------------------------------------------------------------------------------
if [ "$MODE" = multi ]; then
    mkdir -p "$WORK/sync"
    export LIBDB_MULTI_SYNC="$WORK/sync"
    PIDS=()
    for ROLE in A B; do
        # a server of its own: data folder, plugin folder and ports (the two share the phar and the MySQL schema)
        PORT=19132
        [ "$ROLE" = B ] && PORT=19142
        mkdir -p "$WORK/data-$ROLE" "$WORK/plugins-$ROLE"
        cp "$PHAR" "$WORK/plugins-$ROLE/"
        printf 'motd=libdb multi %s\nserver-port=%s\nserver-portv6=%s\nenable-ipv6=off\nmax-players=2\n' \
            "$ROLE" "$PORT" "$((PORT + 1))" > "$WORK/data-$ROLE/server.properties"
        rm -f "$WORK/result-multi-$ROLE.json"
        LIBDB_MULTI_ROLE="$ROLE" LIBDB_RESULT="$WORK/result-multi-$ROLE.json" \
            timeout "$TIMEOUT" "$PHP" "$SERVER_PHAR" --no-wizard --disable-ansi --data="$WORK/data-$ROLE" \
            --plugins="$WORK/plugins-$ROLE" < /dev/null > "$WORK/server-multi-$ROLE.log" 2>&1 &
        PIDS+=($!)
    done
    STATUS=0
    for PID in "${PIDS[@]}"; do
        wait "$PID" || STATUS=1
    done
    for ROLE in A B; do
        echo "=== server $ROLE (log) ==="
        cat "$WORK/server-multi-$ROLE.log"
        grep -q "Enabling LibdbServerTest" "$WORK/server-multi-$ROLE.log" || { echo "The plugin was not enabled on server $ROLE" >&2; exit 1; }
    done
    echo "server exit status: $STATUS"
    {
        echo "Inputs ($INPUTS): PHP binary \`$PHP_TAG\` ($PHP_MINOR), server \`$SERVER_VERSION\`, php-scoper \`$SCOPER_VERSION\`"
        echo
        "$PHP" "$HERE/assert-multi.php" "$WORK/result-multi-A.json" "$WORK/result-multi-B.json"
    } | tee "$WORK/result-multi.md"
    if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
        cat "$WORK/result-multi.md" >> "$GITHUB_STEP_SUMMARY"
    fi
    exit 0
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
timeout "$TIMEOUT" "$PHP" "$SERVER_PHAR" --no-wizard --disable-ansi --data="$WORK/data" --plugins="$WORK/plugins" \
    < /dev/null 2>&1 | tee "$WORK/server-$MODE.log"
STATUS="${PIPESTATUS[0]}"
set -e
echo "server exit status: $STATUS"
grep -q "Enabling LibdbServerTest" "$WORK/server-$MODE.log" || { echo "The plugin was not enabled" >&2; exit 1; }

# 4. the verdict ---------------------------------------------------------------------------------------------------
ASSERT=("$PHP" "$HERE/assert.php" "$RESULT" "$MODE")
[ -n "${LIBDB_MYSQL_HOST:-}" ] && ASSERT+=(--need-mysql)
{
    echo "Inputs ($INPUTS): PHP binary \`$PHP_TAG\` ($PHP_MINOR), server \`$SERVER_VERSION\`, php-scoper \`$SCOPER_VERSION\`"
    echo
    "${ASSERT[@]}"
} | tee "$WORK/result-$MODE.md"
if [ -n "${GITHUB_STEP_SUMMARY:-}" ]; then
    cat "$WORK/result-$MODE.md" >> "$GITHUB_STEP_SUMMARY"
fi
