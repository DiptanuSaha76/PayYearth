<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * PayYearth ships without sample merchants, demo accounts or fake transactions.
 *
 * Create the first administrator with the browser installer (/install) or with
 *   php artisan app:create-admin admin@yourdomain.com --name="Your Name"
 * and add merchants from Admin → Merchants → Add merchant.
 *
 * Automated tests build their own fixtures with factories and never rely on this seeder.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->command?->info('No seed data: PayYearth does not create demo accounts. Use app:create-admin to create an administrator.');
    }
}
