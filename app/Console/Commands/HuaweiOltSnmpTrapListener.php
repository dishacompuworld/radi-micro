<?php

namespace App\Console\Commands;

use App\Models\HuaweiOnt;
use App\Models\Setting;
use App\Services\SnmpTrapDecoder;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

class HuaweiOltSnmpTrapListener extends Command
{
    protected $signature = 'huawei-olt:listen-traps';

    protected $description = 'Receive Huawei OLT SNMPv1/v2c traps over UDP';

    public function handle(SnmpTrapDecoder $decoder): int
    {
        if (! function_exists('socket_create')) {
            $this->error('The PHP sockets extension is not enabled.');

            return self::FAILURE;
        }

        $host = (string) config('huawei_olt.traps.host', '0.0.0.0');
        $port = (int) config('huawei_olt.traps.port', 162);
        if ($port < 1 || $port > 65535) {
            $this->error('HUAWEI_OLT_SNMP_TRAP_PORT must be between 1 and 65535.');

            return self::FAILURE;
        }

        $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            $this->error('Unable to create the Huawei SNMP trap UDP socket: '.socket_strerror(socket_last_error()));

            return self::FAILURE;
        }

        try {
            if (! socket_bind($socket, $host, $port)) {
                throw new RuntimeException(
                    'Unable to bind Huawei SNMP trap UDP port '.$port.': '
                    .socket_strerror(socket_last_error($socket))
                );
            }

            $this->info("Huawei OLT SNMP trap listener running on {$host}:{$port}");

            while (true) {
                $buffer = '';
                $sender = '';
                $senderPort = 0;
                $bytes = @socket_recvfrom($socket, $buffer, 65535, 0, $sender, $senderPort);

                if ($bytes === false) {
                    throw new RuntimeException(
                        'Huawei SNMP trap UDP receive failed: '.socket_strerror(socket_last_error($socket))
                    );
                }

                try {
                    $trap = $decoder->decode($buffer);
                    if ($decoder->isDuplicateVtySessionTrap($trap['trap_oid'], $trap['varbinds'])) {
                        continue;
                    }

                    $this->appendTrap([
                        'received' => now()->toDateTimeString(),
                        'source_ip' => $sender,
                        'source_port' => $senderPort,
                        'version' => $trap['version'],
                        'trap_oid' => $trap['trap_oid'],
                        'message' => $trap['message'],
                        'varbinds' => $trap['varbinds'],
                    ]);
                    $runState = $decoder->huaweiRunState(
                        (string) $trap['trap_oid'],
                        $trap['varbinds'],
                    );
                    if ($runState !== null) {
                        $attributes = [
                            'status' => $runState['status'],
                            'last_activity' => now()->toDateTimeString(),
                            'updated_at' => now(),
                        ];
                        foreach (['vendor', 'model', 'firmware_version', 'hardware_version', 'product_type'] as $field) {
                            if (isset($runState[$field])) {
                                $attributes[$field] = $runState[$field];
                            }
                        }

                        $updated = HuaweiOnt::query()
                            ->where('pon', $runState['pon'])
                            ->where('ont_id', $runState['ont_id'])
                            ->update($attributes);
                        if ($updated === 1) {
                            $this->info(
                                'Updated Huawei ONT '.$runState['ont_id'].' on '
                                .$runState['pon'].' to '.$runState['status']
                            );
                        }
                    }
                } catch (InvalidArgumentException $exception) {
                    $this->warn("Ignored malformed or unsupported SNMP packet from {$sender}: ".$exception->getMessage());
                }
            }
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            socket_close($socket);
        }
    }

    private function appendTrap(array $trap): void
    {
        $path = (string) config('huawei_olt.traps.path');
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create Huawei SNMP trap directory: {$directory}");
        }

        $line = json_encode($trap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false || file_put_contents($path, $line.PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Unable to write Huawei SNMP trap file: {$path}");
        }

        $storedLimit = Setting::where('key', 'huawei_olt_log_limit')->value('value');
        $maxLines = max(1, is_numeric($storedLimit)
            ? (int) $storedLimit
            : (int) config('huawei_olt.traps.max_lines', 2000));
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException("Unable to read Huawei SNMP trap file for row limit: {$path}");
        }

        if (count($lines) <= $maxLines) {
            return;
        }

        if (file_put_contents($path, implode(PHP_EOL, array_slice($lines, -$maxLines)).PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException("Unable to enforce Huawei SNMP trap row limit: {$path}");
        }
    }
}
