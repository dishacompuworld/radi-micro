<?php

namespace Tests\Unit;

use App\Services\HuaweiOltCliService;
use App\Services\HuaweiOltProvisioningService;
use App\Services\HuaweiOltSnmpService;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class HuaweiOltProvisioningServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'huawei_olt.pon_ports' => ['4194320384' => '0/2/0'],
            'huawei_olt.service_templates' => [
                'onu_vlan_8' => [
                    'line_profile_id' => 24,
                    'service_profile_id' => 11,
                    'gemport' => 1,
                    'vlan' => 8,
                    'user_vlan' => 'untagged',
                    'tag_transform' => 'default',
                ],
                'trunk' => [
                    'line_profile_id' => 25,
                    'service_profile_id' => 11,
                    'gemport' => 1,
                    'vlans' => [8, 11, 50, 51],
                    'user_vlans' => [8 => 8, 11 => 11, 50 => 50, 51 => 50],
                    'tag_transform' => 'translate',
                ],
                'pppoe_vlan_8' => [
                    'line_profile_id' => 21,
                    'service_profile_id' => 21,
                    'gemport' => 1,
                    'vlan' => 8,
                    'user_vlan' => 8,
                    'tag_transform' => 'translate',
                ],
                'pppoe_vlan_11' => [
                    'line_profile_id' => 22,
                    'service_profile_id' => 21,
                    'gemport' => 1,
                    'vlan' => 11,
                    'user_vlan' => 11,
                    'tag_transform' => 'translate',
                ],
            ],
        ]);
    }

    public function test_the_missing_service_is_resolvable_from_the_container(): void
    {
        $this->assertInstanceOf(
            HuaweiOltProvisioningService::class,
            app(HuaweiOltProvisioningService::class),
        );
    }

    public function test_it_adds_a_discovered_ont_and_its_selected_vlan_service_port(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->willReturn([['serial' => 'HWTC12345678', 'pon_index' => '4194320384']]);
        $snmp->expects($this->once())
            ->method('nextAvailableOntId')
            ->with('4194320384')
            ->willReturn(3);
        $snmp->expects($this->once())
            ->method('servicePorts')
            ->willReturn(array_map(
                static fn (int $id): array => ['id' => $id],
                range(1, 1023),
            ));
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                $expectedCommands = match ($execution) {
                    1 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont add 0 3 sn-auth HWTC12345678 omci ont-lineprofile-id 24 ont-srvprofile-id 11 desc Test ONT',
                    ],
                    2 => [
                        'enable',
                        'config',
                        'service-port 1024 vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan untagged tag-transform default',
                    ],
                    3 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    4 => ['enable', 'config', 'service-port desc 1024 description "Test ONT"'],
                };

                $this->assertSame($expectedCommands, $commands);
                $this->assertTrue($confirmPrompts);

                return match ($execution) {
                    1 => [
                        '',
                        '',
                        '',
                        "Number of ONTs that can be added: 1, success: 1\nPortID :0, ONTID :3",
                    ],
                    2 => ['', '', 'Add service-port successfully'],
                    3 => [
                        '',
                        "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n1024 8 common gpon 0/2/0 0 1 vlan 8",
                    ],
                    default => ['', '', 'Description updated'],
                };
            });

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->assertSame(
            ['ont_id' => 3, 'pon' => '0/2/0', 'pon_index' => '4194320384'],
            $service->createOnt('HWTC12345678', 'onu_vlan_8', 'Test ONT'),
        );
    }

    public function test_it_deletes_service_ports_before_deleting_the_ont_from_the_olt(): void
    {
        $calls = [];
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePortsForOnt')
            ->with('4194320384', 3)
            ->willReturnCallback(function () use (&$calls): array {
                $calls[] = 'fetch-service-ports';

                return [1023, 1024];
            });
        $snmp->expects($this->exactly(2))
            ->method('deleteServicePort')
            ->willReturnCallback(function (int $servicePortId, string $ponIndex, int $ontId) use (&$calls): void {
                $this->assertSame('4194320384', $ponIndex);
                $this->assertSame(3, $ontId);
                $calls[] = 'delete-service-port:'.$servicePortId;
            });
        $snmp->expects($this->once())
            ->method('deleteOnt')
            ->with('4194320384', 3)
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'delete-ont';
            });

        (new HuaweiOltProvisioningService($this->createMock(HuaweiOltCliService::class), $snmp))
            ->deleteOnt('4194320384', 3);

        $this->assertSame([
            'fetch-service-ports',
            'delete-service-port:1023',
            'delete-service-port:1024',
            'delete-ont',
        ], $calls);
    }

    public function test_it_updates_ont_and_all_service_port_descriptions_using_snmp_only(): void
    {
        $calls = [];
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePortsForOnt')
            ->with('4194320384', 3)
            ->willReturn([1023, 1024]);
        $snmp->expects($this->once())
            ->method('updateOntDescription')
            ->with('4194320384', 3, 'New name')
            ->willReturnCallback(function () use (&$calls): void {
                $calls[] = 'ont';
            });
        $snmp->expects($this->exactly(2))
            ->method('updateServicePortDescription')
            ->willReturnCallback(function (
                int $servicePortId,
                string $ponIndex,
                int $ontId,
                string $description,
            ) use (&$calls): void {
                $this->assertSame('4194320384', $ponIndex);
                $this->assertSame(3, $ontId);
                $this->assertSame('New name', $description);
                $calls[] = 'service-port:'.$servicePortId;
            });
        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->never())->method('execute');

        (new HuaweiOltProvisioningService($cli, $snmp))->updateOnt('4194320384', 3, 'New name');

        $this->assertSame(['ont', 'service-port:1023', 'service-port:1024'], $calls);
    }

    public function test_it_sets_the_name_for_manually_added_service_ports(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->never())->method('dashboard');
        $snmp->expects($this->once())
            ->method('servicePorts')
            ->willReturn(array_map(
                static fn (int $id): array => ['id' => $id],
                range(1, 1023),
            ));

        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                $expectedCommands = [
                    1 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    2 => [
                        'enable',
                        'config',
                        'service-port 1024 vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 8 tag-transform translate',
                        'service-port 1025 vlan 11 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 11 tag-transform translate',
                        'service-port 1026 vlan 50 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                        'service-port 1027 vlan 51 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                    ],
                    3 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    4 => [
                        'enable',
                        'config',
                        'service-port desc 1024 description "Customer Name"',
                        'service-port desc 1025 description "Customer Name"',
                        'service-port desc 1026 description "Customer Name"',
                        'service-port desc 1027 description "Customer Name"',
                    ],
                ];
                $expectedOutputs = [
                    2 => ['', '', 'Add service-port successfully'],
                    3 => [
                        '',
                        "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n"
                            ."1024 8 common gpon 0/2/0 3 1 vlan 8\n"
                            ."1025 11 common gpon 0/2/0 3 1 vlan 11\n"
                            ."1026 50 common gpon 0/2/0 3 1 vlan 50\n"
                            .'1027 51 common gpon 0/2/0 3 1 vlan 51',
                    ],
                    4 => ['', '', 'Description updated'],
                ];

                $this->assertSame($expectedCommands[$execution], $commands);
                $this->assertTrue($confirmPrompts);

                if ($execution === 1) {
                    throw new RuntimeException(
                        'Huawei OLT rejected CLI command `display service-port port 0/2/0 ont 3`: '
                        .'Failure: No service virtual port can be operated'
                    );
                }

                return $expectedOutputs[$execution];
            });

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->assertSame(
            [
                'service-port 1024 vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 8 tag-transform translate',
                'service-port 1025 vlan 11 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 11 tag-transform translate',
                'service-port 1026 vlan 50 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                'service-port 1027 vlan 51 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
            ],
            $service->addServicePorts('4194320384', 3, 'trunk', 'Customer Name'),
        );
    }

    public function test_it_assigns_consecutive_manual_ids_to_trunk_service_ports(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                $expectedCommands = [
                    1 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    2 => [
                        'enable',
                        'config',
                        'service-port 9001 vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 8 tag-transform translate',
                        'service-port 9002 vlan 11 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 11 tag-transform translate',
                        'service-port 9003 vlan 50 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                        'service-port 9004 vlan 51 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                    ],
                    3 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    4 => [
                        'enable',
                        'config',
                        'service-port desc 9001 description "Customer Name"',
                        'service-port desc 9002 description "Customer Name"',
                        'service-port desc 9003 description "Customer Name"',
                        'service-port desc 9004 description "Customer Name"',
                    ],
                ];

                $this->assertSame($expectedCommands[$execution], $commands);
                $this->assertTrue($confirmPrompts);

                if ($execution === 1) {
                    throw new RuntimeException(
                        'Huawei OLT rejected CLI command `display service-port port 0/2/0 ont 3`: '
                            .'Failure: No service virtual port can be operated'
                    );
                }

                return match ($execution) {
                    2 => ['', '', '', '', '', 'Add service-port successfully'],
                    3 => [
                        '',
                        "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n"
                            ."9001 8 common gpon 0/2/0 3 1 vlan 8\n"
                            ."9002 11 common gpon 0/2/0 3 1 vlan 11\n"
                            ."9003 50 common gpon 0/2/0 3 1 vlan 50\n"
                            .'9004 51 common gpon 0/2/0 3 1 vlan 51',
                    ],
                    default => ['', '', '', '', '', 'Description updated'],
                };
            });

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->assertSame(
            [
                'service-port 9001 vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 8 tag-transform translate',
                'service-port 9002 vlan 11 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 11 tag-transform translate',
                'service-port 9003 vlan 50 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                'service-port 9004 vlan 51 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
            ],
            $service->addServicePorts('4194320384', 3, 'trunk', 'Customer Name', manualStartingServicePortId: 9001),
        );
    }

    public function test_it_rejects_a_manual_service_port_id_already_used_by_the_ont(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->once())
            ->method('execute')
            ->with(['enable', 'display service-port port 0/2/0 ont 3'], true)
            ->willReturn([
                '',
                "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n9001 8 common gpon 0/2/0 3 1 vlan 8",
            ]);

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Manual service-port ID 9001 is already assigned to this ONT.');
        $service->addServicePorts('4194320384', 3, 'onu_vlan_8', 'Customer Name', manualStartingServicePortId: 9001);
    }

    public function test_it_recreates_an_existing_service_port_using_snmp_delete_and_cli_add(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(5))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                $expectedCommands = [
                    1 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-lineprofile-id 24',
                    ],
                    2 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-srvprofile-id 11',
                    ],
                    3 => [
                        'enable',
                        'display service-port port 0/2/0 ont 3',
                    ],
                    4 => [
                        'enable',
                        'config',
                        'service-port vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan untagged tag-transform default',
                    ],
                    5 => ['enable', 'display service-port port 0/2/0 ont 3'],
                ];

                $this->assertSame($expectedCommands[$execution], $commands);
                $this->assertTrue($confirmPrompts);

                return match ($execution) {
                    1 => ['', '', '', 'ONT line profile updated'],
                    2 => ['', '', '', 'ONT service profile updated'],
                    3 => ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE"],
                    4 => ['', '', 'Add service-port successfully'],
                    default => ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n2047 8 common gpon 0/2/0 3 1 vlan 8"],
                };
            });

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->assertSame(
            2047,
            $service->updateServicePort(1023, '4194320384', 3, 'onu_vlan_8'),
        );
    }

    public function test_it_does_not_recreate_the_service_port_when_ont_profile_update_fails(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->once())
            ->method('execute')
            ->with([
                'enable',
                'config',
                'interface gpon 0/2',
                'ont modify 0 3 ont-lineprofile-id 24',
            ], true)
            ->willThrowException(new RuntimeException('ONT profile update rejected.'));
        $service = new HuaweiOltProvisioningService($cli, $snmp);

        try {
            $service->updateServicePort(1023, '4194320384', 3, 'onu_vlan_8');
            $this->fail('A failed ONT profile update must stop service-port creation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ONT 3 profile update failed', $exception->getMessage());
            $this->assertStringContainsString('service port was not recreated', $exception->getMessage());
        }
    }

    public function test_it_treats_an_already_configured_ont_profile_as_a_no_op(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(5))
            ->method('execute')
            ->willReturnCallback(function (array $commands) use (&$execution): array {
                $execution++;

                if ($execution === 1) {
                    $this->assertSame([
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-lineprofile-id 24',
                    ], $commands);

                    throw new RuntimeException(
                        'Huawei OLT rejected CLI command `ont modify 0 3 ont-lineprofile-id 24`: Failure: Make configuration repeatedly'
                    );
                }

                if ($execution === 2) {
                    $this->assertSame([
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-srvprofile-id 11',
                    ], $commands);

                    return ['', '', '', 'ONT service profile updated'];
                }

                if ($execution === 3) {
                    $this->assertSame(
                        ['enable', 'display service-port port 0/2/0 ont 3'],
                        $commands,
                    );

                    return ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE"];
                }

                if ($execution === 4) {
                    $this->assertSame([
                        'enable',
                        'config',
                        'service-port vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan untagged tag-transform default',
                    ], $commands);

                    return ['', '', 'Add service-port successfully'];
                }

                $this->assertSame(['enable', 'display service-port port 0/2/0 ont 3'], $commands);

                return ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n2047 8 common gpon 0/2/0 3 1 vlan 8"];
            });
        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->assertSame(
            2047,
            $service->updateServicePort(1023, '4194320384', 3, 'onu_vlan_8'),
        );
    }

    public function test_it_reports_that_the_old_service_was_deleted_if_cli_recreation_fails(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(4))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                if ($execution === 1) {
                    $this->assertSame([
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-lineprofile-id 24',
                    ], $commands);

                    return ['', '', '', 'ONT line profile updated'];
                }

                $this->assertTrue($confirmPrompts);
                if ($execution === 2) {
                    $this->assertSame([
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-srvprofile-id 11',
                    ], $commands);

                    return ['', '', '', 'ONT service profile updated'];
                }

                if ($execution === 3) {
                    $this->assertSame(['enable', 'display service-port port 0/2/0 ont 3'], $commands);

                    return ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE"];
                }

                $this->assertSame(
                    [
                        'enable',
                        'config',
                        'service-port vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan untagged tag-transform default',
                    ],
                    $commands,
                );

                throw new RuntimeException('OLT rejected service-port creation.');
            });
        $service = new HuaweiOltProvisioningService($cli, $snmp);

        try {
            $service->updateServicePort(1023, '4194320384', 3, 'onu_vlan_8');
            $this->fail('A failed replacement creation must be reported.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('was deleted and ONT profile commands completed', $exception->getMessage());
            $this->assertStringContainsString('CLI replacement creation may have partially succeeded', $exception->getMessage());
            $this->assertStringContainsString('OLT rejected service-port creation', $exception->getMessage());
        }
    }

    public function test_it_deletes_an_existing_service_port_using_snmp_without_running_cli_commands(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->never())->method('execute');

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $service->deleteServicePort(1023, '4194320384', 3);
    }

    public function test_it_preserves_a_trunk_service_ports_existing_vlan(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePortVlan')
            ->with(1023, '4194320384', 3)
            ->willReturn(50);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(5))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                $expectedCommands = [
                    1 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-lineprofile-id 25',
                    ],
                    2 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-srvprofile-id 11',
                    ],
                    3 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    4 => [
                        'enable',
                        'config',
                        'service-port vlan 50 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 50 tag-transform translate',
                    ],
                    5 => ['enable', 'display service-port port 0/2/0 ont 3'],
                ];
                $this->assertSame($expectedCommands[$execution], $commands);
                $this->assertTrue($confirmPrompts);

                return match ($execution) {
                    1 => ['', '', '', 'ONT line profile updated'],
                    2 => ['', '', '', 'ONT service profile updated'],
                    3 => ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n40 8 common gpon 0/2/0 3 1 vlan 8"],
                    4 => ['', '', 'Add service-port successfully'],
                    default => [
                        '',
                        "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n40 8 common gpon 0/2/0 3 1 vlan 8\n2047 50 common gpon 0/2/0 3 1 vlan 50",
                    ],
                };
            });
        $service = new HuaweiOltProvisioningService(
            $cli,
            $snmp,
        );

        $this->assertSame(
            2047,
            $service->updateServicePort(1023, '4194320384', 3, 'trunk'),
        );
    }

    public function test_it_rejects_a_trunk_edit_when_the_existing_vlan_is_not_allowed(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePortVlan')
            ->with(1023, '4194320384', 3)
            ->willReturn(7);
        $snmp->expects($this->never())->method('deleteServicePort');
        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->never())->method('execute');
        $service = new HuaweiOltProvisioningService(
            $cli,
            $snmp,
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('VLAN must match');
        $service->updateServicePort(1023, '4194320384', 3, 'trunk');
    }

    public function test_it_uses_the_translate_profile_cli_command_for_replacement(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('deleteServicePort')
            ->with(1023, '4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $execution = 0;
        $cli->expects($this->exactly(5))
            ->method('execute')
            ->willReturnCallback(function (array $commands, bool $confirmPrompts = false) use (&$execution): array {
                $execution++;
                $expectedCommands = [
                    1 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-lineprofile-id 21',
                    ],
                    2 => [
                        'enable',
                        'config',
                        'interface gpon 0/2',
                        'ont modify 0 3 ont-srvprofile-id 21',
                    ],
                    3 => ['enable', 'display service-port port 0/2/0 ont 3'],
                    4 => [
                        'enable',
                        'config',
                        'service-port vlan 8 gpon 0/2/0 ont 3 gemport 1 multi-service user-vlan 8 tag-transform translate',
                    ],
                    5 => ['enable', 'display service-port port 0/2/0 ont 3'],
                ];
                $this->assertSame($expectedCommands[$execution], $commands);
                $this->assertTrue($confirmPrompts);

                return match ($execution) {
                    1 => ['', '', '', 'ONT line profile updated'],
                    2 => ['', '', '', 'ONT service profile updated'],
                    3 => ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE"],
                    4 => ['', '', 'Add service-port successfully'],
                    default => ['', "INDEX VLAN VLAN PORT F/ S/ P\n ID ATTR TYPE\n2047 8 common gpon 0/2/0 3 1 vlan 8"],
                };
            });
        $service = new HuaweiOltProvisioningService(
            $cli,
            $snmp,
        );

        $this->assertSame(
            2047,
            $service->updateServicePort(1023, '4194320384', 3, 'pppoe_vlan_8'),
        );
    }

    public function test_it_does_not_create_service_ports_when_the_olt_does_not_confirm_ont_creation(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('discoveredOnts')
            ->willReturn([['serial' => 'HWTC12345678', 'pon_index' => '4194320384']]);
        $snmp->expects($this->once())
            ->method('nextAvailableOntId')
            ->willReturn(3);

        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->once())
            ->method('execute')
            ->willReturn(['', '', '', 'OLT returned to prompt without confirming the ONT']);

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not confirm ONT 3');
        $service->createOnt('HWTC12345678', 'onu_vlan_8', 'Test ONT');
    }

    public function test_it_rejects_a_serial_that_is_no_longer_discovered(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())->method('discoveredOnts')->willReturn([]);
        $snmp->expects($this->never())->method('nextAvailableOntId');

        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->never())->method('execute');

        $service = new HuaweiOltProvisioningService($cli, $snmp);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no longer present');
        $service->createOnt('HWTC12345678', 'onu_vlan_8', 'Test ONT');
    }

    public function test_pppoe_profiles_use_gemport_one(): void
    {
        $this->assertSame(1, config('huawei_olt.service_templates.pppoe_vlan_8.gemport'));
        $this->assertSame(1, config('huawei_olt.service_templates.pppoe_vlan_11.gemport'));
    }

    public function test_ont_deletion_uses_snmp_and_does_not_send_cli_commands(): void
    {
        $snmp = $this->createMock(HuaweiOltSnmpService::class);
        $snmp->expects($this->once())
            ->method('servicePortsForOnt')
            ->with('4194320384', 3)
            ->willReturn([]);
        $snmp->expects($this->once())
            ->method('deleteOnt')
            ->with('4194320384', 3);
        $cli = $this->createMock(HuaweiOltCliService::class);
        $cli->expects($this->never())->method('execute');
        $service = new HuaweiOltProvisioningService(
            $cli,
            $snmp,
        );

        $service->deleteOnt('4194320384', 3);
    }

    public function test_it_calculates_the_fingerprint_from_the_decoded_ssh_key_blob(): void
    {
        $method = new ReflectionMethod(HuaweiOltCliService::class, 'fingerprint');

        $this->assertSame(
            'SHA256:ungWv48Bz+pBQUDeXa4iI7ADYaOWF3qctBD/YfIAFa0',
            $method->invoke(new HuaweiOltCliService, 'ssh-ed25519 YWJj'),
        );
    }

    public function test_it_recognizes_the_olt_enter_continuation_prompt(): void
    {
        $method = new ReflectionMethod(HuaweiOltCliService::class, 'isEnterContinuationPrompt');
        $service = new HuaweiOltCliService;

        $this->assertTrue($method->invoke($service, ' { <cr>|fiber-route<K>|ont-type<K> }:'));
        $this->assertFalse($method->invoke($service, 'MA5800-X2(config-if-gpon-0/2)#'));
    }
}
