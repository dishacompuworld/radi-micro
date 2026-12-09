@forelse($discoveredOnts as $candidate)
    <tr data-discovered-ont-row>
        <td>{{ $candidate['pon'] }}</td>
        <td class="fw-semibold">{{ $candidate['serial'] }}</td>
        <td colspan="3">
            <form method="POST" action="{{ route('huwaie.onts.store') }}" class="row g-2 align-items-center ont-add-form">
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
    <tr data-discovered-empty-row>
        <td colspan="5" class="text-center text-muted py-4">
            No new ONTs are waiting for registration. Fetch new ONTs to scan again.
        </td>
    </tr>
@endforelse
