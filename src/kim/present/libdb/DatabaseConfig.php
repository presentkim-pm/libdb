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
 * Connection settings of a {@link Database}. Create it with one of the factories, or from a plugin config section.
 */
final readonly class DatabaseConfig{
    private const string MEMORY_FILE = ":memory:";
    /** The most worker threads (connections) a config may ask for. */
    public const int MAX_WORKERS = 16;
    /** The default of {@link $queueLimit}. */
    public const int DEFAULT_QUEUE_LIMIT = 10000;

    private function __construct(
        public DialectType $type,
        public string $file,
        public string $host,
        public int $port,
        public string $username,
        #[\SensitiveParameter]
        public string $password,
        public string $schema,
        public int $workers,
        public int $queueLimit = self::DEFAULT_QUEUE_LIMIT
    ){}

    /**
     * Keeps the password out of var_dump() and debug output.
     *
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
            "queueLimit" => $this->queueLimit
        ];
    }

    /**
     * Creates the config of a SQLite database. SQLite always uses a single worker.
     *
     * @param string $file    path of the database file, or ":memory:"
     * @param int    $workers ignored, kept so that both factories share a shape
     * @param int    $queueLimit the most queries that may wait for a free connection, see {@link mysql()}
     *
     * @throws InvalidArgumentException if the file path is empty or the queue limit is below 1
     */
    public static function sqlite(string $file, int $workers = 1, int $queueLimit = self::DEFAULT_QUEUE_LIMIT) : self{
        if($file === ""){
            throw new InvalidArgumentException("sqlite file must not be empty");
        }
        if($queueLimit < 1){
            throw new InvalidArgumentException("queue-limit must be at least 1");
        }
        return new self(DialectType::SQLITE, $file, "", 0, "", "", "", 1, $queueLimit);
    }

    /**
     * Creates the config of a MySQL database.
     *
     * @param int $workers    number of connections, 1 to {@link MAX_WORKERS}
     * @param int $queueLimit the most queries that may be waiting for a free connection or an answer at the same time;
     *                        a query beyond it fails with a SqlException instead of growing the queue without bound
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
        int $queueLimit = self::DEFAULT_QUEUE_LIMIT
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
        return new self(DialectType::MYSQL, "", $host, $port, $username, $password, $schema, $workers, $queueLimit);
    }

    /**
     * Reads a config section shaped like the libasynql one (`type`, `sqlite`, `mysql`, `worker-limit`, and
     * `queue-limit`).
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
        $type = DialectType::tryFrom(strtolower($typeName))
            ?? throw new InvalidArgumentException("type must be one of sqlite, mysql, got \"$typeName\"");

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
            return self::sqlite($file, queueLimit: $queueLimit);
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
            queueLimit: self::readInt($data, "queue-limit", "queue-limit", self::DEFAULT_QUEUE_LIMIT)
        );
    }

    /**
     * Returns a string that {@link fromSerialized()} turns back into an equal config, for passing into threads.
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
                "port" => $this->port
            ],
            "worker-limit" => $this->workers,
            "queue-limit" => $this->queueLimit
        ]);
    }

    /**
     * Restores a config from the result of {@link toSerialized()}.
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
