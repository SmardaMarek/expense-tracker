<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Backup\DatabaseSnapshot;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DownloadBackupController extends Controller
{
    private const CONTENT_TYPE = 'application/vnd.sqlite3';

    public function __invoke(DatabaseSnapshot $snapshot): BinaryFileResponse
    {
        $response = response()
            ->download($snapshot->create(), 'expense-tracker-zaloha-'.now()->toDateString().'.sqlite', ['Content-Type' => self::CONTENT_TYPE])
            ->deleteFileAfterSend();
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
