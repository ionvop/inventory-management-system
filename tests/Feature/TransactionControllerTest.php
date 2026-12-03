<?php

use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Period;
use App\Models\Profile;
use App\Models\Supplier;
use App\Models\SupplierItem;
use App\Models\Transaction;
use App\Models\Ward;

/**
 * Create an active supplier item with a contract price in effect.
 */
function activeSupplierItem(array $attributes = []): SupplierItem
{
    $supplier = Supplier::factory()->create();
    $item = Item::factory()->create();

    return SupplierItem::factory()->create(array_merge([
        'supplier_id' => $supplier->id,
        'item_id' => $item->id,
        'price' => 100,
        'effective_date' => '2026-01-01',
        'active' => true,
    ], $attributes));
}

/**
 * Record a movement in the current open period for a supplier item.
 */
function transactionInCurrentPeriod(SupplierItem $supplierItem, Profile $profile, string $type, float $quantity): Transaction
{
    $period = Period::factory()->create();

    return Transaction::factory()->create([
        'period_id' => $period->id,
        'supplier_item_id' => $supplierItem->id,
        'type' => $type,
        'quantity' => $quantity,
        'unit_cost' => 100,
        'total_cost' => $quantity * 100,
        'transaction_date' => now()->toDateString(),
        'profile_id' => $profile->id,
    ]);
}

test('a staff profile can view the transaction screen', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'));

    $response->assertOk();
    $response->assertInertia(function ($page) use ($supplierItem) {
        $page->component('Transactions');
        $page->has('supplierItems', 1);
        $page->where('supplierItems.0.id', $supplierItem->id);
        $page->where('supplierItems.0.balance.quantity', 0);
        $page->where('canOverride', false);
    });
});

test('an administrator is flagged as able to override', function () {
    $admin = Profile::factory()->administrator()->create();

    $this->withSession(['active_profile_id' => $admin->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page->where('canOverride', true));
});

test('recording a received movement creates a batch and snapshots the price', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem(['price' => 250.50]);

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 10,
            'transaction_date' => '2026-01-05',
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $response->assertRedirectBack();
    $response->assertSessionHas('success', 'Transaction recorded.');

    $this->assertDatabaseHas('transactions', [
        'supplier_item_id' => $supplierItem->id,
        'type' => 'received',
        'quantity' => 10,
        'unit_cost' => 250.50,
        'total_cost' => 2505.00,
        'profile_id' => $staff->id,
    ]);

    $this->assertDatabaseHas('batches', [
        'supplier_item_id' => $supplierItem->id,
        'batch_number' => 'BATCH-001',
        'expiration_date' => '2026-12-31',
    ]);

    $transaction = Transaction::query()->sole();
    expect($transaction->batch_id)->not->toBeNull();
});

test('a received movement requires a batch number and expiration date', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
        ]);

    $response->assertSessionHasErrors(['batch_number', 'expiration_date']);
    $this->assertDatabaseCount('transactions', 0);
});

test('a return from ward requires a ward', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'return_from_ward',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
        ]);

    $response->assertSessionHasErrors('ward_id');
    $this->assertDatabaseCount('transactions', 0);
});

test('a write-off requires a remark', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'write_off',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
        ]);

    $response->assertSessionHasErrors('remark');
    $this->assertDatabaseCount('transactions', 0);
});

test('a transaction is rejected against an inactive supplier item', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem(['active' => false]);

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $response->assertSessionHasErrors('supplier_item_id');
    $this->assertDatabaseCount('transactions', 0);
});

test('a transaction is rejected against a future-dated contract price', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem([
        'effective_date' => now()->addMonth()->toDateString(),
    ]);

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => now()->toDateString(),
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $response->assertSessionHasErrors('supplier_item_id');
    $this->assertDatabaseCount('transactions', 0);
});

test('a movement that would drive the balance below zero is rejected for staff', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'consumption',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
        ]);

    $response->assertSessionHasErrors('quantity');
    $this->assertDatabaseCount('transactions', 0);
});

test('an administrator can override a negative balance with a reason', function () {
    $admin = Profile::factory()->administrator()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $admin->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'consumption',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
            'override_reason' => 'Stock count correction',
        ]);

    $response->assertRedirectBack();
    $response->assertSessionHas('success', 'Transaction recorded.');

    $this->assertDatabaseHas('transactions', [
        'supplier_item_id' => $supplierItem->id,
        'type' => 'consumption',
        'quantity' => 5,
        'override_reason' => 'Stock count correction',
    ]);
});

test('an administrator override without a reason is rejected', function () {
    $admin = Profile::factory()->administrator()->create();
    $supplierItem = activeSupplierItem();

    $response = $this->withSession(['active_profile_id' => $admin->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'consumption',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
        ]);

    $response->assertSessionHasErrors('override_reason');
    $this->assertDatabaseCount('transactions', 0);
});

test('a transaction is rejected when its period is closed', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    Period::factory()->create([
        'year' => 2026,
        'month' => 1,
        'status' => 'closed',
    ]);

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $response->assertSessionHasErrors('transaction_date');
    $this->assertDatabaseCount('transactions', 0);
});

test('recording a transaction opens the period for its date', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => '2026-03-15',
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $this->assertDatabaseHas('periods', [
        'year' => 2026,
        'month' => 3,
        'status' => 'open',
    ]);
});

test('recording a transaction writes an audit log attributed to the acting profile', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $log = AuditLog::query()
        ->where('auditable_type', Transaction::class)
        ->sole();

    expect($log->profile_id)->toBe($staff->id);
    expect($log->action)->toBe('create');
    expect($log->after['type'])->toBe('received');
    expect($log->after['quantity'])->toBe('5.00');
});

test('the balance reflects recorded movements', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem(['price' => 100]);
    $ward = Ward::factory()->create();

    // The index shows the current calendar month's period, so record the
    // movements against today's date.
    $today = now()->toDateString();

    $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 20,
            'transaction_date' => $today,
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'consumption',
            'quantity' => 8,
            'transaction_date' => $today,
            'ward_id' => $ward->id,
        ]);

    $response = $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'));

    $response->assertInertia(fn ($page) => $page
        ->where('supplierItems.0.balance.quantity', 12)
        ->where('supplierItems.0.balance.total_cost', 1200));
});

test('a transacted item at or below the low-stock threshold is flagged', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();
    transactionInCurrentPeriod($supplierItem, $staff, 'received', 5);

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page
            ->where('supplierItems.0.balance.quantity', 5)
            ->where('supplierItems.0.is_low_stock', true));
});

test('an item above the low-stock threshold is not flagged', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();
    transactionInCurrentPeriod($supplierItem, $staff, 'received', 100);

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page
            ->where('supplierItems.0.balance.quantity', 100)
            ->where('supplierItems.0.is_low_stock', false));
});

test('a negative balance is not flagged as low stock', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();
    transactionInCurrentPeriod($supplierItem, $staff, 'consumption', 5);

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page
            ->where('supplierItems.0.balance.quantity', -5)
            ->where('supplierItems.0.is_low_stock', false));
});

test('a never-stocked item is not flagged as low stock', function () {
    $staff = Profile::factory()->create();
    activeSupplierItem();
    Period::factory()->create();

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page
            ->where('supplierItems.0.balance.quantity', 0)
            ->where('supplierItems.0.is_low_stock', false));
});

test('the low-stock flag honours a configured threshold override', function () {
    config()->set('inventory.low_stock_threshold', 3);

    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();
    transactionInCurrentPeriod($supplierItem, $staff, 'received', 5);

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page
            ->where('supplierItems.0.balance.quantity', 5)
            ->where('supplierItems.0.is_low_stock', false));
});

test('transactions cannot be edited or deleted', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $this->withSession(['active_profile_id' => $staff->id])
        ->post(route('transactions.store'), [
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 5,
            'transaction_date' => '2026-01-05',
            'batch_number' => 'BATCH-001',
            'expiration_date' => '2026-12-31',
        ]);

    $transaction = Transaction::query()->sole();

    $this->withSession(['active_profile_id' => $staff->id])
        ->patch("/transactions/{$transaction->id}")
        ->assertNotFound();

    $this->withSession(['active_profile_id' => $staff->id])
        ->delete("/transactions/{$transaction->id}")
        ->assertNotFound();
});

test('the transaction screen requires an active profile', function () {
    $this->get(route('transactions.index'))->assertRedirect('/');
});

test('the transaction history is paginated newest first', function () {
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    $transactions = Transaction::factory()
        ->count(25)
        ->create(['supplier_item_id' => $supplierItem->id]);

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(function ($page) use ($transactions) {
            $page->component('Transactions');
            $page->where('transactions.total', 25);
            $page->where('transactions.per_page', 20);
            $page->where('transactions.current_page', 1);
            $page->where('transactions.last_page', 2);
            $page->has('transactions.data', 20);
            // Newest first: the last-created row leads the list.
            $page->where('transactions.data.0.id', $transactions->last()->id);
        });

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index', ['page' => 2]))
        ->assertInertia(function ($page) use ($transactions) {
            $page->where('transactions.current_page', 2);
            $page->has('transactions.data', 5);
            // The oldest row is reachable on the final page.
            $page->where('transactions.data.4.id', $transactions->first()->id);
        });
});

test('the transaction history resolves the name of a deleted profile', function () {
    $actor = Profile::factory()->create(['name' => 'Former Staff']);
    $staff = Profile::factory()->create();
    $supplierItem = activeSupplierItem();

    transactionInCurrentPeriod($supplierItem, $actor, 'received', 5);
    $actor->delete();

    $this->withSession(['active_profile_id' => $staff->id])
        ->get(route('transactions.index'))
        ->assertInertia(fn ($page) => $page
            ->where('transactions.data.0.profile_name', 'Former Staff'));
});

test('an older transaction on a later page can still be reversed', function () {
    $admin = Profile::factory()->administrator()->create();
    $supplierItem = activeSupplierItem();

    $transactions = Transaction::factory()
        ->count(25)
        ->create([
            'supplier_item_id' => $supplierItem->id,
            'type' => 'received',
            'quantity' => 10,
            'unit_cost' => 100,
            'total_cost' => 1000,
            'transaction_date' => now()->toDateString(),
        ]);

    $oldest = $transactions->first();

    // The oldest row sits on page 2, beyond the old 20-row cap.
    $this->withSession(['active_profile_id' => $admin->id])
        ->get(route('transactions.index', ['page' => 2]))
        ->assertInertia(fn ($page) => $page
            ->where('transactions.data.4.id', $oldest->id));

    $this->withSession(['active_profile_id' => $admin->id])
        ->post(route('transactions.reverse', $oldest->id), [
            'remark' => 'Recorded against the wrong item.',
        ])
        ->assertRedirectBack();

    expect(Transaction::query()->where('reverses_transaction_id', $oldest->id)->exists())
        ->toBeTrue();
});
