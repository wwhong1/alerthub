<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid'              => $this->uuid,
            'name'              => $this->name,
            'organization_uuid' => $this->organization->uuid ?? null,
            'created_at'        => $this->created_at?->toIso8601String(),
            'updated_at'        => $this->updated_at?->toIso8601String(),
            'deleted_at'        => $this->deleted_at?->toIso8601String(),
            'subscribers'       => $this->whenLoaded('subscribers', fn () => SubscriberResource::collection($this->subscribers)),
            'alert_rules'       => $this->whenLoaded('alertRules', fn () => AlertRuleResource::collection($this->alertRules)),
        ];
    }
}
