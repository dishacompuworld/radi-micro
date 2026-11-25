<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;

class HuaweiOltProvisioningService
{
    public function __construct(
        private readonly HuaweiOltCliService $cli,
        private readonly HuaweiOltSnmpService $snmp,
    ) {}

    public function createOnt(string $serial, string $profile, string $description): array
    {
        $template = $this->template($profile);
        $this->validateDescription($description);
        $candidate = null;

        foreach ($this->snmp->discoveredOnts() as $discovered) {
            if (($discovered['serial'] ?? null) === $serial) {
                $candidate = $discovered;
                break;
            }
        }

        if ($candidate === null) {
            throw new RuntimeException('The selected serial is no longer present in Huawei ONT discovery.');
        }

        $ponIndex = (string) ($candidate['pon_index'] ?? '');
        $pon = $this->pon($ponIndex);
        $ontId = $this->snmp->nextAvailableOntId($ponIndex);
        [$frame, $slot, $port] = $this->parsePon($pon);

        $ontOutputs = $this->cli->execute([
            'enable',
            'config',
            "interface gpon {$frame}/{$slot}",
            sprintf(
                'ont add %d %d sn-auth %s omci ont-lineprofile-id %d ont-srvprofile-id %d desc %s',
                $port,
                $ontId,
                $serial,
                (int) $template['line_profile_id'],
                (int) $template['service_profile_id'],
                $description,
            ),
        ], true);
        $this->verifyOntWasAdded($port, $ontId, $ontOutputs);

        try {
            $this->createNamedServicePorts($pon, $ontId, $template, $description, newOnt: true);
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "ONT {$ontId} was added, but creating its service port(s) failed. Inspect the OLT before retrying: "
                .$exception->getMessage(),
                previous: $exception,
            );
        }

        return ['ont_id' => $ontId, 'pon' => $pon, 'pon_index' => $ponIndex];
    }

    public function addServicePorts(
        string $ponIndex,
        int $ontId,
        string $profile,
        string $servicePortName,
        ?int $vlan = null,
        ?int $manualStartingServicePortId = null,
    ): array {
        $pon = $this->pon($ponIndex);
        $template = $this->template($profile);
        $vlans = $this->servicePortVlans($template, $vlan);

        if ($manualStartingServicePortId === null) {
            $manualStartingServicePortId = $this->nextAvailableServicePortId(count($vlans));
        }

        $this->validateManualServicePortRange($manualStartingServicePortId, count($vlans));
        $commands = $this->servicePortCommands($pon, $ontId, $template, $vlan, $manualStartingServicePortId);
        $existingPorts = $this->servicePortsForOnt($pon, $ontId);
        $this->assertManualServicePortIdsAvailable($existingPorts, $manualStartingServicePortId, count($vlans));

        try {
            $this->createNamedServicePorts(
                $pon,
                $ontId,
                $template,
                $servicePortName,
                $vlan,
                manualStartingServicePortId: $manualStartingServicePortId,
                existingPorts: $existingPorts,
            );
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                'Creating or naming service port(s) may have partially succeeded. Inspect the OLT before retrying: '
                .$exception->getMessage(),
                previous: $exception,
            );
        }

        return $commands;
    }

    private function createNamedServicePorts(
        string $pon,
        int $ontId,
        array $template,
        ?string $name,
        ?int $vlan = null,
        bool $newOnt = false,
        ?int $manualStartingServicePortId = null,
        ?array $existingPorts = null,
    ): array {
        if ($name !== null) {
            $this->validateServicePortName($name);
        }

        $vlans = $this->servicePortVlans($template, $vlan);
        $this->validateManualServicePortRange($manualStartingServicePortId, count($vlans));
        $existingPorts = $existingPorts ?? ($newOnt ? [] : $this->servicePortsForOnt($pon, $ontId));

        if ($newOnt && $manualStartingServicePortId === null) {
            $manualStartingServicePortId = $this->nextAvailableServicePortId(count($vlans));
        }

        $existingIds = array_column($existingPorts, 'id');

        $this->cli->execute(
            array_merge(
                ['enable', 'config'],
                $this->servicePortCommands($pon, $ontId, $template, $vlan, $manualStartingServicePortId),
            ),
            true,
        );

        $createdPorts = array_filter(
            $this->servicePortsForOnt($pon, $ontId),
            fn (array $port): bool => ! in_array($port['id'], $existingIds, true),
        );
        $descriptionCommands = [];
        $createdPortIds = [];

        foreach ($vlans as $offset => $serviceVlan) {
            $expectedId = $manualStartingServicePortId === null
                ? null
                : $manualStartingServicePortId + $offset;
            $matchingPorts = array_values(array_filter(
                $createdPorts,
                fn (array $port): bool => $port['vlan'] === (int) $serviceVlan
                    && ($expectedId === null || $port['id'] === $expectedId),
            ));

            if (count($matchingPorts) !== 1) {
                throw new RuntimeException(
                    "Could not identify exactly one newly created service port for VLAN {$serviceVlan}."
                );
            }

            $createdPortIds[] = $matchingPorts[0]['id'];

            if ($name !== null) {
                $descriptionCommands[] = sprintf(
                    'service-port desc %d description "%s"',
                    $matchingPorts[0]['id'],
                    $name,
                );
            }
        }

        if ($descriptionCommands !== []) {
            $this->cli->execute(array_merge(['enable', 'config'], $descriptionCommands), true);
        }

        return $createdPortIds;
    }

    private function assertManualServicePortIdsAvailable(
        array $existingPorts,
        int $startingId,
        int $count,
    ): void {
        $existingIds = array_column($existingPorts, 'id');

        for ($offset = 0; $offset < $count; $offset++) {
            $requestedId = $startingId + $offset;
            if (in_array($requestedId, $existingIds, true)) {
                throw new RuntimeException(
                    "Manual service-port ID {$requestedId} is already assigned to this ONT."
                );
            }
        }
    }

    private function servicePortsForOnt(string $pon, int $ontId): array
    {
        try {
            $outputs = $this->cli->execute([
                'enable',
                "display service-port port {$pon} ont {$ontId}",
            ], true);
        } catch (RuntimeException $exception) {
            if (preg_match('/Failure:\s*No service virtual port can be operated\b/i', $exception->getMessage()) === 1) {
                return [];
            }

            throw $exception;
        }

        $lastOutputIndex = array_key_last($outputs);
        $output = $lastOutputIndex === null ? '' : (string) $outputs[$lastOutputIndex];
        $ports = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d+)\s+\S+\s+gpon\b/i', $line, $matches) === 1) {
                $ports[] = ['id' => (int) $matches[1], 'vlan' => (int) $matches[2]];
            }
        }

        return $ports;
    }

    public function updateOnt(string $ponIndex, int $ontId, string $description): void
    {
        $this->validateDescription($description);
        $servicePorts = $this->snmp->servicePortsForOnt($ponIndex, $ontId);
        $updatedServicePorts = [];

        try {
            $this->snmp->updateOntDescription($ponIndex, $ontId, $description);

            foreach ($servicePorts as $servicePortId) {
                $this->snmp->updateServicePortDescription($servicePortId, $ponIndex, $ontId, $description);
                $updatedServicePorts[] = $servicePortId;
            }
        } catch (RuntimeException $exception) {
            $progress = $updatedServicePorts === []
                ? ''
                : ' Service port(s) '.implode(', ', $updatedServicePorts).' were already updated.';

            throw new RuntimeException(
                "The ONT description was not saved to the database because the Huawei OLT description update did not complete."
                    .$progress.' The OLT may have a partial description update: '.$exception->getMessage(),
                previous: $exception,
            );
        }
    }

    public function deleteOnt(string $ponIndex, int $ontId): void
    {
        $servicePorts = $this->snmp->servicePortsForOnt($ponIndex, $ontId);
        $deletedServicePorts = [];

        try {
            foreach ($servicePorts as $servicePortId) {
                $this->snmp->deleteServicePort($servicePortId, $ponIndex, $ontId);
                $deletedServicePorts[] = $servicePortId;
            }
        } catch (RuntimeException $exception) {
            $progress = $deletedServicePorts === []
                ? ''
                : ' Service port(s) '.implode(', ', $deletedServicePorts).' were already deleted.';

            throw new RuntimeException(
                "Could not delete all service ports for ONT {$ontId}. The ONT and its database record were retained."
                    .$progress.' '.$exception->getMessage(),
                previous: $exception,
            );
        }

        try {
            $this->snmp->deleteOnt($ponIndex, $ontId);
        } catch (RuntimeException $exception) {
            $progress = $deletedServicePorts === []
                ? ''
                : ' Service port(s) '.implode(', ', $deletedServicePorts).' were deleted.';

            throw new RuntimeException(
                "The ONT and its database record were retained because Huawei ONT deletion could not be confirmed."
                    .$progress.' '.$exception->getMessage(),
                previous: $exception,
            );
        }
    }

    public function updateServicePort(
        int $servicePortId,
        string $ponIndex,
        int $ontId,
        string $profile,
    ): int {
        if ($servicePortId < 1 || $ontId < 0 || $ontId > 127) {
            throw new RuntimeException('The service-port ID or ONT ID is outside the supported range.');
        }

        $pon = $this->pon($ponIndex);
        $template = $this->template($profile);
        $vlan = isset($template['vlan'])
            ? (int) $template['vlan']
            : $this->snmp->servicePortVlan($servicePortId, $ponIndex, $ontId);
        $this->servicePortVlans($template, $vlan);
        $lineProfileId = $this->profileId($template, 'line_profile_id');
        $serviceProfileId = $this->profileId($template, 'service_profile_id');
        $this->snmp->deleteServicePort($servicePortId, $ponIndex, $ontId);

        try {
            $this->updateOntProfiles($pon, $ontId, $lineProfileId, $serviceProfileId);
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "Service port {$servicePortId} was deleted, but ONT {$ontId} profile update failed; the service port was not recreated. Inspect the OLT before retrying: "
                    .$exception->getMessage(),
                previous: $exception,
            );
        }

        try {
            $createdPortIds = $this->createNamedServicePorts(
                $pon,
                $ontId,
                $template,
                null,
                $vlan,
            );
        } catch (RuntimeException $exception) {
            throw new RuntimeException(
                "Service port {$servicePortId} was deleted and ONT profile commands completed, but CLI replacement creation may have partially succeeded. Inspect the OLT before retrying: "
                    .$exception->getMessage(),
                previous: $exception,
            );
        }

        if (count($createdPortIds) !== 1) {
            throw new RuntimeException(
                "Service port {$servicePortId} was deleted, but exactly one replacement could not be confirmed. Inspect the OLT before retrying."
            );
        }

        return (int) $createdPortIds[0];
    }

    private function updateOntProfiles(string $pon, int $ontId, int $lineProfileId, int $serviceProfileId): void
    {
        [$frame, $slot, $port] = $this->parsePon($pon);

        foreach ([
            'ont-lineprofile-id' => $lineProfileId,
            'ont-srvprofile-id' => $serviceProfileId,
        ] as $parameter => $profileId) {
            $command = sprintf('ont modify %d %d %s %d', $port, $ontId, $parameter, $profileId);

            try {
                $this->cli->execute([
                    'enable',
                    'config',
                    "interface gpon {$frame}/{$slot}",
                    $command,
                ], true);
            } catch (RuntimeException $exception) {
                if (preg_match('/Failure:\s*Make configuration repeatedly\b/i', $exception->getMessage()) !== 1) {
                    throw $exception;
                }

                Log::info('Huawei OLT reports the requested ONT profile is already configured.', [
                    'pon' => $pon,
                    'ont_id' => $ontId,
                    'parameter' => $parameter,
                    'profile_id' => $profileId,
                ]);
            }
        }
    }

    private function profileId(array $template, string $key): int
    {
        $profileId = filter_var($template[$key] ?? null, FILTER_VALIDATE_INT);

        if ($profileId === false || $profileId < 0) {
            throw new RuntimeException("The selected Huawei profile has no valid {$key}.");
        }

        return $profileId;
    }

    public function deleteServicePort(int $servicePortId, string $ponIndex, int $ontId): void
    {
        if ($servicePortId < 1 || $ontId < 0 || $ontId > 127) {
            throw new RuntimeException('The service-port ID or ONT ID is outside the supported range.');
        }

        $this->pon($ponIndex);
        $this->snmp->deleteServicePort($servicePortId, $ponIndex, $ontId);
    }

    private function verifyOntWasAdded(int $port, int $ontId, array $cliOutputs): void
    {
        $output = implode("\n", $cliOutputs);
        $hasSuccess = preg_match(
            '/Number of ONTs that can be added:\s*\d+\s*,\s*success:\s*1\b/i',
            $output,
        ) === 1;
        $hasAssignedOnt = preg_match(
            '/PortID\s*:\s*'.preg_quote((string) $port, '/').'\s*,\s*ONTID\s*:\s*'.preg_quote((string) $ontId, '/').'\b/i',
            $output,
        ) === 1;

        if (! $hasSuccess || ! $hasAssignedOnt) {
            throw new RuntimeException(
                "The Huawei OLT did not confirm ONT {$ontId} on GPON port {$port}. No service ports were attempted."
                .$this->cliResponse($cliOutputs),
            );
        }
    }

    private function cliResponse(array $outputs): string
    {
        $lastOutputIndex = array_key_last($outputs);
        $response = trim((string) ($lastOutputIndex === null ? '' : $outputs[$lastOutputIndex]));

        return $response === '' ? '' : ' OLT response: '.substr($response, 0, 1000);
    }

    private function servicePortCommands(
        string $pon,
        int $ontId,
        array $template,
        ?int $vlan = null,
        ?int $manualStartingServicePortId = null,
    ): array
    {
        $vlans = $this->servicePortVlans($template, $vlan);

        $commands = [];

        foreach ($vlans as $offset => $serviceVlan) {
            $command = $manualStartingServicePortId === null
                ? 'service-port vlan '
                : sprintf('service-port %d vlan ', $manualStartingServicePortId + $offset);
            $commands[] = sprintf(
                $command.'%d gpon %s ont %d gemport %d multi-service user-vlan %s tag-transform %s',
                (int) $serviceVlan,
                $pon,
                $ontId,
                (int) $template['gemport'],
                (string) $this->servicePortUserVlan($template, (int) $serviceVlan),
                (string) $template['tag_transform'],
            );
        }

        return $commands;
    }

    private function servicePortUserVlan(array $template, int $serviceVlan): int|string
    {
        if (isset($template['user_vlans']) && is_array($template['user_vlans'])) {
            $userVlan = $template['user_vlans'][$serviceVlan] ?? null;
        } else {
            $userVlan = $template['user_vlan'] ?? null;
        }

        if (! is_int($userVlan) && ! is_string($userVlan)) {
            throw new RuntimeException("No valid user VLAN is configured for service VLAN {$serviceVlan}.");
        }

        return $userVlan;
    }

    private function nextAvailableServicePortId(int $count): int
    {
        $usedIds = [];

        foreach ($this->snmp->servicePorts() as $servicePort) {
            if (isset($servicePort['id']) && is_int($servicePort['id'])) {
                $usedIds[$servicePort['id']] = true;
            }
        }

        $lastStart = 32767 - $count + 1;

        for ($start = 1; $start <= $lastStart; $start++) {
            $available = true;

            for ($offset = 0; $offset < $count; $offset++) {
                if (isset($usedIds[$start + $offset])) {
                    $available = false;
                    $start += $offset;
                    break;
                }
            }

            if ($available) {
                return $start;
            }
        }

        throw new RuntimeException("No contiguous range of {$count} service-port IDs is available.");
    }

    private function validateManualServicePortRange(?int $startingId, int $count): void
    {
        if ($startingId === null) {
            return;
        }

        if ($startingId < 1 || $startingId > 32767 - ($count - 1)) {
            throw new RuntimeException('The manual service-port ID range is invalid.');
        }
    }

    private function servicePortVlans(array $template, ?int $vlan): array
    {
        $vlans = $template['vlans'] ?? [$template['vlan']];

        if ($vlan === null) {
            return $vlans;
        }

        if (! in_array($vlan, $vlans, true)) {
            throw new RuntimeException('The VLAN must match the selected provisioning profile.');
        }

        return [$vlan];
    }

    private function template(string $profile): array
    {
        $templates = (array) config('huawei_olt.service_templates', []);
        $template = $templates[$profile] ?? null;

        if (! is_array($template)) {
            throw new RuntimeException('The selected Huawei provisioning profile is not configured.');
        }

        return $template;
    }

    private function pon(string $ponIndex): string
    {
        $ports = (array) config('huawei_olt.pon_ports', []);
        $pon = $ports[$ponIndex] ?? null;

        if (! is_string($pon)) {
            throw new RuntimeException('The selected PON port is not configured for Huawei provisioning.');
        }

        $this->parsePon($pon);

        return $pon;
    }

    private function parsePon(string $pon): array
    {
        if (preg_match('/^(\d+)\/(\d+)\/(\d+)$/', $pon, $matches) !== 1) {
            throw new RuntimeException('The configured Huawei PON port must use frame/slot/port format.');
        }

        return [(int) $matches[1], (int) $matches[2], (int) $matches[3]];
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

    private function validateServicePortName(string $name): void
    {
        if (
            $name === ''
            || strlen($name) > 32
            || preg_match('/^[A-Za-z0-9 _.-]+$/', $name) !== 1
        ) {
            throw new RuntimeException('Service-port names may contain up to 32 letters, numbers, spaces, dots, underscores, or hyphens.');
        }
    }

    private function unsupported(string $operation): never
    {
        throw new RuntimeException(
            "{$operation} is disabled until its exact MA5800 CLI syntax is verified for this OLT."
        );
    }
}
