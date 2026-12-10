<?php

namespace App\Console\Commands;

use App\Settings\PlatformSettings;
use Illuminate\Console\Command;

class SeedPlatformSettings extends Command
{
    protected $signature = 'settings:seed';

    protected $description = 'Create missing platform settings with their recommended defaults (idempotent; never overwrites a saved value)';

    public function handle(PlatformSettings $settings): int
    {
        $this->info($settings->seedDefaults().' setting(s) created.');

        return self::SUCCESS;
    }
}
