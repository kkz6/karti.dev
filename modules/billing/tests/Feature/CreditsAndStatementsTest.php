<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Auth\Models\User;
use Modules\Billing\Actions\IssueInvoice;
use Modules\Billing\Actions\ManageCreditNotes;
use Modules\Billing\Actions\RecordPayment;
use Modules\Billing\Actions\SaveInvoiceDraft;
use Modules\Billing\Models\CreditNote;
use Modules\Billing\Models\CreditRefund;
use Modules\Billing\Models\Customer;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\PaymentMethod;
use Modules\Billing\Services\CreditBalance;
use Modules\Billing\Services\CustomerStatement;
use Modules\Billing\Services\InvoiceBalance;
use Modules\Billing\Services\InvoiceIssueReview;
use Modules\Billing\Settings\BillingSettings;

uses(RefreshDatabase::class);
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00', 'UTC'));
    $this->admin=User::factory()->create()->assignRole('admin');
    $this->actingAs($this->admin);
    app(BillingSettings::class)->fill(['legal_name'=>'Issuer', 'address'=>'Street', 'country'=>'IN'])->save();
    $this->customer=Customer::factory()->create(['billing_address'=>'Street', 'billing_country'=>'IN']);
    $this->invoice =app(SaveInvoiceDraft::class)->handle(['customer_id'=>$this->customer->id, 'invoice_date'=>'2026-10-01', 'due_date'=>'2026-10-10', 'currency'=>'INR', 'discount_mode'=>'none', 'discount_value'=>'0', 'items'=>[['key'=>(string) Str::uuid(), 'description'=>'Service', 'unit'=>'hour', 'quantity'=>'1', 'rate'=>'100', 'taxes'=>[['name'=>'VAT', 'percentage'=>'18']]]]]);
    $review        =app(InvoiceIssueReview::class)->prepare($this->invoice, true, false);
    $this->invoice =app(IssueInvoice::class)->handle($this->invoice, ['version'=>1, 'review_token'=>$review['token'], 'refresh_seller'=>true, 'refresh_customer'=>false], $this->admin);
});
function creditTestIssue(string $amount='50'): CreditNote
{
    $action=app(ManageCreditNotes::class);
    $note  =$action->create(test()->invoice->fresh(), ['amount'=>$amount, 'credit_date'=>'2026-10-10', 'reason'=>'Service adjustment', 'request_key'=>(string) Str::uuid()], test()->admin);
    $review=$action->review($note);

    return $action->issue($note, ['version'=>$note->version, 'review_token'=>$review['token']], test()->admin);
}

test('custom refund methods retain foreign keys and cannot be deleted after use', function () {
    $note   = creditTestIssue();
    $method = PaymentMethod::create(['name'=>'Office transfer', 'code'=>'office_transfer', 'manual'=>true, 'enabled'=>true]);
    $data   = ['amount'=>'20', 'refund_date'=>'2026-10-10', 'method'=>$method->code, 'reason'=>'Already refunded', 'request_key'=>(string) Str::uuid()];
    $this->post(route('admin.credit-notes.refund', $note), $data)->assertSessionHasNoErrors();
    $refund = CreditRefund::firstOrFail();
    expect($refund->payment_method_id)->toBe($method->id)->and($refund->method_label)->toBe('Office transfer');
    $this->deleteJson(route('admin.billing.payment-methods.destroy', $method))->assertJsonValidationErrors('payment_method');
    expect(fn () => DB::table('billing_payment_methods')->where('id', $method->id)->delete())->toThrow(QueryException::class);
    $this->put(route('admin.billing.payment-methods.update', $method), ['name'=>'Renamed transfer', 'enabled'=>false])->assertSessionHasNoErrors();
    $this->post(route('admin.credit-notes.refund', $note), $data)->assertSessionHasNoErrors();
    $this->postJson(route('admin.credit-notes.refund', $note), [...$data, 'request_key'=>(string) Str::uuid()])->assertJsonValidationErrors('method');
    expect($refund->fresh()->method_label)->toBe('Office transfer');
});
test('credit issuance uses its own immutable sequence and proportional tax budgets', function () {
    $note  =creditTestIssue('50');
    $before=$note->only(['formatted_number', 'subtotal_minor', 'taxes', 'seller_snapshot', 'customer_snapshot']);
    $action=app(ManageCreditNotes::class);
    $action->issue($note, ['version'=>1, 'review_token'=>str_repeat('0', 64)], $this->admin);
    expect($note->fresh()->formatted_number)->toBe('CN-000001')->and($note->fresh()->only(array_keys($before)))->toBe($before)->and($note->subtotal_minor + array_sum(array_column($note->taxes, 'amount_minor')))->toBe(5000);
    $second=creditTestIssue('68');
    expect($second->formatted_number)->toBe('CN-000002')->and($note->subtotal_minor + $second->subtotal_minor)->toBe(10000)->and(array_sum(array_column($note->taxes, 'amount_minor')) + array_sum(array_column($second->taxes, 'amount_minor')))->toBe(1800);
    expect(fn () =>creditTestIssue('0.01'))->toThrow(ValidationException::class);
});
test('allocations reduce invoice balance once reversals restore it and cannot cross currency or customer', function () {
    $note  =creditTestIssue();
    $action=app(ManageCreditNotes::class);
    $input =['amount'=>'40', 'request_key'=>(string) Str::uuid()];
    $a     =$action->allocate($note, $this->invoice, $input, $this->admin);
    $action->allocate($note, $this->invoice, $input, $this->admin);
    expect(app(InvoiceBalance::class)->data($this->invoice->fresh()))->toMatchArray(['balance'=>'78.00', 'credited'=>'40.00'])->and(app(CreditBalance::class)->data($note->fresh())['available'])->toBe('10.00');
    expect(fn () =>$action->allocate($note, $this->invoice, ['amount'=>'11', 'request_key'=>(string) Str::uuid()], $this->admin))->toThrow(ValidationException::class);
    $action->reverseAllocation($a, 'Incorrect allocation', $this->admin);
    $action->reverseAllocation($a, 'Another reason', $this->admin);
    expect(app(InvoiceBalance::class)->data($this->invoice->fresh())['balance'])->toBe('118.00')->and(app(CreditBalance::class)->data($note->fresh())['available'])->toBe('50.00');
    $other=$this->invoice->replicate();
    $other->forceFill(['formatted_number'=>'USD-2', 'sequence_number'=>2, 'currency'=>'USD'])->save();
    expect(fn () =>$action->allocate($note, $other, ['amount'=>'10', 'request_key'=>(string) Str::uuid()], $this->admin))->toThrow(ValidationException::class);
});
test('refund records are bounded idempotent reversible and keep cash payments distinct', function () {
    $note  =creditTestIssue();
    $action=app(ManageCreditNotes::class);
    $data  =['amount'=>'20', 'refund_date'=>'2026-10-10', 'method_label'=>'Bank transfer', 'reason'=>'Already refunded', 'reference'=>'DEMO', 'request_key'=>(string) Str::uuid()];
    $refund=$action->refund($note, $data, $this->admin);
    $action->refund($note, $data, $this->admin);
    expect(app(CreditBalance::class)->data($note->fresh()))->toMatchArray(['refunded'=>'20.00', 'available'=>'30.00'])->and(Payment::count())->toBe(0);
    expect(fn () =>$action->refund($note, [...$data, 'amount'=>'31', 'request_key'=>(string) Str::uuid()], $this->admin))->toThrow(ValidationException::class);
    expect(fn () =>$action->cancel($note, 'Cancel refunded credit', $this->admin))->toThrow(ValidationException::class);
    $action->reverseRefund($refund, 'Wrong record', $this->admin);
    expect(app(CreditBalance::class)->data($note->fresh())['available'])->toBe('50.00');
    $action->cancel($note, 'Correction', $this->admin);
    expect($note->fresh()->formatted_number)->toBe('CN-000001')->and($note->fresh()->status)->toBe('cancelled');
});
test('statement opening closing and credit allocations reconcile without subtracting a credit twice', function () {
    $note=creditTestIssue('50');
    app(ManageCreditNotes::class)->allocate($note, $this->invoice, ['amount'=>'50', 'request_key'=>(string) Str::uuid()], $this->admin);
    app(RecordPayment::class)->handle($this->invoice->fresh(), ['version'=>$this->invoice->fresh()->version, 'request_key'=>(string) Str::uuid(), 'amount'=>'68', 'currency'=>'INR', 'payment_date'=>'2026-10-10', 'method'=>'cash'], $this->admin);
    $group=app(CustomerStatement::class)->data($this->customer, '2026-10-10', '2026-10-10')['groups'][0];
    expect($group)->toMatchArray(['opening'=>'118.00', 'closing'=>'0.00', 'credits'=>'118.00'])->and($group['entries'])->toHaveCount(2)->and(app(InvoiceBalance::class)->data($this->invoice->fresh())['state'])->toBe('settled');
    $this->get(route('admin.customers.statement', ['customer'=>$this->customer->id, 'from'=>'2026-10-10', 'to'=>'2026-10-10', 'format'=>'csv']))->assertOk();
    $this->get(route('admin.credit-notes.pdf', $note))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('credit details calculate one balance per matching invoice and reuse credit history for settlement', function (): void {
    $note       = creditTestIssue();
    $action     = app(ManageCreditNotes::class);
    $allocation = $action->allocate($note, $this->invoice, ['amount'=>'12', 'request_key'=>(string) Str::uuid()], $this->admin);
    $action->reverseAllocation($allocation, 'Allocated in error', $this->admin);
    $latest = $action->allocate($note, $this->invoice, ['amount'=>'10', 'request_key'=>(string) Str::uuid()], $this->admin);
    $refund = $action->refund($note, [
        'amount'=> '5', 'refund_date'=>'2026-10-10', 'method_label'=>'Bank transfer',
        'reason'=> 'Already refunded', 'reference'=>'DEMO', 'request_key'=>(string) Str::uuid(),
    ], $this->admin);
    foreach (['INR', 'USD'] as $index => $currency) {
        $this->invoice->replicate()->forceFill([
            'formatted_number'=> 'TEST-'.$index, 'sequence_number'=>10 + $index, 'currency'=>$currency,
        ])->save();
    }
    $balances = Mockery::mock(InvoiceBalance::class)->makePartial();
    $balances->shouldReceive('data')->twice()->passthru();
    $this->app->instance(InvoiceBalance::class, $balances);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $page    = $this->get(route('admin.credit-notes.show', $note))->assertOk()->viewData('page');
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $props = $page['props'];
    expect($page['component'])->toBe('billing::credits/show')
        ->and($props['reviewToken'])->toBeNull()
        ->and($props['credit']['settlement'])->toBe(['allocated'=>'10.00', 'refunded'=>'5.00', 'available'=>'35.00'])
        ->and(array_column($props['invoices'], 'balance', 'number'))->toBe([$this->invoice->formatted_number=>'108.00', 'TEST-0'=>'118.00'])
        ->and(array_column($props['allocations'], 'id'))->toBe([$latest->id, $allocation->id])
        ->and($props['allocations'][1]['reversal_reason'])->toBe('Allocated in error')
        ->and($props['refunds'][0])->toMatchArray(['id'=>$refund->id, 'amount'=>'5.00', 'reference'=>'DEMO', 'refund_date'=>'2026-10-10'])
        ->and($props['refunds'][0])->not->toHaveKey('request_key');

    // One allocation query for invoice balances and one for the credit's history.
    expect($queries->filter(fn ($sql) => str_contains($sql, 'billing_credit_allocations')))->toHaveCount(2)
        ->and($queries->filter(fn ($sql) => str_contains($sql, 'billing_credit_refunds')))->toHaveCount(1);
});

test('credit review and draft updates preserve permissions, versions and validation errors', function (): void {
    $action = app(ManageCreditNotes::class);
    $note   = $action->create($this->invoice, [
        'amount'=> '50', 'credit_date'=>'2026-10-10', 'reason'=>'Initial reason', 'request_key'=>(string) Str::uuid(),
    ], $this->admin);
    $show   = route('admin.credit-notes.show', $note);
    $update = route('admin.credit-notes.update', $note);
    $viewer = User::factory()->create()->givePermissionTo('view credit note');
    $this->actingAs($viewer)->get($show)->assertForbidden();
    $viewer->givePermissionTo('view invoice');
    $props = $this->get($show)->assertOk()->viewData('page')['props'];
    expect($props['can']['update'])->toBeFalse()
        ->and($props['reviewToken'])->toBe($action->review($note)['token'])
        ->and($props['credit']['subtotal'])->toBe('42.37')
        ->and($props['credit']['taxes'][0]['amount'])->toBe('7.63');
    $this->patchJson($update, [])->assertForbidden();

    $this->actingAs($this->admin)->patchJson($update, ['reason'=>'ab'])->assertJsonValidationErrors(['version', 'reason']);
    $this->patch($update, ['version'=>'1', 'reason'=>'Corrected reason', 'total_minor'=>1])
        ->assertRedirect()->assertSessionHas('billing_message', 'Draft credit reason updated.');
    $this->patchJson($update, ['version'=>1, 'reason'=>'Stale change'])->assertJsonValidationErrors('version');
    expect($note->refresh())->version->toBe(2)->reason->toBe('Corrected reason')->total_minor->toBe(5000);
    $issued = $action->issue($note, ['version'=>2, 'review_token'=>$action->review($note)['token']], $this->admin);
    $this->patchJson($update, ['version'=>$issued->version, 'reason'=>'Too late'])->assertConflict();
    expect($issued->fresh()->reason)->toBe('Corrected reason');
});

test('a draft with an exhausted tax budget shows its review error and has no issue token', function (): void {
    $draft = app(ManageCreditNotes::class)->create($this->invoice, [
        'amount'=> '50', 'credit_date'=>'2026-10-10', 'reason'=>'Initial reason', 'request_key'=>(string) Str::uuid(),
    ], $this->admin);
    creditTestIssue('100');
    $props = $this->get(route('admin.credit-notes.show', $draft))->assertOk()->viewData('page')['props'];
    expect($props['reviewToken'])->toBeNull()->and($props['reviewError'])->toBe('Credit exceeds the uncredited original invoice amount.');
});
