<?php

namespace App\Http\Resources;

use App\Models\CreditTransaction;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One ledger line as its owner sees it.
 *
 * @mixin CreditTransaction
 */
class CreditTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'amount' => Money::present($this->amount_nanos),
            'balance_after' => Money::present($this->balance_after_nanos),
            'description' => $this->description,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
