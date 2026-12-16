<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolesSeeder::class,
            DemoSeeder::class,
            BankingDemoSeeder::class,
            DocumentsDemoSeeder::class,
            InvoicesDemoSeeder::class,
            TreasuryDemoSeeder::class,
            OperationsDemoSeeder::class,
            OrdersDemoSeeder::class,
        ]);
    }
}
