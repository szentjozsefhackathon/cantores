<?php

namespace App\Console\Commands;

use App\Services\DirektoriumBatchSplitter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class DirektoriumPrepareCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'direktorium:prepare
        {markdown : The marker-pdf markdown of the Direktórium}
        {year : The year of the edition}
        {--start=28 : First PDF page holding calendar days}
        {--end= : Last PDF page to process (defaults to the last page)}
        {--dir= : Working directory (defaults to storage/app/direktorium/offline/{year})}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Write one day-splitting prompt per page batch, for Claude Code to answer offline';

    /**
     * Execute the console command.
     */
    public function handle(DirektoriumBatchSplitter $splitter): int
    {
        $markdownPath = $this->argument('markdown');

        if (! File::isFile($markdownPath)) {
            $this->components->error("Nincs ilyen fájl: {$markdownPath}");

            return self::FAILURE;
        }

        $year = (int) $this->argument('year');
        $endPage = $this->option('end') !== null ? (int) $this->option('end') : null;
        $directory = $this->option('dir') ?: storage_path("app/direktorium/offline/{$year}");

        File::ensureDirectoryExists($directory);

        $sourcePath = "{$directory}/source.md";
        if (realpath($markdownPath) !== realpath($sourcePath)) {
            File::copy($markdownPath, $sourcePath);
        }

        $pages = $splitter->pages(File::get($sourcePath));
        $batches = $splitter->batches($pages, (int) $this->option('start'), $endPage);
        $lastPage = $pages ? max(array_keys($pages)) : 0;

        if ($batches === []) {
            $this->components->error('A megadott oldaltartományban nincs oldal.');

            return self::FAILURE;
        }

        foreach ($batches as $batch) {
            $name = $splitter->batchName($batch['first'], $batch['last']);
            $prompt = $splitter->prompt($year, $splitter->batchPages($pages, $batch['first'], $batch['last']), $batch['first'], $batch['last'] === $lastPage);
            $promptPath = "{$directory}/{$name}.prompt.txt";

            if (File::exists($promptPath) && File::get($promptPath) !== $prompt) {
                File::delete("{$directory}/{$name}.response.txt");
            }

            File::put($promptPath, $prompt);
        }

        File::put("{$directory}/manifest.json", json_encode([
            'year' => $year,
            'page_start' => $batches[0]['first'],
            'page_end' => end($batches)['last'],
            'total_pages' => $lastPage,
            'batches' => array_map(
                fn (array $batch): string => $splitter->batchName($batch['first'], $batch['last']),
                $batches,
            ),
        ], JSON_PRETTY_PRINT));

        $this->components->info(count($batches)." prompt elkészült: {$directory}");

        return self::SUCCESS;
    }
}
