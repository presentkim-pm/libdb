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

namespace kim\present\libdb;

use InvalidArgumentException;

/**
 * Connection settings of a {@link Database}. Create it with {@link sqlite()} or {@link mysql()}, or from a plugin
 * config section with {@link fromArray()} (which {@link Database::create()} does for you). The object is read-only.
 *
 * The public properties are: `type`, `file` (SQLite), `host`, `port`, `username`, `password`, `schema`, `socket`,
 * `ssl`, `initCommands` (MySQL), `workers` (connections, always 1 for SQLite), `queueLimit`, `connectTimeout` and
 * `readTimeout` (seconds, MySQL) and `debugLog`. The password is hidden from `var_dump()`.
 */
final readonly class DatabaseConfig{
    private const string MEMORY_FILE = ":memory:";
    /** Spellings of the type that libasynql accepts. */
    private const array TYPE_ALIASES = ["sqlite3" => "sqlite", "sq3" => "sqlite", "mysqli" => "mysql"];
    /** The most worker threads (connections) a config may ask for. */
    public const int MAX_WORKERS = 16;
    /** The default of {@link $queueLimit}. */
    public const int DEFAULT_QUEUE_LIMIT = 10000;
    /** The default of {@link $connectTimeout}, in seconds. */
    public const int DEFAULT_CONNECT_TIMEOUT = 5;
    /** The default of {@link $readTimeout}, in seconds. */
    public const int DEFAULT_READ_TIMEOUT = 60;

    private function __construct(
        /** Which database it is: SQLite or MySQL. */
        public DialectType $type,
        /** SQLite: path of the database file, or ":memory:". Empty for MySQL. */
        public string $file,
        /** MySQL: host name or address of the server. Empty for SQLite. */
        public string $host,
        /** MySQL: port of the server. 0 for SQLite. */
        public int $port,
        /** MySQL: user name. */
        public string $username,
        /** MySQL: password. Hidden from `var_dump()`. */
        #[\SensitiveParameter]
        public string $password,
        /** MySQL: name of the database (schema). */
        public string $schema,
        /** Number of connections, each served by one worker thread: 1 for SQLite, 1 to 16 for MySQL. */
        public int $workers,
        /** The most queries that may wait for a free connection or an answer at once; more fail with a SqlException. */
        public int $queueLimit = self::DEFAULT_QUEUE_LIMIT,
        /** MySQL: seconds to wait for the server to accept a connection. */
        public int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        /** MySQL: seconds to wait for the answer to a statement, 0 for no limit. */
        public int $readTimeout = self::DEFAULT_READ_TIMEOUT,
        /** MySQL: path of a unix socket used instead of host and port, "" for TCP. */
        public string $socket = "",
        /** MySQL: TLS settings, null for a plain connection. */
        public ?MysqlSsl $ssl = null,
        /**
         * MySQL: SQL run on every new connection.
         *
         * @var list<string>
         */
        public array $initCommands = [],
        /** Whether every query is logged with its time. */
        public bool $debugLog = false
    ){}

    /**
     * Keeps the password out of var_dump() and debug output.
     *
     * @internal
     * @return array<string, mixed>
     */
    public function __debugInfo() : array{
        return [
            "type" => $this->type,
            "file" => $this->file,
            "host" => $this->host,
            "port" => $this->port,
            "username" => $this->username,
            "password" => $this->password === "" ? "" : "***",
            "schema" => $this->schema,
            "workers" => $this->workers,
            "queueLimit" => $this->queueLimit,
            "connectTimeout" => $this->connectTimeout,
            "readTimeout" => $this->readTimeout,
            "socket" => $this->socket,
            "ssl" => $this->ssl === null ? null : ["ca" => $this->ssl->ca, "cert" => $this->ssl->cert, "verify" => $this->ssl->verify],
            "initCommands" => $this->initCommands,
            "debugLog" => $this->debugLog
        ];
    }

    /**
     * Creates the config of a SQLite database. SQLite always uses a single worker.
     *
     * @param string $file       path of the database file, or ":memory:"
     * @param int    $queueLimit the most queries that may wait for a free connection, see {@link mysql()}
     * @param bool   $debugLog   whether to log every query with its time, see {@link $debugLog}
     *
     * @throws InvalidArgumentException if the file path is empty or the queue limit is below 1
     */
    public static function sqlite(
        string $file,
        int $queueLimit = self::DEFAULT_QUEUE_LIMIT,
        bool $debugLog = false
    ) : self{
        if($file === ""){
            throw new InvalidArgumentException("sqlite file must not be empty");
        }
        if($queueLimit < 1){
            throw new InvalidArgumentException("queue-limit must be at least 1");
        }
        return new self(DialectType::SQLITE, $file, "", 0, "", "", "", 1, $queueLimit, debugLog: $debugLog);
    }

    /**
     * Creates the config of a MySQL database. `worker-limit` of the config section is the `$workers` argument: each
     * worker is one connection, so keep the sum over all servers below the `max_connections` of the MySQL server.
     *
     * @param int $workers    number of connections, 1 to {@link MAX_WORKERS}
     * @param int $queueLimit the most queries that may be waiting for a free connection or an answer at the same time;
     *                        a query beyond it fails with a SqlException instead of growing the queue without bound
     * @param int         $connectTimeout seconds to wait for the server to accept a connection
     * @param int         $readTimeout    seconds to wait for the answer to a statement; a statement that takes longer
     *                                    fails with a lost connection (outcome unknown), so raise it for slow
     *                                    maintenance queries. The default (60) is longer than the default MySQL
     *                                    `innodb_lock_wait_timeout` (50), so a lock wait ends as a transient error
     *                                    1205 and not as a timeout of the client. 0 waits forever
     * @param string      $socket         path of a unix socket to connect to instead of host and port, "" for TCP
     * @param MysqlSsl|null $ssl          TLS settings, null for a plain connection. `new MysqlSsl()` verifies the server
     *                                    certificate against the CA bundle of the system
     * @param list<string> $initCommands  SQL run on every new connection, such as `SET time_zone = '+00:00'`
     * @param bool        $debugLog       whether to log every query with its time, see {@link $debugLog}
     *
     * @throws InvalidArgumentException if a value is out of range
     */
    public static function mysql(
        string $host,
        string $username,
        #[\SensitiveParameter]
        string $password,
        string $schema,
        int $port = 3306,
        int $workers = 2,
        int $queueLimit = self::DEFAULT_QUEUE_LIMIT,
        int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        int $readTimeout = self::DEFAULT_READ_TIMEOUT,
        string $socket = "",
        ?MysqlSsl $ssl = null,
        array $initCommands = [],
        bool $debugLog = false
    ) : self{
        if($host === ""){
            throw new InvalidArgumentException("mysql host must not be empty");
        }
        if($schema === ""){
            throw new InvalidArgumentException("mysql schema must not be empty");
        }
        if($port < 1 || $port > 65535){
            throw new InvalidArgumentException("mysql port must be between 1 and 65535");
        }
        if($workers < 1 || $workers > self::MAX_WORKERS){
            throw new InvalidArgumentException("worker count must be between 1 and " . self::MAX_WORKERS);
        }
        if($queueLimit < 1){
            throw new InvalidArgumentException("queue-limit must be at least 1");
        }
        if($connectTimeout < 1){
            throw new InvalidArgumentException("connect-timeout must be at least 1 second");
        }
        if($readTimeout < 0){
            throw new InvalidArgumentException("read-timeout must not be negative");
        }
        return new self(
            DialectType::MYSQL,
            "",
            $host,
            $port,
            $username,
            $password,
            $schema,
            $workers,
            $queueLimit,
            $connectTimeout,
            $readTimeout,
            $socket,
            $ssl,
            array_values($initCommands),
            $debugLog
        );
    }

    /**
     * Reads a config section shaped like the libasynql one (`type`, `sqlite`, `mysql`, `worker-limit` and
     * `queue-limit`), plus the keys of libdb listed below. The type may also be spelled `sqlite3`, `sq3` or `mysqli`.
     * The sqlite section only reads `file`, and keys of the section that does not match `type` are ignored. A key of
     * the wrong type, or a required key that is missing, is rejected with its path in the message. A key that libdb does
     * not know is ignored here; {@link unknownKeys()} finds them and {@link Database::create()} warns about them.
     *
     * @configkey type | string | required | `sqlite` or `mysql` (spellings `sqlite3`, `sq3`, `mysqli` are accepted)
     * @configkey debug-log | bool | `false` | log every query with its time, see {@link $debugLog}
     * @configkey queue-limit | int | `10000` | most queries that may wait for a free connection; beyond it a query fails with a SqlException
     * @configkey worker-limit | int | `2` | MySQL only: connections (worker threads), 1 to 16. SQLite always uses one
     * @configkey sqlite.file | string | `"data.sqlite"` | database file; a relative path is resolved against the plugin data folder and must stay inside it, `:memory:` is allowed
     * @configkey mysql.host | string | `"127.0.0.1"` | server host name or address
     * @configkey mysql.port | int | `3306` | server port, 1 to 65535
     * @configkey mysql.username | string | `"root"` | user name
     * @configkey mysql.password | string | `""` | password; put a numeric password in quotes
     * @configkey mysql.schema | string | required | database (schema) name, which must exist
     * @configkey mysql.socket | string | `""` | path of a unix socket to use instead of host and port
     * @configkey mysql.connect-timeout | int | `5` | seconds to wait for the server to accept a connection, at least 1
     * @configkey mysql.read-timeout | int | `60` | seconds to wait for the answer to a statement; 0 waits forever. Keep it above the `innodb_lock_wait_timeout` of the server (default 50)
     * @configkey mysql.ssl | bool or map | `false` | `true` for TLS that verifies the server certificate against the CA bundle of the system, or a map of the keys below
     * @configkey mysql.ssl.ca | string | `""` | path of the certificate authority file that signed the server certificate; empty uses the CA bundle of the system
     * @configkey mysql.ssl.cert | string | `""` | path of the client certificate
     * @configkey mysql.ssl.key | string | `""` | path of the client key
     * @configkey mysql.ssl.verify | bool | `true` | verify that the server certificate is signed by a trusted authority and matches the host. `false` encrypts but trusts anyone: only for tests
     * @configkey mysql.init-commands | list of string | `[]` | SQL run on every new connection, such as `SET time_zone = '+00:00'`
     *
     * @param mixed  $data       the config section (a missing `database:` key arrives here as null)
     * @param string $dataFolder folder that a relative sqlite file is resolved against; the file must stay inside it
     *
     * @throws InvalidArgumentException if a key is missing or has a wrong type, naming the key path
     */
    public static function fromArray(#[\SensitiveParameter] mixed $data, string $dataFolder) : self{
        if(!is_array($data)){
            throw new InvalidArgumentException("database section is missing or is not a map of settings");
        }
        $typeName = self::readString($data, "type", "type", null);
        $type = DialectType::tryFrom(self::TYPE_ALIASES[strtolower($typeName)] ?? strtolower($typeName))
            ?? throw new InvalidArgumentException("type must be one of sqlite, mysql, got \"$typeName\"");
        $debugLog = self::readBool($data, "debug-log", "debug-log", false);

        if($type === DialectType::SQLITE){
            $section = self::readSection($data, "sqlite", false);
            $file = self::readString($section, "file", "sqlite.file", "data.sqlite");
            if($file !== "" && $file !== self::MEMORY_FILE && !self::isAbsolute($file) && $dataFolder !== ""){
                if(self::escapesFolder($file)){
                    throw new InvalidArgumentException(
                        "sqlite.file must stay inside the data folder, use an absolute path to put it elsewhere"
                    );
                }
                $file = rtrim($dataFolder, "/\\") . DIRECTORY_SEPARATOR . $file;
            }
            $queueLimit = self::readInt($data, "queue-limit", "queue-limit", self::DEFAULT_QUEUE_LIMIT);
            return self::sqlite($file, queueLimit: $queueLimit, debugLog: $debugLog);
        }

        $section = self::readSection($data, "mysql", true);
        $workers = self::readInt($data, "worker-limit", "worker-limit", 2);
        return self::mysql(
            host: self::readString($section, "host", "mysql.host", "127.0.0.1"),
            username: self::readString($section, "username", "mysql.username", "root"),
            password: self::readPassword($section),
            schema: self::readString($section, "schema", "mysql.schema", null),
            port: self::readInt($section, "port", "mysql.port", 3306),
            workers: $workers,
            queueLimit: self::readInt($data, "queue-limit", "queue-limit", self::DEFAULT_QUEUE_LIMIT),
            connectTimeout: self::readInt($section, "connect-timeout", "mysql.connect-timeout", self::DEFAULT_CONNECT_TIMEOUT),
            readTimeout: self::readInt($section, "read-timeout", "mysql.read-timeout", self::DEFAULT_READ_TIMEOUT),
            socket: self::readString($section, "socket", "mysql.socket", ""),
            ssl: self::readSsl($section),
            initCommands: self::readStringList($section, "init-commands", "mysql.init-commands"),
            debugLog: $debugLog
        );
    }

    /**
     * Lists the keys of a config section that libdb does not read, as paths such as `worker-limt` or `mysql.hots`, so
     * that a typo does not silently fall back to a default. {@link Database::create()} logs each one as a warning;
     * {@link fromArray()} itself ignores them. Only the section of the chosen `type` is checked, because the other one
     * may stay in the file, and a section that is not a map is left to {@link fromArray()} to reject.
     *
     * @return list<string> the paths of the unknown keys, empty if there are none
     */
    public static function unknownKeys(#[\SensitiveParameter] mixed $data) : array{
        if(!is_array($data)){
            return [];
        }
        $unknown = [];
        $check = static function(array $map, string $prefix, array $known) use (&$unknown) : void{
            foreach(array_keys($map) as $key){
                if(!in_array($key, $known, true)){
                    $unknown[] = $prefix . $key;
                }
            }
        };
        $check($data, "", ["type", "sqlite", "mysql", "worker-limit", "queue-limit", "debug-log"]);
        $type = is_string($data["type"] ?? null) ? strtolower($data["type"]) : "";
        $type = self::TYPE_ALIASES[$type] ?? $type;
        $section = $data[$type] ?? null;
        if(($type === "sqlite" || $type === "mysql") && is_array($section)){
            $check($section, $type . ".", $type === "sqlite" ? ["file"] : [
                "host", "port", "username", "password", "schema", "socket", "connect-timeout", "read-timeout", "ssl",
                "init-commands"
            ]);
            if($type === "mysql" && is_array($section["ssl"] ?? null)){
                $check($section["ssl"], "mysql.ssl.", ["ca", "cert", "key", "verify"]);
            }
        }
        return $unknown;
    }

    /**
     * Returns a string that {@link fromSerialized()} turns back into an equal config, for passing into threads.
     *
     * @internal
     */
    public function toSerialized() : string{
        return serialize([
            "type" => $this->type->value,
            "sqlite" => ["file" => $this->file],
            "mysql" => [
                "host" => $this->host,
                "username" => $this->username,
                "password" => $this->password,
                "schema" => $this->schema,
                "port" => $this->port,
                "socket" => $this->socket,
                "connect-timeout" => $this->connectTimeout,
                "read-timeout" => $this->readTimeout,
                "ssl" => $this->ssl === null ? false : [
                    "ca" => $this->ssl->ca,
                    "cert" => $this->ssl->cert,
                    "key" => $this->ssl->key,
                    "verify" => $this->ssl->verify
                ],
                "init-commands" => $this->initCommands
            ],
            "worker-limit" => $this->workers,
            "queue-limit" => $this->queueLimit,
            "debug-log" => $this->debugLog
        ]);
    }

    /**
     * Restores a config from the result of {@link toSerialized()}.
     *
     * @internal
     *
     * @throws InvalidArgumentException if the string was not produced by toSerialized()
     */
    public static function fromSerialized(string $serialized) : self{
        $data = unserialize($serialized, ["allowed_classes" => false]);
        if(!is_array($data)){
            throw new InvalidArgumentException("Serialized config is malformed");
        }
        return self::fromArray($data, "");
    }

    /** Whether a relative path leaves its base folder through `..` segments. */
    private static function escapesFolder(string $path) : bool{
        $depth = 0;
        $segments = preg_split('/[\\\\\/]+/', $path);
        if($segments === false){
            return true;
        }
        foreach($segments as $segment){
            if($segment === ".."){
                if(--$depth < 0){
                    return true;
                }
            }elseif($segment !== "" && $segment !== "."){
                ++$depth;
            }
        }
        return false;
    }

    private static function isAbsolute(string $path) : bool{
        return str_starts_with($path, "/") || str_starts_with($path, "\\") || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function readSection(array $data, string $key, bool $required) : array{
        if(!array_key_exists($key, $data)){
            if($required){
                throw new InvalidArgumentException("$key is required");
            }
            return [];
        }
        $section = $data[$key];
        if(!is_array($section)){
            throw new InvalidArgumentException("$key must be a section");
        }
        return $section;
    }

    /** @param array<mixed> $data */
    private static function readString(array $data, string $key, string $path, ?string $default) : string{
        if(!array_key_exists($key, $data)){
            return $default ?? throw new InvalidArgumentException("$path is required");
        }
        $value = $data[$key];
        if(!is_string($value)){
            throw new InvalidArgumentException("$path must be a string");
        }
        return $value;
    }

    /** @param array<mixed> $data */
    private static function readInt(array $data, string $key, string $path, int $default) : int{
        if(!array_key_exists($key, $data)){
            return $default;
        }
        $value = $data[$key];
        if(!is_int($value)){
            throw new InvalidArgumentException("$path must be an integer");
        }
        return $value;
    }

    /** @param array<mixed> $data */
    private static function readBool(array $data, string $key, string $path, bool $default) : bool{
        if(!array_key_exists($key, $data)){
            return $default;
        }
        $value = $data[$key];
        if(!is_bool($value)){
            throw new InvalidArgumentException("$path must be true or false");
        }
        return $value;
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<string>
     */
    private static function readStringList(array $data, string $key, string $path) : array{
        $value = $data[$key] ?? [];
        if(!is_array($value) || !array_is_list($value)){
            throw new InvalidArgumentException("$path must be a list of SQL statements");
        }
        $list = [];
        foreach($value as $index => $item){
            if(!is_string($item) || trim($item) === ""){
                throw new InvalidArgumentException("$path.$index must be a non-empty string");
            }
            $list[] = $item;
        }
        return $list;
    }

    /** @param array<mixed> $section */
    private static function readSsl(array $section) : ?MysqlSsl{
        $value = $section["ssl"] ?? false;
        if($value === false){
            return null;
        }
        if($value === true){
            return new MysqlSsl();
        }
        if(!is_array($value)){
            throw new InvalidArgumentException("mysql.ssl must be true, false or a section with ca, cert, key and verify");
        }
        return new MysqlSsl(
            self::readString($value, "ca", "mysql.ssl.ca", ""),
            self::readString($value, "cert", "mysql.ssl.cert", ""),
            self::readString($value, "key", "mysql.ssl.key", ""),
            self::readBool($value, "verify", "mysql.ssl.verify", true)
        );
    }

    /** @param array<mixed> $section */
    private static function readPassword(array $section) : string{
        $value = $section["password"] ?? "";
        if(is_int($value)){
            throw new InvalidArgumentException(
                "mysql.password is a number, put it in quotes so that YAML keeps it as written (password: \"1234\")"
            );
        }
        if(!is_string($value)){
            throw new InvalidArgumentException("mysql.password must be a string");
        }
        return $value;
    }
}
