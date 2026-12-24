<?php

namespace App\Console\Commands;

use App\Support\Vault;
use Generator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The whole database in one sealed file. Shared hosting has no mysqldump for everybody, so this reads the tables itself. */
class Backup extends Command
{
    protected $signature = 'salon:backup {--keep=14 : how many days old ones are kept}';

    protected $description = 'Writes a sealed backup of all data and removes old ones';

    /** What can be made again or belongs to this server only. */
    public const LEFT_OUT = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'sqlite_sequence'];

    public function handle(): int
    {
        $folder = self::folder();
        is_dir($folder) || mkdir($folder, 0700, true);
        $path = $folder.'/salon-'.now()->format('Y-m-d-His').'.backup';
        $count = 0;
        // Everything as it was at one moment, also when somebody makes a bill meanwhile.
        DB::getDriverName() === 'sqlite' || DB::transactionLevel() > 0 || DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::transaction(function () use ($path, &$count): void {
            Vault::write($path, $this->lines($count));
        });
        // Only a file that can be read again counts, and only then do old ones go.
        $read = 0;
        foreach (Vault::read($path) as $line) {
            $read += (int) str_starts_with($line, '{"t":');
        }
        if ($read !== $count) {
            unlink($path);
            $this->error("The backup was not complete: $read of $count rows.");

            return self::FAILURE;
        }
        foreach (glob($folder.'/salon-*.backup') ?: [] as $old) {
            $old !== $path && filemtime($old) < now()->subDays(max(1, (int) $this->option('keep')))->timestamp && unlink($old);
        }
        $this->info("$count rows, ".number_format(filesize($path) / 1024, 0).' KB: '.$path);

        return self::SUCCESS;
    }

    /** @return Generator<int, string> */
    private function lines(int &$count): Generator
    {
        yield json_encode(['made_at' => now()->toIso8601String(), 'migrations' => DB::table('migrations')->orderBy('id')->pluck('migration')->all()]);
        foreach (self::tables() as $table) {
            foreach (DB::table($table)->orderBy(self::order($table))->cursor() as $row) {
                $count++;
                yield json_encode(['t' => $table, 'r' => $row], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
        }
    }

    /** @return list<string> */
    public static function tables(): array
    {
        return array_values(array_diff(array_column(Schema::getTables(DB::getDriverName() === 'sqlite' ? null : DB::getDatabaseName()), 'name'), self::LEFT_OUT));
    }

    private static function order(string $table): string
    {
        return Schema::getColumnListing($table)[0];
    }

    public static function folder(): string
    {
        return storage_path('app/backups');
    }
}
