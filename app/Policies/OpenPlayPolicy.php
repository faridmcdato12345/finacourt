<?php

namespace App\Policies;

use App\Models\OpenPlay;
use App\Models\Organization;
use App\Models\User;

class OpenPlayPolicy
{
    public function viewAny(User $user, Organization $organization): bool
    {
        return $user->can('manageBookings', $organization) || $user->can('manageInventory', $organization);
    }

    public function create(User $user, Organization $organization): bool
    {
        return $user->can('manageInventory', $organization);
    }

    public function view(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageBookings', $openPlay->organization) || $user->can('manageInventory', $openPlay->organization);
    }

    public function update(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageInventory', $openPlay->organization);
    }

    public function delete(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageInventory', $openPlay->organization);
    }

    /** Staff with booking access can run attendance, queue, and rotations. */
    public function operate(User $user, OpenPlay $openPlay): bool
    {
        return $user->can('manageBookings', $openPlay->organization) || $user->can('manageInventory', $openPlay->organization);
    }
}
