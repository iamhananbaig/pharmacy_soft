<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DepreciationLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['depreciation_run_id', 'fixed_asset_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }
}
