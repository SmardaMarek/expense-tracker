<?php

declare(strict_types=1);

namespace Tests\Feature\Transactions;

use App\Livewire\Transactions;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Transactions\PinGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RevealHiddenPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Transaction $hidden;

    protected function setUp(): void
    {
        parent::setUp();

        app(PinGuard::class)->change('2580');
        $this->hidden = Transaction::factory()->create(['counterparty_name' => 'Zlatnictví Šperk', 'is_hidden' => true]);
    }

    public function test_the_eye_icon_asks_for_the_pin_instead_of_revealing(): void
    {
        Livewire::test(Transactions::class)
            ->call('toggleHidden', $this->hidden->id)
            ->assertSee('PIN pro skryté platby')
            ->assertDontSeeHtml('Zlatnictví');

        $this->assertTrue($this->hidden->refresh()->is_hidden);
    }

    public function test_the_right_pin_reveals_the_payment_once(): void
    {
        $other = Transaction::factory()->create(['is_hidden' => true]);

        Livewire::test(Transactions::class)
            ->call('toggleHidden', $this->hidden->id)
            ->set('pin', '2580')
            ->call('reveal')
            ->assertHasNoErrors()
            ->assertSet('pin', '')
            ->assertSet('revealing_id', null)
            ->assertSee('Zlatnictví Šperk')
            ->call('toggleHidden', $other->id)
            ->call('reveal')
            ->assertHasErrors('pin');

        $this->assertFalse($this->hidden->refresh()->is_hidden);
        $this->assertTrue($other->refresh()->is_hidden);
    }

    public function test_a_wrong_pin_reveals_nothing(): void
    {
        Livewire::test(Transactions::class)
            ->call('toggleHidden', $this->hidden->id)
            ->set('pin', '1111')
            ->call('reveal')
            ->assertHasErrors('pin')
            ->assertSee('Nesprávný PIN.')
            ->assertSet('pin', '')
            ->assertDontSeeHtml('Zlatnictví');

        $this->assertTrue($this->hidden->refresh()->is_hidden);
    }

    public function test_the_prompt_can_be_cancelled(): void
    {
        Livewire::test(Transactions::class)
            ->call('toggleHidden', $this->hidden->id)
            ->call('cancelReveal')
            ->assertDontSee('PIN pro skryté platby');
    }

    public function test_hiding_does_not_need_the_pin(): void
    {
        $visible = Transaction::factory()->create();

        Livewire::test(Transactions::class)->call('toggleHidden', $visible->id);

        $this->assertTrue($visible->refresh()->is_hidden);
    }

    public function test_unhiding_in_the_form_needs_the_pin(): void
    {
        $component = Livewire::test(Transactions::class)
            ->call('edit', $this->hidden->id)
            ->assertDontSee('PIN pro skryté platby')
            ->set('form.is_hidden', false)
            ->assertSee('PIN pro skryté platby')
            ->set('form.amount', '55')
            ->call('save')
            ->assertHasErrors('form.pin')
            ->set('form.pin', '1111')
            ->call('save')
            ->assertHasErrors('form.pin')
            ->assertSet('form.pin', '')
            ->assertDontSeeHtml('Zlatnictví');
        $this->assertTrue($this->hidden->refresh()->is_hidden);
        $this->assertNotSame(-5500, $this->hidden->amount);

        $component->set('form.pin', '2580')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('form.pin', '')
            ->assertSee('Zlatnictví Šperk');
        $this->assertFalse($this->hidden->refresh()->is_hidden);
        $this->assertSame(-5500, $this->hidden->amount);
    }

    public function test_a_hidden_payment_can_be_edited_without_the_pin_while_it_stays_hidden(): void
    {
        Livewire::test(Transactions::class)
            ->call('edit', $this->hidden->id)
            ->set('form.amount', '55')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertTrue($this->hidden->refresh()->is_hidden);
        $this->assertSame(-5500, $this->hidden->amount);
    }

    public function test_the_form_of_a_hidden_payment_does_not_show_its_recurring_payment_and_keeps_the_link(): void
    {
        $gift = RecurringPayment::factory()->create(['name' => 'Tajné předplatné']);
        $transaction = Transaction::factory()->forRecurring($gift)->create(['is_hidden' => true]);

        Livewire::test(Transactions::class)
            ->call('edit', $transaction->id)
            ->assertDontSee('Tajné předplatné')
            ->assertSet('form.recurring_payment_id', '')
            ->set('form.amount', '99')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame($gift->id, $transaction->refresh()->recurring_payment_id);
        $this->assertSame(-9_900, $transaction->amount);
    }

    public function test_wrong_attempts_are_limited_across_the_list_and_the_form(): void
    {
        $component = Livewire::test(Transactions::class)->call('toggleHidden', $this->hidden->id);
        foreach (range(1, 5) as $ignored) {
            $component->set('pin', '1111')->call('reveal');
        }

        $component->set('pin', '2580')
            ->call('reveal')
            ->assertHasErrors('pin')
            ->assertSee('Příliš mnoho chybných pokusů');
        $component->call('edit', $this->hidden->id)
            ->set('form.is_hidden', false)
            ->set('form.pin', '2580')
            ->call('save')
            ->assertHasErrors('form.pin');
        $this->assertTrue($this->hidden->refresh()->is_hidden);

        $this->travel(61)->seconds();
        $component->set('form.pin', '2580')->call('save')->assertHasNoErrors();
        $this->assertFalse($this->hidden->refresh()->is_hidden);
    }
}
