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
            @if($polledAt)
                <span class="text-muted small text-nowrap">SNMP updated {{ $polledAt->format('d M Y, H:i:s') }}</span>
            @endif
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

    <div class="row g-3 mb-4">
        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted mb-2">OLT status</div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-label-{{ $olt['status'] === 'Online' ? 'success' : 'danger' }}">
                            {{ $olt['status'] }}
                        </span>
                        <span class="fw-semibold">{{ $olt['name'] }}</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted mb-2">Connected ONTs</div>
                    <div class="fs-3 fw-semibold">{{ $connectedOntCount ?? '—' }}</div>
                    <div class="small text-muted">Currently online</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted mb-2">Active PON ports</div>
                    <div class="fs-3 fw-semibold">{{ $activePortCount ?? '—' }}</div>
                    <div class="small text-muted">With at least one online ONT</div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="text-muted mb-2">OLT uptime</div>
                    <div class="fw-semibold">{{ $olt['uptime'] ?? '—' }}</div>
                    <div class="small text-muted text-truncate" title="{{ $olt['description'] ?? '' }}">
                        {{ $olt['description'] ?? 'System description unavailable' }}
                    </div>
                    <div class="small text-muted mt-2">Highest board temperature</div>
                    <div class="fw-semibold">{{ $olt['temperature'] ?? '—' }}</div>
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