@foreach($servicePorts as $servicePort)
    <tr class="text-center text-nowrap" data-pon-index="{{ $servicePort['pon_index'] }}" data-pon-name="{{ $servicePort['pon'] }}">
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
