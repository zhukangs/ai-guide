<?php

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * @return void
     */
    public function run()
    {
        $this->call(AiGuideAdminSeeder::class);
        $this->call(AiGuidePromptSeeder::class);
        $this->call(AiGuideH5ContentSeeder::class);
    }
}
