<?php

namespace Tests\Unit;

use App\Services\SnmpTrapDecoder;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SnmpTrapDecoderTest extends TestCase
{
    public function test_it_decodes_snmp_v2c_trap_oid_and_octet_string_varbind(): void
    {
        $trapOid = '1.3.6.1.4.1.2011.6.128.1.1.0';
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($trapOid)))
            .$this->varbind('1.3.6.1.2.1.1.5.0', $this->tlv(0x04, 'ONT offline'))
        );
        $pdu = $this->tlv(
            0xA7,
            $this->integer(1).$this->integer(0).$this->integer(0).$bindings
        );
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame('SNMPv2c', $decoded['version']);
        $this->assertSame($trapOid, $decoded['trap_oid']);
        $this->assertSame('ONT offline', $decoded['varbinds'][1]['value']);
        $this->assertStringContainsString('ONT offline', $decoded['message']);
    }

    public function test_it_rejects_non_trap_and_truncated_packets(): void
    {
        $decoder = new SnmpTrapDecoder;

        $this->expectException(InvalidArgumentException::class);
        $decoder->decode("\x30\x03\x02\x01");
    }

    public function test_it_decodes_standard_snmp_v1_link_down_traps(): void
    {
        $pdu = $this->tlv(
            0xA4,
            $this->tlv(0x06, $this->encodeOid('1.3.6.1.4.1.2011'))
                .$this->tlv(0x40, "\xc0\x00\x02\x01")
                .$this->integer(2)
                .$this->integer(0)
                .$this->tlv(0x43, "\x0c")
                .$this->tlv(0x30, '')
        );
        $packet = $this->tlv(0x30, $this->integer(0).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame('SNMPv1', $decoded['version']);
        $this->assertSame('1.3.6.1.6.3.1.1.5.3', $decoded['trap_oid']);
        $this->assertStringContainsString('linkDown', $decoded['message']);
    }

    public function test_it_formats_huawei_routine_state_notifications_readably(): void
    {
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($vendorOid)))
            .$this->varbind($vendorOid, $this->integer(0))
            .$this->varbind($vendorOid, $this->integer(7))
            .$this->varbind($vendorOid, $this->integer(3))
            .$this->varbind($vendorOid, $this->tlv(0x40, "\xc0\xa8\x01\x32"))
            .$this->varbind($vendorOid, $this->integer(51))
            .$this->varbind($vendorOid, $this->integer(0))
        );
        $pdu = $this->tlv(0xA7, $this->integer(1).$this->integer(0).$this->integer(0).$bindings);
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame(
            'event=SYSTEM_STATE_CHANGE; Routine internal VRP configuration/SNMP state notification (code 51)',
            $decoded['message']
        );
    }

    public function test_it_formats_textual_huawei_event_fields_as_readable_details(): void
    {
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $payload = 'FrameID: 0, SlotID: 2, PortID: 3, ONT ID: 11, SN: A1B2C3D4E5F60718, dying-gasp';
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($vendorOid)))
            .$this->varbind($vendorOid, $this->tlv(0x04, $payload))
            .$this->varbind($vendorOid, $this->integer(0))
        );
        $pdu = $this->tlv(0xA7, $this->integer(1).$this->integer(0).$this->integer(0).$bindings);
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame(
            'Huawei MA5800-X2 [1.3.6.1.4.1.2011.2.317]; event=DYING_GASP; SN=A1B2C3D4E5F60718; F/S/P=0/2/3; ONT ID=11; payload fields: 1='.$payload.', 2=0',
            $decoded['message']
        );
    }

    public function test_it_formats_huawei_pon_if_indexes_and_packed_ascii_values(): void
    {
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($vendorOid)))
            .$this->varbind($vendorOid, $this->tlv(0x02, "\xfa\x00\x44\x00"))
            .$this->varbind($vendorOid, $this->integer(2018529102))
            .$this->varbind($vendorOid, $this->integer(1414548551))
        );
        $pdu = $this->tlv(0xA7, $this->integer(1).$this->integer(0).$this->integer(0).$bindings);
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame(
            'Huawei MA5800-X2 [1.3.6.1.4.1.2011.2.317]; event=SNMP_TRAP; F/S/P=0/2/4; payload fields: 1=-100645888 [GPON 0/2/4], 2=2018529102 [xPON], 3=1414548551 [TPLG]',
            $decoded['message']
        );
    }

    public function test_it_formats_the_supplied_huawei_ont_offline_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 5, 2, '192.168.1.50', 772972555, 1852, 771751970, 11,
            '2026-12-01 03:26:29Z', 0, 2, 7, 18, 'XC220-G3',
            'SonavaneKalindiFtth?alarm-policy_0',
        ]);

        $this->assertSame(
            'event=ONT_OFFLINE; ONT Offline: SonavaneKalindiFtth (XC220-G3) at 0/2/7 ONT-ID 18',
            $message
        );
    }

    public function test_it_formats_huawei_ont_run_state_events(): void
    {
        $decoder = new SnmpTrapDecoder;
        $offlinePayload = [0, 4, 3, '183.87.185.142', 355, 0, 2, -100644352, 25, 2];
        $onlinePayload = [0, 4, 3, '183.87.185.142', 355, 0, 2, -100644352, 25, 1];
        $ontOfflinePayload = [
            0, 3, 3, '192.168.1.50', 697, -100645888, 13, 0, '0',
        ];
        $offlineVarbinds = $this->huaweiVarbinds($offlinePayload);
        $ontOfflineVarbinds = $this->huaweiVarbinds($ontOfflinePayload);

        $offline = $decoder->formatTrapMessage('SNMPv2c', '1.3.6.1.4.1.2011.2.317', $offlineVarbinds, 'SamidhaFTTHUtkarsha');
        $online = $this->formatHuaweiPayload($onlinePayload, 'SamidhaFTTHUtkarsha');
        $ontOffline = $decoder->formatTrapMessage(
            'SNMPv2c',
            '1.3.6.1.4.1.2011.2.317',
            $ontOfflineVarbinds,
            'Customer Description',
        );

        $this->assertSame(
            'event=ONT_OFFLINE; ONT 25 (SamidhaFTTHUtkarsha) is Offline at GPON 0/2/10',
            $offline
        );
        $this->assertSame(
            'event=ONT_ONLINE; ONT 25 (SamidhaFTTHUtkarsha) is Online at GPON 0/2/10',
            $online
        );
        $this->assertSame(
            ['pon' => '0/2/10', 'ont_id' => 25, 'status' => 'Offline'],
            $decoder->huaweiRunState('1.3.6.1.4.1.2011.2.317', $offlineVarbinds),
        );
        $this->assertSame(
            'event=ONT_OFFLINE; ONT 13 (Customer Description) is Offline at GPON 0/2/4',
            $ontOffline
        );
        $this->assertSame(
            ['pon' => '0/2/4', 'ont_id' => 13, 'status' => 'Offline'],
            $decoder->huaweiRunState('1.3.6.1.4.1.2011.2.317', $ontOfflineVarbinds),
        );
    }

    public function test_it_formats_huawei_ont_uni_link_up_and_down_events(): void
    {
        $decoder = new SnmpTrapDecoder;
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $downPayload = [0, 4, 3, '183.87.185.142', 400, 0, 2, -100645888, 12, 47, 1, 2];
        $linkDown = $this->formatHuaweiPayload($downPayload);
        $linkUp = $this->formatHuaweiPayload([
            0, 4, 3, '183.87.185.142', 400, 0, 2, -100646656, 1, 47, 1, 1,
        ]);
        $linkDownWithName = $this->formatHuaweiPayload($downPayload, 'ONT Twelve');
        $identity = $decoder->huaweiUniIdentity($vendorOid, $this->huaweiVarbinds($downPayload));

        $this->assertSame(
            'event=UNI_LINK_DOWN; ONT UNI link down: ONT 12 LAN 1 (ETH) at GPON 0/2/4',
            $linkDown
        );
        $this->assertSame(
            'event=UNI_LINK_UP; ONT UNI link up: ONT 1 LAN 1 (ETH) at GPON 0/2/1',
            $linkUp
        );
        $this->assertSame(
            'event=UNI_LINK_DOWN; ONT UNI link down: ONT 12 (ONT Twelve) LAN 1 (ETH) at GPON 0/2/4',
            $linkDownWithName
        );
        $this->assertSame(['pon' => '0/2/4', 'ont_id' => 12], $identity);
    }

    public function test_it_formats_the_supplied_huawei_ont_online_payloads(): void
    {
        $decoder = new SnmpTrapDecoder;
        $vendorOid = '1.3.6.1.4.1.2011.2.317';

        $xc220Message = $decoder->formatTrapMessage('SNMPv2c', $vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100645120, 18, 0, 0, 1414548551,
            'XC220-G3', 'V1.4-0.8.0', 2, -1, 1, 1, '', 2, '', '', '',
        ]));
        $xc220WithDescription = $decoder->formatTrapMessage('SNMPv2c', $vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100645120, 17, 0, 0, 1414548551,
            'XC220-G3', 'V1.4-0.8.0', 2, -1, 1, 1, '', 2, '', '', '',
        ]), 'Customer Description');
        $xc220Identity = $decoder->huaweiRunState($vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100645120, 17, 0, 0, 1414548551,
            'XC220-G3', 'V1.4-0.8.0', 2, -1, 1, 1, '', 2, '', '', '',
        ]));
        $onplMessage = $decoder->formatTrapMessage('SNMPv2c', $vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '183.87.185.142', 54, 0, 1, -100646400, 1, 0, 0, 1330532428,
            'ONPL71000', 'V6.0.4P1T8 ', 2, -1, 1, 1, '', 2, '', '', '',
        ]), 'Customer ONT');
        $onplIdentity = $decoder->huaweiRunState($vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '183.87.185.142', 54, 0, 1, -100646400, 1, 0, 0, 1330532428,
            'ONPL71000', 'V6.0.4P1T8 ', 2, -1, 1, 1, '', 2, '', '', '',
        ]));
        $nokiaMessage = $decoder->formatTrapMessage('SNMPv2c', $vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100644352, 8, 0, 0, 1095517004,
            'NOCLEICODEG2425GA', '3FE49362IJHK51', 3, -1, 1, 1, '', 2, '', '', '',
        ]));
        $nokiaIdentity = $decoder->huaweiRunState($vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100644352, 8, 0, 0, 1095517004,
            'NOCLEICODEG2425GA', '3FE49362IJHK51', 3, -1, 1, 1, '', 2, '', '', '',
        ]));
        $huaweiMessage = $decoder->formatTrapMessage('SNMPv2c', $vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100646656, 8, 1, 0, 2011,
            'DM-4131-DMV', 'V3R017C10S103', 2, -1, 1, 1, '1.3.0.0', '2', '', '00000000', 'COMMON',
        ]));
        $huaweiIdentity = $decoder->huaweiRunState($vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100646656, 8, 1, 0, 2011,
            'DM-4131-DMV', 'V3R017C10S103', 2, -1, 1, 1, '1.3.0.0', '2', '', '00000000', 'COMMON',
        ]));
        $syGponMessage = $decoder->formatTrapMessage('SNMPv2c', $vendorOid, $this->huaweiVarbinds([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100644352, 13, 0, 0, 2018529102,
            'SY-GPON-1000-2WDONT', 'V3.1.13', 2, -1, 1, 1, '', 2, '', '', '',
        ]));

        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: XC220-G3 recovered at 0/2/7 ONT-ID 18',
            $xc220Message
        );
        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: Customer Description (XC220-G3) recovered at 0/2/7 ONT-ID 17',
            $xc220WithDescription
        );
        $this->assertSame(
            [
                'pon' => '0/2/7',
                'ont_id' => 17,
                'status' => 'Online',
                'vendor' => 'TPLG',
                'model' => 'XC220-G3',
                'firmware_version' => 'V1.4-0.8.0',
            ],
            $xc220Identity
        );
        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: Customer ONT (ONPL71000) recovered at 0/2/2 ONT-ID 1',
            $onplMessage
        );
        $this->assertSame(
            [
                'pon' => '0/2/2',
                'ont_id' => 1,
                'status' => 'Online',
                'vendor' => 'ONPL',
                'model' => 'ONPL71000',
                'firmware_version' => 'V6.0.4P1T8',
            ],
            $onplIdentity
        );
        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: G2425GA recovered at 0/2/10 ONT-ID 8',
            $nokiaMessage
        );
        $this->assertSame(
            [
                'pon' => '0/2/10',
                'ont_id' => 8,
                'status' => 'Online',
                'vendor' => 'ALCL',
                'model' => 'G2425GA',
                'firmware_version' => '3FE49362IJHK51',
            ],
            $nokiaIdentity
        );
        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: DM-4131-DMV recovered at 0/2/1 ONT-ID 8',
            $huaweiMessage
        );
        $this->assertSame(
            [
                'pon' => '0/2/1',
                'ont_id' => 8,
                'status' => 'Online',
                'vendor' => 'Huawei',
                'model' => 'DM-4131-DMV',
                'firmware_version' => 'V3R017C10S103',
                'hardware_version' => '1.3.0.0',
                'product_type' => 'COMMON',
            ],
            $huaweiIdentity
        );
        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: SY-GPON-1000-2WDONT recovered at 0/2/10 ONT-ID 13',
            $syGponMessage
        );
    }

    public function test_it_formats_huawei_dying_gasp_and_los_alarms(): void
    {
        $dyingGasp = $this->formatHuaweiPayload([
            0, 3, 2, '183.87.185.142', 772907019, 1911, 771751969, 27,
            '2026-12-01 06:16:24Z', 0, 2, 10, 25, 'DM-4134',
            'SamidhaFTTHUtkarsha?alarm-policy_0',
        ]);
        $los = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 772972555, 1853, 771751970, 27,
            '2026-12-01 03:29:31Z', 0, 2, 10, 13, 'SY-GPON-1000-2WDONT',
            'HarshalaTawadeFtth?alarm-policy_0',
        ]);
        $losCleared = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 772972555, 1853, 771751970, 11,
            '2026-12-01 03:29:31Z', 0, 2, 10, 13, 'SY-GPON-1000-2WDONT',
            'HarshalaTawadeFtth?alarm-policy_0',
        ]);

        $this->assertSame(
            'event=DYING_GASP; Dying Gasp: ONT 25 (SamidhaFTTHUtkarsha) model DM-4134 at 0/2/10 (alarm active)',
            $dyingGasp
        );
        $this->assertSame(
            'event=ONT_LOSI; LOS/LOB: ONT 13 (HarshalaTawadeFtth) model SY-GPON-1000-2WDONT at 0/2/10 (alarm active)',
            $los
        );
        $this->assertSame(
            'event=LOS_CLEARED; LOS/LOB recovered: ONT 13 (HarshalaTawadeFtth) model SY-GPON-1000-2WDONT at 0/2/10',
            $losCleared
        );
    }

    public function test_it_formats_huawei_ont_optical_degradation_alarm_and_clear(): void
    {
        $active = $this->formatHuaweiPayload([
            0, 5, 2, '192.168.1.50', 772939778, 2035, 771751952, 27,
            '2026-12-01 21:55:18Z', 0, 2, 4, 21, 'VijayKumbharAliONU?alarm-policy_0',
        ]);
        $cleared = $this->formatHuaweiPayload([
            0, 5, 2, '192.168.1.50', 772939778, 2035, 771751952, 11,
            '2026-12-01 21:55:18Z', 0, 2, 4, 21, 'VijayKumbharAliONU?alarm-policy_0',
        ]);

        $this->assertSame(
            'event=OPTICAL_LOW; Optical signal degradation: ONT 21 (VijayKumbharAliONU) at GPON 0/2/4 (alarm active)',
            $active
        );
        $this->assertSame(
            'event=OPTICAL_LOW_CLEARED; Optical signal level recovered: ONT 21 (VijayKumbharAliONU) at GPON 0/2/4',
            $cleared
        );
    }

    public function test_it_formats_huawei_board_hardware_alarm(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 2, 2, '192.168.1.50', 186687498, 23287, 184549386, 10,
            '2026-12-03 03:16:01Z', 0, 3, -1, 14, 1, 'H901MPSG_0_3',
        ]);
        $subsystemMessage = $this->formatHuaweiPayload([
            0, 2, 2, '192.168.1.50', 186687500, 23288, 184549447, 10,
            '2026-12-03 03:16:32Z', 0, 3, -1, 14, 1, 6561510, 'H901MPSG_0_3',
        ]);

        $this->assertSame(
            'event=BOARD_HARDWARE_ALARM; Board hardware alarm: H901MPSG in Frame 0, Slot 3 (cause 14, active)',
            $message
        );
        $this->assertSame(
            'event=BOARD_HARDWARE_ALARM; Board hardware alarm: H901MPSG in Frame 0, Slot 3 (cause 14; diagnostic 6561510, active)',
            $subsystemMessage
        );
    }

    public function test_it_formats_huawei_ethernet_uplink_warning(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 809697282, 27668, 805306382, 10,
            '2026-12-03 20:49:01Z', 0, 3, 4, 67, '183.87.185.138', 'H901MPSG_0_3',
        ]);

        $this->assertSame(
            'event=ETHERNET_UPLINK_WARNING; Ethernet/uplink warning at Frame 0, Slot 3, Port 4'
                .' (sub-event 67; peer IP 183.87.185.138; board H901MPSG)',
            $message
        );
    }

    public function test_it_formats_huawei_ont_wan_profile_applied_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '183.87.185.142', 83, '192.168.1.10', 2, -100645632, 27,
            1, '', '????????????????????????????????????', '', 'SankethJagdambaFtth',
            2, -1, 1, 'pppoe8Ftth', 'internet2',
        ]);

        $this->assertSame(
            'event=ONT_WAN_PROFILE_APPLIED; ONT WAN configuration applied successfully: '
                .'ONT 27 (SankethJagdambaFtth) at GPON 0/2/5; WAN 1; WAN profile pppoe8Ftth; '
                .'VLAN profile internet2; NMS 192.168.1.10',
            $message
        );
    }

    public function test_it_formats_huawei_service_port_configuration_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '183.87.185.142', 421, '192.168.1.10', 173, '?@??', 2, 1, -1,
            -1, '', '', -1, -1, 1023, 'SankethJagdambaFtth', '', 1, 8,
        ]);

        $this->assertSame(
            'event=SERVICE_PORT_CONFIG_APPLIED; Service-port 173 configuration applied successfully: VLAN 1023'
                .'; description SankethJagdambaFtth; ONT/service index 1; GEM port 8'
                .'; PON identifier raw value ?@?? (not decoded); NMS 192.168.1.10',
            $message
        );
    }

    public function test_it_formats_huawei_signal_degrade_alarm_and_clear(): void
    {
        $active = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 772874242, 2074, 771751951, 27,
            '2026-12-02 02:40:57Z', 0, 2, 1, 9, 'KiranSakoskarONU?alarm-policy_0',
        ]);
        $cleared = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 772874242, 2074, 771751951, 11,
            '2026-12-02 02:40:57Z', 0, 2, 1, 9, 'KiranSakoskarONU?alarm-policy_0',
        ]);

        $this->assertSame(
            'event=SIGNAL_DEGRADE; ONT signal degradation: ONT 9 (KiranSakoskarONU) at GPON 0/2/1 (alarm active)',
            $active
        );
        $this->assertSame(
            'event=SIGNAL_DEGRADE_CLEARED; ONT signal degradation cleared: ONT 9 (KiranSakoskarONU) at GPON 0/2/1',
            $cleared
        );
    }

    public function test_it_formats_huawei_low_rx_optical_power_alarm_and_clear(): void
    {
        $active = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 772874247, 2081, 771751961, 27,
            '2026-12-02 03:12:25Z', 0, 2, 10, 1, 'NOCLEICODEG2425GA',
            'BhoreFtth?alarm-policy_0',
        ]);
        $cleared = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 772874247, 2081, 771751961, 11,
            '2026-12-02 03:12:25Z', 0, 2, 10, 1, 'NOCLEICODEG2425GA',
            'BhoreFtth?alarm-policy_0',
        ]);

        $this->assertSame(
            'event=OPTICAL_LOW; Low Rx optical power: ONT 1 (BhoreFtth) model G2425GA at GPON 0/2/10 (alarm active)',
            $active
        );
        $this->assertSame(
            'event=OPTICAL_LOW_CLEARED; Low Rx optical power alarm cleared: ONT 1 (BhoreFtth) model G2425GA at GPON 0/2/10',
            $cleared
        );
    }

    public function test_it_formats_login_failure_with_its_source_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 239312897, 22716, 234881026, 10,
            '2026-12-01 03:52:31Z', 'admin', 3, 2330128362, 2,
        ]);

        $this->assertSame(
            "event=LOGIN_FAILED; Failed OLT login for user 'admin' from 138.226.239.234",
            $message
        );
    }

    public function test_it_formats_huawei_login_audit_logout_with_its_source_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '183.87.185.142', 239312897, 22753, 234881026, 10,
            '2026-12-01 06:01:26Z', 'rajesh', 3, 1731326660, 0,
        ]);

        $this->assertSame(
            "event=LOGOUT; OLT user 'rajesh' logged out from 103.49.242.196",
            $message
        );
    }

    public function test_it_formats_huawei_ssh_authentication_failure_with_username_and_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '183.87.185.142', 239271941, 22757, 234881030, 10,
            '2026-12-01 06:16:06Z', 'root', 3, '138.226.239.234', 2,
        ]);

        $this->assertSame(
            "event=LOGIN_FAILED; Failed OLT login for user 'root' from 138.226.239.234",
            $message
        );
    }

    public function test_it_formats_huawei_ssh_authentication_success_with_username_and_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 239271941, 23150, 234881030, 10,
            '2026-12-02 20:08:42Z', 'root', 3, '103.195.236.171', 1,
        ]);

        $this->assertSame(
            "event=LOGIN_SUCCESS; Successful OLT login for user 'root' via SSH/VTY CLI from 103.195.236.171",
            $message
        );
    }

    public function test_it_formats_huawei_nms_authentication_failure_with_username_and_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 239271941, 22938, 234881030, 10,
            '2026-12-02 03:23:55Z', 'NMS', 6, '151.243.11.230', 2, '--',
        ]);

        $this->assertSame(
            "event=LOGIN_FAILED; Failed OLT login for user 'NMS' via NMS/Web Management from 151.243.11.230",
            $message
        );
    }

    public function test_it_formats_huawei_ssh_and_telnet_pre_auth_disconnects(): void
    {
        $ssh = $this->formatHuaweiPayload([
            0, 3, 2, '183.87.185.142', 239271942, 22760, 234881032, 10,
            '2026-12-01 06:31:09Z', '--', '138.226.239.234', 2,
        ]);
        $telnet = $this->formatHuaweiPayload([
            0, 3, 2, '183.87.185.142', 239271942, 22760, 234881032, 10,
            '2026-12-01 06:31:09Z', '--', '138.226.239.234', 1,
        ]);

        $this->assertSame(
            'event=SSH_PROBE; SSH pre-auth connection disconnected from 138.226.239.234',
            $ssh
        );
        $this->assertSame(
            'event=SSH_PROBE; Telnet pre-auth connection disconnected from 138.226.239.234',
            $telnet
        );
    }

    public function test_it_formats_huawei_telnet_session_abort_with_username_and_reported_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 239271942, 23142, 234881032, 10,
            '2026-12-02 19:57:28Z', 'root', '0.0.0.0', 1,
        ]);

        $this->assertSame(
            "event=SSH_PROBE; Telnet session aborted for user 'root' (reported source IP 0.0.0.0)",
            $message
        );
    }

    public function test_it_formats_huawei_login_vty_and_configuration_events(): void
    {
        $success = $this->formatHuaweiPayload([
            0, 3, 2, '183.87.185.142', 239312897, 22752, 234881026, 10,
            '2026-12-01 06:01:20Z', 'rajesh', 3, 1731326660, 1,
        ]);
        $vtySession = $this->formatHuaweiPayload([
            0, 7, 3, '183.87.185.142', 766, 'rajesh', 3, '103.49.242.196', 1, 0,
        ]);
        $saveStarted = $this->formatHuaweiPayload([0, 7, 3, '183.87.185.142', 133, 0, 3]);
        $saveCompleted = $this->formatHuaweiPayload([0, 7, 3, '183.87.185.142', 134, 0, 3, 0]);
        $stateChange = $this->formatHuaweiPayload([0, 7, 3, '183.87.185.142', 18, 159]);

        $this->assertSame(
            "event=LOGIN_SUCCESS; Successful OLT login for user 'rajesh' from 103.49.242.196",
            $success
        );
        $this->assertSame(
            "event=SSH_SESSION_OPEN; VTY/SSH terminal session opened for user 'rajesh' from 103.49.242.196",
            $vtySession
        );
        $this->assertSame(
            'event=CONFIG_SAVE_STARTED; Configuration file save started on Frame 0, Slot 3',
            $saveStarted
        );
        $this->assertSame(
            'event=CONFIG_SAVE_COMPLETED; Configuration file save completed on Frame 0, Slot 3',
            $saveCompleted
        );
        $this->assertSame(
            'event=SYSTEM_STATE_CHANGE; Routine internal VRP configuration/SNMP state notification (code 18)',
            $stateChange
        );
    }

    public function test_it_identifies_both_vty_session_states_as_duplicate_login_audit_traps(): void
    {
        $decoder = new SnmpTrapDecoder;
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $opened = $this->huaweiVarbinds([
            0, 7, 3, '183.87.185.142', 766, 'rajesh', 3, '103.49.242.196', 1, 0,
        ]);
        $closed = $this->huaweiVarbinds([
            0, 7, 3, '183.87.185.142', 766, 'rajesh', 3, '103.49.242.196', 0, 1,
        ]);
        $closedOnVtyTwo = $this->huaweiVarbinds([
            0, 7, 3, '192.168.1.50', 766, 'rajesh', 3, '183.87.185.138', 0, 2,
        ]);
        $configSave = $this->huaweiVarbinds([0, 7, 3, '183.87.185.142', 134, 0, 3, 0]);

        $this->assertTrue($decoder->isDuplicateVtySessionTrap($vendorOid, $opened));
        $this->assertTrue($decoder->isDuplicateVtySessionTrap($vendorOid, $closed));
        $this->assertTrue($decoder->isDuplicateVtySessionTrap($vendorOid, $closedOnVtyTwo));
        $this->assertFalse($decoder->isDuplicateVtySessionTrap($vendorOid, $configSave));
        $this->assertFalse($decoder->isDuplicateVtySessionTrap('1.2.3', $opened));
    }

    private function formatHuaweiPayload(array $values, ?string $ontName = null): string
    {
        return (new SnmpTrapDecoder)->formatTrapMessage(
            'SNMPv2c',
            '1.3.6.1.4.1.2011.2.317',
            $this->huaweiVarbinds($values),
            $ontName,
        );
    }

    private function huaweiVarbinds(array $values): array
    {
        return array_map(
            static fn (string|int $value): array => [
                'oid' => '1.3.6.1.4.1.2011.2.317',
                'value' => $value,
            ],
            $values,
        );
    }

    private function varbind(string $oid, string $value): string
    {
        return $this->tlv(0x30, $this->tlv(0x06, $this->encodeOid($oid)).$value);
    }

    private function integer(int $value): string
    {
        $bytes = chr($value & 0xff);
        while (($value >>= 8) > 0) {
            $bytes = chr($value & 0xff).$bytes;
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00".$bytes;
        }

        return $this->tlv(0x02, $bytes);
    }

    private function encodeOid(string $oid): string
    {
        $arcs = array_map('intval', explode('.', $oid));
        $encoded = $this->encodeSubidentifier(40 * $arcs[0] + $arcs[1]);
        foreach (array_slice($arcs, 2) as $arc) {
            $encoded .= $this->encodeSubidentifier($arc);
        }

        return $encoded;
    }

    private function encodeSubidentifier(int $value): string
    {
        $bytes = [$value & 0x7f];
        while (($value >>= 7) > 0) {
            array_unshift($bytes, ($value & 0x7f) | 0x80);
        }

        return implode('', array_map('chr', $bytes));
    }

    private function tlv(int $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 0x80) {
            $lengthBytes = chr($length);
        } else {
            $encoded = '';
            while ($length > 0) {
                $encoded = chr($length & 0xff).$encoded;
                $length >>= 8;
            }
            $lengthBytes = chr(0x80 | strlen($encoded)).$encoded;
        }

        return chr($tag).$lengthBytes.$value;
    }
}
