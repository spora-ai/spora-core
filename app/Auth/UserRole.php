<?php

declare(strict_types=1);

namespace Spora\Auth;

use Delight\Auth\Role;

/**
 * Single map of every role a user can hold.
 *
 * The non-CONSOLE five are delight-im's; the last three are Spora's own bits
 * (delight-im uses 2^0…2^21, so 2^22 was the first free bit; a future
 * delight release claiming it would collide here).
 * A role present in only one map is a role the console can display but
 * the API cannot grant — that is the failure this class prevents.
 */
final class UserRole
{
    public const CONSOLE = 4194304;

    public const CREATE_GROUP = 8388608;

    public const CREATE_AGENT = 16777216;

    /**
     * @var array<string, int>
     */
    public const MAP = [
        'ADMIN' => Role::ADMIN,
        'CONSOLE' => self::CONSOLE,
        'CREATE_GROUP' => self::CREATE_GROUP,
        'CREATE_AGENT' => self::CREATE_AGENT,
        'AUTHOR' => Role::AUTHOR,
        'CONSULTANT' => Role::CONSULTANT,
        'COORDINATOR' => Role::COORDINATOR,
        'MODERATOR' => Role::MODERATOR,
    ];

    public const DEFAULT_BUNDLE = self::CONSOLE | self::CREATE_GROUP | self::CREATE_AGENT;

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_keys(self::MAP);
    }

    public static function bitFor(string $name): ?int
    {
        return self::MAP[strtoupper($name)] ?? null;
    }
}
