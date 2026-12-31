<?php

declare(strict_types=1);

namespace App\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

final readonly class AutomaticBackup
{
    private const PREFIX = 'expense-tracker-';

    private const EXTENSION = '.sqlite';

    private const UNFINISHED_EXTENSION = '.part';

    private const DATE_FORMAT = 'Y-m-d-His';

    private const NAME_PATTERN = '/^expense-tracker-\d{4}-\d{2}-\d{2}-\d{6}\.sqlite$/';

    public function __construct(private DatabaseSnapshot $snapshot) {}

    public function folder(): ?string
    {
        $folder = (string) config('backup.folder');

        return $folder === '' ? null : rtrim($folder, '/\\');
    }

    public function run(): bool
    {
        $folder = $this->folder();

        if ($folder === null) {
            return false;
        }

        $snapshot = null;
        $target = $folder.'/'.self::PREFIX.now()->format(self::DATE_FORMAT).self::EXTENSION;
        $unfinished = $target.self::UNFINISHED_EXTENSION;

        try {
            $snapshot = $this->snapshot->create();
            File::ensureDirectoryExists($folder);

            if (! File::copy($snapshot, $unfinished) || File::hash($unfinished, 'sha256') !== File::hash($snapshot, 'sha256') || ! File::move($unfinished, $target)) {
                throw new RuntimeException("The backup could not be written to {$folder}.");
            }

            $this->deleteOldest();

            return true;
        } catch (Throwable $exception) {
            report($exception);
            rescue(fn () => File::delete($unfinished), report: false);

            return false;
        } finally {
            if ($snapshot !== null) {
                File::delete($snapshot);
            }
        }
    }

    public function latest(): ?CarbonImmutable
    {
        $files = $this->files();

        return $files === [] ? null : CarbonImmutable::createFromFormat(self::DATE_FORMAT, substr(basename((string) end($files), self::EXTENSION), strlen(self::PREFIX)));
    }

    private function deleteOldest(): void
    {
        File::delete(array_slice($this->files(), 0, -(int) config('backup.keep')));
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        $folder = $this->folder();

        if ($folder === null || ! File::isDirectory($folder)) {
            return [];
        }

        return collect(File::files($folder))
            ->map(fn ($file): string => $file->getPathname())
            ->filter(fn (string $path): bool => preg_match(self::NAME_PATTERN, basename($path)) === 1)
            ->sort()
            ->values()
            ->all();
    }
}
