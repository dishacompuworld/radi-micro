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

    <div class="card">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h5 class="mb-0">Huawei OLT Service Ports</h5>
            <span class="text-muted small">{{ count($servicePorts) }} service port(s)</span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
            <table id="huawei-service-ports-table" class="table table-sm table-hover align-middle mb-0 w-100">
                <thead>
                    <tr class="text-center text-nowrap">
                        <th>Service Port</th>
                        <th>PON</th>
                        <th>ONT ID</th>
                        <th>Type</th>
                        <th>S-VLAN</th>
                        <th>C-VLAN</th>
                        <th>Tag Transform</th>
                        <th class="text-start">Description</th>
                        <th>Admin Status</th>
                        <th>Oper Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($servicePorts as $servicePort)
                        <tr class="text-center text-nowrap">
                            <td>{{ $servicePort['id'] }}</td>
                            <td>{{ $servicePort['pon'] }}</td>
                            <td>{{ $servicePort['ont_id'] }}</td>
                            <td>{{ $servicePort['flow_type'] }}</td>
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
                                            <form method="POST" action="{{ route('huwaie.service-ports.destroy') }}" class="m-0"
                                                  onsubmit="return confirm('Delete service port {{ $servicePort['id'] }} for PON {{ $servicePort['pon'] }}, ONT {{ $servicePort['ont_id'] }}?');">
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
#huawei-service-ports-table td:nth-child(8) {
    max-width: 18rem;
    overflow: hidden;
    text-overflow: ellipsis;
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
    if (window.jQuery && jQuery.fn.DataTable && document.querySelector('#huawei-service-ports-table')) {
        jQuery('#huawei-service-ports-table').DataTable({
            pageLength: 25,
            lengthMenu: [25, 50, 100],
            scrollX: true,
            order: [[0, 'asc']],
            autoWidth: false,
            columnDefs: [
                { orderable: false, searchable: false, targets: 10 },
                { className: 'text-center text-nowrap', targets: [0, 1, 2, 3, 4, 5, 6, 8, 9, 10] },
                { className: 'text-start', targets: 7 },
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
});
</script>
@endpush
