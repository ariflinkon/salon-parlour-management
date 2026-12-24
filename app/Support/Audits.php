<?php

namespace App\Support;

use App\Models\Audit;

class Audits
{
    /** Writes down who did something that matters. @param array<string, mixed> $details */
    public static function note(string $action, ?string $subject = null, array $details = []): void
    {
        Audit::create(['member_id' => Tenant::member()?->id, 'action' => $action, 'subject' => $subject, 'details' => $details ?: null]);
    }
}
