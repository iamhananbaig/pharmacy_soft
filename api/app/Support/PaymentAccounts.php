<?php

namespace App\Support;

use App\Exceptions\BusinessRuleException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\User;
use App\Services\JournalService;

/**
 * Checks the account and the cashier's drawer chosen for a customer or supplier payment.
 * Cash goes through the branch's cash account (optionally a cashier's drawer); other methods
 * name the bank / wallet account — required for supplier payments once the books run.
 */
final class PaymentAccounts
{
    /** A bank / wallet / other non-cash asset account for a payment, or null for cash. */
    public static function account(?int $id, string $method, string $date, bool $required): ?int
    {
        if ($method === 'cash') {
            return null;
        }
        if (! $id) {
            if ($required && JournalService::books($date)) {
                throw new BusinessRuleException('Pick the bank or wallet account the payment went through.', ['account_id' => ['Pick the account.']]);
            }

            return null;
        }
        $account = Account::find($id);
        if (! $account || $account->is_group || ! $account->is_active || $account->type !== 'asset' || $account->kind === 'cash' || $account->system_key) {
            throw new BusinessRuleException('Pick an active bank, wallet or other money account (not a branch’s cash).', ['account_id' => ['Not a usable account.']]);
        }

        return $account->id;
    }

    /** A cashier of this branch whose drawer the cash came out of (cash payments only). */
    public static function drawer(?int $userId, string $method, Branch $branch): ?int
    {
        if (! $userId) {
            return null;
        }
        if ($method !== 'cash') {
            throw new BusinessRuleException('Only cash comes out of a drawer.');
        }
        $user = User::find($userId);
        if (! $user || ! $user->is_active || ! $user->canUseBranch($branch) || ! $user->can('sales:create')) {
            throw new BusinessRuleException('That person doesn’t keep a drawer at this branch.', ['drawer_user_id' => ['Not a cashier here.']]);
        }

        return $user->id;
    }
}
