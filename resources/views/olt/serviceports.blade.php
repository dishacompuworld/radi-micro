@extends('layouts.admin')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h4 class="mb-1">{{ $title }}</h4>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb breadcrumb-style1 mb-0">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('huwaie.dashboard') }}">Huawei OLT</a></li>
                    <li class="breadcrumb-item active">Service-Port</li>
                </ol>
            </nav>
        </div>
        <a href="{{ route('huwaie.service-ports.index') }}" class="btn btn-sm btn-outline-primary">
            <i class="bx bx-edit me-1"></i>Manage Service Ports
        </a>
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
    <div id="service-port-action-feedback" class="alert d-none" role="status" aria-live="polite"></div>

    <div class="card">
        <div class="card-header huawei-service-port-card-header">
            <h5 class="mb-0">Huawei OLT Service Ports</h5>
            <div class="d-flex flex-wrap justify-content-center gap-1" role="group" aria-label="Filter service ports by PON">
                @foreach(config('huawei_olt.pon_ports', []) as $ponIndex => $pon)
                    @php
                        $ponIsActive = is_array($activePonIndexes)
                            && in_array((string) $ponIndex, $activePonIndexes, true);
                        $ponStatusKnown = is_array($activePonIndexes);
                    @endphp
                    <button type="button"
                            class="btn btn-sm {{ $ponIsActive ? 'btn-success' : 'btn-outline-secondary' }} huawei-pon-filter"
                            data-pon-index="{{ $ponIndex }}" data-pon-name="{{ $pon }}"
                            data-pon-active="{{ $ponIsActive ? 'true' : 'false' }}"
                            @if($ponStatusKnown && !$ponIsActive) disabled @endif
                            aria-label="Filter service ports by PON {{ $pon }}{{ $ponStatusKnown ? ($ponIsActive ? ', active with an online ONT' : ', no online ONT detected') : '' }}"
                            aria-pressed="false"
                            title="PON {{ $pon }}{{ $ponStatusKnown ? ($ponIsActive ? ' (active: online ONT)' : ' (no online ONT detected)') : '' }}">{{ $loop->iteration }}</button>
                @endforeach
            </div>
            <div class="d-flex flex-wrap align-items-center justify-content-end gap-2">
                <span class="text-muted small">
                    <span id="service-port-count">{{ count($servicePorts) }}</span> service port(s)
                    @if($servicePortsFetchedAt)
                        · fetched {{ \Illuminate\Support\Carbon::parse($servicePortsFetchedAt)->format('d M Y, H:i:s') }}
                    @else
                        · not fetched yet
                    @endif
                </span>
                @hasanyrole('admin|super-admin')
                    <form id="service-ports-refresh-form" method="POST" action="{{ route('huwaie.service-ports.refresh') }}" class="m-0">
                        @csrf
                        <button id="service-ports-refresh-button" type="submit" class="btn btn-sm btn-outline-primary text-nowrap">
                            <i class="bx bx-refresh me-1"></i>Fetch from OLT
                        </button>
                    </form>
                @endhasanyrole
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table id="huawei-service-ports-table" class="table table-sm table-hover align-middle mb-0 w-100">
                <thead>
                    <tr class="text-center text-nowrap">
                        <th>Service Port</th>
                        <th>PON</th>
                        <th>ONT ID</th>
                        <th>S-VLAN</th>
                        <th>C-VLAN</th>
                        <th>Tag Transform</th>
                        <th class="text-start">Description</th>
                        <th>Admin Status</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($servicePorts as $servicePort)
                        <tr class="text-center text-nowrap" data-pon-name="{{ $servicePort['pon'] }}">
                            <td>{{ $servicePort['id'] }}</td>
                            <td>{{ $servicePort['pon'] }}</td>
                            <td>{{ $servicePort['ont_id'] }}</td>
                            <td>{{ $servicePort['vlan'] }}</td>
                            <td>{{ $servicePort['user_vlan'] }}</td>
                            <td>{{ $servicePort['tag_transform'] }}</td>
                            <td class="text-start" title="{{ $servicePort['description'] }}">
                                {{ $servicePort['description'] !== '' ? $servicePort['description'] : '—' }}
                            </td>
                            <td>
                                <span class="badge bg-label-{{ $servicePort['status'] === 'Active' ? 'success' : ($servicePort['status'] === 'Not in service' ? 'secondary' : 'warning') }}">
                                    {{ $servicePort['admin_status'] }}
                                </span>
                            </td>
                            <td>
                                <span class="badge bg-label-{{ $servicePort['oper_status'] === 'Up' ? 'success' : ($servicePort['oper_status'] === 'Down' ? 'secondary' : 'warning') }}">
                                    {{ $servicePort['oper_status'] }}
                                </span>
                            </td>
                            <td>
                                @if($servicePort['pon_index'] !== null && $servicePort['flow_type'] === 'GPON')
                                    @hasanyrole('admin|super-admin')
                                        <div class="d-inline-flex align-items-center justify-content-center gap-1">
                                            @if(in_array($servicePort['status'], ['Active', 'Not in service'], true))
                                                <form method="POST" action="{{ route('huwaie.service-ports.status') }}" class="m-0">
                                                    @csrf
                                                    <input type="hidden" name="service_port_id" value="{{ $servicePort['id'] }}">
                                                    <input type="hidden" name="pon_index" value="{{ $servicePort['pon_index'] }}">
                                                    <input type="hidden" name="ont_id" value="{{ $servicePort['ont_id'] }}">
                                                    <input type="hidden" name="action" value="{{ $servicePort['status'] === 'Active' ? 'deactivate' : 'activate' }}">
                                                    <button type="submit"
                                                            class="btn btn-sm text-nowrap {{ $servicePort['status'] === 'Active' ? 'btn-outline-warning' : 'btn-outline-success' }}"
                                                            title="{{ $servicePort['status'] === 'Active' ? 'Deactivate service port' : 'Activate service port' }}"
                                                            aria-label="{{ $servicePort['status'] === 'Active' ? 'Deactivate service port' : 'Activate service port' }}">
                                                        <i class="bx {{ $servicePort['status'] === 'Active' ? 'bx-pause' : 'bx-play' }}"></i>
                                                        {{ $servicePort['status'] === 'Active' ? 'Deactivate' : 'Activate' }}
                                                    </button>
                                                </form>
                                            @endif
                                            <form method="POST" action="{{ route('huwaie.service-ports.destroy') }}" class="m-0 service-port-delete-form"
                                                  data-confirm-message="Delete service port {{ $servicePort['id'] }} for PON {{ $servicePort['pon'] }}, ONT {{ $servicePort['ont_id'] }}?">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="service_port_id" value="{{ $servicePort['id'] }}">
                                                <input type="hidden" name="pon_index" value="{{ $servicePort['pon_index'] }}">
                                                <input type="hidden" name="ont_id" value="{{ $servicePort['ont_id'] }}">
                                                <input type="hidden" name="confirm" value="1">
                                                <button type="submit" class="btn btn-sm btn-outline-danger"
                                                        title="Delete service port" aria-label="Delete service port">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endhasanyrole
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<style>
.huawei-service-port-card-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
    align-items: center;
    gap: 0.75rem;
}
.huawei-service-port-card-header > div:last-child {
    justify-self: end;
}
.huawei-pon-filter {
    min-width: 1.8rem;
    padding: 0.2rem 0.35rem;
}
#huawei-service-ports-table_wrapper {
    padding: 0.75rem 1rem 0;
}
#huawei-service-ports-table_wrapper .dt-layout-row {
    align-items: center;
    gap: 0.75rem;
}
#huawei-service-ports-table_wrapper .dt-layout-row:first-child {
    margin-bottom: 0.75rem;
}
#huawei-service-ports-table_wrapper .dt-length,
#huawei-service-ports-table_wrapper .dt-search {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
#huawei-service-ports-table_wrapper .dt-length select,
#huawei-service-ports-table_wrapper .dt-search input {
    height: 38px;
    margin: 0;
}
#huawei-service-ports-table_wrapper .dt-length select {
    min-width: 78px;
}
#huawei-service-ports-table_wrapper .dt-search input {
    width: 220px;
}
#huawei-service-ports-table_wrapper .dt-length label,
#huawei-service-ports-table_wrapper .dt-search label {
    margin: 0;
}
#huawei-service-ports-table_wrapper table {
    width: 100% !important;
}
#huawei-service-ports-table {
    font-size: 0.875rem;
    white-space: nowrap;
}
#huawei-service-ports-table th,
#huawei-service-ports-table td {
    padding: 0.4rem 0.55rem;
    vertical-align: middle;
}
#huawei-service-ports-table td:nth-child(7) {
    max-width: 18rem;
    overflow: hidden;
    text-overflow: ellipsis;
}
@media (max-width: 991.98px) {
    .huawei-service-port-card-header {
        grid-template-columns: 1fr;
        justify-items: center;
        text-align: center;
    }
    .huawei-service-port-card-header > div:last-child {
        justify-self: center;
    }
}
@media (max-width: 575.98px) {
    #huawei-service-ports-table_wrapper .dt-layout-row,
    #huawei-service-ports-table_wrapper .dt-layout-row:first-child {
        display: flex;
        flex-direction: column;
        align-items: stretch;
    }
    #huawei-service-ports-table_wrapper .dt-search,
    #huawei-service-ports-table_wrapper .dt-length {
        justify-content: space-between;
    }
    #huawei-service-ports-table_wrapper .dt-search input {
        width: min(220px, 65vw);
    }
}
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const refreshForm = document.getElementById('service-ports-refresh-form');
    if (refreshForm) {
        refreshForm.addEventListener('submit', function () {
            const button = document.getElementById('service-ports-refresh-button');
            if (button) {
                button.disabled = true;
                button.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-label="Fetching"></span>Fetching...';
            }
        });
    }

    let servicePortsTable = null;
    if (window.jQuery && jQuery.fn.DataTable && document.querySelector('#huawei-service-ports-table')) {
        servicePortsTable = jQuery('#huawei-service-ports-table').DataTable({
            pageLength: 25,
            lengthMenu: [25, 50, 100],
            scrollX: true,
            order: [[0, 'asc']],
            autoWidth: false,
            columnDefs: [
                { orderable: false, searchable: false, targets: 9 },
                { className: 'text-center text-nowrap', targets: [0, 1, 2, 3, 4, 6, 7, 8, 9] },
                { className: 'text-start', targets: 6 },
            ],
            layout: {
                topStart: 'pageLength',
                topEnd: 'search',
                bottomStart: 'info',
                bottomEnd: 'paging',
            },
            language: {
                search: 'Search service ports:',
                emptyTable: 'No service ports were returned by the Huawei OLT.',
            },
        });
    }

    const ponFilterButtons = Array.from(document.querySelectorAll('.huawei-pon-filter'));
    let selectedPon = null;
    ponFilterButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            selectedPon = selectedPon === button.dataset.ponName ? null : button.dataset.ponName;

            ponFilterButtons.forEach(function (filterButton) {
                const isSelected = filterButton.dataset.ponName === selectedPon;
                const isActive = filterButton.dataset.ponActive === 'true';
                filterButton.classList.toggle('btn-primary', isSelected);
                filterButton.classList.toggle('btn-success', !isSelected && isActive);
                filterButton.classList.toggle('btn-outline-secondary', !isSelected && !isActive);
                filterButton.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            });

            if (servicePortsTable) {
                const ponSearch = selectedPon === null
                    ? ''
                    : '^' + selectedPon.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$';
                servicePortsTable.column(1).search(ponSearch, true, false).draw();
                return;
            }

            document.querySelectorAll('#huawei-service-ports-table tbody tr[data-pon-name]').forEach(function (row) {
                row.hidden = selectedPon !== null && row.dataset.ponName !== selectedPon;
            });
        });
    });
    const firstAvailablePonButton = ponFilterButtons.find(function (button) {
        return !button.disabled;
    });
    if (firstAvailablePonButton) {
        firstAvailablePonButton.click();
    }
});

document.addEventListener('submit', async function (event) {
    const form = event.target.closest('.service-port-delete-form');
    if (!form) {
        return;
    }

    event.preventDefault();
    if (!window.confirm(form.dataset.confirmMessage || 'Delete this service port?')) {
        return;
    }

    const button = form.querySelector('button[type="submit"]');
    const originalContent = button.innerHTML;
    const row = form.closest('tr');
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-label="Deleting"></span>';

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: new FormData(form),
            credentials: 'same-origin',
        });
        const result = await response.json().catch(function () {
            return {};
        });

        if (!response.ok || result.success !== true) {
            throw new Error(result.message || 'The service port could not be deleted.');
        }

        if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#huawei-service-ports-table')) {
            const table = jQuery('#huawei-service-ports-table').DataTable();
            table.row(row).remove().draw(false);
            document.getElementById('service-port-count').textContent = table.rows().count();
        } else {
            row.remove();
            document.getElementById('service-port-count').textContent =
                document.querySelectorAll('#huawei-service-ports-table tbody tr').length;
        }

        const feedback = document.getElementById('service-port-action-feedback');
        feedback.className = 'alert alert-success';
        feedback.textContent = result.message || 'Service port deleted successfully.';
    } catch (error) {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.innerHTML = originalContent;
        const feedback = document.getElementById('service-port-action-feedback');
        feedback.className = 'alert alert-danger';
        feedback.textContent = error.message || 'The service port could not be deleted.';
    }
});
</script>
@endpush
