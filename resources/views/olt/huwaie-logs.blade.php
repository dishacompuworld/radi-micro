@extends('layouts.admin')

@section('content')
<div class="container-xxl flex-grow-1 container-p-y">
    <div class="row mb-4">
        <div class="col-12">
            <h4 class="mb-3">Huawei OLT Logs</h4>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb breadcrumb-style1 mb-0">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
                    <li class="breadcrumb-item"><a href="{{ route('huwaie.dashboard') }}">Huawei OLT</a></li>
                    <li class="breadcrumb-item active">Logs</li>
                </ol>
            </nav>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="text-muted small">Syslog UDP {{ $port }}</span>
                <span class="border-start mx-1" aria-hidden="true"></span>
                <button id="start-huawei-traps" type="button" class="btn btn-success btn-sm">Start Trap Service</button>
                <button id="stop-huawei-traps" type="button" class="btn btn-danger btn-sm d-none">Stop Trap Service</button>
                <span id="huawei-trap-status" class="badge bg-secondary">Checking...</span>
                <span class="text-muted small">SNMP UDP {{ $trapPort }}</span>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted small" id="last-updated">Waiting for logs...</span>
                <button id="clear-huawei-logs" type="button" class="btn btn-outline-danger btn-sm">Clear Logs</button>
            </div>
        </div>
        <div class="card-body">
            <div class="alert alert-info" role="status">
                Huawei syslog entries from {{ $huaweiSourceIp }} and Huawei MA5800-X2 SNMP traps are shown here.
                Syslog (UDP {{ $port }}) and SNMP traps (UDP {{ $trapPort }}) are received by separate services.
            </div>
            <div id="huawei-trap-service-error" class="alert alert-danger d-none" role="alert"></div>
            <div id="huawei-log-error" class="alert alert-danger d-none" role="alert"></div>
            <div class="row g-2 mb-3">
                <div class="col-lg-9">
                    <input id="huawei-log-search" type="search" class="form-control form-control-sm" placeholder="Search log message or source IP">
                </div>
                <div class="col-lg-3">
                    <select id="huawei-log-severity-filter" class="form-select form-select-sm">
                        <option value="all">All categories</option>
                        <option value="critical">Critical</option>
                        <option value="error">Errors</option>
                        <option value="warning">Warnings</option>
                        <option value="success-critical">Success &amp; Critical</option>
                        <option value="success">Success</option>
                        <option value="informational">Informational</option>
                        <option value="debug">Debug</option>
                        <option value="unknown">Unclassified</option>
                    </select>
                </div>
            </div>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <div id="huawei-log-summary-top" class="text-muted small"></div>
                <nav aria-label="Huawei logs pagination top">
                    <ul class="pagination pagination-sm mb-0" id="huawei-log-pagination-top"></ul>
                </nav>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-striped table-bordered mb-0">
                    <thead>
                        <tr>
                            <th style="width: 1%">Received</th>
                            <th>Message</th>
                        </tr>
                    </thead>
                    <tbody id="huawei-log-body">
                        <tr><td colspan="2" class="text-muted text-center">No logs received yet.</td></tr>
                    </tbody>
                </table>
            </div>
            <div class="d-flex justify-content-between align-items-center mt-2">
                <div id="huawei-log-summary-bottom" class="text-muted small"></div>
                <nav aria-label="Huawei logs pagination bottom">
                    <ul class="pagination pagination-sm mb-0" id="huawei-log-pagination-bottom"></ul>
                </nav>
            </div>
        </div>
    </div>
</div>
@endsection

@push('page-js')
<script>
    $(function () {
        const pageSize = 50;
        const severityNames = ['Emergency', 'Alert', 'Critical', 'Error', 'Warning', 'Notice', 'Informational', 'Debug'];
        const categoryBadges = {
            critical: { label: 'Critical', className: 'bg-danger' },
            error: { label: 'Error', className: 'bg-danger' },
            warning: { label: 'Warning', className: 'bg-warning text-dark' },
            success: { label: 'Success', className: 'bg-success' },
            informational: { label: 'Info', className: 'bg-secondary' },
            debug: { label: 'Debug', className: 'bg-dark' }
        };
        const categoryTextClasses = {
            critical: 'text-danger',
            error: 'text-danger-emphasis',
            warning: 'text-warning',
            success: 'text-success',
            informational: 'text-secondary',
            debug: 'text-dark',
            unknown: 'text-body'
        };
        let logs = [];
        let currentPage = 1;

        function getSeverity(message) {
            const match = message.match(/<(\d+)>/);
            return match ? String(Number(match[1]) % 8) : 'unknown';
        }

        function getCategory(log) {
            if (log.category) {
                return log.category;
            }

            const message = (log.message || '').toLowerCase();
            if (/\[(warning|warn)\]/.test(message)) {
                return 'warning';
            }
            if (/\[(error|err)\]/.test(message)) {
                return 'error';
            }
            if (/\[(critical|crit|emergency|alert)\]/.test(message)) {
                return 'critical';
            }
            if (/\[(info|informational|notice)\]/.test(message)) {
                return 'informational';
            }
            if (/lost|disconnected|deactivated successfully|last down causes|los|dying-gasp|dying gasp/.test(message)) {
                return 'critical';
            }
            if (/\bwarning\b|\bwarn\b|\btimeout\b/.test(message)) {
                return 'warning';
            }
            if (/link was down|link was up/.test(message)) {
                return 'informational';
            }
            if (/\bactivated successfully|\bconnected/.test(message)) {
                return 'success';
            }

            const severity = getSeverity(log.message || '');
            if (['0', '1', '2'].includes(severity)) {
                return 'critical';
            }
            if (severity === '3') {
                return 'error';
            }
            if (severity === '4') {
                return 'warning';
            }
            if (['5', '6'].includes(severity)) {
                return 'informational';
            }
            return severity === '7' ? 'debug' : 'unknown';
        }

        function matchesCategory(log, filter) {
            const category = getCategory(log);
            if (filter === 'success-critical') {
                return category === 'success' || category === 'critical';
            }
            return filter === 'all' || category === filter;
        }

        function renderPagination(totalItems) {
            const totalPages = Math.max(1, Math.ceil(totalItems / pageSize));
            currentPage = Math.min(currentPage, totalPages);
            const start = totalItems === 0 ? 0 : (currentPage - 1) * pageSize + 1;
            const end = Math.min(currentPage * pageSize, totalItems);
            const summary = totalItems === 0 ? '0 records' : 'Showing ' + start + ' to ' + end + ' of ' + totalItems + ' records';

            $('#huawei-log-summary-top, #huawei-log-summary-bottom').text(summary);
            ['#huawei-log-pagination-top', '#huawei-log-pagination-bottom'].forEach(function (selector) {
                const pagination = $(selector).empty();
                if (totalItems === 0) {
                    return;
                }

                function addPage(label, page, disabled, active) {
                    const item = $('<li>').addClass('page-item').toggleClass('disabled', disabled).toggleClass('active', active);
                    const link = $('<a>', { href: '#', class: 'page-link', text: label });
                    link.on('click', function (event) {
                        event.preventDefault();
                        if (!disabled && page !== currentPage) {
                            currentPage = page;
                            renderLogs();
                        }
                    });
                    item.append(link);
                    pagination.append(item);
                }

                addPage('«', currentPage - 1, currentPage === 1, false);
                for (let page = 1; page <= totalPages; page++) {
                    addPage(String(page), page, false, currentPage === page);
                }
                addPage('»', currentPage + 1, currentPage === totalPages, false);
            });
        }

        function renderLogs() {
            const search = $('#huawei-log-search').val().trim().toLowerCase();
            const severityFilter = $('#huawei-log-severity-filter').val();
            const visibleLogs = logs.filter(function (log) {
                const searchText = [log.received, log.source_name, log.source_ip, log.transport, log.version, log.trap_oid, log.message].join(' ').toLowerCase();
                return (!search || searchText.includes(search))
                    && matchesCategory(log, severityFilter);
            });
            const tbody = $('#huawei-log-body').empty();
            renderPagination(visibleLogs.length);

            if (visibleLogs.length === 0) {
                tbody.append(
                    $('<tr>').append(
                        $('<td>', {
                            colspan: 2,
                            class: 'text-muted text-center',
                            text: logs.length === 0 ? 'No logs received yet.' : 'No matching log messages.'
                        })
                    )
                );
                return;
            }

            const pageLogs = visibleLogs.slice((currentPage - 1) * pageSize, currentPage * pageSize);
            pageLogs.forEach(function (log) {
                const row = $('<tr>');
                row.append($('<td>', { class: 'text-nowrap', text: log.received || '-' }));
                const severity = getSeverity(log.message || '');
                const category = getCategory(log);
                const message = $('<td>');
                message.addClass(categoryTextClasses[category] || 'text-body');
                message.text(log.message || log.raw || '');
                if (severity !== 'unknown') {
                    message.attr('title', 'Category: ' + (categoryBadges[category] ? categoryBadges[category].label : 'Unclassified')
                        + '; syslog severity: ' + severityNames[Number(severity)]);
                }
                row.append(message);
                tbody.append(row);
            });
        }

        function refreshTrapStatus() {
            $.get('{{ route('huwaie.logs.traps.status') }}')
                .done(function (status) {
                    const running = !!status.running;
                    const installed = !!status.installed;
                    $('#huawei-trap-status')
                        .removeClass('bg-success bg-secondary bg-danger')
                        .addClass(running ? 'bg-success' : (installed ? 'bg-secondary' : 'bg-danger'))
                        .text(running ? 'Running' : (installed ? 'Stopped' : 'Service not installed'));
                    $('#start-huawei-traps').toggleClass('d-none', running).prop('disabled', !installed);
                    $('#stop-huawei-traps').toggleClass('d-none', !running);
                    if (status.message) {
                        $('#huawei-trap-service-error').removeClass('d-none').text(status.message);
                    } else {
                        $('#huawei-trap-service-error').addClass('d-none').text('');
                    }
                })
                .fail(function () {
                    $('#huawei-trap-status').removeClass('bg-success bg-secondary').addClass('bg-danger').text('Status unavailable');
                });
        }

        function refreshLogs() {
            $.get('{{ route('huwaie.logs.recent') }}')
                .done(function (response) {
                    logs = response.logs || [];
                    $('#huawei-log-error').addClass('d-none').text('');
                    $('#last-updated').text('Updated ' + new Date().toLocaleTimeString());
                    renderLogs();
                })
                .fail(function () {
                    $('#huawei-log-error').removeClass('d-none').text('Unable to load Huawei OLT logs.');
                });
        }

        function controlTrapService(action) {
            const button = action === 'start' ? $('#start-huawei-traps') : $('#stop-huawei-traps');
            button.prop('disabled', true);
            $.ajax({
                url: action === 'start' ? '{{ route('huwaie.logs.traps.start') }}' : '{{ route('huwaie.logs.traps.stop') }}',
                type: 'POST',
                data: { _token: '{{ csrf_token() }}' }
            })
                .done(function () {
                    $('#huawei-trap-service-error').addClass('d-none').text('');
                    refreshTrapStatus();
                    refreshLogs();
                })
                .fail(function (xhr) {
                    const message = xhr.responseJSON && xhr.responseJSON.message
                        ? xhr.responseJSON.message
                        : 'Unable to ' + action + ' the Huawei SNMP trap service.';
                    $('#huawei-trap-service-error').removeClass('d-none').text(message);
                    refreshTrapStatus();
                })
                .always(function () {
                    button.prop('disabled', false);
                });
        }

        $('#clear-huawei-logs').on('click', function () {
            if (!window.confirm('Clear all stored Huawei OLT syslog and SNMP trap logs? This cannot be undone.')) {
                return;
            }

            const button = $(this).prop('disabled', true);
            $.ajax({
                url: '{{ route('huwaie.logs.clear') }}',
                type: 'POST',
                data: { _token: '{{ csrf_token() }}' }
            })
                .done(function (response) {
                    logs = [];
                    currentPage = 1;
                    $('#huawei-log-error').addClass('d-none').text('');
                    $('#last-updated').text(response.message || 'Huawei OLT logs cleared.');
                    renderLogs();
                    refreshLogs();
                })
                .fail(function (xhr) {
                    const message = xhr.responseJSON && xhr.responseJSON.message
                        ? xhr.responseJSON.message
                        : 'Unable to clear Huawei OLT logs.';
                    $('#huawei-log-error').removeClass('d-none').text(message);
                })
                .always(function () {
                    button.prop('disabled', false);
                });
        });

        $('#huawei-log-search').on('input', function () {
            currentPage = 1;
            renderLogs();
        });
        $('#huawei-log-severity-filter').on('change', function () {
            currentPage = 1;
            renderLogs();
        });
        $('#start-huawei-traps').on('click', function () { controlTrapService('start'); });
        $('#stop-huawei-traps').on('click', function () { controlTrapService('stop'); });
        refreshTrapStatus();
        refreshLogs();
        setInterval(function () {
            refreshTrapStatus();
            refreshLogs();
        }, 5000);
    });
</script>
@endpush
