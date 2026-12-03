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

namespace kim\present\libdb\entity\attribute;

use Attribute;

/**
 * Adds a unique index on the column. Without a group the property is unique on its own (like `#[Unique]`). Properties
 * with the same group name make one composite unique index: only the combination of their values must be unique, so
 * `#[UniqueIndex("home")]` on `owner` and `name` allows each owner to have one home of each name. The attribute can be
 * repeated to put a property in several groups.
 */
#[Attribute(Attribute::TARGET_PROPERTY|Attribute::IS_REPEATABLE)]
final class UniqueIndex{
    /** @param string|null $group name that ties the properties of one composite index together, null for a single-column index */
    public function __construct(public readonly ?string $group = null){}
}
