<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalLine;
use Tests\TestCase;

/** Simple bank reconciliation: tick bank lines as cleared on a date; balances as per books / as cleared. */
class BankReconciliationTest extends TestCase
{
    public function test_tick_lines_as_cleared_and_see_what_is_not_in_the_bank(): void
    {
        $code = fn (string $c) => Account::where('code', $c)->value('id');
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->subDays(10)->toDateString()], $this->admin())->assertOk();
        $bank = $this->postJson('/api/v1/accounts', ['code' => '1201', 'name' => 'Meezan Bank', 'parent_id' => $code('1200'), 'kind' => 'bank'], $this->admin())->json('id');
        $post = fn (array $b) => $this->postJson('/api/v1/journal', ['branch_id' => $this->branches['BR1']->id, ...$b], $this->admin())->assertCreated()->json('id');
        $in = $post(['type' => 'capital', 'account_id' => $bank, 'amount' => 100000, 'entry_date' => today()->subDays(5)->toDateString()]);
        $out = $post(['type' => 'expense', 'account_id' => $code('6190'), 'paid_from_id' => $bank, 'amount' => 30000, 'reference' => 'Chq 0012', 'entry_date' => today()->subDays(2)->toDateString()]);
        $line = fn (int $entry) => JournalLine::where('journal_entry_id', $entry)->where('account_id', $bank)->value('id');
        $url = "/api/v1/accounts/{$bank}/reconciliation";
        $get = fn ($asOf) => $this->getJson("$url?as_of=".$asOf->toDateString(), $this->admin())->assertOk();

        $r = $get(today());
        $this->assertSame([70000, 0, 100000, 30000, 2], [$r->json('book_balance'), $r->json('cleared_balance'), $r->json('deposits_in_transit'), $r->json('payments_not_presented'), count($r->json('open'))]);

        // Not before the voucher's date.
        $this->putJson($url, ['line_ids' => [$line($out)], 'cleared_on' => today()->subDays(3)->toDateString()], $this->admin())->assertStatus(422);
        $this->putJson($url, ['line_ids' => [$line($in)], 'cleared_on' => today()->subDay()->toDateString()], $this->admin())->assertOk();

        $r = $get(today());
        $this->assertSame([70000, 100000, 0, 30000], [$r->json('book_balance'), $r->json('cleared_balance'), $r->json('deposits_in_transit'), $r->json('payments_not_presented')]);
        $this->assertSame([$line($in)], array_column($r->json('cleared'), 'id'));
        $this->assertSame(0, $get(today()->subDays(2))->json('cleared_balance')); // as of before it cleared: still open

        $this->putJson($url, ['line_ids' => [$line($in)], 'cleared_on' => null], $this->admin())->assertOk();
        $this->assertSame(0, $get(today())->json('cleared_balance'));
        $this->getJson("/api/v1/accounts/{$code('6190')}/reconciliation?as_of=".today()->toDateString(), $this->admin())->assertStatus(422);
    }
}
