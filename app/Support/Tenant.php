<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Member;
use App\Models\Salon;
use Closure;
use LogicException;

/** The salon this request works for. Without one, nothing of any salon can be read (App\Models\Concerns\BelongsToSalon). */
class Tenant
{
    private static ?Salon $salon = null;

    private static ?Member $member = null;

    private static ?Branch $branch = null;

    public static function use(?Salon $salon, ?Member $member = null): void
    {
        [self::$salon, self::$member, self::$branch] = [$salon, $member, null];
    }

    /** The owner looks at another branch. */
    public static function at(Branch $branch): void
    {
        self::$branch = $branch;
    }

    /** Runs something for a salon and goes back to the one before. */
    public static function for(Salon $salon, Closure $work): mixed
    {
        $before = [self::$salon, self::$member, self::$branch];
        self::use($salon);
        try {
            return $work();
        } finally {
            [self::$salon, self::$member, self::$branch] = $before;
        }
    }

    public static function salon(): Salon
    {
        return self::$salon ?? throw new LogicException('No salon is chosen.');
    }

    public static function id(): int
    {
        return self::salon()->id;
    }

    public static function member(): ?Member
    {
        return self::$member;
    }

    public static function branch(): Branch
    {
        return self::$branch ??= self::$member?->branch ?? Branch::query()->orderBy('id')->firstOrFail();
    }
}
