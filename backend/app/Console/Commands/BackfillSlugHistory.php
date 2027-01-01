<?php

namespace App\Console\Commands;

use App\Services\SlugHistory;
use Illuminate\Console\Command;

class BackfillSlugHistory extends Command
{
    protected $signature = 'slugs:backfill
        {file? : JSON mapping file (default: database/data/slug-backfill-20270101.json)}
        {--apply : Write the mappings. Without it nothing is changed}';

    protected $description = 'Import verified old URLs into slug history (dry run unless --apply)';

    /** Outcomes that need no human follow-up. */
    private const OK = ['READY', 'RECORDED', 'EXISTS'];

    public function handle(): int
    {
        $file = $this->argument('file') ?: database_path('data/slug-backfill-20270101.json');
        $rows = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (! is_array($rows) || $rows === []) {
            $this->error("Cannot read mappings from {$file}");

            return self::FAILURE;
        }

        foreach ($rows as $index => $row) {
            if (
                ! is_array($row)
                || ! in_array($row['entity_type'] ?? null, SlugHistory::types(), true)
                || ! is_int($row['entity_id'] ?? null)
                || ! is_string($row['old_slug'] ?? null)
                || ! is_string($row['current_slug'] ?? null)
            ) {
                $this->error("Invalid mapping at row {$index}. Nothing was changed.");

                return self::FAILURE;
            }
        }

        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'MODE=APPLY' : 'MODE=DRY_RUN (nothing is written)');

        $counts = [];
        foreach ($rows as $row) {
            $status = SlugHistory::backfill(
                $row['entity_type'],
                $row['entity_id'],
                $row['old_slug'],
                $row['current_slug'],
                $apply,
            );
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $this->line(sprintf('%-9s %s#%d %s -> %s', $status, $row['entity_type'], $row['entity_id'], $row['old_slug'], $row['current_slug']));
        }

        ksort($counts);
        $this->line('SUMMARY '.collect($counts)->map(fn ($count, $status) => "{$status}={$count}")->implode(' ').' TOTAL='.count($rows));

        if (array_diff(array_keys($counts), self::OK) !== []) {
            $this->warn('Some mappings were skipped; check them before trying again.');
        }

        return self::SUCCESS;
    }
}
