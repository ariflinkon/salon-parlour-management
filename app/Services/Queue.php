<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Service;
use App\Models\Token;
use App\Support\Counter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** People who walk in: a number, a guess of the wait, and the chair. */
class Queue
{
    public function __construct(private readonly Bookings $bookings) {}

    /** @param array<string, mixed> $row */
    public function add(Branch $branch, string $uuid, array $row): Token
    {
        return DB::transaction(function () use ($branch, $uuid, $row): Token {
            if ($same = Token::where('uuid', $uuid)->first()) {
                return $same;
            }
            $day = today()->format('Y-m-d');

            return Token::create($row + ['uuid' => $uuid, 'branch_id' => $branch->id, 'day' => $day, 'number' => Counter::next("token:{$branch->id}:$day")])->refresh();
        }, 4);
    }

    /** @return Collection<int, Token> */
    public static function ofDay(Branch $branch): Collection
    {
        return Token::with('customer', 'member', 'booking.items')->where('branch_id', $branch->id)->whereDate('day', today())->orderBy('number')->get();
    }

    /**
     * Minutes until each waiting person can sit down: everybody in turn gets the first free person and chair, around the bookings.
     *
     * @param  Collection<int, Token>  $tokens
     * @return array<int, int|null> by token id; null when there is no room left today
     */
    public static function waits(Branch $branch, Collection $tokens): array
    {
        $waiting = $tokens->where('status', 'waiting');
        if ($waiting->isEmpty()) {
            return [];
        }
        $services = Service::findMany($waiting->pluck('services')->flatten(1)->pluck('id')->unique())->keyBy('id');
        [$planner, $now, $waits] = [new Planner($branch, now()), now(), []];
        foreach ($waiting as $token) {
            $found = $planner->soonest(self::wanted($token, $services), $now);
            $found && $planner->take($found[1]);
            $waits[$token->id] = $found ? max(0, (int) ceil($now->diffInMinutes($found[0]))) : null;
        }

        return $waits;
    }

    /** Sits down now. The person at the counter may choose who serves and where. */
    public function start(Token $token, ?int $member, ?int $place): Token
    {
        return DB::transaction(function () use ($token, $member, $place): Token {
            $token = Token::whereKey($token->id)->lockForUpdate()->firstOrFail();
            if ($token->status !== 'waiting') {
                throw new Refused('NOT_WAITING', 'এই টোকেন আর অপেক্ষায় নেই।', 'This token is no longer waiting.', 409);
            }
            $items = array_map(fn (array $one): array => ['service_id' => $one['id'], 'length' => $one['length'] ?? '', 'member_id' => $member ?? $token->member_id, 'place_id' => null], $token->services);
            $place && $items[0]['place_id'] = $place;
            $booking = $this->bookings->create(['branch' => Branch::findOrFail($token->branch_id), 'customer' => $token->customer, 'source' => 'walkin', 'status' => 'serving', 'start' => Planner::round(now()), 'want_gender' => $token->want_gender], $items);
            $token->update(['status' => 'serving', 'booking_id' => $booking->id, 'called_at' => now()]);

            return $token;
        }, 4);
    }

    /** @return list<array{service: Service, member: ?int, gender: ?string}> */
    private static function wanted(Token $token, Collection $services): array
    {
        return collect($token->services)->filter(fn (array $one) => isset($services[$one['id']]))
            ->map(fn (array $one): array => ['service' => $services[$one['id']], 'member' => $token->member_id, 'gender' => $token->want_gender])->values()->all();
    }
}
