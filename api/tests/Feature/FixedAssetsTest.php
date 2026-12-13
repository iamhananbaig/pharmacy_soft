<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AssetCategory;
use App\Models\Batch;
use App\Support\AccountsConfig;
use Tests\TestCase;

/** Fixed assets received on their own GRN, depreciated month by month, disposed of with a gain or loss. */
class FixedAssetsTest extends TestCase
{
    private int $supplierId;

    protected function setUp(): void
    {
        parent::setUp();
        AccountsConfig::put(['stock_vouchers' => 'auto', 'stock_vouchers_since' => '']);
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonths(3)->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Al-Fatah Electronics'], $this->admin())->json('id');
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function balance(string $code): int
    {
        $id = Account::where('code', $code)->value('id');

        return collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('id', $id)['balance'];
    }

    public function test_receive_depreciate_and_dispose(): void
    {
        $equipment = AssetCategory::where('name', 'Equipment & appliances')->first(); // 15% a year
        $it = AssetCategory::where('name', 'Computers & IT')->first();                 // 30% a year
        $twoMonthsAgo = today()->subMonths(2)->startOfMonth()->addDays(4)->toDateString();

        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'kind' => 'asset', 'invoice_date' => $twoMonthsAgo], $this->br1())
            ->assertCreated()->assertJsonPath('kind', 'asset')->json('id');
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => 1, 'quantity' => 1, 'unit_cost' => 1], $this->br1())->assertStatus(422); // no products
        $this->postJson("/api/v1/grns/{$grn}/asset-items", ['description' => 'Haier AC 1.5 ton', 'asset_category_id' => $equipment->id, 'quantity' => 2,
            'unit_cost' => 12000000, 'location' => 'Shop floor'], $this->br1())->assertOk();
        $this->postJson("/api/v1/grns/{$grn}/asset-items", ['description' => 'Dell laptop', 'asset_category_id' => $it->id, 'quantity' => 1,
            'unit_cost' => 24000000, 'serial_no' => 'DL-778'], $this->br1())->assertOk()->assertJsonPath('total', 48000000);
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk()->assertJsonPath('status', 'posted');

        // Three assets in the register; cost in the category accounts; owed to the supplier; no stock.
        $register = $this->getJson('/api/v1/fixed-assets', $this->admin())->assertOk()->json();
        $this->assertCount(3, $register['rows']);
        $this->assertSame(48000000, $register['totals']['cost']);
        $this->assertSame('DL-778', collect($register['rows'])->firstWhere('description', 'Dell laptop')['serial_no']);
        $this->assertSame(24000000, $this->balance('1720'));
        $this->assertSame(24000000, $this->balance('1730'));
        $this->assertSame(0, Batch::count());
        $this->assertSame(48000000, $this->getJson("/api/v1/suppliers/{$this->supplierId}/payables", $this->br1())->json('balance'));

        // Depreciation: month by month, no skipping, no future.
        $m1 = today()->subMonths(2)->format('Y-m');
        $preview = $this->getJson("/api/v1/depreciation/preview?month={$m1}", $this->admin())->assertOk()->json();
        $ac = (int) round(12000000 * 15 / 100 / 12);   // 150,000 a month each
        $laptop = (int) round(24000000 * 30 / 100 / 12); // 600,000 a month
        $this->assertSame(2 * $ac + $laptop, $preview['total']);
        $this->postJson('/api/v1/depreciation', ['month' => $m1], $this->admin())->assertCreated();
        $this->postJson('/api/v1/depreciation', ['month' => $m1], $this->admin())->assertStatus(422);
        $this->postJson('/api/v1/depreciation', ['month' => today()->format('Y-m')], $this->admin())->assertStatus(422); // skips a month
        $this->postJson('/api/v1/depreciation', ['month' => today()->subMonth()->format('Y-m')], $this->admin())->assertCreated();
        $this->postJson('/api/v1/depreciation', ['month' => today()->addMonth()->format('Y-m')], $this->admin())->assertStatus(422);

        // The balance sheet shows cost and accumulated depreciation apart.
        $this->assertSame(-4 * $ac, $this->balance('1721'));
        $this->assertSame(-2 * $laptop, $this->balance('1731'));
        $this->assertSame(4 * $ac + 2 * $laptop, $this->balance('6300'));
        $bs = collect($this->getJson('/api/v1/accounts/balance-sheet', $this->admin())->json('sections.0.rows'))->keyBy('account.code');
        $this->assertSame(24000000, $bs['1720']['amount']);
        $this->assertSame(-4 * $ac, $bs['1721']['amount']);

        // Undo the latest, run it again.
        $this->postJson('/api/v1/depreciation/undo', [], $this->admin())->assertOk();
        $this->assertSame(-2 * $ac, $this->balance('1721'));
        $this->postJson('/api/v1/depreciation', ['month' => today()->subMonth()->format('Y-m')], $this->admin())->assertCreated();

        // Sell the laptop for Rs 2,20,000: book value 240,000 − 12,000 = 228,000 → loss Rs 8,000.
        $laptopId = collect($this->getJson('/api/v1/fixed-assets', $this->admin())->json('rows'))->firstWhere('description', 'Dell laptop')['id'];
        $this->postJson("/api/v1/fixed-assets/{$laptopId}/dispose", ['disposed_on' => today()->toDateString(), 'amount' => 22000000, 'reason' => 'Sold'], $this->admin())->assertOk();
        $this->assertSame(0, $this->balance('1730'));
        $this->assertSame(0, $this->balance('1731'));
        $this->assertSame(-(24000000 - 2 * $laptop - 22000000), $this->balance('4910'));
        $this->assertCount(2, $this->getJson('/api/v1/fixed-assets', $this->admin())->json('rows'));

        // Depreciated assets: the GRN can no longer be reversed.
        $this->postJson("/api/v1/grns/{$grn}/reverse", ['reason' => 'Wrong'], $this->br1())->assertStatus(422);
        $tb = $this->getJson('/api/v1/accounts/trial-balance', $this->admin())->json();
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
    }

    public function test_existing_assets_and_reversal(): void
    {
        $furniture = AssetCategory::where('name', 'Furniture & fixtures')->first();
        $this->postJson('/api/v1/fixed-assets', ['branch_id' => $this->branches['BR1']->id, 'asset_category_id' => $furniture->id, 'description' => 'Counter',
            'acquired_on' => '2023-01-10', 'cost' => 50000000, 'opening_depreciation' => 15000000], $this->admin())->assertCreated();
        $row = $this->getJson('/api/v1/fixed-assets', $this->admin())->json('rows.0');
        $this->assertSame([15000000, 35000000], [$row['depreciated'], $row['book_value']]);

        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId, 'kind' => 'asset'], $this->br1())->json('id');
        $this->postJson("/api/v1/grns/{$grn}/asset-items", ['description' => 'Fridge', 'asset_category_id' => $furniture->id, 'quantity' => 1, 'unit_cost' => 9000000], $this->br1())->assertOk();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();
        $this->assertCount(2, $this->getJson('/api/v1/fixed-assets', $this->admin())->json('rows'));
        $this->postJson("/api/v1/grns/{$grn}/reverse", ['reason' => 'Wrong supplier'], $this->br1())->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/fixed-assets', $this->admin())->json('rows'));
        $this->assertSame(0, $this->balance('1710') - 0); // the existing counter is in the opening entry, not posted here
    }
}
