<?php

namespace App\Http\Controllers;

use App\Models\HuaweiOnt;
use App\Models\HuaweiServicePort;
use App\Services\HuaweiOltProvisioningService;
use App\Services\HuaweiOltSnmpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class HuwaieSnmpController extends Controller
{
    public function index(HuaweiOltSnmpService $snmp): View
    {
        return view('olt.dashboard', $this->dashboardPageData($snmp));
    }

    public function refreshDashboardKpis(HuaweiOltSnmpService $snmp): JsonResponse
    {
        try {
            $dashboard = $snmp->ontDashboardData();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT dashboard KPI refresh failed.', [
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'OLT KPI data could not be refreshed: '.$exception->getMessage(),
            ], 503);
        }

        $summary = $this->summarizeLiveOntKpis($dashboard);
        $errors = [];
        if (! ($dashboard['rxPowerAvailable'] ?? false)) {
            $errors[] = 'Huawei ONT optical-power data could not be read.';
        }
        if (! ($dashboard['lastDownCauseAvailable'] ?? false)) {
            $errors[] = 'Huawei outage-cause data could not be read.';
        }
        $causeEightOnts = array_map(
            static fn (array $ont): string => ($ont['pon_index'] ?? '').'|'.($ont['id'] ?? ''),
            array_filter(
                $dashboard['onts'] ?? [],
                static fn (array $ont): bool => ($ont['status'] ?? null) === 'Offline'
                    && ($ont['last_down_cause'] ?? null) === 8,
            ),
        );

        return response()->json([
            'success' => true,
            'kpis' => $summary,
            'causeEightOnts' => array_values($causeEightOnts),
            'lastDownCauseAvailable' => $dashboard['lastDownCauseAvailable'] ?? false,
            'activePortCount' => $dashboard['activePortCount'],
            'portInsights' => $this->dashboardPortInsights($dashboard),
            'polledAt' => now()->format('d M Y, H:i:s'),
            'errors' => $errors,
        ]);
    }

    public function refreshDashboardDiscovery(HuaweiOltSnmpService $snmp): JsonResponse
    {
        try {
            $discoveredOnts = $snmp->discoveredOnts();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT unregistered ONT KPI refresh failed.', [
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unregistered ONTs could not be retrieved: '.$exception->getMessage(),
            ], 503);
        }

        return response()->json([
            'success' => true,
            'count' => count($discoveredOnts),
        ]);
    }

    public function refreshDashboardServicePortKpis(HuaweiOltSnmpService $snmp): JsonResponse
    {
        try {
            $disabledOnts = [];
            foreach ($snmp->servicePorts() as $servicePort) {
                if (($servicePort['admin_status_code'] ?? null) === 2) {
                    $key = ($servicePort['pon_index'] ?? '').'|'.($servicePort['ont_id'] ?? '');
                    $disabledOnts[$key] = true;
                }
            }
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT suspended ONT KPI refresh failed.', [
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Suspended ONTs could not be retrieved: '.$exception->getMessage(),
            ], 503);
        }

        return response()->json([
            'success' => true,
            'disabledOnts' => array_keys($disabledOnts),
        ]);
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

    public function addOnt(Request $request, HuaweiOltSnmpService $snmp): View
    {
        $ontFilter = match ($request->query('filter')) {
            'fiber' => 'fiber',
            'critical-signal' => 'critical-signal',
            default => null,
        };
        $data = $ontFilter === null
            ? $this->storedOntPageData()
            : $this->ontFilterPageData($snmp);
        $data['title'] = 'Add ONT';
        $data['ontsLastRefreshedAt'] = Cache::get('huawei_onts_last_refreshed_at');
        $liveOntRows = collect($data['onts'] ?? []);
        $liveOnts = $liveOntRows->keyBy(
            static fn (array $ont): string => $ont['pon_index'].'|'.$ont['id'],
        );
        $data['ontFilter'] = $ontFilter;
        $data['readOnlyOntList'] = $data['ontFilter'] === 'critical-signal';

        if ($data['readOnlyOntList']) {
            if ($data['snmpError'] === null && ($data['rxPowerAvailable'] ?? false)) {
                $this->persistLiveOntOpticalPower($liveOntRows->all());
                $data['onts'] = HuaweiOnt::query()
                    ->whereIn('pon_index', $liveOntRows->pluck('pon_index')->unique()->all())
                    ->orderBy('pon_index')
                    ->orderBy('ont_id')
                    ->get()
                    ->map(function (HuaweiOnt $ont) use ($liveOnts): ?array {
                        $live = $liveOnts->get($ont->pon_index.'|'.$ont->ont_id);
                        if (! is_array($live) || ! isset($live['rx_power'])) {
                            return null;
                        }

                        return [
                            'id' => (string) $ont->ont_id,
                            'pon_index' => $ont->pon_index,
                            'pon' => $ont->pon,
                            'description' => $ont->description,
                            'serial' => $ont->serial,
                            'status' => $live['status'] ?? $ont->status,
                            'rx_power' => $ont->rx_power,
                            'rx_power_dbm' => $this->rxPowerDbm($ont->rx_power),
                            'last_activity' => $live['last_activity'] ?? $ont->last_activity,
                            'last_down_cause' => $live['last_down_cause'] ?? null,
                        ];
                    })
                    ->filter()
                    ->values();
            } else {
                $data['onts'] = collect();
            }
        } else {
            $storedOnts = HuaweiOnt::query();
            if ($ontFilter === null) {
                $initialPonIndex = $data['initialPonIndex'] ?? null;
                $storedOnts->whereIn('pon_index', $initialPonIndex === null ? [] : [$initialPonIndex]);
            }

            $data['onts'] = $storedOnts
                ->orderBy('pon_index')
                ->orderBy('ont_id')
                ->get()
                ->map(function (HuaweiOnt $ont) use ($liveOnts): array {
                    $live = $liveOnts->get($ont->pon_index.'|'.$ont->ont_id, []);
                    $rxPower = $live['rx_power'] ?? $ont->rx_power;

                    return [
                        'id' => (string) $ont->ont_id,
                        'pon_index' => $ont->pon_index,
                        'pon' => $ont->pon,
                        'description' => $ont->description,
                        'serial' => $ont->serial,
                        'status' => $live['status'] ?? $ont->status,
                        'rx_power' => $rxPower,
                        'rx_power_dbm' => $this->rxPowerDbm($rxPower),
                        'last_activity' => $live['last_activity'] ?? $ont->last_activity,
                        'last_down_cause' => $live['last_down_cause'] ?? null,
                    ];
                });
        }

        if ($data['ontFilter'] === 'fiber') {
            $data['onts'] = $data['onts']
                ->filter(static fn (array $ont): bool => $ont['status'] === 'Offline'
                    && in_array($ont['last_down_cause'], [1, 2, 3, 4], true))
                ->values();
        } elseif ($data['ontFilter'] === 'critical-signal') {
            $data['onts'] = $data['onts']
                ->filter(static fn (array $ont): bool => $ont['status'] === 'Online'
                    && $ont['rx_power_dbm'] !== null
                    && $ont['rx_power_dbm'] < -27.5)
                ->sortBy('rx_power_dbm')
                ->values();
        }
        $data['onts'] = $data['onts']->all();

        return view('olt.addhuwaieont', $data);
    }

    public function fetchDiscoveredOnts(HuaweiOltSnmpService $snmp): JsonResponse
    {
        try {
            $discoveredOnts = $snmp->discoveredOnts();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT discovery request failed.', [
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'New ONTs could not be fetched: '.$exception->getMessage(),
            ], 502);
        }

        return response()->json([
            'success' => true,
            'count' => count($discoveredOnts),
            'rows_html' => view('olt.partials.discovered-ont-rows', [
                'discoveredOnts' => $discoveredOnts,
                'serviceTemplates' => config('huawei_olt.service_templates', []),
            ])->render(),
        ]);
    }

    public function fetchOntsForPon(string $ponIndex): JsonResponse
    {
        if (! array_key_exists($ponIndex, (array) config('huawei_olt.pon_ports', []))) {
            return response()->json([
                'success' => false,
                'message' => 'The selected PON port is not configured for Huawei OLT.',
            ], 404);
        }

        $onts = HuaweiOnt::query()
            ->where('pon_index', $ponIndex)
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
                'rx_power_dbm' => $this->rxPowerDbm($ont->rx_power),
                'last_activity' => $ont->last_activity,
                'last_down_cause' => $ont->last_down_cause,
            ])
            ->all();

        return response()->json([
            'success' => true,
            'count' => count($onts),
            'pon_index' => $ponIndex,
            'rows_html' => view('olt.partials.ont-rows', [
                'onts' => $onts,
                'readOnly' => false,
            ])->render(),
        ]);
    }

    private function storedOntPageData(): array
    {
        $configuredPonIndexes = array_map(
            'strval',
            array_keys((array) config('huawei_olt.pon_ports', [])),
        );
        $onlinePonIndexes = HuaweiOnt::query()
            ->where('status', 'Online')
            ->distinct()
            ->pluck('pon_index')
            ->map(static fn ($ponIndex): string => (string) $ponIndex)
            ->all();
        $activePonIndexes = array_values(array_intersect($configuredPonIndexes, $onlinePonIndexes));
        $initialPonIndex = $activePonIndexes[0] ?? null;

        $storedOnts = HuaweiOnt::query()
            ->whereIn('pon_index', $initialPonIndex === null ? [] : [$initialPonIndex])
            ->orderBy('ont_id')
            ->get();

        return [
            'title' => 'Add ONT',
            'snmpError' => null,
            'activePonIndexes' => $activePonIndexes,
            'initialPonIndex' => $initialPonIndex,
            'discoveredOnts' => [],
            'onts' => $storedOnts->map(function (HuaweiOnt $ont): array {
                return [
                    'id' => (string) $ont->ont_id,
                    'pon_index' => $ont->pon_index,
                    'pon' => $ont->pon,
                    'description' => $ont->description,
                    'serial' => $ont->serial,
                    'status' => $ont->status,
                    'rx_power' => $ont->rx_power,
                    'rx_power_dbm' => $this->rxPowerDbm($ont->rx_power),
                    'last_activity' => $ont->last_activity,
                    'last_down_cause' => $ont->last_down_cause,
                ];
            })->all(),
            'polledAt' => null,
            'serviceTemplates' => config('huawei_olt.service_templates', []),
            'lineProfiles' => config('huawei_olt.line_profiles', []),
            'serviceProfiles' => config('huawei_olt.service_profiles', []),
        ];
    }

    private function persistLiveOntOpticalPower(array $liveOnts): void
    {
        $ponIndexes = array_values(array_unique(array_filter(array_map(
            static fn (array $ont): string => (string) ($ont['pon_index'] ?? ''),
            $liveOnts,
        ))));

        if ($ponIndexes === []) {
            return;
        }

        $storedOntsByKey = HuaweiOnt::query()
            ->whereIn('pon_index', $ponIndexes)
            ->get(['pon_index', 'ont_id', 'pon', 'status'])
            ->mapWithKeys(static fn (HuaweiOnt $ont): array => [
                $ont->pon_index.'|'.$ont->ont_id => [
                    'pon' => $ont->pon,
                    'status' => $ont->status,
                ],
            ]);

        $updatedAt = now();
        $updates = [];
        $criticalCauseUpdates = [];
        foreach ($liveOnts as $ont) {
            $key = ($ont['pon_index'] ?? '').'|'.($ont['id'] ?? '');
            if (! $storedOntsByKey->has($key) || ! isset($ont['rx_power'])) {
                continue;
            }

            $storedOnt = $storedOntsByKey[$key];
            $updates[] = [
                'pon_index' => (string) $ont['pon_index'],
                'ont_id' => (int) $ont['id'],
                'pon' => $storedOnt['pon'],
                'status' => $storedOnt['status'],
                'rx_power' => $ont['rx_power'],
                'updated_at' => $updatedAt,
            ];

            $rxPowerDbm = $this->rxPowerDbm($ont['rx_power']);
            if (
                ($ont['status'] ?? null) === 'Online'
                && $rxPowerDbm !== null
                && $rxPowerDbm < -27.5
                && isset($ont['last_down_cause'])
            ) {
                $criticalCauseUpdates[] = [
                    'pon_index' => (string) $ont['pon_index'],
                    'ont_id' => (int) $ont['id'],
                    'pon' => $storedOnt['pon'],
                    'status' => $storedOnt['status'],
                    'last_down_cause' => $ont['last_down_cause'],
                    'updated_at' => $updatedAt,
                ];
            }
        }

        if ($updates !== []) {
            HuaweiOnt::upsert($updates, ['pon_index', 'ont_id'], ['rx_power', 'updated_at']);
        }

        if ($criticalCauseUpdates !== []) {
            HuaweiOnt::upsert(
                $criticalCauseUpdates,
                ['pon_index', 'ont_id'],
                ['last_down_cause', 'updated_at'],
            );
        }
    }

    public function refreshOnts(HuaweiOltSnmpService $snmp): RedirectResponse
    {
        try {
            $count = $this->syncRegisteredOnts($snmp);
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT refresh failed.', [
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors(['huawei_olt' => 'ONTs could not be refreshed: '.$exception->getMessage()]);
        }

        return back()->with('status', $count.' registered ONT(s) saved from the Huawei OLT.');
    }

    public function syncRegisteredOnts(HuaweiOltSnmpService $snmp): int
    {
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

        Cache::forever('huawei_onts_last_refreshed_at', now()->toDateTimeString());

        return count($onts);
    }

    private function ontAssignmentKey(array $ont): string
    {
        $serial = trim((string) ($ont['serial'] ?? ''));

        return $serial !== ''
            ? 'serial:'.strtoupper($serial)
            : 'location:'.$ont['pon_index'].'|'.(int) $ont['id'];
    }

    public function refreshOntRxPower(Request $request, HuaweiOltSnmpService $snmp): JsonResponse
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
            $telemetry = $snmp->ontTelemetry($ont->pon_index, (int) $ont->ont_id);
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT telemetry refresh failed.', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'ONT telemetry could not be refreshed: '.$exception->getMessage(),
            ], 502);
        }

        $updates = [
            'status' => $telemetry['status'],
            'last_activity' => now()->toDateTimeString(),
        ];
        foreach (['rx_power', 'last_down_cause'] as $field) {
            if ($telemetry[$field] !== null) {
                $updates[$field] = $telemetry[$field];
            }
        }

        $ont->update($updates);
        $description = trim((string) $ont->description);
        $description = $description !== '' ? $description : 'ONT';
        $opticalPower = $ont->rx_power ?? 'unavailable';

        return response()->json([
            'success' => true,
            'message' => "{$description} ({$ont->pon} - {$ont->ont_id}) successfully refreshed with optical power {$opticalPower}.",
            'ont' => [
                'status' => $ont->status,
                'rx_power' => $ont->rx_power,
                'last_activity' => $ont->last_activity,
                'last_down_cause' => $ont->last_down_cause,
            ],
        ]);
    }

    public function rebootOnt(Request $request, HuaweiOltSnmpService $snmp): JsonResponse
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
            $snmp->rebootOnt($ont->pon_index, (int) $ont->ont_id);
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT reboot request failed.', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'The ONT reboot request failed: '.$exception->getMessage(),
            ], 502);
        }

        Log::info('Huawei OLT accepted an ONT reboot request.', [
            'pon_index' => $ont->pon_index,
            'ont_id' => $ont->ont_id,
            'user_id' => $request->user()?->getAuthIdentifier(),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Reboot request for ONT {$ont->ont_id} on PON {$ont->pon} was accepted by the OLT.",
        ]);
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
        $activePonIndexes = null;
        $snmpError = null;
        try {
            $activePonIndexes = $snmp->activePonIndexes();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT PON status could not be retrieved on the service-ports page.', [
                'error' => $exception->getMessage(),
            ]);
            $snmpError = 'PON status could not be retrieved: '.$exception->getMessage();
        }

        $configuredPonIndexes = array_map(
            'strval',
            array_keys((array) config('huawei_olt.pon_ports', [])),
        );
        $activeConfiguredPonIndexes = is_array($activePonIndexes)
            ? array_values(array_intersect($configuredPonIndexes, $activePonIndexes))
            : null;
        $initialPonIndex = $activeConfiguredPonIndexes[0]
            ?? ($activeConfiguredPonIndexes === null ? ($configuredPonIndexes[0] ?? null) : null);

        $servicePorts = HuaweiServicePort::query()
            ->whereIn('pon_index', $initialPonIndex === null ? [] : [$initialPonIndex])
            ->orderBy('service_port_id')
            ->get()
            ->map(fn (HuaweiServicePort $port): array => $this->servicePortData($port))
            ->all();

        return view('olt.serviceports', [
            'title' => 'Service-Port',
            'servicePorts' => $servicePorts,
            'snmpError' => $snmpError,
            'activePonIndexes' => $activeConfiguredPonIndexes,
            'initialPonIndex' => $initialPonIndex,
            'servicePortsFetchedAt' => HuaweiServicePort::query()->max('updated_at'),
        ]);
    }

    public function servicePortsForPon(string $ponIndex): JsonResponse
    {
        if (! array_key_exists($ponIndex, (array) config('huawei_olt.pon_ports', []))) {
            return response()->json([
                'success' => false,
                'message' => 'The selected PON port is not configured for Huawei OLT.',
            ], 404);
        }

        $servicePorts = HuaweiServicePort::query()
            ->where('pon_index', $ponIndex)
            ->orderBy('service_port_id')
            ->get()
            ->map(fn (HuaweiServicePort $port): array => $this->servicePortData($port))
            ->all();

        return response()->json([
            'success' => true,
            'count' => count($servicePorts),
            'pon_index' => $ponIndex,
            'rows_html' => view('olt.partials.service-port-rows', [
                'servicePorts' => $servicePorts,
            ])->render(),
        ]);
    }

    private function servicePortData(HuaweiServicePort $port): array
    {
        return [
            'id' => $port->service_port_id,
            'pon' => $port->pon,
            'pon_index' => $port->pon_index,
            'ont_id' => $port->ont_id,
            'flow_type' => $port->flow_type,
            'vlan' => $port->vlan,
            'user_vlan' => $port->user_vlan,
            'tag_transform' => $port->tag_transform,
            'description' => $port->description,
            'admin_status' => $port->admin_status,
            'admin_status_code' => $port->admin_status_code,
            'oper_status' => $port->oper_status,
            'status' => $port->status,
        ];
    }

    public function refreshServicePorts(HuaweiOltSnmpService $snmp): RedirectResponse
    {
        try {
            $count = $this->syncServicePorts($snmp);
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT service-port refresh failed.', [
                'error' => $exception->getMessage(),
            ]);

            return back()->withErrors([
                'huawei_olt' => 'Service ports could not be fetched: '.$exception->getMessage(),
            ]);
        }

        return back()->with(
            'status',
            $count.' service port(s) fetched from the Huawei OLT and saved.',
        );
    }

    public function syncServicePorts(HuaweiOltSnmpService $snmp): int
    {
        $servicePorts = $snmp->servicePorts();
        $this->storeServicePortRows($servicePorts, removeMissing: true);

        return count($servicePorts);
    }

    private function storeServicePortRows(array $servicePorts, bool $removeMissing = false): void
    {
        $now = now();
        $ids = [];

        DB::transaction(function () use ($servicePorts, $now, $removeMissing, &$ids): void {
            foreach ($servicePorts as $servicePort) {
                $id = (int) $servicePort['id'];
                $ids[] = $id;

                HuaweiServicePort::query()->updateOrCreate(
                    ['service_port_id' => $id],
                    [
                        'pon' => $servicePort['pon'],
                        'pon_index' => $servicePort['pon_index'],
                        'ont_id' => (int) $servicePort['ont_id'],
                        'flow_type' => $servicePort['flow_type'],
                        'vlan' => (int) $servicePort['vlan'],
                        'user_vlan' => (string) $servicePort['user_vlan'],
                        'tag_transform' => $servicePort['tag_transform'],
                        'description' => $servicePort['description'] !== '' ? $servicePort['description'] : null,
                        'admin_status' => $servicePort['admin_status'],
                        'admin_status_code' => $servicePort['admin_status_code'] ?? null,
                        'oper_status' => $servicePort['oper_status'],
                        'status' => $servicePort['status'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            }

            if (! $removeMissing) {
                return;
            }

            if ($ids === []) {
                HuaweiServicePort::query()->delete();
            } else {
                HuaweiServicePort::query()
                    ->whereNotIn('service_port_id', $ids)
                    ->delete();
            }
        });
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
        HuaweiServicePort::query()
            ->where('service_port_id', (int) $validated['service_port_id'])
            ->update([
                'admin_status' => $validated['action'] === 'activate' ? 'Active' : 'Not in service',
                'status' => $validated['action'] === 'activate' ? 'Active' : 'Not in service',
            ]);

        return back()->with('status', "Service port {$validated['service_port_id']} was {$status}.");
    }

    private function dashboardPageData(HuaweiOltSnmpService $snmp): array
    {
        $dashboard = [
            'olt' => [
                'name' => 'Huawei MA5800 X2',
                'description' => null,
                'status' => 'Unavailable',
                'uptime' => null,
                'temperature' => null,
            ],
            'connectedOntCount' => null,
            'activePortCount' => null,
            'activePonIndexes' => [],
            'onts' => [],
            'discoveredOnts' => [],
            'polledAt' => null,
        ];
        $snmpError = null;

        try {
            $dashboard = array_merge($dashboard, $snmp->systemInformation());
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT system information poll failed.', [
                'error' => $exception->getMessage(),
            ]);
            $snmpError = 'SNMP data could not be retrieved: '.$exception->getMessage();
        }

        $dashboard['ontKpis'] = [
            'online' => null,
            'total' => null,
            'onlinePercentage' => null,
            'fiberFaults' => null,
            'powerOutages' => null,
            'suspended' => null,
            'unregistered' => null,
            'healthySignal' => null,
            'warningSignal' => null,
            'criticalSignal' => null,
            'errors' => [],
        ];
        $dashboard['portInsights'] = $this->dashboardPortInsights($dashboard);
        [$logs, $logsMessage] = $this->recentLogs();
        $title = 'Dashboard';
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

    private function ontFilterPageData(HuaweiOltSnmpService $snmp): array
    {
        $snmpError = null;
        try {
            $dashboard = $snmp->ontDashboardData();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT filter telemetry poll failed.', [
                'error' => $exception->getMessage(),
            ]);
            $snmpError = 'SNMP data could not be retrieved: '.$exception->getMessage();
            $dashboard = [
                'connectedOntCount' => null,
                'activePortCount' => null,
                'activePonIndexes' => null,
                'onts' => [],
                'rxPowerAvailable' => false,
                'lastDownCauseAvailable' => false,
            ];
        }

        return array_merge($dashboard, [
            'title' => 'Add ONT',
            'snmpError' => $snmpError,
            'discoveredOnts' => [],
            'polledAt' => null,
            'serviceTemplates' => config('huawei_olt.service_templates', []),
            'lineProfiles' => config('huawei_olt.line_profiles', []),
            'serviceProfiles' => config('huawei_olt.service_profiles', []),
        ]);
    }

    private function summarizeLiveOntKpis(array $dashboard): array
    {
        $onts = $dashboard['onts'] ?? [];
        $rxPowerAvailable = $dashboard['rxPowerAvailable'] ?? false;
        $lastDownCauseAvailable = $dashboard['lastDownCauseAvailable'] ?? false;
        $online = 0;
        $fiberFaults = 0;
        $powerOutages = 0;
        $healthySignal = 0;
        $warningSignal = 0;
        $criticalSignal = 0;

        foreach ($onts as $ont) {
            $status = $ont['status'] ?? null;

            if ($status === 'Online') {
                $online++;

                if ($rxPowerAvailable) {
                    $rxPower = $this->rxPowerDbm($ont['rx_power'] ?? null);
                    if ($rxPower !== null) {
                        if ($rxPower >= -24.9 && $rxPower <= -8.0) {
                            $healthySignal++;
                        } elseif ($rxPower < -24.9 && $rxPower >= -27.5) {
                            $warningSignal++;
                        } elseif ($rxPower < -27.5) {
                            $criticalSignal++;
                        }
                    }
                }
            } elseif ($status === 'Offline' && $lastDownCauseAvailable) {
                $cause = $ont['last_down_cause'] ?? null;
                if (in_array($cause, [1, 2, 3, 4], true)) {
                    $fiberFaults++;
                } elseif ($cause === 13) {
                    $powerOutages++;
                }
            }
        }

        $total = count($onts);

        return [
            'online' => $online,
            'total' => $total,
            'onlinePercentage' => $total > 0 ? round(($online / $total) * 100, 1) : null,
            'fiberFaults' => $lastDownCauseAvailable ? $fiberFaults : null,
            'powerOutages' => $lastDownCauseAvailable ? $powerOutages : null,
            'healthySignal' => $rxPowerAvailable ? $healthySignal : null,
            'warningSignal' => $rxPowerAvailable ? $warningSignal : null,
            'criticalSignal' => $rxPowerAvailable ? $criticalSignal : null,
        ];
    }

    private function rxPowerDbm(?string $rxPower): ?float
    {
        if ($rxPower === null || preg_match('/^\s*([-+]?\d+(?:\.\d+)?)\s*dBm\s*$/i', $rxPower, $matches) !== 1) {
            return null;
        }

        return (float) $matches[1];
    }

    private function dashboardPortInsights(array $dashboard): array
    {
        $onts = $dashboard['onts'] ?? [];
        $configuredPorts = array_values(array_unique(array_values(config('huawei_olt.pon_ports', []))));

        if ($configuredPorts === []) {
            $configuredPorts = [];
            for ($port = 0; $port <= 15; $port++) {
                $configuredPorts[] = "0/1/{$port}";
            }
        }

        $byPort = [];
        foreach ($configuredPorts as $port) {
            $byPort[$port] = ['pon' => $port, 'online' => 0, 'total' => 0];
        }

        foreach ($onts as $ont) {
            $port = (string) ($ont['pon'] ?? '');
            if ($port === '') {
                continue;
            }

            if (! isset($byPort[$port])) {
                $byPort[$port] = ['pon' => $port, 'online' => 0, 'total' => 0];
            }

            $byPort[$port]['total']++;
            if (($ont['status'] ?? null) === 'Online') {
                $byPort[$port]['online']++;
            }
        }

        usort($configuredPorts, static fn (string $left, string $right): int => strnatcasecmp($left, $right));
        $ports = [];
        foreach ($configuredPorts as $port) {
            $ports[] = $byPort[$port] + ['available' => max(0, 128 - $byPort[$port]['total'])];
        }

        foreach ($onts as $ont) {
            $port = (string) ($ont['pon'] ?? '');
            if ($port !== '' && ! in_array($port, $configuredPorts, true)) {
                $existingIndex = array_search($port, array_column($ports, 'pon'), true);
                if ($existingIndex === false) {
                    $ports[] = [
                        'pon' => $port,
                        'online' => $ont['status'] === 'Online' ? 1 : 0,
                        'total' => 1,
                        'available' => 127,
                    ];
                } else {
                    $ports[$existingIndex]['total']++;
                    if (($ont['status'] ?? null) === 'Online') {
                        $ports[$existingIndex]['online']++;
                    }
                    $ports[$existingIndex]['available'] = max(0, 128 - $ports[$existingIndex]['total']);
                }
            }
        }

        $losCounts = [];
        foreach ($onts as $ont) {
            if (($ont['status'] ?? null) !== 'Offline'
                || ! in_array($ont['last_down_cause'] ?? null, [1, 2, 3, 4], true)) {
                continue;
            }

            $port = (string) ($ont['pon'] ?? '');
            if ($port !== '') {
                $losCounts[$port] = ($losCounts[$port] ?? 0) + 1;
            }
        }

        $splitterAlerts = [];
        foreach ($losCounts as $port => $count) {
            if ($count >= 10) {
                $splitterAlerts[] = ['pon' => $port, 'count' => $count];
            }
        }

        $topFlapping = $this->topFlappingOnts(now()->subDay(), $onts);

        return [
            'ports' => $ports,
            'splitterAlerts' => $splitterAlerts,
            'topFlapping' => $topFlapping,
        ];
    }

    private function topFlappingOnts(\Illuminate\Support\Carbon $cutoff, array $onts): array
    {
        $path = (string) config('huawei_olt.syslog.path');
        if (! is_file($path) || ! is_readable($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $events = [];
        foreach ($lines as $line) {
            if (preg_match('/^\[(?<time>[^\]]+)\]\s+.+$/', $line, $match) !== 1) {
                continue;
            }

            try {
                $time = \Illuminate\Support\Carbon::parse($match['time']);
            } catch (\Throwable) {
                continue;
            }

            if ($time->lt($cutoff)) {
                continue;
            }

            $status = null;
            $pon = null;
            $ontId = null;

            if (preg_match('/(?:ONU\s+\(SN\s+\S+\)\s+)?(?<ont>\d+)\s+in\s+PON\s+(?<pon>\d+)\s+(?:was\s+disconnected|last\s+down\s+causes?|Signals?\s+were\s+lost|Frames?\s+were\s+lost)/i', $line, $match)) {
                $status = 'Offline';
                $pon = $match['pon'];
                $ontId = $match['ont'];
            } elseif (preg_match('/(?:ONU\s+\(SN\s+\S+\)\s+)?(?<ont>\d+)\s+in\s+PON\s+(?<pon>\d+)\s+(?:was\s+connected|was\s+activated)/i', $line, $match)) {
                $status = 'Online';
                $pon = $match['pon'];
                $ontId = $match['ont'];
            } elseif (preg_match('/PON\s+(?<pon>\d+).*?ONU\(SN\s+\S+\)\s+(?<ont>\d+)/i', $line, $match)
                && preg_match('/disconnected|signals?\s+were\s+lost|frames?\s+were\s+lost/i', $line)) {
                $status = 'Offline';
                $pon = $match['pon'];
                $ontId = $match['ont'];
            }

            if ($status === null || $pon === null || $ontId === null) {
                continue;
            }

            $events[] = [
                'time' => $time->getTimestamp(),
                'sequence' => count($events),
                'key' => $pon.'.'.$ontId,
                'pon' => $pon,
                'ont' => $ontId,
                'status' => $status,
            ];
        }

        usort($events, static fn (array $left, array $right): int =>
            [$left['time'], $left['sequence']] <=> [$right['time'], $right['sequence']]
        );

        $states = [];
        $transitions = [];
        foreach ($events as $event) {
            $key = $event['key'];
            if (isset($states[$key]) && $states[$key] !== $event['status']) {
                $transitions[$key] = ($transitions[$key] ?? 0) + 1;
            }
            $states[$key] = $event['status'];
        }

        arsort($transitions);
        $ontNames = [];
        foreach ($onts as $ont) {
            $ponIndex = (string) ($ont['pon_index'] ?? '');
            $ponName = (string) ($ont['pon'] ?? '');
            $ontId = (string) ($ont['id'] ?? '');
            $label = trim((string) ($ont['description'] ?? ''));
            if ($ontId !== '') {
                $ontNames[$ponName.'.'.$ontId] = $label !== '' ? $label : 'ONT '.$ontId;
                $ontNames[$ponIndex.'.'.$ontId] = $label !== '' ? $label : 'ONT '.$ontId;
            }
        }

        $result = [];
        foreach (array_slice($transitions, 0, 5, true) as $key => $count) {
            [$pon, $ontId] = explode('.', $key, 2);
            $result[] = [
                'pon' => $pon,
                'ont' => $ontId,
                'name' => $ontNames[$key] ?? 'ONT '.$ontId,
                'transitions' => $count,
            ];
        }

        return $result;
    }

    public function storeOnt(
        Request $request,
        HuaweiOltProvisioningService $provisioning,
        HuaweiOltSnmpService $snmp,
    ): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'serial' => ['required', 'string', 'regex:/^[A-Z0-9]{12}$/'],
            'profile' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.service_templates', [])))],
            'description' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9 _.-]+$/'],
        ]);

        try {
            $created = $provisioning->createOnt(
                $validated['serial'],
                $validated['profile'],
                $validated['description'],
            );
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT provisioning operation failed.', [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'error' => $exception->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                ], 502);
            }

            return back()->withErrors(['huawei_olt' => $exception->getMessage()]);
        }

        $ont = HuaweiOnt::query()->firstOrNew([
            'pon_index' => $created['pon_index'],
            'ont_id' => (int) $created['ont_id'],
        ]);
        if ($ont->exists && strtoupper((string) $ont->serial) !== strtoupper($validated['serial'])) {
            $ont->user_id = null;
        }
        $ont->fill([
            'pon' => $created['pon'],
            'description' => trim($validated['description']),
            'serial' => $validated['serial'],
            'status' => 'Unknown',
            'rx_power' => null,
            'last_activity' => null,
        ]);
        $ont->save();

        $message = "ONT {$ont->ont_id} was added on PON {$ont->pon}.";
        try {
            $servicePorts = array_values(array_filter(
                $snmp->servicePorts(),
                fn (array $servicePort): bool => $servicePort['pon_index'] === $ont->pon_index
                    && (int) $servicePort['ont_id'] === (int) $ont->ont_id,
            ));
            if ($servicePorts === []) {
                throw new RuntimeException('No service-port records were returned for the newly added ONT.');
            }

            $this->storeServicePortRows($servicePorts);
        } catch (RuntimeException $exception) {
            Log::warning('New Huawei OLT ONT service ports could not be cached.', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
                'error' => $exception->getMessage(),
            ]);

            $message .= ' Service-port data could not be cached; fetch service ports to retry.';
        }

        if (! $request->expectsJson()) {
            return back()->with('status', $message);
        }

        $ontData = [
            'id' => (string) $ont->ont_id,
            'pon_index' => $ont->pon_index,
            'pon' => $ont->pon,
            'description' => $ont->description,
            'serial' => $ont->serial,
            'status' => $ont->status,
            'rx_power' => $ont->rx_power,
            'last_activity' => $ont->last_activity,
        ];

        return response()->json([
            'success' => true,
            'message' => $message,
            'ont' => $ontData,
            'row_html' => view('olt.partials.ont-row', ['ont' => $ontData])->render(),
        ]);
    }

    public function updateOnt(
        Request $request,
        HuaweiOltProvisioningService $provisioning,
    ): RedirectResponse|JsonResponse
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

        $description = trim($validated['description']);
        try {
            $provisioning->updateOnt(
                $ont->pon_index,
                (int) $ont->ont_id,
                $description,
            );
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT ONT description update failed.', [
                'pon_index' => $ont->pon_index,
                'ont_id' => $ont->ont_id,
                'error' => $exception->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $exception->getMessage(),
                ], 502);
            }

            return back()->withErrors(['huawei_olt' => $exception->getMessage()]);
        }

        $ont->update(['description' => $description]);
        $message = 'ONT and service-port descriptions were updated on the Huawei OLT.';

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'description' => $ont->description,
            ]);
        }

        return back()->with('status', $message);
    }

    public function destroyOnt(
        Request $request,
        HuaweiOltProvisioningService $provisioning,
    ): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'confirm' => ['accepted'],
            'delete_from_database' => ['sometimes', 'boolean'],
        ]);

        return $this->runDeleteProvisioning($request, function () use ($provisioning, $validated, $request): string {
            $ont = HuaweiOnt::query()
                ->where('pon_index', $validated['pon_index'])
                ->where('ont_id', $validated['ont_id'])
                ->firstOrFail();

            if ($request->boolean('delete_from_database')) {
                $this->deleteOntDatabaseRecords($ont->pon_index, (int) $ont->ont_id);

                return 'The ONT and service-port records were deleted from the database only; OLT removal was unsuccessful.';
            }

            $provisioning->deleteOnt($ont->pon_index, (int) $ont->ont_id);
            $this->deleteOntDatabaseRecords($ont->pon_index, (int) $ont->ont_id);

            return 'The ONT and its service ports were deleted from the Huawei OLT and database.';
        }, ! $request->boolean('delete_from_database'));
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

    public function destroyServicePort(
        Request $request,
        HuaweiOltProvisioningService $provisioning,
    ): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'service_port_id' => ['required', 'integer', 'min:1'],
            'pon_index' => ['required', 'string', Rule::in(array_keys(config('huawei_olt.pon_ports', [])))],
            'ont_id' => ['required', 'integer', 'between:0,127'],
            'confirm' => ['accepted'],
        ]);

        return $this->runDeleteProvisioning($request, function () use ($provisioning, $validated): string {
            $provisioning->deleteServicePort(
                (int) $validated['service_port_id'],
                $validated['pon_index'],
                (int) $validated['ont_id'],
            );

            HuaweiServicePort::query()
                ->where('service_port_id', (int) $validated['service_port_id'])
                ->delete();

            return "Service port {$validated['service_port_id']} was deleted.";
        });
    }

    private function deleteOntDatabaseRecords(string $ponIndex, int $ontId): void
    {
        DB::transaction(function () use ($ponIndex, $ontId): void {
            HuaweiServicePort::query()
                ->where('pon_index', $ponIndex)
                ->where('ont_id', $ontId)
                ->delete();

            HuaweiOnt::query()
                ->where('pon_index', $ponIndex)
                ->where('ont_id', $ontId)
                ->delete();
        });
    }

    private function runDeleteProvisioning(
        Request $request,
        callable $operation,
        bool $offerDatabaseFallback = false,
    ): RedirectResponse|JsonResponse
    {
        try {
            $message = $operation();
        } catch (RuntimeException $exception) {
            Log::warning('Huawei OLT delete operation failed.', [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'error' => $exception->getMessage(),
            ]);

            if ($request->expectsJson()) {
                $response = [
                    'success' => false,
                    'message' => $exception->getMessage(),
                ];
                if ($offerDatabaseFallback) {
                    $response['message'] .= ' The ONT and service-port records have not been deleted from the database.';
                    $response['fallback_available'] = true;
                }

                return response()->json($response, 502);
            }

            return back()->withErrors(['huawei_olt' => $exception->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        return back()->with('status', $message);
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
