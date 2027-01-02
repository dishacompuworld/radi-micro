<?php

namespace App\Http\Controllers;

use App\Models\HuaweiOnt;
use App\Models\Setting;
use App\Services\SnmpTrapDecoder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use RuntimeException;

class HuaweiOltLogController extends Controller
{
    private const TRAP_SERVICE_NAME = 'RadiHuaweiOltSnmpTrap';
    private const HUAWEI_MA5800_X2_TRAP_OID = '1.3.6.1.4.1.2011.2.317';

    public function index(): View
    {
        return view('olt.huwaie-logs', [
            'title' => 'Huawei OLT Logs',
            'port' => (int) config('huawei_olt.syslog.port', 514),
            'trapPort' => (int) config('huawei_olt.traps.port', 162),
            'huaweiSourceIp' => (string) config('huawei_olt.syslog.sources.huawei_ip'),
        ]);
    }

    public function recent(SnmpTrapDecoder $decoder): JsonResponse
    {
        $path = (string) config('huawei_olt.syslog.path');
        $lines = [];
        $logs = [];
        $trapPath = (string) config('huawei_olt.traps.path');
        $storedLimit = Setting::where('key', 'huawei_olt_log_limit')->value('value');
        $rowLimit = max(1, is_numeric($storedLimit)
            ? (int) $storedLimit
            : (int) config('huawei_olt.syslog.max_lines', 2000));

        if (is_file($path)) {
            if (! is_readable($path)) {
                throw new RuntimeException('Huawei OLT syslog file is not readable.');
            }

            $contents = file($path, FILE_IGNORE_NEW_LINES);
            if ($contents === false) {
                throw new RuntimeException('Unable to read Huawei OLT syslog file.');
            }

            $syslogLogs = array_map(fn (string $line): array => $this->parseLogLine($line), $contents);
            $tplinkSourceIp = (string) config('huawei_olt.syslog.sources.tplink_ip');
            if ($tplinkSourceIp !== '') {
                $syslogLogs = array_values(array_filter(
                    $syslogLogs,
                    fn (array $log): bool => $log['source_ip'] !== $tplinkSourceIp,
                ));
            }
            $syslogLogs = array_reverse(array_slice($syslogLogs, -$rowLimit));
            $lines = array_column($syslogLogs, 'raw');
            $logs = $syslogLogs;
        }

        if (is_file($trapPath)) {
            if (! is_readable($trapPath)) {
                throw new RuntimeException('Huawei SNMP trap file is not readable.');
            }

            $trapLines = file($trapPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($trapLines === false) {
                throw new RuntimeException('Unable to read Huawei SNMP trap file.');
            }

            $traps = [];
            foreach (array_slice($trapLines, -$rowLimit) as $trapLine) {
                $trap = json_decode($trapLine, true);
                if (! is_array($trap)) {
                    throw new RuntimeException('Huawei SNMP trap file contains malformed JSON.');
                }
                $varbinds = is_array($trap['varbinds'] ?? null) ? $trap['varbinds'] : [];
                $trapOid = (string) ($trap['trap_oid'] ?? '');
                if ($decoder->isDuplicateVtySessionTrap($trapOid, $varbinds)) {
                    continue;
                }

                $traps[] = [
                    'trap' => $trap,
                    'uni_identity' => $decoder->huaweiUniIdentity($trapOid, $varbinds),
                    'run_state' => $decoder->huaweiRunState($trapOid, $varbinds),
                    'mac_identity' => $decoder->huaweiMacIdentity($trapOid, $varbinds),
                    'gpon_alarm_identity' => $decoder->huaweiGponAlarmIdentity($trapOid, $varbinds),
                    'ont_identity' => $decoder->huaweiOntIdentity($trapOid, $varbinds),
                ];
            }

            $ontIdentities = array_values(array_filter(array_merge(
                array_column($traps, 'uni_identity'),
                array_column($traps, 'run_state'),
                array_column($traps, 'mac_identity'),
                array_column($traps, 'gpon_alarm_identity'),
                array_column($traps, 'ont_identity'),
            )));
            $ontDetails = [];
            if ($ontIdentities !== []) {
                $ponPorts = array_values(array_unique(array_column($ontIdentities, 'pon')));
                $ontIds = array_values(array_unique(array_column($ontIdentities, 'ont_id')));
                $onts = HuaweiOnt::query()
                    ->whereIn('pon', $ponPorts)
                    ->whereIn('ont_id', $ontIds)
                    ->get(['pon', 'ont_id', 'description', 'rx_power']);
                foreach ($onts as $ont) {
                    $description = trim((string) $ont->description);
                    $rxPower = trim((string) $ont->rx_power);
                    $ontDetails[$ont->pon.'|'.$ont->ont_id] = [
                        'name' => $description !== '' ? $description : null,
                        'power' => $rxPower !== '' ? $rxPower : null,
                    ];
                }
            }

            foreach ($traps as $entry) {
                $trap = $entry['trap'];
                $version = (string) ($trap['version'] ?? '');
                $trapOid = (string) ($trap['trap_oid'] ?? '');
                $varbinds = is_array($trap['varbinds'] ?? null) ? $trap['varbinds'] : [];
                $identity = $entry['uni_identity'];
                if ($identity === null) {
                    $identity = $entry['run_state'];
                }
                if ($identity === null) {
                    $identity = $entry['mac_identity'];
                }
                if ($identity === null) {
                    $identity = $entry['gpon_alarm_identity'];
                }
                if ($identity === null) {
                    $identity = $entry['ont_identity'];
                }
                $ontDetailsForIdentity = $identity === null
                    ? null
                    : ($ontDetails[$identity['pon'].'|'.$identity['ont_id']] ?? null);
                $ontName = $ontDetailsForIdentity['name'] ?? null;
                $ontPower = $ontDetailsForIdentity['power'] ?? null;
                if ($entry['run_state'] !== null) {
                    $attributes = [
                        'status' => $entry['run_state']['status'],
                        'last_activity' => (string) ($trap['received'] ?? now()->toDateTimeString()),
                        'updated_at' => now(),
                    ];
                    foreach (['vendor', 'model', 'firmware_version', 'hardware_version', 'product_type'] as $field) {
                        if (isset($entry['run_state'][$field])) {
                            $attributes[$field] = $entry['run_state'][$field];
                        }
                    }

                    HuaweiOnt::query()
                        ->where('pon', $entry['run_state']['pon'])
                        ->where('ont_id', $entry['run_state']['ont_id'])
                        ->update($attributes);
                }
                $message = $varbinds !== []
                    ? $decoder->formatTrapMessage($version, $trapOid, $varbinds, $ontName, $ontPower)
                    : (string) ($trap['message'] ?? '');
                $sourceIp = (string) ($trap['source_ip'] ?? '');
                $logs[] = [
                    'received' => (string) ($trap['received'] ?? ''),
                    'source_ip' => $sourceIp,
                    'source_name' => $this->trapSourceName($sourceIp, $trapOid),
                    'transport' => 'SNMP Trap',
                    'message' => $message,
                    'category' => $this->classifyLog($message),
                    'raw' => $message,
                    'trap_oid' => $trapOid,
                    'version' => $version,
                ];
            }
        }

        foreach ($logs as &$log) {
            $log['_sort_timestamp'] = strtotime($log['received']) ?: 0;
        }
        unset($log);
        usort($logs, fn (array $left, array $right): int => $right['_sort_timestamp'] <=> $left['_sort_timestamp']);
        $logs = array_slice($logs, 0, $rowLimit);
        foreach ($logs as &$log) {
            unset($log['_sort_timestamp']);
        }
        unset($log);

        return response()->json([
            'lines' => $lines,
            'logs' => $logs,
            'port' => (int) config('huawei_olt.syslog.port', 514),
            'trap_port' => (int) config('huawei_olt.traps.port', 162),
        ]);
    }

    public function clearLogs(): JsonResponse
    {
        $paths = array_values(array_unique([
            (string) config('huawei_olt.syslog.path'),
            (string) config('huawei_olt.traps.path'),
        ]));

        foreach ($paths as $path) {
            if ($path !== '' && file_exists($path) && (! is_file($path) || ! is_writable($path))) {
                return response()->json([
                    'message' => 'Unable to clear Huawei OLT logs because a log file is not writable.',
                ], 500);
            }
        }

        foreach ($paths as $path) {
            if ($path !== '' && file_exists($path) && file_put_contents($path, '', LOCK_EX) === false) {
                return response()->json([
                    'message' => 'Unable to clear Huawei OLT logs.',
                ], 500);
            }
        }

        return response()->json(['message' => 'Huawei OLT logs cleared.']);
    }

    public function trapStatus(): JsonResponse
    {
        return response()->json($this->getServiceStatus(self::TRAP_SERVICE_NAME, 'Huawei SNMP trap'));
    }

    public function startTrapListener(): JsonResponse
    {
        return $this->controlService('start', self::TRAP_SERVICE_NAME, 'Huawei SNMP trap');
    }

    public function stopTrapListener(): JsonResponse
    {
        return $this->controlService('stop', self::TRAP_SERVICE_NAME, 'Huawei SNMP trap');
    }

    private function parseLogLine(string $line): array
    {
        $received = '';
        $sourceIp = '';
        $message = $line;

        if (preg_match('/^\[(?<received>[^\]]+)\]\s+(?<source>\S+?):\d+\s+(?<message>.*)$/', $line, $matches)) {
            $received = $matches['received'];
            $sourceIp = $matches['source'];
            $message = $matches['message'];
        }

        $message = $this->formatHuaweiSyslogCommand($message);

        return [
            'received' => $received,
            'source_ip' => $sourceIp,
            'source_name' => $this->sourceName($sourceIp),
            'transport' => 'Syslog',
            'message' => $message,
            'category' => $this->classifyLog($message),
            'raw' => $line,
        ];
    }

    private function formatHuaweiSyslogCommand(string $message): string
    {
        if (! preg_match(
            '/hwGponDeviceOntControlReset\.(?<pon_index>\d+)\.(?<ont_id>\d+)\s*=\s*1\b/i',
            $message,
            $command,
        )) {
            return $message;
        }

        $ponIndex = $command['pon_index'];
        $ontId = (int) $command['ont_id'];
        $pon = (string) config('huawei_olt.pon_ports.'.$ponIndex, '');
        if ($pon === '') {
            $unsignedIndex = (int) $ponIndex;
            $slotTwoBase = 4194320384;
            $offset = $unsignedIndex - $slotTwoBase;
            if ($offset >= 0 && $offset <= 15 * 256 && $offset % 256 === 0) {
                $pon = '0/2/'.intdiv($offset, 256);
            }
        }

        $source = '';
        if (preg_match('/(?:^|\s)(?<ip>(?:\d{1,3}\.){3}\d{1,3})(?:\s+cmd:|\s*$)/i', $message, $sourceMatch)) {
            $source = $sourceMatch['ip'];
        }

        $ontName = null;
        if ($pon !== '') {
            try {
                $ontName = trim((string) HuaweiOnt::query()
                    ->where('pon', $pon)
                    ->where('ont_id', $ontId)
                    ->value('description'));
                if ($ontName === '') {
                    $ontName = null;
                }
            } catch (QueryException) {
                $ontName = null;
            }
        }

        $identity = 'ONT '.$ontId;
        if (is_string($ontName) && $ontName !== '') {
            $identity .= ' ('.$ontName.')';
        }
        $location = $pon !== '' ? ' at GPON '.$pon : ' on PON index '.$ponIndex;
        $sourceText = $source !== '' ? ' from '.$source.' via NMS' : ' via NMS';

        return 'event=ONT_REBOOT; ONT reboot requested'.$sourceText.': '
            .$identity.$location;
    }

    private function classifyLog(string $message): string
    {
        if (preg_match('/event=ONT_REBOOT\b/i', $message)) {
            return 'critical';
        }
        if (preg_match('/event=ONT_MAC_EVENT\b/i', $message)) {
            return 'warning';
        }
        if (
            preg_match('/\bfailure\s+cmd:\s*log\s+on\s+fail\b/i', $message)
            || preg_match(
                '/Event\s+Name:\s*The managing user of the equipment logout or logon\b.*'
                .'State:\s*Log\s+on\s+fail\b/is',
                $message,
            )
        ) {
            return 'warning';
        }
        if (preg_match('/event=(?:LOGIN_FAILED|SSH_PROBE|ETHERNET_UPLINK_WARNING)\b/i', $message)) {
            return 'warning';
        }
        if (
            preg_match('/event=UNI_LINK_(?:UP|DOWN)\b/i', $message)
            && preg_match('/\bLAN\s*[1-4]\b/i', $message)
        ) {
            return 'informational';
        }
        if (preg_match('/event=(?:LOGIN_SUCCESS|ONT_ONLINE|ONT_ADDED|ONT_AUTO_FIND|ONT_AUTO_FIND_DETAILS|ONT_LINE_PROFILE_APPLIED|ONT_WAN_PROFILE_APPLIED|ONT_WAN_PROFILE_REMOVED|SERVICE_PORT_CONFIG_APPLIED|SERVICE_PORT_CONFIG_REMOVED|GPON_PORT_ALARM_CLEARED|RECOVERED|CONFIG_SAVE_COMPLETED|DYING_GASP_CLEARED|LOS_CLEARED|OPTICAL_LOW_CLEARED|SIGNAL_DEGRADE_CLEARED)\b/i', $message)) {
            return 'success';
        }
        if (preg_match('/event=(?:ONT_OFFLINE|ONT_LOSI|DYING_GASP|ROGUE_ONT|BOARD_HARDWARE_ALARM|SYSTEM_ALARM|GPON_MAJOR_ALARM_RAISED)\b/i', $message)) {
            return 'critical';
        }
        if (preg_match('/event=(?:DYING_GASP_CLEARED|LOS_CLEARED)\b/i', $message)) {
            return 'success';
        }
        if (preg_match('/event=SIGNAL_DEGRADE\b/i', $message)) {
            return 'critical';
        }
        if (preg_match('/event=OPTICAL_LOW\b/i', $message)) {
            return 'warning';
        }
        if (preg_match('/event=(?:LOGOUT|SSH_SESSION_OPEN|CONFIG_SAVE_STARTED|SYSTEM_STATE_CHANGE|GPON_INTERNAL_NOTICE|BOARD_SUBSYSTEM_NOTICE|BOARD_SUBSYSTEM_STATE|ONT_PROVISIONING_AUDIT|ONT_LINE_PROFILE_CONFIG_CHANGE|SERVICE_PORT_CONFIG_CHANGE|UNI_LINK_UP|UNI_LINK_DOWN)\b/i', $message)) {
            return 'informational';
        }
        if (preg_match('/\blinkDown\b/i', $message)) {
            return 'critical';
        }
        if (preg_match('/\blinkUp\b/i', $message)) {
            return 'success';
        }
        if (preg_match('/\[(?:warning|warn)\]/i', $message)) {
            return 'warning';
        }
        if (preg_match('/\[(?:error|err)\]/i', $message)) {
            return 'error';
        }
        if (preg_match('/\[(?:critical|crit|emergency|alert)\]/i', $message)) {
            return 'critical';
        }
        if (preg_match('/\[(?:info|informational|notice)\]/i', $message)) {
            return 'informational';
        }
        if (preg_match('/lost|disconnected|deactivated successfully|last down causes|LOS|dying-gasp|dying gasp/i', $message)) {
            return 'critical';
        }
        if (preg_match('/\bwarning\b|\bwarn\b|\btimeout\b/i', $message)) {
            return 'warning';
        }
        if (preg_match('/link was down|link was up/i', $message)) {
            return 'informational';
        }
        if (preg_match('/\bactivated successfully|\bconnected/i', $message)) {
            return 'success';
        }

        if (! preg_match('/<(\d+)>/', $message, $matches)) {
            return 'unknown';
        }

        return match ((int) $matches[1] % 8) {
            0, 1, 2 => 'critical',
            3 => 'error',
            4 => 'warning',
            5, 6 => 'informational',
            7 => 'debug',
        };
    }

    private function sourceName(string $sourceIp): string
    {
        if ($sourceIp === '') {
            return 'Other';
        }

        $sources = [
            (string) config('huawei_olt.syslog.sources.huawei_ip') => 'Huawei OLT',
        ];

        return $sources[$sourceIp] ?? 'Other';
    }

    private function trapSourceName(string $sourceIp, string $trapOid): string
    {
        if ($trapOid === self::HUAWEI_MA5800_X2_TRAP_OID) {
            return 'Huawei OLT';
        }

        return $this->sourceName($sourceIp);
    }

    private function getServiceStatus(string $serviceName, string $serviceLabel): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [
                'installed' => false,
                'running' => false,
                'message' => 'The NSSM service controls are available on Windows only.',
            ];
        }

        $output = [];
        $exitCode = 0;
        exec('sc.exe query '.$serviceName.' 2>&1', $output, $exitCode);
        $installed = $exitCode === 0;
        $outputText = implode("\n", array_map('strval', $output));

        return [
            'installed' => $installed,
            'running' => $installed && preg_match('/STATE\s*:\s*\d+\s+RUNNING/i', $outputText) === 1,
            'message' => $installed ? null : $serviceLabel.' NSSM service is not installed.',
        ];
    }

    private function controlService(string $action, string $serviceName, string $serviceLabel): JsonResponse
    {
        $status = $this->getServiceStatus($serviceName, $serviceLabel);
        if (! $status['installed']) {
            return response()->json([
                'success' => false,
                'message' => $status['message'],
                'running' => false,
            ], 503);
        }

        $shouldRun = $action === 'start';
        if ($status['running'] === $shouldRun) {
            return response()->json([
                'success' => true,
                'message' => $serviceLabel.' service is already '.($shouldRun ? 'running.' : 'stopped.'),
                'running' => $status['running'],
            ]);
        }

        $output = [];
        $exitCode = 0;
        exec('sc.exe '.$action.' '.$serviceName.' 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            $details = trim(implode("\n", array_map('strval', $output)));

            return response()->json([
                'success' => false,
                'message' => $details !== ''
                    ? 'Unable to '.$action.' '.$serviceLabel.' service: '.$details
                    : 'Unable to '.$action.' '.$serviceLabel.' service.',
                'running' => $status['running'],
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => $serviceLabel.' service '.($shouldRun ? 'started.' : 'stopped.'),
            'running' => $shouldRun,
        ]);
    }
}
