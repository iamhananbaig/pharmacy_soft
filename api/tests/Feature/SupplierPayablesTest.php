<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\WithholdingTax;
use App\Support\AccountsConfig;
use App\Support\ChartOfAccounts;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Invoices against GRNs, advances, payments with tax withheld at dated filer / non-filer rates, deposits. */
class SupplierPayablesTest extends TestCase
{
    private array $units;

    private int $supplierId;

    private int $productId;

    private int $bank;

    private int $incomeId;

    private \Closure $rate;

    protected function setUp(): void
    {
        parent::setUp();
        AccountsConfig::put(['stock_vouchers' => 'auto', 'stock_vouchers_since' => '']);
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subMonths(2)->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $p = $this->postJson('/api/v1/products', [
            'name' => 'Panadol', 'strength' => '500mg', 'dosage_form' => 'tablet', 'tax_rate' => 0,
            'units' => [['name' => 'Tablet', 'multiplier' => 1], ['name' => 'Box', 'multiplier' => 100, 'is_purchase_unit' => true]],
        ], $this->admin())->assertCreated()->json();
        $this->productId = $p['id'];
        $this->units = array_column($p['units'], 'id', 'name');
        $this->supplierId = $this->postJson('/api/v1/suppliers', ['name' => 'Muller & Phipps', 'ntn' => '1234567-8'], $this->admin())->json('id');
        $this->bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'HBL', 'type' => 'asset', 'kind' => 'bank',
            'parent_id' => Account::where('code', '1200')->value('id')], $this->admin())->assertCreated()->json('id');

        // Income tax: 1% / 2% until last month, then 1.5% / 3%. Sales tax withheld: 20% of the sales tax (filers), 100% (non-filers).
        $income = WithholdingTax::where('kind', 'income')->value('id');
        $sales = WithholdingTax::where('kind', 'sales')->value('id');
        $rate = fn (int $tax, string $from, float $filer, float $non, array $entities = [], string $code = '64060001') => $this->postJson("/api/v1/withholding-taxes/{$tax}/rates", [
            'effective_from' => $from, 'section' => '153(1)(a)', 'tax_code' => $code, 'description' => 'Sale of goods', 'entities' => $entities, 'filer_rate' => $filer, 'non_filer_rate' => $non,
        ], $this->admin());
        $rate($income, '2020-01-01', 1, 2)->assertCreated();
        $rate($income, today()->subDays(5)->toDateString(), 1.5, 3)->assertCreated();
        // Companies pay a different rate from the same day; the same day for "all" again is refused.
        $rate($income, today()->subDays(5)->toDateString(), 1.5, 3)->assertStatus(422);
        $this->postJson("/api/v1/withholding-taxes/{$income}/rates", ['effective_from' => '2020-01-01', 'filer_rate' => 1, 'non_filer_rate' => 2], $this->admin())->assertStatus(422); // section, code needed
        $rate($sales, '2020-01-01', 20, 100)->assertCreated();
        $this->incomeId = $income;
        $this->rate = $rate;
    }

    private function br1(): array
    {
        return $this->admin($this->branches['BR1']);
    }

    private function receive(int $boxes, int $cost): int
    {
        $grn = $this->postJson('/api/v1/grns', ['supplier_id' => $this->supplierId], $this->br1())->json('id');
        $this->postJson("/api/v1/grns/{$grn}/items", ['product_id' => $this->productId, 'product_unit_id' => $this->units['Box'],
            'quantity' => $boxes, 'unit_cost' => $cost, 'batch_no' => Str::random(5), 'expiry' => today()->addYear()->format('m/Y')], $this->br1())->assertCreated();
        $this->postJson("/api/v1/grns/{$grn}/post", [], $this->br1())->assertOk();

        return $grn;
    }

    private function balance(string $key): int
    {
        $id = ChartOfAccounts::system($key)->id;

        return collect($this->getJson('/api/v1/accounts', $this->admin())->json())->firstWhere('id', $id)['balance'];
    }

    public function test_invoice_advance_payment_tax_and_deposit(): void
    {
        $grn = $this->receive(10, 100000); // Rs 10,000
        $this->assertSame([$grn], array_column($this->getJson('/api/v1/supplier-invoices/uninvoiced', $this->br1())->json(), 'id'));

        // The invoice must match the GRN, or carry a reason for the difference.
        $invoice = ['grn_id' => $grn, 'invoice_no' => 'INV-77', 'invoice_date' => today()->toDateString(), 'amount' => 1000500, 'sales_tax' => 150000];
        $this->postJson('/api/v1/supplier-invoices', $invoice, $this->br1())->assertStatus(422);
        $inv = $this->postJson('/api/v1/supplier-invoices', [...$invoice, 'difference_reason' => 'Freight on the invoice'], $this->br1())->assertCreated()->json();
        $this->assertSame(500, $inv['difference']);
        $this->postJson('/api/v1/supplier-invoices', [...$invoice, 'invoice_no' => 'INV-78', 'difference_reason' => 'x x x'], $this->br1())->assertStatus(422); // one invoice per GRN
        $this->postJson("/api/v1/grns/{$grn}/reverse", ['reason' => 'Wrong'], $this->br1())->assertStatus(422); // invoiced

        // Advance of Rs 2,000 to a non-filer: 2% then (rate changed 5 days ago) 3% of it withheld.
        $this->putJson("/api/v1/suppliers/{$this->supplierId}", ['income_tax_filer' => false], $this->admin())->assertOk();
        $old = $this->postJson('/api/v1/supplier-advances', ['supplier_id' => $this->supplierId, 'advance_date' => today()->subDays(10)->toDateString(),
            'amount' => 100000, 'method' => 'bank', 'account_id' => $this->bank], $this->br1())->assertCreated()->json();
        $this->assertSame(2000, $old['tax_withheld']); // old rate
        $adv = $this->postJson('/api/v1/supplier-advances', ['supplier_id' => $this->supplierId, 'advance_date' => today()->toDateString(),
            'amount' => 200000, 'method' => 'bank', 'account_id' => $this->bank], $this->br1())->assertCreated()->json();
        $this->assertSame(6000, $adv['tax_withheld']);
        $this->assertSame(194000, $adv['paid']);
        $this->postJson("/api/v1/supplier-advances/{$old['id']}/void", ['reason' => 'Paid twice'], $this->br1())->assertOk();

        // Pay half the invoice (Rs 5,002.50): Rs 2,000 from the advance; income tax 3% on the rest; sales tax withheld (non-filer for
        // income tax only — sales tax filer) 20% of half the invoice's sales tax.
        $open = $this->getJson("/api/v1/suppliers/{$this->supplierId}/payables", $this->br1())->assertOk()->json();
        $this->assertSame(1000500, $open['invoices'][0]['due']);
        $this->assertSame([200000], array_column($open['advances'], 'left'));
        $pay = $this->postJson('/api/v1/supplier-payments/invoices', [
            'supplier_id' => $this->supplierId, 'payment_date' => today()->toDateString(), 'method' => 'bank', 'account_id' => $this->bank,
            'invoices' => [['id' => $inv['id'], 'amount' => 500250]], 'advances' => [['id' => $adv['id'], 'amount' => 200000]],
        ], $this->br1())->assertCreated()->json();
        $income = (int) round(300250 * 3 / 100);
        $sales = (int) round(75000 * 20 / 100);
        $this->assertSame([500250, 200000, $income + $sales, 300250 - $income - $sales], [$pay['settled'], $pay['advance_adjusted'], $pay['tax_withheld'], $pay['amount']]);

        // The supplier is owed what's left; advances are used up; withheld tax waits for deposit.
        $this->assertSame(1000500 - 500250, $this->getJson("/api/v1/suppliers/{$this->supplierId}/payables", $this->br1())->json('balance'));
        $this->assertSame(0, $this->balance('supplier_advances'));
        $this->assertSame($income + 6000, $this->balance('wht_income'));
        $this->assertSame($sales, $this->balance('wht_sales'));
        $entry = JournalEntry::where('type', 'supplier-payment')->latest('id')->first();
        $this->assertStringContainsString('invoice INV-77 (', $entry->memo);
        $check = collect($this->getJson('/api/v1/accounts/books-check', $this->admin())->json('rows'))->keyBy('key');
        $this->assertSame(0, $check['payables']['difference']);

        // Can't over-pay the invoice.
        $this->postJson('/api/v1/supplier-payments/invoices', ['supplier_id' => $this->supplierId, 'payment_date' => today()->toDateString(), 'method' => 'bank',
            'account_id' => $this->bank, 'invoices' => [['id' => $inv['id'], 'amount' => 600000]]], $this->br1())->assertStatus(422);

        // A different tax amount needs a reason.
        $incomeId = WithholdingTax::where('kind', 'income')->value('id');
        $this->postJson('/api/v1/supplier-payments/invoices', ['supplier_id' => $this->supplierId, 'payment_date' => today()->toDateString(), 'method' => 'bank',
            'account_id' => $this->bank, 'invoices' => [['id' => $inv['id'], 'amount' => 100000]], 'taxes' => [['withholding_tax_id' => $incomeId, 'amount' => 0]]], $this->br1())->assertStatus(422);

        // Deposit the income tax withheld; then the payment can't be voided until the deposit is.
        $rows = $this->getJson('/api/v1/withholding/deductions?deposited=0&withholding_tax_id='.$incomeId, $this->admin())->assertOk()->json('rows');
        $this->assertCount(2, $rows); // the advance and the payment (the voided advance's is gone)
        $this->assertSame(['153(1)(a)', '64060001'], [$rows[0]['section'], $rows[0]['tax_code']]);
        $dep = $this->postJson('/api/v1/withholding/deposits', ['withholding_tax_id' => $incomeId, 'deposit_date' => today()->toDateString(), 'cpr_no' => 'CPR-123',
            'account_id' => $this->bank, 'deduction_ids' => array_column($rows, 'id')], $this->admin())->assertCreated()->json();
        $this->assertSame(0, $this->balance('wht_income'));
        $this->postJson("/api/v1/supplier-payments/{$pay['id']}/void", ['reason' => 'Wrong'], $this->br1())->assertStatus(422);
        $this->postJson("/api/v1/withholding/deposits/{$dep['id']}/void", ['reason' => 'Wrong CPR'], $this->admin())->assertOk();
        $this->postJson("/api/v1/supplier-payments/{$pay['id']}/void", ['reason' => 'Wrong'], $this->br1())->assertOk();

        // Voided: the whole invoice is due again and the advance is back.
        $open = $this->getJson("/api/v1/suppliers/{$this->supplierId}/payables", $this->br1())->json();
        $this->assertSame(1000500, $open['invoices'][0]['due']);
        $this->assertSame([200000], array_column($open['advances'], 'left'));
        $this->assertSame(1000500, $open['balance']);
        $this->assertSame(200000, $this->balance('supplier_advances'));

        // The rate used: the non-filer income tax rate in force today, with its section and code.
        $preview = fn () => $this->postJson('/api/v1/supplier-payments/preview-tax', ['supplier_id' => $this->supplierId, 'date' => today()->toDateString(), 'income_base' => 100000], $this->br1())->json();
        $this->assertSame([3.0, '153(1)(a)', '64060001'], [(float) $preview()[0]['rate'], $preview()[0]['section'], $preview()[0]['tax_code']]);

        // Only the accountant pays suppliers.
        $manager = $this->makeUser(['branch-manager'], ['BR1']);
        $this->postJson('/api/v1/supplier-payments', ['supplier_id' => $this->supplierId, 'amount' => 100, 'method' => 'cash'], $this->bearer($manager['token'], $this->branches['BR1']))->assertForbidden();

        // A store keeper can't post invoices or pay against them.
        $keeper = $this->makeUser(['store-keeper'], ['BR1']);
        $this->postJson('/api/v1/supplier-invoices', [...$invoice, 'invoice_no' => 'X'], [...$this->bearer($keeper['token'], $this->branches['BR1'])])->assertForbidden();
    }

    public function test_rates_by_entity_type(): void
    {
        $tomorrow = today()->addDay()->toDateString();
        ($this->rate)($this->incomeId, $tomorrow, 5, 10, ['company'], '64060002')->assertCreated();
        ($this->rate)($this->incomeId, $tomorrow, 5.5, 11, ['aop', 'sole_proprietor'], '64060003')->assertCreated();
        ($this->rate)($this->incomeId, $tomorrow, 6, 12, ['aop'])->assertStatus(422); // AOP already has one from that day
        $preview = fn () => $this->postJson('/api/v1/supplier-payments/preview-tax', ['supplier_id' => $this->supplierId, 'date' => $tomorrow, 'income_base' => 100000], $this->br1());

        // No entity type: the rate for all types (from 5 days ago) still applies.
        $this->assertSame(1.5, (float) $preview()->json('0.rate'));
        $this->putJson("/api/v1/suppliers/{$this->supplierId}", ['entity_type' => 'company'], $this->admin())->assertOk()->assertJsonPath('entity_type', 'company');
        $this->assertSame([5.0, '64060002'], [(float) $preview()->json('0.rate'), $preview()->json('0.tax_code')]);
        $this->putJson("/api/v1/suppliers/{$this->supplierId}", ['entity_type' => 'sole_proprietor'], $this->admin())->assertOk();
        $this->assertSame(5.5, (float) $preview()->json('0.rate'));
    }

    public function test_advance_tax_is_entered_on_the_invoice(): void
    {
        $grn = $this->receive(10, 100000); // Rs 10,000 of goods
        $base = ['grn_id' => $grn, 'invoice_no' => 'AT-1', 'invoice_date' => today()->toDateString(), 'advance_tax' => 5000];
        $this->postJson('/api/v1/supplier-invoices', [...$base, 'amount' => 1000000], $this->br1())->assertStatus(422); // Rs 10,000 + Rs 50 expected
        $this->postJson('/api/v1/supplier-invoices', [...$base, 'amount' => 1005000], $this->br1())->assertCreated()->assertJsonPath('difference', 0);

        // Owed the goods and the tax; the tax is in Advance income tax.
        $this->assertSame(1005000, $this->getJson("/api/v1/suppliers/{$this->supplierId}/payables", $this->br1())->json('balance'));
        $this->assertSame(5000, $this->balance('advance_tax'));
        $check = collect($this->getJson('/api/v1/accounts/books-check', $this->admin())->json('rows'))->keyBy('key');
        $this->assertSame(0, $check['payables']['difference']);

        // Party-wise.
        $report = $this->getJson('/api/v1/withholding/advance-tax', $this->admin())->assertOk()->json();
        $this->assertSame(5000, $report['total']);
        $this->assertSame([['Muller & Phipps', 1, 5000]], array_map(fn ($s) => [$s['name'], $s['count'], $s['advance_tax']], $report['suppliers']));
        $this->assertSame('AT-1', $report['rows'][0]['invoice_no']);
    }
}
