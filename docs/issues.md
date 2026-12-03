## High severity

**1. Excel/PDF export writes the ending-balance formula for only one row per supplier — FIXED 2026-12-03**

In `ReportExcelExporter.php`, `build()` sets `$bodyStart` once per **supplier group** and passes it to every `writeItemRow()` call:

```php
$bodyStart = $row;
foreach ($group['rows'] as $itemRow) {
    $this->writeItemRow($sheet, $row, $itemRow, $bodyStart);
    $row++;
}
```

`writeItemRow()` only writes the `U` formula when `$row === $bodyStart`; every other row gets a literal `0`. Consequences:

- Only the **first supplier item** in a group gets an ending balance; all others show `0`.
- For an item with multiple batches, the formula is `=G6+SUM(I6:I6)…` — it covers only the first batch row, excluding later batches.

The existing test in `ReportExportTest.php` actually enshrines this (`expect($sheet->getCell('U7')->getValue())->toBe(0)`), so it wouldn't catch the multi-item case. The fix needs a per-item `bodyStart`/`bodyEnd` passed to `writeItemRow()`, plus a test with two items under one supplier and a multi-batch item.

Fix: `ReportExcelExporter::build()` now precomputes a per-item `[start, end]` sheet-row range keyed by `supplier_item_id` (rows for one item are contiguous by construction in `ReportService::detailedRows()`) and passes it to `writeItemRow()` as `$itemStart`/`$itemEnd`. The `U` formula on each item's first row now spans all of that item's batch rows (`SUM(I{start}:I{end})` etc.), while later batch rows still show `0`. The group-level `$bodyStart` is retained solely for `writeSubtotal()`, which must still sum the whole supplier group. `ReportPdfExporter` inherits the fix because it renders the exact workbook from `ReportExcelExporter::build()`. `ReportExportTest.php` now asserts the multi-batch formula spans both batch rows (`=G6+SUM(I6:I7)`, `-SUM(Q6:Q7)`) and adds a regression test with two items under one supplier asserting both item rows carry their own ending-balance formula and the subtotal still sums the group. No frontend change.

**2. "Reset all settings" is likely blocked in production — FIXED 2026-12-03**

`app/Services/SettingsService.php::resetAll()` called `Setting::query()->delete()` with no `WHERE` clause. `AppServiceProvider::configureDefaults()` enables `DB::prohibitDestructiveCommands()` in production, which rejects exactly that shape of query. `reset($key)` uses a `where()` and was fine.

Fix: `resetAll()` now deletes with `whereIn('key', array_keys(static::DEFINITIONS))`, so the query is constrained to the known setting keys and is allowed under the production guard. Rows with unknown keys are deliberately left untouched — only definition keys are ever written by the app, and `SettingController::reset()` already skips unknown keys when auditing. A regression test in `SettingControllerTest.php` enables `DB::prohibitDestructiveCommands(true)` and verifies the reset succeeds and restores config defaults.

## Medium severity

**3. Audit-log record-type filter omits `Ward` and `Bid` — FIXED 2026-12-03**

`app/Http/Controllers/AuditLogController.php::RECORD_TYPES` listed 8 types but not `App\Models\Ward` or `App\Models\Bid`, even though `WardController` and `BidController` both write audit rows. Those audits couldn't be selected in the filter dropdown, and a `?type=Ward` / `?type=Bid` query was silently ignored because the short name failed the `isset()` guard in `query()`.

Fix: `RECORD_TYPES` and `RECORD_TYPE_LABELS` now include `Ward` and `Bid`, mapped to `App\Models\Ward` and `App\Models\Bid` (identity labels). The dropdown is generated from these constants, so no frontend change was needed. The `filterOptions.recordTypes` count assertion in `AuditLogControllerTest.php` was bumped from 8 to 10, and a regression test verifies that filtering by `Ward` and `Bid` returns only the matching audit rows.

**4. Low-stock alert double-counts negative balances — FIXED 2026-12-03**

`app/Services/DashboardService.php::lowStockItems()` filters on `$balance['quantity'] <= $threshold` with no lower bound. `TransactionController::index()` uses `>= 0 && <= $threshold`. So an item with a negative balance is reported under both `negative_balances` and `low_stock_items` on the dashboard, while the Transactions page doesn't call it low stock. Align the two predicates.

Fix: `lowStockItems()` now requires `$balance['quantity'] >= 0` as well as `<= $threshold`, matching `TransactionController::index()` exactly. The existing `active()` + `whereHas('transactions')` guards and the effective threshold were already aligned, so no other logic changed; a zero balance is still low stock, and only strictly negative balances are excluded because they have their own alert. A regression test in `DashboardControllerTest.php` creates one negative-balance item and one genuine low-stock item and asserts `negative_balances = 1` and `low_stock_items = 1` in the same response (the bug would have reported 2). No frontend change was needed — both alerts are count-only and the payload shape is unchanged.

**5. Report remarks can fatal on soft-deleted items — FIXED 2026-12-03**

`app/Services/ReportService.php::remarks()` did `$item = $transaction->supplierItem?->item; $label = $item->description;` and the same in the batch loop. `Item` uses `SoftDeletes` and `ItemController::destroy()` has no transaction guard, so soft-deleting an item with history makes `/reports` and both exports throw a 500.

Fix: both sites now use `$label = $item->description ?? 'Unknown item';`, so a soft-deleted (or otherwise missing) item renders a generic label instead of fataling. PHP's `??` suppresses the property access when `$item` is null, so no `?->` is needed (PHPStan flags `?->` on the left of `??` as unnecessary). The surrounding `?->` chains for `supplierItem`/`supplier` already handled missing relations, and `build()`/`buildDetailed()` already use `?->` for item fields, so no other report code needed changing. `ItemController::destroy()` is unchanged — soft deletion with history remains allowed and the report now degrades gracefully. A regression test in `ReportControllerTest.php` soft-deletes an item with both a write-off transaction and an expired batch, then asserts `/reports` returns both remarks with `Unknown item` as the label (the bug would have thrown a 500). The Excel and PDF exports call the same `remarks()` method, so they are covered transitively.

**6. Soft-deleted profiles lose their name outside the audit log — FIXED 2026-12-03**

`AuditLogController` and `PeriodController::closerName()` correctly use `withTrashed()`, but `TransactionController::transactions()`, `DashboardService::recentTransactions()`, `StockController::ledger()`, and `ReportExcelExporter::preparedBy()` used plain relations/`find()`. After a profile was soft-deleted, historical rows showed a blank actor/preparer.

Fix: all four sites now bypass the soft-delete scope the same way as the audit log. The three transaction queries eager-load `profile` with `['profile' => fn ($query) => $query->withTrashed()]`, and `ReportExcelExporter::preparedBy()` uses `Profile::withTrashed()->find()` to match `PeriodController::closerName()`. `ReportPdfExporter` needs no change — it renders the workbook built by `ReportExcelExporter`, so the PDF signature block is fixed transitively. No `'Unknown'` fallback was added: the already-correct sites return `null` for a genuinely missing profile and the UI tolerates that; the fix is strictly about resolving soft-deleted rows. Regression tests in `TransactionControllerTest.php`, `DashboardControllerTest.php`, `StockControllerTest.php`, and `ReportExportTest.php` each create a named profile, attach it to a historical row, soft-delete it, and assert the name still appears in the `profile_name` payload key (or the Excel `Prepared by:` cell). No frontend change was needed — payload shapes are unchanged, only previously-null values now resolve.

**7. Reopening a period leaves stale snapshots — FIXED 2026-12-03**

`PeriodController::reopen()` cleared `status`/`closed_at`/`closed_by` but left the `period_balances` rows intact, so `BalanceService::beginningBalanceFor()` kept carrying the pre-reopen value into the following period until the period was closed again.

Fix: `reopen()` now deletes the period's snapshots inside the same `DB::transaction()` as the state change and audit record, and logs the number of deleted rows in the audit `after` payload. `BalanceService::beginningBalanceFor()` now falls back to the previous period's **live** ending balance when no snapshot exists, so corrections made in a reopened period carry forward immediately (recursion terminates because `Period::previous()` is strictly ordered). `PeriodController::snapshotSupplierItemIds()` and `ReportService::supplierItemIds()` also include items with transactions in an open previous period, so those items are not dropped from the next close's snapshot or from reports while the period is reopened. Closed-period frozen-snapshot behavior (FR-6.2c/FR-7.4) is unchanged. Regression tests cover snapshot deletion, the corrected carried-in balance, the live fallback, and report item discovery.

**8. N+1 balance queries**

`BalanceService::negativeBalances()`, `DashboardService::summary()`/`lowStockItems()`, and `TransactionController::index()` each call `balanceFor()` in a loop, and each `balanceFor()` issues a `Period::find()`, a `previous()` query, a `PeriodBalance` query, and a `Transaction` query. This scales poorly with catalog size. A batched variant (load all transactions/snapshots for the period in two queries, then fold in memory) would help.

**9. Exported cost columns use the current contract price, not the snapshotted cost**

`ReportExcelExporter::writeItemRow()` writes `=F*G`, `=F*I`, etc., where `F` is the supplier item's current `price`. Transactions snapshot `unit_cost`/`total_cost` at recording time, and `ReportService` sums those snapshots. After a price change, the Excel/PDF figures diverge from the on-screen report and from `BalanceService`. This is documented as a deliberate spec deviation, but it's a real reconciliation risk worth confirming with the department.

## Low severity / consistency

- `app/Models/Batch.php::scopeExpiringWithin()` doesn't exclude `damaged`, unlike `nearExpiry()` and `expired()`. The scope appears unused, so this is latent.
- `app/Services/ManualService.php::html()` documents "empty string for unknown slug," but `resolve()` falls back to the first section, so an unknown slug renders that section. Not a security issue (only known slugs are read), just a doc/behavior mismatch.
- `app/Http/Controllers/ItemController.php::rules()` has no `unique` rule on `code`, and the migration has no unique index — duplicate item codes are possible despite being used as identifiers in reports and stock links.
- `app/Services/SettingsService.php::set()` indexes `DEFINITIONS[$key]` without a `has()` guard; safe today because `SettingController` only iterates definitions, but fragile for other callers.
- `app/Http/Controllers/TransactionController.php::store()` validates `exists:wards,id` but not `active`, so an inactive ward can be attached even though the form only offers active ones.
- `app/Services/BidService.php::rows()` dedupes active supplier items with `unique()` after `orderBy('id')`, so it displays the oldest active row's price rather than `SupplierItem::currentFor()`.
