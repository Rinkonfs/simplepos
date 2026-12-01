<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(['email' => 'admin@pos.test'], [
            'name' => 'super admin',
            'password' => Hash::make('password'),
            'role' => 'super_admin',
            'locale' => 'en',
            'email_verified_at' => now(),
        ]);

        User::updateOrCreate(['email' => 'seller@pos.test'], [
            'name' => 'store seller',
            'password' => Hash::make('password'),
            'role' => 'seller',
            'locale' => 'id',
            'email_verified_at' => now(),
        ]);

        User::updateOrCreate(['email' => 'customer@pos.test'], [
            'name' => 'customer user',
            'password' => Hash::make('password'),
            'role' => 'customer',
            'locale' => 'bn',
            'email_verified_at' => now(),
        ]);
    }
}