<?php

namespace Tests\Unit;

use App\Services\HuaweiOltSnmpService;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class HuaweiOltSnmpServiceTest extends TestCase
{
    public function test_it_maps_all_sixteen_gpon_ports_in_slot_two(): void
    {
        $ports = config('huawei_olt.pon_ports');
        $baseIndex = 4194320384;

        for ($port = 0; $port < 16; $port++) {
            $index = (string) ($baseIndex + ($port * 256));

            $this->assertSame("0/2/{$port}", $ports[$index] ?? null);
        }
    }

    public function test_it_formats_the_highest_board_temperature(): void
    {
        $method = new ReflectionMethod(HuaweiOltSnmpService::class, 'formatTemperature');

        $this->assertSame(
            '52.5 °C',
            $method->invoke(new HuaweiOltSnmpService, [
                '1.3.6.1.4.1.2011.6.3.3.2.1.13.0.1' => '47',
                '1.3.6.1.4.1.2011.6.3.3.2.1.13.0.2' => '52.5',
            ]),
        );
    }

    public function test_it_reads_only_system_information_for_the_initial_dashboard_load(): void
    {
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.3.3.2.1.13.0.1' => '47',
            '1.3.6.1.4.1.2011.6.3.3.2.1.13.0.2' => '52.5',
        ]);
        $service->getResponses = ['OLT description', 'Test OLT', '100'];

        $result = $service->systemInformation();

        $this->assertSame('Test OLT', $result['olt']['name']);
        $this->assertSame('OLT description', $result['olt']['description']);
        $this->assertSame('52.5 °C', $result['olt']['temperature']);
        $this->assertCount(3, $service->getCalls);
        $this->assertSame(
            ['.1.3.6.1.4.1.2011.6.3.3.2.1.13'],
            array_column($service->walkCalls, 'oid'),
        );
    }

    public function test_it_fetches_only_ont_metrics_used_by_the_dashboard_ajax_stage(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3' => '1',
            '1.3.6.1.4.1.2011.6.128.1.1.2.51.1.4.4194320384.3' => '-2100',
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.24.4194320384.3' => '0',
        ]);

        $result = $service->ontDashboardData();

        $this->assertSame(1, $result['connectedOntCount']);
        $this->assertTrue($result['rxPowerAvailable']);
        $this->assertTrue($result['lastDownCauseAvailable']);
        $this->assertSame([], $service->getCalls);
        $this->assertSame([
            '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15',
            '.1.3.6.1.4.1.2011.6.128.1.1.2.51.1.4',
            '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.24',
        ], array_column($service->walkCalls, 'oid'));
    }

    public function test_it_includes_gpon_last_down_causes_in_the_dashboard_snapshot(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3' => '2',
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.24.4194320384.3' => '13',
            '1.3.6.1.4.1.2011.6.128.1.1.2.51.1.4.4194320384.3' => '-1990',
        ]);
        $service->getResponses = ['OLT description', 'Test OLT', '100'];

        $snapshot = $service->dashboard();

        $this->assertTrue($snapshot['lastDownCauseAvailable']);
        $this->assertSame(13, $snapshot['onts'][0]['last_down_cause']);
        $this->assertTrue($snapshot['rxPowerAvailable']);
        $this->assertSame('-19.90 dBm', $snapshot['onts'][0]['rx_power']);
    }

    public function test_it_maps_negative_gpon_last_down_cause_sentinels_to_null(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3' => '1',
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.24.4194320384.3' => '-1',
            '1.3.6.1.4.1.2011.6.128.1.1.2.51.1.4.4194320384.3' => '-1990',
        ]);
        $service->getResponses = ['OLT description', 'Test OLT', '100'];

        $snapshot = $service->dashboard();

        $this->assertNull($snapshot['onts'][0]['last_down_cause']);
    }

    public function test_it_reports_each_pon_with_an_online_ont_as_active(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => [
                '4194320384' => '0/2/0',
                '4194320640' => '0/2/1',
            ],
        ]);
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3' => '1',
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.4' => '1',
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320640.1' => '2',
        ]);
        $service->getResponses = ['OLT description', 'Test OLT', '100'];

        $snapshot = $service->dashboard();

        $this->assertSame(['4194320384'], $snapshot['activePonIndexes']);
        $this->assertSame(1, $snapshot['activePortCount']);
    }

    public function test_it_uses_and_caches_a_single_ont_status_walk_for_active_pon_indexes(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.snmp.host' => 'active-pon-test.local',
            'huawei_olt.snmp.community' => 'active-pon-test-community',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3' => '1',
            '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.4' => '1',
        ]);

        $firstResult = $service->activePonIndexes();
        $service->rows = [];
        $secondResult = $service->activePonIndexes();

        $this->assertSame(['4194320384'], $firstResult);
        $this->assertSame($firstResult, $secondResult);
        $this->assertCount(1, $service->walkCalls);
        $this->assertSame(
            '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15',
            $service->walkCalls[0]['oid'],
        );
    }

    public function test_it_sends_the_combined_data_and_configuration_save_request(): void
    {
        $service = new FakeHuaweiOltSnmpService([]);

        $service->saveConfiguration();

        $this->assertSame(
            ['.1.3.6.1.4.1.2011.6.22.1.2.3.0'],
            $service->setCalls[0]['oids'],
        );
        $this->assertSame(['i'], $service->setCalls[0]['types']);
        $this->assertSame([1], $service->setCalls[0]['values']);
        $this->assertSame('write-only', $service->setCalls[0]['community']);
        $this->assertSame([], $service->getCalls);
    }

    public function test_it_returns_null_when_no_valid_board_temperature_is_available(): void
    {
        $method = new ReflectionMethod(HuaweiOltSnmpService::class, 'formatTemperature');

        $this->assertNull($method->invoke(new HuaweiOltSnmpService, [
            '1.3.6.1.4.1.2011.6.3.3.2.1.13.0.1' => '2147483647',
            '1.3.6.1.4.1.2011.6.3.3.2.1.13.0.2' => 'N/A',
        ]));
    }

    public function test_it_reads_status_rx_power_and_last_activity_for_the_requested_ont(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->getResponses = ['1', '-1990', '2026-11-21 10:30:00', '13'];

        $this->assertSame([
            'status' => 'Online',
            'rx_power' => '-19.90 dBm',
            'last_activity' => '2026-11-21 10:30:00',
            'last_down_cause' => 13,
        ], $service->ontTelemetry('4194320384', 3));
        $this->assertSame(
            [
                '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3',
                '.1.3.6.1.4.1.2011.6.128.1.1.2.51.1.4.4194320384.3',
                '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.22.4194320384.3',
                '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.24.4194320384.3',
            ],
            array_column($service->getCalls, 'oid'),
        );
    }

    public function test_it_uses_the_epon_status_and_last_activity_oids_for_telemetry(): void
    {
        config([
            'huawei_olt.access_technology' => 'EPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->getResponses = ['2', '-2000', '2026-11-20 09:15:00'];

        $this->assertSame([
            'status' => 'Offline',
            'rx_power' => '-20.00 dBm',
            'last_activity' => '2026-11-20 09:15:00',
            'last_down_cause' => null,
        ], $service->ontTelemetry('4194320384', 3));
        $this->assertSame([
            '.1.3.6.1.4.1.2011.6.128.1.1.2.57.1.15.4194320384.3',
            '.1.3.6.1.4.1.2011.6.128.1.1.2.104.1.5.4194320384.3',
            '.1.3.6.1.4.1.2011.6.128.1.1.2.57.1.23.4194320384.3',
        ], array_column($service->getCalls, 'oid'));
    }

    public function test_it_discovers_unregistered_onts_on_the_third_configured_pon_port(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => [
                '4194320384' => '0/2/0',
                '4194320640' => '0/2/1',
                '4194320896' => '0/2/2',
            ],
        ]);
        $service = new FakeHuaweiOltSnmpService([
            '1.3.6.1.4.1.2011.6.128.1.1.2.48.1.2.4194320896.0' => 'HWTC12345678',
        ]);

        $this->assertSame([[
            'serial' => 'HWTC12345678',
            'pon_index' => '4194320896',
            'pon' => '0/2/2',
        ]], $service->discoveredOnts());
    }

    public function test_it_treats_an_empty_discovery_table_as_no_onts_to_register(): void
    {
        config(['huawei_olt.access_technology' => 'GPON']);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->walkException = new RuntimeException(
            'SNMP WALK failed for .1.3.6.1.4.1.2011.6.128.1.1.2.48.1.2: '
                ."snmp2_real_walk(): Error in packet: No Such Instance currently exists at this OID"
        );

        $this->assertSame([], $service->discoveredOnts());
    }

    public function test_it_does_not_hide_unrelated_ont_discovery_errors(): void
    {
        config(['huawei_olt.access_technology' => 'GPON']);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->walkException = new RuntimeException('SNMP WALK timed out.');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SNMP WALK timed out.');
        $service->discoveredOnts();
    }

    public function test_it_updates_and_verifies_the_gpon_ont_description_over_snmp(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->getResponses = ['Old name', 'New name'];

        $service->updateOntDescription('4194320384', 3, 'New name');

        $this->assertSame(
            ['.1.3.6.1.4.1.2011.6.128.1.1.2.43.1.9.4194320384.3'],
            $service->setCalls[0]['oids'],
        );
        $this->assertSame(['s'], $service->setCalls[0]['types']);
        $this->assertSame(['New name'], $service->setCalls[0]['values']);
    }

    public function test_it_updates_and_verifies_a_matching_service_port_description_over_snmp(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $service = new FakeHuaweiOltSnmpService($this->serviceFlowRow(45));
        $service->getResponses = ['Old name', 'New name'];

        $service->updateServicePortDescription(44, '4194320384', 3, 'New name');

        $this->assertSame(
            ['.1.3.6.1.4.1.2011.5.14.5.2.1.17.45'],
            $service->setCalls[0]['oids'],
        );
        $this->assertSame(['s'], $service->setCalls[0]['types']);
        $this->assertSame(['New name'], $service->setCalls[0]['values']);
    }

    public function test_it_reads_the_vlan_from_a_service_port_matching_the_pon_and_ont(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $service = new FakeHuaweiOltSnmpService($this->serviceFlowRow(45));

        $this->assertSame(8, $service->servicePortVlan(44, '4194320384', 3));
        $this->assertSame([], $service->setCalls);
    }

    public function test_it_maps_service_port_one_to_snmp_table_index_two(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $service = new FakeHuaweiOltSnmpService($this->serviceFlowRow(2));

        $this->assertSame(8, $service->servicePortVlan(1, '4194320384', 3));
    }

    public function test_it_deletes_only_a_service_port_matching_the_confirmed_pon_and_ont(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $service = new FakeHuaweiOltSnmpService($this->serviceFlowRow(45));

        $service->deleteServicePort(44, '4194320384', 3);

        $this->assertSame(
            ['1.3.6.1.4.1.2011.5.14.5.2.1.15.45'],
            $service->setCalls[0]['oids'],
        );
        $this->assertSame([6], $service->setCalls[0]['values']);
        $this->assertSame([], $service->rows);
    }

    public function test_it_uses_the_service_port_admin_status_oid_to_deactivate_and_activate(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $service = new FakeHuaweiOltSnmpService($this->serviceFlowRow(45));

        $service->setServicePortAdminStatus(44, '4194320384', 3, false);

        $this->assertSame(
            ['1.3.6.1.4.1.2011.5.14.5.2.1.13.45'],
            $service->setCalls[0]['oids'],
        );
        $this->assertSame([2], $service->setCalls[0]['values']);

        $service->setServicePortAdminStatus(44, '4194320384', 3, true);

        $this->assertSame([1], $service->setCalls[1]['values']);
        $this->assertSame(1, $service->rows['1.3.6.1.4.1.2011.5.14.5.2.1.13.45']);
    }

    public function test_it_does_not_write_when_service_port_identity_does_not_match(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $service = new FakeHuaweiOltSnmpService($this->serviceFlowRow(45));

        try {
            $service->deleteServicePort(44, '4194320384', 4);
            $this->fail('A mismatched ONT identity must not be deleted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not belong', $exception->getMessage());
        }

        $this->assertSame([], $service->setCalls);
    }

    public function test_it_finds_all_service_ports_for_only_the_selected_ont(): void
    {
        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
        $rows = array_merge(
            $this->serviceFlowRow(1024),
            $this->serviceFlowRow(1025),
            $this->serviceFlowRow(1026),
        );
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.5.1026'] = 4;
        $service = new FakeHuaweiOltSnmpService($rows);

        $this->assertSame([1023, 1024], $service->servicePortsForOnt('4194320384', 3));
    }

    public function test_it_reads_and_formats_all_service_ports_from_snmp(): void
    {
        config(['huawei_olt.pon_ports' => [
            '4194320384' => '0/2/0',
            '4194320640' => '0/2/1',
            '4194320896' => '0/2/2',
        ]]);
        $rows = array_merge(
            $this->serviceFlowRow(13),
            $this->serviceFlowRow(14),
        );
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.4.13'] = 1;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.5.13'] = 1;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.12.13'] = 65535;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.18.13'] = 2;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.17.13'] = 'Navin Nardas Ftth';
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.4.14'] = 2;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.5.14'] = 2;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.8.14'] = 11;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.12.14'] = 8;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.13.14'] = 2;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.14.14'] = 2;
        $rows['1.3.6.1.4.1.2011.5.14.5.2.1.18.14'] = 0;
        $service = new FakeHuaweiOltSnmpService($rows);

        $this->assertSame([
            [
                'id' => 12,
                'pon' => '0/2/1',
                'pon_index' => '4194320640',
                'ont_id' => 1,
                'flow_type' => 'GPON',
                'vlan' => 8,
                'user_vlan' => 'untagged',
                'tag_transform' => 'translate',
                'description' => 'Navin Nardas Ftth',
                'admin_status' => 'Active',
                'admin_status_code' => 1,
                'oper_status' => 'Up',
                'status' => 'Active',
            ],
            [
                'id' => 13,
                'pon' => '0/2/2',
                'pon_index' => '4194320896',
                'ont_id' => 2,
                'flow_type' => 'GPON',
                'vlan' => 11,
                'user_vlan' => '8',
                'tag_transform' => 'default (add)',
                'description' => '',
                'admin_status' => 'Not in service',
                'admin_status_code' => 2,
                'oper_status' => 'Down',
                'status' => 'Not in service',
            ],
        ], $service->servicePorts());
    }

    public function test_it_deletes_and_verifies_a_gpon_ont_with_row_status(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $rowStatusOid = '1.3.6.1.4.1.2011.6.128.1.1.2.43.1.10.4194320384.3';
        $ontStatusOid = '1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15.4194320384.3';
        $service = new FakeHuaweiOltSnmpService([
            $rowStatusOid => 1,
            $ontStatusOid => 1,
        ]);
        $service->getResponse = '1';

        $service->deleteOnt('4194320384', 3);

        $this->assertSame(['.'.$rowStatusOid], $service->setCalls[0]['oids']);
        $this->assertSame([6], $service->setCalls[0]['values']);
        $this->assertArrayNotHasKey($rowStatusOid, $service->rows);
        $this->assertArrayNotHasKey($ontStatusOid, $service->rows);
    }

    public function test_it_reboots_a_registered_gpon_ont_with_the_huawei_reset_oid(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->getResponse = '1';

        $service->rebootOnt('4194320384', 3);

        $this->assertSame(
            '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.2.4194320384.3',
            $service->setCalls[0]['oids'][0],
        );
        $this->assertSame(['i'], $service->setCalls[0]['types']);
        $this->assertSame([1], $service->setCalls[0]['values']);
        $this->assertSame('write-only', $service->setCalls[0]['community']);
    }

    public function test_it_does_not_reboot_an_ont_that_is_not_present_on_the_olt(): void
    {
        config([
            'huawei_olt.access_technology' => 'GPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([]);

        try {
            $service->rebootOnt('4194320384', 3);
            $this->fail('A missing ONT must not be rebooted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('was not found', $exception->getMessage());
        }

        $this->assertSame([], $service->setCalls);
    }

    public function test_it_uses_the_epon_reset_oid_when_configured_for_epon(): void
    {
        config([
            'huawei_olt.access_technology' => 'EPON',
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
        ]);
        $service = new FakeHuaweiOltSnmpService([]);
        $service->getResponse = '2';

        $service->rebootOnt('4194320384', 3);

        $this->assertSame(
            '.1.3.6.1.4.1.2011.6.128.1.1.2.57.1.2.4194320384.3',
            $service->setCalls[0]['oids'][0],
        );
        $this->assertSame([1], $service->setCalls[0]['values']);
    }

    private function serviceFlowRow(int $rowIndex): array
    {
        $values = [
            2 => 0,
            3 => 2,
            4 => 0,
            5 => 3,
            6 => 1,
            7 => 4,
            8 => 8,
            9 => 21,
            10 => 22,
            11 => 1,
            12 => 8,
            13 => 1,
            14 => 1,
            15 => 1,
            18 => 1,
        ];
        $rows = [];

        foreach ($values as $column => $value) {
            $rows["1.3.6.1.4.1.2011.5.14.5.2.1.{$column}.{$rowIndex}"] = $value;
        }

        return $rows;
    }
}

class FakeHuaweiOltSnmpService extends HuaweiOltSnmpService
{
    public array $rows;

    public array $walkCalls = [];

    public array $setCalls = [];

    public array $getCalls = [];

    public array $getResponses = [];

    public string $getResponse = '';

    public ?RuntimeException $walkException = null;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    protected function snmpConnection(): array
    {
        return ['olt.example', 'read-only', 500000, 0];
    }

    protected function get(
        string $target,
        string $community,
        string $oid,
        int $timeout,
        int $retries,
    ): string {
        $this->getCalls[] = compact('target', 'community', 'oid', 'timeout', 'retries');

        if ($this->getResponses !== []) {
            return array_shift($this->getResponses);
        }

        return $this->getResponse;
    }

    protected function snmpWriteConnection(): array
    {
        return ['olt.example', 'write-only', 500000, 0];
    }

    protected function walk(string $target, string $community, string $oid, int $timeout, int $retries): array
    {
        $this->walkCalls[] = compact('target', 'community', 'oid', 'timeout', 'retries');

        if ($this->walkException !== null) {
            throw $this->walkException;
        }

        return $this->rows;
    }

    protected function set(
        string $target,
        string $community,
        array $oids,
        array $types,
        array $values,
        int $timeout,
        int $retries,
    ): void {
        $this->setCalls[] = compact('target', 'community', 'oids', 'types', 'values');

        foreach ($oids as $position => $oid) {
            if (preg_match('/\.15\.(\d+)$/', $oid, $matches) && $values[$position] === 6) {
                $rowIndex = $matches[1];
                foreach (array_keys($this->rows) as $rowOid) {
                    if (str_ends_with($rowOid, '.'.$rowIndex)) {
                        unset($this->rows[$rowOid]);
                    }
                }

                continue;
            }

            if (str_ends_with($oid, '.43.1.10.4194320384.3') && $values[$position] === 6) {
                unset($this->rows[ltrim($oid, '.')]);
                foreach (array_keys($this->rows) as $rowOid) {
                    if (str_ends_with($rowOid, '.4194320384.3')) {
                        unset($this->rows[$rowOid]);
                    }
                }

                continue;
            }

            $this->rows[$oid] = $values[$position];
        }
    }
}
