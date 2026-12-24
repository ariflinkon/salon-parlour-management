<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something the rules of the salon do not allow. The code is for the app, the texts are for people. */
class Refused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $reason, public readonly string $bn, public readonly string $en, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($en);
    }

    public static function busy(array $details = []): self
    {
        return new self('BUSY', 'এই সময়ে স্টাফ, চেয়ার বা রুম আগে থেকেই বুক করা আছে।', 'The person, chair or room is already taken at this time.', 409, $details);
    }

    public static function package(): self
    {
        return new self('NOT_IN_PACKAGE', 'আপনার প্যাকেজে ব্রাইডাল ও হোম সার্ভিস নেই।', 'Your package does not include bridal and home service.', 403);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => ['code' => $this->reason, 'bn' => $this->bn, 'en' => $this->en] + $this->details], $this->status);
    }

    public function report(): bool
    {
        return true;                                                // expected, so it does not go into the log
    }
}
