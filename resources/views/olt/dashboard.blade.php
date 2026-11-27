@extends('layouts.admin')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h4 class="mb-1">Dashboard</h4>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb breadcrumb-style1 mb-0">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
                    <li class="breadcrumb-item active">Huawei OLT</li>
                </ol>
            </nav>
        </div>
        <div class="d-flex flex-wrap align-items-center justify-content-end gap-3 ms-auto">
            <span id="dashboard-snmp-updated" class="text-muted small text-nowrap" @if(!$polledAt) hidden @endif>
                SNMP updated <span id="dashboard-snmp-poll-time">{{ $polledAt ? $polledAt->format('d M Y, H:i:s') : '' }}</span>
            </span>
            @hasanyrole('admin|super-admin')
                <form method="POST" action="{{ route('huwaie.configuration.save') }}" class="m-0">
                    @csrf
                    <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit"
                            aria-label="Save OLT configuration">
                        <i class="bx bx-save me-1"></i>Save OLT
                    </button>
                </form>
            @endhasanyrole
        </div>
    </div>

    @if($snmpError)
        <div class="alert alert-warning" role="alert">
            <strong>SNMP polling issue:</strong> {{ $snmpError }}
            <div class="small mt-1">Check the Huawei OLT SNMP settings and confirm this server can reach the OLT.</div>
        </div>
    @endif
    @if(session('status'))
        <div class="alert alert-success" role="alert">{{ session('status') }}</div>
    @endif
    @if($errors->has('huawei_olt'))
        <div class="alert alert-danger" role="alert">{{ $errors->first('huawei_olt') }}</div>
    @endif

    <div id="dashboard-kpi-refresh-error" class="alert alert-warning py-2 mb-3 d-none" role="status" aria-live="polite"></div>

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted mb-2">OLT status</div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-label-{{ $olt['status'] === 'Online' ? 'success' : 'danger' }}">
                            {{ $olt['status'] }}
                        </span>
                        <span class="fw-semibold">{{ $olt['name'] }}</span>
                    </div>
                    <div class="small text-muted mt-2">Highest board temperature</div>
                    <div id="dashboard-olt-temperature" class="fw-semibold">{{ $olt['temperature'] ?? '—' }}</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-4">
            <div class="card h-100" data-dashboard-load="onts">
                <div class="card-body">
                    <div class="text-muted mb-2">Active PON ports</div>
                    <div id="dashboard-active-ports" class="fs-3 fw-semibold">—</div>
                    <div class="small text-muted">With at least one online ONT</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted mb-2">OLT uptime</div>
                    <div id="dashboard-olt-uptime" class="fw-semibold">{{ $olt['uptime'] ?? '—' }}</div>
                    <div class="small text-muted text-truncate" title="{{ $olt['description'] ?? '' }}">
                        {{ $olt['description'] ?? 'System description unavailable' }}
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row row-cols-1 row-cols-sm-2 row-cols-xxl-5 g-3 mb-4">
        <div class="col">
            <div class="card h-100" data-dashboard-load="onts">
                <div class="card-body d-flex flex-column justify-content-between gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="text-muted small">Online ONTs</span>
                        <i class="bx bx-wifi fs-4 text-success" aria-hidden="true"></i>
                    </div>
                    <div class="d-flex align-items-end justify-content-between gap-2">
                        <div>
                            <div class="fs-4 fw-semibold">
                                <span id="dashboard-online-onts">{{ $ontKpis['online'] !== null ? number_format($ontKpis['online']) : '—' }}</span>
                                <span class="text-muted fs-6">/ <span id="dashboard-total-onts">{{ $ontKpis['total'] !== null ? number_format($ontKpis['total']) : '—' }}</span></span>
                            </div>
                            <span class="small text-muted"><span class="text-success">●</span> Online</span>
                        </div>
                        <span id="dashboard-online-percentage" class="badge bg-label-success" @if($ontKpis['onlinePercentage'] === null) hidden @endif>
                            {{ $ontKpis['onlinePercentage'] !== null ? number_format($ontKpis['onlinePercentage'], 1).'%' : '' }}
                        </span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <a href="{{ route('huwaie.onts.create', ['filter' => 'fiber']) }}" class="card h-100 text-decoration-none" aria-label="Filter ONTs to show fiber faults" data-dashboard-load="onts">
                <div class="card-body d-flex flex-column justify-content-between gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="text-muted small">Offline — Fiber Faults</span>
                        <i class="bx bx-error-circle fs-4 text-danger" aria-hidden="true"></i>
                    </div>
                    <div>
                        <div id="dashboard-fiber-faults" class="fs-4 fw-semibold text-body">{{ $ontKpis['fiberFaults'] !== null ? number_format($ontKpis['fiberFaults']) : '—' }}</div>
                        <span class="small text-muted">LOS / LOSi · causes 1–4</span>
                    </div>
                </div>
            </a>
        </div>
        <div class="col">
            <div class="card h-100" data-dashboard-load="onts">
                <div class="card-body d-flex flex-column justify-content-between gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="text-muted small">Offline — Power Outages</span>
                        <i class="bx bx-plug fs-4 text-warning" aria-hidden="true"></i>
                    </div>
                    <div>
                        <div id="dashboard-power-outages" class="fs-4 fw-semibold">{{ $ontKpis['powerOutages'] !== null ? number_format($ontKpis['powerOutages']) : '—' }}</div>
                        <span class="small text-muted">Dying Gasp · cause 13</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card h-100" data-dashboard-load="service-ports">
                <div class="card-body d-flex flex-column justify-content-between gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="text-muted small">Suspended / Deactivated</span>
                        <i class="bx bx-block fs-4 text-secondary" aria-hidden="true"></i>
                    </div>
                    <div>
                        <div id="dashboard-suspended-onts" class="fs-4 fw-semibold">—</div>
                        <span class="small text-muted">Cause 8 or AdminStatus 2</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col">
            <a href="{{ route('huwaie.onts.create') }}#add-ont" class="card h-100 text-decoration-none" aria-label="Review unregistered ONTs awaiting authorization" data-dashboard-load="discovery">
                <div class="card-body d-flex flex-column justify-content-between gap-2">
                    <div class="d-flex align-items-center justify-content-between">
                        <span class="text-muted small">Unregistered ONTs</span>
                        <i class="bx bx-scan fs-4 text-primary" aria-hidden="true"></i>
                    </div>
                    <div>
                        <div id="dashboard-unregistered-onts" class="fs-4 fw-semibold text-primary">{{ $ontKpis['unregistered'] !== null ? number_format($ontKpis['unregistered']) : '—' }}</div>
                        <span id="dashboard-unregistered-onts-label" class="small text-muted">Autofind · awaiting authorization</span>
                    </div>
                </div>
            </a>
        </div>
    </div>
    <div id="dashboard-ont-kpi-errors" class="alert alert-warning py-2 mb-4 d-none" role="status"></div>

    <div class="row row-cols-1 row-cols-sm-3 g-3 mb-4">
        <div class="col">
            <div class="card h-100 border border-success" data-dashboard-load="onts">
                <div class="card-body d-flex align-items-center justify-content-between gap-3">
                    <div>
                        <div class="text-success fw-semibold">Healthy Signal</div>
                        <div id="dashboard-healthy-signal" class="fs-3 fw-semibold">—</div>
                        <div class="small text-muted">-8.0 to -24.9 dBm</div>
                    </div>
                    <i class="bx bx-check-circle fs-2 text-success" aria-hidden="true"></i>
                </div>
            </div>
        </div>
        <div class="col">
            <div class="card h-100 border border-warning" data-dashboard-load="onts">
                <div class="card-body d-flex align-items-center justify-content-between gap-3">
                    <div>
                        <div class="text-warning fw-semibold">Warning / Degrading Signal</div>
                        <div id="dashboard-warning-signal" class="fs-3 fw-semibold text-warning">—</div>
                        <div class="small text-muted">-25.0 to -27.5 dBm</div>
                    </div>
                    <i class="bx bx-error fs-2 text-warning" aria-hidden="true"></i>
                </div>
            </div>
        </div>
        <div class="col">
            <a href="{{ route('huwaie.onts.create', ['filter' => 'critical-signal']) }}" class="card h-100 border border-danger text-decoration-none" aria-label="Open the prioritized maintenance list for critical optical signals" data-dashboard-load="onts">
                <div class="card-body d-flex align-items-center justify-content-between gap-3">
                    <div>
                        <div class="text-danger fw-semibold">Critical Signal</div>
                        <div id="dashboard-critical-signal" class="fs-3 fw-semibold text-danger">—</div>
                        <div class="small text-muted">&lt; -27.5 dBm · prioritized maintenance list</div>
                    </div>
                    <i class="bx bx-alarm-exclamation fs-2 text-danger" aria-hidden="true"></i>
                </div>
            </a>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div id="dashboard-pon-capacity-column" class="{{ count($portInsights['splitterAlerts'] ?? []) > 0 ? 'col-lg-4' : 'col-lg-8' }}">
            <div class="card h-100">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <h5 class="mb-0">PON Port Capacity</h5>
                    <span id="dashboard-pon-capacity-loader" class="spinner-border spinner-border-sm text-primary"
                          role="status" title="Loading OLT data" aria-label="Loading OLT data"></span>
                </div>
                <div class="card-body">
                    <div id="dashboard-pon-capacity" class="row row-cols-2 row-cols-sm-4 g-2">
                        @forelse($portInsights['ports'] ?? [] as $port)
                            @php
                                $usagePercent = $port['total'] > 0 ? min(100, round(($port['total'] / 128) * 100)) : 0;
                                $usageClass = $usagePercent >= 90 ? 'danger' : ($usagePercent >= 75 ? 'warning' : 'success');
                            @endphp
                            <div class="col">
                                <div class="border rounded p-2">
                                    <div class="d-flex justify-content-between gap-1 small">
                                        <span class="fw-semibold">{{ $port['pon'] }}</span>
                                        <span class="text-{{ $usageClass }}">{{ $port['online'] }}/{{ $port['total'] }}</span>
                                    </div>
                                    <div class="progress mt-2" style="height: 5px;" aria-label="{{ $port['pon'] }} port capacity">
                                        <div class="progress-bar bg-{{ $usageClass }}" style="width: {{ $usagePercent }}%"></div>
                                    </div>
                                    <div class="small text-muted mt-1">{{ $port['available'] }} free / 128</div>
                                </div>
                            </div>
                        @empty
                            <div class="col-12 text-muted small">PON capacity data unavailable.</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        <div id="dashboard-splitter-alert-column" class="col-lg-4 d-none">
            <div class="card h-100 border border-danger" data-dashboard-load="onts">
                <div class="card-header border-danger">
                    <h5 class="mb-0 text-danger"><i class="bx bx-error-circle me-1"></i>Feeder Fiber / Splitter Alert</h5>
                </div>
                <div id="dashboard-splitter-alerts" class="card-body"></div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header">
                    <h5 class="mb-0">Top Flapping ONTs · 24h</h5>
                </div>
                <div class="card-body">
                    @forelse($portInsights['topFlapping'] ?? [] as $index => $ont)
                        <div class="d-flex align-items-center justify-content-between gap-2 {{ $index > 0 ? 'border-top pt-2 mt-2' : '' }}">
                            <div class="text-truncate">
                                <div class="fw-semibold text-truncate">{{ $ont['name'] }}</div>
                                <div class="small text-muted">{{ $ont['pon'] }} · ONT {{ $ont['ont'] }}</div>
                            </div>
                            <span class="badge bg-label-warning">{{ $ont['transitions'] }} changes</span>
                        </div>
                    @empty
                        <div class="text-muted small">No ONT transitions recorded in the last 24 hours.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="mb-0">Recent OLT logs</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>Time received</th>
                        <th>Source</th>
                        <th>Message</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        <tr>
                            <td class="text-nowrap">{{ $log['time'] ?? '—' }}</td>
                            <td class="text-nowrap">{{ $log['source'] ?? '—' }}</td>
                            <td class="text-break">{{ $log['message'] }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="text-center text-muted py-4">{{ $logsMessage }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer text-muted small">
            Logs arrive over Huawei syslog; SNMP does not provide the device's historical event log.
        </div>
    </div>
</div>
@endsection

@push('page-js')
<style>
    .dashboard-card-loader {
        position: absolute;
        top: .5rem;
        right: .5rem;
        z-index: 2;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: .2rem;
        background: rgba(255, 255, 255, .9);
        border-radius: .25rem;
        pointer-events: none;
    }

    .dashboard-card-loader[hidden] {
        display: none;
    }

    .dashboard-card-loader-error {
        color: var(--bs-danger);
        font-size: .75rem;
    }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const refreshError = document.getElementById('dashboard-kpi-refresh-error');
    const ontKpiErrors = document.getElementById('dashboard-ont-kpi-errors');
    const numberFormatter = new Intl.NumberFormat();
    let refreshInProgress = false;
    let causeEightOnts = null;
    let portCapacityLoaded = false;
    let suspendedOntsLoaded = false;

    function setPortCapacityLoading(loading) {
        document.getElementById('dashboard-pon-capacity-loader').classList.toggle('d-none', !loading);
    }

    function showRefreshError(message) {
        refreshError.textContent = message;
        refreshError.classList.remove('d-none');
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (character) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;',
            }[character];
        });
    }

    function setGroupLoading(group, loading, message) {
        document.querySelectorAll('[data-dashboard-load="' + group + '"]').forEach(function (card) {
            card.setAttribute('aria-busy', loading ? 'true' : 'false');
            let loader = card.querySelector('.dashboard-card-loader');
            if (!loader) {
                loader = document.createElement('div');
                loader.className = 'dashboard-card-loader';
                loader.setAttribute('role', 'status');
                loader.setAttribute('aria-label', 'Loading OLT data');
                loader.title = 'Loading OLT data';
                loader.innerHTML = '<span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>';
                card.style.position = 'relative';
                card.appendChild(loader);
            }

            if (loading) {
                loader.classList.remove('dashboard-card-loader-error');
                loader.setAttribute('aria-label', 'Loading OLT data');
                loader.title = 'Loading OLT data';
                loader.innerHTML = '<span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>';
                loader.hidden = false;
            } else if (message) {
                loader.classList.add('dashboard-card-loader-error');
                loader.removeAttribute('aria-label');
                loader.title = message;
                loader.innerHTML = '<span class="small">' + escapeHtml(message) + '</span>';
                loader.hidden = false;
            } else {
                loader.hidden = true;
            }
        });
    }

    async function getJson(url) {
        const response = await fetch(url, {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        const result = await response.json();
        if (!response.ok || result.success !== true) {
            throw new Error(result.message || 'OLT dashboard data could not be loaded.');
        }

        return result;
    }

    function updateNumber(id, value) {
        const element = document.getElementById(id);
        if (element) {
            element.textContent = value === null || value === undefined ? '—' : numberFormatter.format(value);
        }
    }

    function updatePortInsights(insights, updateCapacity) {
        const capacity = document.getElementById('dashboard-pon-capacity');
        const capacityColumn = document.getElementById('dashboard-pon-capacity-column');
        const splitterColumn = document.getElementById('dashboard-splitter-alert-column');
        const splitterAlerts = document.getElementById('dashboard-splitter-alerts');
        const alerts = insights.splitterAlerts || [];

        if (updateCapacity) {
            capacity.innerHTML = (insights.ports || []).map(function (port) {
                const usagePercent = port.total > 0 ? Math.min(100, Math.round((port.total / 128) * 100)) : 0;
                const usageClass = usagePercent >= 90 ? 'danger' : (usagePercent >= 75 ? 'warning' : 'success');

                return '<div class="col"><div class="border rounded p-2">'
                    + '<div class="d-flex justify-content-between gap-1 small"><span class="fw-semibold">'
                    + escapeHtml(port.pon) + '</span><span class="text-' + usageClass + '">'
                    + numberFormatter.format(port.online) + '/' + numberFormatter.format(port.total)
                    + '</span></div><div class="progress mt-2" style="height:5px" aria-label="'
                    + escapeHtml(port.pon) + ' port capacity"><div class="progress-bar bg-' + usageClass
                    + '" style="width:' + usagePercent + '%"></div></div><div class="small text-muted mt-1">'
                    + numberFormatter.format(port.available) + ' free / 128</div></div></div>';
            }).join('') || '<div class="col-12 text-muted small">PON capacity data unavailable.</div>';
        }

        splitterAlerts.innerHTML = alerts.map(function (alert) {
            return '<div class="d-flex align-items-center justify-content-between border-bottom pb-2 mb-2">'
                + '<div><div class="fw-semibold">' + escapeHtml(alert.pon) + '</div><div class="small text-danger">'
                + numberFormatter.format(alert.count) + ' ONTs offline with LOS/LOSi</div></div>'
                + '<span class="badge bg-danger">Possible cable / splitter cut</span></div>';
        }).join('');

        splitterColumn.classList.toggle('d-none', alerts.length === 0);
        capacityColumn.classList.toggle('col-lg-4', alerts.length > 0);
        capacityColumn.classList.toggle('col-lg-8', alerts.length === 0);
    }

    function updateOntErrors(errors) {
        ontKpiErrors.textContent = '';
        (errors || []).forEach(function (error) {
            const row = document.createElement('div');
            row.textContent = error;
            ontKpiErrors.appendChild(row);
        });
        ontKpiErrors.classList.toggle('d-none', !errors || errors.length === 0);
    }

    async function refreshDashboardData() {
        if (refreshInProgress) {
            return;
        }

        refreshInProgress = true;
        if (!portCapacityLoaded) {
            setPortCapacityLoading(true);
        }
        ['onts', 'discovery'].forEach(function (group) {
            setGroupLoading(group, true);
        });
        if (!suspendedOntsLoaded) {
            setGroupLoading('service-ports', true);
        }
        refreshError.textContent = '';
        refreshError.classList.add('d-none');
        try {
            try {
                const result = await getJson(@json(route('huwaie.dashboard.kpis')));
                const kpis = result.kpis;
                updateNumber('dashboard-active-ports', result.activePortCount);
                updateNumber('dashboard-online-onts', kpis.online);
                updateNumber('dashboard-total-onts', kpis.total);
                updateNumber('dashboard-fiber-faults', kpis.fiberFaults);
                updateNumber('dashboard-power-outages', kpis.powerOutages);
                updateNumber('dashboard-healthy-signal', kpis.healthySignal);
                updateNumber('dashboard-warning-signal', kpis.warningSignal);
                updateNumber('dashboard-critical-signal', kpis.criticalSignal);
                const percentage = document.getElementById('dashboard-online-percentage');
                percentage.hidden = kpis.onlinePercentage === null || kpis.onlinePercentage === undefined;
                percentage.textContent = percentage.hidden ? '' : numberFormatter.format(kpis.onlinePercentage) + '%';
                causeEightOnts = result.lastDownCauseAvailable ? (result.causeEightOnts || []) : null;
                if (
                    !result.portInsights
                    || !Array.isArray(result.portInsights.ports)
                    || !Array.isArray(result.portInsights.splitterAlerts)
                ) {
                    throw new Error('PON port insight data was not returned by the OLT.');
                }
                updatePortInsights(result.portInsights, !portCapacityLoaded);
                portCapacityLoaded = true;
                setPortCapacityLoading(false);
                updateOntErrors(result.errors || []);
                const pollTime = document.getElementById('dashboard-snmp-poll-time');
                const updatedAt = document.getElementById('dashboard-snmp-updated');
                pollTime.textContent = result.polledAt || '';
                updatedAt.hidden = !result.polledAt;
                setGroupLoading('onts', false);
            } catch (error) {
                if (!portCapacityLoaded) {
                    document.getElementById('dashboard-pon-capacity').innerHTML =
                        '<div class="col-12 text-muted small">PON capacity data unavailable.</div>';
                    setPortCapacityLoading(false);
                }
                setGroupLoading('onts', false, 'ONT data unavailable.');
                showRefreshError(error.message || 'ONT dashboard data could not be loaded.');
            }

            try {
                const discovery = await getJson(@json(route('huwaie.dashboard.discovery')));
                updateNumber('dashboard-unregistered-onts', discovery.count);
                document.getElementById('dashboard-unregistered-onts-label').textContent = discovery.count === 0
                    ? 'No ONT available for register'
                    : 'Autofind · awaiting authorization';
                setGroupLoading('discovery', false);
            } catch (error) {
                setGroupLoading('discovery', false, 'Discovery data unavailable.');
                showRefreshError(error.message || 'Unregistered ONTs could not be loaded.');
            }

            if (!suspendedOntsLoaded) {
                try {
                    if (causeEightOnts === null) {
                        setGroupLoading('service-ports', false, 'ONT outage data is unavailable.');
                    } else {
                        const servicePorts = await getJson(@json(route('huwaie.dashboard.service-port-kpis')));
                        const suspended = new Set(causeEightOnts);
                        (servicePorts.disabledOnts || []).forEach(function (ontKey) {
                            suspended.add(ontKey);
                        });
                        updateNumber('dashboard-suspended-onts', suspended.size);
                        suspendedOntsLoaded = true;
                        setGroupLoading('service-ports', false);
                    }
                } catch (error) {
                    setGroupLoading('service-ports', false, 'Service-port data unavailable.');
                    showRefreshError(error.message || 'Suspended ONTs could not be loaded.');
                }
            }
        } catch (error) {
            showRefreshError(error.message || 'OLT dashboard KPIs could not be refreshed.');
        } finally {
            refreshInProgress = false;
        }
    }

    refreshDashboardData();
    window.setInterval(refreshDashboardData, 5 * 60 * 1000);
});
</script>
@endpush