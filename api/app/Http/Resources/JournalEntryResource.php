<?php

namespace App\Http\Resources;

use App\Models\JournalEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin JournalEntry */
class JournalEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'entry_date' => $this->entry_date->toDateString(),
            'type' => $this->type,
            'type_label' => JournalEntry::typeLabel($this->type),
            'is_manual' => in_array($this->type, JournalEntry::MANUAL_TYPES, true),
            'branch' => $this->whenLoaded('branch', fn () => ['id' => $this->branch->id, 'code' => $this->branch->code, 'name' => $this->branch->name]),
            'memo' => $this->memo,
            'payee' => $this->payee,
            'reference' => $this->reference,
            'source_type' => $this->source_type,
            'source_id' => $this->source_id,
            'total' => $this->total,
            'reversal_of' => $this->whenLoaded('reversalOf', fn () => $this->reversalOf ? ['id' => $this->reversalOf->id, 'number' => $this->reversalOf->number] : null),
            'reversed_by' => $this->whenLoaded('reversedBy', fn () => $this->reversedBy ? ['id' => $this->reversedBy->id, 'number' => $this->reversedBy->number] : null),
            'drawer_user' => $this->whenLoaded('drawerUser', fn () => $this->drawerUser ? ['id' => $this->drawerUser->id, 'name' => $this->drawerUser->name] : null),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'created_at' => $this->created_at?->toIso8601String(),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($l) => [
                'id' => $l->id,
                'account' => ['id' => $l->account->id, 'code' => $l->account->code, 'name' => $l->account->name, 'kind' => $l->account->kind],
                'branch_id' => $l->branch_id,
                'debit' => $l->debit,
                'credit' => $l->credit,
                'memo' => $l->memo,
            ])->values()),
        ];
    }
}
