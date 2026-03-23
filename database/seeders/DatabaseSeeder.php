<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $users = [
            ['name' => 'Syed Rafid', 'email' => 'syed.rafid@gmail.com'],
            ['name' => 'Syed Taymur',     'email' => 'syed.taymur@gmail.com'],
            ['name' => 'Syeda Jasmin',   'email' => 'syeda.jasmin@gmail.com'],
        ];

        foreach ($users as $userData) {
            User::firstOrCreate(
                ['email' => $userData['email']],
                [
                    'name'          => $userData['name'],
                    'storage_limit' => User::DEFAULT_STORAGE_LIMIT, // 500 MB
                    'storage_used'  => 0,
                ]
            );
        }

        $this->command->info('✅ Created 3 sample users (User 1, 2, 3).');
    }
}
