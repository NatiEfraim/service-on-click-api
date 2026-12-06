<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CurrentUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->full_name,
            'personal_number' => $this->personal_number,
            'roles' => $this->roles
                ->map(fn ($role): array => ['display_name' => $role->display_name ?? $role->name])
                ->values(),
        ];
    }
}
