<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class HuaweiOltSnmpService
{
    private const SYSTEM_NAME_OID = '.1.3.6.1.2.1.1.5.0';

    private const SYSTEM_DESCRIPTION_OID = '.1.3.6.1.2.1.1.1.0';

    private const SYSTEM_UPTIME_OID = '.1.3.6.1.2.1.1.3.0';

    private const IMMEDIATE_SAVE_OID = '.1.3.6.1.4.1.2011.6.22.1.2.3.0';

    private const DISCOVERED_ONT_SERIAL_OID = '.1.3.6.1.4.1.2011.6.128.1.1.2.48.1.2';

    private const SLOT_TEMPERATURE_OID = '.1.3.6.1.4.1.2011.6.3.3.2.1.13';

    private const SERVICE_FLOW_TABLE_OID = '1.3.6.1.4.1.2011.5.14.5.2.1';

    private const SERVICE_FLOW_DESCRIPTION_OID = '.1.3.6.1.4.1.2011.5.14.5.2.1.17';

    private const SERVICE_FLOW_INDEX_OFFSET = -1;

    private const GPON_ONT_ROW_STATUS_OID = '.1.3.6.1.4.1.2011.6.128.1.1.2.43.1.10';

    private const GPON_ONT_STATUS_OID = '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15';

    private const GPON_ONT_LAST_DOWN_CAUSE_OID = '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.24';

    private const GPON_ONT_RESET_OID = '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.2';

    private const EPON_ONT_RESET_OID = '.1.3.6.1.4.1.2011.6.128.1.1.2.57.1.2';

    private const SERVICE_FLOW_GPON_TYPE = 4;

    private const SERVICE_FLOW_ADMIN_STATUS_ENABLED = 1;

    private const SERVICE_FLOW_ADMIN_STATUS_DISABLED = 2;

    private const SERVICE_FLOW_ROW_STATUS_DESTROY = 6;

    private const GPON = [
        'status' => '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.15',
        'description' => '.1.3.6.1.4.1.2011.6.128.1.1.2.43.1.9',
        'serial' => '.1.3.6.1.4.1.2011.6.128.1.1.2.43.1.3',
        'last_up' => '.1.3.6.1.4.1.2011.6.128.1.1.2.46.1.22',
        'rx_power' => '.1.3.6.1.4.1.2011.6.128.1.1.2.51.1.4',
    ];

    private const EPON = [
        'status' => '.1.3.6.1.4.1.2011.6.128.1.1.2.57.1.15',
        'description' => '.1.3.6.1.4.1.2011.6.128.1.1.2.53.1.9',
        'serial' => '.1.3.6.1.4.1.2011.6.128.1.1.2.53.1.3',
        'last_up' => '.1.3.6.1.4.1.2011.6.128.1.1.2.57.1.23',
        'rx_power' => '.1.3.6.1.4.1.2011.6.128.1.1.2.104.1.5',
    ];

    public function dashboard(): array
    {
        [$target, $community, $timeout, $retries] = $this->snmpConnection();

        $technology = strtoupper((string) config('huawei_olt.access_technology', 'GPON'));
        $oids = match ($technology) {
            'GPON' => self::GPON,
            'EPON' => self::EPON,
            default => throw new RuntimeException('HUAWEI_OLT_ACCESS_TECHNOLOGY must be GPON or EPON.'),
        };

        $systemDescription = $this->get($target, $community, self::SYSTEM_DESCRIPTION_OID, $timeout, $retries);
        $systemName = $this->getOptional($target, $community, self::SYSTEM_NAME_OID, $timeout, $retries);
        $systemUptime = $this->get($target, $community, self::SYSTEM_UPTIME_OID, $timeout, $retries);
        $slotTemperatures = $this->walkOptional(
            $target,
            $community,
            self::SLOT_TEMPERATURE_OID,
            $timeout,
            $retries,
        );
        $statuses = $this->walk($target, $community, $oids['status'], $timeout, $retries);
        $descriptions = $this->walkOptional($target, $community, $oids['description'], $timeout, $retries);
        $serials = $this->walkOptional($target, $community, $oids['serial'], $timeout, $retries);
        $lastUpTimes = $this->walkOptional($target, $community, $oids['last_up'], $timeout, $retries);
        $rxPowers = $this->walkOptional($target, $community, $oids['rx_power'], $timeout, $retries);
        $lastDownCauses = $technology === 'GPON'
            ? $this->walkOptional(
                $target,
                $community,
                self::GPON_ONT_LAST_DOWN_CAUSE_OID,
                $timeout,
                $retries,
            )
            : [];

        return array_merge(
            $this->formatSystemInformation($systemName, $systemDescription, $systemUptime, $slotTemperatures),
            $this->formatOntDashboardData($statuses, $descriptions, $serials, $lastUpTimes, $rxPowers, $lastDownCauses, $oids, $technology),
        );
    }

    public function systemInformation(): array
    {
        [$target, $community, $timeout, $retries] = $this->snmpConnection();

        $systemDescription = $this->get($target, $community, self::SYSTEM_DESCRIPTION_OID, $timeout, $retries);
        $systemName = $this->getOptional($target, $community, self::SYSTEM_NAME_OID, $timeout, $retries);
        $systemUptime = $this->getOptional($target, $community, self::SYSTEM_UPTIME_OID, $timeout, $retries);
        $slotTemperatures = $this->walkOptional(
            $target,
            $community,
            self::SLOT_TEMPERATURE_OID,
            $timeout,
            $retries,
        );

        return $this->formatSystemInformation($systemName, $systemDescription, $systemUptime, $slotTemperatures);
    }

    public function ontDashboardData(): array
    {
        [$target, $community, $timeout, $retries] = $this->snmpConnection();

        $technology = strtoupper((string) config('huawei_olt.access_technology', 'GPON'));
        $oids = match ($technology) {
            'GPON' => self::GPON,
            'EPON' => self::EPON,
            default => throw new RuntimeException('HUAWEI_OLT_ACCESS_TECHNOLOGY must be GPON or EPON.'),
        };

        $statuses = $this->walk($target, $community, $oids['status'], $timeout, $retries);
        $rxPowers = $this->walkOptional($target, $community, $oids['rx_power'], $timeout, $retries);
        $lastDownCauses = $technology === 'GPON'
            ? $this->walkOptional(
                $target,
                $community,
                self::GPON_ONT_LAST_DOWN_CAUSE_OID,
                $timeout,
                $retries,
            )
            : [];

        return $this->formatOntDashboardData(
            $statuses,
            [],
            [],
            [],
            $rxPowers,
            $lastDownCauses,
            $oids,
            $technology,
        );
    }

    private function formatSystemInformation(
        string $systemName,
        string $systemDescription,
        string $systemUptime,
        array $slotTemperatures,
    ): array {
        return [
            'olt' => [
                'name' => $systemName !== '' ? $systemName : 'Huawei MA5800 X2',
                'description' => $systemDescription,
                'status' => 'Online',
                'uptime' => $this->formatUptime($systemUptime),
                'temperature' => $this->formatTemperature($slotTemperatures),
            ],
            'polledAt' => now(),
        ];
    }

    private function formatOntDashboardData(
        array $statuses,
        array $descriptions,
        array $serials,
        array $lastUpTimes,
        array $rxPowers,
        array $lastDownCauses,
        array $oids,
        string $technology,
    ): array {
        $onts = [];
        $activePonIndexes = $this->activePonIndexesFromStatuses($statuses, $oids['status']);

        foreach ($statuses as $oid => $statusValue) {
            $suffix = $this->oidSuffix($oid, $oids['status']);
            if ($suffix === null) {
                continue;
            }

            $indexes = explode('.', $suffix);
            if (count($indexes) < 2) {
                continue;
            }

            $ontId = array_pop($indexes);
            $ponIndex = implode('.', $indexes);
            $statusCode = $this->integerValue($statusValue);
            $status = match ($statusCode) {
                1 => 'Online',
                2 => 'Offline',
                default => 'Unknown',
            };

            $onts[] = [
                'id' => $ontId,
                'pon_index' => $ponIndex,
                'pon' => config("huawei_olt.pon_ports.{$ponIndex}", $ponIndex),
                'status' => $status,
                'description' => $this->tableValue($descriptions, $oids['description'], $suffix),
                'serial' => $this->formatSerial(
                    $this->tableValue($serials, $oids['serial'], $suffix)
                ),
                'last_activity' => $this->formatDateAndTime(
                    $this->tableValue($lastUpTimes, $oids['last_up'], $suffix)
                ),
                'rx_power' => $this->formatRxPower(
                    $this->tableValue($rxPowers, $oids['rx_power'], $suffix)
                ),
                'last_down_cause' => $technology === 'GPON'
                    ? $this->lastDownCauseValue($this->tableValue(
                        $lastDownCauses,
                        self::GPON_ONT_LAST_DOWN_CAUSE_OID,
                        $suffix,
                    ))
                    : null,
            ];
        }

        usort($onts, static fn (array $left, array $right): int => [$left['pon_index'], (int) $left['id']] <=> [$right['pon_index'], (int) $right['id']]);

        $onlineCount = count(array_filter($onts, static fn (array $ont): bool => $ont['status'] === 'Online'));

        return [
            'connectedOntCount' => $onlineCount,
            'activePortCount' => count($activePonIndexes),
            'activePonIndexes' => $activePonIndexes,
            'onts' => $onts,
            'rxPowerAvailable' => $rxPowers !== [],
            'lastDownCauseAvailable' => $technology === 'GPON' && $lastDownCauses !== [],
        ];
    }

    public function activePonIndexes(): array
    {
        $technology = strtoupper((string) config('huawei_olt.access_technology', 'GPON'));
        $statusOid = match ($technology) {
            'GPON' => self::GPON['status'],
            'EPON' => self::EPON['status'],
            default => throw new RuntimeException('HUAWEI_OLT_ACCESS_TECHNOLOGY must be GPON or EPON.'),
        };
        [$target, $community, $timeout, $retries] = $this->snmpConnection();
        $cacheKey = 'huawei_olt.active_pon_indexes.'.hash('sha256', $target.'|'.$community.'|'.$technology);

        return Cache::remember($cacheKey, now()->addSeconds(30), function () use (
            $target,
            $community,
            $statusOid,
            $timeout,
            $retries,
        ): array {
            $statuses = $this->walk($target, $community, $statusOid, $timeout, $retries);

            return $this->activePonIndexesFromStatuses($statuses, $statusOid);
        });
    }

    public function saveConfiguration(): void
    {
        [$target, $community, $timeout, $retries] = $this->snmpWriteConnection();
        $this->set(
            $target,
            $community,
            [self::IMMEDIATE_SAVE_OID],
            ['i'],
            [1],
            $timeout,
            $retries,
        );
    }

    public function discoveredOnts(array $registeredOnts = []): array
    {
        if (strtoupper((string) config('huawei_olt.access_technology', 'GPON')) !== 'GPON') {
            return [];
        }

        $registeredSerials = [];
        foreach ($registeredOnts as $ont) {
            if (isset($ont['pon_index'], $ont['serial']) && $ont['serial'] !== '') {
                $registeredSerials[$ont['pon_index'].'|'.strtoupper($ont['serial'])] = true;
            }
        }

        [$target, $community, $timeout, $retries] = $this->snmpConnection();
        try {
            $rows = $this->walk($target, $community, self::DISCOVERED_ONT_SERIAL_OID, $timeout, $retries);
        } catch (RuntimeException $exception) {
            if (preg_match('/No Such Instance currently exists at this OID/i', $exception->getMessage()) === 1) {
                return [];
            }

            throw $exception;
        }
        $discovered = [];

        foreach ($rows as $oid => $value) {
            $suffix = $this->oidSuffix($oid, self::DISCOVERED_ONT_SERIAL_OID);
            if ($suffix === null) {
                continue;
            }

            $indexes = explode('.', $suffix);
            $ponIndex = array_shift($indexes);
            $serial = $this->formatSerial((string) $value);
            $pon = config("huawei_olt.pon_ports.{$ponIndex}");

            if ($serial === null || $pon === null) {
                continue;
            }

            if (isset($registeredSerials[$ponIndex.'|'.strtoupper($serial)])) {
                continue;
            }

            $discovered[] = [
                'serial' => $serial,
                'pon_index' => $ponIndex,
                'pon' => $pon,
            ];
        }

        return $discovered;
    }

    public function ontTelemetry(string $ponIndex, int $ontId): array
    {
        if (
            ! array_key_exists($ponIndex, (array) config('huawei_olt.pon_ports', []))
            || $ontId < 0
            || $ontId > 127
        ) {
            throw new RuntimeException('The selected Huawei ONT location is invalid.');
        }

        $technology = strtoupper((string) config('huawei_olt.access_technology', 'GPON'));
        $oids = match ($technology) {
            'GPON' => self::GPON,
            'EPON' => self::EPON,
            default => throw new RuntimeException('HUAWEI_OLT_ACCESS_TECHNOLOGY must be GPON or EPON.'),
        };
        [$target, $community, $timeout, $retries] = $this->snmpConnection();
        $instance = $ponIndex.'.'.$ontId;
        $statusCode = $this->integerValue($this->get(
            $target,
            $community,
            rtrim($oids['status'], '.').'.'.$instance,
            $timeout,
            $retries,
        ));
        $rxPower = $this->getOptional(
            $target,
            $community,
            rtrim($oids['rx_power'], '.').'.'.$instance,
            $timeout,
            $retries,
        );
        $lastUpTime = $this->getOptional(
            $target,
            $community,
            rtrim($oids['last_up'], '.').'.'.$instance,
            $timeout,
            $retries,
        );
        $lastDownCause = $technology === 'GPON'
            ? $this->getOptional(
                $target,
                $community,
                rtrim(self::GPON_ONT_LAST_DOWN_CAUSE_OID, '.').'.'.$instance,
                $timeout,
                $retries,
            )
            : '';

        return [
            'status' => match ($statusCode) {
                1 => 'Online',
                2 => 'Offline',
                default => 'Unknown',
            },
            'rx_power' => $this->formatRxPower($rxPower),
            'last_activity' => $this->formatDateAndTime($lastUpTime),
            'last_down_cause' => $this->lastDownCauseValue($lastDownCause),
        ];
    }

    public function nextAvailableOntId(string $ponIndex): int
    {
        if (! array_key_exists($ponIndex, (array) config('huawei_olt.pon_ports', []))) {
            throw new RuntimeException('The selected PON port is not configured for Huawei provisioning.');
        }

        [$target, $community, $timeout, $retries] = $this->snmpConnection();
        $statuses = $this->walk($target, $community, self::GPON['status'], $timeout, $retries);
        $usedIds = [];

        foreach ($statuses as $oid => $status) {
            $suffix = $this->oidSuffix($oid, self::GPON['status']);
            if ($suffix === null || ! str_starts_with($suffix, $ponIndex.'.')) {
                continue;
            }

            $parts = explode('.', $suffix);
            $ontId = (int) end($parts);
            $usedIds[$ontId] = true;
        }

        for ($ontId = 0; $ontId <= 127; $ontId++) {
            if (! isset($usedIds[$ontId])) {
                return $ontId;
            }
        }

        throw new RuntimeException("No free ONT IDs are available on PON {$ponIndex}.");
    }

    public function servicePortVlan(int $servicePortId, string $ponIndex, int $ontId): int
    {
        $this->validateServicePortInputs($servicePortId, $ontId);

        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        $rowIndex = $servicePortId - self::SERVICE_FLOW_INDEX_OFFSET;
        $rows = $this->walk($target, $readCommunity, '.'.self::SERVICE_FLOW_TABLE_OID, $timeout, $retries);
        $existing = $this->serviceFlowRow($rows, $rowIndex, $servicePortId);
        $this->assertServicePortTarget($existing, $servicePortId, $ponIndex, $ontId);

        return $existing[8];
    }

    public function deleteServicePort(int $servicePortId, string $ponIndex, int $ontId): void
    {
        $this->validateServicePortInputs($servicePortId, $ontId);

        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        [, $writeCommunity] = $this->snmpWriteConnection();
        $rowIndex = $servicePortId - self::SERVICE_FLOW_INDEX_OFFSET;
        $rows = $this->walk($target, $readCommunity, '.'.self::SERVICE_FLOW_TABLE_OID, $timeout, $retries);
        $existing = $this->serviceFlowRow($rows, $rowIndex, $servicePortId);
        $this->assertServicePortTarget($existing, $servicePortId, $ponIndex, $ontId);

        $this->set(
            $target,
            $writeCommunity,
            [self::SERVICE_FLOW_TABLE_OID.'.15.'.$rowIndex],
            ['i'],
            [self::SERVICE_FLOW_ROW_STATUS_DESTROY],
            $timeout,
            $retries,
        );

        try {
            $remainingRows = $this->walk(
                $target,
                $readCommunity,
                '.'.self::SERVICE_FLOW_TABLE_OID,
                $timeout,
                $retries,
            );
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "The SNMP delete for service port {$servicePortId} was acknowledged but could not be verified. Inspect the OLT before retrying.",
                previous: $exception,
            );
        }

        if (array_key_exists(self::SERVICE_FLOW_TABLE_OID.'.2.'.$rowIndex, $remainingRows)) {
            throw new RuntimeException(
                "The OLT acknowledged deletion, but service port {$servicePortId} is still present. Inspect the OLT before retrying."
            );
        }
    }

    public function setServicePortAdminStatus(
        int $servicePortId,
        string $ponIndex,
        int $ontId,
        bool $active,
    ): void {
        $this->validateServicePortInputs($servicePortId, $ontId);

        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        [, $writeCommunity] = $this->snmpWriteConnection();
        $rowIndex = $servicePortId - self::SERVICE_FLOW_INDEX_OFFSET;
        $rows = $this->walk($target, $readCommunity, '.'.self::SERVICE_FLOW_TABLE_OID, $timeout, $retries);
        $existing = $this->serviceFlowRow($rows, $rowIndex, $servicePortId);
        $this->assertServicePortTarget($existing, $servicePortId, $ponIndex, $ontId);

        $adminStatus = $active
            ? self::SERVICE_FLOW_ADMIN_STATUS_ENABLED
            : self::SERVICE_FLOW_ADMIN_STATUS_DISABLED;

        if ($existing[13] === $adminStatus) {
            return;
        }

        $statusOid = self::SERVICE_FLOW_TABLE_OID.'.13.'.$rowIndex;
        $this->set(
            $target,
            $writeCommunity,
            [$statusOid],
            ['i'],
            [$adminStatus],
            $timeout,
            $retries,
        );

        try {
            $updatedRows = $this->walk(
                $target,
                $readCommunity,
                '.'.self::SERVICE_FLOW_TABLE_OID,
                $timeout,
                $retries,
            );
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "The SNMP admin-status update for service port {$servicePortId} was acknowledged but could not be verified.",
                previous: $exception,
            );
        }

        $updatedStatus = $this->serviceFlowIndexValue($updatedRows, 13, $rowIndex);

        if ($updatedStatus !== $adminStatus) {
            throw new RuntimeException(
                "The OLT acknowledged the admin-status update, but service port {$servicePortId} did not report the expected admin status."
            );
        }
    }

    public function servicePortsForOnt(string $ponIndex, int $ontId): array
    {
        $this->validateOntLocation($ponIndex, $ontId);
        $pon = (string) config("huawei_olt.pon_ports.{$ponIndex}");

        if (preg_match('/^(\d+)\/(\d+)\/(\d+)$/', $pon, $matches) !== 1) {
            throw new RuntimeException('The configured Huawei PON port must use frame/slot/port format.');
        }

        [$target, $community, $timeout, $retries] = $this->snmpConnection();
        $rows = $this->walk($target, $community, '.'.self::SERVICE_FLOW_TABLE_OID, $timeout, $retries);
        $servicePorts = [];

        foreach ($rows as $oid => $value) {
            if (preg_match('/^'.preg_quote(self::SERVICE_FLOW_TABLE_OID.'.2.', '/').'(\d+)$/', $oid, $rowMatch) !== 1) {
                continue;
            }

            $rowIndex = (int) $rowMatch[1];
            $frame = $this->serviceFlowIndexValue($rows, 2, $rowIndex);
            $slot = $this->serviceFlowIndexValue($rows, 3, $rowIndex);
            $port = $this->serviceFlowIndexValue($rows, 4, $rowIndex);
            $rowOntId = $this->serviceFlowIndexValue($rows, 5, $rowIndex);

            if (
                $frame !== (int) $matches[1]
                || $slot !== (int) $matches[2]
                || $port !== (int) $matches[3]
                || $rowOntId !== $ontId
            ) {
                continue;
            }

            $servicePortId = $rowIndex + self::SERVICE_FLOW_INDEX_OFFSET;

            $row = $this->serviceFlowRow($rows, $rowIndex, $servicePortId);
            $this->assertServicePortTarget($row, $servicePortId, $ponIndex, $ontId);
            $servicePorts[] = $servicePortId;
        }

        sort($servicePorts, SORT_NUMERIC);

        return $servicePorts;
    }

    public function servicePorts(): array
    {
        [$target, $community, $timeout, $retries] = $this->snmpConnection();
        $rows = $this->walk($target, $community, '.'.self::SERVICE_FLOW_TABLE_OID, $timeout, $retries);
        $rowIndexes = [];
        $indexPrefix = self::SERVICE_FLOW_TABLE_OID.'.2.';

        foreach ($rows as $oid => $_value) {
            if (preg_match('/^'.preg_quote($indexPrefix, '/').'(\d+)$/', $oid, $matches) === 1) {
                $rowIndexes[] = (int) $matches[1];
            }
        }

        sort($rowIndexes, SORT_NUMERIC);
        $servicePorts = [];

        foreach ($rowIndexes as $rowIndex) {
            $servicePortId = $rowIndex + self::SERVICE_FLOW_INDEX_OFFSET;
            $frame = $this->serviceFlowIndexValue($rows, 2, $rowIndex);
            $slot = $this->serviceFlowIndexValue($rows, 3, $rowIndex);
            $port = $this->serviceFlowIndexValue($rows, 4, $rowIndex);
            $ontId = $this->serviceFlowIndexValue($rows, 5, $rowIndex);
            $flowType = $this->serviceFlowIndexValue($rows, 7, $rowIndex);
            $vlan = $this->serviceFlowIndexValue($rows, 8, $rowIndex);
            $customerVlan = $this->serviceFlowIndexValue($rows, 12, $rowIndex);
            $tagTransform = $this->serviceFlowIndexValue($rows, 18, $rowIndex);
            $adminStatus = $this->serviceFlowIndexValue($rows, 13, $rowIndex);
            $operStatus = $this->serviceFlowIndexValue($rows, 14, $rowIndex);
            $descriptionOid = ltrim(self::SERVICE_FLOW_DESCRIPTION_OID, '.').'.'.$rowIndex;
            $description = $rows[$descriptionOid] ?? '';
            $pon = "{$frame}/{$slot}/{$port}";
            $ponIndex = array_search($pon, (array) config('huawei_olt.pon_ports', []), true);

            $servicePorts[] = [
                'id' => $servicePortId,
                'pon' => $pon,
                'pon_index' => $ponIndex === false ? null : (string) $ponIndex,
                'ont_id' => $ontId,
                'flow_type' => $flowType === self::SERVICE_FLOW_GPON_TYPE ? 'GPON' : "Type {$flowType}",
                'vlan' => $vlan,
                'user_vlan' => in_array($customerVlan, [-1, 0, 4095, 4096, 65535], true)
                    ? 'untagged'
                    : (string) $customerVlan,
                'tag_transform' => match ($tagTransform) {
                    0 => 'default (add)',
                    1 => 'transparent',
                    2 => 'translate',
                    3 => 'translate and add',
                    4 => 'add double',
                    5 => 'translate double',
                    6 => 'translate and remove',
                    7 => 'remove',
                    8 => 'remove double',
                    default => "Mode {$tagTransform}",
                },
                'description' => is_scalar($description) ? trim((string) $description) : '',
                'admin_status' => match ($adminStatus) {
                    self::SERVICE_FLOW_ADMIN_STATUS_ENABLED => 'Active',
                    self::SERVICE_FLOW_ADMIN_STATUS_DISABLED => 'Not in service',
                    default => "Status {$adminStatus}",
                },
                'admin_status_code' => $adminStatus,
                'oper_status' => match ($operStatus) {
                    1 => 'Up',
                    2 => 'Down',
                    default => "Status {$operStatus}",
                },
                'status' => match ($adminStatus) {
                    self::SERVICE_FLOW_ADMIN_STATUS_ENABLED => 'Active',
                    self::SERVICE_FLOW_ADMIN_STATUS_DISABLED => 'Not in service',
                    default => "Status {$adminStatus}",
                },
            ];
        }

        return $servicePorts;
    }

    public function updateOntDescription(string $ponIndex, int $ontId, string $description): void
    {
        $this->validateOntLocation($ponIndex, $ontId);
        $description = trim($description);
        $this->validateDescription($description);

        $technology = strtoupper((string) config('huawei_olt.access_technology', 'GPON'));
        $oids = match ($technology) {
            'GPON' => self::GPON,
            'EPON' => self::EPON,
            default => throw new RuntimeException('HUAWEI_OLT_ACCESS_TECHNOLOGY must be GPON or EPON.'),
        };

        $this->updateSnmpDescription(
            rtrim($oids['description'], '.').'.'.$ponIndex.'.'.$ontId,
            $description,
        );
    }

    public function updateServicePortDescription(
        int $servicePortId,
        string $ponIndex,
        int $ontId,
        string $description,
    ): void {
        $this->validateServicePortInputs($servicePortId, $ontId);
        $description = trim($description);
        $this->validateDescription($description);

        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        $rowIndex = $servicePortId - self::SERVICE_FLOW_INDEX_OFFSET;
        $rows = $this->walk($target, $readCommunity, '.'.self::SERVICE_FLOW_TABLE_OID, $timeout, $retries);
        $row = $this->serviceFlowRow($rows, $rowIndex, $servicePortId);
        $this->assertServicePortTarget($row, $servicePortId, $ponIndex, $ontId);

        $this->updateSnmpDescription(
            rtrim(self::SERVICE_FLOW_DESCRIPTION_OID, '.').'.'.$rowIndex,
            $description,
        );
    }

    public function deleteOnt(string $ponIndex, int $ontId): void
    {
        $this->validateOntLocation($ponIndex, $ontId);

        if (strtoupper((string) config('huawei_olt.access_technology', 'GPON')) !== 'GPON') {
            throw new RuntimeException('SNMP ONT deletion is only configured for Huawei GPON.');
        }

        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        [, $writeCommunity] = $this->snmpWriteConnection();
        $rowStatusOid = rtrim(self::GPON_ONT_ROW_STATUS_OID, '.').'.'.$ponIndex.'.'.$ontId;
        $rowStatus = $this->integerValue(
            $this->get($target, $readCommunity, $rowStatusOid, $timeout, $retries),
        );

        if (! in_array($rowStatus, [1, 2, 3], true)) {
            throw new RuntimeException('The ONT was not found or its Huawei SNMP row is not in a deletable state.');
        }

        $this->set($target, $writeCommunity, [$rowStatusOid], ['i'], [self::SERVICE_FLOW_ROW_STATUS_DESTROY], $timeout, $retries);

        try {
            $remainingOntRows = $this->walk(
                $target,
                $readCommunity,
                self::GPON_ONT_ROW_STATUS_OID,
                $timeout,
                $retries,
            );
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "The SNMP delete for ONT {$ontId} was acknowledged but could not be verified. Inspect the OLT before retrying.",
                previous: $exception,
            );
        }

        if (array_key_exists(ltrim($rowStatusOid, '.'), $remainingOntRows)) {
            throw new RuntimeException(
                "The OLT acknowledged deletion, but ONT {$ontId} is still present. Inspect the OLT before retrying."
            );
        }

        $remainingRegisteredOnts = $this->walk(
            $target,
            $readCommunity,
            self::GPON_ONT_STATUS_OID,
            $timeout,
            $retries,
        );

        if (array_key_exists(ltrim(self::GPON_ONT_STATUS_OID, '.').'.'.$ponIndex.'.'.$ontId, $remainingRegisteredOnts)) {
            throw new RuntimeException(
                "ONT {$ontId} was removed from its Huawei row, but it is still registered on the OLT. Inspect the OLT before retrying."
            );
        }
    }

    public function rebootOnt(string $ponIndex, int $ontId): void
    {
        $this->validateOntLocation($ponIndex, $ontId);

        $technology = strtoupper((string) config('huawei_olt.access_technology', 'GPON'));
        [$resetOid, $statusOid] = match ($technology) {
            'GPON' => [self::GPON_ONT_RESET_OID, self::GPON['status']],
            'EPON' => [self::EPON_ONT_RESET_OID, self::EPON['status']],
            default => throw new RuntimeException('HUAWEI_OLT_ACCESS_TECHNOLOGY must be GPON or EPON.'),
        };

        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        $instance = $ponIndex.'.'.$ontId;
        $status = $this->integerValue(
            $this->get($target, $readCommunity, rtrim($statusOid, '.').'.'.$instance, $timeout, $retries),
        );

        if (! in_array($status, [1, 2], true)) {
            throw new RuntimeException('The selected ONT was not found on the Huawei OLT.');
        }

        [$target, $writeCommunity, $timeout, $retries] = $this->snmpWriteConnection();
        $this->set(
            $target,
            $writeCommunity,
            [rtrim($resetOid, '.').'.'.$instance],
            ['i'],
            [1],
            $timeout,
            $retries,
        );
    }

    private function validateOntLocation(string $ponIndex, int $ontId): void
    {
        if (
            ! array_key_exists($ponIndex, (array) config('huawei_olt.pon_ports', []))
            || $ontId < 0
            || $ontId > 127
        ) {
            throw new RuntimeException('The selected Huawei ONT location is invalid.');
        }
    }

    private function serviceFlowIndexValue(array $rows, int $column, int $rowIndex): int
    {
        $value = $rows[self::SERVICE_FLOW_TABLE_OID.'.'.$column.'.'.$rowIndex] ?? null;
        $integer = is_scalar($value) ? $this->integerValue($value) : null;

        if ($integer === null) {
            throw new RuntimeException("The OLT returned an incomplete service-port row {$rowIndex}.");
        }

        return $integer;
    }

    private function updateSnmpDescription(string $oid, string $description): void
    {
        $description = trim($description);
        [$target, $readCommunity, $timeout, $retries] = $this->snmpConnection();
        $currentDescription = $this->get($target, $readCommunity, $oid, $timeout, $retries);

        if ($currentDescription === $description) {
            return;
        }

        [, $writeCommunity] = $this->snmpWriteConnection();
        $this->set($target, $writeCommunity, [$oid], ['s'], [$description], $timeout, $retries);
        $updatedDescription = $this->get($target, $readCommunity, $oid, $timeout, $retries);

        if ($updatedDescription !== $description) {
            throw new RuntimeException("The OLT did not confirm the requested description update for {$oid}.");
        }
    }

    private function validateDescription(string $description): void
    {
        if (
            $description === ''
            || strlen($description) > 32
            || preg_match('/^[A-Za-z0-9 _.-]+$/', $description) !== 1
        ) {
            throw new RuntimeException('ONT descriptions may contain up to 32 letters, numbers, spaces, dots, underscores, or hyphens.');
        }
    }

    private function validateServicePortInputs(int $servicePortId, int $ontId, ?int $vlan = null): void
    {
        if ($servicePortId < 1 || $ontId < 0 || $ontId > 127) {
            throw new RuntimeException('The service-port ID or ONT ID is outside the supported range.');
        }

        if ($vlan !== null && ($vlan < 1 || $vlan > 4094)) {
            throw new RuntimeException('The service-port VLAN is invalid.');
        }
    }

    private function serviceFlowRow(array $rows, int $rowIndex, int $servicePortId): array
    {
        $row = [];

        foreach ([2, 3, 4, 5, 7, 8, 12, 13] as $column) {
            $value = $rows[self::SERVICE_FLOW_TABLE_OID.'.'.$column.'.'.$rowIndex] ?? null;
            $integer = is_scalar($value) ? $this->integerValue($value) : null;

            if ($integer === null) {
                throw new RuntimeException(
                    "Service port {$servicePortId} was not found or its SNMP row is incomplete."
                );
            }

            $row[$column] = $integer;
        }

        if ($row[7] !== self::SERVICE_FLOW_GPON_TYPE) {
            throw new RuntimeException("Service port {$servicePortId} is not a GPON service flow.");
        }

        return $row;
    }

    private function activePonIndexesFromStatuses(array $statuses, string $statusOid): array
    {
        $activePonPorts = [];

        foreach ($statuses as $oid => $statusValue) {
            $suffix = $this->oidSuffix($oid, $statusOid);
            if ($suffix === null) {
                continue;
            }

            $indexes = explode('.', $suffix);
            if (count($indexes) < 2 || $this->integerValue($statusValue) !== 1) {
                continue;
            }

            array_pop($indexes);
            $activePonPorts[implode('.', $indexes)] = true;
        }

        return array_map('strval', array_keys($activePonPorts));
    }

    private function assertServicePortTarget(array $row, int $servicePortId, string $ponIndex, int $ontId): void
    {
        $pon = config("huawei_olt.pon_ports.{$ponIndex}");

        if (! is_string($pon) || preg_match('/^(\d+)\/(\d+)\/(\d+)$/', $pon, $matches) !== 1) {
            throw new RuntimeException('The selected PON port is not configured for Huawei provisioning.');
        }

        if (
            $row[2] !== (int) $matches[1]
            || $row[3] !== (int) $matches[2]
            || $row[4] !== (int) $matches[3]
            || $row[5] !== $ontId
        ) {
            throw new RuntimeException(
                "Service port {$servicePortId} does not belong to the selected PON and ONT."
            );
        }
    }

    protected function snmpConnection(): array
    {
        if (! function_exists('snmp2_get') || ! function_exists('snmp2_real_walk')) {
            throw new RuntimeException('The PHP SNMP extension is not enabled.');
        }

        $host = trim((string) config('huawei_olt.snmp.host'));
        $community = trim((string) config('huawei_olt.snmp.community'));
        $port = (int) config('huawei_olt.snmp.port', 161);

        if ($host === '' || $community === '') {
            throw new RuntimeException('Set HUAWEI_OLT_SNMP_HOST and HUAWEI_OLT_SNMP_COMMUNITY in the environment.');
        }

        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('HUAWEI_OLT_SNMP_PORT must be between 1 and 65535.');
        }

        snmp_set_quick_print(true);
        snmp_set_valueretrieval(SNMP_VALUE_PLAIN);
        snmp_set_oid_output_format(SNMP_OID_OUTPUT_NUMERIC);

        return [
            $port === 161 ? $host : sprintf('%s:%d', $host, $port),
            $community,
            (int) config('huawei_olt.snmp.timeout', 2000000),
            (int) config('huawei_olt.snmp.retries', 1),
        ];
    }

    protected function snmpWriteConnection(): array
    {
        if (! function_exists('snmp2_set')) {
            throw new RuntimeException('The PHP SNMP extension does not provide SNMP SET support.');
        }

        [$target, , $timeout, $retries] = $this->snmpConnection();
        $community = trim((string) config('huawei_olt.snmp.write_community'));

        if ($community === '') {
            throw new RuntimeException('Set HUAWEI_OLT_SNMP_WRITE_COMMUNITY in the environment to enable Huawei OLT SNMP configuration changes.');
        }

        return [$target, $community, $timeout, $retries];
    }

    protected function get(
        string $target,
        string $community,
        string $oid,
        int $timeout,
        int $retries,
    ): string {
        $value = $this->query(
            fn () => snmp2_get($target, $community, $oid, $timeout, $retries),
            'GET',
            $oid,
        );

        return $this->stringValue($value);
    }

    private function getOptional(
        string $target,
        string $community,
        string $oid,
        int $timeout,
        int $retries,
    ): string {
        try {
            return $this->get($target, $community, $oid, $timeout, $retries);
        } catch (RuntimeException $exception) {
            Log::warning('Optional Huawei OLT SNMP value could not be read.', [
                'oid' => $oid,
                'error' => $exception->getMessage(),
            ]);

            return '';
        }
    }

    protected function walk(
        string $target,
        string $community,
        string $oid,
        int $timeout,
        int $retries,
    ): array {
        $values = $this->query(
            fn () => snmp2_real_walk($target, $community, $oid, $timeout, $retries),
            'WALK',
            $oid,
        );

        if (! is_array($values)) {
            return [];
        }

        $normalized = [];
        foreach ($values as $key => $value) {
            $normalized[ltrim((string) $key, '.')] = $value;
        }

        return $normalized;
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
        $this->query(
            fn () => snmp2_set($target, $community, $oids, $types, $values, $timeout, $retries),
            'SET',
            implode(',', $oids),
        );
    }

    private function walkOptional(
        string $target,
        string $community,
        string $oid,
        int $timeout,
        int $retries,
    ): array {
        try {
            return $this->walk($target, $community, $oid, $timeout, $retries);
        } catch (RuntimeException $exception) {
            Log::warning('Optional Huawei OLT SNMP table could not be read.', [
                'oid' => $oid,
                'error' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    private function query(callable $query, string $operation, string $oid): mixed
    {
        $warning = null;

        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            try {
                $result = $query();
            } catch (\Exception $exception) {
                throw new RuntimeException(
                    "SNMP {$operation} failed for {$oid}: ".$exception->getMessage(),
                    previous: $exception,
                );
            }
        } finally {
            restore_error_handler();
        }

        if ($result === false || $result === null) {
            $detail = $warning === null ? '' : ': '.$warning;

            throw new RuntimeException("SNMP {$operation} failed for {$oid}{$detail}");
        }

        return $result;
    }

    private function oidSuffix(string $oid, string $baseOid): ?string
    {
        $normalizedOid = ltrim($oid, '.');
        $prefix = ltrim($baseOid, '.').'.';
        if (! str_starts_with($normalizedOid, $prefix)) {
            return null;
        }

        $suffix = substr($normalizedOid, strlen($prefix));

        return preg_match('/^\d+(?:\.\d+)+$/', $suffix) === 1 ? $suffix : null;
    }

    private function tableValue(array $table, string $baseOid, string $suffix): ?string
    {
        $value = $table[ltrim($baseOid, '.').'.'.$suffix] ?? null;

        if (! is_scalar($value)) {
            return null;
        }

        $value = (string) $value;
        if (ctype_print($value)) {
            $value = trim($value, " \t\n\r\"'");
        }

        return $value === '' ? null : $value;
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B\"") : '';
    }

    private function integerValue(mixed $value): ?int
    {
        $value = $this->stringValue($value);

        return preg_match('/^-?\d+/', $value, $matches) === 1 ? (int) $matches[0] : null;
    }

    private function lastDownCauseValue(mixed $value): ?int
    {
        $cause = $this->integerValue($value);

        return $cause !== null && $cause >= 0 ? $cause : null;
    }

    private function formatUptime(string $value): string
    {
        $ticks = $this->integerValue($value);
        if ($ticks === null) {
            return $value;
        }

        $seconds = intdiv($ticks, 100);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $days > 0
            ? sprintf('%d days, %d hours, %d minutes', $days, $hours, $minutes)
            : sprintf('%d hours, %d minutes', $hours, $minutes);
    }

    private function formatRxPower(?string $value): ?string
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $rawValue = (float) $value;
        if (abs($rawValue) >= 2147483647) {
            return null;
        }

        return number_format($rawValue / 100, 2, '.', '').' dBm';
    }

    private function formatTemperature(array $values): ?string
    {
        $temperatures = [];

        foreach ($values as $value) {
            if (! is_scalar($value) || ! is_numeric($value)) {
                continue;
            }

            $temperature = (float) $value;
            if (abs($temperature) < 1000) {
                $temperatures[] = $temperature;
            }
        }

        if ($temperatures === []) {
            return null;
        }

        $maximum = max($temperatures);

        return number_format($maximum, fmod($maximum, 1.0) === 0.0 ? 0 : 1, '.', '').' °C';
    }

    private function formatSerial(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (strlen($value) === 8) {
            $vendor = substr($value, 0, 4);
            if (preg_match('/^[A-Za-z0-9]{4}$/', $vendor) === 1) {
                return strtoupper($vendor.bin2hex(substr($value, 4)));
            }
        }

        return ctype_print($value) ? trim($value) : null;
    }

    private function formatDateAndTime(?string $value): ?string
    {
        if ($value === null || ! in_array(strlen($value), [8, 11], true)) {
            return $value !== null && ctype_print($value) ? trim($value) : null;
        }

        $year = unpack('n', substr($value, 0, 2))[1];
        $month = ord($value[2]);
        $day = ord($value[3]);
        $hour = ord($value[4]);
        $minute = ord($value[5]);
        $second = ord($value[6]);

        if (
            ! checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 60
        ) {
            return null;
        }

        $timestamp = sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d',
            $year,
            $month,
            $day,
            $hour,
            $minute,
            $second,
        );

        if (strlen($value) === 8) {
            return $timestamp;
        }

        $direction = $value[8];
        $offsetHours = ord($value[9]);
        $offsetMinutes = ord($value[10]);

        if (! in_array($direction, ['+', '-'], true) || $offsetHours > 13 || $offsetMinutes > 59) {
            return $timestamp;
        }

        return sprintf(
            '%s %s%02d:%02d',
            $timestamp,
            $direction,
            $offsetHours,
            $offsetMinutes,
        );
    }
}
