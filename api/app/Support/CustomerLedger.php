<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerLedgerEntry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Writes to and reads a customer's account (all branches; + = the customer owes more). */
final class CustomerLedger
{
    public static function post(Customer $customer, Branch $branch, string $type, int $amount, string $description, ?Model $reference = null, ?int $contactId = null, ?string $date = null): CustomerLedgerEntry
    {
        return CustomerLedgerEntry::create([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'customer_contact_id' => $contactId,
            'entry_date' => $date ?? today()->toDateString(),
            'type' => $type,
            'amount' => $amount,
            'description' => mb_substr($description, 0, 255),
            'reference_type' => $reference ? class_basename($reference) : null,
            'reference_id' => $reference?->getKey(),
            'created_by' => auth()->id(),
        ]);
    }

    public static function balance(int $customerId): int
    {
        return (int) CustomerLedgerEntry::where('customer_id', $customerId)->sum('amount');
    }

    /**
     * Balance split by age: payments and credits settle the oldest bills first, so what is
     * left is the newest bills. → `{ balance, current, d31_60, d61_90, d90_plus, overdue }`
     * where `overdue` = left from bills older than the payment terms.
     *
     * @param  int[]  $customerIds
     * @return array<int, array{balance: int, current: int, d31_60: int, d61_90: int, d90_plus: int, overdue: int}>
     */
    public static function ageing(array $customerIds): array
    {
        if (! $customerIds) {
            return [];
        }
        $terms = Customer::whereIn('id', $customerIds)->pluck('payment_terms_days', 'id');
        $entries = DB::table('customer_ledger_entries')->whereIn('customer_id', $customerIds)
            ->orderBy('entry_date')->orderBy('id')->get(['customer_id', 'entry_date', 'amount'])->groupBy('customer_id');
        $today = today();
        $out = [];
        foreach ($customerIds as $id) {
            $bills = [];
            $credits = 0;
            foreach ($entries[$id] ?? [] as $e) {
                if ($e->amount > 0) {
                    $bills[] = ['date' => $e->entry_date, 'left' => (int) $e->amount];
                } else {
                    $credits += -$e->amount;
                }
            }
            foreach ($bills as &$b) {
                $used = min($b['left'], $credits);
                $b['left'] -= $used;
                $credits -= $used;
            }
            unset($b);
            $row = ['balance' => 0, 'current' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'overdue' => 0];
            foreach ($bills as $b) {
                $age = (int) Carbon::parse($b['date'])->diffInDays($today);
                $bucket = $age <= 30 ? 'current' : ($age <= 60 ? 'd31_60' : ($age <= 90 ? 'd61_90' : 'd90_plus'));
                $row[$bucket] += $b['left'];
                if ($age > (int) ($terms[$id] ?? 30)) {
                    $row['overdue'] += $b['left'];
                }
            }
            $row['balance'] = array_sum(array_map(fn ($b) => $b['left'], $bills)) - $credits;
            $out[$id] = $row;
        }

        return $out;
    }
}
