<?php

namespace Database\Seeders;

use App\Services\PosSandboxService;
use Illuminate\Database\Seeder;

class PosDemoSeeder extends Seeder
{
    public function run(): void
    {
        app(PosSandboxService::class)->resetSandbox('SBX-PUBLIC');
    }
}
