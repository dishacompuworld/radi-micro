<?php

namespace App\Console\Commands;

use App\Http\Controllers\HuwaieSnmpController;
use App\Services\HuaweiOltSnmpService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FetchHuaweiServicePorts extends Command
{
    protected $signature = 'huawei:fetch-service-ports';

    protected $description = 'Fetch Huawei OLT service ports and save them to the database';

    public function handle(HuaweiOltSnmpService $snmp, HuwaieSnmpController $controller): int
    {
        try {
            $count = $controller->syncServicePorts($snmp);
            $this->info("Fetched and saved {$count} Huawei OLT service port(s).");

            return self::SUCCESS;
        } catch (RuntimeException $exception) {
            Log::warning('Scheduled Huawei OLT service-port fetch failed.', [
                'error' => $exception->getMessage(),
            ]);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
