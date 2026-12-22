<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Billing\Actions\IssueInvoice;
use Modules\Billing\Actions\ManageCreditNotes;
use Modules\Billing\Actions\QueueInvoiceDelivery;
use Modules\Billing\Actions\SaveInvoiceDraft;
use Modules\Billing\Models\Customer;
use Modules\Billing\Services\InvoiceIssueReview;
use Modules\Billing\Settings\BillingSettings;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    $this->admin = User::factory()->create()->assignRole('admin');
    $this->actingAs($this->admin);
    app(BillingSettings::class)->fill(['legal_name' => 'Studio', 'address' => 'Market Street', 'country' => 'IN'])->save();
    $this->customer = Customer::factory()->create(['billing_address' => 'Main Street', 'billing_country' => 'IN']);
    $draft          = app(SaveInvoiceDraft::class)->handle([
        'customer_id'    => $this->customer->id,
        'invoice_date'   => '2025-01-01',
        'currency'       => 'INR',
        'discount_mode'  => 'none',
        'discount_value' => '0',
        'items'          => [['key' => (string) Str::uuid(), 'description' => 'Design', 'unit' => 'hour', 'quantity' => '2', 'rate' => '50', 'taxes' => []]],
    ]);
    $review        = app(InvoiceIssueReview::class)->prepare($draft, true, false);
    $this->invoice = app(IssueInvoice::class)->handle($draft, [
        'version'          => 1,
        'review_token'     => $review['token'],
        'refresh_seller'   => true,
        'refresh_customer' => false,
    ], $this->admin);
});

test('the drawer, full page and JSON endpoint expose the same authorized delivery data', function () {
    app(QueueInvoiceDelivery::class)->handle($this->invoice, [
        'request_key' => (string) Str::uuid(),
        'recipients'  => ['accounts@example.test'],
        'subject'     => 'Invoice',
    ], $this->admin);

    $show = route('admin.invoices.show', $this->invoice);
    $json = $this->getJson($show)->assertOk()
        ->assertJsonPath('deliveries.0.state', 'queued')
        ->assertJsonMissingPath('deliveries.0.invoice_url')
        ->assertJsonMissingPath('deliveries.0.pdf_path')
        ->assertJsonMissingPath('deliveries.0.provider_payload')
        ->json();

    $page   = $this->get($show)->assertOk()->viewData('page')['props'];
    $drawer = $this->get(route('admin.invoices.index', ['invoice' => $this->invoice->id]))
        ->assertOk()->viewData('page')['props']['selectedInvoice'];
    foreach (['settlement', 'activities', 'deliveries', 'canSend', 'canCancel', 'deliveryConfiguration'] as $field) {
        expect($drawer[$field])->toEqual($page[$field]);
        expect(json_decode(json_encode($drawer[$field]), true))->toBe($json[$field]);
    }
});

test('restricted users cannot see payment or delivery history in details or the editor', function () {
    $viewer = User::factory()->create()->givePermissionTo(['view invoice', 'update invoice']);
    foreach (['email_queued', 'sms_queued', 'sms_accepted', 'payment_recorded', 'payment_currency_corrected'] as $event) {
        $this->invoice->recordActivity($event, 'Private information', $this->admin);
    }

    $this->actingAs($viewer);
    $this->getJson(route('admin.invoices.show', $this->invoice))->assertOk()
        ->assertJsonPath('payments', null)
        ->assertJsonPath('deliveries', null)
        ->assertJsonPath('deliveryConfiguration', null)
        ->assertJsonPath('links', null)
        ->assertJsonPath('credits', null)
        ->assertDontSee('Private information');
    $this->getJson(route('admin.invoices.edit', $this->invoice))->assertOk()
        ->assertDontSee('Private information')->assertJsonPath('canSend', false);
});

test('credit history is read in batches and still blocks cancellation when credit details are hidden', function () {
    $create = function () {
        $action = app(ManageCreditNotes::class);
        $note   = $action->create($this->invoice->fresh(), [
            'amount' => '10', 'credit_date' => '2025-01-02', 'reason' => 'Adjustment', 'request_key' => (string) Str::uuid(),
        ], $this->admin);
        $action->issue($note, ['version' => $note->version, 'review_token' => $action->review($note)['token']], $this->admin);
    };

    $show    = route('admin.invoices.show', $this->invoice);
    $measure = function (int $count) use ($show) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->getJson($show)->assertOk()->assertJsonCount($count, 'credits')->assertJsonPath('canCancel', false);

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $create();
    $this->getJson($show)->assertOk();
    $oneNote = $measure(1);
    $create();
    $create();
    expect($measure(3))->toBe($oneNote);

    $viewer = User::factory()->create()->givePermissionTo(['view invoice', 'cancel invoice']);
    $this->actingAs($viewer)->getJson($show)->assertOk()->assertJsonPath('credits', null)->assertJsonPath('canCancel', false);
});
