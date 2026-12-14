/**
 * System Overview page (src/Views/admin/system-overview.php) — integrity checks, DB performance charts, modal logic.
 *
 * Registered with DtsPage (core/page-registry.js): runs on the first load and after every in-app navigation to the
 * page, so all elements are bound again for the new content. The Security PIN prompts of its forms (Freeze All,
 * Auto-resolve) are handled by components/sign-actions.js.
 */
DtsPage.onLoad('[data-page="system-overview"]', function initSystemOverview() {
    // Modal open/close (Escape, focus trap, close buttons) is handled by the shared module public/js/modal-dialog.js

    // The chart is released by the teardown below
    let dbPerformanceChart;

    // Database Performance Chart
    const dbPerformanceContainer = document.getElementById('db-performance-chart-container');
    if (dbPerformanceContainer && typeof Chart !== 'undefined') {
        const dbPerformanceCtx = document.getElementById('dbPerformanceChart').getContext('2d');
        const dbPerformancePeriodSelect = document.getElementById('db-performance-period');
        const dbPerformanceUrl = dbPerformanceContainer.dataset.url;

        const fetchAndRenderDbPerformanceChart = (period) => {
            // Wire to PJAX controller so this request is cancelled on navigation
            const signal = window.__pjaxController?.signal;
            fetch(`${dbPerformanceUrl}?period=${period}`, { signal })
                .then(response => response.json())
                .then(data => {
                    if (dbPerformanceChart) {
                        dbPerformanceChart.destroy();
                    }
                    dbPerformanceChart = new Chart(dbPerformanceCtx, {
                        type: 'line',
                        data: data,
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            scales: {
                                y: {
                                    type: 'linear',
                                    display: true,
                                    position: 'left',
                                    title: { display: true, text: 'Connections' }
                                },
                                y1: {
                                    type: 'linear',
                                    display: true,
                                    position: 'right',
                                    title: { display: true, text: 'Mean Statement Time (ms)' },
                                    grid: { drawOnChartArea: false }
                                },
                                y2: {
                                    type: 'linear',
                                    display: false,
                                    position: 'right',
                                }
                            }
                        }
                    });
                })
                .catch(err => {
                    if (err.name !== 'AbortError') console.error('DB chart fetch error:', err);
                });
        };

        fetchAndRenderDbPerformanceChart(dbPerformancePeriodSelect.value);
        dbPerformancePeriodSelect.addEventListener('change', () => {
            fetchAndRenderDbPerformanceChart(dbPerformancePeriodSelect.value);
        });
    }

    // Run Integrity Check with Progress Modal
    const runCheckButton = document.getElementById('run-integrity-check');
    const integrityModal = document.getElementById('integrity-progress-modal');
    const closeIntegrityModalBtn = document.getElementById('close-integrity-modal');
    const integrityProgressBar = document.getElementById('integrity-progress-bar');
    const integrityProgressText = document.getElementById('integrity-progress-text');
    const integrityProgressTime = document.getElementById('integrity-progress-time');

    let pollingInterval;
    let startTime;
    let currentJobId;
    let integrityJobRunning = false;
    let reloadTimer;
    let pageLeft = false;

    // In-app navigation: stop polling and cancel the pending reload, so a check that finishes later does not reload an unrelated page
    function stopPendingWork() {
        pageLeft = true;
        integrityJobRunning = false;
        clearInterval(pollingInterval);
        clearTimeout(reloadTimer);
    }

    // The server owns the check: the progress dialog shows the queued or running check, whichever page load or tab
    // started it, and closes only through Cancel or once the check has ended (the dialog is not dismissible)
    function attachToCheck(jobId, progress, elapsedSeconds) {
        currentJobId = jobId;
        integrityJobRunning = true;
        if (runCheckButton) runCheckButton.disabled = true;
        if (integrityModal) {
            ModalDialog.open(integrityModal, { opener: runCheckButton, dismissible: false });
        }

        integrityProgressBar.style.width = `${progress}%`;
        integrityProgressBar.classList.remove('bg-green-500', 'bg-red-500');
        integrityProgressBar.classList.add('bg-accent-1');
        integrityProgressText.textContent = progress > 0 ? `Verifying... (${progress}%)` : 'Initializing check...';
        integrityProgressTime.textContent = 'Est. time remaining: Calculating...';

        closeIntegrityModalBtn.textContent = 'Cancel Verification';
        closeIntegrityModalBtn.classList.remove('bg-white', 'text-gray-700', 'hover:bg-gray-50', 'dark:bg-accent-2', 'dark:text-gray-200', 'dark:hover:bg-accent-2-hover');
        closeIntegrityModalBtn.classList.add('bg-red-500', 'text-white', 'hover:bg-red-600');

        // Elapsed time comes from the server, so the estimate is right after a reload as well
        startTime = Date.now() - elapsedSeconds * 1000;

        clearInterval(pollingInterval);
        pollingInterval = setInterval(() => {
            pollIntegrityStatus(currentJobId);
        }, 3000);
    }

    // A page that loads while a check runs (Back button, another tab, a restarted browser) shows its progress
    async function attachToActiveCheck() {
        if (!integrityModal || integrityJobRunning) return;
        try {
            const signal = window.__pjaxController?.signal;
            const response = await fetch('/api/system-health/integrity-active', { signal, headers: { 'Accept': 'application/json' } });
            if (!response.ok) return;
            const active = await response.json();
            if (pageLeft || !active.job_id) return;
            attachToCheck(active.job_id, active.progress, active.elapsed_seconds);
        } catch (error) {
            if (error.name !== 'AbortError') console.error('Active check lookup failed:', error);
        }
    }
    attachToActiveCheck();

    // Back or Forward can restore this page from the browser's memory (bfcache) without running this script again:
    // the panel, the table and the check state would be as they were when the page was left, so load it fresh
    function reloadRestoredPage(event) {
        if (event.persisted) window.location.reload();
    }
    window.addEventListener('pageshow', reloadRestoredPage);

    if (runCheckButton) {
        runCheckButton.addEventListener('click', async function() {
            if (integrityJobRunning && integrityModal) {
                ModalDialog.open(integrityModal, { opener: runCheckButton, dismissible: false });
                return;
            }
            try {
                runCheckButton.disabled = true;

                const csrfToken = DtsUtil.csrfToken();
                const response = await fetch(runCheckButton.dataset.url, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    }
                });

                if (!response.ok) {
                    const failure = await response.json().catch(() => ({}));
                    throw new Error(failure.message || 'Could not start integrity check.');
                }

                // A check that was already running (started elsewhere) is attached to, not started again; its real
                // progress is fetched at once instead of after the first poll interval
                const data = await response.json();
                attachToCheck(data.job_id, 0, 0);
                if (data.attached) pollIntegrityStatus(data.job_id);
            } catch (error) {
                console.error('Error:', error);
                alert(error.message);
                runCheckButton.disabled = false;
            }
        });
    }

    async function pollIntegrityStatus(jobId) {
        try {
            const response = await fetch(`/api/system-health/integrity-status/${jobId}`);
            if (!response.ok) throw new Error('Could not get integrity status.');
            const job = await response.json();
            if (pageLeft) return;

            integrityProgressBar.style.width = `${job.progress || 0}%`;
            
            let statusMsg = "Verifying...";
            if (job.progress <= 5) statusMsg = "Job queued...";
            else if (job.progress <= 50) statusMsg = "Verifying historical log hashes and signatures...";
            else if (job.progress < 100) statusMsg = "Comparing live document states with last logs...";
            
            integrityProgressText.textContent = `${statusMsg} (${job.progress || 0}%)`;

            if (job.progress > 0 && job.progress < 100) {
                const elapsed = (Date.now() - startTime) / 1000;
                const estimatedTotal = elapsed / (job.progress / 100);
                const remaining = Math.max(0, estimatedTotal - elapsed);
                integrityProgressTime.textContent = `Est. time remaining: ${DtsUtil.formatRemainingTime(remaining)}`;
            }

            if (job.status === 'completed') {
                finishIntegrityJob(true, jobId);
            } else if (job.status === 'failed') {
                finishIntegrityJob(false, jobId, job.error_message);
            } else if (job.status === 'cancelled') {
                finishIntegrityJob(false, jobId, "Verification was cancelled.");
            }
        } catch (error) {
            console.error('Polling error:', error);
        }
    }

    function finishIntegrityJob(success, jobId, error = null) {
        clearInterval(pollingInterval);
        integrityJobRunning = false;
        if (pageLeft) return;
        integrityProgressBar.style.width = '100%';
        integrityProgressBar.classList.remove('bg-accent-1');
        closeIntegrityModalBtn.textContent = 'Close & Refresh';
        closeIntegrityModalBtn.classList.remove('bg-red-500', 'text-white', 'hover:bg-red-600');
        closeIntegrityModalBtn.classList.add('bg-white', 'text-gray-700', 'hover:bg-gray-50', 'dark:bg-accent-2', 'dark:text-gray-200', 'dark:hover:bg-accent-2-hover');

        if (success) {
            integrityProgressBar.classList.add('bg-green-500');
            integrityProgressText.textContent = 'Integrity verification complete!';
            integrityProgressTime.textContent = 'System verified.';
            
            reloadTimer = setTimeout(() => {
                window.location.reload();
            }, 2000);
        } else {
            integrityProgressBar.classList.add('bg-red-500');
            integrityProgressText.textContent = `Error: ${error || 'An unknown error occurred.'}`;
            integrityProgressTime.textContent = 'Verification Failed';
        }
    }

    if (closeIntegrityModalBtn) {
        closeIntegrityModalBtn.addEventListener('click', async () => {
            if (closeIntegrityModalBtn.textContent === 'Cancel Verification' && currentJobId) {
                if (confirm('Are you sure you want to stop the integrity check?')) {
                    const csrfToken = DtsUtil.csrfToken();
                    const response = await fetch(`/api/system-health/integrity-cancel/${currentJobId}`, {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken
                        }
                    }).catch(() => null);
                    // Not cancelled (finishing already, session expired, network): say so and keep following the check
                    if (!response || !response.ok) {
                        const data = response ? await response.json().catch(() => ({})) : {};
                        alert(data.message || 'The check could not be cancelled. It keeps running.');
                        return;
                    }
                    finishIntegrityJob(false, currentJobId, "User cancelled the task.");
                }
            } else {
                if (integrityModal) {
                    ModalDialog.close(integrityModal, { restoreFocus: false });
                }
                window.location.reload();
            }
        });
    }

    // Debug Hash Modal
    const debugModal = document.getElementById('debug-hash-modal');
    const componentsBody = document.getElementById('debug-components-body');
    const storedHashVal = document.getElementById('stored-hash-val');
    const recalculatedHashVal = document.getElementById('recalculated-hash-val');
    const rawDataStringVal = document.getElementById('raw-data-string-val');

    document.querySelectorAll('.debug-log-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const url = btn.dataset.url;
            btn.disabled = true;
            btn.textContent = '...';

            try {
                const response = await fetch(url);
                const data = await response.json();

                storedHashVal.textContent = data.stored_hash;
                recalculatedHashVal.textContent = data.recalculated_hash;
                rawDataStringVal.textContent = data.raw_data_string;

                // Build rows with textContent so staff-typed remarks can never inject HTML
                componentsBody.innerHTML = '';
                for (const [key, value] of Object.entries(data.components)) {
                    const row = document.createElement('tr');
                    const keyCell = document.createElement('td');
                    keyCell.className = 'px-4 py-2 font-bold text-accent-1 dark:text-accent-1-hover';
                    keyCell.textContent = key;
                    const valueCell = document.createElement('td');
                    valueCell.className = 'px-4 py-2 break-all dark:text-gray-300';
                    if (value === null) {
                        valueCell.innerHTML = '<span class="text-red-500 italic">null</span>';
                    } else {
                        valueCell.textContent = value;
                    }
                    row.append(keyCell, valueCell);
                    componentsBody.appendChild(row);
                }

                if (debugModal) {
                    ModalDialog.open(debugModal, { opener: btn });
                }
            } catch (error) {
                console.error('Debug error:', error);
                alert('Failed to verify hash.');
            } finally {
                btn.disabled = false;
                btn.textContent = 'Verify Hash';
            }
        });
    });

    const viewBtn = document.getElementById('view-failed-jobs');
    const detailsSection = document.getElementById('failed-jobs-details');
    if (viewBtn && detailsSection) {
        viewBtn.addEventListener('click', () => {
            detailsSection.classList.toggle('hidden');
            viewBtn.textContent = detailsSection.classList.contains('hidden') ? 'View Details' : 'Hide Details';
        });
    }

    // Handle form submissions for actions (AJAX version)
    document.querySelectorAll('.freeze-form, .unfreeze-form').forEach(form => {
        form.addEventListener('submit', function(event) {
            event.preventDefault();
            submitFormAjax(this);
        });
    });

    // Needs-review modal: pages through the newest check's review documents and keeps the selection across pages.
    // "Select all" is sent as scope=all and resolved on the server from the check's review list.
    initReviewModal();

    function initReviewModal() {
        const modal = document.getElementById('review-modal');
        const openButton = document.getElementById('open-review-modal');
        if (!modal || !openButton) return;

        const rowsBody = document.getElementById('review-rows');
        const pageCheckbox = document.getElementById('review-select-page');
        const banner = document.getElementById('review-select-banner');
        const bannerText = document.getElementById('review-select-banner-text');
        const bannerButton = document.getElementById('review-select-all');
        const errorText = document.getElementById('review-error');
        const prevButton = document.getElementById('review-prev');
        const nextButton = document.getElementById('review-next');
        const pageLabel = document.getElementById('review-page-label');
        const totalText = document.getElementById('review-total');
        const form = document.getElementById('review-seal-form');
        const sealButton = document.getElementById('review-seal-btn');
        const checkId = openButton.dataset.checkId;

        const state = { page: 1, lastPage: 1, total: 0, rows: [], selected: new Set(), all: false, request: 0 };

        async function loadPage(page) {
            const request = ++state.request;
            errorText.classList.add('hidden');
            try {
                const response = await fetch(`/api/system-health/review-documents?check_id=${encodeURIComponent(checkId)}&page=${page}`);
                const data = await response.json();
                // A slower, older response must not overwrite a newer page
                if (request !== state.request) return;
                if (!response.ok) {
                    showError(data.error || 'The review list could not be loaded.');
                    return;
                }
                state.page = data.page;
                state.total = data.total;
                state.lastPage = Math.max(1, Math.ceil(data.total / data.per_page));
                state.rows = data.documents;
                render();
            } catch (error) {
                if (request === state.request) showError('The review list could not be loaded.');
            }
        }

        function showError(message) {
            errorText.textContent = message;
            errorText.classList.remove('hidden');
        }

        function isSelected(id) {
            return state.all || state.selected.has(id);
        }

        // Rows are built with textContent: tracking codes and reasons never become HTML
        function render() {
            rowsBody.replaceChildren(...state.rows.map((row) => {
                const tr = document.createElement('tr');

                const checkCell = document.createElement('td');
                checkCell.className = 'px-3 py-2';
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.className = 'rounded';
                checkbox.checked = isSelected(row.id);
                // In "all" mode every row is selected; Clear selection leaves it
                checkbox.disabled = state.all;
                checkbox.setAttribute('aria-label', `Select ${row.tracking_code}`);
                checkbox.addEventListener('change', () => {
                    if (checkbox.checked) state.selected.add(row.id); else state.selected.delete(row.id);
                    update();
                });
                checkCell.append(checkbox);

                const codeCell = document.createElement('td');
                codeCell.className = 'px-3 py-2 font-mono';
                const link = document.createElement('a');
                link.href = `/documents/${encodeURIComponent(row.tracking_code)}`;
                link.target = '_blank';
                link.rel = 'noopener';
                link.className = 'text-accent-1 hover:underline';
                link.textContent = row.tracking_code;
                codeCell.append(link);

                const reasonCell = document.createElement('td');
                reasonCell.className = 'px-3 py-2 text-gray-700 dark:text-gray-300';
                reasonCell.textContent = row.reason;

                tr.append(checkCell, codeCell, reasonCell);
                return tr;
            }));
            pageLabel.textContent = `Page ${state.page} of ${state.lastPage}`;
            totalText.textContent = `${state.total} ${state.total === 1 ? 'document needs' : 'documents need'} review.`;
            prevButton.disabled = state.page <= 1;
            nextButton.disabled = state.page >= state.lastPage;
            update();
        }

        // Header checkbox, banner, seal button and the form's hidden inputs follow the selection
        function update() {
            const onPage = state.rows.filter((row) => isSelected(row.id)).length;
            const wholePage = state.rows.length > 0 && onPage === state.rows.length;
            pageCheckbox.checked = wholePage;
            pageCheckbox.indeterminate = onPage > 0 && !wholePage;

            if (state.all) {
                bannerText.textContent = `All ${state.total} review documents are selected.`;
                bannerButton.textContent = 'Clear selection';
                banner.classList.remove('hidden');
            } else if (wholePage && state.total > state.rows.length) {
                bannerText.textContent = `All ${state.rows.length} on this page are selected.`;
                bannerButton.textContent = `Select all ${state.total}`;
                banner.classList.remove('hidden');
            } else {
                banner.classList.add('hidden');
            }

            const count = state.all ? state.total : state.selected.size;
            sealButton.textContent = `Seal selected (${count})`;
            sealButton.disabled = count === 0;
            form.elements.scope.value = state.all ? 'all' : 'selected';
            // One comma-separated field, so a large selection stays under PHP's max_input_vars
            form.elements.document_ids.value = state.all ? '' : [...state.selected].join(',');
        }

        // Like a mail client: with anything on the page ticked (dash or tick), the header checkbox clears the page;
        // with nothing ticked, it ticks the whole page. The browser's own toggle is ignored (a dash would become a tick).
        pageCheckbox.addEventListener('change', () => {
            if (state.all) {
                state.all = false;
                state.selected.clear();
            } else {
                const anyOnPage = state.rows.some((row) => state.selected.has(row.id));
                state.rows.forEach((row) => {
                    if (anyOnPage) state.selected.delete(row.id); else state.selected.add(row.id);
                });
            }
            render();
        });

        bannerButton.addEventListener('click', () => {
            state.all = !state.all;
            state.selected.clear();
            render();
        });

        prevButton.addEventListener('click', () => loadPage(state.page - 1));
        nextButton.addEventListener('click', () => loadPage(state.page + 1));

        openButton.addEventListener('click', async () => {
            state.selected.clear();
            state.all = false;
            await loadPage(1);
            ModalDialog.open(modal, { opener: openButton });
        });
    }

    // A background job reporting back about this page (sealing finished or failed): reload it so the seal panel and the
    // issues table show the database as it is now. Not while the user is in a dialog (review selection, PIN prompt) or
    // a check runs: then once that dialog closes, the check's own end reloads the page anyway.
    function refreshForNotification(event) {
        if (pageLeft || event.detail?.link !== '/system-overview' || integrityJobRunning) return;
        if (!ModalDialog.hasOpen()) {
            window.location.reload();
            return;
        }
        document.addEventListener('modaldialog:close', function reloadWhenNoDialog() {
            if (ModalDialog.hasOpen()) return;
            document.removeEventListener('modaldialog:close', reloadWhenNoDialog);
            if (!pageLeft && !integrityJobRunning) window.location.reload();
        });
    }
    document.addEventListener('dts:notification', refreshForNotification);

    // Leaving the page: stop the integrity polling and pending reload, and release the chart
    return function teardownSystemOverview() {
        document.removeEventListener('dts:notification', refreshForNotification);
        window.removeEventListener('pageshow', reloadRestoredPage);
        stopPendingWork();
        // The progress dialog is not dismissible, so the page swap's closeAll() leaves it: close it here (the check keeps
        // running on the server and the next visit to this page shows it again)
        if (integrityModal) ModalDialog.close(integrityModal, { restoreFocus: false });
        dbPerformanceChart?.destroy();
    };
});


