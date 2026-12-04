<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use RuntimeException;

class HuaweiOltSyslogListener extends Command
{
    protected $signature = 'huawei-olt:listen';

    protected $description = 'Receive Huawei OLT syslog messages over UDP';

    public function handle(): int
    {
        if (! function_exists('socket_create')) {
            $this->error('The PHP sockets extension is not enabled.');

            return self::FAILURE;
        }

        $host = (string) config('huawei_olt.syslog.host', '0.0.0.0');
        $port = (int) config('huawei_olt.syslog.port', 514);
        if ($port < 1 || $port > 65535) {
            $this->error('HUAWEI_OLT_SYSLOG_PORT must be between 1 and 65535.');

            return self::FAILURE;
        }

        $socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if ($socket === false) {
            $this->error('Unable to create the Huawei syslog UDP socket: '.socket_strerror(socket_last_error()));

            return self::FAILURE;
        }

        try {
            if (! socket_bind($socket, $host, $port)) {
                throw new RuntimeException(
                    'Unable to bind Huawei syslog UDP port '.$port.': '
                    .socket_strerror(socket_last_error($socket))
                );
            }

            $this->info("Huawei OLT syslog listener running on {$host}:{$port}");

            while (true) {
                $buffer = '';
                $sender = '';
                $senderPort = 0;
                $bytes = @socket_recvfrom($socket, $buffer, 65535, 0, $sender, $senderPort);

                if ($bytes === false) {
                    throw new RuntimeException(
                        'Huawei syslog UDP receive failed: '.socket_strerror(socket_last_error($socket))
                    );
                }

                $message = trim($buffer);
                if ($message !== '') {
                    $this->appendLog(sprintf(
                        '[%s] %s:%d %s',
                        now()->toDateTimeString(),
                        $sender,
                        $senderPort,
                        $message,
                    ));
                }
            }
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            socket_close($socket);
        }
    }

    private function appendLog(string $line): void
    {
        $path = (string) config('huawei_olt.syslog.path');
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Unable to create Huawei syslog directory: {$directory}");
        }

        if (file_put_contents($path, $line.PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Unable to write Huawei syslog file: {$path}");
        }

        $storedLimit = Setting::where('key', 'huawei_olt_log_limit')->value('value');
        $maxLines = max(1, is_numeric($storedLimit)
            ? (int) $storedLimit
            : (int) config('huawei_olt.syslog.max_lines', 2000));
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException("Unable to read Huawei syslog file for row limit: {$path}");
        }

        if (count($lines) <= $maxLines) {
            return;
        }

        $recentLines = array_slice($lines, -$maxLines);
        if (file_put_contents($path, implode(PHP_EOL, $recentLines).PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException("Unable to enforce Huawei syslog row limit: {$path}");
        }
    }
}
