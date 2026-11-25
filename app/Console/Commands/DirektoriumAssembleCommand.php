<?php

namespace App\Console\Commands;

use App\Services\DirektoriumBatchSplitter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class DirektoriumAssembleCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'direktorium:assemble
        {dir : Working directory written by direktorium:prepare}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Collect the Claude Code answers of a prepared Direktórium into entries.json for upload';

    /**
     * Execute the console command.
     */
    public function handle(DirektoriumBatchSplitter $splitter): int
    {
        $directory = rtrim($this->argument('dir'), '/');
        $manifestPath = "{$directory}/manifest.json";

        if (! File::isFile($manifestPath)) {
            $this->components->error("Nincs manifest.json itt: {$directory}. Előbb futtasd a direktorium:prepare parancsot.");

            return self::FAILURE;
        }

        /** @var array{year: int, page_start: int, page_end: int, total_pages: int, batches: list<string>} $manifest */
        $manifest = json_decode(File::get($manifestPath), true);
        $pages = $splitter->pages(File::get("{$directory}/source.md"));

        $missing = [];
        $entries = [];

        foreach ($manifest['batches'] as $name) {
            $responsePath = "{$directory}/{$name}.response.txt";

            if (! File::isFile($responsePath) || ! $splitter->isValidResponse(File::get($responsePath))) {
                $missing[] = $name;

                continue;
            }

            [$firstPage, $lastPage] = array_map('intval', array_slice(explode('-', $name), 1));

            // Later batches win: they see a day that started on the shared overlap page in full.
            $entries = array_replace(
                $entries,
                $splitter->entriesFromResponse(File::get($responsePath), $splitter->batchPages($pages, $firstPage, $lastPage)),
            );
        }

        if ($missing !== []) {
            $this->components->error('Hiányzó vagy hibás válasz: '.implode(', ', $missing));

            return self::FAILURE;
        }

        ksort($entries);

        $outputPath = "{$directory}/entries.json";

        File::put($outputPath, json_encode([
            'year' => $manifest['year'],
            'page_start' => $manifest['page_start'],
            'page_end' => $manifest['page_end'],
            'total_pages' => $manifest['total_pages'],
            'entries' => array_values($entries),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $this->components->info(count($entries)." nap elmentve: {$outputPath}");

        return self::SUCCESS;
    }
}
