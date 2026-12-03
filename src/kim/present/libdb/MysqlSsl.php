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

/**
 * TLS settings of a MySQL connection (the `ssl` section of the config).
 *
 * With `verify` on (the default) the connection is refused unless the certificate of the server is signed by a trusted
 * authority and is valid for the host name you connect to. The trusted authorities are the file `ca` when you give
 * one, and otherwise the CA bundle of the system: the `openssl.cafile` and `openssl.capath` of php.ini, or the default
 * locations of OpenSSL ({@link trustAnchors()}). A server with a self-signed or private-CA certificate therefore needs
 * its `ca` file. `verify: false` still encrypts, but accepts any certificate, so anyone between libdb and the
 * server can read and change the traffic, passwords included. Use it only for a test on a machine you trust.
 */
final readonly class MysqlSsl{
    /**
     * @param string $ca     path of the CA certificate file that signed the server certificate, "" for the CA bundle
     *                       of the system
     * @param string $cert   path of the client certificate file, "" for none
     * @param string $key    path of the client private key file, "" for none
     * @param bool   $verify whether the certificate of the server must be signed by a trusted authority and match the
     *                       host name; turning it off still encrypts the connection, but anyone in the middle can read
     *                       and change it
     */
    public function __construct(
        public string $ca = "",
        public string $cert = "",
        public string $key = "",
        public bool $verify = true
    ){}

    /**
     * Returns the files the server certificate is checked against: the CA file and the CA directory to hand to the
     * driver. `ca` wins when it is set. Without it the system bundle is used: the `openssl.cafile` / `openssl.capath`
     * of php.ini when they exist, else the default locations of the OpenSSL that PHP uses. A value is null when
     * nothing exists there, and the driver then leaves the choice to OpenSSL.
     *
     * @param array<array-key, mixed>|null $locations the result of `openssl_get_cert_locations()`, null to ask
     *
     * @return array{?string, ?string} the CA file and the CA directory
     */
    public function trustAnchors(?array $locations = null) : array{
        if($this->ca !== ""){
            return [$this->ca, null];
        }
        if($locations === null){
            $locations = function_exists("openssl_get_cert_locations") ? openssl_get_cert_locations() : [];
        }
        $file = self::firstExisting($locations, ["ini_cafile", "default_cert_file"], is_file(...));
        $dir = self::firstExisting($locations, ["ini_capath", "default_cert_dir"], is_dir(...));
        return [$file, $dir];
    }

    /**
     * @param array<array-key, mixed>                  $locations
     * @param list<string>                             $keys
     * @param callable(string) : bool                  $exists
     */
    private static function firstExisting(array $locations, array $keys, callable $exists) : ?string{
        foreach($keys as $key){
            $path = $locations[$key] ?? null;
            if(is_string($path) && $path !== "" && $exists($path)){
                return $path;
            }
        }
        return null;
    }
}
