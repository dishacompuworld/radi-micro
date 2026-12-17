<?php

namespace Tests\Unit;

use App\Http\Controllers\HuwaieSnmpController;
use App\Models\HuaweiOnt;
use App\Models\HuaweiServicePort;
use App\Models\User;
use App\Services\HuaweiOltProvisioningService;
use App\Services\HuaweiOltSnmpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

class HuwaieSnmpControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['huawei_olt.pon_ports' => ['4194320384' => '0/2/0']]);
    }

    public function test_it_requests_an_olt_configuration_save_over_snmp(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())->method('saveConfiguration');

        app(HuwaieSnmpController::class)->saveOltConfiguration($snmp);
    }

    public function test_it_loads_only_system_information_before_rendering_dashboard(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->never())->method('dashboard');
        $snmp->expects($this->once())
            ->method('systemInformation')
            ->willReturn([
                'olt' => [
                    'name' => 'Huawei MA5800 X2',
                    'description' => 'OLT',
                    'status' => 'Online',
                    'uptime' => '1 day',
                    'temperature' => '47 °C',
                ],
                'polledAt' => now(),
            ]);
        $snmp->expects($this->never())->method('ontDashboardData');
        $snmp->expects($this->never())->method('discoveredOnts');
        $snmp->expects($this->never())->method('servicePorts');

        $view = app(HuwaieSnmpController::class)->index($snmp);
        $data = $view->getData();

        $this->assertSame('Huawei MA5800 X2', $data['olt']['name']);
        $this->assertNull($data['snmpError']);
        $this->assertSame('47 °C', $data['olt']['temperature']);
        $this->assertNull($data['ontKpis']['online']);
    }

    public function test_it_returns_ont_kpis_without_polling_other_dashboard_tables(): void
    {
        $ont = [
            'id' => '3',
            'pon_index' => '4194320384',
            'pon' => '0/2/0',
            'status' => 'Online',
            'rx_power' => '-20.00 dBm',
            'last_down_cause' => null,
        ];
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontDashboardData')
            ->willReturn([
                'onts' => [$ont],
                'connectedOntCount' => 1,
                'activePortCount' => 1,
                'activePonIndexes' => ['4194320384'],
                'rxPowerAvailable' => true,
                'lastDownCauseAvailable' => true,
            ]);
        $snmp->expects($this->never())->method('dashboard');
        $snmp->expects($this->never())->method('discoveredOnts');
        $snmp->expects($this->never())->method('servicePorts');

        $response = app(HuwaieSnmpController::class)->refreshDashboardKpis($snmp);
        $data = $response->getData(true);

        $this->assertSame(1, $data['kpis']['online']);
        $this->assertSame(1, $data['activePortCount']);
        $this->assertSame([], $data['errors']);
    }

    public function test_it_loads_discovered_onts_as_a_separate_dashboard_request(): void
    {
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Previously saved ONT',
            'serial' => 'HWTC12345678',
            'status' => 'Offline',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->with()
            ->willReturn([['serial' => 'HWTC12345678']]);

        $response = app(HuwaieSnmpController::class)->refreshDashboardDiscovery($snmp);

        $this->assertSame(['success' => true, 'count' => 1], $response->getData(true));
    }

    public function test_it_loads_disabled_service_ports_as_a_separate_dashboard_request(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePorts')
            ->willReturn([
                ['pon_index' => '4194320384', 'ont_id' => 3, 'admin_status_code' => 2],
                ['pon_index' => '4194320384', 'ont_id' => 3, 'admin_status_code' => 2],
                ['pon_index' => '4194320384', 'ont_id' => 4, 'admin_status_code' => 1],
            ]);

        $response = app(HuwaieSnmpController::class)->refreshDashboardServicePortKpis($snmp);

        $this->assertSame([
            'success' => true,
            'disabledOnts' => ['4194320384|3'],
        ], $response->getData(true));
    }

    public function test_critical_signal_list_refreshes_and_saves_live_optical_power(): void
    {
        foreach ([
            ['id' => 1, 'rx_power' => '-20.00 dBm', 'last_down_cause' => null],
            ['id' => 2, 'rx_power' => '-20.00 dBm', 'last_down_cause' => null],
            ['id' => 3, 'rx_power' => '-20.00 dBm', 'last_down_cause' => 8],
        ] as $savedOnt) {
            HuaweiOnt::query()->create([
                'pon_index' => '4194320384',
                'ont_id' => $savedOnt['id'],
                'pon' => '0/2/0',
                'description' => 'Saved ONT '.$savedOnt['id'],
                'serial' => 'HWTC0000000'.$savedOnt['id'],
                'status' => 'Online',
                'rx_power' => $savedOnt['rx_power'],
                'last_down_cause' => $savedOnt['last_down_cause'],
            ]);
        }

        $onts = [
            [
                'id' => '1',
                'pon_index' => '4194320384',
                'pon' => '0/2/0',
                'status' => 'Online',
                'rx_power' => '-28.00 dBm',
                'last_down_cause' => 13,
            ],
            [
                'id' => '2',
                'pon_index' => '4194320384',
                'pon' => '0/2/0',
                'status' => 'Online',
                'rx_power' => '-30.00 dBm',
                'last_down_cause' => 2,
            ],
            [
                'id' => '3',
                'pon_index' => '4194320384',
                'pon' => '0/2/0',
                'status' => 'Online',
                'rx_power' => '-27.50 dBm',
                'last_down_cause' => 13,
            ],
        ];
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontDashboardData')
            ->willReturn([
                'olt' => ['name' => 'Test OLT', 'status' => 'Online'],
                'onts' => $onts,
                'rxPowerAvailable' => true,
                'lastDownCauseAvailable' => true,
            ]);
        $snmp->expects($this->never())->method('discoveredOnts');

        $view = app(HuwaieSnmpController::class)->addOnt(
            Request::create('/huwaiedashboard/add-ont?filter=critical-signal'),
            $snmp,
        );

        $this->assertTrue($view->getData()['readOnlyOntList']);
        $this->assertSame(['2', '1'], array_column($view->getData()['onts'], 'id'));
        $this->assertSame(
            '-28.00 dBm',
            HuaweiOnt::query()->where('pon_index', '4194320384')->where('ont_id', 1)->value('rx_power'),
        );
        $this->assertSame(
            '-30.00 dBm',
            HuaweiOnt::query()->where('pon_index', '4194320384')->where('ont_id', 2)->value('rx_power'),
        );
        $this->assertSame(
            13,
            HuaweiOnt::query()->where('pon_index', '4194320384')->where('ont_id', 1)->value('last_down_cause'),
        );
        $this->assertSame(
            2,
            HuaweiOnt::query()->where('pon_index', '4194320384')->where('ont_id', 2)->value('last_down_cause'),
        );
        $this->assertSame(
            8,
            HuaweiOnt::query()->where('pon_index', '4194320384')->where('ont_id', 3)->value('last_down_cause'),
        );
        $this->assertDatabaseHas('huawei_onts', [
            'pon_index' => '4194320384',
            'ont_id' => 1,
            'pon' => '0/2/0',
            'status' => 'Online',
        ]);
    }

    public function test_it_renders_the_standalone_add_ont_page(): void
    {
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Stored ONT',
            'serial' => 'HWTC00000002',
            'status' => 'Offline',
            'rx_power' => '-20.5 dBm',
            'last_activity' => '2026-11-20 10:00:00',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->never())->method('dashboard');
        $snmp->expects($this->never())->method('activePonIndexes');
        $snmp->expects($this->never())->method('discoveredOnts');

        $view = app(HuwaieSnmpController::class)->addOnt(request(), $snmp);

        $this->assertSame('olt.addhuwaieont', $view->name());
        $this->assertSame('Add ONT', $view->getData()['title']);
        $this->assertSame([], $view->getData()['discoveredOnts']);
        $this->assertSame('HWTC00000002', $view->getData()['onts'][0]['serial']);
        $this->assertSame('Offline', $view->getData()['onts'][0]['status']);
        $this->assertSame('-20.5 dBm', $view->getData()['onts'][0]['rx_power']);
        $this->assertSame([], $view->getData()['activePonIndexes']);
        $this->assertNull($view->getData()['polledAt']);
    }

    public function test_it_initially_loads_only_the_first_active_pon_onts(): void
    {
        config(['huawei_olt.pon_ports' => [
            '4194320384' => '0/2/0',
            '4194320640' => '0/2/1',
        ]]);
        foreach ([
            ['pon_index' => '4194320384', 'pon' => '0/2/0', 'ont_id' => 1, 'status' => 'Online'],
            ['pon_index' => '4194320384', 'pon' => '0/2/0', 'ont_id' => 2, 'status' => 'Offline'],
            ['pon_index' => '4194320640', 'pon' => '0/2/1', 'ont_id' => 3, 'status' => 'Online'],
        ] as $ont) {
            HuaweiOnt::query()->create($ont + [
                'description' => 'ONT '.$ont['ont_id'],
                'serial' => 'HWTC0000000'.$ont['ont_id'],
            ]);
        }
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->never())->method('dashboard');
        $snmp->expects($this->never())->method('activePonIndexes');

        $view = app(HuwaieSnmpController::class)->addOnt(request(), $snmp);

        $this->assertSame('4194320384', $view->getData()['initialPonIndex']);
        $this->assertSame(['4194320384', '4194320640'], $view->getData()['activePonIndexes']);
        $this->assertSame(['1', '2'], array_column($view->getData()['onts'], 'id'));
    }

    public function test_it_fetches_only_the_requested_pon_onts_for_table_switching(): void
    {
        config(['huawei_olt.pon_ports' => [
            '4194320384' => '0/2/0',
            '4194320640' => '0/2/1',
        ]]);
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 1,
            'pon' => '0/2/0',
            'description' => 'Other PON',
            'serial' => 'HWTC00000001',
            'status' => 'Online',
        ]);
        HuaweiOnt::query()->create([
            'pon_index' => '4194320640',
            'ont_id' => 2,
            'pon' => '0/2/1',
            'description' => 'Selected PON',
            'serial' => 'HWTC00000002',
            'status' => 'Online',
        ]);

        $response = app(HuwaieSnmpController::class)->fetchOntsForPon('4194320640');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['count']);
        $this->assertStringContainsString('data-ont-key="4194320640:2"', $response->getData(true)['rows_html']);
        $this->assertStringNotContainsString('4194320384:1', $response->getData(true)['rows_html']);
    }

    public function test_it_initially_loads_only_the_first_active_pon_service_ports(): void
    {
        config(['huawei_olt.pon_ports' => [
            '4194320384' => '0/2/0',
            '4194320640' => '0/2/1',
        ]]);
        foreach ([
            ['service_port_id' => 1001, 'pon_index' => '4194320384', 'pon' => '0/2/0'],
            ['service_port_id' => 1002, 'pon_index' => '4194320640', 'pon' => '0/2/1'],
        ] as $port) {
            HuaweiServicePort::query()->create($port + [
                'ont_id' => 1,
                'flow_type' => 'GPON',
                'vlan' => 8,
                'user_vlan' => 'untagged',
                'tag_transform' => 'translate',
                'admin_status' => 'Active',
                'oper_status' => 'Up',
                'status' => 'Active',
            ]);
        }
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('activePonIndexes')
            ->willReturn(['4194320384', '4194320640']);

        $view = app(HuwaieSnmpController::class)->servicePorts($snmp);

        $this->assertSame('4194320384', $view->getData()['initialPonIndex']);
        $this->assertSame([1001], array_column($view->getData()['servicePorts'], 'id'));
    }

    public function test_it_fetches_only_the_requested_pon_service_ports_for_table_switching(): void
    {
        config(['huawei_olt.pon_ports' => [
            '4194320384' => '0/2/0',
            '4194320640' => '0/2/1',
        ]]);
        foreach ([
            ['service_port_id' => 1001, 'pon_index' => '4194320384', 'pon' => '0/2/0'],
            ['service_port_id' => 1002, 'pon_index' => '4194320640', 'pon' => '0/2/1'],
        ] as $port) {
            HuaweiServicePort::query()->create($port + [
                'ont_id' => 1,
                'flow_type' => 'GPON',
                'vlan' => 8,
                'user_vlan' => 'untagged',
                'tag_transform' => 'translate',
                'admin_status' => 'Active',
                'oper_status' => 'Up',
                'status' => 'Active',
            ]);
        }

        $response = app(HuwaieSnmpController::class)->servicePortsForPon('4194320640');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['count']);
        $this->assertStringContainsString('data-pon-index="4194320640"', $response->getData(true)['rows_html']);
        $this->assertStringNotContainsString('data-pon-index="4194320384"', $response->getData(true)['rows_html']);
    }

    public function test_it_shows_olt_discoveries_even_when_the_serial_is_in_the_saved_ont_table(): void
    {
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Stored ONT',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->with()
            ->willReturn([[
                'pon' => '0/2/0',
                'serial' => 'HWTC00000003',
            ]]);

        $response = app(HuwaieSnmpController::class)->fetchDiscoveredOnts($snmp);
        $result = $response->getData(true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($result['success']);
        $this->assertSame(1, $result['count']);
        $this->assertStringContainsString('HWTC00000003', $result['rows_html']);
        $this->assertStringContainsString('ont-add-form', $result['rows_html']);
    }

    public function test_it_filters_the_ont_list_to_live_fiber_faults(): void
    {
        foreach ([3, 4] as $ontId) {
            HuaweiOnt::query()->create([
                'pon_index' => '4194320384',
                'ont_id' => $ontId,
                'pon' => '0/2/0',
                'description' => "ONT {$ontId}",
                'serial' => "HWTC0000000{$ontId}",
                'status' => 'Offline',
            ]);
        }

        $liveOnts = [
            [
                'id' => '3',
                'pon_index' => '4194320384',
                'pon' => '0/2/0',
                'description' => 'ONT 3',
                'serial' => 'HWTC00000003',
                'status' => 'Offline',
                'rx_power' => null,
                'last_activity' => null,
                'last_down_cause' => 2,
            ],
            [
                'id' => '4',
                'pon_index' => '4194320384',
                'pon' => '0/2/0',
                'description' => 'ONT 4',
                'serial' => 'HWTC00000004',
                'status' => 'Offline',
                'rx_power' => null,
                'last_activity' => null,
                'last_down_cause' => 13,
            ],
        ];
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontDashboardData')
            ->willReturn([
                'olt' => ['name' => 'Test OLT', 'status' => 'Online'],
                'onts' => $liveOnts,
            ]);
        $snmp->expects($this->never())->method('discoveredOnts');
        $request = Request::create('/huwaiedashboard/add-ont?filter=fiber');

        $view = app(HuwaieSnmpController::class)->addOnt($request, $snmp);

        $this->assertSame('fiber', $view->getData()['ontFilter']);
        $this->assertCount(1, $view->getData()['onts']);
        $this->assertSame(2, $view->getData()['onts'][0]['last_down_cause']);
    }

    public function test_it_stores_a_provisioned_ont_and_returns_its_datatable_row_for_ajax(): void
    {
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $provisioning->expects($this->once())
            ->method('createOnt')
            ->with('HWTC00000001', 'onu_vlan_8', 'New customer')
            ->willReturn([
                'ont_id' => 6,
                'pon' => '0/2/0',
                'pon_index' => '4194320384',
            ]);
        $snmp->expects($this->once())
            ->method('servicePorts')
            ->willReturn([
                [
                    'id' => 51,
                    'pon' => '0/2/0',
                    'pon_index' => '4194320384',
                    'ont_id' => 6,
                    'flow_type' => 'GPON',
                    'vlan' => 8,
                    'user_vlan' => 'untagged',
                    'tag_transform' => 'default (add)',
                    'description' => 'New customer',
                    'admin_status' => 'Active',
                    'admin_status_code' => 1,
                    'oper_status' => 'Up',
                    'status' => 'Active',
                ],
                [
                    'id' => 52,
                    'pon' => '0/2/0',
                    'pon_index' => '4194320384',
                    'ont_id' => 7,
                    'flow_type' => 'GPON',
                    'vlan' => 9,
                    'user_vlan' => 'untagged',
                    'tag_transform' => 'default (add)',
                    'description' => 'Another customer',
                    'admin_status' => 'Active',
                    'admin_status_code' => 1,
                    'oper_status' => 'Up',
                    'status' => 'Active',
                ],
            ]);
        $request = Request::create('/huwaiedashboard/onts', 'POST', [
            'serial' => 'HWTC00000001',
            'profile' => 'onu_vlan_8',
            'description' => 'New customer',
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(HuwaieSnmpController::class)->storeOnt($request, $provisioning, $snmp);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertDatabaseHas('huawei_onts', [
            'pon_index' => '4194320384',
            'ont_id' => 6,
            'pon' => '0/2/0',
            'description' => 'New customer',
            'serial' => 'HWTC00000001',
            'status' => 'Unknown',
        ]);
        $this->assertDatabaseHas('huawei_service_ports', [
            'service_port_id' => 51,
            'pon_index' => '4194320384',
            'ont_id' => 6,
            'description' => 'New customer',
        ]);
        $this->assertDatabaseMissing('huawei_service_ports', [
            'service_port_id' => 52,
        ]);
        $this->assertTrue($response->getData(true)['success']);
        $this->assertStringContainsString('data-ont-key="4194320384:6"', $response->getData(true)['row_html']);
        $this->assertStringContainsString('Reboot ONT', $response->getData(true)['row_html']);
    }

    public function test_it_replaces_the_saved_onts_and_preserves_matching_user_assignments(): void
    {
        $user = User::factory()->create();
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Old description',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
            'user_id' => $user->id,
        ]);
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 4,
            'pon' => '0/2/0',
            'description' => 'Removed ONT',
            'serial' => 'HWTC00000004',
            'status' => 'Offline',
        ]);

        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('dashboard')
            ->willReturn(['onts' => [
                [
                    'id' => 8,
                    'pon_index' => '4194320384',
                    'pon' => '0/2/0',
                    'description' => 'Updated description',
                    'serial' => 'HWTC00000003',
                    'status' => 'Online',
                    'rx_power' => '-19.0 dBm',
                    'last_activity' => '2026-11-20 12:00:00',
                ],
                [
                    'id' => 9,
                    'pon_index' => '4194320384',
                    'pon' => '0/2/0',
                    'description' => 'New ONT',
                    'serial' => 'HWTC00000009',
                    'status' => 'Offline',
                    'rx_power' => null,
                    'last_activity' => null,
                ],
            ]]);

        app(HuwaieSnmpController::class)->refreshOnts($snmp);

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) Cache::get('huawei_onts_last_refreshed_at'),
        );
        $this->assertDatabaseCount('huawei_onts', 2);
        $this->assertDatabaseHas('huawei_onts', [
            'ont_id' => 8,
            'serial' => 'HWTC00000003',
            'description' => 'Updated description',
            'user_id' => $user->id,
        ]);
        $this->assertDatabaseMissing('huawei_onts', ['serial' => 'HWTC00000004']);
    }

    public function test_it_keeps_saved_onts_when_the_olt_refresh_fails(): void
    {
        HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Existing ONT',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('dashboard')
            ->willThrowException(new RuntimeException('OLT unavailable.'));

        app(HuwaieSnmpController::class)->refreshOnts($snmp);

        $this->assertDatabaseCount('huawei_onts', 1);
        $this->assertDatabaseHas('huawei_onts', ['serial' => 'HWTC00000003']);
    }

    public function test_it_refreshes_ont_telemetry_and_returns_the_updated_row_as_json(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Existing ONT',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
            'rx_power' => '-20.5 dBm',
            'last_activity' => '2026-11-20 09:00:00',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontTelemetry')
            ->with('4194320384', 3)
            ->willReturn([
                'status' => 'Offline',
                'rx_power' => '-18.75 dBm',
                'last_activity' => '2026-11-21 10:30:00 +05:30',
                'last_down_cause' => 13,
            ]);

        Carbon::setTestNow(Carbon::parse('2026-12-08 18:58:38', 'Asia/Kolkata'));
        try {
            $response = app(HuwaieSnmpController::class)->refreshOntRxPower(
                Request::create('/huwaiedashboard/onts/rx-power', 'POST', [
                    'pon_index' => $ont->pon_index,
                    'ont_id' => $ont->ont_id,
                ]),
                $snmp,
            );
        } finally {
            Carbon::setTestNow();
        }

        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'status' => 'Offline',
            'rx_power' => '-18.75 dBm',
            'last_activity' => '2026-12-08 18:58:38',
            'last_down_cause' => 13,
        ]);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Offline', $response->getData(true)['ont']['status']);
        $this->assertSame('-18.75 dBm', $response->getData(true)['ont']['rx_power']);
        $this->assertSame('2026-12-08 18:58:38', $response->getData(true)['ont']['last_activity']);
        $this->assertSame(13, $response->getData(true)['ont']['last_down_cause']);
        $this->assertSame(
            'Existing ONT (0/2/0 - 3) successfully refreshed having optical power -18.75 dBm.',
            $response->getData(true)['message'],
        );
    }

    public function test_it_preserves_saved_optional_telemetry_when_the_olt_returns_no_value(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Existing ONT',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
            'rx_power' => '-20.5 dBm',
            'last_activity' => '2026-11-20 09:00:00',
            'last_down_cause' => 2,
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontTelemetry')
            ->with('4194320384', 3)
            ->willReturn([
                'status' => 'Offline',
                'rx_power' => null,
                'last_activity' => null,
                'last_down_cause' => null,
            ]);

        app(HuwaieSnmpController::class)->refreshOntRxPower(
            Request::create('/huwaiedashboard/onts/rx-power', 'POST', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
            ]),
            $snmp,
        );

        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'status' => 'Offline',
            'rx_power' => '-20.5 dBm',
            'last_activity' => '2026-11-20 09:00:00',
            'last_down_cause' => 2,
        ]);
    }

    public function test_it_returns_json_after_the_olt_accepts_an_ont_reboot_request(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to reboot',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('rebootOnt')
            ->with($ont->pon_index, 3);

        $response = app(HuwaieSnmpController::class)->rebootOnt(
            Request::create('/huwaiedashboard/onts/reboot', 'POST', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
            ]),
            $snmp,
        );

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['success']);
        $this->assertStringContainsString('accepted by the OLT', $response->getData(true)['message']);
    }

    public function test_it_returns_a_failed_json_response_when_the_olt_reboot_fails(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to reboot',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('rebootOnt')
            ->with($ont->pon_index, 3)
            ->willThrowException(new RuntimeException('SNMP SET failed.'));

        $response = app(HuwaieSnmpController::class)->rebootOnt(
            Request::create('/huwaiedashboard/onts/reboot', 'POST', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
            ]),
            $snmp,
        );

        $this->assertSame(502, $response->getStatusCode());
        $this->assertFalse($response->getData(true)['success']);
        $this->assertStringContainsString('SNMP SET failed', $response->getData(true)['message']);
    }

    public function test_it_saves_the_description_after_the_olt_update_succeeds(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Old name',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('updateOnt')
            ->with('4194320384', 3, 'New name');

        app(HuwaieSnmpController::class)->updateOnt(
            Request::create('/huwaiedashboard/onts', 'PUT', [
                'pon_index' => '4194320384',
                'ont_id' => 3,
                'description' => 'New name',
            ]),
            $provisioning,
        );

        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'description' => 'New name',
        ]);
    }

    public function test_it_returns_the_saved_description_to_ajax_after_the_olt_update_succeeds(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Old name',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('updateOnt')
            ->with('4194320384', 3, 'New name');
        $request = Request::create('/huwaiedashboard/onts', 'POST', [
            'pon_index' => $ont->pon_index,
            'ont_id' => $ont->ont_id,
            'description' => 'New name',
        ]);
        $request->headers->set('Accept', 'application/json');

        $response = app(HuwaieSnmpController::class)->updateOnt($request, $provisioning);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['success']);
        $this->assertSame('New name', $response->getData(true)['description']);
        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'description' => 'New name',
        ]);
    }

    public function test_it_keeps_the_database_description_when_the_olt_update_fails(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Old name',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('updateOnt')
            ->with('4194320384', 3, 'New name')
            ->willThrowException(new RuntimeException('ONT description not verified.'));

        app(HuwaieSnmpController::class)->updateOnt(
            Request::create('/huwaiedashboard/onts', 'PUT', [
                'pon_index' => '4194320384',
                'ont_id' => 3,
                'description' => 'New name',
            ]),
            $provisioning,
        );

        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'description' => 'Old name',
        ]);
    }

    public function test_it_deletes_the_database_ont_only_after_olt_deletion_succeeds(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to delete',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
        ]);
        HuaweiServicePort::query()->create([
            'service_port_id' => 1003,
            'pon' => '0/2/0',
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'flow_type' => 'PPPoE',
            'vlan' => 8,
            'user_vlan' => '8',
            'tag_transform' => 'translate',
            'admin_status' => 'Enabled',
            'oper_status' => 'Up',
            'status' => 'Online',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('deleteOnt')
            ->with('4194320384', 3);

        app(HuwaieSnmpController::class)->destroyOnt(
            Request::create('/huwaiedashboard/onts', 'DELETE', [
                'pon_index' => '4194320384',
                'ont_id' => 3,
                'confirm' => 1,
            ]),
            $provisioning,
        );

        $this->assertDatabaseMissing('huawei_onts', ['id' => $ont->id]);
        $this->assertDatabaseMissing('huawei_service_ports', [
            'pon_index' => '4194320384',
            'ont_id' => 3,
        ]);
    }

    public function test_it_keeps_the_database_ont_when_olt_deletion_fails(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to keep',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('deleteOnt')
            ->with('4194320384', 3)
            ->willThrowException(new RuntimeException('ONT deletion was not verified.'));

        app(HuwaieSnmpController::class)->destroyOnt(
            Request::create('/huwaiedashboard/onts', 'DELETE', [
                'pon_index' => '4194320384',
                'ont_id' => 3,
                'confirm' => 1,
            ]),
            $provisioning,
        );

        $this->assertDatabaseHas('huawei_onts', ['id' => $ont->id]);
    }

    public function test_it_returns_json_after_successfully_deleting_an_ont_for_ajax_requests(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to delete',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('deleteOnt')
            ->with('4194320384', 3);
        $request = Request::create('/huwaiedashboard/onts', 'DELETE', [
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'confirm' => 1,
        ], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $response = app(HuwaieSnmpController::class)->destroyOnt($request, $provisioning);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(true, $response->getData()->success);
        $this->assertDatabaseMissing('huawei_onts', ['id' => $ont->id]);
    }

    public function test_it_returns_json_error_and_keeps_the_database_ont_when_ajax_deletion_fails(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to keep',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('deleteOnt')
            ->with('4194320384', 3)
            ->willThrowException(new RuntimeException('ONT deletion was not verified.'));
        $request = Request::create('/huwaiedashboard/onts', 'DELETE', [
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'confirm' => 1,
        ], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $response = app(HuwaieSnmpController::class)->destroyOnt($request, $provisioning);

        $this->assertSame(502, $response->getStatusCode());
        $this->assertSame(false, $response->getData()->success);
        $this->assertSame(true, $response->getData()->fallback_available);
        $this->assertDatabaseHas('huawei_onts', ['id' => $ont->id]);
    }

    public function test_it_deletes_ont_and_service_port_database_records_after_explicit_fallback_confirmation(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'ONT to delete locally',
            'serial' => 'HWTC00000003',
            'status' => 'Offline',
        ]);
        HuaweiServicePort::query()->create([
            'service_port_id' => 1003,
            'pon' => '0/2/0',
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'flow_type' => 'PPPoE',
            'vlan' => 8,
            'user_vlan' => '8',
            'tag_transform' => 'translate',
            'admin_status' => 'Enabled',
            'oper_status' => 'Up',
            'status' => 'Online',
        ]);
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->never())->method('deleteOnt');
        $request = Request::create('/huwaiedashboard/onts', 'DELETE', [
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'confirm' => 1,
            'delete_from_database' => 1,
        ], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $response = app(HuwaieSnmpController::class)->destroyOnt($request, $provisioning);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(true, $response->getData()->success);
        $this->assertStringContainsString('database only', $response->getData()->message);
        $this->assertDatabaseMissing('huawei_onts', ['id' => $ont->id]);
        $this->assertDatabaseMissing('huawei_service_ports', [
            'pon_index' => '4194320384',
            'ont_id' => 3,
        ]);
    }

    public function test_it_returns_json_after_successfully_deleting_a_service_port_for_ajax_requests(): void
    {
        $provisioning = $this->createMock(HuaweiOltProvisioningService::class);
        $provisioning->expects($this->once())
            ->method('deleteServicePort')
            ->with(45, '4194320384', 3);
        $request = Request::create('/huwaiedashboard/service-ports', 'DELETE', [
            'service_port_id' => 45,
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'confirm' => 1,
        ], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);

        $response = app(HuwaieSnmpController::class)->destroyServicePort($request, $provisioning);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(true, $response->getData()->success);
    }

    public function test_it_renders_the_standalone_service_page(): void
    {
        $view = app(HuwaieSnmpController::class)->editService();

        $this->assertSame('olt.addhuwaieservice', $view->name());
        $this->assertSame('Edit Service', $view->getData()['title']);
        $this->assertSame(config('huawei_olt.service_templates'), $view->getData()['serviceTemplates']);
    }
}
