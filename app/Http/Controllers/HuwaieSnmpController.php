<?php

namespace App\Http\Controllers;

use App\Models\HuaweiOnt;
use App\Services\HuaweiOltProvisioningService;
use App\Services\HuaweiOltSnmpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class HuwaieSnmpController extends Controller
{
    public function index(HuaweiOltSnmpService $snmp): View
    {
        return view('olt.dashboard', $this->dashboardData($snmp));
    }

    public function saveOltConfiguration(HuaweiOltSnmpService $snmp): RedirectResponse
    {
        try {
            $snmp->saveConfiguration();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT configuration save failed.', [
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors([
                'huawei_olt' => 'OLT configuration save could not be confirmed: '.$exception->getMessage(),
            ]);
        }

        return back()->with(
            'status',
            'Huawei OLT accepted the save request. Saving may take several minutes.',
        );
    }

    public function addOnt(HuaweiOltSnmpService $snmp): View
    {
        $data = $this->dashboardData($snmp);
        $data['title'] = 'Add ONT';
        $data['onts'] = HuaweiOnt::query()
            ->orderBy('pon_index')
            ->orderBy('ont_id')
            ->get()
            ->map(fn (HuaweiOnt $ont): array => [
                'id' => (string) $ont->ont_id,
                'pon_index' => $ont->pon_index,
                'pon' => $ont->pon,
                'description' => $ont->description,
                'serial' => $ont->serial,
                'status' => $ont->status,
                'rx_power' => $ont->rx_power,
                'last_activity' => $ont->last_activity,
            ])
            ->all();

        return view('olt.addhuwaieont', $data);
    }

    public function refreshOnts(HuaweiOltSnmpService $snmp): RedirectResponse
    {
        try {
            $snapshot = $snmp->dashboard();
            $onts = $snapshot['onts'] ?? null;

            if (! is_array($onts)) {
                throw new RuntimeException('The Huawei OLT did not return a valid registered ONT list.');
            }

            DB::transaction(function () use ($onts): void {
                $assignedUsers = HuaweiOnt::query()
                    ->whereNotNull('user_id')
                    ->get(['pon_index', 'ont_id', 'serial', 'user_id'])
                    ->mapWithKeys(fn (HuaweiOnt $ont): array => [
                        $this->ontAssignmentKey([
                            'id' => $ont->ont_id,
                            'pon_index' => $ont->pon_index,
                            'serial' => $ont->serial,
                        ]) => $ont->user_id,
                    ]);

                HuaweiOnt::query()->delete();

                foreach ($onts as $ont) {
                    $identity = [
                        'id' => $ont['id'],
                        'pon_index' => $ont['pon_index'],
                        'serial' => $ont['serial'] ?? null,
                    ];

                    HuaweiOnt::query()->create([
                        'pon_index' => (string) $ont['pon_index'],
                        'ont_id' => (int) $ont['id'],
                        'pon' => (string) $ont['pon'],
                        'description' => $ont['description'] ?? null,
                        'serial' => $ont['serial'] ?? null,
                        'status' => (string) $ont['status'],
                        'rx_power' => $ont['rx_power'] ?? null,
                        'last_activity' => $ont['last_activity'] ?? null,
                        'user_id' => $assignedUsers->get($this->ontAssignmentKey($identity)),
                    ]);
                }
            });
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT refresh failed.', [
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors(['huawei_olt' => 'ONTs could not be refreshed: '.$exception->getMessage()]);
        }

        return back()->with('status', count($onts).' registered ONT(s) saved from the Huawei OLT.');
    }

    private function ontAssignmentKey(array $ont): string
    {
        $serial = trim((string) ($ont['serial'] ?? ''));

        return $serial !== ''
            ? 'serial:'.strtoupper($serial)
            : 'location:'.$ont['pon_index'].'|'.(int) $ont['id'];
    }

    public function refreshOntRxPower(Request $request, HuaweiOltSnmpService $snmp): RedirectResponse
    {
        $validated = $request->validate([
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
        ]);
        $ont = HuaweiOnt::query()
            ->where('pon_index', $validated['pon_index'])
            ->where('ont_id', $validated['ont_id'])
            ->firstOrFail();

        try {
            $rxPower = $snmp->ontRxPower($ont->pon_index, (int) $ont->ont_id);
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT RX power refresh failed.', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors(['huawei_olt' => 'Optical RX power could not be refreshed: '.$exception->getMessage()]);
        }

        if ($rxPower === null) {
            return back()->withErrors([
                'huawei_olt' => 'The Huawei OLT returned no valid optical RX power for this ONT.',
            ]);
        }

        $ont->update(['rx_power' => $rxPower]);

        return back()->with('status', "Optical RX power for ONT {$ont->ont_id} updated to {$rxPower}.");
    }

    public function editService(): View
    {
        return view('olt.addhuwaieservice', [
            'title' => 'Edit Service',
            'serviceTemplates' => config('huawei_olt.service_templates', []),
        ]);
    }

    public function servicePorts(HuaweiOltSnmpService $snmp): View
    {
        $servicePorts = [];
        $snmpError = null;

        try {
            $servicePorts = $snmp->servicePorts();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT service-port list could not be retrieved.', [
                'error' => $exception->getMessage(),
            ]);
            $snmpError = 'Service ports could not be retrieved: '.$exception->getMessage();
        }

        return view('olt.serviceports', [
            'title' => 'Service-Port',
            'servicePorts' => $servicePorts,
            'snmpError' => $snmpError,
        ]);
    }

    public function updateServicePortStatus(
        Request $request,
        HuaweiOltSnmpService $snmp,
    ): RedirectResponse
    {
        $validated = $request->validate([
            'service_port_id' => ['required', 'integer', 'min:1'],
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'action' => ['required', Rule::in(['activate', 'deactivate'])],
        ]);

        try {
            $snmp->setServicePortAdminStatus(
                (int) $validated['service_port_id'],
                $validated['pon_index'],
                (int) $validated['ont_id'],
                $validated['action'] === 'activate',
            );
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT service-port status update failed.', [
                'service_port_id' => $validated['service_port_id'],
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors([
                'huawei_olt' => 'Service port status could not be updated: '.$exception->getMessage(),
            ]);
        }

        $status = $validated['action'] === 'activate' ? 'activated' : 'deactivated';

        return back()->with('status', "Service port {$validated['service_port_id']} was {$status}.");
    }

    private function dashboardData(HuaweiOltSnmpService $snmp): array
    {
        $title = 'Dashboard';
        $snmpError = null;
        $dashboard = [
            'olt' => [
                'name' => 'Huawei MA5800 X2',
                'description' => null,
                'status' => 'Unavailable',
                'uptime' => null,
            ],
            'connectedOntCount' => null,
            'activePortCount' => null,
            'onts' => [],
            'discoveredOnts' => [],
            'polledAt' => null,
        ];

        try {
            $dashboard = $snmp->dashboard();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT SNMP dashboard poll failed.', [
                'error' => $exception->getMessage(),
            ]);
            $snmpError = 'SNMP data could not be retrieved: '.$exception->getMessage();
        }

        if ($snmpError === null) {
            try {
                $dashboard['discoveredOnts'] = $snmp->discoveredOnts($dashboard['onts'] ?? []);
            } catch (RuntimeException $exception) {
                Log::warning('Huawei OLT SNMP ONT discovery failed.', [
                    'error' => $exception->getMessage(),
                ]);
                $dashboard['discoveredOnts'] = [];
            }
        }

        [$logs, $logsMessage] = $this->recentLogs();
        $serviceTemplates = config('huawei_olt.service_templates', []);
        $lineProfiles = config('huawei_olt.line_profiles', []);
        $serviceProfiles = config('huawei_olt.service_profiles', []);

        return array_merge($dashboard, compact(
            'title',
            'snmpError',
            'logs',
            'logsMessage',
            'serviceTemplates',
            'lineProfiles',
            'serviceProfiles',
        ));
    }

    public function storeOnt(Request $request, HuaweiOltProvisioningService $provisioning): RedirectResponse
    {
        $validated = $request->validate([
            'serial' => ['required', 'string', 'regex:/^[A-Z0-9]{12}$/'],
            'profile' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.service_templates', [])))],
            'description' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9 _.-]+$/'],
        ]);

        return $this->runProvisioning(function () use ($provisioning, $validated): string {
            $created = $provisioning->createOnt(
                $validated['serial'],
                $validated['profile'],
                $validated['description'],
            );

            return "ONT {$created['ont_id']} was added on PON {$created['pon']}.";
        });
    }

    public function updateOnt(Request $request, HuaweiOltProvisioningService $provisioning): RedirectResponse
    {
        $validated = $request->validate([
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'description' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9 _.-]+$/'],
        ]);
        $ont = HuaweiOnt::query()
            ->where('pon_index', $validated['pon_index'])
            ->where('ont_id', $validated['ont_id'])
            ->firstOrFail();

        return $this->runProvisioning(function () use ($provisioning, $validated, $ont): string {
            $provisioning->updateOnt(
                $ont->pon_index,
                (int) $ont->ont_id,
                $validated['description'],
            );
            $ont->update(['description' => trim($validated['description'])]);

            return 'ONT and service-port descriptions were updated on the Huawei OLT.';
        });
    }

    public function destroyOnt(Request $request, HuaweiOltProvisioningService $provisioning): RedirectResponse
    {
        $validated = $request->validate([
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'confirm' => ['accepted'],
        ]);

        return $this->runProvisioning(function () use ($provisioning, $validated): string {
            $ont = HuaweiOnt::query()
                ->where('pon_index', $validated['pon_index'])
                ->where('ont_id', $validated['ont_id'])
                ->firstOrFail();
            $provisioning->deleteOnt($ont->pon_index, (int) $ont->ont_id);
            $ont->delete();

            return 'The ONT and its service ports were deleted from the Huawei OLT and database.';
        });
    }

    public function storeServicePort(Request $request, HuaweiOltProvisioningService $provisioning): RedirectResponse
    {
        $validated = $request->validate([
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'profile' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.service_templates', [])))],
            'service_port_name' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9 _.-]+$/'],
            'service_port_number_mode' => ['required', Rule::in(['auto', 'manual'])],
            'service_port_start_id' => ['nullable', 'required_if:service_port_number_mode,manual', 'integer', 'min:1'],
            'vlan' => ['nullable', 'integer', 'between:1,4094'],
        ]);

        return $this->runProvisioning(function () use ($provisioning, $validated): string {
            $added = $provisioning->addServicePorts(
                $validated['pon_index'],
                (int) $validated['ont_id'],
                $validated['profile'],
                $validated['service_port_name'],
                isset($validated['vlan']) ? (int) $validated['vlan'] : null,
                $validated['service_port_number_mode'] === 'manual'
                    ? (int) $validated['service_port_start_id']
                    : null,
            );

            return count($added).' service port(s) added.';
        });
    }

    public function updateServicePort(Request $request, HuaweiOltProvisioningService $provisioning): RedirectResponse
    {
        $validated = $request->validate([
            'service_port_id' => ['required', 'integer', 'min:1'],
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'profile' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.service_templates', [])))],
        ]);

        return $this->runProvisioning(function () use ($provisioning, $validated): string {
            $replacementId = $provisioning->updateServicePort(
                (int) $validated['service_port_id'],
                $validated['pon_index'],
                (int) $validated['ont_id'],
                $validated['profile'],
            );

            if ($replacementId === (int) $validated['service_port_id']) {
                return "Service port {$replacementId} already matches the selected profile.";
            }

            return "ONT profiles now match the selected template; service port {$validated['service_port_id']} was recreated as {$replacementId}.";
        });
    }

    public function destroyServicePort(Request $request, HuaweiOltProvisioningService $provisioning): RedirectResponse
    {
        $validated = $request->validate([
            'service_port_id' => ['required', 'integer', 'min:1'],
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'confirm' => ['accepted'],
        ]);

        return $this->runProvisioning(function () use ($provisioning, $validated): string {
            $provisioning->deleteServicePort(
                (int) $validated['service_port_id'],
                $validated['pon_index'],
                (int) $validated['ont_id'],
            );

            return "Service port {$validated['service_port_id']} was deleted.";
        });
    }

    private function runProvisioning(callable $operation): RedirectResponse
    {
        try {
            return back()->with('status', $operation());
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT provisioning operation failed.', [
                'user_id' => auth()->id(),
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors(['huawei_olt' => $exception->getMessage()]);
        }
    }

    private function recentLogs(): array
    {
        $path = (string) config('huawei_olt.syslog.path');

        if (! is_file($path)) {
            return [[], 'No Huawei syslog messages have been received yet.'];
        }

        if (! is_readable($path)) {
            Log::warning('Huawei OLT syslog file is not readable.', ['path' => $path]);

            return [[], 'The Huawei syslog file is not readable by the web server.'];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            Log::warning('Huawei OLT syslog file could not be read.', ['path' => $path]);

            return [[], 'The Huawei syslog file could not be read.'];
        }

        $logs = [];
        foreach (array_slice(array_reverse($lines), 0, (int) config('huawei_olt.syslog.dashboard_limit', 15)) as $line) {
            $entry = ['time' => null, 'source' => null, 'message' => $line];

            if (preg_match('/^\[(?<time>[^\]]+)\]\s+(?<source>\S+)\s+(?<message>.*)$/', $line, $matches)) {
                $entry = [
                    'time' => $matches['time'],
                    'source' => $matches['source'],
                    'message' => $matches['message'],
                ];
            }

            $logs[] = $entry;
        }

        return [$logs, $logs === [] ? 'No Huawei syslog messages have been received yet.' : null];
    }
}
