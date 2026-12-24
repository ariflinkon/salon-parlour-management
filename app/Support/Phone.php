<?php

namespace App\Support;

class Phone
{
    /** A mobile number of Bangladesh as 01XXXXXXXXX, from any way of writing it, also with Bangla digits. null when it is not one. */
    public static function clean(?string $text): ?string
    {
        $digits = preg_replace('/\D+/', '', strtr((string) $text, array_combine(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], range(0, 9))));

        return preg_match('/^(?:00)?(?:88)?(01[3-9]\d{8})$/', (string) $digits, $found) ? $found[1] : null;
    }
}
