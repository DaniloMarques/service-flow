<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\User;

/** Own profile: only the name is editable (BR-USR-10, UX-22). */
final class UpdateProfile
{
    public function handle(User $user, string $name): User
    {
        $user->forceFill(['name' => $name])->save();

        return $user;
    }
}
