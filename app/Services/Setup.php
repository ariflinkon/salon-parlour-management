<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ExpenseKind;
use App\Models\Member;
use App\Models\Place;
use App\Models\Salon;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Support\Defaults;
use App\Support\Phone;
use App\Support\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opens a salon: the owner, chairs and rooms, and the ready list of services of its kind, without prices. */
class Setup
{
    /** @param array{id: ?int, name: string, phone?: ?string} $owner @param array<string, mixed> $more */
    public function open(string $name, string $kind, array $owner, array $more = []): Salon
    {
        return DB::transaction(function () use ($name, $kind, $owner, $more): Salon {
            $salon = Salon::create($more + ['uuid' => (string) Str::uuid(), 'hub_user_id' => $owner['id'], 'slug' => $this->slug($name), 'kind' => $kind, 'name' => $name, 'phone' => Phone::clean($owner['phone'] ?? null), 'settings' => [], 'tv_key' => Str::random(32)]);
            Tenant::for($salon, function () use ($kind, $owner): void {
                $branch = Branch::create(['name' => 'প্রধান শাখা', 'hours' => Defaults::hours()]);
                Member::create(['branch_id' => $branch->id, 'hub_user_id' => $owner['id'], 'name' => $owner['name'], 'role' => 'owner', 'level' => 'expert', 'takes_bookings' => $kind === 'artist']);
                foreach (Defaults::places($kind) as $n => [$place, $type]) {
                    Place::create(['branch_id' => $branch->id, 'name' => $place, 'kind' => $type, 'sort' => $n]);
                }
                foreach (Defaults::EXPENSES as $n => [$bn, $en]) {
                    ExpenseKind::create(['name' => $bn, 'name_en' => $en, 'sort' => $n]);
                }
                $this->services($kind);
            });

            return $salon;
        });
    }

    public function services(string $kind): void
    {
        $sort = 0;
        foreach (Defaults::services($kind) as $name => $group) {
            $category = ServiceCategory::firstOrCreate(['name' => $name], ['name_en' => $group['en'], 'sort' => $sort++]);
            foreach ($group['services'] as $n => [$bn, $en, $work, $wait, $finish, $place, $by]) {
                Service::firstOrCreate(['service_category_id' => $category->id, 'name' => $bn], ['name_en' => $en, 'work_min' => $work, 'wait_min' => $wait, 'finish_min' => $finish, 'place' => $place, 'price_by' => $by, 'sort' => $n]);
            }
        }
    }

    private function slug(string $name): string
    {
        $base = trim(Str::limit(Str::slug($name), 40, ''), '-');
        $slug = strlen($base) >= 3 ? $base : 'salon-'.Str::lower(Str::random(6));

        return Salon::where('slug', $slug)->exists() ? "$slug-".Str::lower(Str::random(4)) : $slug;
    }
}
