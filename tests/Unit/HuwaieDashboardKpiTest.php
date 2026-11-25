<?php

namespace Tests\Unit;

use App\Http\Controllers\HuwaieSnmpController;
use App\Services\HuaweiOltSnmpService;
use ReflectionMethod;
use Tests\TestCase;

class HuwaieDashboardKpiTest extends TestCase
{
    public function test_it_returns_live_dashboard_kpis_for_ajax_refresh(): void
    {
        $onts = [
            ['status' => 'Online', 'last_down_cause' => null],
            ['status' => 'Offline', 'last_down_cause' => 2],
            ['status' => 'Offline', 'last_down_cause' => 13],
        ];
        $polledAt = now();
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('dashboard')
            ->willReturn([
                'olt' => ['uptime' => '64 days, 14 hours, 0 minutes'],
                'onts' => $onts,
                'lastDownCauseAvailable' => true,
                'polledAt' => $polledAt,
            ]);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->with($onts)
            ->willReturn([['serial' => 'HWTC00000001']]);

        $response = app(HuwaieSnmpController::class)->refreshDashboardKpis($snmp);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'online' => 1,
            'total' => 3,
            'onlinePercentage' => 33.3,
            'fiberFaults' => 1,
            'powerOutages' => 1,
            'unregistered' => 1,
        ], $response->getData(true)['kpis']);
        $this->assertSame('64 days, 14 hours, 0 minutes', $response->getData(true)['olt']['uptime']);
        $this->assertSame($polledAt->format('d M Y, H:i:s'), $response->getData(true)['polledAt']);
    }

    public function test_it_aggregates_live_ont_status_causes_and_disabled_service_ports(): void
    {
        $onts = [
            ['id' => '1', 'pon_index' => 'pon-a', 'status' => 'Online', 'last_down_cause' => 8, 'rx_power' => '-8.00 dBm'],
            ['id' => '2', 'pon_index' => 'pon-a', 'status' => 'Offline', 'last_down_cause' => 2, 'rx_power' => '-20.00 dBm'],
            ['id' => '3', 'pon_index' => 'pon-a', 'status' => 'Offline', 'last_down_cause' => 13, 'rx_power' => '-30.00 dBm'],
            ['id' => '4', 'pon_index' => 'pon-a', 'status' => 'Offline', 'last_down_cause' => 8, 'rx_power' => '-29.00 dBm'],
            ['id' => '5', 'pon_index' => 'pon-a', 'status' => 'Online', 'last_down_cause' => null, 'rx_power' => null],
            ['id' => '6', 'pon_index' => 'pon-a', 'status' => 'Online', 'last_down_cause' => null, 'rx_power' => '-24.90 dBm'],
            ['id' => '7', 'pon_index' => 'pon-a', 'status' => 'Online', 'last_down_cause' => null, 'rx_power' => '-25.00 dBm'],
            ['id' => '8', 'pon_index' => 'pon-a', 'status' => 'Online', 'last_down_cause' => null, 'rx_power' => '-27.50 dBm'],
            ['id' => '9', 'pon_index' => 'pon-a', 'status' => 'Online', 'last_down_cause' => null, 'rx_power' => '-27.51 dBm'],
        ];
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePorts')
            ->willReturn([
                [
                    'pon_index' => 'pon-a',
                    'ont_id' => 4,
                    'admin_status_code' => 2,
                ],
                [
                    'pon_index' => 'pon-a',
                    'ont_id' => 5,
                    'admin_status_code' => 2,
                ],
            ]);

        $method = new ReflectionMethod(HuwaieSnmpController::class, 'dashboardOntKpis');
        $kpis = $method->invoke(new HuwaieSnmpController, $snmp, [
            'onts' => $onts,
            'rxPowerAvailable' => true,
            'lastDownCauseAvailable' => true,
            'discoveredOnts' => [['serial' => 'HWTC00000001']],
        ], false, false);

        $this->assertSame(6, $kpis['online']);
        $this->assertSame(9, $kpis['total']);
        $this->assertSame(66.7, $kpis['onlinePercentage']);
        $this->assertSame(1, $kpis['fiberFaults']);
        $this->assertSame(1, $kpis['powerOutages']);
        $this->assertSame(2, $kpis['suspended']);
        $this->assertSame(1, $kpis['unregistered']);
        $this->assertSame(2, $kpis['healthySignal']);
        $this->assertSame(2, $kpis['warningSignal']);
        $this->assertSame(1, $kpis['criticalSignal']);
    }
}
