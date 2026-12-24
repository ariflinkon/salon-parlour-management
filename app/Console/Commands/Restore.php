<?php

namespace App\Console\Commands;

use App\Support\Vault;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Puts a backup into an empty database. It never writes over data that is there. */
class Restore extends Command
{
    protected $signature = 'salon:restore {file : the path of the backup}';

    protected $description = 'Reads a backup into an empty database';

    public function handle(): int
    {
        if (DB::table('salons')->exists()) {
            $this->error('This database has salons in it. Make an empty one, run "php artisan migrate" on it, and try again.');

            return self::FAILURE;
        }
        $count = 0;
        Schema::withoutForeignKeyConstraints(function () use (&$count): void {
            DB::transaction(function () use (&$count): void {
                [$table, $rows] = [null, []];
                $write = function () use (&$table, &$rows, &$count): void {
                    $rows && DB::table($table)->insert($rows);
                    $count += count($rows);
                    $rows = [];
                };
                foreach (Vault::read($this->argument('file')) as $line) {
                    $one = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                    if (! isset($one['t'])) {
                        if (isset($one['migrations']) && array_diff($one['migrations'], DB::table('migrations')->pluck('migration')->all())) {
                            throw new \RuntimeException('The backup was made with a newer version of the product. Update first.');
                        }

                        continue;
                    }
                    if ($one['t'] !== $table || count($rows) >= 200) {
                        $write();
                        $table !== $one['t'] && $one['t'] === 'platform_settings' && DB::table('platform_settings')->delete();
                        $table = $one['t'];
                    }
                    $rows[] = $one['r'];
                }
                $write();
            });
        });
        Cache::flush();
        $this->info("$count rows are back.");

        return self::SUCCESS;
    }
}
