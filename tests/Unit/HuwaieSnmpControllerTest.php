<?php

namespace Tests\Unit;

use App\Http\Controllers\HuwaieSnmpController;
use App\Models\HuaweiOnt;
use App\Models\User;
use App\Services\HuaweiOltProvisioningService;
use App\Services\HuaweiOltSnmpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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

    public function test_it_keeps_dashboard_available_when_ont_discovery_fails(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('dashboard')
            ->willReturn([
                'olt' => [
                    'name' => 'Huawei MA5800 X2',
                    'description' => 'OLT',
                    'status' => 'Online',
                    'uptime' => '1 day',
                    'temperature' => '47 °C',
                ],
                'connectedOntCount' => 1,
                'activePortCount' => 1,
                'onts' => [],
                'polledAt' => now(),
            ]);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->willThrowException(new RuntimeException('SNMP walk failed.'));

        $view = app(HuwaieSnmpController::class)->index($snmp);
        $data = $view->getData();

        $this->assertSame([], $data['discoveredOnts']);
        $this->assertNull($data['snmpError']);
        $this->assertSame('47 °C', $data['olt']['temperature']);
    }

    public function test_it_renders_the_standalone_add_ont_page(): void
    {
        $discoveredOnts = [[
            'pon' => '0/1/0',
            'serial' => 'HWTC00000001',
        ]];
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
        $snmp->expects($this->once())
            ->method('dashboard')
            ->willReturn([
                'olt' => [
                    'name' => 'Huawei MA5800 X2',
                    'description' => 'OLT',
                    'status' => 'Online',
                    'uptime' => '1 day',
                ],
                'connectedOntCount' => 1,
                'activePortCount' => 1,
                'onts' => [],
                'polledAt' => now(),
            ]);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->with([])
            ->willReturn($discoveredOnts);

        $view = app(HuwaieSnmpController::class)->addOnt($snmp);

        $this->assertSame('olt.addhuwaieont', $view->name());
        $this->assertSame('Add ONT', $view->getData()['title']);
        $this->assertSame($discoveredOnts, $view->getData()['discoveredOnts']);
        $this->assertSame('HWTC00000002', $view->getData()['onts'][0]['serial']);
        $this->assertSame('Offline', $view->getData()['onts'][0]['status']);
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

    public function test_it_refreshes_the_selected_onts_rx_power_in_the_database(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Existing ONT',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
            'rx_power' => '-20.5 dBm',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontRxPower')
            ->with('4194320384', 3)
            ->willReturn('-18.75 dBm');

        app(HuwaieSnmpController::class)->refreshOntRxPower(
            Request::create('/huwaiedashboard/onts/rx-power', 'POST', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
            ]),
            $snmp,
        );

        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'rx_power' => '-18.75 dBm',
        ]);
    }

    public function test_it_does_not_replace_saved_rx_power_when_snmp_returns_no_value(): void
    {
        $ont = HuaweiOnt::query()->create([
            'pon_index' => '4194320384',
            'ont_id' => 3,
            'pon' => '0/2/0',
            'description' => 'Existing ONT',
            'serial' => 'HWTC00000003',
            'status' => 'Online',
            'rx_power' => '-20.5 dBm',
        ]);
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('ontRxPower')
            ->with('4194320384', 3)
            ->willReturn(null);

        app(HuwaieSnmpController::class)->refreshOntRxPower(
            Request::create('/huwaiedashboard/onts/rx-power', 'POST', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
            ]),
            $snmp,
        );

        $this->assertDatabaseHas('huawei_onts', [
            'id' => $ont->id,
            'rx_power' => '-20.5 dBm',
        ]);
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

    public function test_it_renders_the_standalone_service_page(): void
    {
        $view = app(HuwaieSnmpController::class)->editService();

        $this->assertSame('olt.addhuwaieservice', $view->name());
        $this->assertSame('Edit Service', $view->getData()['title']);
        $this->assertSame(config('huawei_olt.service_templates'), $view->getData()['serviceTemplates']);
    }
}
