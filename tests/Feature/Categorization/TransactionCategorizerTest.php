<?php

declare(strict_types=1);

namespace Tests\Feature\Categorization;

use App\Categorization\CategorizationResult;
use App\Categorization\TransactionCategorizer;
use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransactionCategorizerTest extends TestCase
{
    use RefreshDatabase;

    private Category $groceries;

    private Category $household;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.key' => 'test-key']);
        $this->groceries = Category::factory()->create(['name' => 'Potraviny']);
        $this->household = Category::factory()->create(['name' => 'Domácnost']);
    }

    public function test_gemini_categorizes_unknown_merchants(): void
    {
        $this->fakeAnswer(['1' => 'Potraviny', '2' => 'Domácnost']);
        $first = $this->cardPayment('ALBERT 1234 PRAHA');
        $second = $this->cardPayment('ALBERT 9999 PRAHA');
        $ikea = $this->cardPayment('IKEA PRAHA');

        $result = $this->categorize();

        $this->assertSame([0, 3, 0, null], [$result->remembered, $result->byAi, $result->remaining, $result->failure]);
        $this->assertSame($this->groceries->id, $first->refresh()->category_id);
        $this->assertSame($this->groceries->id, $second->refresh()->category_id);
        $this->assertSame($this->household->id, $ikea->refresh()->category_id);
        $this->assertTrue($ikea->is_ai_categorized);
        Http::assertSentCount(1);
    }

    public function test_only_merchant_and_category_names_are_sent(): void
    {
        $this->fakeAnswer([]);
        $this->cardPayment('ALBERT 1234 PRAHA', ['amount' => -98_765, 'message' => 'tajna zprava', 'note' => 'moje poznamka']);
        $this->cardPayment('DAREK PRO NI', ['is_hidden' => true]);
        Transaction::factory()->create(['counterparty_name' => 'Jan Novak', 'counterparty_account' => '19-2000145399/0800']);
        Transaction::factory()->income()->create(['counterparty_name' => 'Zamestnavatel']);

        $this->categorize();

        Http::assertSent(function (Request $request): bool {
            $prompt = $request['contents'][0]['parts'][0]['text'];

            $this->assertTrue($request->hasHeader('x-goog-api-key', 'test-key'));
            $this->assertStringNotContainsString('test-key', $request->url());
            $this->assertStringContainsString('{"1":"albert praha"}', $prompt);
            $this->assertStringContainsString('"Potraviny"', $prompt);
            $this->assertStringContainsString('"Domácnost"', $prompt);

            foreach (['98', '1234', 'tajna', 'poznamka', 'darek', 'novak', '2000145399', 'zamestnavatel'] as $private) {
                $this->assertStringNotContainsStringIgnoringCase($private, $prompt);
            }

            return true;
        });
    }

    public function test_a_known_merchant_uses_the_latest_category_without_asking_gemini(): void
    {
        $this->cardPayment('ALBERT 1 PRAHA', ['category_id' => $this->groceries->id, 'updated_at' => '2026-09-01']);
        $this->cardPayment('ALBERT 2 PRAHA', ['category_id' => $this->household->id, 'updated_at' => '2026-10-01']);
        $new = $this->cardPayment('ALBERT 3 PRAHA');

        $result = $this->categorize();

        $this->assertSame([1, 0, 0], [$result->remembered, $result->byAi, $result->remaining]);
        $this->assertSame($this->household->id, $new->refresh()->category_id);
        $this->assertFalse($new->is_ai_categorized);
        Http::assertNothingSent();
    }

    public function test_bank_transfers_are_remembered_by_account_and_kind(): void
    {
        $account = ['counterparty_account' => '19-2000145399/0800'];
        Transaction::factory()->inCategory($this->household)->create($account);
        $sameRecipient = Transaction::factory()->create($account);
        $incoming = Transaction::factory()->income()->create($account);

        $this->categorize();

        $this->assertSame($this->household->id, $sameRecipient->refresh()->category_id);
        $this->assertNull($incoming->refresh()->category_id);
        Http::assertNothingSent();
    }

    public function test_hidden_payments_and_archived_categories_are_not_used_as_examples(): void
    {
        $this->fakeAnswer([]);
        $archived = Category::factory()->archived()->create();
        $this->cardPayment('ALBERT PRAHA', ['category_id' => $this->household->id, 'is_hidden' => true]);
        $this->cardPayment('ALBERT PRAHA', ['category_id' => $archived->id]);
        $new = $this->cardPayment('ALBERT PRAHA');

        $this->categorize();

        $this->assertNull($new->refresh()->category_id);
    }

    public function test_an_existing_category_is_never_changed(): void
    {
        $this->fakeAnswer(['1' => 'Potraviny']);
        $chosen = $this->cardPayment('IKEA PRAHA', ['category_id' => $this->household->id]);
        $this->cardPayment('ALBERT PRAHA');

        $this->categorize();

        $this->assertSame($this->household->id, $chosen->refresh()->category_id);
        $this->assertFalse($chosen->is_ai_categorized);
    }

    public function test_unsure_or_invented_categories_leave_the_payment_uncategorized(): void
    {
        $this->fakeAnswer(['1' => null, '2' => 'Vymyšlená kategorie']);
        $this->cardPayment('NEZNAMY OBCHOD');
        $this->cardPayment('JINY OBCHOD');

        $result = $this->categorize();

        $this->assertSame([0, 2], [$result->byAi, $result->remaining]);
        $this->assertSame(2, Transaction::query()->whereNull('category_id')->count());
    }

    #[DataProvider('failures')]
    public function test_a_failed_request_is_reported_and_changes_nothing(int $status, string $body, string $message): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $this->cardPayment('ALBERT PRAHA');

        $result = $this->categorize();

        $this->assertStringContainsString($message, (string) $result->failure);
        $this->assertSame(1, $result->remaining);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function failures(): array
    {
        return [
            'limit' => [429, '{}', 'limit'],
            'bad key' => [400, '{}', '400'],
            'outage' => [503, '{}', 'nepodařilo kontaktovat'],
            'blocked answer' => [200, '{"promptFeedback": {"blockReason": "OTHER"}}', 'nepodařilo přečíst'],
            'not json' => [200, '{"candidates": [{"content": {"parts": [{"text": "Dobrý den"}]}}]}', 'nepodařilo přečíst'],
        ];
    }

    public function test_no_connection_is_reported(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        $this->cardPayment('ALBERT PRAHA');

        $this->assertStringContainsString('nepodařilo kontaktovat', (string) $this->categorize()->failure);
    }

    public function test_without_a_key_known_merchants_are_still_categorized(): void
    {
        config(['services.gemini.key' => null]);
        $this->cardPayment('ALBERT PRAHA', ['category_id' => $this->groceries->id]);
        $this->cardPayment('ALBERT PRAHA');
        $this->cardPayment('IKEA PRAHA');

        $result = $this->categorize();

        $this->assertSame([1, 1], [$result->remembered, $result->remaining]);
        $this->assertStringContainsString('GEMINI_API_KEY', (string) $result->failure);
        Http::assertNothingSent();
    }

    private function categorize(): CategorizationResult
    {
        return app(TransactionCategorizer::class)->categorize(Transaction::query());
    }

    /**
     * @param  array<int|string, string|null>  $answer
     */
    private function fakeAnswer(array $answer): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => (string) json_encode((object) $answer)]]]]],
        ])]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function cardPayment(string $merchant, array $attributes = []): Transaction
    {
        return Transaction::factory()->create([
            'type' => TransactionType::Expense,
            'counterparty_name' => $merchant,
            'is_card_payment' => true,
            ...$attributes,
        ]);
    }
}
