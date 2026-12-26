<?php

declare(strict_types=1);

namespace App\Backup;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

final readonly class DatabaseSnapshot
{
    public const WORKING_FOLDER = 'app/private/backups';

    public function __construct(private Connection $connection) {}

    public function create(): string
    {
        $folder = storage_path(self::WORKING_FOLDER);
        $path = $folder.DIRECTORY_SEPARATOR.Str::uuid().'.sqlite';

        File::ensureDirectoryExists($folder);

        try {
            $this->connection->statement('VACUUM INTO ?', [$path]);
        } catch (Throwable $exception) {
            File::delete($path);

            throw $exception;
        }

        return $path;
    }
}
