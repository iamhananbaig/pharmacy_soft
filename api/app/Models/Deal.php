<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An offer the till applies by itself — see DealService and the deals migration. */
class Deal extends Model
{
    public const TYPES = ['buy_get', 'product_off', 'bundle', 'bill_off'];

    protected $fillable = ['name', 'type', 'is_active', 'auto_apply', 'starts_on', 'ends_on', 'branch_ids', 'buy_qty', 'get_qty', 'percent', 'amount', 'min_total', 'notes', 'created_by'];

    protected $attributes = ['is_active' => true, 'auto_apply' => true];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean', 'auto_apply' => 'boolean', 'starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d', 'branch_ids' => 'array',
            'buy_qty' => 'integer', 'get_qty' => 'integer', 'percent' => 'float', 'amount' => 'integer', 'min_total' => 'integer',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(DealItem::class);
    }

    /** Running today at this branch. */
    public function scopeRunning(Builder $q, Branch $branch): Builder
    {
        $today = today()->toDateString();

        return $q->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))
            ->where(fn ($q) => $q->whereNull('branch_ids')->orWhereJsonContains('branch_ids', $branch->id));
    }

    /**
     * What a pick of this deal at the till puts on the bill: `[[DealItem, quantity in its pack]]`
     * — buy X + get Y of the first product (or the buy and the free products), every bundle item,
     * one of each discounted product; nothing for a bill offer.
     *
     * @return list<array{0: DealItem, 1: int}>
     */
    public function packageLines(): array
    {
        $buy = $this->items->where('role', 'buy')->values();
        $get = $this->items->where('role', 'get')->values();

        return match ($this->type) {
            'buy_get' => $buy->isEmpty() ? [] : ($get->isEmpty()
                ? [[$buy[0], (int) $this->buy_qty + (int) $this->get_qty]]
                : [[$buy[0], (int) $this->buy_qty], [$get[0], (int) $this->get_qty]]),
            'bundle' => $this->items->map(fn (DealItem $i) => [$i, $i->quantity])->values()->all(),
            'product_off' => $this->items->map(fn (DealItem $i) => [$i, 1])->values()->all(),
            default => [],
        };
    }

    /** "Buy 2 get 1 free", "15% off", "Rs 200 off bills over Rs 5,000"… */
    public function describe(): string
    {
        $rs = fn (?int $p) => 'Rs '.number_format(($p ?? 0) / 100, ($p ?? 0) % 100 ? 2 : 0);

        return match ($this->type) {
            'buy_get' => "Buy {$this->buy_qty} get {$this->get_qty} free",
            'product_off' => $this->percent ? rtrim(rtrim(number_format($this->percent, 2), '0'), '.').'% off' : $rs($this->amount).' off each',
            'bundle' => 'Together for '.$rs($this->amount),
            'bill_off' => ($this->percent ? rtrim(rtrim(number_format($this->percent, 2), '0'), '.').'%' : $rs($this->amount)).' off bills of '.$rs($this->min_total).' or more',
            default => $this->type,
        };
    }
}
