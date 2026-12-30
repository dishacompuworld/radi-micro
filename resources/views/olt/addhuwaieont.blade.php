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
                    <li class="breadcrumb-item active">ONTs</li>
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

    @can('huwaie-discover-ont')
    <div id="add-ont" class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <h5 class="mb-0">Detected new ONTs</h5>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small"><span id="discovered-ont-count">{{ count($discoveredOnts ?? []) }}</span> awaiting registration</span>
                <button id="fetch-new-onts-button" class="btn btn-sm btn-outline-primary" type="button"
                        data-url="{{ route('huwaie.onts.discover') }}" aria-controls="discovered-ont-rows">
                    <i class="bx bx-search me-1"></i>Fetch new ONTs
                </button>
            </div>
        </div>
        <div id="ont-discovery-feedback" class="alert d-none mx-3 mt-3 mb-0" role="status" aria-live="polite"></div>
        <div class="table-responsive">
            <table id="discovered-onts-table" class="table table-hover mb-0">
                <thead>
                    <tr>
                        <th>PON</th>
                        <th>Discovered serial</th>
                        <th>Provisioning profile</th>
                        <th>Description</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="discovered-ont-rows">
                    @include('olt.partials.discovered-ont-rows', [
                        'discoveredOnts' => $discoveredOnts ?? [],
                        'serviceTemplates' => $serviceTemplates,
                    ])
                </tbody>
            </table>
        </div>
        <div class="card-footer text-muted small">
            The next free ONT ID is selected automatically. Adding an ONT also creates the service port(s) for its selected profile, named after the ONT description.
        </div>
    </div>

    @endcan
    <div class="card">
        <div class="card-header huawei-ont-card-header">
            <div>
                <h5 class="mb-0">{{ $readOnlyOntList ? 'Critical signal maintenance list' : 'ONTs' }}</h5>
                <span class="text-muted small">
                    <span id="stored-ont-count">{{ count($onts) }}</span>
                    {{ $ontFilter === 'fiber' ? 'fiber faults shown' : ($ontFilter === 'critical-signal' ? 'live critical signals · weakest first' : 'stored') }}
                    @if($ontFilter)
                        · <a href="{{ route('huwaie.onts.create') }}">Show all</a>
                    @endif
                </span>
                @if($readOnlyOntList)
                    <div class="small text-muted">Prioritized by lowest RX power; only currently online ONTs below -27.5 dBm are listed.</div>
                @endif
            </div>
            <div id="huawei-pon-filters" class="d-flex flex-wrap justify-content-center gap-1" role="group" aria-label="Filter ONTs by PON">
                @foreach(config('huawei_olt.pon_ports', []) as $ponIndex => $pon)
                    @php
                        $ponIsActive = is_array($activePonIndexes)
                            && in_array((string) $ponIndex, $activePonIndexes, true);
                        $ponStatusKnown = is_array($activePonIndexes);
                    @endphp
                    <button type="button"
                            class="btn btn-sm {{ $ponIsActive ? 'btn-success' : 'btn-outline-secondary' }} huawei-pon-filter"
                            data-pon-index="{{ $ponIndex }}" data-pon-name="{{ $pon }}"
                            data-rows-url="{{ route('huwaie.onts.by-pon', ['ponIndex' => $ponIndex]) }}"
                            data-pon-active="{{ $ponIsActive ? 'true' : 'false' }}"
                            @if($ponStatusKnown && !$ponIsActive) disabled @endif
                            aria-label="Filter ONTs by PON {{ $pon }}{{ $ponStatusKnown ? ($ponIsActive ? ', active with an online ONT' : ', no online ONT detected') : '' }}"
                            aria-pressed="false"
                            title="PON {{ $pon }}{{ $ponStatusKnown ? ($ponIsActive ? ' (active: online ONT)' : ' (no online ONT detected)') : '' }}">{{ $loop->iteration }}</button>
                @endforeach
            </div>
            @if(!$readOnlyOntList)
            @can('fetch-huwaie-ont')
            <form class="huawei-ont-refresh-form" method="POST" action="{{ route('huwaie.onts.refresh') }}"
                  onsubmit="return confirm('Replace the saved ONT list with the current registered ONTs from the Huawei OLT?');">
                @csrf
                <button class="btn btn-sm btn-outline-primary" type="submit">
                    <i class="bx bx-refresh me-1"></i>Fetch ONTs
                </button>
                @if($ontsLastRefreshedAt)
                    <div class="text-muted small mt-1 text-end">
                        Last updated {{ \Illuminate\Support\Carbon::parse($ontsLastRefreshedAt)->format('Y-m-d H:i:s') }}
                    </div>
                @endif
            </form>
            @endcan
            @endif
        </div>
        <div id="ont-action-feedback" class="alert d-none mx-3 mt-3" role="status" aria-live="polite"></div>
        <div class="table-responsive">
            <table id="huawei-onts-table" class="datatable table table-sm table-hover text-nowrap align-middle mb-0">
                <thead>
                    <tr>
                        <th>ONT ID</th>
                        <th>PON</th>
                        <th>Description</th>
                        <th>Serial number</th>
                        <th>Status</th>
                        <th>Last down cause</th>
                        <th>RX Power</th>
                        <th>Last activity</th>
                        @unless($readOnlyOntList)
                        <th>Actions</th>
                        @endunless
                    </tr>
                </thead>
                <tbody>
                    @foreach($onts as $ont)
                        @include('olt.partials.ont-row', ['ont' => $ont, 'readOnly' => $readOnlyOntList])
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="modal fade" id="ont-delete-confirmation" tabindex="-1" aria-labelledby="ont-delete-confirmation-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="ont-delete-confirmation-title">Confirm ONT deletion</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="No"></button>
            </div>
            <div class="modal-body" id="ont-delete-confirmation-message">Are you sure you want to delete this ONT and its service ports from the Huawei OLT?</div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" id="cancel-ont-delete">No</button>
                <button type="button" class="btn btn-danger" id="confirm-ont-delete">Yes</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('page-js')
@php
    $ontTableOrder = $ontFilter === 'critical-signal' ? [[6, 'asc']] : [[0, 'asc'], [1, 'asc']];
    $ontTableColumnDefs = $readOnlyOntList ? [] : [
        ['orderable' => false, 'targets' => 8],
        ['searchable' => false, 'targets' => 8],
    ];
@endphp
<style>
.huawei-ont-card-header {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
    align-items: center;
    gap: 0.75rem;
}
.huawei-ont-refresh-form {
    justify-self: end;
}
.huawei-pon-filter {
    min-width: 1.8rem;
    padding: 0.2rem 0.35rem;
}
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
    table-layout: fixed;
    min-width: 1050px;
}
#huawei-onts-table th,
#huawei-onts-table td {
    padding: 0.35rem 0.55rem;
    vertical-align: middle;
}
#huawei-onts-table th:nth-child(3),
#huawei-onts-table td:nth-child(3) {
    width: 12%;
}
#huawei-onts-table th:nth-child(7),
#huawei-onts-table td:nth-child(7) {
    width: 8%;
}
#huawei-onts-table th:nth-child(9),
#huawei-onts-table td:nth-child(9) {
    width: 18%;
}
#huawei-onts-table td:nth-child(3),
#huawei-onts-table td:nth-child(6),
#huawei-onts-table td:nth-child(7) {
    overflow: hidden;
    text-overflow: ellipsis;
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
@keyframes ont-action-icon-spin {
    to {
        transform: rotate(360deg);
    }
}
#huawei-onts-table .ont-action-button.is-loading i {
    animation: ont-action-icon-spin 0.8s linear infinite;
}
@media (max-width: 991.98px) {
    .huawei-ont-card-header {
        grid-template-columns: 1fr;
        justify-items: center;
        text-align: center;
    }
    .huawei-ont-refresh-form {
        justify-self: center;
    }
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
function showOntActionMessage(success, message) {
    const feedback = document.getElementById('ont-action-feedback');
    if (!feedback) {
        return;
    }

    feedback.className = 'alert mx-3 mt-3 ' + (success ? 'alert-success' : 'alert-danger');
    feedback.textContent = message;
}

let pendingOntDeleteForm = null;
let ontDeleteModal = null;
let ontDeleteInProgress = false;

function setDeleteButtonLoading(button, label) {
    const originalContent = button.innerHTML;
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    button.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-label="' + label + '"></span>';

    return function () {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.innerHTML = originalContent;
    };
}

function removeOntTableRow(row) {
    if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#huawei-onts-table')) {
        const table = jQuery('#huawei-onts-table').DataTable();
        table.row(row).remove().draw(false);
        document.getElementById('stored-ont-count').textContent = table.rows().count();
        return;
    }

    row.remove();
    document.getElementById('stored-ont-count').textContent =
        document.querySelectorAll('#huawei-onts-table tbody tr[data-ont-key]').length;
}

function setOntDeleteConfirmation(form, databaseFallback, message) {
    const title = document.getElementById('ont-delete-confirmation-title');
    const body = document.getElementById('ont-delete-confirmation-message');
    const confirmButton = document.getElementById('confirm-ont-delete');
    const cancelButton = document.getElementById('cancel-ont-delete');
    const databaseFlag = form.querySelector('[name="delete_from_database"]');

    databaseFlag.value = databaseFallback ? '1' : '0';
    title.textContent = databaseFallback ? 'OLT removal unsuccessful' : 'Confirm ONT deletion';
    body.textContent = databaseFallback
        ? message + ' Do you want to delete the ONT and service-port records from this database anyway? This will not remove them from the Huawei OLT.'
        : 'Are you sure you want to delete this ONT and its service ports from the Huawei OLT?';
    confirmButton.textContent = databaseFallback ? 'Delete from database' : 'Yes';
    cancelButton.textContent = databaseFallback ? 'Keep in database' : 'No';
}

document.addEventListener('DOMContentLoaded', function () {
    let ontTable = null;
    if (window.jQuery && jQuery.fn.DataTable && document.querySelector('#huawei-onts-table')) {
        ontTable = jQuery('#huawei-onts-table').DataTable({
            pageLength: 10,
            lengthMenu: [10, 25, 50, 100],
            scrollX: true,
            order: @json($ontTableOrder),
            layout: {
                topStart: 'pageLength',
                topEnd: 'search',
                bottomStart: 'info',
                bottomEnd: 'paging',
            },
            columnDefs: @json($ontTableColumnDefs),
            language: {
                search: 'Search ONTs:',
                emptyTable: @json($ontFilter === 'fiber'
                    ? 'No stored ONTs currently match the fiber-fault filter.'
                    : ($ontFilter === 'critical-signal'
                        ? 'No online ONTs currently have RX power below -27.5 dBm.'
                        : 'No ONTs are saved yet. Use Fetch ONTs to load the registered ONTs from the Huawei OLT.')),
            },
        });
    }

    const ponFilterButtons = Array.from(document.querySelectorAll('.huawei-pon-filter'));
    let selectedPon = null;
    let loadedPon = @json($initialPonIndex ?? null);
    let ponLoadRequest = 0;
    const loadPonRows = @json($ontFilter === null);
    ponFilterButtons.forEach(function (button) {
        button.addEventListener('click', async function () {
            if (
                selectedPon === button.dataset.ponName
                && (!loadPonRows || loadedPon === button.dataset.ponIndex)
            ) {
                return;
            }
            selectedPon = button.dataset.ponName;

            ponFilterButtons.forEach(function (filterButton) {
                const isSelected = filterButton.dataset.ponName === selectedPon;
                const isActive = filterButton.dataset.ponActive === 'true';
                filterButton.classList.toggle('btn-primary', isSelected);
                filterButton.classList.toggle('btn-success', !isSelected && isActive);
                filterButton.classList.toggle('btn-outline-secondary', !isSelected && !isActive);
                filterButton.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            });

            if (loadPonRows) {
                if (button.dataset.ponIndex === loadedPon) {
                    return;
                }

                const requestId = ++ponLoadRequest;
                try {
                    const response = await fetch(button.dataset.rowsUrl, {
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                    });
                    const result = await response.json().catch(function () {
                        return {};
                    });

                    if (
                        !response.ok
                        || result.success !== true
                        || result.pon_index !== button.dataset.ponIndex
                        || typeof result.rows_html !== 'string'
                        || !Number.isInteger(result.count)
                    ) {
                        throw new Error(result.message || 'ONTs for the selected PON could not be loaded.');
                    }

                    if (requestId !== ponLoadRequest || selectedPon !== button.dataset.ponName) {
                        return;
                    }

                    const rowsTemplate = document.createElement('template');
                    rowsTemplate.innerHTML = result.rows_html.trim();
                    const rows = Array.from(rowsTemplate.content.querySelectorAll('tr[data-ont-key]'));
                    if (rows.length !== result.count) {
                        throw new Error('ONT rows for the selected PON could not be displayed.');
                    }

                    const tableBody = document.querySelector('#huawei-onts-table tbody');
                    if (!tableBody) {
                        throw new Error('The ONT table is unavailable.');
                    }
                    if (ontTable) {
                        ontTable.clear();
                        ontTable.rows.add(rows).draw();
                    } else {
                        tableBody.replaceChildren(...rows);
                    }

                    document.getElementById('stored-ont-count').textContent = String(result.count);
                    loadedPon = button.dataset.ponIndex;
                    const feedback = document.getElementById('ont-action-feedback');
                    feedback.className = 'alert d-none mx-3 mt-3';
                    feedback.textContent = '';
                } catch (error) {
                    if (requestId === ponLoadRequest) {
                        showOntActionMessage(false, error.message || 'ONTs for the selected PON could not be loaded.');
                    }
                }
                return;
            }

            if (ontTable) {
                const ponSearch = '^' + selectedPon.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$';
                ontTable.column(1).search(ponSearch, true, false).draw();
                return;
            }

            document.querySelectorAll('#huawei-onts-table tbody tr[data-ont-key]').forEach(function (row) {
                const ponCell = row.querySelector('td:nth-child(2)');
                row.hidden = ponCell.textContent.trim() !== selectedPon;
            });
        });
    });
    const firstAvailablePonButton = ponFilterButtons.find(function (button) {
        return !button.disabled;
    });
    if (firstAvailablePonButton) {
        firstAvailablePonButton.click();
    }

    const deleteModalElement = document.getElementById('ont-delete-confirmation');
    if (deleteModalElement && window.bootstrap && bootstrap.Modal) {
        ontDeleteModal = bootstrap.Modal.getOrCreateInstance(deleteModalElement, {
            backdrop: 'static',
            keyboard: false,
        });
        document.getElementById('confirm-ont-delete').addEventListener('click', async function () {
            if (!pendingOntDeleteForm) {
                return;
            }

            const form = pendingOntDeleteForm;
            const confirmButton = document.getElementById('confirm-ont-delete');
            const cancelButton = document.getElementById('cancel-ont-delete');
            const closeButton = deleteModalElement.querySelector('.btn-close');
            const row = form.closest('tr');
            const deleteButton = form.querySelector('button[type="submit"]');
            const restoreConfirmButton = setDeleteButtonLoading(confirmButton, 'Deleting');
            const restoreDeleteButton = setDeleteButtonLoading(deleteButton, 'Deleting');
            let showDatabaseFallback = false;
            let databaseFallbackMessage = '';
            ontDeleteInProgress = true;
            cancelButton.disabled = true;
            closeButton.disabled = true;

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

                if (!response.ok && result.fallback_available === true) {
                    showDatabaseFallback = true;
                    databaseFallbackMessage = result.message || 'The OLT did not confirm deletion.';
                    setOntDeleteConfirmation(form, true, databaseFallbackMessage);
                    restoreDeleteButton();
                    return;
                }

                if (!response.ok || result.success !== true) {
                    throw new Error(result.message || 'The ONT could not be deleted.');
                }

                removeOntTableRow(row);
                pendingOntDeleteForm = null;
                ontDeleteModal.hide();
                showOntActionMessage(true, result.message || 'ONT deleted successfully.');
            } catch (error) {
                showOntActionMessage(false, error.message || 'The ONT could not be deleted.');
                restoreDeleteButton();
            } finally {
                ontDeleteInProgress = false;
                restoreConfirmButton();
                if (showDatabaseFallback && pendingOntDeleteForm === form) {
                    setOntDeleteConfirmation(form, true, databaseFallbackMessage);
                }
                cancelButton.disabled = false;
                closeButton.disabled = false;
            }
        });
        document.getElementById('cancel-ont-delete').addEventListener('click', function () {
            if (pendingOntDeleteForm) {
                setOntDeleteConfirmation(pendingOntDeleteForm, false);
            }
            pendingOntDeleteForm = null;
            ontDeleteModal.hide();
        });
        deleteModalElement.addEventListener('hidden.bs.modal', function () {
            if (!ontDeleteInProgress) {
                if (pendingOntDeleteForm) {
                    setOntDeleteConfirmation(pendingOntDeleteForm, false);
                }
                pendingOntDeleteForm = null;
            }
        });
    }
});

document.addEventListener('click', async function (event) {
    const fetchButton = event.target.closest('#fetch-new-onts-button');
    if (!fetchButton) {
        return;
    }

    const originalContent = fetchButton.innerHTML;
    const feedback = document.getElementById('ont-discovery-feedback');
    fetchButton.disabled = true;
    fetchButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Fetching...';
    feedback.classList.add('d-none');
    feedback.textContent = '';

    try {
        const response = await fetch(fetchButton.dataset.url, {
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });
        const result = await response.json().catch(function () {
            return {};
        });

        if (
            !response.ok
            || result.success !== true
            || !Number.isInteger(result.count)
            || typeof result.rows_html !== 'string'
        ) {
            throw new Error(result.message || 'New ONTs could not be fetched.');
        }

        const rows = document.getElementById('discovered-ont-rows');
        const count = document.getElementById('discovered-ont-count');
        rows.innerHTML = result.rows_html;
        count.textContent = String(result.count);
    } catch (error) {
        feedback.className = 'alert alert-warning mx-3 mt-3 mb-0';
        feedback.textContent = error.message || 'New ONTs could not be fetched.';
    } finally {
        fetchButton.disabled = false;
        fetchButton.innerHTML = originalContent;
    }
});

document.addEventListener('submit', async function (event) {
    const deleteForm = event.target.closest('.ont-delete-form');
    if (deleteForm) {
        event.preventDefault();
        if (!ontDeleteModal) {
            showOntActionMessage(false, 'The ONT deletion confirmation dialog is unavailable.');
            return;
        }

        setOntDeleteConfirmation(deleteForm, false);
        pendingOntDeleteForm = deleteForm;
        ontDeleteModal.show();
        return;
    }

    const editForm = event.target.closest('.ont-edit-form');
    if (editForm) {
        event.preventDefault();
        const saveButton = editForm.querySelector('button[type="submit"]');
        saveButton.disabled = true;
        saveButton.classList.add('is-loading');

        try {
            const response = await fetch(editForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(editForm),
                credentials: 'same-origin',
            });
            const result = await response.json().catch(function () {
                return {};
            });

            if (!response.ok || result.success !== true || typeof result.description !== 'string') {
                throw new Error(result.message || 'The ONT description could not be updated.');
            }

            const row = editForm.closest('tr');
            row.querySelector('[data-ont-description]').textContent = result.description;
            editForm.querySelector('[name="description"]').value = result.description;
            editForm.closest('details').open = false;

            if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#huawei-onts-table')) {
                jQuery('#huawei-onts-table').DataTable().row(row).invalidate('dom').draw(false);
            }

            showOntActionMessage(true, result.message || 'ONT description updated successfully.');
        } catch (error) {
            showOntActionMessage(false, error.message || 'The ONT description could not be updated.');
        } finally {
            saveButton.disabled = false;
            saveButton.classList.remove('is-loading');
        }

        return;
    }

    const addForm = event.target.closest('.ont-add-form');
    if (addForm) {
        event.preventDefault();
        const addButton = addForm.querySelector('button[type="submit"]');
        const originalContent = addButton.innerHTML;
        addButton.disabled = true;
        addButton.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';

        try {
            const response = await fetch(addForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(addForm),
                credentials: 'same-origin',
            });
            const result = await response.json().catch(function () {
                return {};
            });

            if (!response.ok || result.success !== true || typeof result.row_html !== 'string') {
                throw new Error(result.message || 'The ONT could not be added.');
            }

            const template = document.createElement('template');
            template.innerHTML = result.row_html.trim();
            const newRow = template.content.firstElementChild;
            const tableBody = document.querySelector('#huawei-onts-table tbody');
            if (!newRow || newRow.tagName !== 'TR' || !tableBody) {
                throw new Error('The ONT was added, but its table row could not be displayed.');
            }

            const table = window.jQuery
                && jQuery.fn.DataTable
                && jQuery.fn.DataTable.isDataTable('#huawei-onts-table')
                ? jQuery('#huawei-onts-table').DataTable()
                : null;
            if (table) {
                const existingRow = Array.from(table.rows().nodes().toArray()).find(function (row) {
                    return row.dataset.ontKey === newRow.dataset.ontKey;
                });
                if (existingRow) {
                    table.row(existingRow).remove();
                }
            } else {
                const existingRow = Array.from(tableBody.querySelectorAll('tr[data-ont-key]')).find(function (row) {
                    return row.dataset.ontKey === newRow.dataset.ontKey;
                });
                if (existingRow) {
                    existingRow.remove();
                }
            }

            const emptyRowCell = tableBody.querySelector('td[colspan="8"]');
            if (emptyRowCell) {
                emptyRowCell.closest('tr').remove();
            }

            if (table) {
                table.row.add(newRow).draw(false);
                document.getElementById('stored-ont-count').textContent = table.rows().count();
            } else {
                tableBody.appendChild(newRow);
                document.getElementById('stored-ont-count').textContent =
                    tableBody.querySelectorAll('tr[data-ont-key]').length;
            }

            const discoveredBody = addForm.closest('tbody');
            addForm.closest('tr').remove();
            const remainingDiscovered = discoveredBody.querySelectorAll('[data-discovered-ont-row]').length;
            document.getElementById('discovered-ont-count').textContent = remainingDiscovered;
            if (remainingDiscovered === 0) {
                const emptyDiscoveredRow = document.createElement('tr');
                emptyDiscoveredRow.setAttribute('data-discovered-empty-row', '');
                emptyDiscoveredRow.innerHTML = '<td colspan="5" class="text-center text-muted py-4">No new ONTs are waiting for registration. Fetch new ONTs to scan again.</td>';
                discoveredBody.appendChild(emptyDiscoveredRow);
            }

            showOntActionMessage(true, result.message || 'ONT added successfully.');
        } catch (error) {
            showOntActionMessage(false, error.message || 'The ONT could not be added.');
        } finally {
            addButton.disabled = false;
            addButton.innerHTML = originalContent;
        }

        return;
    }

    const refreshForm = event.target.closest('.ont-refresh-form');
    if (refreshForm) {
        event.preventDefault();
        const refreshButton = refreshForm.querySelector('button[type="submit"]');
        const originalContent = refreshButton.innerHTML;
        refreshButton.disabled = true;
        refreshButton.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';

        try {
            const response = await fetch(refreshForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: new FormData(refreshForm),
                credentials: 'same-origin',
            });
            const result = await response.json().catch(function () {
                return {};
            });

            if (!response.ok || result.success !== true || !result.ont) {
                throw new Error(result.message || 'ONT telemetry could not be refreshed.');
            }

            showOntActionMessage(true, result.message || 'ONT telemetry refreshed successfully.');
            const row = refreshForm.closest('tr');
            const statusCell = row.querySelector('[data-ont-status]');
            const statusBadge = statusCell.querySelector('.badge');
            const statusClass = {
                Online: 'success',
                Offline: 'secondary',
                Unknown: 'warning',
            }[result.ont.status] || 'warning';
            statusBadge.className = 'badge bg-label-' + statusClass;
            statusBadge.textContent = result.ont.status;
            const rxPowerCell = row.querySelector('[data-ont-rx-power]');
            const rxPower = result.ont.rx_power || '';
            const rxPowerMatch = rxPower.match(/^\s*([-+]?\d+(?:\.\d+)?)\s*dBm\s*$/i);
            rxPowerCell.textContent = rxPower || '—';
            rxPowerCell.setAttribute('data-order', rxPowerMatch ? rxPowerMatch[1] : '');
            rxPowerCell.classList.remove('text-danger', 'text-success');
            if (rxPowerMatch) {
                rxPowerCell.classList.add(Number(rxPowerMatch[1]) <= -26 ? 'text-danger' : 'text-success');
            }
            row.querySelector('[data-ont-last-activity]').textContent = result.ont.last_activity || '—';
            const lastDownCause = result.ont.last_down_cause;
            const numericCause = lastDownCause === null || lastDownCause === ''
                ? null
                : Number(lastDownCause);
            let lastDownCauseText = '—';
            if (numericCause !== null && Number.isFinite(numericCause)) {
                if ([1, 2, 3, 4].includes(numericCause)) {
                    lastDownCauseText = 'Fiber fault (' + numericCause + ')';
                } else if (numericCause === 13) {
                    lastDownCauseText = 'Dying Gasp (13)';
                } else if (numericCause === 8) {
                    lastDownCauseText = 'Suspended (8)';
                } else {
                    lastDownCauseText = String(numericCause);
                }
            }
            row.querySelector('[data-ont-last-down-cause]').textContent = lastDownCauseText;

            if (window.jQuery && jQuery.fn.DataTable && jQuery.fn.DataTable.isDataTable('#huawei-onts-table')) {
                jQuery('#huawei-onts-table').DataTable().row(row).invalidate('dom').draw(false);
            }

            refreshButton.innerHTML = '<i class="bx bx-check"></i>';
            refreshButton.title = result.message;
            window.setTimeout(function () {
                refreshButton.disabled = false;
                refreshButton.innerHTML = originalContent;
                refreshButton.title = 'Refresh ONT status, RX power, last activity, and last down cause';
            }, 1200);
        } catch (error) {
            showOntActionMessage(false, error.message || 'ONT telemetry could not be refreshed.');
            refreshButton.disabled = false;
            refreshButton.innerHTML = originalContent;
        }

        return;
    }

    const form = event.target.closest('.ont-reboot-form');
    if (!form) {
        return;
    }

    event.preventDefault();
    if (!window.confirm('Reboot this ONT? Its connected users will lose service briefly.')) {
        return;
    }

    const button = form.querySelector('button[type="submit"]');
    const originalContent = button.innerHTML;
    button.disabled = true;
    button.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>';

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
            throw new Error(result.message || 'The ONT reboot request failed.');
        }

        showOntActionMessage(true, result.message || 'The ONT reboot request was accepted.');
    } catch (error) {
        showOntActionMessage(false, error.message || 'The ONT reboot request failed.');
    } finally {
        button.disabled = false;
        button.innerHTML = originalContent;
    }
});
</script>
@endpush
