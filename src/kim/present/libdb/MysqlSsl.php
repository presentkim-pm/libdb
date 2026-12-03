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
 * TLS settings of a MySQL connection (the `ssl` section of the config). Without `ca` the server certificate is
 * checked against nothing useful, so give the CA file whenever `verify` is on.
 */
final readonly class MysqlSsl{
    /**
     * @param string $ca     path of the CA certificate file, "" for none
     * @param string $cert   path of the client certificate file, "" for none
     * @param string $key    path of the client private key file, "" for none
     * @param bool   $verify whether the certificate of the server must be valid; turning it off still encrypts the
     *                       connection, but anyone in the middle can read it
     */
    public function __construct(
        public string $ca = "",
        public string $cert = "",
        public string $key = "",
        public bool $verify = true
    ){}
}
