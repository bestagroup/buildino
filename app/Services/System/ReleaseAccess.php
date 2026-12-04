<?php

namespace App\Services\System;

use App\Models\User;

final class ReleaseAccess
{
    public function allows(?User $user): bool
    {
        return $user && $user->is_active && ! $user->is_blocked
            && strtolower(trim($user->email ?? '')) === 'hosseindbk@gmail.com'
            && $user->mobile === '09128119938'
            && $user->userRoleAssignments()->active()->whereNull('scope_type')->whereNull('scope_id')
                ->whereHas('role', fn ($query) => $query->where('name', 'superadmin'))->exists();
    }
}
