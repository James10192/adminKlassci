<?php

namespace App\Services\Saas;

use App\Models\User;

final class SaasCapabilities
{
    public const VIEW = 'saas.reconciliation.view';
    public const PROPOSE = 'saas.reconciliation.propose';
    public const REVIEW = 'saas.reconciliation.review';
    public const MANAGE_CATALOG = 'saas.catalog.manage';
    public const MANAGE_GROUP_MEMBERSHIP = 'saas.groups.membership.manage';
    public const MANAGE_GROUP_MEMBERS = 'saas.groups.members.manage';

    public const ACQUISITION_VIEW = 'saas.acquisition.view';
    public const ACQUISITION_MANAGE = 'saas.acquisition.manage';

    public const ACQUISITION_ASSIGN = 'saas.acquisition.assign';
    public const ACQUISITION_ALL = 'saas.acquisition.all';

    public static function allows(?User $user, string $ability): bool
    {
        if ($user === null || ! $user->is_active || $user->deleted_at !== null) {
            return false;
        }

        return in_array(
            $ability,
            config('saas.capabilities_by_role.'.$user->role, []),
            true
        );
    }
}
