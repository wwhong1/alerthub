<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid'       => $this->uuid,
            'status'     => $this->status,
            'payload'    => $this->payload,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),

            // Conditionally include related resources when they have been eager-loaded
            'subscriber' => new SubscriberResource($this->whenLoaded('subscriber')),
            'alert_rule' => new AlertRuleResource($this->whenLoaded('alertRule')),
        ];
    }
}
