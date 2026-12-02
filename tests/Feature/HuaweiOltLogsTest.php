<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class HuaweiOltLogsTest extends TestCase
{
    public function test_huawei_logs_blade_template_compiles(): void
    {
        $compiled = app('blade.compiler')->compileString(
            file_get_contents(resource_path('views/olt/huwaie-logs.blade.php'))
        );

        $this->assertIsString($compiled);
        $this->assertStringContainsString('clear-huawei-logs', $compiled);
        $this->assertStringNotContainsString('refresh-huawei-logs', $compiled);
        $this->assertStringNotContainsString('huawei-log-source-filter', $compiled);
        $this->assertStringNotContainsString('All OLTs', $compiled);
    }

    public function test_clear_logs_empties_only_the_configured_huawei_log_files(): void
    {
        $syslogPath = tempnam(sys_get_temp_dir(), 'huawei-olt-syslog-');
        $trapPath = tempnam(sys_get_temp_dir(), 'huawei-olt-traps-');
        $this->assertNotFalse($syslogPath);
        $this->assertNotFalse($trapPath);

        try {
            file_put_contents($syslogPath, 'syslog entry');
            file_put_contents($trapPath, 'trap entry');
            config()->set('huawei_olt.syslog.path', $syslogPath);
            config()->set('huawei_olt.traps.path', $trapPath);
            URL::forceRootUrl('http://localhost');
            $this->actingAs(new User);

            $this->post(route('huwaie.logs.clear'))
                ->assertOk()
                ->assertJsonPath('message', 'Huawei OLT logs cleared.');

            $this->assertSame('', file_get_contents($syslogPath));
            $this->assertSame('', file_get_contents($trapPath));
        } finally {
            if (is_file($syslogPath)) {
                unlink($syslogPath);
            }
            if (is_file($trapPath)) {
                unlink($trapPath);
            }
        }
    }

    public function test_signal_degrade_messages_are_classified_as_critical(): void
    {
        $syslogPath = tempnam(sys_get_temp_dir(), 'huawei-olt-syslog-');
        $trapPath = tempnam(sys_get_temp_dir(), 'huawei-olt-traps-');
        $this->assertNotFalse($syslogPath);
        $this->assertNotFalse($trapPath);

        try {
            file_put_contents(
                $syslogPath,
                '[2026-12-02 17:00:00] 192.168.1.50:514 event=SIGNAL_DEGRADE; ONT signal degradation: ONT 9 (KiranSakoskarONU) at GPON 0/2/1 (alarm active)'.PHP_EOL
            );
            file_put_contents($trapPath, '');
            config()->set('huawei_olt.syslog.path', $syslogPath);
            config()->set('huawei_olt.traps.path', $trapPath);
            URL::forceRootUrl('http://localhost');
            $this->actingAs(new User);

            $this->get(route('huwaie.logs.recent'))
                ->assertOk()
                ->assertJsonPath('logs.0.category', 'critical')
                ->assertJsonPath(
                    'logs.0.message',
                    'event=SIGNAL_DEGRADE; ONT signal degradation: ONT 9 (KiranSakoskarONU) at GPON 0/2/1 (alarm active)'
                );
        } finally {
            if (is_file($syslogPath)) {
                unlink($syslogPath);
            }
            if (is_file($trapPath)) {
                unlink($trapPath);
            }
        }
    }

    public function test_huawei_logs_page_and_recent_messages_use_the_configured_syslog_file(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'huawei-olt-logs-');
        $trapPath = tempnam(sys_get_temp_dir(), 'huawei-olt-traps-');
        $this->assertNotFalse($path);
        $this->assertNotFalse($trapPath);

        try {
            $warningLog = '[2026-11-30 10:55:58] 192.168.1.40:50123 <134> 2026-11-30 10:55:57 DS-P7001-08_9CB9FA 66790 [Warning] PON 3 ONU(SN ALCL-B2AA1547) 17 ethernet port 3 link was down.';
            $rebootLog = '[2026-12-01 02:33:21] 192.168.1.50:514 <134> 2026-12-01 02:33:21+05:30-NMS 183.87.185.140 cmd: hwGponDeviceOntControlReset.4194320640.4=1';
            $failedLoginLog = '[2026-11-29 06:24:49] 192.168.1.50:514 <134> 2026-11-29 06:24:49 0.0.0.0 28877 wang 2026-11-29 11:54:48+05:30-SSH 103.146.202.84 failure cmd: log on fail';
            $failedLoginEventLog = '[2026-11-29 06:09:59] 192.168.1.50:514 <134> 2026-11-29 06:09:59 0.0.0.0 EventSN: 22146 Event Time: 2026-11-29 11:39:58+05:30 Event ID: 0x0e43a001 Event Name: The managing user of the equipment logout or logon Parameters: User name: ubuntu, Log mode: SSH, IP: 202.165.25.8, State: Log on fail';
            file_put_contents($path, "[2026-11-29 10:00:00] 192.168.1.40:514 <134> downstream bip8 errors 14 reported\n[2026-11-29 10:01:00] 192.168.1.50:514 <134> ONU disconnected due to LOS\n".$failedLoginEventLog."\n".$failedLoginLog."\n".$warningLog."\n".$rebootLog."\n");
            config()->set('huawei_olt.syslog.path', $path);
            config()->set('huawei_olt.traps.path', $trapPath);
            config()->set('huawei_olt.syslog.port', 514);
            config()->set('huawei_olt.syslog.sources.tplink_ip', '192.168.1.40');
            config()->set('huawei_olt.syslog.sources.huawei_ip', '192.168.1.50');
            URL::forceRootUrl('http://localhost');
            $this->actingAs(new User);

            $this->get(route('huwaie.logs.recent'))
                ->assertOk()
                ->assertJsonPath('port', 514)
                ->assertJsonPath('lines.0', '[2026-12-01 02:33:21] 192.168.1.50:514 <134> 2026-12-01 02:33:21+05:30-NMS 183.87.185.140 cmd: hwGponDeviceOntControlReset.4194320640.4=1')
                ->assertJsonCount(4, 'lines')
                ->assertJsonCount(4, 'logs')
                ->assertJsonPath('logs.0.source_name', 'Huawei OLT')
                ->assertJsonPath('logs.0.source_ip', '192.168.1.50')
                ->assertJsonPath('logs.0.message', 'event=ONT_REBOOT; ONT reboot requested from 183.87.185.140 via NMS: ONT 4 at GPON 0/2/1')
                ->assertJsonPath('logs.0.category', 'critical')
                ->assertJsonPath('logs.1.source_name', 'Huawei OLT')
                ->assertJsonPath('logs.1.source_ip', '192.168.1.50')
                ->assertJsonPath('logs.1.message', '<134> ONU disconnected due to LOS')
                ->assertJsonPath('logs.1.category', 'critical')
                ->assertJsonPath('logs.2.source_name', 'Huawei OLT')
                ->assertJsonPath('logs.2.source_ip', '192.168.1.50')
                ->assertJsonPath('logs.2.message', '<134> 2026-11-29 06:24:49 0.0.0.0 28877 wang 2026-11-29 11:54:48+05:30-SSH 103.146.202.84 failure cmd: log on fail')
                ->assertJsonPath('logs.2.category', 'warning')
                ->assertJsonPath('logs.3.message', '<134> 2026-11-29 06:09:59 0.0.0.0 EventSN: 22146 Event Time: 2026-11-29 11:39:58+05:30 Event ID: 0x0e43a001 Event Name: The managing user of the equipment logout or logon Parameters: User name: ubuntu, Log mode: SSH, IP: 202.165.25.8, State: Log on fail')
                ->assertJsonPath('logs.3.category', 'warning');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_file($trapPath)) {
                unlink($trapPath);
            }
        }
    }

    public function test_recent_endpoint_includes_snmp_traps_with_source_and_transport(): void
    {
        $syslogPath = tempnam(sys_get_temp_dir(), 'huawei-olt-syslog-');
        $trapPath = tempnam(sys_get_temp_dir(), 'huawei-olt-traps-');
        $this->assertNotFalse($syslogPath);
        $this->assertNotFalse($trapPath);

        try {
            file_put_contents($syslogPath, '');
            $trapRecord = [
                'received' => '2026-11-30 11:00:00',
                'source_ip' => '192.168.1.50',
                'version' => 'SNMPv2c',
                'trap_oid' => '1.3.6.1.4.1.2011.2.317',
                'message' => 'old repeated-OID format',
                'varbinds' => [
                    ['oid' => '1.3.6.1.6.3.1.1.4.1.0', 'value' => '1.3.6.1.4.1.2011.2.317'],
                    ['oid' => '1.3.6.1.4.1.2011.2.317', 'value' => 0],
                    ['oid' => '1.3.6.1.4.1.2011.2.317', 'value' => 7],
                    ['oid' => '1.3.6.1.4.1.2011.2.317', 'value' => 3],
                    ['oid' => '1.3.6.1.4.1.2011.2.317', 'value' => '192.168.1.50'],
                    ['oid' => '1.3.6.1.4.1.2011.2.317', 'value' => 34],
                ],
            ];
            $loginFailedTrap = [
                'received' => '2026-11-30 11:01:00',
                'source_ip' => '183.87.185.142',
                'version' => 'SNMPv2c',
                'trap_oid' => '1.3.6.1.4.1.2011.2.317',
                'varbinds' => array_map(
                    static fn (string|int $value): array => [
                        'oid' => '1.3.6.1.4.1.2011.2.317',
                        'value' => $value,
                    ],
                    [
                        0, 3, 2, '192.168.1.50', 239312897, 22716, 234881026, 10,
                        '2026-12-01 03:52:31Z', 'admin', 3, 2330128362, 2,
                    ],
                ),
            ];
            $loginSucceededTrap = [
                'received' => '2026-11-30 11:02:00',
                'source_ip' => '183.87.185.142',
                'version' => 'SNMPv2c',
                'trap_oid' => '1.3.6.1.4.1.2011.2.317',
                'varbinds' => array_map(
                    static fn (string|int $value): array => [
                        'oid' => '1.3.6.1.4.1.2011.2.317',
                        'value' => $value,
                    ],
                    [
                        0, 3, 2, '183.87.185.142', 239312897, 22752, 234881026, 10,
                        '2026-12-01 06:01:20Z', 'rajesh', 3, 1731326660, 1,
                    ],
                ),
            ];
            $sshProbeTrap = [
                'received' => '2026-12-01 06:31:09',
                'source_ip' => '183.87.185.142',
                'version' => 'SNMPv2c',
                'trap_oid' => '1.3.6.1.4.1.2011.2.317',
                'varbinds' => array_map(
                    static fn (string|int $value): array => [
                        'oid' => '1.3.6.1.4.1.2011.2.317',
                        'value' => $value,
                    ],
                    [
                        0, 3, 2, '183.87.185.142', 239271942, 22760, 234881032, 10,
                        '2026-12-01 06:31:09Z', '--', '138.226.239.234', 2,
                    ],
                ),
            ];
            $logoutTrap = [
                'received' => '2026-12-01 06:01:26',
                'source_ip' => '183.87.185.142',
                'version' => 'SNMPv2c',
                'trap_oid' => '1.3.6.1.4.1.2011.2.317',
                'varbinds' => array_map(
                    static fn (string|int $value): array => [
                        'oid' => '1.3.6.1.4.1.2011.2.317',
                        'value' => $value,
                    ],
                    [
                        0, 3, 2, '183.87.185.142', 239312897, 22753, 234881026, 10,
                        '2026-12-01 06:01:26Z', 'rajesh', 3, 1731326660, 0,
                    ],
                ),
            ];
            $vtySessionTrap = [
                'received' => '2026-12-01 06:35:00',
                'source_ip' => '183.87.185.142',
                'version' => 'SNMPv2c',
                'trap_oid' => '1.3.6.1.4.1.2011.2.317',
                'varbinds' => array_map(
                    static fn (string|int $value): array => [
                        'oid' => '1.3.6.1.4.1.2011.2.317',
                        'value' => $value,
                    ],
                    [0, 7, 3, '183.87.185.142', 766, 'rajesh', 3, '103.49.242.196', 0, 1],
                ),
            ];
            file_put_contents(
                $trapPath,
                json_encode($trapRecord).PHP_EOL
                    .json_encode($loginFailedTrap).PHP_EOL
                    .json_encode($loginSucceededTrap).PHP_EOL
                    .json_encode($sshProbeTrap).PHP_EOL
                    .json_encode($logoutTrap).PHP_EOL
                    .json_encode($vtySessionTrap).PHP_EOL
            );
            config()->set('huawei_olt.syslog.path', $syslogPath);
            config()->set('huawei_olt.traps.path', $trapPath);
            config()->set('huawei_olt.traps.port', 162);
            config()->set('huawei_olt.syslog.sources.huawei_ip', '192.168.1.50');
            URL::forceRootUrl('http://localhost');
            $this->actingAs(new User);

            $this->get(route('huwaie.logs.recent'))
                ->assertOk()
                ->assertJsonPath('trap_port', 162)
                ->assertJsonCount(5, 'logs')
                ->assertJsonPath('logs.0.transport', 'SNMP Trap')
                ->assertJsonPath('logs.0.source_name', 'Huawei OLT')
                ->assertJsonPath('logs.0.source_ip', '183.87.185.142')
                ->assertJsonPath('logs.0.message', 'event=SSH_PROBE; SSH pre-auth connection disconnected from 138.226.239.234')
                ->assertJsonPath('logs.0.category', 'warning')
                ->assertJsonPath('logs.1.message', "event=LOGOUT; OLT user 'rajesh' logged out from 103.49.242.196")
                ->assertJsonPath('logs.1.category', 'informational')
                ->assertJsonPath('logs.2.message', "event=LOGIN_SUCCESS; Successful OLT login for user 'rajesh' from 103.49.242.196")
                ->assertJsonPath('logs.2.category', 'success')
                ->assertJsonPath('logs.3.message', "event=LOGIN_FAILED; Failed OLT login for user 'admin' from 138.226.239.234")
                ->assertJsonPath('logs.3.category', 'warning')
                ->assertJsonPath('logs.4.message', 'event=SYSTEM_STATE_CHANGE; Routine internal VRP configuration/SNMP state notification (code 34)')
                ->assertJsonPath('logs.4.category', 'informational')
                ->assertJsonPath('logs.4.trap_oid', '1.3.6.1.4.1.2011.2.317');
        } finally {
            if (is_file($syslogPath)) {
                unlink($syslogPath);
            }
            if (is_file($trapPath)) {
                unlink($trapPath);
            }
        }
    }
}
