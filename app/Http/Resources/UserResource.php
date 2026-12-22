<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            // false = roles and permissions to be seen only: a super admin, whom the super admin sees and nobody changes
            // (User::isManageableBy()). Their details the super admin may still change (User::detailsEditableBy()).
            'can_manage' => !$this->isSuperAdmin(),
            'name' => $this->full_name,
            'personal_number' => $this->personal_number,
            'personal_id' => $this->personal_id,
            'phone' => $this->phone,
            'unit_id' => $this->unit_id,
            'unit_name' => $this->relationLoaded('unit') ? $this->unit?->displayName() : null,
            // A unit linked to Vatican (units.vatican_id) is Vatican's: the web console shows it locked (2026-12-22).
            'is_unit_from_vatican' => $this->relationLoaded('unit') && $this->unit?->vatican_id !== null,
            'department_id' => $this->department_id,
            'department_name' => $this->relationLoaded('department') ? $this->department?->name : null,
            'rank_id' => $this->rank_id,
            'rank_name' => $this->relationLoaded('rank') ? $this->rank?->name : null,
            // A rank from Vatican is locked; without one, the web console may set it by hand.
            'is_rank_from_vatican' => (bool) $this->is_rank_from_vatican,
            // false until the users export has written this person's current access into an export file.
            'is_exported_role' => (bool) $this->is_exported_role,
            'roles' => $this->formatRoles(),
            'permissions' => $this->formatPermissions(),
        ];
    }


    /** @return \Illuminate\Support\Collection */
    private function formatRoles()
    {
        return $this->roles
            ->map(fn($role): array => $this->formatRole($role))
            ->values();
    }

    private function formatRole($role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'display_name' => $role->display_name ?? $role->name,
        ];
    }

    /** @return \Illuminate\Support\Collection */
    private function formatPermissions()
    {
        return $this->getAllPermissions()
            ->map(fn($permission): array => $this->formatPermission($permission))
            ->values();
    }

    private function formatPermission($permission): array
    {
        return [
            'id' => $permission->id,
            'name' => $permission->name,
            'display_name' => $permission->display_name ?? $permission->name,
        ];
    }
}
