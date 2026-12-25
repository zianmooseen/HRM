<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class PlatformAdminSeeder extends Seeder
{
    public function run(): void
    {
        // Production administrators require explicitly configured credentials.
        $local = app()->environment(['local', 'testing']);
        $username = config('seeding.admin_username') ?: ($local ? 'sys.admin' : null);
        $email = config('seeding.admin_email') ?: ($local ? 'sys.admin@example.local' : null);
        $password = config('seeding.admin_password') ?: ($local ? 'sys.admin' : null);
        if (! $username || ! $email || ! $password) {
            return;
        }
        $user = User::firstOrCreate(['username' => $username], [
            'name' => config('seeding.admin_name', 'System Admin'), 'email' => $email,
            'password' => $password, 'status' => 'active',
        ]);
        $user->roles()->syncWithoutDetaching([Role::where('slug', 'super_admin')->firstOrFail()->id => ['scope' => 'global']]);
    }
}
