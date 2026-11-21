@extends('layouts.admin')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="mb-4">
        <h4 class="mb-1">{{ $title }}</h4>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb breadcrumb-style1 mb-0">
                <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
                <li class="breadcrumb-item"><a href="{{ route('huwaie.dashboard') }}">Huawei OLT</a></li>
                <li class="breadcrumb-item active">Edit Service</li>
            </ol>
        </nav>
    </div>

    @if(session('status'))
        <div class="alert alert-success" role="alert">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    <div id="add-service-port" class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">Add Service Port</h5>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('huwaie.service-ports.store') }}" class="row g-3 align-items-end">
                @csrf
                <div class="col-12">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <span class="form-label d-block">Service-port number</span>
                            <div class="form-check">
                                <input id="service-port-number-auto" name="service_port_number_mode" type="radio" value="auto" class="form-check-input" @checked(old('service_port_number_mode', 'auto') === 'auto') required>
                                <label class="form-check-label" for="service-port-number-auto">Automatic (OLT assigns)</label>
                            </div>
                            <div class="form-check">
                                <input id="service-port-number-manual" name="service_port_number_mode" type="radio" value="manual" class="form-check-input" @checked(old('service_port_number_mode') === 'manual')>
                                <label class="form-check-label" for="service-port-number-manual">Manual</label>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label" for="service-port-start-id">Manual ID</label>
                            <input id="service-port-start-id" name="service_port_start_id" type="number" min="1" step="1" class="form-control form-control-sm" value="{{ old('service_port_start_id') }}" @disabled(old('service_port_number_mode', 'auto') !== 'manual') @required(old('service_port_number_mode') === 'manual')>
                            <div class="form-text">Choose an unused ID.</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="service-port-pon">PON</label>
                    <select id="service-port-pon" name="pon_index" class="form-select" required>
                        @foreach(config('huawei_olt.pon_ports', []) as $index => $pon)
                            <option value="{{ $index }}">{{ $pon }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-1">
                    <label class="form-label" for="service-port-ont">ONT ID</label>
                    <input id="service-port-ont" name="ont_id" type="number" min="0" max="127" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="service-port-profile">Service profile</label>
                    <select id="service-port-profile" name="profile" class="form-select" required>
                        <option value="">Select profile and VLAN</option>
                        @foreach($serviceTemplates as $key => $template)
                            <option value="{{ $key }}">{{ $template['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="service-port-name">Service port name</label>
                    <input id="service-port-name" name="service_port_name" class="form-control" maxlength="32" pattern="[A-Za-z0-9 _.-]+" value="{{ old('service_port_name') }}" required>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-primary w-100" type="submit">Add service port(s)</button>
                </div>
            </form>
        </div>
        <div class="card-footer text-muted small">
            A trunk profile creates VLAN 8, 11, 50, and 51 service ports with the configured GEM port. In Manual mode, the starting ID and next three consecutive IDs are used.
        </div>
    </div>

    <script>
        (function () {
            const autoMode = document.getElementById('service-port-number-auto');
            const manualMode = document.getElementById('service-port-number-manual');
            const servicePortId = document.getElementById('service-port-start-id');
            const updateServicePortId = function () {
                servicePortId.disabled = !manualMode.checked;
                servicePortId.required = manualMode.checked;
            };

            autoMode.addEventListener('change', updateServicePortId);
            manualMode.addEventListener('change', updateServicePortId);
            updateServicePortId();
        })();
    </script>

    <div id="edit-service" class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">Edit Service Port</h5>
        </div>
        <div class="card-body">
            <p class="text-muted small mb-3">
                Editing deletes the service port using SNMP, applies the selected ONT line/service profiles, then recreates the service port through the OLT CLI. This may interrupt other services on the ONT and assigns a new service-port ID. Single-VLAN profiles determine the VLAN; trunk edits keep the existing VLAN. The OLT applies its traffic defaults; reapply the description if required.
            </p>
            <form method="POST" action="{{ route('huwaie.service-ports.update') }}" class="row g-3 align-items-end mb-3">
                @csrf
                @method('PUT')
                <div class="col-md-2">
                    <label class="form-label" for="edit-service-port-id">Service-port ID</label>
                    <input id="edit-service-port-id" name="service_port_id" type="number" min="0" class="form-control" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="edit-service-port-pon">PON</label>
                    <select id="edit-service-port-pon" name="pon_index" class="form-select" required>
                        @foreach(config('huawei_olt.pon_ports', []) as $index => $pon)
                            <option value="{{ $index }}">{{ $pon }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-1">
                    <label class="form-label" for="edit-service-port-ont">ONT ID</label>
                    <input id="edit-service-port-ont" name="ont_id" type="number" min="0" max="127" class="form-control" required>
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="edit-service-port-profile">Profile</label>
                    <select id="edit-service-port-profile" name="profile" class="form-select" required>
                        <option value="">Select profile</option>
                        @foreach($serviceTemplates as $key => $template)
                            <option value="{{ $key }}">{{ $template['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-outline-primary w-100" type="submit">Edit service port</button>
                </div>
            </form>
        </div>
    </div>

    <div id="delete-service-port" class="card mb-4">
        <div class="card-header">
            <h5 class="mb-0">Delete Service Port</h5>
        </div>
        <div class="card-body">
            <form method="POST" action="{{ route('huwaie.service-ports.destroy') }}" class="row g-3 align-items-end" onsubmit="return confirm('Delete this Huawei service port? Confirm the PON and ONT ID before continuing.');">
                @csrf
                @method('DELETE')
                <input type="hidden" name="confirm" value="1">
                <div class="col-md-3">
                    <label class="form-label" for="delete-service-port-id">Service-port ID</label>
                    <input id="delete-service-port-id" name="service_port_id" type="number" min="0" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="delete-service-port-pon">PON</label>
                    <select id="delete-service-port-pon" name="pon_index" class="form-select" required>
                        @foreach(config('huawei_olt.pon_ports', []) as $index => $pon)
                            <option value="{{ $index }}">{{ $pon }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="delete-service-port-ont">ONT ID</label>
                    <input id="delete-service-port-ont" name="ont_id" type="number" min="0" max="127" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <button class="btn btn-outline-danger w-100" type="submit">Delete service port</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection