<?php

namespace App\Console\Commands;

use App\Http\Controllers\HuwaieSnmpController;
use App\Services\HuaweiOltSnmpService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FetchHuaweiRegisteredOnts extends Command
{
    protected $signature = 'huawei:fetch-onts';

    protected $description = 'Fetch registered Huawei OLT ONTs and save them to the database';

    public function handle(HuaweiOltSnmpService $snmp, HuwaieSnmpController $controller): int
    {
        try {
            $count = $controller->syncRegisteredOnts($snmp);
            $this->info("Fetched and saved {$count} Huawei OLT ONT(s).");

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            Log::warning('Scheduled Huawei OLT ONT fetch failed.', [
                'error' => $exception->getMessage(),
            ]);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
