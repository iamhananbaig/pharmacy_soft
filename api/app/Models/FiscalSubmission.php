<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Outbox row for the FBR provider (unused while the provider is Noop). */
class FiscalSubmission extends Model
{
    protected $fillable = ['sale_id', 'provider', 'status', 'attempts', 'request', 'response', 'last_error'];

    protected function casts(): array
    {
        return ['request' => 'array', 'response' => 'array'];
    }
}
