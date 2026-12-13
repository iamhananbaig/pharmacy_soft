<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Services\JournalService;
use Tests\TestCase;

/** A branch-limited user opens a whole-business voucher that has lines in their branch, like the list shows it. */
class VoucherAccessTest extends TestCase
{
    public function test_a_voucher_with_a_line_in_my_branch_opens(): void
    {
        $this->putJson('/api/v1/accounts/settings', ['start_date' => today()->startOfMonth()->toDateString()], $this->admin())->assertOk();
        $code = fn (string $c) => Account::where('code', $c)->first();
        // Header on BR1 (the first branch of a day voucher), one line pair in BR2.
        $entry = app(JournalService::class)->post(['branch' => $this->branches['BR1'], 'date' => today()->toDateString(), 'type' => 'journal', 'memo' => 'Day'], [
            ['account' => $code('6190'), 'debit' => 100, 'credit' => 0, 'branch_id' => $this->branches['BR2']->id],
            ['account' => $code('3100'), 'debit' => 0, 'credit' => 100, 'branch_id' => $this->branches['BR2']->id],
        ]);
        $this->postJson('/api/v1/roles', ['name' => 'branch-accounts', 'permissions' => ['accounts:view']], $this->admin())->assertCreated();
        $br2 = $this->makeUser(['branch-accounts'], ['BR2']);
        $br3 = $this->makeUser(['branch-accounts'], ['BR3']);
        $this->assertContains($entry->id, array_column($this->getJson('/api/v1/journal', $this->bearer($br2['token']))->assertOk()->json('data'), 'id'));
        $this->getJson("/api/v1/journal/{$entry->id}", $this->bearer($br2['token']))->assertOk();
        $this->getJson("/api/v1/journal/{$entry->id}/documents", $this->bearer($br2['token']))->assertOk();
        $this->getJson("/api/v1/journal/{$entry->id}", $this->bearer($br3['token']))->assertForbidden();
    }
}
