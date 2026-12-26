<?php

declare(strict_types=1);

namespace App\Statements;

use App\Models\BankAccount;

final readonly class ImportPreview
{
    /**
     * @param  list<PreviewRow>  $rows
     */
    public function __construct(
        public ParsedStatement $statement,
        public BankAccount $account,
        public array $rows,
    ) {}

    public function newCount(): int
    {
        return count(array_filter($this->rows, fn (PreviewRow $row): bool => $row->isNew()));
    }

    public function mergedCount(): int
    {
        return count(array_filter($this->rows, fn (PreviewRow $row): bool => $row->manual !== null));
    }

    public function importedCount(): int
    {
        return $this->newCount() + $this->mergedCount();
    }

    public function duplicateCount(): int
    {
        return count($this->rows) - $this->importedCount();
    }

    public function recurringCount(): int
    {
        return count(array_filter($this->rows, fn (PreviewRow $row): bool => $row->recurringPayment !== null));
    }
}
