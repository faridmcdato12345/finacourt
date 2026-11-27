<?php

namespace App\Policies;

use App\Models\OpenPlay;
use App\Models\Organization;
use App\Models\User;

class OpenPlayPolicy
{
    public function viewAny(User $user, Organization $organization): bool
    {
        return $user->can('manageInventory', $organization);
    }

    public function create(User $user, Organization $organization): bool
    {
        return $user->can('manageInventory', $organization);
    }

    public function view(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageInventory', $openPlay->organization);
    }

    public function update(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageInventory', $openPlay->organization);
    }

    public function delete(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageInventory', $openPlay->organization);
    }
}
