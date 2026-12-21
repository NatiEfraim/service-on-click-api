<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MyBookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'serial_number' => $this->serial_number,
            'status' => [
                'id' => $this->status?->id,
                'name' => $this->status?->name,
                'display_name' => $this->status?->display_name,
            ],
            'parked_status_id' => $this->parked_status_id !== null ? (int) $this->parked_status_id : null,
            'created_at' => $this->resource->israelTime('created_at'),
            'updated_at' => $this->resource->israelTime('updated_at'),
            'booking_type' => [
                'id' => $this->bookingType?->id,
                'display_name' => $this->bookingType?->display_name,
                'icon' => $this->bookingType?->icon,
            ],
        ];
    }
}
