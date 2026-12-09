<tr data-ont-key="{{ $ont['pon_index'] }}:{{ $ont['id'] }}">
    <td class="fw-semibold">{{ $ont['id'] }}</td>
    <td>{{ $ont['pon'] }}</td>
    <td data-ont-description>{{ $ont['description'] ?? '—' }}</td>
    <td>{{ $ont['serial'] ?? '—' }}</td>
    <td data-ont-status>
        <span class="badge bg-label-{{ $ont['status'] === 'Online' ? 'success' : ($ont['status'] === 'Offline' ? 'secondary' : 'warning') }}">
            {{ $ont['status'] }}
        </span>
    </td>
    <td data-ont-last-down-cause>
        @if(($ont['last_down_cause'] ?? null) === null)
            —
        @elseif(in_array($ont['last_down_cause'] ?? null, [1, 2, 3, 4], true))
            Fiber fault ({{ $ont['last_down_cause'] }})
        @elseif(($ont['last_down_cause'] ?? null) === 13)
            Dying Gasp (13)
        @elseif(($ont['last_down_cause'] ?? null) === 8)
            Suspended (8)
        @else
            {{ $ont['last_down_cause'] }}
        @endif
    </td>
    <td
        data-ont-rx-power
        data-order="{{ $ont['rx_power_dbm'] ?? '' }}"
        @if(($ont['rx_power_dbm'] ?? null) !== null)
            class="{{ $ont['rx_power_dbm'] <= -26 ? 'text-danger' : 'text-success' }}"
        @endif
    >{{ $ont['rx_power'] ?? '—' }}</td>
    @php($lastActivity = $ont['last_activity'] ?? null)
    <td data-ont-last-activity>{{ $lastActivity ? \Illuminate\Support\Carbon::parse($lastActivity)->format('Y-m-d H:i:s') : '—' }}</td>
    @unless($readOnly ?? false)
    <td>
        <div class="d-inline-flex align-items-center gap-1">
            <form method="POST" action="{{ route('huwaie.onts.refresh-rx-power') }}" class="d-inline ont-refresh-form">
                @csrf
                <input type="hidden" name="pon_index" value="{{ $ont['pon_index'] }}">
                <input type="hidden" name="ont_id" value="{{ $ont['id'] }}">
                <button class="btn btn-sm btn-outline-info ont-action-button" type="submit" title="Refresh ONT status, RX power, last activity, and last down cause" aria-label="Refresh ONT status, RX power, last activity, and last down cause">
                    <i class="bx bx-refresh"></i>
                </button>
            </form>
            <form method="POST" action="{{ route('huwaie.onts.reboot') }}" class="d-inline ont-reboot-form">
                @csrf
                <input type="hidden" name="pon_index" value="{{ $ont['pon_index'] }}">
                <input type="hidden" name="ont_id" value="{{ $ont['id'] }}">
                <button class="btn btn-sm btn-outline-warning ont-action-button" type="submit" title="Reboot ONT" aria-label="Reboot ONT">
                    <i class="bx bx-revision"></i>
                </button>
            </form>
            @can('edit-huwaie-description')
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
            @endcan
            @can('delete-huwaie-ont')
            <form method="POST" action="{{ route('huwaie.onts.destroy') }}" class="d-inline ont-delete-form">
                @csrf
                @method('DELETE')
                <input type="hidden" name="pon_index" value="{{ $ont['pon_index'] }}">
                <input type="hidden" name="ont_id" value="{{ $ont['id'] }}">
                <input type="hidden" name="confirm" value="1">
                <input type="hidden" name="delete_from_database" value="0">
                <button class="btn btn-sm btn-outline-danger ont-action-button" type="submit" title="Delete ONT" aria-label="Delete ONT">
                    <i class="bx bx-trash"></i>
                </button>
            </form>
            @endcan
        </div>
    </td>
    @endunless
</tr>
