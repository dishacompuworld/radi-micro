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
                    <li class="breadcrumb-item active">Add ONT</li>
                </ol>
            </nav>
        </div>
        @if($polledAt)
            <span class="text-muted small">SNMP updated {{ $polledAt->format('d M Y, H:i:s') }}</span>
        @endif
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

    <div id="add-ont" class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0">Detected new ONTs</h5>
            <span class="text-muted small">{{ count($discoveredOnts ?? []) }} awaiting registration</span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>PON</th>
                        <th>Discovered serial</th>
                        <th>Provisioning profile</th>
                        <th>Description</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($discoveredOnts ?? [] as $candidate)
                        <tr>
                            <td>{{ $candidate['pon'] }}</td>
                            <td class="fw-semibold">{{ $candidate['serial'] }}</td>
                            <td colspan="3">
                                <form method="POST" action="{{ route('huwaie.onts.store') }}" class="row g-2 align-items-center">
                                    @csrf
                                    <input type="hidden" name="serial" value="{{ $candidate['serial'] }}">
                                    <div class="col-lg-5">
                                        <select name="profile" class="form-select form-select-sm" required>
                                            <option value="">Select profile and VLAN</option>
                                            @foreach($serviceTemplates as $key => $template)
                                                <option value="{{ $key }}" @selected(old('serial') === $candidate['serial'] && old('profile') === $key)>
                                                    {{ $template['label'] }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-lg-5">
                                        <input name="description" class="form-control form-control-sm" maxlength="32" pattern="[A-Za-z0-9 _.-]+" placeholder="ONT description" required>
                                    </div>
                                    <div class="col-lg-2">
                                        <button class="btn btn-sm btn-primary w-100" type="submit">Add ONT</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-muted py-4">
                                New ONTs appear here when Huawei discovery reports them.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer text-muted small">
            The next free ONT ID is selected automatically. Adding an ONT also creates the service port(s) for its selected profile, named after the ONT description.
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <div>
                <h5 class="mb-0">ONTs</h5>
                <span class="text-muted small">{{ count($onts) }} stored</span>
            </div>
            <form method="POST" action="{{ route('huwaie.onts.refresh') }}"
                  onsubmit="return confirm('Replace the saved ONT list with the current registered ONTs from the Huawei OLT?');">
                @csrf
                <button class="btn btn-sm btn-outline-primary" type="submit">
                    <i class="bx bx-refresh me-1"></i>Fetch ONTs
                </button>
            </form>
        </div>
        <div class="table-responsive">
            <table id="huawei-onts-table" class="datatable table table-sm table-hover text-nowrap align-middle mb-0">
                <thead>
                    <tr>
                        <th>ONT ID</th>
                        <th>PON</th>
                        <th>Description</th>
                        <th>Serial number</th>
                        <th>Status</th>
                        <th>Optical RX power</th>
                        <th>Last activity</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($onts as $ont)
                        <tr>
                            <td class="fw-semibold">{{ $ont['id'] }}</td>
                            <td>{{ $ont['pon'] }}</td>
                            <td>{{ $ont['description'] ?? '—' }}</td>
                            <td>{{ $ont['serial'] ?? '—' }}</td>
                            <td>
                                <span class="badge bg-label-{{ $ont['status'] === 'Online' ? 'success' : ($ont['status'] === 'Offline' ? 'secondary' : 'warning') }}">
                                    {{ $ont['status'] }}
                                </span>
                            </td>
                            <td>{{ $ont['rx_power'] ?? '—' }}</td>
                            <td>{{ $ont['last_activity'] ?? '—' }}</td>
                            <td>
                                <div class="d-inline-flex align-items-center gap-1">
                                    <form method="POST" action="{{ route('huwaie.onts.refresh-rx-power') }}" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="pon_index" value="{{ $ont['pon_index'] }}">
                                        <input type="hidden" name="ont_id" value="{{ $ont['id'] }}">
                                        <button class="btn btn-sm btn-outline-info ont-action-button" type="submit" title="Refresh optical RX power" aria-label="Refresh optical RX power">
                                            <i class="bx bx-refresh"></i>
                                        </button>
                                    </form>
                                    <details class="ont-edit-details">
                                        <summary class="btn btn-sm btn-outline-primary ont-action-button" title="Edit description" aria-label="Edit description">
                                            <i class="bx bx-edit-alt"></i>
                                        </summary>
                                        <form method="POST" action="{{ route('huwaie.onts.update') }}" class="ont-edit-form">
                                            @csrf
                                            @method('PUT')
                                            <input type="hidden" name="pon_index" value="{{ $ont['pon_index'] }}">
                                            <input type="hidden" name="ont_id" value="{{ $ont['id'] }}">
                                            <input name="description" class="form-control form-control-sm ont-description-input" maxlength="32" pattern="[A-Za-z0-9 _.-]+" value="{{ $ont['description'] ?? '' }}" aria-label="ONT description" required>
                                            <button class="btn btn-sm btn-primary ont-action-button" type="submit" title="Save description" aria-label="Save description">
                                                <i class="bx bx-save"></i>
                                            </button>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('huwaie.onts.destroy') }}" class="d-inline" onsubmit="return confirm('Delete this ONT and its service ports from the Huawei OLT and database?');">
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="pon_index" value="{{ $ont['pon_index'] }}">
                                        <input type="hidden" name="ont_id" value="{{ $ont['id'] }}">
                                        <input type="hidden" name="confirm" value="1">
                                        <button class="btn btn-sm btn-outline-danger ont-action-button" type="submit" title="Delete ONT" aria-label="Delete ONT">
                                            <i class="bx bx-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">
                                No ONTs are saved yet. Use Fetch ONTs to load the registered ONTs from the Huawei OLT.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<style>
#huawei-onts-table_wrapper {
    padding: 0.75rem 1rem 0;
}
#huawei-onts-table_wrapper .dt-layout-row {
    align-items: center;
    gap: 0.75rem;
}
#huawei-onts-table_wrapper .dt-layout-row:first-child {
    margin-bottom: 0.75rem;
}
#huawei-onts-table_wrapper .dt-length,
#huawei-onts-table_wrapper .dt-search {
    display: flex;
    align-items: center;
    gap: 0.5rem;
}
#huawei-onts-table_wrapper .dt-length select,
#huawei-onts-table_wrapper .dt-search input {
    height: 38px;
    margin: 0;
}
#huawei-onts-table_wrapper .dt-length select {
    min-width: 78px;
}
#huawei-onts-table_wrapper .dt-search input {
    width: 220px;
}
#huawei-onts-table_wrapper .dt-length label,
#huawei-onts-table_wrapper .dt-search label {
    margin: 0;
}
#huawei-onts-table_wrapper table {
    width: 100% !important;
}
#huawei-onts-table {
    font-size: 0.875rem;
    white-space: nowrap;
}
#huawei-onts-table th,
#huawei-onts-table td {
    padding: 0.35rem 0.55rem;
    vertical-align: middle;
}
#huawei-onts-table .ont-action-button {
    display: inline-flex;
    width: 1.8rem;
    height: 1.8rem;
    align-items: center;
    justify-content: center;
    padding: 0;
}
#huawei-onts-table .ont-edit-details {
    display: inline-block;
    vertical-align: middle;
}
#huawei-onts-table .ont-edit-details summary {
    list-style: none;
    cursor: pointer;
}
#huawei-onts-table .ont-edit-details summary::-webkit-details-marker {
    display: none;
}
#huawei-onts-table .ont-edit-details[open] {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
#huawei-onts-table .ont-edit-form {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
}
#huawei-onts-table .ont-description-input {
    width: 11rem;
}
@media (max-width: 575.98px) {
    #huawei-onts-table_wrapper .dt-layout-row,
    #huawei-onts-table_wrapper .dt-layout-row:first-child {
        display: flex;
        flex-direction: column;
        align-items: stretch;
    }
    #huawei-onts-table_wrapper .dt-search,
    #huawei-onts-table_wrapper .dt-length {
        justify-content: space-between;
    }
    #huawei-onts-table_wrapper .dt-search input {
        width: min(220px, 65vw);
    }
}
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (window.jQuery && jQuery.fn.DataTable && document.querySelector('#huawei-onts-table')) {
        jQuery('#huawei-onts-table').DataTable({
            pageLength: 25,
            lengthMenu: [25, 50, 100],
            scrollX: true,
            order: [[0, 'asc'], [1, 'asc']],
            layout: {
                topStart: 'pageLength',
                topEnd: 'search',
                bottomStart: 'info',
                bottomEnd: 'paging',
            },
            columnDefs: [
                { orderable: false, targets: 7 },
                { searchable: false, targets: 7 },
            ],
            language: {
                search: 'Search ONTs:',
                emptyTable: 'No ONTs were returned by the configured Huawei MIB table.',
            },
        });
    }
});
</script>
@endpush