<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exports\MonthlyExport;
use App\Transactions\TransactionFilter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportMonthController extends Controller
{
    private const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __invoke(Request $request, MonthlyExport $export): StreamedResponse
    {
        $filter = TransactionFilter::fromInput(
            (string) $request->string('month'),
            (string) $request->string('account'),
            (string) $request->string('owner'),
            '',
            '',
        );
        $contents = $export->contents($filter);

        return response()->streamDownload(
            function () use ($contents): void {
                echo $contents;
            },
            "vydaje-{$filter->month->format('Y-m')}.xlsx",
            ['Content-Type' => self::CONTENT_TYPE],
        );
    }
}
