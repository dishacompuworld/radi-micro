<?php

namespace App\Services;

use InvalidArgumentException;

class SnmpTrapDecoder
{
    private const SNMP_TRAP_OID = '1.3.6.1.6.3.1.1.4.1.0';
    private const SYS_UPTIME_OID = '1.3.6.1.2.1.1.3.0';
    private const HUAWEI_MA5800_X2_OID = '1.3.6.1.4.1.2011.2.317';

    public function decode(string $packet): array
    {
        $offset = 0;
        [$tag, $message] = $this->readTlv($packet, $offset);
        if ($tag !== 0x30 || $offset !== strlen($packet)) {
            throw new InvalidArgumentException('Malformed SNMP message sequence.');
        }

        $offset = 0;
        [$tag, $versionBytes] = $this->readTlv($message, $offset);
        if ($tag !== 0x02) {
            throw new InvalidArgumentException('SNMP message version is missing.');
        }

        $version = $this->decodeInteger($versionBytes);
        if (! in_array($version, [0, 1], true)) {
            throw new InvalidArgumentException('Only SNMPv1 and SNMPv2c traps are supported.');
        }

        [$tag] = $this->readTlv($message, $offset);
        if ($tag !== 0x04) {
            throw new InvalidArgumentException('SNMP community field is missing.');
        }

        [$pduTag, $pdu] = $this->readTlv($message, $offset);
        if ($offset !== strlen($message)) {
            throw new InvalidArgumentException('Unexpected data after SNMP PDU.');
        }

        if ($version === 0 && $pduTag === 0xA4) {
            return $this->decodeV1Trap($pdu);
        }

        if ($version === 1 && $pduTag === 0xA7) {
            return $this->decodeV2Trap($pdu);
        }

        throw new InvalidArgumentException('SNMP message is not a supported trap PDU.');
    }

    public function formatTrapMessage(
        string $version,
        string $trapOid,
        array $varbinds,
        ?string $ontName = null,
        ?string $ontPower = null,
    ): string
    {
        $name = $this->trapName($trapOid);
        if ($version === 'SNMPv1' && $name === 'SNMPv2c trap') {
            $name = 'SNMPv1 trap';
        }

        return $this->formatMessage($name, $trapOid, $varbinds, $ontName, $ontPower);
    }

    /**
     * @return array{pon: string, ont_id: int}|null
     */
    public function huaweiUniIdentity(string $trapOid, array $varbinds): ?array
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return null;
        }

        $details = array_values(array_filter(
            $varbinds,
            static fn (array $varbind): bool => ! in_array(
                $varbind['oid'] ?? null,
                [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID],
                true,
            ),
        ));
        $detailOids = array_unique(array_column($details, 'oid'));
        if (count($details) < 12 || count($detailOids) !== 1 || reset($detailOids) !== $trapOid) {
            return null;
        }

        return $this->huaweiUniIdentityFromValues(array_column($details, 'value'));
    }

    /**
     * @return array{pon: string, ont_id: int}|null
     */
    public function huaweiMacIdentity(string $trapOid, array $varbinds): ?array
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return null;
        }

        $details = array_values(array_filter(
            $varbinds,
            static fn (array $varbind): bool => ! in_array(
                $varbind['oid'] ?? null,
                [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID],
                true,
            ),
        ));
        $detailOids = array_unique(array_column($details, 'oid'));
        if (count($details) < 18 || count($detailOids) !== 1 || reset($detailOids) !== $trapOid) {
            return null;
        }

        $values = array_column($details, 'value');
        if (
            ($values[0] ?? null) !== 0
            || ($values[1] ?? null) !== 4
            || ($values[2] ?? null) !== 2
            || ($values[10] ?? null) !== 2
            || ! is_int($values[11] ?? null)
            || $values[11] < 0
            || $values[11] > 15
            || ! is_int($values[12] ?? null)
            || $values[12] < 0
            || $values[12] > 254
        ) {
            return null;
        }

        return [
            'pon' => '0/'.$values[10].'/'.$values[11],
            'ont_id' => $values[12],
        ];
    }

    /**
     * @return array{pon: string, ont_id: int}|null
     */
    public function huaweiOntIdentity(string $trapOid, array $varbinds): ?array
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return null;
        }

        $details = array_values(array_filter(
            $varbinds,
            static fn (array $varbind): bool => ! in_array(
                $varbind['oid'] ?? null,
                [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID],
                true,
            ),
        ));
        $detailOids = array_unique(array_column($details, 'oid'));
        if (count($details) < 13 || count($detailOids) !== 1 || reset($detailOids) !== $trapOid) {
            return null;
        }

        $values = array_column($details, 'value');

        if (
            in_array($values[1] ?? null, [3, 4, 5], true)
            && in_array($values[2] ?? null, [2], true)
            && ($values[9] ?? null) === 0
            && is_int($values[10] ?? null)
            && $values[10] >= 0
            && $values[10] <= 15
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
        ) {
            return [
                'pon' => '0/'.$values[10].'/'.$values[11],
                'ont_id' => $values[12],
            ];
        }

        $pon = $this->decodeHuaweiGponIfIndex($values[7] ?? '');
        if (
            in_array($values[1] ?? null, [3, 4], true)
            && in_array($values[2] ?? null, [3], true)
            && $pon !== null
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 254
        ) {
            return [
                'pon' => $pon,
                'ont_id' => $values[8],
            ];
        }

        return null;
    }

    /**
     * @return array{pon: string, ont_id: int}|null
     */
    public function huaweiGponAlarmIdentity(string $trapOid, array $varbinds): ?array
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return null;
        }

        $details = array_values(array_filter(
            $varbinds,
            static fn (array $varbind): bool => ! in_array(
                $varbind['oid'] ?? null,
                [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID],
                true,
            ),
        ));
        $detailOids = array_unique(array_column($details, 'oid'));
        if (count($details) < 13 || count($detailOids) !== 1 || reset($detailOids) !== $trapOid) {
            return null;
        }

        $values = array_column($details, 'value');
        if (
            ($values[0] ?? null) !== 0
            || ($values[1] ?? null) !== 2
            || ($values[2] ?? null) !== 2
            || ($values[4] ?? null) !== 772907009
            || ($values[6] ?? null) !== 771751937
            || ($values[7] ?? null) !== 27
            || ($values[9] ?? null) !== 0
            || ! is_int($values[10] ?? null)
            || $values[10] < 0
            || $values[10] > 15
            || ! is_int($values[11] ?? null)
            || $values[11] < 0
            || $values[11] > 254
            || ! is_int($values[12] ?? null)
            || $values[12] < 0
            || $values[12] > 254
        ) {
            return null;
        }

        return [
            'pon' => '0/'.$values[10].'/'.$values[11],
            'ont_id' => $values[12],
        ];
    }

    /**
     * @return array{pon: string, ont_id: int, status: 'Online'|'Offline', vendor?: string, model?: string, firmware_version?: string, hardware_version?: string, product_type?: string}|null
     */
    public function huaweiRunState(string $trapOid, array $varbinds): ?array
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return null;
        }

        $details = array_values(array_filter(
            $varbinds,
            static fn (array $varbind): bool => ! in_array(
                $varbind['oid'] ?? null,
                [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID],
                true,
            ),
        ));
        $detailOids = array_unique(array_column($details, 'oid'));
        if (count($details) < 9 || count($detailOids) !== 1 || reset($detailOids) !== $trapOid) {
            return null;
        }

        return $this->huaweiRunStateFromValues(array_column($details, 'value'));
    }

    public function isDuplicateVtySessionTrap(string $trapOid, array $varbinds): bool
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return false;
        }

        $details = array_values(array_filter(
            $varbinds,
            static fn (array $varbind): bool => ! in_array(
                $varbind['oid'] ?? null,
                [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID],
                true,
            ),
        ));
        $detailOids = array_unique(array_column($details, 'oid'));
        if (count($details) < 10 || count($detailOids) !== 1 || reset($detailOids) !== $trapOid) {
            return false;
        }

        $values = array_column($details, 'value');

        return ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 3
            && ($values[4] ?? null) === 766
            && is_string($values[5] ?? null)
            && preg_match('/\A[a-z0-9._-]{1,64}\z/i', $values[5]) === 1
            && ($values[6] ?? null) === 3
            && is_string($values[7] ?? null)
            && filter_var($values[7], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && in_array($values[8] ?? null, [0, 1], true)
            && is_int($values[9] ?? null)
            && $values[9] >= 0
            && $values[9] <= 255;
    }

    private function decodeV2Trap(string $pdu): array
    {
        $offset = 0;
        $this->readExpected($pdu, $offset, 0x02);
        $this->readExpected($pdu, $offset, 0x02);
        $this->readExpected($pdu, $offset, 0x02);
        [$tag, $bindings] = $this->readTlv($pdu, $offset);
        if ($tag !== 0x30 || $offset !== strlen($pdu)) {
            throw new InvalidArgumentException('SNMPv2 trap variable bindings are malformed.');
        }

        $varbinds = $this->decodeVarbinds($bindings);
        $trapOid = '';
        foreach ($varbinds as $varbind) {
            if ($varbind['oid'] === self::SNMP_TRAP_OID) {
                $trapOid = (string) $varbind['value'];
                break;
            }
        }
        $varbinds = $this->redactSensitiveHuaweiVarbinds($trapOid, $varbinds);

        return [
            'version' => 'SNMPv2c',
            'trap_oid' => $trapOid,
            'message' => $this->formatMessage($this->trapName($trapOid), $trapOid, $varbinds),
            'varbinds' => $varbinds,
        ];
    }

    private function decodeV1Trap(string $pdu): array
    {
        $offset = 0;
        [$tag, $enterpriseBytes] = $this->readTlv($pdu, $offset);
        if ($tag !== 0x06) {
            throw new InvalidArgumentException('SNMPv1 enterprise OID is missing.');
        }
        $enterpriseOid = $this->decodeOid($enterpriseBytes);

        [$tag, $agentAddress] = $this->readTlv($pdu, $offset);
        if ($tag !== 0x40 || strlen($agentAddress) !== 4) {
            throw new InvalidArgumentException('SNMPv1 agent address is malformed.');
        }

        [$tag, $genericBytes] = $this->readTlv($pdu, $offset);
        if ($tag !== 0x02) {
            throw new InvalidArgumentException('SNMPv1 generic trap type is missing.');
        }
        $genericTrap = $this->decodeInteger($genericBytes);

        [$tag, $specificBytes] = $this->readTlv($pdu, $offset);
        if ($tag !== 0x02) {
            throw new InvalidArgumentException('SNMPv1 specific trap type is missing.');
        }
        $specificTrap = $this->decodeInteger($specificBytes);

        $this->decodeUnsigned($this->readExpected($pdu, $offset, 0x43));
        [$tag, $bindings] = $this->readTlv($pdu, $offset);
        if ($tag !== 0x30 || $offset !== strlen($pdu)) {
            throw new InvalidArgumentException('SNMPv1 trap variable bindings are malformed.');
        }

        $varbinds = $this->decodeVarbinds($bindings);
        $genericNames = [
            0 => 'coldStart',
            1 => 'warmStart',
            2 => 'linkDown',
            3 => 'linkUp',
            4 => 'authenticationFailure',
            5 => 'egpNeighborLoss',
            6 => 'enterpriseSpecific',
        ];
        $trapName = $genericNames[$genericTrap] ?? 'genericTrap'.$genericTrap;
        if ($genericTrap === 6) {
            $trapName .= ' (specific '.$specificTrap.')';
        }

        $trapOid = $genericTrap === 6
            ? $enterpriseOid.'.0.'.$specificTrap
            : ($genericTrap >= 0 && $genericTrap <= 5
                ? '1.3.6.1.6.3.1.1.5.'.($genericTrap + 1)
                : $enterpriseOid);
        $varbinds = $this->redactSensitiveHuaweiVarbinds($trapOid, $varbinds);

        return [
            'version' => 'SNMPv1',
            'trap_oid' => $trapOid,
            'message' => $this->formatMessage($trapName, $trapOid, $varbinds),
            'varbinds' => $varbinds,
            'agent_address' => implode('.', array_values(unpack('C4', $agentAddress))),
        ];
    }

    private function decodeVarbinds(string $sequence): array
    {
        $offset = 0;
        $varbinds = [];

        while ($offset < strlen($sequence)) {
            [$tag, $varbind] = $this->readTlv($sequence, $offset);
            if ($tag !== 0x30) {
                throw new InvalidArgumentException('SNMP variable binding is malformed.');
            }

            $varbindOffset = 0;
            [$oidTag, $oidBytes] = $this->readTlv($varbind, $varbindOffset);
            if ($oidTag !== 0x06) {
                throw new InvalidArgumentException('SNMP variable binding OID is missing.');
            }
            [$valueTag, $valueBytes] = $this->readTlv($varbind, $varbindOffset);
            if ($varbindOffset !== strlen($varbind)) {
                throw new InvalidArgumentException('Unexpected data in SNMP variable binding.');
            }

            $varbinds[] = [
                'oid' => $this->decodeOid($oidBytes),
                'value' => $this->decodeValue($valueTag, $valueBytes),
            ];
        }

        return $varbinds;
    }

    private function decodeValue(int $tag, string $value): string|int
    {
        return match ($tag) {
            0x02 => $this->decodeInteger($value),
            0x04 => substr(preg_replace('/[^\P{C}\t\r\n]/u', '?', $value) ?? '', 0, 2048),
            0x05 => 'NULL',
            0x06 => $this->decodeOid($value),
            0x40 => $this->decodeIpAddress($value),
            0x41, 0x42, 0x43, 0x46 => $this->decodeUnsigned($value),
            default => '0x'.bin2hex(substr($value, 0, 256)),
        };
    }

    private function formatMessage(
        string $name,
        string $trapOid,
        array $varbinds,
        ?string $ontName = null,
        ?string $ontPower = null,
    ): string
    {
        $details = [];
        $parts = [];
        foreach ($varbinds as $varbind) {
            if (in_array($varbind['oid'], [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID], true)) {
                continue;
            }
            $details[] = $varbind;
        }

        $detailOids = array_unique(array_column($details, 'oid'));
        if (
            $trapOid === self::HUAWEI_MA5800_X2_OID
            && count($details) > 1
            && count($detailOids) === 1
            && reset($detailOids) === $trapOid
        ) {
            $knownEvent = $this->formatKnownHuaweiEvent($details, $ontName);
            if ($knownEvent !== null) {
                return $this->appendOntDatabaseDetails($knownEvent, $ontName, $ontPower);
            }
        }

        if (count($details) > 1 && count($detailOids) === 1 && reset($detailOids) === $trapOid) {
            $values = array_map(
                static fn (array $varbind): string => (string) $varbind['value'],
                $details,
            );
            $readable = implode(' ', $values);
            $parts[] = 'event='.$this->classifyHuaweiEvent($readable);

            if (preg_match('/\b([0-9A-F]{16})\b/i', $readable, $snMatch)) {
                $parts[] = 'SN='.$snMatch[1];
            }
            $fsp = null;
            if (preg_match('/Frame(?:ID)?:\s*(\d+),\s*Slot(?:ID)?:\s*(\d+),\s*Port(?:ID)?:\s*(\d+)/i', $readable, $fspMatch)) {
                $fsp = $fspMatch[1].'/'.$fspMatch[2].'/'.$fspMatch[3];
            } else {
                foreach ($details as $varbind) {
                    $fsp = $this->decodeHuaweiGponIfIndex($varbind['value']);
                    if ($fsp !== null) {
                        break;
                    }
                }
            }
            if ($fsp !== null) {
                $parts[] = 'F/S/P='.$fsp;
            }
            if (preg_match('/ONT\s*ID:\s*(\d+)/i', $readable, $ontMatch)) {
                $parts[] = 'ONT ID='.(int) $ontMatch[1];
            }

            $parts[] = 'payload fields: '.implode(', ', array_map(
                fn (int $index, array $varbind): string => ($index + 1).'='.$this->formatHuaweiPayloadValue($varbind['value']),
                array_keys($details),
                $details,
            ));
        } else {
            foreach ($details as $varbind) {
                $parts[] = $varbind['oid'].'='.$varbind['value'];
            }
        }

        $message = $name.($trapOid !== '' ? ' ['.$trapOid.']' : '');

        $rendered = $parts === [] ? $message : $message.'; '.implode('; ', $parts);

        return $this->appendOntDatabaseDetails($rendered, $ontName, $ontPower);
    }

    private function appendOntDatabaseDetails(string $message, ?string $ontName, ?string $ontPower): string
    {
        $name = trim((string) $ontName);
        $power = trim((string) $ontPower);
        $parts = [];

        if ($name !== '' && ! str_contains($message, $name)) {
            $parts[] = 'ONT name: '.$name;
        }
        if ($power !== '' && ! str_contains($message, $power)) {
            $parts[] = 'ONT RX power: '.$power;
        }

        return $parts === [] ? $message : $message.'; '.implode('; ', $parts);
    }

    private function formatKnownHuaweiEvent(array $details, ?string $ontName = null): ?string
    {
        $values = array_column($details, 'value');

        if (
            count($values) >= 18
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 1677721601
            && is_int($values[5] ?? null)
            && ($values[6] ?? null) === 1677721601
            && ($values[7] ?? null) === 10
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && ($values[10] ?? null) === 2
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
            && is_int($values[13] ?? null)
            && $values[13] >= 0
            && is_int($values[14] ?? null)
            && is_string($values[15] ?? null)
            && preg_match('/\A[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}\z/i', $values[15]) === 1
            && is_int($values[16] ?? null)
            && $values[16] >= 0
            && $values[16] <= 4095
        ) {
            $mac = strtoupper(str_replace('-', ':', $values[15]));
            $pon = '0/'.$values[10].'/'.$values[11];
            $nameSuffix = trim((string) $ontName);
            $identity = $nameSuffix === '' ? 'ONT '.$values[12] : 'ONT '.$values[12].' ('.$nameSuffix.')';

            return 'event=ONT_MAC_EVENT; Recurring MAC event: MAC '.$mac
                .' at '.$identity.' on GPON '.$pon
                .'; GEM port '.$values[16]
                .'; trap sequence '.$values[5]
                .'; source '.$values[3];
        }

        $onlineRegistration = $this->huaweiOnlineRegistrationFromValues($values);
        if ($onlineRegistration !== null) {
            $ontName = trim((string) $ontName);
            $identity = $ontName !== ''
                ? $ontName.' ('.$onlineRegistration['model'].')'
                : $onlineRegistration['model'];

            return 'event=ONT_ONLINE; ONT Online: '.$identity.' recovered at '
                .$onlineRegistration['pon'].' ONT-ID '.$onlineRegistration['ont_id'];
        }

        if ($this->isHuaweiOntAutoFindDetailsValues($values)) {
            $pon = $values[7].'/'.$values[8].'/'.$values[9];
            $vendor = $this->decodeHuaweiVendor($values[12]);
            $model = trim((string) preg_replace('/\ANOCLEICODE/i', '', trim($values[15])));
            $identifierValue = trim($values[16]);
            $identifier = '';
            if ($identifierValue !== '') {
                $identifier = preg_match('/\A[0-9a-f]{12}\z/i', $identifierValue) === 1
                    ? '; MAC '.implode(':', str_split(strtolower($identifierValue), 2))
                    : '; LOID '.$identifierValue;
            }

            return 'event=ONT_AUTO_FIND_DETAILS; Auto-find ONT details at GPON '.$pon
                .'; vendor '.$vendor.'; hardware '.$values[13].'; firmware '.$values[14]
                .'; model '.$model.$identifier;
        }

        if ($this->isHuaweiOntAutoFindValues($values)) {
            $pon = $values[9].'/'.$values[10].'/'.$values[11];
            $identifierValue = trim($values[14]);
            $identifier = '';
            if ($identifierValue !== '') {
                $identifier = preg_match('/\A[0-9a-f]{12}\z/i', $identifierValue) === 1
                    ? '; MAC '.implode(':', str_split(strtolower($identifierValue), 2))
                    : '; LOID '.$identifierValue;
            }
            $tag = trim($values[17]);
            $tagSuffix = $tag !== '' && $tag !== '--' ? '; tag '.$tag : '';
            $model = trim((string) preg_replace('/\ANOCLEICODE/i', '', trim($values[16])));

            return 'event=ONT_AUTO_FIND; Unregistered ONT discovered at GPON '.$pon
                .'; SN '.$values[12].$identifier.'; model '.$model.$tagSuffix;
        }

        if (
            count($values) >= 18
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 15
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 15
            && is_string($values[5] ?? null)
            && filter_var($values[5], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && is_int($values[6] ?? null)
            && is_int($values[7] ?? null)
            && $values[7] >= 0
            && is_int($values[10] ?? null)
            && $values[10] >= 0
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 15
            && is_int($values[13] ?? null)
            && $values[13] >= 0
            && $values[13] <= 254
            && is_int($values[14] ?? null)
            && $values[14] >= 0
            && is_int($values[15] ?? null)
            && $values[15] >= 0
            && is_int($values[16] ?? null)
            && $values[16] >= 0
        ) {
            $succeeded = $values[6] === 1;
            $event = $succeeded ? 'ONT_LINE_PROFILE_APPLIED' : 'ONT_LINE_PROFILE_CONFIG_CHANGE';
            $operation = $succeeded ? 'applied successfully' : 'configuration audit';

            return 'event='.$event.'; ONT line-profile '.$operation.': profile '.$values[7]
                .'; ONT '.$values[13].' at GPON '.$values[10].'/'.$values[11].'/'.$values[12]
                .'; T-CONT '.$values[14].'; GEM port '.$values[15].'; DBA profile '.$values[16]
                .'; NMS '.$values[5];
        }

        if (
            count($values) >= 19
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 15
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 83
            && is_string($values[5] ?? null)
            && filter_var($values[5], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && in_array($values[6] ?? null, [1, 2, 3], true)
            && ($pon = $this->decodeHuaweiGponIfIndex($values[7] ?? '')) !== null
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 254
            && is_int($values[9] ?? null)
            && (($values[6] === 3 && $values[9] === -1) || ($values[6] !== 3 && $values[9] >= 0))
            && is_string($values[13] ?? null)
            && is_string($values[17] ?? null)
            && is_string($values[18] ?? null)
        ) {
            $source = $values[5] === '0.0.0.0'
                ? 'source SNMP/internal OLT process (reported IP 0.0.0.0)'
                : 'NMS '.$values[5];

            if ($values[6] === 1) {
                $description = trim($values[13]);
                $identity = 'ONT '.$values[8].($description === '' ? '' : ' ('.$description.')');
                $profiles = [];
                if (trim($values[17]) !== '') {
                    $profiles[] = 'line profile '.trim($values[17]);
                }
                if (trim($values[18]) !== '') {
                    $profiles[] = 'service profile '.trim($values[18]);
                }
                $profileDetails = $profiles === [] ? '' : '; '.implode('; ', $profiles);

                return 'event=ONT_ADDED; ONT added successfully: '.$identity.' at GPON '.$pon
                    .$profileDetails.'; '.$source;
            }

            if ($values[6] === 3) {
                return 'event=ONT_WAN_PROFILE_REMOVED; ONT WAN configuration removed successfully: '
                    .'ONT '.$values[8].' at GPON '.$pon.'; WAN index cleared; '.$source;
            }

            $description = trim($values[13]);
            $identity = 'ONT '.$values[8].($description === '' ? '' : ' ('.$description.')');
            $wanProfile = trim($values[17]);
            $vlanProfile = trim($values[18]);
            $profiles = [];
            if ($wanProfile !== '') {
                $profiles[] = 'WAN profile '.$wanProfile;
            }
            if ($vlanProfile !== '') {
                $profiles[] = 'VLAN profile '.$vlanProfile;
            }
            $profileDetails = $profiles === [] ? '' : '; '.implode('; ', $profiles);

            return 'event=ONT_WAN_PROFILE_APPLIED; ONT WAN configuration applied successfully: '
                .$identity.' at GPON '.$pon.'; WAN '.$values[9].$profileDetails
                .'; '.$source;
        }

        if (
            count($values) >= 7
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 3
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 672
            && is_int($values[5] ?? null)
            && is_string($values[6] ?? null)
        ) {
            $state = $values[5] === 1 ? 'active' : 'state '.$values[5];

            return 'event=ONT_PROVISIONING_AUDIT; ONT provisioning audit: code 672'
                .'; '.$state.'; object '.$values[6]
                .'; source '.$values[3];
        }

        if (
            count($values) >= 7
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 15
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 423
            && is_string($values[5] ?? null)
            && filter_var($values[5], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && is_int($values[6] ?? null)
            && $values[6] > 0
        ) {
            $source = $values[5] === '0.0.0.0'
                ? 'SNMP/internal OLT process (reported IP 0.0.0.0)'
                : 'NMS '.$values[5];

            return 'event=SERVICE_PORT_CONFIG_REMOVED; Service-port '.$values[6]
                .' deleted successfully via '.$source;
        }

        if (
            count($values) >= 21
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 15
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 421
            && is_string($values[5] ?? null)
            && filter_var($values[5], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && is_int($values[6] ?? null)
            && $values[6] > 0
            && is_string($values[7] ?? null)
            && is_int($values[16] ?? null)
            && $values[16] >= 1
            && $values[16] <= 4094
            && is_string($values[17] ?? null)
            && is_int($values[19] ?? null)
            && $values[19] >= 0
            && is_int($values[20] ?? null)
            && $values[20] >= 0
        ) {
            $description = trim($values[17]);
            $descriptionText = $description === '' ? '' : '; description '.$description;
            $succeeded = $values[8] === 2;
            $event = $succeeded ? 'SERVICE_PORT_CONFIG_APPLIED' : 'SERVICE_PORT_CONFIG_CHANGE';
            $operation = $succeeded ? 'configuration applied successfully' : 'configuration event';
            $source = $values[5] === '0.0.0.0'
                ? 'SNMP/internal OLT process (reported IP 0.0.0.0)'
                : 'NMS '.$values[5];

            return 'event='.$event.'; Service-port '.$values[6]
                .' '.$operation.': VLAN '.$values[16].$descriptionText
                .'; ONT/service index '.$values[19].'; GEM port '.$values[20]
                .'; PON identifier raw value '.$values[7].' (not decoded); source '.$source;
        }

        if (
            count($values) >= 16
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 2
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 772907009
            && is_int($values[5] ?? null)
            && ($values[6] ?? null) === 771751937
            && ($values[7] ?? null) === 27
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && is_int($values[10] ?? null)
            && $values[10] >= 0
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && is_int($values[12] ?? null)
            && $values[12] >= 0
        ) {
            $pon = $values[9].'/'.$values[10].'/'.$values[11];
            $ontName = trim((string) $ontName);
            $identity = $ontName === ''
                ? 'ONT '.$values[12]
                : 'ONT '.$values[12].' ('.$ontName.')';

            return 'event=GPON_MAJOR_ALARM_RAISED; Major GPON/ONT alarm raised: '.$identity
                .' at GPON '.$pon
                .' (object 0x2E118001 / 772907009; alarm 0x2E000001 / 771751937)'
                .'; cause flags '.$values[13].'/'.$values[14].'/'.$values[15]
                .'; trap sequence '.$values[5].'; source '.$values[3];
        }

        if (
            count($values) >= 13
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 5
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 772972545
            && is_int($values[5] ?? null)
            && ($values[6] ?? null) === 771751938
            && ($values[7] ?? null) === 11
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && is_int($values[10] ?? null)
            && $values[10] >= 0
            && is_int($values[11] ?? null)
            && $values[11] >= 0
        ) {
            $pon = $values[9].'/'.$values[10].'/'.$values[11];

            return 'event=GPON_PORT_ALARM_CLEARED; GPON port alarm cleared at '.$pon
                .' (object 0x2E128001 / 772972545; alarm 0x2E000002 / 771751938)'
                .'; trap sequence '.$values[5].'; source '.$values[3];
        }

        if (
            count($values) >= 15
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 809697282
            && ($values[6] ?? null) === 805306382
            && is_int($values[7] ?? null)
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_int($values[9] ?? null)
            && is_int($values[10] ?? null)
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && is_int($values[12] ?? null)
            && is_string($values[13] ?? null)
            && filter_var($values[13], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && is_string($values[14] ?? null)
            && preg_match(
                '/\A(?<model>[A-Za-z0-9-]+)_'.preg_quote((string) $values[9], '/')
                    .'_'.preg_quote((string) $values[10], '/').'\z/',
                $values[14],
                $boardMatch,
            ) === 1
        ) {
            return 'event=ETHERNET_UPLINK_WARNING; Ethernet/uplink warning at Frame '.$values[9]
                .', Slot '.$values[10].', Port '.$values[11].' (sub-event '.$values[12]
                .'; peer IP '.$values[13].'; board '.$boardMatch['model'].')';
        }

        if (
            count($values) >= 12
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 2
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && in_array($values[4] ?? null, [186646545, 186646546], true)
            && is_int($values[5] ?? null)
            && in_array($values[6] ?? null, [184549393, 184549394], true)
            && ($values[7] ?? null) === 10
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_int($values[9] ?? null)
            && is_int($values[10] ?? null)
            && is_string($values[11] ?? null)
            && preg_match(
                '/\A(?<model>[A-Za-z0-9-]+)_'.preg_quote((string) $values[9], '/')
                    .'_'.preg_quote((string) $values[10], '/').'\z/',
                $values[11],
                $boardMatch,
            ) === 1
        ) {
            $objectHex = $values[4] === 186646545 ? '0x0B200011' : '0x0B200012';
            $alarmHex = $values[6] === 184549393 ? '0x0B000011' : '0x0B000012';

            return 'event=BOARD_HARDWARE_ALARM; Board hardware alarm raised: '
                .$boardMatch['model'].' in Frame '.$values[9].', Slot '.$values[10]
                .' (object '.$objectHex.' / '.$values[4]
                .'; alarm '.$alarmHex.' / '.$values[6].')'
                .'; trap sequence '.$values[5].'; source '.$values[3];
        }

        $boardModelIndex = is_string($values[14] ?? null) ? 14 : 15;
        $boardAlarmType = [$values[4] ?? null, $values[6] ?? null];
        if (
            count($values) >= 15
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 2
            && ($values[2] ?? null) === 2
            && in_array($boardAlarmType, [[186687498, 184549386], [186687500, 184549447]], true)
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_int($values[9] ?? null)
            && $values[9] >= 0
            && is_int($values[10] ?? null)
            && $values[10] >= 0
            && is_int($values[11] ?? null)
            && $values[11] === -1
            && is_int($values[12] ?? null)
            && is_int($values[13] ?? null)
            && ($boardModelIndex === 14 || (is_int($values[14] ?? null) && count($values) >= 16))
            && is_string($values[$boardModelIndex] ?? null)
            && preg_match(
                '/\A(?<model>[A-Za-z0-9-]+)_'.preg_quote((string) $values[9], '/')
                    .'_'.preg_quote((string) $values[10], '/').'\z/',
                $values[$boardModelIndex],
                $boardMatch,
            ) === 1
        ) {
            $state = $values[13] === 1 ? 'active' : 'state '.$values[13];
            $diagnostic = $boardModelIndex === 15 ? '; diagnostic '.$values[14] : '';

            return 'event=BOARD_HARDWARE_ALARM; Board hardware alarm: '.$boardMatch['model']
                .' in Frame '.$values[9].', Slot '.$values[10].' (cause '.$values[12]
                .$diagnostic.', '.$state.')';
        }

        if (
            count($values) >= 14
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 5
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[6] ?? null) === 771751952
            && in_array($values[7] ?? null, [11, 27, 28], true)
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && ($values[10] ?? null) === 2
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
            && is_string($values[13] ?? null)
        ) {
            $description = $values[13];
            if (preg_match('/\A([^?]+)\?alarm-policy(?:_.*)?\z/i', $description, $descriptionMatch)) {
                $description = trim($descriptionMatch[1]);
            }
            $identity = 'ONT '.$values[12];
            if ($description !== '') {
                $identity .= ' ('.$description.')';
            }
            $pon = '0/'.$values[10].'/'.$values[11];

            if (in_array($values[7], [11, 28], true)) {
                return 'event=OPTICAL_LOW_CLEARED; Optical signal level recovered: '.$identity
                    .' at GPON '.$pon;
            }

            return 'event=OPTICAL_LOW; Optical signal degradation: '.$identity
                .' at GPON '.$pon.' (alarm active)';
        }

        if (
            count($values) >= 14
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 2
            && ($values[6] ?? null) === 771751951
            && in_array($values[7] ?? null, [11, 27, 28], true)
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && ($values[10] ?? null) === 2
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
            && is_string($values[13] ?? null)
        ) {
            $description = $values[13];
            if (preg_match('/\A([^?]+)\?alarm-policy(?:_.*)?\z/i', $description, $descriptionMatch)) {
                $description = trim($descriptionMatch[1]);
            }
            $identity = 'ONT '.$values[12];
            if ($description !== '') {
                $identity .= ' ('.$description.')';
            }
            $pon = '0/'.$values[10].'/'.$values[11];

            if (in_array($values[7], [11, 28], true)) {
                return 'event=SIGNAL_DEGRADE_CLEARED; ONT signal degradation cleared: '.$identity
                    .' at GPON '.$pon;
            }

            return 'event=SIGNAL_DEGRADE; ONT signal degradation: '.$identity
                .' at GPON '.$pon.' (alarm active)';
        }

        if (
            count($values) >= 15
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 2
            && ($values[6] ?? null) === 771751961
            && in_array($values[7] ?? null, [11, 27, 28], true)
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && ($values[10] ?? null) === 2
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
            && is_string($values[13] ?? null)
            && $values[13] !== ''
            && is_string($values[14] ?? null)
        ) {
            $model = trim((string) preg_replace('/\ANOCLEICODE/i', '', trim($values[13])));
            $description = $values[14];
            if (preg_match('/\A([^?]+)\?alarm-policy(?:_.*)?\z/i', $description, $descriptionMatch)) {
                $description = trim($descriptionMatch[1]);
            }
            $identity = 'ONT '.$values[12];
            if ($description !== '') {
                $identity .= ' ('.$description.')';
            }
            $pon = '0/'.$values[10].'/'.$values[11];
            $modelSuffix = $model === '' ? '' : ' model '.$model;

            if (in_array($values[7], [11, 28], true)) {
                return 'event=OPTICAL_LOW_CLEARED; Low Rx optical power alarm cleared: '.$identity
                    .$modelSuffix.' at GPON '.$pon;
            }

            return 'event=OPTICAL_LOW; Low Rx optical power: '.$identity
                .$modelSuffix.' at GPON '.$pon.' (alarm active)';
        }

        if (
            count($values) >= 15
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && in_array($values[6] ?? null, [771751969, 771751970], true)
            && is_int($values[7] ?? null)
            && in_array($values[7] ?? null, [11, 27, 28], true)
            && $this->isHuaweiTimestamp($values[8])
            && is_int($values[9] ?? null)
            && ($values[9] ?? null) === 0
            && in_array($values[10] ?? null, [2, 3], true)
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
            && is_string($values[13] ?? null)
            && $values[13] !== ''
            && is_string($values[14] ?? null)
        ) {
            $alarmCode = $values[6];
            $alarmStatus = $values[7];
            $fsp = '0/'.$values[10].'/'.$values[11];
            $ontId = $values[12];
            $model = $values[13];
            $description = $values[14];
            if (preg_match('/\A([^?]+)\?alarm-policy(?:_.*)?\z/i', $description, $descriptionMatch)) {
                $description = trim($descriptionMatch[1]);
            }
            $subscriber = $ontName !== null && trim($ontName) !== '' ? trim($ontName) : $description;
            $identity = 'ONT '.$ontId.' ('.$subscriber.')';

            if (in_array($alarmStatus, [11, 28], true)) {
                if ($alarmCode === 771751969) {
                    return 'event=DYING_GASP_CLEARED; Dying Gasp recovered: '.$identity
                        .' model '.$model.' at '.$fsp;
                }

                return 'event=LOS_CLEARED; LOS/LOB recovered: '.$identity
                    .' model '.$model.' at '.$fsp;
            }

            if ($alarmCode === 771751969) {
                return 'event=DYING_GASP; Dying Gasp: '.$identity
                    .' model '.$model.' at '.$fsp.' (alarm active)';
            }

            return 'event=ONT_LOSI; LOS/LOB: '.$identity
                .' model '.$model.' at '.$fsp.' (alarm active)';
        }

        if (
            count($values) >= 15
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 5
            && ($values[2] ?? null) === 2
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && ($values[9] ?? null) === 0
            && ($values[10] ?? null) === 2
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_int($values[12] ?? null)
            && $values[12] >= 0
            && $values[12] <= 254
            && is_string($values[13] ?? null)
            && $values[13] !== ''
            && is_string($values[14] ?? null)
            && preg_match('/\A([^?]+)\?alarm-policy(?:_.*)?\z/i', $values[14], $subscriberMatch)
        ) {
            $subscriber = trim($subscriberMatch[1]);
            if ($subscriber !== '') {
                return 'event=ONT_OFFLINE; ONT Offline: '.$subscriber.' ('.$values[13].') at '
                    .$values[9].'/'.$values[10].'/'.$values[11].' ONT-ID '.$values[12];
            }
        }

        $hardwareDetails = $this->huaweiOnlineHardwareDetailsFromValues($values);
        $fsp = $this->decodeHuaweiGponIfIndex($values[7] ?? '');
        if (
            $hardwareDetails !== null
            && $fsp !== null
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 254
        ) {
            $ontName = trim((string) $ontName);
            $identity = $ontName === ''
                ? $hardwareDetails['model']
                : $ontName.' ('.$hardwareDetails['model'].')';

            return 'event=ONT_ONLINE; ONT Online: '.$identity.' recovered at '.$fsp.' ONT-ID '.$values[8];
        }

        $runState = $this->huaweiRunStateFromValues($values);
        if ($runState !== null) {
            $name = trim((string) $ontName);
            $nameSuffix = $name === '' ? '' : ' ('.$name.')';
            $event = $runState['status'] === 'Online' ? 'ONT_ONLINE' : 'ONT_OFFLINE';

            return 'event='.$event.'; ONT '.$runState['ont_id'].$nameSuffix.' is '.$runState['status']
                .' at GPON '.$runState['pon'];
        }

        $uniIdentity = $this->huaweiUniIdentityFromValues($values);
        if ($uniIdentity !== null) {
            $ontName = trim((string) $ontName);
            $ontNameSuffix = $ontName === '' ? '' : ' ('.$ontName.')';
            $isUp = $values[11] === 1;
            $event = $isUp ? 'UNI_LINK_UP' : 'UNI_LINK_DOWN';
            $state = $isUp ? 'up' : 'down';

            return 'event='.$event.'; ONT UNI link '.$state.': ONT '.$uniIdentity['ont_id'].$ontNameSuffix
                .' LAN '.$values[10].' (ETH) at GPON '.$uniIdentity['pon'];
        }

        if (
            count($values) >= 12
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 3
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 416
            && is_int($values[5] ?? null)
            && is_int($values[6] ?? null)
            && is_int($values[7] ?? null)
            && $values[7] >= 0
            && $values[7] <= 15
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 254
            && is_int($values[10] ?? null)
            && $values[10] >= 1
            && in_array($values[11] ?? null, [1, 2], true)
        ) {
            $isUp = $values[11] === 1;
            $event = $isUp ? 'UNI_LINK_UP' : 'UNI_LINK_DOWN';
            $pon = $values[5].'/'.$values[6].'/'.$values[7];
            $ontName = trim((string) $ontName);
            $ontNameSuffix = $ontName === '' ? '' : ' ('.$ontName.')';

            return 'event='.$event.'; ONT UNI link '.($isUp ? 'up' : 'down')
                .': ONT '.$values[8].$ontNameSuffix
                .' LAN '.$values[10].' (ETH) at GPON '.$pon;
        }

        if (
            count($values) >= 11
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 5
            && ($values[3] ?? null) === '0.0.0.0'
            && is_int($values[4] ?? null)
            && is_int($values[5] ?? null)
            && is_int($values[6] ?? null)
            && is_int($values[7] ?? null)
            && is_int($values[8] ?? null)
            && is_int($values[9] ?? null)
            && is_string($values[10] ?? null)
        ) {
            $parameters = $values[8].', '.$values[9];

            return 'event=GPON_INTERNAL_NOTICE; Internal GPON/L2 notice: sub-event '
                .$values[4].'; frame '.$values[5].', slot '.$values[6]
                .'; value '.$values[7].'; parameters '.$parameters
                .'; source internal OLT process (0.0.0.0)';
        }

        if (
            count($values) >= 7
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 3
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 15
            && is_int($values[5] ?? null)
            && is_int($values[6] ?? null)
        ) {
            $pon = $values[5].'/'.$values[6];

            return 'event=BOARD_SUBSYSTEM_NOTICE; Board/subsystem notification: event type 15'
                .'; Frame '.$values[5].', Slot '.$values[6]
                .'; location '.$pon.'; source '.$values[3];
        }

        if (
            count($values) >= 8
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 3
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 16
            && is_int($values[5] ?? null)
            && is_int($values[6] ?? null)
            && is_int($values[7] ?? null)
        ) {
            $state = match ($values[7]) {
                1 => 'active/enabled/up',
                0 => 'inactive/disabled/down',
                default => 'state '.$values[7],
            };

            return 'event=BOARD_SUBSYSTEM_STATE; Board/subsystem state notification'
                .': event type 16; Frame '.$values[5].', Slot '.$values[6]
                .'; location '.$values[5].'/'.$values[6].'; state '.$state
                .'; source '.$values[3];
        }

        if (
            count($values) >= 9
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 119537670
            && is_int($values[5] ?? null)
            && ($values[6] ?? null) === 117440544
            && ($values[7] ?? null) === 10
        ) {
            return 'event=SYSTEM_ALARM; Huawei system/board alarm: object 0x07200006'
                .' (119537670); alarm 0x07000020 (117440544)'
                .'; trap sequence '.$values[5].'; source '.$values[3];
        }

        if (
            count($values) >= 13
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 239271941
            && ($values[6] ?? null) === 234881030
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_string($values[9] ?? null)
            && preg_match('/\A[a-z0-9._-]{1,64}\z/i', $values[9])
            && in_array($values[10] ?? null, [3, 6], true)
            && is_string($values[11] ?? null)
            && filter_var($values[11], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && in_array($values[12] ?? null, [1, 2], true)
        ) {
            $channel = match ($values[10]) {
                3 => ' via SSH/VTY CLI',
                6 => ' via NMS/Web Management',
            };
            if ($values[12] === 1) {
                return 'event=LOGIN_SUCCESS; Successful OLT login for user '
                    ."'".$values[9]."'".$channel.' from '.$values[11];
            }

            $ipLabel = $values[10] === 6
                ? '; login IP '.$values[11]
                : ' from '.$values[11];

            $details = $values[10] === 6
                ? '; trap sequence '.$values[5]
                : '';

            return 'event=LOGIN_FAILED; Failed OLT login for user '
                ."'".$values[9]."'".($values[10] === 6 ? $channel : '').$ipLabel.$details;
        }

        if (
            count($values) >= 13
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_string($values[9] ?? null)
            && preg_match('/\A[a-z0-9._-]{1,64}\z/i', $values[9])
            && ($values[10] ?? null) === 3
            && is_int($values[11] ?? null)
            && in_array($values[12] ?? null, [0, 1, 2], true)
        ) {
            $sourceIp = $this->decodeHuaweiIpv4($values[11]);
            $sourceDescription = $sourceIp !== null ? ' from '.$sourceIp : ' (source IP unavailable)';

            if ($values[12] === 0) {
                return 'event=LOGOUT; OLT user '."'".$values[9]."' logged out".$sourceDescription;
            }

            $event = $values[12] === 1 ? 'LOGIN_SUCCESS' : 'LOGIN_FAILED';
            $description = $values[12] === 1 ? 'Successful' : 'Failed';

            return 'event='.$event.'; '.$description." OLT login for user '".$values[9]."'".$sourceDescription;
        }

        if (
            count($values) >= 11
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 2
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 369099013
            && is_int($values[5] ?? null)
            && ($values[6] ?? null) === 369098765
            && ($values[7] ?? null) === 10
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_string($values[9] ?? null)
            && filter_var($values[9], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[10] ?? null) === '--'
        ) {
            return 'event=SSH_PROBE; Pre-authentication connection probe from '.$values[9]
                .' (username omitted); trap sequence '.$values[5];
        }

        if (
            count($values) >= 12
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 2
            && ($values[4] ?? null) === 239271942
            && ($values[6] ?? null) === 234881032
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_string($values[9] ?? null)
            && (
                $values[9] === '--'
                || preg_match('/\A[a-z0-9._-]{1,64}\z/i', $values[9]) === 1
            )
            && is_string($values[10] ?? null)
            && filter_var($values[10], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && in_array($values[11] ?? null, [1, 2], true)
        ) {
            $protocol = $values[11] === 2 ? 'SSH' : 'Telnet';
            if ($values[9] !== '--') {
                return 'event=SSH_PROBE; '.$protocol.' session aborted for user '
                    ."'".$values[9]."' (reported source IP ".$values[10].')';
            }

            return 'event=SSH_PROBE; '.$protocol.' pre-auth connection disconnected from '.$values[10];
        }

        if (
            count($values) >= 9
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 3
            && ($values[4] ?? null) === 766
            && is_string($values[5] ?? null)
            && preg_match('/\A[a-z0-9._-]{1,64}\z/i', $values[5])
            && ($values[6] ?? null) === 3
            && is_string($values[7] ?? null)
            && filter_var($values[7], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[8] ?? null) === 1
            && ($values[9] ?? null) === 0
        ) {
            return 'event=SSH_SESSION_OPEN; VTY/SSH terminal session opened for user '
                ."'".$values[5]."' from ".$values[7];
        }

        if (
            count($values) >= 7
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 3
            && in_array($values[4] ?? null, [133, 134], true)
            && is_int($values[5] ?? null)
            && is_int($values[6] ?? null)
        ) {
            $started = $values[4] === 133;
            $event = $started ? 'CONFIG_SAVE_STARTED' : 'CONFIG_SAVE_COMPLETED';
            $description = $started ? 'started' : 'completed';

            return 'event='.$event.'; Configuration file save '.$description.' on Frame '
                .$values[5].', Slot '.$values[6];
        }

        if (
            count($values) >= 5
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 7
            && ($values[2] ?? null) === 3
            && in_array($values[4] ?? null, [18, 34, 51], true)
        ) {
            return 'event=SYSTEM_STATE_CHANGE; Routine internal VRP configuration/SNMP state notification (code '
                .$values[4].')';
        }

        return null;
    }

    private function isHuaweiOntAutoFindValues(array $values): bool
    {
        return count($values) >= 18
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 2
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[6] ?? null) === 771752089
            && ($values[7] ?? null) === 10
            && $this->isHuaweiTimestamp($values[8] ?? null)
            && is_int($values[9] ?? null)
            && $values[9] >= 0
            && is_int($values[10] ?? null)
            && $values[10] >= 0
            && $values[10] <= 15
            && is_int($values[11] ?? null)
            && $values[11] >= 0
            && $values[11] <= 15
            && is_string($values[12] ?? null)
            && preg_match('/\A[0-9a-f]{16}\z/i', $values[12]) === 1
            && is_string($values[14] ?? null)
            && is_string($values[15] ?? null)
            && is_string($values[16] ?? null)
            && $values[16] !== ''
            && is_string($values[17] ?? null);
    }

    private function isHuaweiOntAutoFindDetailsValues(array $values): bool
    {
        return count($values) >= 18
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 3
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 69
            && ($values[5] ?? null) === 0
            && ($values[6] ?? null) === 1
            && is_int($values[7] ?? null)
            && $values[7] >= 0
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 15
            && is_int($values[9] ?? null)
            && $values[9] >= 0
            && $values[9] <= 15
            && is_string($values[10] ?? null)
            && is_string($values[11] ?? null)
            && is_int($values[12] ?? null)
            && $this->decodeHuaweiVendor($values[12]) !== null
            && is_string($values[13] ?? null)
            && is_string($values[14] ?? null)
            && is_string($values[15] ?? null)
            && $values[15] !== ''
            && is_string($values[16] ?? null)
            && is_string($values[17] ?? null);
    }

    private function redactSensitiveHuaweiVarbinds(string $trapOid, array $varbinds): array
    {
        if ($trapOid !== self::HUAWEI_MA5800_X2_OID) {
            return $varbinds;
        }

        $detailIndexes = [];
        $values = [];
        foreach ($varbinds as $index => $varbind) {
            if (in_array($varbind['oid'] ?? null, [self::SYS_UPTIME_OID, self::SNMP_TRAP_OID], true)) {
                continue;
            }
            $detailIndexes[] = $index;
            $values[] = $varbind['value'] ?? null;
        }

        if (
            count($values) >= 14
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 2
            && ($values[6] ?? null) === 771752089
        ) {
            $varbinds[$detailIndexes[13]]['value'] = '[redacted]';
        }
        if (
            count($values) >= 12
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 3
            && ($values[4] ?? null) === 69
        ) {
            $varbinds[$detailIndexes[11]]['value'] = '[redacted]';
        }

        return $varbinds;
    }

    /**
     * @return array{pon: string, ont_id: int}|null
     */
    private function huaweiUniIdentityFromValues(array $values): ?array
    {
        if (
            count($values) >= 12
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 4
            && ($values[2] ?? null) === 3
            && ($values[4] ?? null) === 416
            && is_int($values[5] ?? null)
            && is_int($values[6] ?? null)
            && is_int($values[7] ?? null)
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 254
        ) {
            return [
                'pon' => $values[5].'/'.$values[6].'/'.$values[7],
                'ont_id' => $values[8],
            ];
        }

        $pon = $this->decodeHuaweiGponIfIndex($values[7] ?? '');
        if (
            count($values) < 12
            || ($values[0] ?? null) !== 0
            || ($values[1] ?? null) !== 4
            || ($values[2] ?? null) !== 3
            || ($values[4] ?? null) !== 400
            || ($values[5] ?? null) !== 0
            || ($values[6] ?? null) !== 2
            || $pon === null
            || ! is_int($values[8] ?? null)
            || $values[8] < 0
            || $values[8] > 254
            || ($values[9] ?? null) !== 47
            || ! is_int($values[10] ?? null)
            || $values[10] < 1
            || $values[10] > 254
            || ! in_array($values[11] ?? null, [1, 2], true)
        ) {
            return null;
        }

        return [
            'pon' => $pon,
            'ont_id' => $values[8],
        ];
    }

    /**
     * @return array{pon: string, ont_id: int, status: 'Online'|'Offline', vendor?: string, model?: string, firmware_version?: string, hardware_version?: string, product_type?: string}|null
     */
    private function huaweiRunStateFromValues(array $values): ?array
    {
        $offlinePon = $this->decodeHuaweiGponIfIndex($values[5] ?? '');
        if (
            count($values) >= 9
            && ($values[0] ?? null) === 0
            && ($values[1] ?? null) === 3
            && ($values[2] ?? null) === 3
            && is_string($values[3] ?? null)
            && filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && ($values[4] ?? null) === 697
            && $offlinePon !== null
            && is_int($values[6] ?? null)
            && $values[6] >= 0
            && $values[6] <= 254
            && ($values[7] ?? null) === 0
            && in_array($values[8] ?? null, [0, '0', ''], true)
        ) {
            return [
                'pon' => $offlinePon,
                'ont_id' => $values[6],
                'status' => 'Offline',
            ];
        }

        $onlineRegistration = $this->huaweiOnlineRegistrationFromValues($values);
        if ($onlineRegistration !== null) {
            return $onlineRegistration;
        }

        $pon = $this->decodeHuaweiGponIfIndex($values[7] ?? '');
        $hardwareDetails = $this->huaweiOnlineHardwareDetailsFromValues($values);
        if (
            $hardwareDetails !== null
            && $pon !== null
            && is_int($values[8] ?? null)
            && $values[8] >= 0
            && $values[8] <= 254
        ) {
            return array_merge([
                'pon' => $pon,
                'ont_id' => $values[8],
                'status' => 'Online',
            ], $hardwareDetails);
        }

        if (
            count($values) < 10
            || ($values[0] ?? null) !== 0
            || ($values[1] ?? null) !== 4
            || ($values[2] ?? null) !== 3
            || ($values[4] ?? null) !== 355
            || ($values[5] ?? null) !== 0
            || ($values[6] ?? null) !== 2
            || $pon === null
            || ! is_int($values[8] ?? null)
            || $values[8] < 0
            || $values[8] > 254
            || ! in_array($values[9] ?? null, [1, 2], true)
        ) {
            return null;
        }

        return [
            'pon' => $pon,
            'ont_id' => $values[8],
            'status' => $values[9] === 1 ? 'Online' : 'Offline',
        ];
    }

    /**
     * @return array{pon: string, ont_id: int, status: 'Online', vendor: string, model: string, firmware_version: string}|null
     */
    private function huaweiOnlineRegistrationFromValues(array $values): ?array
    {
        if (
            count($values) < 12
            || ($values[0] ?? null) !== 0
            || ($values[1] ?? null) !== 3
            || ($values[2] ?? null) !== 3
            || ! is_string($values[3] ?? null)
            || filter_var($values[3], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            || ($values[4] ?? null) !== 675
            || ! is_int($values[5] ?? null)
            || ($pon = $this->decodeHuaweiGponIfIndex($values[5])) === null
            || ! is_int($values[6] ?? null)
            || $values[6] < 0
            || $values[6] > 254
            || ($values[7] ?? null) !== 0
            || ($values[8] ?? null) !== 0
            || ! is_int($values[9] ?? null)
            || ($vendor = $this->decodeHuaweiVendor($values[9])) === null
            || ! is_string($values[10] ?? null)
            || trim($values[10]) === ''
            || ! is_string($values[11] ?? null)
            || trim($values[11]) === ''
        ) {
            return null;
        }

        return [
            'pon' => $pon,
            'ont_id' => $values[6],
            'status' => 'Online',
            'vendor' => $vendor,
            'model' => trim($values[10]),
            'firmware_version' => trim($values[11]),
        ];
    }

    /**
     * @return array{vendor: string, model: string, firmware_version: string, hardware_version?: string, product_type?: string}|null
     */
    private function huaweiOnlineHardwareDetailsFromValues(array $values): ?array
    {
        if (
            count($values) < 14
            || ($values[0] ?? null) !== 0
            || ($values[1] ?? null) !== 3
            || ($values[2] ?? null) !== 3
            || ($values[4] ?? null) !== 54
            || ! is_int($values[11] ?? null)
            || ! is_string($values[12] ?? null)
            || ! is_string($values[13] ?? null)
        ) {
            return null;
        }

        $vendor = $this->decodeHuaweiVendor($values[11]);
        $model = trim($values[12]);
        if ($vendor === 'ALCL') {
            $model = trim((string) preg_replace('/\ANOCLEICODE/i', '', $model));
        }
        $firmwareVersion = trim($values[13]);
        if ($vendor === null || $model === '') {
            return null;
        }

        $hardwareDetails = [
            'vendor' => $vendor,
            'model' => $model,
            'firmware_version' => $firmwareVersion,
        ];
        foreach ([18 => 'hardware_version', 22 => 'product_type'] as $index => $field) {
            $value = trim((string) ($values[$index] ?? ''));
            if ($value !== '') {
                $hardwareDetails[$field] = $value;
            }
        }

        return $hardwareDetails;
    }

    private function decodeHuaweiVendor(int $value): ?string
    {
        if ($value === 2011) {
            return 'Huawei';
        }

        $vendor = pack('N', $value & 0xFFFFFFFF);

        return preg_match('/\A[A-Z0-9]{4}\z/i', $vendor) === 1 ? $vendor : null;
    }

    private function decodeHuaweiIpv4(int $value): ?string
    {
        if ($value < 0 || $value > 0xFFFFFFFF) {
            return null;
        }

        $octets = unpack('C4', pack('N', $value));

        return $octets === false ? null : implode('.', array_values($octets));
    }

    private function isHuaweiTimestamp(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}Z?\z/', $value) === 1;
    }

    private function trapName(string $trapOid): string
    {
        if ($trapOid === self::HUAWEI_MA5800_X2_OID) {
            return 'Huawei MA5800-X2';
        }

        return [
            '1.3.6.1.6.3.1.1.5.1' => 'coldStart',
            '1.3.6.1.6.3.1.1.5.2' => 'warmStart',
            '1.3.6.1.6.3.1.1.5.3' => 'linkDown',
            '1.3.6.1.6.3.1.1.5.4' => 'linkUp',
            '1.3.6.1.6.3.1.1.5.5' => 'authenticationFailure',
            '1.3.6.1.6.3.1.1.5.6' => 'egpNeighborLoss',
        ][$trapOid] ?? 'SNMPv2c trap';
    }

    private function classifyHuaweiEvent(string $readable): string
    {
        $readable = strtolower($readable);

        return match (true) {
            str_contains($readable, 'dying-gasp'), str_contains($readable, 'dying gasp') => 'DYING_GASP',
            str_contains($readable, 'losi'), str_contains($readable, 'lobi') => 'ONT_LOSI',
            str_contains($readable, 'optical power') => 'OPTICAL_LOW',
            str_contains($readable, 'rogue') => 'ROGUE_ONT',
            str_contains($readable, 'offline') => 'ONT_OFFLINE',
            str_contains($readable, 'online') => 'ONT_ONLINE',
            str_contains($readable, 'recovers') => 'RECOVERED',
            default => 'SNMP_TRAP',
        };
    }

    private function formatHuaweiPayloadValue(string|int $value): string
    {
        if (is_int($value)) {
            $fsp = $this->decodeHuaweiGponIfIndex($value);
            if ($fsp !== null) {
                return $value.' [GPON '.$fsp.']';
            }

            $bytes = pack('N', $value & 0xFFFFFFFF);
            if (preg_match('/\A[\x20-\x7E]{4}\z/', $bytes)) {
                return $value.' ['.$bytes.']';
            }
        }

        return (string) $value;
    }

    private function decodeHuaweiGponIfIndex(string|int $value): ?string
    {
        if (! is_int($value)) {
            return null;
        }

        $unsigned = $value & 0xFFFFFFFF;
        $slotTwoBase = 4194320384;
        $offset = $unsigned - $slotTwoBase;
        if ($offset < 0 || $offset > 15 * 256 || $offset % 256 !== 0) {
            return null;
        }

        return '0/2/'.intdiv($offset, 256);
    }

    private function readExpected(string $data, int &$offset, int $expectedTag): string
    {
        [$tag, $value] = $this->readTlv($data, $offset);
        if ($tag !== $expectedTag) {
            throw new InvalidArgumentException('Unexpected SNMP field tag.');
        }

        return $value;
    }

    private function readTlv(string $data, int &$offset): array
    {
        $dataLength = strlen($data);
        if ($offset + 2 > $dataLength) {
            throw new InvalidArgumentException('Truncated SNMP BER field.');
        }

        $tag = ord($data[$offset++]);
        $lengthByte = ord($data[$offset++]);
        if (($lengthByte & 0x80) === 0) {
            $length = $lengthByte;
        } else {
            $lengthOctets = $lengthByte & 0x7f;
            if ($lengthOctets === 0 || $lengthOctets > 4 || $offset + $lengthOctets > $dataLength) {
                throw new InvalidArgumentException('Invalid SNMP BER length.');
            }
            $length = 0;
            for ($i = 0; $i < $lengthOctets; $i++) {
                $length = ($length << 8) | ord($data[$offset++]);
            }
        }

        if ($offset + $length > $dataLength) {
            throw new InvalidArgumentException('SNMP BER field length exceeds the packet.');
        }

        $value = substr($data, $offset, $length);
        $offset += $length;

        return [$tag, $value];
    }

    private function decodeInteger(string $bytes): int
    {
        if ($bytes === '' || strlen($bytes) > 4) {
            throw new InvalidArgumentException('Invalid SNMP integer.');
        }

        $value = 0;
        foreach (unpack('C*', $bytes) as $byte) {
            $value = ($value << 8) | $byte;
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $value -= 1 << (strlen($bytes) * 8);
        }

        return $value;
    }

    private function decodeUnsigned(string $bytes): int|string
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Invalid SNMP unsigned integer.');
        }
        if (strlen($bytes) > 8) {
            throw new InvalidArgumentException('Invalid SNMP unsigned integer.');
        }
        if (strlen($bytes) === 8 && (ord($bytes[0]) & 0x80) !== 0) {
            return '0x'.bin2hex($bytes);
        }

        $value = 0;
        foreach (unpack('C*', $bytes) ?: [] as $byte) {
            $value = ($value << 8) | $byte;
        }

        return $value;
    }

    private function decodeIpAddress(string $bytes): string
    {
        if (strlen($bytes) !== 4) {
            throw new InvalidArgumentException('Invalid SNMP IPv4 address.');
        }

        return implode('.', array_values(unpack('C4', $bytes)));
    }

    private function decodeOid(string $bytes): string
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Empty SNMP OID.');
        }

        $subidentifiers = [];
        $value = 0;
        $subidentifierLength = 0;
        foreach (unpack('C*', $bytes) as $byte) {
            if (++$subidentifierLength > 5) {
                throw new InvalidArgumentException('SNMP OID arc is too large.');
            }
            $value = ($value << 7) | ($byte & 0x7f);
            if (($byte & 0x80) === 0) {
                $subidentifiers[] = $value;
                $value = 0;
                $subidentifierLength = 0;
            }
        }
        if (($byte & 0x80) !== 0 || $subidentifiers === []) {
            throw new InvalidArgumentException('Malformed SNMP OID.');
        }

        $first = array_shift($subidentifiers);
        $arcs = $first < 40
            ? [0, $first]
            : ($first < 80 ? [1, $first - 40] : [2, $first - 80]);

        return implode('.', array_merge($arcs, $subidentifiers));
    }
}
