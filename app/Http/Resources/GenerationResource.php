<?php

namespace App\Http\Resources;

use App\Models\Generation;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A generation as its owner sees it. Amounts travel as exact strings with a display
 * value, never as JavaScript numbers. Our provider cost stays on the server.
 *
 * @mixin Generation
 */
class GenerationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $expired = $this->image_url !== null && $this->imageHasExpired();

        return [
            'id' => $this->ulid,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'in_flight' => ! $this->status->isFinal(),
            'prompt' => $this->prompt,
            'size' => $this->size->value,
            'size_label' => $this->size->label(),
            'quality' => $this->quality->value,
            'quality_label' => $this->quality->label(),
            'reference_images' => $this->reference_images,
            'estimate' => [
                'min' => Money::present($this->estimate_min_nanos),
                'max' => Money::present($this->estimate_max_nanos),
            ],
            'charge' => $this->charge_nanos === null ? null : Money::present($this->charge_nanos),
            'usage' => $this->usage()?->toArray(),
            'image_url' => $expired ? null : $this->image_url,
            'image_expired' => $expired,
            'image_url_expires_at' => $this->image_url_expires_at?->toIso8601String(),
            'error_code' => $this->error_code,
            'error_message' => $this->error_message,
            'created_at' => $this->created_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
        ];
    }
}
