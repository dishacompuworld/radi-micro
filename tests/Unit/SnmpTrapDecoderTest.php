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

    public function test_it_formats_huawei_ont_auto_find_without_exposing_credential(): void
    {
        $values = [
            0, 4, 2, '192.168.1.50', 772841739, 28331, 771752089, 10,
            '2026-12-08 03:40:13Z', 0, 2, 1, '47504F4E0062548C',
            'credential-must-not-appear', '7ca96b62548d', '7ca96b62548d',
            'SY-GPON-1000R-DONT', '--',
        ];
        $message = $this->formatHuaweiPayload($values);

        $this->assertSame(
            'event=ONT_AUTO_FIND; Unregistered ONT discovered at GPON 0/2/1'
                .'; SN 47504F4E0062548C; MAC 7c:a9:6b:62:54:8d; model SY-GPON-1000R-DONT',
            $message
        );
        $this->assertStringNotContainsString('credential-must-not-appear', $message);
    }

    public function test_it_formats_nokia_ont_auto_find_without_optional_identifier_or_password(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 772841739, 28365, 771752089, 10,
            '2026-12-08 04:35:04Z', 0, 2, 5, '414C434CB426C03B',
            '0x44454641554C54000000', '', '', 'NOCLEICODEG2425GA', '--',
        ]);

        $this->assertSame(
            'event=ONT_AUTO_FIND; Unregistered ONT discovered at GPON 0/2/5'
                .'; SN 414C434CB426C03B; model G2425GA',
            $message
        );
        $this->assertStringNotContainsString('44454641554C54', $message);
    }

    public function test_it_formats_tplink_ont_auto_find_with_loid_without_exposing_password(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 772841739, 28353, 771752089, 10,
            '2026-12-08 04:23:03Z', 0, 2, 5, '54504C4754BF84E8',
            'password-must-not-appear', 'tplink', 'tplink', 'XC220-G3v', '--',
        ]);

        $this->assertSame(
            'event=ONT_AUTO_FIND; Unregistered ONT discovered at GPON 0/2/5'
                .'; SN 54504C4754BF84E8; LOID tplink; model XC220-G3v',
            $message
        );
        $this->assertStringNotContainsString('password-must-not-appear', $message);
    }

    public function test_decoded_huawei_ont_auto_find_traps_redact_credentials_in_stored_varbinds(): void
    {
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $payload = [
            0, 4, 2, '192.168.1.50', 772841739, 28331, 771752089, 10,
            '2026-12-08 03:40:13Z', 0, 2, 1, '47504F4E0062548C',
            'credential-must-not-appear', '7ca96b62548d', '7ca96b62548d',
            'SY-GPON-1000R-DONT', '--',
        ];
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.2.1.1.3.0', $this->tlv(0x43, "\x01"))
            .$this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($vendorOid)))
            .implode('', array_map(
                fn (string|int $value): string => $this->varbind(
                    $vendorOid,
                    is_int($value) ? $this->integer($value) : $this->tlv(0x04, $value),
                ),
                $payload,
            ))
        );
        $pdu = $this->tlv(0xA7, $this->integer(1).$this->integer(0).$this->integer(0).$bindings);
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame('[redacted]', $decoded['varbinds'][15]['value']);
        $this->assertStringNotContainsString('credential-must-not-appear', $decoded['message']);
        $this->assertSame(
            'event=ONT_AUTO_FIND; Unregistered ONT discovered at GPON 0/2/1'
                .'; SN 47504F4E0062548C; MAC 7c:a9:6b:62:54:8d; model SY-GPON-1000R-DONT',
            $decoded['message'],
        );
    }

    public function test_decoded_tplink_ont_auto_find_traps_redact_password_varbind(): void
    {
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $payload = [
            0, 4, 2, '192.168.1.50', 772841739, 28353, 771752089, 10,
            '2026-12-08 04:23:03Z', 0, 2, 5, '54504C4754BF84E8',
            'password-must-not-appear', 'tplink', 'tplink', 'XC220-G3v', '--',
        ];
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.2.1.1.3.0', $this->tlv(0x43, "\x01"))
            .$this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($vendorOid)))
            .implode('', array_map(
                fn (string|int $value): string => $this->varbind(
                    $vendorOid,
                    is_int($value) ? $this->integer($value) : $this->tlv(0x04, $value),
                ),
                $payload,
            ))
        );
        $pdu = $this->tlv(0xA7, $this->integer(1).$this->integer(0).$this->integer(0).$bindings);
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame('[redacted]', $decoded['varbinds'][15]['value']);
        $this->assertStringNotContainsString('password-must-not-appear', $decoded['message']);
        $this->assertStringContainsString('LOID tplink', $decoded['message']);
    }

    public function test_it_formats_huawei_ont_auto_find_details_without_exposing_credential(): void
    {
        $values = [
            0, 3, 3, '192.168.1.50', 69, 0, 1, 0, 2, 1, '',
            'credential-must-not-appear', 2018529102, 'Z331.1A', 'V3.0.5',
            'SY-GPON-1000R-DONT', '7ca96b62548d', '7ca96b62548d',
            '', 1, '', '??????',
        ];
        $message = $this->formatHuaweiPayload($values);

        $this->assertSame(
            'event=ONT_AUTO_FIND_DETAILS; Auto-find ONT details at GPON 0/2/1'
                .'; vendor xPON; hardware Z331.1A; firmware V3.0.5; model SY-GPON-1000R-DONT'
                .'; MAC 7c:a9:6b:62:54:8d',
            $message
        );
        $this->assertStringNotContainsString('credential-must-not-appear', $message);
    }

    public function test_it_formats_tplink_ont_auto_find_details_with_loid_without_exposing_password(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 3, '192.168.1.50', 69, 0, 1, 0, 2, 5, '',
            'password-must-not-appear', 1414548551, 'V2', 'V1.7-0.8.0',
            'XC220-G3v', 'tplink', 'tplink', '', 1, '', '??????',
        ]);

        $this->assertSame(
            'event=ONT_AUTO_FIND_DETAILS; Auto-find ONT details at GPON 0/2/5'
                .'; vendor TPLG; hardware V2; firmware V1.7-0.8.0; model XC220-G3v; LOID tplink',
            $message
        );
        $this->assertStringNotContainsString('password-must-not-appear', $message);
    }

    public function test_it_formats_nokia_ont_auto_find_details_without_optional_loid(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 3, '192.168.1.50', 69, 0, 1, 0, 2, 5, '',
            'password-must-not-appear', 1095517004, '3FE48299DEAC01', '3FE49362IJHK51',
            'NOCLEICODEG2425GA', '', '', '', 1, '', '??????',
        ]);

        $this->assertSame(
            'event=ONT_AUTO_FIND_DETAILS; Auto-find ONT details at GPON 0/2/5'
                .'; vendor ALCL; hardware 3FE48299DEAC01; firmware 3FE49362IJHK51; model G2425GA',
            $message
        );
        $this->assertStringNotContainsString('password-must-not-appear', $message);
    }

    public function test_decoded_huawei_ont_auto_find_details_redact_credentials_in_varbinds(): void
    {
        $vendorOid = '1.3.6.1.4.1.2011.2.317';
        $payload = [
            0, 3, 3, '192.168.1.50', 69, 0, 1, 0, 2, 1, '',
            'credential-must-not-appear', 2018529102, 'Z331.1A', 'V3.0.5',
            'SY-GPON-1000R-DONT', '7ca96b62548d', '7ca96b62548d',
            '', 1, '', '??????',
        ];
        $bindings = $this->tlv(0x30,
            $this->varbind('1.3.6.1.2.1.1.3.0', $this->tlv(0x43, "\x01"))
            .$this->varbind('1.3.6.1.6.3.1.1.4.1.0', $this->tlv(0x06, $this->encodeOid($vendorOid)))
            .implode('', array_map(
                fn (string|int $value): string => $this->varbind(
                    $vendorOid,
                    is_int($value) ? $this->integer($value) : $this->tlv(0x04, $value),
                ),
                $payload,
            ))
        );
        $pdu = $this->tlv(0xA7, $this->integer(1).$this->integer(0).$this->integer(0).$bindings);
        $packet = $this->tlv(0x30, $this->integer(1).$this->tlv(0x04, 'community').$pdu);

        $decoded = (new SnmpTrapDecoder)->decode($packet);

        $this->assertSame('[redacted]', $decoded['varbinds'][13]['value']);
        $this->assertStringNotContainsString('credential-must-not-appear', $decoded['message']);
        $this->assertSame(
            'event=ONT_AUTO_FIND_DETAILS; Auto-find ONT details at GPON 0/2/1'
                .'; vendor xPON; hardware Z331.1A; firmware V3.0.5; model SY-GPON-1000R-DONT'
                .'; MAC 7c:a9:6b:62:54:8d',
            $decoded['message'],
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

    public function test_it_resolves_common_huawei_ont_alarm_identity(): void
    {
        $decoder = new SnmpTrapDecoder;
        $identity = $decoder->huaweiOntIdentity(
            '1.3.6.1.4.1.2011.2.317',
            $this->huaweiVarbinds([
                0, 4, 2, '192.168.1.50', 772874247, 2081, 771751961, 27,
                '2027-01-01 20:00:00Z', 0, 2, 8, 7, 'G2425GA',
            ]),
        );

        $this->assertSame(['pon' => '0/2/8', 'ont_id' => 7], $identity);
    }

    public function test_it_resolves_huawei_mac_event_ont_identity(): void
    {
        $decoder = new SnmpTrapDecoder;
        $identity = $decoder->huaweiMacIdentity(
            '1.3.6.1.4.1.2011.2.317',
            $this->huaweiVarbinds([
                0, 4, 2, '183.87.185.142', 1677721601, 40124, 1677721601, 10,
                '2026-12-30 06:12:22Z', 0, 2, 8, 0, 3, 0, '8C90-2DF2-BB2A', 8, 0,
            ]),
        );

        $this->assertSame(['pon' => '0/2/8', 'ont_id' => 0], $identity);
    }

    public function test_it_formats_huawei_recurring_mac_event_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 2, '183.87.185.142', 1677721601, 40123, 1677721601, 10,
            '2026-12-30 06:02:21Z', 0, 2, 8, 0, 3, 0, '8C90-2DF2-BB2A', 8, 0,
        ], 'TureCafeFTTH', '-18.25 dBm');

        $this->assertSame(
            'event=ONT_MAC_EVENT; Recurring MAC event: MAC 8C90:2DF2:BB2A'
                .' at ONT 0 (TureCafeFTTH) on GPON 0/2/8; GEM port 8; trap sequence 40123'
                .'; source 183.87.185.142; ONT RX power: -18.25 dBm',
            $message,
        );
    }

    public function test_it_formats_nokia_online_trap_with_empty_firmware(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 3, '192.168.1.50', 54, 0, 1, -100646144, 13, 0, 0, 1095517004,
            'NOCLEICODEG2425GA', '', 2, -1, 1, 1, '', 2, '', '', '',
        ], 'RamaneWadgaonFTTH');

        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: RamaneWadgaonFTTH (G2425GA) recovered at 0/2/3 ONT-ID 13',
            $message,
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
        $ontOfflineEmptyReasonPayload = [
            0, 3, 3, '192.168.1.50', 697, -100646400, 3, 0, '',
        ];
        $offlineVarbinds = $this->huaweiVarbinds($offlinePayload);
        $ontOfflineVarbinds = $this->huaweiVarbinds($ontOfflinePayload);
        $ontOfflineEmptyReasonVarbinds = $this->huaweiVarbinds($ontOfflineEmptyReasonPayload);

        $offline = $decoder->formatTrapMessage('SNMPv2c', '1.3.6.1.4.1.2011.2.317', $offlineVarbinds, 'SamidhaFTTHUtkarsha');
        $online = $this->formatHuaweiPayload($onlinePayload, 'SamidhaFTTHUtkarsha');
        $ontOffline = $decoder->formatTrapMessage(
            'SNMPv2c',
            '1.3.6.1.4.1.2011.2.317',
            $ontOfflineVarbinds,
            'Customer Description',
        );
        $ontOfflineEmptyReason = $decoder->formatTrapMessage(
            'SNMPv2c',
            '1.3.6.1.4.1.2011.2.317',
            $ontOfflineEmptyReasonVarbinds,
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
        $this->assertSame(
            'event=ONT_OFFLINE; ONT 3 is Offline at GPON 0/2/2',
            $ontOfflineEmptyReason
        );
        $this->assertSame(
            ['pon' => '0/2/2', 'ont_id' => 3, 'status' => 'Offline'],
            $decoder->huaweiRunState('1.3.6.1.4.1.2011.2.317', $ontOfflineEmptyReasonVarbinds),
        );
    }

    public function test_it_formats_and_tracks_huawei_ont_registration_event_675(): void
    {
        $decoder = new SnmpTrapDecoder;
        $payload = [
            0, 3, 3, '192.168.1.50', 675, -100646656, 10, 0, 0,
            2018529102, 'SY-GPON-1000R-DONT', 'V3.0.5', 2, -1, 1, 1, '', 1, '', '', '',
        ];
        $varbinds = $this->huaweiVarbinds($payload);

        $this->assertSame(
            'event=ONT_ONLINE; ONT Online: SY-GPON-1000R-DONT recovered at 0/2/1 ONT-ID 10',
            $decoder->formatTrapMessage('SNMPv2c', '1.3.6.1.4.1.2011.2.317', $varbinds),
        );
        $this->assertSame(
            [
                'pon' => '0/2/1',
                'ont_id' => 10,
                'status' => 'Online',
                'vendor' => 'xPON',
                'model' => 'SY-GPON-1000R-DONT',
                'firmware_version' => 'V3.0.5',
            ],
            $decoder->huaweiRunState('1.3.6.1.4.1.2011.2.317', $varbinds),
        );
    }

    public function test_it_formats_huawei_board_subsystem_state_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 3, '192.168.1.50', 16, 0, 4, 1,
        ]);

        $this->assertSame(
            'event=BOARD_SUBSYSTEM_STATE; Board/subsystem state notification'
                .': event type 16; Frame 0, Slot 4; location 0/4'
                .'; state active/enabled/up; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_formats_huawei_board_subsystem_notice_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 3, '192.168.1.50', 15, 0, 4,
        ]);

        $this->assertSame(
            'event=BOARD_SUBSYSTEM_NOTICE; Board/subsystem notification: event type 15'
                .'; Frame 0, Slot 4; location 0/4; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_formats_huawei_internal_gpon_notice_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 5, '0.0.0.0', 3, 0, 4, 148740, 2, 10, '',
        ]);

        $this->assertSame(
            'event=GPON_INTERNAL_NOTICE; Internal GPON/L2 notice: sub-event 3'
                .'; frame 0, slot 4; value 148740; parameters 2, 10'
                .'; source internal OLT process (0.0.0.0)',
            $message,
        );
    }

    public function test_it_formats_huawei_416_split_pon_uni_link_events(): void
    {
        $linkDown = $this->formatHuaweiPayload([
            0, 4, 3, '192.168.1.50', 416, 0, 2, 2, 0, '????', 1, 2,
        ], 'TureCafeFTTH');
        $linkUp = $this->formatHuaweiPayload([
            0, 4, 3, '192.168.1.50', 416, 0, 2, 2, 0, '????', 1, 1,
        ], 'TureCafeFTTH');

        $this->assertSame(
            'event=UNI_LINK_DOWN; ONT UNI link down: ONT 0 (TureCafeFTTH) LAN 1 (ETH) at GPON 0/2/2',
            $linkDown,
        );
        $this->assertSame(
            'event=UNI_LINK_UP; ONT UNI link up: ONT 0 (TureCafeFTTH) LAN 1 (ETH) at GPON 0/2/2',
            $linkUp,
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

    public function test_it_formats_huawei_system_board_alarm_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 2, '192.168.1.50', 119537670, 40157, 117440544, 10,
            '2026-12-30 17:49:25Z',
        ]);

        $this->assertSame(
            'event=SYSTEM_ALARM; Huawei system/board alarm: object 0x07200006'
                .' (119537670); alarm 0x07000020 (117440544)'
                .'; trap sequence 40157; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_resolves_huawei_major_gpon_alarm_identity(): void
    {
        $decoder = new SnmpTrapDecoder;
        $identity = $decoder->huaweiGponAlarmIdentity(
            '1.3.6.1.4.1.2011.2.317',
            $this->huaweiVarbinds([
                0, 2, 2, '192.168.1.50', 772907009, 14120, 771751937, 27,
                '2027-01-01 18:57:50Z', 0, 2, 2, 1, 1, 0, '--',
            ]),
        );

        $this->assertSame(['pon' => '0/2/2', 'ont_id' => 1], $identity);
    }

    public function test_it_formats_huawei_major_gpon_alarm_raised_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 2, 2, '192.168.1.50', 772907009, 14120, 771751937, 27,
            '2027-01-01 18:57:50Z', 0, 2, 2, 1, 1, 0, '--',
        ], 'officeTplink');

        $this->assertSame(
            'event=GPON_MAJOR_ALARM_RAISED; Major GPON/ONT alarm raised: ONT 1 (officeTplink)'
                .' at GPON 0/2/2 (object 0x2E118001 / 772907009; alarm 0x2E000001 / 771751937)'
                .'; cause flags 1/0/--; trap sequence 14120; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_formats_huawei_gpon_port_alarm_clear_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 5, 2, '192.168.1.50', 772972545, 14149, 771751938, 11,
            '2027-01-01 20:07:49Z', 0, 2, 2, '--',
        ]);

        $this->assertSame(
            'event=GPON_PORT_ALARM_CLEARED; GPON port alarm cleared at 0/2/2'
                .' (object 0x2E128001 / 772972545; alarm 0x2E000002 / 771751938)'
                .'; trap sequence 14149; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_formats_huawei_second_board_alarm_raised_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 2, 2, '192.168.1.50', 186646546, 40353, 184549394, 10,
            '2027-01-01 17:43:21Z', 0, 4, 'H901MPSG_0_4',
        ]);

        $this->assertSame(
            'event=BOARD_HARDWARE_ALARM; Board hardware alarm raised: H901MPSG'
                .' in Frame 0, Slot 4 (object 0x0B200012 / 186646546'
                .'; alarm 0x0B000012 / 184549394); trap sequence 40353'
                .'; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_formats_huawei_board_alarm_raised_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 2, 2, '192.168.1.50', 186646545, 40351, 184549393, 10,
            '2027-01-01 17:43:11Z', 0, 4, 'H901MPSG_0_4',
        ]);

        $this->assertSame(
            'event=BOARD_HARDWARE_ALARM; Board hardware alarm raised: H901MPSG'
                .' in Frame 0, Slot 4 (object 0x0B200011 / 186646545'
                .'; alarm 0x0B000011 / 184549393); trap sequence 40351'
                .'; source 192.168.1.50',
            $message,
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

    public function test_it_formats_huawei_ont_added_by_internal_nms_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '192.168.1.50', 83, '0.0.0.0', 1, -100646656, 10,
            1, '', '????????????????????????????????????', '', 'AvinashRajupoteONU',
            -1, -1, 1, 'DEFAULT-LINE-PROFILE', 'ONU',
        ]);

        $this->assertSame(
            'event=ONT_ADDED; ONT added successfully: ONT 10 (AvinashRajupoteONU) at GPON 0/2/1'
                .'; line profile DEFAULT-LINE-PROFILE; service profile ONU; '
                .'source SNMP/internal OLT process (reported IP 0.0.0.0)',
            $message
        );
        $this->assertStringNotContainsString('????????????????', $message);
    }

    public function test_it_formats_huawei_ont_wan_profile_removal_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '192.168.1.50', 83, '192.168.1.10', 3, -100646656, 10,
            -1, '????????', '????????????????????????????????????', '', '', -1, -1,
            -1, '', '', '', '', '', -1, '', '', '', -1, -1, -1,
        ]);

        $this->assertSame(
            'event=ONT_WAN_PROFILE_REMOVED; ONT WAN configuration removed successfully: '
                .'ONT 10 at GPON 0/2/1; WAN index cleared; NMS 192.168.1.10',
            $message
        );
    }

    public function test_it_formats_huawei_ont_line_profile_applied_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '192.168.1.50', 15, '0.0.0.0', 1, 24, 1, 65535,
            0, 2, 1, 10, 1, 4, 11, -1,
        ]);

        $this->assertSame(
            'event=ONT_LINE_PROFILE_APPLIED; ONT line-profile applied successfully: profile 24'
                .'; ONT 10 at GPON 0/2/1; T-CONT 1; GEM port 4; DBA profile 11; NMS 0.0.0.0',
            $message
        );
    }

    public function test_it_formats_huawei_ont_provisioning_audit_payload(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 4, 3, '192.168.1.50', 672, 1, '0x300d',
        ]);

        $this->assertSame(
            'event=ONT_PROVISIONING_AUDIT; ONT provisioning audit: code 672'
                .'; active; object 0x300d; source 192.168.1.50',
            $message,
        );
    }

    public function test_it_formats_huawei_service_port_deleted_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '192.168.1.50', 423, '0.0.0.0', 258,
        ]);

        $this->assertSame(
            'event=SERVICE_PORT_CONFIG_REMOVED; Service-port 258 deleted successfully via '
                .'SNMP/internal OLT process (reported IP 0.0.0.0)',
            $message,
        );
    }

    public function test_it_formats_huawei_service_port_configuration_audit(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 7, 15, '183.87.185.142', 421, '192.168.1.10', 173, '?@??', 2, 1, -1,
            -1, '', '', -1, -1, 1023, 'SankethJagdambaFtth', '', 1, 8,
        ]);
        $internalChange = $this->formatHuaweiPayload([
            0, 7, 15, '192.168.1.50', 421, '0.0.0.0', 24, '?@??', 1, 1, -1,
            -1, '', '', -1, -1, 1023, 'AvinashRajupoteONU', '', 1, 11,
        ]);

        $this->assertSame(
            'event=SERVICE_PORT_CONFIG_APPLIED; Service-port 173 configuration applied successfully: VLAN 1023'
                .'; description SankethJagdambaFtth; ONT/service index 1; GEM port 8'
                .'; PON identifier raw value ?@?? (not decoded); source NMS 192.168.1.10',
            $message
        );
        $this->assertSame(
            'event=SERVICE_PORT_CONFIG_CHANGE; Service-port 24 configuration event: VLAN 1023'
                .'; description AvinashRajupoteONU; ONT/service index 1; GEM port 11'
                .'; PON identifier raw value ?@?? (not decoded); source SNMP/internal OLT process'
                .' (reported IP 0.0.0.0)',
            $internalChange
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

    public function test_it_formats_huawei_nms_failed_login_with_sequence_and_login_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 239271941, 40127, 234881030, 10,
            '2026-12-30 06:53:08Z', 'NMS', 6, '192.168.1.8', 2, '--',
        ]);

        $this->assertSame(
            "event=LOGIN_FAILED; Failed OLT login for user 'NMS' via NMS/Web Management"
                .'; login IP 192.168.1.8; trap sequence 40127',
            $message,
        );
    }

    public function test_it_formats_huawei_nms_authentication_failure_with_username_and_ip(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 3, 2, '192.168.1.50', 239271941, 22938, 234881030, 10,
            '2026-12-02 03:23:55Z', 'NMS', 6, '151.243.11.230', 2, '--',
        ]);

        $this->assertSame(
            "event=LOGIN_FAILED; Failed OLT login for user 'NMS' via NMS/Web Management"
                .'; login IP 151.243.11.230; trap sequence 22938',
            $message
        );
    }

    public function test_it_formats_huawei_pre_authentication_connection_probe(): void
    {
        $message = $this->formatHuaweiPayload([
            0, 2, 2, '192.168.1.50', 369099013, 40102, 369098765, 10,
            '2026-12-29 23:14:47Z', '64.62.197.92', '--',
        ]);

        $this->assertSame(
            'event=SSH_PROBE; Pre-authentication connection probe from 64.62.197.92'
                .' (username omitted); trap sequence 40102',
            $message,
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

    private function formatHuaweiPayload(
        array $values,
        ?string $ontName = null,
        ?string $ontPower = null,
    ): string
    {
        return (new SnmpTrapDecoder)->formatTrapMessage(
            'SNMPv2c',
            '1.3.6.1.4.1.2011.2.317',
            $this->huaweiVarbinds($values),
            $ontName,
            $ontPower,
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
