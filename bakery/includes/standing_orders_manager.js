document.addEventListener('DOMContentLoaded', function() {
    let changedInputs = new Set();
    let isCompactView = false;
    let autoSaveTimeout = null;
    let saveInFlight = false;
    let saveQueued = false;
    const AUTO_SAVE_DELAY = 1500; // Auto-save after 1.5 seconds of inactivity
    const GRID_BATCH_SIZE = 12; // Sections per view=grid request (the server answers up to 25 customers)
    const gridQueue = []; // sections waiting for their week grid, oldest first
    let gridFetchInFlight = false;
    let gridFetchTimer = null;
    
    // F36: run-time text in the screen's language. standing_orders_manager.php prints it
    // in window.standingOrdersEditorCopy.manager; the English here is only a fallback.
    var somCopy = (window.standingOrdersEditorCopy && window.standingOrdersEditorCopy.manager) || {};
    function somT(key, fallback, params) {
        var text = Object.prototype.hasOwnProperty.call(somCopy, key) ? String(somCopy[key]) : fallback;
        if (params) {
            Object.keys(params).forEach(function (name) {
                text = text.split(':' + name).join(String(params[name]));
            });
        }
        return text;
    }
    function somCount(base, count, fallbackOne, fallbackMany, params) {
        var all = params || {};
        all.count = count;
        return count === 1 ? somT(base + '_one', fallbackOne, all) : somT(base + '_many', fallbackMany, all);
    }
    var somDayShort = (window.somDayNames && window.somDayNames.short)
        || {1: 'Mon', 2: 'Tue', 3: 'Wed', 4: 'Thu', 5: 'Fri', 6: 'Sat', 7: 'Sun'};
    function somDayName(day) {
        return somDayShort[day] || somDayShort[String(day)] || '';
    }
    function somZoneName(zone) {
        return zone === 'No Zone' ? somT('no_zone', 'No zone') : zone;
    }

    console.log('Standing Orders Manager initialized');
    console.log(`Total customers: ${window.__STANDING_ORDERS_MANAGER__.customerCount}`);
    console.log(`Auto-collapse threshold: 50 customers`);
    
    // PERFORMANCE: Show initial load time
    const performanceInfo = document.getElementById('performance-info');
    const pageLoadTime = performance.now();
    // The load-time badge and the two check buttons only render with ?debug=1.
    if (performanceInfo) {
        setTimeout(() => {
            updatePerformanceInfo(`Page loaded in ${Math.round(pageLoadTime)}ms`, 'good');
            performanceInfo.style.display = 'flex';
        }, 100);
    }

    // Performance check functionality
    const performanceCheckBtn = document.getElementById('performance-check');
    if (performanceCheckBtn) performanceCheckBtn.addEventListener('click', function() {
        this.disabled = true;
        this.textContent = '⚡ Checking...';
        
        fetch(window.location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'check_performance' })
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                let status = 'good';
                let message = `DB: ${data.load_time}ms`;
                
                if (data.missing_indexes.length > 0) {
                    status = 'warning';
                    message += ` (${data.missing_indexes.length} indexes missing)`;
                } else if (parseFloat(data.load_time) > 100) {
                    status = 'warning';
                    message += ' (slow)';
                }
                
                updatePerformanceInfo(message, status);
                
                if (data.missing_indexes.length > 0) {
                    showNotification(`⚠️ Performance: Missing database indexes on ${data.missing_indexes.join(', ')}. Contact administrator.`, 'warning');
                }
            }
        })
        .catch(error => {
            updatePerformanceInfo('Check failed', 'error');
        })
        .finally(() => {
            this.disabled = false;
            this.textContent = '⚡ Check Performance';
        });
    });
    
    // Route diagnostics functionality
    const diagnosticRoutesBtn = document.getElementById('diagnostic-routes');
    if (diagnosticRoutesBtn) diagnosticRoutesBtn.addEventListener('click', function() {
        this.disabled = true;
        this.textContent = '🔍 Checking...';
        
        fetch(window.location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'diagnostic_routes' })
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                const diagnostics = data.diagnostics;
                let message = `Routes Table: ${diagnostics.routes_table_count} entries\n`;
                message += `Customers with routes: ${diagnostics.standing_routes.customers_with_routes}\n`;
                message += `Total route entries: ${diagnostics.standing_routes.total_routes}\n`;
                message += `Available days: ${diagnostics.standing_routes.all_days || 'None'}\n\n`;
                
                if (diagnostics.sample_customers_with_routes.length > 0) {
                    message += `Sample customers with routes:\n`;
                    diagnostics.sample_customers_with_routes.forEach(customer => {
                        message += `• ${customer.name} (Days: ${customer.route_days})\n`;
                    });
                } else {
                    message += `⚠️ No customers found with delivery routes!\n`;
                    message += `This explains why you don't see customers with routes.`;
                }
                
                alert(message);
                
                if (diagnostics.routes_table_count == 0) {
                    showNotification('⚠️ No delivery routes found in database. You need to set up delivery routes first.', 'warning');
                } else if (diagnostics.standing_routes.customers_with_routes == 0) {
                    showNotification('⚠️ Standing routes table has data but no customers are assigned to routes.', 'warning');
                }
            }
        })
        .catch(error => {
            alert('Diagnostic failed: ' + error.message);
        })
        .finally(() => {
            this.disabled = false;
            this.textContent = '🔍 Check Routes';
        });
    });
    
    // No optional chaining in this file: Chrome before 80 cannot parse it.
    function isFullWeekView() {
        const container = document.querySelector('.som-container');
        return !!(container && container.dataset.fullWeek === '1');
    }

    // Give every quantity input a spoken label ("Bolillo Friday") and its cell
    // a short day name, which phones show above the input because the day
    // header row scrolls away. Labels only: values and data-* stay untouched.
    function labelGridInputs(root) {
        var names = window.somDayNames || {};
        var shortNames = names.short || {};
        var longNames = names.long || {};
        var inputs = (root || document).querySelectorAll('.quantity-input');
        for (var i = 0; i < inputs.length; i++) {
            var input = inputs[i];
            var day = input.getAttribute('data-day');
            var row = input.closest('.product-row');
            var nameEl = row ? row.querySelector('.product-name') : null;
            var productName = nameEl ? nameEl.textContent.trim() : '';
            var dayLong = longNames[day] || '';
            if (!input.hasAttribute('aria-label') && (productName || dayLong)) {
                input.setAttribute('aria-label', (productName + ' ' + dayLong).trim());
            }
            var cell = input.parentNode;
            if (cell && cell.classList && cell.classList.contains('quantity-cell') && shortNames[day]) {
                cell.setAttribute('data-day-short', shortNames[day]);
            }
        }
    }
    labelGridInputs(document);

    function updatePerformanceInfo(text, status = 'good') {
        const performanceInfo = document.getElementById('performance-info');
        if (!performanceInfo) return;
        const performanceText = performanceInfo.querySelector('.performance-text');
        if (!performanceText) return;

        performanceInfo.className = `performance-info ${status}`;
        performanceText.textContent = text;
        
        if (status === 'warning' || status === 'error') {
            performanceInfo.style.display = 'flex';
        }
    }
    
    // Week grids. Over 50 customers the page prints each customer's grid only
    // when that customer is opened: the closed grid container carries
    // data-grid="pending" and its markup comes from view=grid (a read-only GET
    // the server renders with the same PHP as the page). A grid stays in the
    // page once loaded, so its inputs and pending edits survive Collapse.
    function gridContainer(section) {
        return section ? section.querySelector('.customer-orders, .customer-full-details') : null;
    }

    // Resolves with the grid container once the section's inputs exist.
    function ensureGrid(section) {
        const container = gridContainer(section);
        const state = container ? container.dataset.grid : undefined;
        if (!container || state === undefined || state === 'ready') {
            return Promise.resolve(container);
        }
        if (section.somGridPromise) {
            return section.somGridPromise;
        }
        container.dataset.grid = 'loading';
        container.setAttribute('aria-busy', 'true');
        section.classList.add('loading');
        section.somGridPromise = new Promise(function (resolve, reject) {
            gridQueue.push({ section, container, resolve, reject });
        });
        scheduleGridFetch();
        return section.somGridPromise;
    }

    function scheduleGridFetch() {
        if (gridFetchInFlight || gridFetchTimer) return;
        gridFetchTimer = setTimeout(runGridFetch, 0);
    }

    function runGridFetch() {
        gridFetchTimer = null;
        if (gridFetchInFlight || !gridQueue.length) return;
        const batch = gridQueue.splice(0, GRID_BATCH_SIZE);
        const customerIds = Array.from(new Set(batch.map(function (waiter) {
            return String(waiter.section.dataset.customerId);
        })));
        gridFetchInFlight = true;

        const params = new URLSearchParams({
            view: 'grid',
            customer_ids: customerIds.join(',')
        });
        if (isFullWeekView()) {
            params.set('full_week', '1');
        }

        fetch(window.location.pathname + '?' + params.toString(), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(async function (response) {
            const text = await response.text();
            if (!response.ok || response.redirected) {
                throw new Error(response.redirected || response.status === 401
                    ? somT('signed_out', 'You are signed out. Reload the page.')
                    : (response.status === 403 ? somT('forbidden', 'This sign-in cannot open it.') : (text.trim().slice(0, 160) || ('HTTP ' + response.status))));
            }
            const template = document.createElement('template');
            template.innerHTML = text;
            const fragments = new Map();
            template.content.querySelectorAll('.som-grid-fragment[data-customer-id]').forEach(function (fragment) {
                fragments.set(fragment.dataset.customerId, fragment);
            });
            batch.forEach(function (waiter, index) {
                const id = String(waiter.section.dataset.customerId);
                const fragment = fragments.get(id);
                if (!fragment) {
                    failGrid(waiter, new Error(somT('customer_missing', 'This customer could not be found.')));
                    return;
                }
                // The last section for this customer takes the nodes; an earlier
                // duplicate section (the same customer twice) takes a copy.
                const sharedLater = batch.slice(index + 1).some(function (other) {
                    return String(other.section.dataset.customerId) === id;
                });
                installGrid(waiter, sharedLater ? fragment.cloneNode(true) : fragment, fragment.dataset.editDays || '');
            });
        })
        .catch(function (error) {
            batch.forEach(function (waiter) {
                if (waiter.container.dataset.grid === 'loading') failGrid(waiter, error);
            });
        })
        .finally(function () {
            gridFetchInFlight = false;
            if (gridQueue.length) scheduleGridFetch();
        });
    }

    function installGrid(waiter, fragment, editDays) {
        const section = waiter.section;
        const container = waiter.container;
        const nodes = document.createDocumentFragment();
        while (fragment.firstChild) {
            nodes.appendChild(fragment.firstChild);
        }
        container.textContent = '';
        container.appendChild(nodes);
        labelGridInputs(container);
        // The server works the edit days out again; keep the columns in step.
        if (editDays) {
            section.dataset.editDays = editDays;
            container.style.setProperty('--som-days', String(parseDayList(editDays).length));
        }
        container.dataset.grid = 'ready';
        container.removeAttribute('aria-busy');
        section.somGridPromise = null;
        applyGridFilters(container);
        section.classList.remove('loading');
        waiter.resolve(container);
    }

    function failGrid(waiter, error) {
        const section = waiter.section;
        const container = waiter.container;
        container.dataset.grid = 'error';
        container.removeAttribute('aria-busy');
        container.textContent = '';
        const box = document.createElement('div');
        box.className = 'som-grid-error';
        box.setAttribute('role', 'alert');
        const message = document.createElement('p');
        message.textContent = somT('grid_failed', 'Could not load this customer\'s week.') + ' ' + (error && error.message ? error.message : '');
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.className = 'btn btn-sm btn-primary som-grid-retry';
        retry.textContent = somT('try_again', 'Try again');
        box.appendChild(message);
        box.appendChild(retry);
        container.appendChild(box);
        section.somGridPromise = null;
        section.classList.remove('loading');
        waiter.reject(error instanceof Error ? error : new Error(String(error)));
    }

    document.addEventListener('click', function (event) {
        const retry = event.target.closest('.som-grid-retry');
        if (!retry) return;
        event.preventDefault();
        event.stopPropagation();
        ensureGrid(retry.closest('.customer-section, .customer-summary-card')).catch(function () {});
    });

    // Enhanced customer section toggle with lazy loading
    document.querySelectorAll('.customer-header').forEach(header => {
        let isToggling = false; // Prevent rapid clicking
        
        header.addEventListener('click', function(event) {
            // Don't prevent default or stop propagation unless necessary
            
            if (isToggling) {
                console.log('Toggle blocked - already in progress');
                return;
            }
            
            isToggling = true;
            
            const section = this.closest('.customer-section');

            console.log(`Customer header clicked: ${section.dataset.customerName}, currently collapsed: ${section.classList.contains('collapsed')}`);

            if (section.classList.contains('collapsed')) {
                // Expanding: fetch the week grid the first time this customer opens.
                console.log('Expanding customer section');
                section.classList.remove('collapsed');
                ensureGrid(section).catch(function () {});
            } else {
                // Collapsing
                console.log('Collapsing customer section');
                section.classList.add('collapsed');
            }
            
            // Reset toggle lock after a short delay
            setTimeout(() => {
                isToggling = false;
            }, 300);
        });
    });
    
    // One delegated handler covers the initial grid and any lazily loaded inputs.
    // The 1.5s auto-save delay already debounces typing, so a second input
    // handler only added duplicate work and timing races.
    document.addEventListener('input', function(event) {
        const input = event.target.closest('.quantity-input');
        if (!input) return;

        const original = parseInt(input.dataset.original) || 0;
        const current = parseInt(input.value) || 0;
        const productRow = input.closest('.product-row');

        if (current !== original) {
            input.classList.add('changed');
            productRow.classList.add('changed');
            changedInputs.add(input);
        } else {
            input.classList.remove('changed');
            productRow.classList.remove('changed');
            changedInputs.delete(input);
        }

        updateProductTotals(input);
        updateBulkSaveButton();
        updateChangesPanel();
        updateAutoSaveStatus(changedInputs.size > 0 ? 'pending' : 'idle');
        scheduleAutoSave();
    });
    
    // Over 50 customers the server prints every section closed (class "collapsed")
    // and leaves its grid out until it is opened; the plain notice above the list
    // says so, so no load-time toast is needed.

    // Add expand/collapse all functionality
    const expandAllBtn = document.getElementById('expand-all-customers');
    const collapseAllBtn = document.getElementById('collapse-all-customers');
    
    if (expandAllBtn) {
        expandAllBtn.addEventListener('click', function() {
            this.disabled = true;
            this.textContent = '🔄 ' + somT('expanding', 'Opening…');
            
            // Get all collapsed sections (both customer sections and summary cards)
            const collapsedSections = document.querySelectorAll('.customer-section.collapsed, .customer-summary-card.collapsed');
            const gridLoads = [];
            let index = 0;
            const batchSize = 10;

            function expandBatch() {
                const endIndex = Math.min(index + batchSize, collapsedSections.length);
                for (let i = index; i < endIndex; i++) {
                    const section = collapsedSections[i];
                    section.classList.remove('collapsed');

                    // For customer summary cards, also expand the details
                    if (section.classList.contains('customer-summary-card')) {
                        section.classList.add('expanded');
                        const details = section.querySelector('.customer-full-details');
                        if (details) {
                            details.style.display = 'block';
                        }
                        // Update the expand toggle arrow
                        const expandToggle = section.querySelector('.expand-toggle');
                        if (expandToggle) {
                            expandToggle.style.transform = 'rotate(180deg)';
                        }
                    }
                    // Grids arrive in batches, GRID_BATCH_SIZE customers per request.
                    gridLoads.push(ensureGrid(section).then(function () { return true; }, function () { return false; }));
                }
                index = endIndex;

                if (index < collapsedSections.length) {
                    setTimeout(expandBatch, 50); // Small delay to prevent blocking
                } else {
                    Promise.all(gridLoads).then(function (results) {
                        const failed = results.filter(function (ok) { return !ok; }).length;
                        expandAllBtn.disabled = false;
                        expandAllBtn.textContent = '🔄 ' + somT('expand_all', 'Open all customers');
                        if (failed) {
                            // 'warning', not 'error': the editor shows "Save failed" for error toasts.
                            showNotification('⚠️ ' + somT('expand_failed', ':failed of :total customers could not load. Use Try again on each one.', { failed: failed, total: collapsedSections.length }), 'warning');
                        } else {
                            showNotification('✅ ' + somCount('expanded', collapsedSections.length, 'Opened 1 customer.', 'Opened :count customers.'), 'success');
                        }
                    });
                }
            }
            
            expandBatch();
        });
    }
    
    if (collapseAllBtn) {
        collapseAllBtn.addEventListener('click', function() {
            this.disabled = true;
            this.textContent = '📁 ' + somT('collapsing', 'Closing…');
            
            // Collapse all customer sections and summary cards
            document.querySelectorAll('.customer-section, .customer-summary-card').forEach(section => {
                section.classList.add('collapsed');
                
                // For customer summary cards, also collapse the details
                if (section.classList.contains('customer-summary-card')) {
                    section.classList.remove('expanded');
                    const details = section.querySelector('.customer-full-details');
                    if (details) {
                        details.style.display = 'none';
                    }
                    // Reset the expand toggle arrow
                    const expandToggle = section.querySelector('.expand-toggle');
                    if (expandToggle) {
                        expandToggle.style.transform = 'rotate(0deg)';
                    }
                }
            });
            
            const totalSections = document.querySelectorAll('.customer-section, .customer-summary-card').length;
            
            // Re-enable button
            this.disabled = false;
            this.textContent = '📁 ' + somT('collapse_all', 'Close all customers');
            
            showNotification('📁 ' + somCount('collapsed', totalSections, 'Closed 1 customer.', 'Closed :count customers.'), 'info');
            console.log(`Collapse All: Processed ${totalSections} sections`);
        });
    }
    
    // Update product totals
    function updateProductTotals(changedInput) {
        const productRow = changedInput.closest('.product-row');
        const inputs = productRow.querySelectorAll('.quantity-input');
        const totalQty = productRow.querySelector('.total-qty');
        const totalValue = productRow.querySelector('.total-value');
        const quickClear = productRow.querySelector('.quick-clear');
        
        let total = 0;
        inputs.forEach(input => {
            total += parseInt(input.value) || 0;
        });
        
        totalQty.textContent = total;
        
        // Update value if price is available
        const priceElement = productRow.querySelector('.price');
        if (priceElement && totalValue) {
            const priceMatch = priceElement.textContent.match(/\$(\d+\.?\d*)/);
            if (priceMatch && total > 0) {
                const price = parseFloat(priceMatch[1]);
                totalValue.textContent = `$${(total * price).toFixed(2)}`;
                totalValue.style.display = 'block';
            } else {
                totalValue.style.display = 'none';
            }
        }
        
        // Show/hide quick clear button
        if (quickClear) {
            quickClear.style.display = total > 0 ? 'flex' : 'none';
        }
    }
    
    // Auto-save scheduling
    function scheduleAutoSave() {
        // Clear existing timeout
        if (autoSaveTimeout) {
            clearTimeout(autoSaveTimeout);
        }
        
        // Only schedule if there are changes
        if (changedInputs.size === 0) return;
        
        // Schedule new auto-save
        autoSaveTimeout = setTimeout(() => {
            performSave(true); // true indicates auto-save
        }, AUTO_SAVE_DELAY);
    }
    
    // Update bulk save button
    function updateBulkSaveButton() {
        const bulkSaveBtn = document.getElementById('bulk-save');
        if (changedInputs.size === 0) {
            bulkSaveBtn.disabled = true;
            bulkSaveBtn.textContent = '💾 ' + somT('save_changes', 'Save changes');
        } else {
            bulkSaveBtn.disabled = false;
            bulkSaveBtn.textContent = '💾 ' + somCount('save_n', changedInputs.size, 'Save 1 change', 'Save :count changes');
        }
    }
    
    // Update auto-save status
    function updateAutoSaveStatus(status, message = '') {
        const statusElement = document.getElementById('auto-save-status');
        const statusIcon = statusElement.querySelector('.status-icon');
        const statusText = statusElement.querySelector('.status-text');
        
        // Reset classes
        statusElement.className = 'auto-save-status';
        
        switch(status) {
            case 'idle':
                statusIcon.textContent = '💾';
                statusText.textContent = somT('autosave_on', 'Auto-save on');
                break;
            case 'pending':
                statusElement.classList.add('saving');
                statusIcon.textContent = '⏱️';
                statusText.textContent = somT('autosave_pending', 'Changes pending…');
                break;
            case 'saving':
                statusElement.classList.add('saving');
                statusIcon.textContent = '💾';
                statusText.textContent = somT('autosaving', 'Auto-saving…');
                break;
            case 'success':
                statusElement.classList.add('success');
                statusIcon.textContent = '✅';
                statusText.textContent = message || somT('autosaved', 'Auto-saved');
                setTimeout(() => updateAutoSaveStatus('idle'), 2000);
                break;
            case 'error':
                statusElement.classList.add('error');
                statusIcon.textContent = '❌';
                statusText.textContent = somT('autosave_failed', 'Auto-save failed');
                setTimeout(() => updateAutoSaveStatus('idle'), 3000);
                break;
        }
    }
    
    // Unified save function
    function performSave(isAutoSave = false) {
        if (changedInputs.size === 0) return;

        // Keep saves single-flight. A slow request must not overlap with the
        // next debounce window and produce competing writes/network errors.
        if (saveInFlight) {
            saveQueued = true;
            return;
        }
        saveInFlight = true;

        // Snapshot the inputs for this request. Inputs changed while the request
        // is in flight must remain pending instead of being cleared by an older
        // successful response.
        const inputsToSave = Array.from(changedInputs);
        const updates = inputsToSave.map(input => ({
            customer_id: input.dataset.customerId,
            product_id: input.dataset.productId,
            day_of_week: input.dataset.day,
            quantity: parseInt(input.value) || 0
        }));

        const bulkSaveBtn = document.getElementById('bulk-save');
        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        const csrfToken = (csrfMeta && csrfMeta.getAttribute('content')) || '';
        
        // Update UI
        bulkSaveBtn.disabled = true;
        if (isAutoSave) {
            bulkSaveBtn.textContent = '💾 ' + somT('autosaving', 'Auto-saving…');
            updateAutoSaveStatus('saving');
        } else {
            bulkSaveBtn.textContent = '💾 ' + somT('saving', 'Saving…');
        }
        
        fetch(window.location.href, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: new URLSearchParams({
                action: 'bulk_save',
                updates: JSON.stringify(updates)
            })
        })
        .then(async response => {
            const responseText = await response.text();
            let data;
            try {
                data = JSON.parse(responseText);
            } catch (parseError) {
                throw new Error(responseText.trim() || somT('save_failed_http', 'Save failed (HTTP :status)', { status: response.status }));
            }
            if (!response.ok) {
                throw new Error(data.error || somT('save_failed_http', 'Save failed (HTTP :status)', { status: response.status }));
            }
            return data;
        })
        .then(data => {
            if (data.success) {
                // Update original values and clear changes
                inputsToSave.forEach((input, index) => {
                    // Only clear an input if it still has the value that was sent.
                    // A newer edit should stay in changedInputs for the next save.
                    if (String(parseInt(input.value) || 0) === String(updates[index].quantity)) {
                        input.dataset.original = input.value;
                        input.classList.remove('changed');
                        input.closest('.product-row').classList.remove('changed');
                        changedInputs.delete(input);
                    }
                });
                updateBulkSaveButton();
                updateChangesPanel();
                
                // Show success status
                if (isAutoSave) {
                    updateAutoSaveStatus('success', somCount('autosaved', Number(data.updated) || 0, 'Auto-saved 1 change', 'Auto-saved :count changes'));
                } else {
                    showNotification('✅ ' + somCount('updated', Number(data.updated) || 0, 'Updated 1 order.', 'Updated :count orders.'), 'success');
                }
            } else {
                if (isAutoSave) {
                    updateAutoSaveStatus('error');
                }
                showNotification('❌ ' + somT('error', 'Error: :msg', { msg: data.error }), 'error');
            }
        })
        .catch(error => {
            if (isAutoSave) {
                updateAutoSaveStatus('error');
            }
            showNotification('❌ ' + somT('network_error', 'Network error: :msg', { msg: error.message }), 'error');
        })
        .finally(() => {
            saveInFlight = false;
            updateBulkSaveButton();

            // Send the latest values once the current request has completed.
            if (saveQueued) {
                saveQueued = false;
                scheduleAutoSave();
            }
        });
    }
    
    // Manual save functionality
    document.getElementById('bulk-save').addEventListener('click', function() {
        performSave(false); // false indicates manual save
    });
    
    // Customer section toggle - REMOVED DUPLICATE HANDLER
    // The enhanced toggle with lazy loading above already handles this
    
    // View toggle
    document.getElementById('view-toggle').addEventListener('click', function() {
        isCompactView = !isCompactView;
        document.body.classList.toggle('compact-view', isCompactView);
        this.textContent = '👁️ ' + (isCompactView ? somT('normal_view', 'Normal view') : somT('compact_view', 'Compact view'));
    });
    
    // Filter toggle
    document.getElementById('filter-toggle').addEventListener('click', function() {
        const panel = document.getElementById('filters-panel');
        panel.style.display = panel.style.display === 'none' ? 'flex' : 'none';
    });
    
    // Changes panel toggle
    document.getElementById('changes-toggle').addEventListener('click', function() {
        const panel = document.getElementById('changes-panel');
        panel.style.display = panel.style.display === 'none' ? 'block' : 'none';
    });
    
    // Filters functionality
    const customerFilter = document.getElementById('customer-filter');
    const driverFilter = document.getElementById('driver-filter');
    const productLineFilter = document.getElementById('product-line-filter');
    const dayFilter = document.getElementById('day-filter');
    const coverageStatusSort = document.getElementById('coverage-status-sort');

    const quickStandingOrderForm = document.getElementById('quick-standing-order-form');
    const quickStandingOrderStatus = document.getElementById('quick-standing-order-status');
    if (quickStandingOrderForm) {
        quickStandingOrderForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            const submitButton = quickStandingOrderForm.querySelector('button[type="submit"]');
            submitButton.disabled = true;
            quickStandingOrderStatus.textContent = somT('saving', 'Saving…');
            try {
                const body = new URLSearchParams(new FormData(quickStandingOrderForm));
                body.append('action', 'save_order');
                const response = await fetch('standing_orders_manager.php', { method: 'POST', body: body.toString(), headers: { 'Content-Type': 'application/x-www-form-urlencoded' } });
                const data = await response.json();
                if (!response.ok || !data.success) throw new Error(data.error || somT('quick_failed', 'Could not save the standing order'));
                quickStandingOrderStatus.textContent = somT('quick_saved', 'Saved. Refreshing order coverage…');
                setTimeout(function () { window.location.reload(); }, 250);
            } catch (error) {
                quickStandingOrderStatus.textContent = error.message;
                submitButton.disabled = false;
            }
        });
    }
    
    const FILTER_STORAGE_KEY = 'preserveStandingOrdersManagerFilters';

    function persistFilters() {
        const payload = {
            customer: customerFilter ? customerFilter.value : '',
            drivers: driverFilter ? Array.from(driverFilter.selectedOptions).map(option => option.value) : [],
            productLine: productLineFilter ? productLineFilter.value : '',
            day: dayFilter ? dayFilter.value : '',
        };
        try {
            localStorage.setItem(FILTER_STORAGE_KEY, JSON.stringify(payload));
        } catch (error) {
            // Ignore quota / private-mode failures; filters still work for the session.
        }
    }

    function restoreFiltersFromStorage() {
        try {
            const raw = localStorage.getItem(FILTER_STORAGE_KEY);
            if (!raw) return false;
            const payload = JSON.parse(raw);
            if (!payload || typeof payload !== 'object') return false;
            if (customerFilter && payload.customer) customerFilter.value = payload.customer;
            if (productLineFilter && payload.productLine) productLineFilter.value = payload.productLine;
            if (dayFilter && payload.day) dayFilter.value = payload.day;
            if (driverFilter && Array.isArray(payload.drivers)) {
                Array.from(driverFilter.options).forEach(option => {
                    option.selected = payload.drivers.includes(option.value);
                });
            }
            return true;
        } catch (error) {
            return false;
        }
    }

    [customerFilter, driverFilter, productLineFilter, dayFilter].forEach(filter => {
        filter.addEventListener('change', function () {
            applyFilters();
            persistFilters();
        });
    });
    if (dayFilter && quickStandingOrderForm) {
        dayFilter.addEventListener('change', function () {
            const quickDay = quickStandingOrderForm.querySelector('[name="day_of_week"]');
            if (dayFilter.value && quickDay) quickDay.value = dayFilter.value;
        });
    }
    
    document.getElementById('clear-filters').addEventListener('click', function() {
        customerFilter.value = '';
        Array.from(driverFilter.options).forEach(option => { option.selected = false; });
        productLineFilter.value = '';
        dayFilter.value = '';
        applyFilters();
        persistFilters();
    });

    const weekViewToggle = document.getElementById('week-view-toggle');
    if (weekViewToggle) weekViewToggle.addEventListener('click', function () {
        if (typeof changedInputs !== 'undefined' && changedInputs.size > 0) {
            const proceed = window.confirm(
                somT('week_confirm', 'You have unsaved quantity changes. Switching the week view reloads the page and drops them. Continue?')
            );
            if (!proceed) return;
        }
        const url = new URL(window.location.href);
        const enablingFullWeek = url.searchParams.get('full_week') !== '1';
        if (enablingFullWeek) {
            url.searchParams.set('full_week', '1');
            try { localStorage.setItem('somFullWeek', '1'); } catch (error) {}
        } else {
            url.searchParams.delete('full_week');
            try { localStorage.setItem('somFullWeek', '0'); } catch (error) {}
        }
        persistFilters();
        window.location.href = url.toString();
    });

    const dayLabels = somDayShort;

    function parseDayList(value) {
        return (value || '').split(',').map(Number).filter(day => day >= 1 && day <= 7);
    }

    function parseNumberList(value) {
        return (value || '').split(',').map(Number).filter(number => number > 0);
    }

    // Apply the configured Pan Dulce standard to every active route day for one customer.
    // Values are dispatched through the normal input handler so autosave and the pending
    // changes panel treat this exactly like manually edited quantities.
    document.querySelectorAll('.apply-standard-btn').forEach(function (button) {
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();

            const customerSection = button.closest('.customer-section, .customer-summary-card');
            if (!customerSection) return;

            // Expand collapsed no-route cards so inputs exist in an open panel.
            const details = customerSection.querySelector('.customer-full-details');
            if (details && details.style.display === 'none') {
                details.style.display = 'block';
                const toggle = customerSection.querySelector('.expand-toggle');
                if (toggle) toggle.textContent = '▲';
            }

            // A closed customer's inputs exist only once its grid has loaded.
            ensureGrid(customerSection).then(function () {
                applyPanDulceStandard(customerSection, button);
            }).catch(function (error) {
                showNotification(somT('pd_not_applied', 'Pan Dulce was not applied: :msg', { msg: error.message }), 'warning');
            });
        });
    });

    function applyPanDulceStandard(customerSection, button) {
        const multiplier = Number(button.dataset.multiplier || 1);
        const rows = customerSection.querySelectorAll('.product-row[data-standard-enabled="1"]');
        const routeDays = parseDayList(customerSection.dataset.routeDays);
        const fullWeek = isFullWeekView()
            || customerSection.classList.contains('no-route-customer');
        let updated = 0;
        rows.forEach(function (row) {
            const standard = Number(row.dataset.standardQuantity || 0);
            const quantity = Math.round(standard * multiplier);
            row.querySelectorAll('.quantity-input').forEach(function (input) {
                const day = Number(input.dataset.day);
                // Route-focused mode: only fill route days. Full week / no-route: fill visible edit days.
                if (!fullWeek && routeDays.length && !routeDays.includes(day)) {
                    return;
                }
                input.value = quantity;
                input.dispatchEvent(new Event('input', { bubbles: true }));
                updated++;
            });
        });

        if (updated > 0) {
            // Save immediately instead of waiting for debounce or requiring
            // the user to find the separate Save Changes button.
            if (autoSaveTimeout) {
                clearTimeout(autoSaveTimeout);
                autoSaveTimeout = null;
            }
            performSave(true);
        } else {
            showNotification(somT('pd_none', 'No Pan Dulce standard quantities are set up for this customer.'), 'warning');
        }
    }

    function sortCoverageRows() {
        const tbody = document.querySelector('#day-coverage-table tbody');
        if (!tbody) return;
        const mode = coverageStatusSort ? coverageStatusSort.value : 'default';
        const rank = mode === 'attention'
            ? {'route-empty': 1, 'no-route-orders': 2, 'route-orders': 3, 'no-route-empty': 4}
            : {[mode]: 1};
        Array.from(tbody.querySelectorAll('.coverage-row'))
            .sort(function (a, b) {
                if (mode === 'default') return Number(a.dataset.originalIndex) - Number(b.dataset.originalIndex);
                if (mode === 'route') {
                    const aRoute = parseDayList(a.dataset.routeDays);
                    const bRoute = parseDayList(b.dataset.routeDays);
                    return (aRoute[0] || 99) - (bRoute[0] || 99)
                        || a.dataset.customerName.localeCompare(b.dataset.customerName);
                }
                const aRank = rank[a.dataset.coverageStatus] || 99;
                const bRank = rank[b.dataset.coverageStatus] || 99;
                return aRank - bRank || a.dataset.customerName.localeCompare(b.dataset.customerName);
            })
            .forEach(function (row) { tbody.appendChild(row); });
    }

    function updateCoverage(dayValue, customerValue, driverValues) {
        const selectedDay = dayValue ? Number(dayValue) : null;
        const coverageLabel = document.getElementById('coverage-day-label');
        coverageLabel.textContent = selectedDay ? dayLabels[selectedDay] : somT('all_days', 'All days');

        const counts = {
            routeOrders: 0,
            routeEmpty: 0,
            noRouteOrders: 0,
            noRouteEmpty: 0
        };

        document.querySelectorAll('.coverage-row').forEach(row => {
            const routeDays = parseDayList(row.dataset.routeDays);
            const orderDays = parseDayList(row.dataset.orderDays);
            const driverIds = parseNumberList(row.dataset.driverIds);
            const customerMatches = !customerValue || row.dataset.customerId === customerValue;
            const driverMatches = !driverValues.length || driverValues.some(driverId => driverIds.includes(Number(driverId)));
            const hasRoute = selectedDay ? routeDays.includes(selectedDay) : routeDays.length > 0;
            const hasOrders = selectedDay ? orderDays.includes(selectedDay) : orderDays.length > 0;
            const visible = customerMatches && driverMatches;
            row.style.display = visible ? '' : 'none';
            if (!visible) return;

            const status = row.querySelector('.coverage-status');
            const routeCell = row.querySelector('.coverage-route-cell');
            const ordersCell = row.querySelector('.coverage-orders-cell');
            const actionsCell = row.querySelector('.coverage-actions-cell');
            status.className = 'coverage-status';
            row.classList.remove('coverage-highlight');
            if (actionsCell) actionsCell.textContent = '-';

            if (hasRoute && hasOrders) {
                counts.routeOrders++;
                row.dataset.coverageStatus = 'route-orders';
                status.classList.add('route-orders');
                status.textContent = somT('st_route_orders', 'Route + orders');
            } else if (hasRoute) {
                counts.routeEmpty++;
                row.dataset.coverageStatus = 'route-empty';
                status.classList.add('route-empty');
                status.textContent = somT('st_route_add', 'Route. Add products');
                row.classList.add('coverage-highlight');
                if (actionsCell) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'btn btn-sm btn-primary coverage-resolve-btn';
                    btn.textContent = somT('pd_apply', 'Apply Pan Dulce');
                    btn.title = somT('pd_apply_title', 'Set the standard Pan Dulce standing order for this customer')
                        + (selectedDay ? (' (' + dayLabels[selectedDay] + ')') : '');
                    btn.dataset.customerId = row.dataset.customerId;
                    if (selectedDay) btn.dataset.dayOfWeek = String(selectedDay);
                    actionsCell.textContent = '';
                    actionsCell.appendChild(btn);
                }
            } else if (hasOrders) {
                counts.noRouteOrders++;
                row.dataset.coverageStatus = 'no-route-orders';
                status.classList.add('no-route-orders');
                status.textContent = somT('st_orders_no_route', 'Orders, no route');
                row.classList.add('coverage-highlight');
            } else {
                counts.noRouteEmpty++;
                row.dataset.coverageStatus = 'no-route-empty';
                status.classList.add('no-route-empty');
                status.textContent = somT('st_none', 'No route / no orders');
            }

            routeCell.textContent = selectedDay
                ? (hasRoute ? somT('route_yes', 'Yes. :day', { day: dayLabels[selectedDay] }) : somT('no_route', 'No route'))
                : (routeDays.length ? routeDays.map(day => dayLabels[day]).join(', ') : somT('no_route', 'No route'));

            let orderDetails = {};
            try { orderDetails = JSON.parse(row.dataset.orderDetails || '{}'); } catch (error) { orderDetails = {}; }
            if (selectedDay) {
                const detail = orderDetails[selectedDay];
                ordersCell.textContent = detail
                    ? somT('cov_day_detail', 'Products: :products · Qty: :qty', { products: detail.product_count, qty: detail.quantity_total })
                    : somT('no_orders', 'No orders');
            } else {
                const orderSummary = Object.values(orderDetails);
                const productCount = orderSummary.reduce((total, detail) => total + Number(detail.product_count || 0), 0);
                const quantityTotal = orderSummary.reduce((total, detail) => total + Number(detail.quantity_total || 0), 0);
                ordersCell.textContent = orderSummary.length
                    ? somT('cov_week_detail', 'Days: :days · Products: :products · Qty: :qty', { days: orderSummary.length, products: productCount, qty: quantityTotal })
                    : somT('no_orders', 'No orders');
            }
        });

        document.getElementById('coverage-route-orders').textContent = counts.routeOrders;
        document.getElementById('coverage-route-empty').textContent = counts.routeEmpty;
        document.getElementById('coverage-no-route-orders').textContent = counts.noRouteOrders;
        document.getElementById('coverage-no-route-empty').textContent = counts.noRouteEmpty;
        sortCoverageRows();
    }
    
    function applyFilters() {
        const customerValue = customerFilter.value;
        const driverValues = Array.from(driverFilter.selectedOptions).map(option => option.value);
        const dayValue = dayFilter.value;
        const fullWeek = isFullWeekView();

        // Filter customer sections
        document.querySelectorAll('.customer-section, .customer-summary-card').forEach(section => {
            const customerId = section.dataset.customerId;
            const routeDays = parseDayList(section.dataset.routeDays);
            const driverIds = parseNumberList(section.dataset.driverIds);
            const orderDays = parseDayList(section.dataset.orderDays);
            const editDays = parseDayList(section.dataset.editDays);
            const driverMatches = !driverValues.length || driverValues.some(driverId => driverIds.includes(Number(driverId)));
            let showCustomer = (!customerValue || customerId === customerValue) && driverMatches;
            if (showCustomer && dayValue) {
                const selectedDay = Number(dayValue);
                // No-route / full-week customers can edit any day. Otherwise show if the
                // selected day is a route day, an existing order day, or an edit column.
                if (!routeDays.length || fullWeek || section.classList.contains('no-route-customer')) {
                    showCustomer = editDays.length ? editDays.includes(selectedDay) : true;
                } else {
                    showCustomer = routeDays.includes(selectedDay)
                        || orderDays.includes(selectedDay)
                        || editDays.includes(selectedDay);
                }
            }
            section.style.display = showCustomer ? 'block' : 'none';
        });

        // Keep empty zones/sections from taking up space after a day filter is applied.
        document.querySelectorAll('.zone-section').forEach(zone => {
            const hasVisibleCustomer = Array.from(zone.querySelectorAll('.customer-section, .customer-summary-card'))
                .some(section => section.style.display !== 'none');
            zone.style.display = hasVisibleCustomer ? '' : 'none';
        });
        document.querySelectorAll('.no-orders-section, .with-orders-section').forEach(section => {
            const hasVisibleZone = Array.from(section.querySelectorAll('.zone-section'))
                .some(zone => zone.style.display !== 'none');
            section.style.display = hasVisibleZone ? '' : 'none';
        });

        applyGridFilters(document);

        updateCoverage(dayValue, customerValue, driverValues);
    }

    // Product line and day filters inside week grids: every grid in the page
    // (root = document), or one grid the moment it loads.
    function applyGridFilters(root) {
        const productLineValue = productLineFilter.value;
        const dayValue = dayFilter.value;

        // Filter product line sections
        root.querySelectorAll('.product-line-section').forEach(section => {
            const productLine = section.dataset.productLine;
            const showProductLine = !productLineValue || productLine === productLineValue;
            section.style.display = showProductLine ? 'block' : 'none';
        });

        // Filter day columns
        // Hide both headers and quantity cells by their explicit day metadata.
        root.querySelectorAll('.day-column[data-day], .quantity-cell[data-day]').forEach(cell => {
            cell.style.display = !dayValue || cell.dataset.day === dayValue ? '' : 'none';
        });
    }

    document.querySelectorAll('.coverage-row').forEach(function (row, index) {
        row.dataset.originalIndex = index;
    });
    if (coverageStatusSort) coverageStatusSort.addEventListener('change', sortCoverageRows);

    const dayCoverageTable = document.getElementById('day-coverage-table');
    if (dayCoverageTable) dayCoverageTable.addEventListener('click', async function (event) {
        const button = event.target.closest('.coverage-resolve-btn');
        if (!button || button.disabled) return;
        event.preventDefault();

        const customerId = button.dataset.customerId;
        const dayOfWeek = button.dataset.dayOfWeek || '';
        const originalText = button.textContent;
        button.disabled = true;
        button.textContent = somT('applying', 'Applying…');

        try {
            const body = new URLSearchParams({
                action: 'apply_pan_dulce_standard',
                customer_id: customerId,
                multiplier: '1',
            });
            if (dayOfWeek) body.append('day_of_week', dayOfWeek);

            const response = await fetch('standing_orders_manager.php', {
                method: 'POST',
                body: body.toString(),
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                throw new Error(data.error || somT('pd_failed', 'Could not apply the Pan Dulce standard'));
            }

            showNotification(
                somT('pd_applied', 'Applied the standard Pan Dulce order. Products: :products · Days: :days', {
                    products: data.products,
                    days: (data.days || []).length
                }),
                'success'
            );
            setTimeout(function () { window.location.reload(); }, 400);
        } catch (error) {
            button.disabled = false;
            button.textContent = originalText;
            showNotification(error.message, 'error');
        }
    });

    // Restore filters / full-week preference, then apply. Deep-link customer_id wins.
    (function initStandingOrdersViewState() {
        const params = new URLSearchParams(window.location.search);
        const customerId = params.get('customer_id');
        const hasFullWeekParam = params.has('full_week');

        // Remember full-week preference across visits (legacy parity with classic page).
        if (!hasFullWeekParam) {
            try {
                if (localStorage.getItem('somFullWeek') === '1') {
                    params.set('full_week', '1');
                    const next = window.location.pathname + '?' + params.toString() + window.location.hash;
                    window.location.replace(next);
                    return;
                }
            } catch (error) {}
        }

        const dayParam = params.get('day');
        const productLineParam = params.get('product_line');
        const linkedFromUrl = Boolean(customerId || dayParam || productLineParam);
        let restored = false;
        if (!linkedFromUrl) {
            restored = restoreFiltersFromStorage();
        }

        function selectIfPresent(select, value) {
            if (!select || value === null || value === '') {
                return false;
            }
            const option = Array.from(select.options).find(function (opt) {
                return opt.value === String(value);
            });
            if (!option) {
                return false;
            }
            select.value = String(value);
            return true;
        }

        const linkedCustomer = selectIfPresent(customerFilter, customerId);
        const linkedDay = selectIfPresent(dayFilter, dayParam);
        const linkedLine = selectIfPresent(productLineFilter, productLineParam);
        if (linkedCustomer || linkedDay || linkedLine || restored) {
            const panel = document.getElementById('filters-panel');
            if (panel && (linkedCustomer || linkedDay || linkedLine || customerFilter.value || dayFilter.value || productLineFilter.value
                || (driverFilter && Array.from(driverFilter.selectedOptions).length))) {
                panel.style.display = 'flex';
            }
        }

        applyFilters();

        if (customerId) {
            const section = document.querySelector(
                '.customer-section[data-customer-id="' + customerId + '"], .customer-summary-card[data-customer-id="' + customerId + '"]'
            );
            if (section) {
                section.classList.remove('collapsed');
                const details = section.querySelector('.customer-full-details');
                if (details) details.style.display = 'block';
                // The server prints this customer's grid already; this only covers a miss.
                ensureGrid(section).catch(function () {});
                section.scrollIntoView({ block: 'start', behavior: 'smooth' });
            }
        }
    })();
    
    // Notification system
    function showNotification(message, type = 'info') {
        const notification = document.createElement('div');
        notification.className = `notification notification-${type}`;
        notification.textContent = message;
        notification.style.cssText = `
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 15px 20px;
            border-radius: 6px;
            color: white;
            font-weight: 500;
            z-index: 1000;
            background: ${type === 'success' ? '#28a745' : type === 'error' ? '#dc3545' : '#007bff'};
            box-shadow: 0 4px 12px rgba(0,0,0,0.2);
            transform: translateX(100%);
            transition: transform 0.3s;
        `;
        
        document.body.appendChild(notification);
        if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
            window.BakeryUI.enhanceToast(notification);
        }
        
        // Animate in
        setTimeout(() => {
            notification.style.transform = 'translateX(0)';
        }, 100);
        
        // Auto remove
        setTimeout(() => {
            notification.style.transform = 'translateX(100%)';
            setTimeout(() => {
                if (notification.parentNode) {
                    notification.parentNode.removeChild(notification);
                }
            }, 300);
        }, 3000);
    }
    
    // Update changes panel
    function updateChangesPanel() {
        const changesCount = document.getElementById('changes-count');
        const changesList = document.getElementById('changes-list');
        
        changesCount.textContent = somCount('changes', changedInputs.size, '1 change', ':count changes');
        
        if (changedInputs.size === 0) {
            changesList.innerHTML = '';
            const noChanges = document.createElement('p');
            noChanges.className = 'no-changes';
            noChanges.textContent = somT('no_changes', 'No changes pending');
            changesList.appendChild(noChanges);
        } else {
            changesList.innerHTML = '';
            changedInputs.forEach(input => {
                const productRow = input.closest('.product-row');
                const customerSection = input.closest('.customer-section, .customer-summary-card');
                const customerName = (customerSection && customerSection.dataset.customerName) || somT('customer', 'Customer');
                const productEl = productRow ? productRow.querySelector('.product-name') : null;
                const productName = productEl ? productEl.textContent : '';
                const dayName = input.dataset.day;
                const original = input.dataset.original || '0';
                const current = input.value || '0';

                // Names can come from the public sign-up form: build nodes, never HTML strings.
                const item = document.createElement('div');
                item.className = 'change-item';
                const strong = document.createElement('strong');
                strong.textContent = customerName;
                item.appendChild(strong);
                item.appendChild(document.createTextNode(' - ' + productName));
                item.appendChild(document.createElement('br'));
                item.appendChild(document.createTextNode(somDayName(dayName) + ': ' + original + ' \u2192 ' + current));
                changesList.appendChild(item);
            });
        }
    }
    
    // Clear product quantities
    window.clearProduct = function(button) {
        const productRow = button.closest('.product-row');
        const inputs = productRow.querySelectorAll('.quantity-input');
        
        inputs.forEach(input => {
            input.value = '0';
            input.dispatchEvent(new Event('input'));
        });
    };
    
    // Toggle dough type sections (legacy support)
    window.toggleDoughType = function(header) {
        const section = header.closest('.dough-type-section');
        section.classList.toggle('collapsed');
    };
    
    // Toggle product line sections
    window.toggleProductLine = function(header) {
        const section = header.closest('.product-line-section');
        section.classList.toggle('collapsed');
    };
    
    // Toggle dough type subsections within product lines
    window.toggleDoughTypeSubsection = function(header) {
        const subsection = header.closest('.dough-type-subsection');
        subsection.classList.toggle('collapsed');
    };
    
    // Toggle customer details in summary cards
    window.toggleCustomerDetails = function(header) {
        const card = header.closest('.customer-summary-card');
        const details = card.querySelector('.customer-full-details');
        
        if (!card || !details) {
            console.warn('toggleCustomerDetails: Missing card or details element');
            return;
        }
        
        // Toggle the expanded state
        const isCurrentlyExpanded = card.classList.contains('expanded');
        
        if (isCurrentlyExpanded) {
            // Collapsing
            card.classList.remove('expanded');
            details.style.display = 'none';
        } else {
            // Expanding: fetch the week grid the first time this customer opens.
            card.classList.add('expanded');
            details.style.display = 'block';
            ensureGrid(card).catch(function () {});
        }
        
        // Update the expand toggle arrow
        const expandToggle = header.querySelector('.expand-toggle');
        if (expandToggle) {
            expandToggle.style.transform = isCurrentlyExpanded ? 'rotate(0deg)' : 'rotate(180deg)';
        }
    };
    
    // Zone toggle functionality
    document.querySelectorAll('.zone-toggle').forEach(header => {
        header.addEventListener('click', function() {
            const section = this.closest('.zone-section');
            section.classList.toggle('collapsed');
        });
    });
    
    // Copy Orders Modal functionality
    const copyOrdersModal = document.getElementById('copy-orders-modal');
    const modalOverlay = document.getElementById('modal-overlay');
    const sourceCustomerSelect = document.getElementById('source-customer-select');
    const daySelection = document.getElementById('day-selection');
    const previewSection = document.getElementById('preview-section');
    const copyConfirm = document.getElementById('copy-confirm');
    let currentTargetCustomerId = null;
    let currentTargetDay = null; // null means copy all days
    let currentCopyType = 'all'; // 'all' or 'day'
    
    // Store all customer data for the modal
    const customersData = window.__STANDING_ORDERS_MANAGER__.customersData;
    
    // Open the copy orders modal from a day button (one day) or Copy All / Quick
    // Copy (all days). Delegated, because a grid's buttons arrive when it loads.
    // Capture phase: Quick Copy stops propagation inline so its card does not toggle.
    document.addEventListener('click', function (event) {
        const dayBtn = event.target.closest('.day-copy-btn');
        const allBtn = dayBtn ? null : event.target.closest('.copy-all-btn');
        const btn = dayBtn || allBtn;
        if (!btn) return;

        currentTargetCustomerId = btn.dataset.targetCustomer;
        currentTargetDay = dayBtn ? parseInt(btn.dataset.targetDay) : null;
        currentCopyType = dayBtn ? 'day' : 'all';

        document.getElementById('target-customer-name').textContent = btn.dataset.customerName;
        document.getElementById('target-day-info').textContent = dayBtn ? btn.dataset.dayName : somT('all_days', 'All days');

        populateSourceCustomers();
        showModal();
    }, true);
    
    // Source customer selection
    sourceCustomerSelect.addEventListener('change', function() {
        const selectedOption = this.options[this.selectedIndex];
        if (selectedOption.value) {
            const availableDays = selectedOption.dataset.days.split(',');
            showDaySelection(availableDays);
        } else {
            hideDaySelection();
            hidePreview();
        }
    });
    
    // Day selection checkboxes
    document.querySelectorAll('#day-selection input[type="checkbox"]').forEach(checkbox => {
        checkbox.addEventListener('change', function() {
            updatePreview();
        });
    });
    
    // Copy confirmation
    copyConfirm.addEventListener('click', function() {
        const sourceCustomerId = sourceCustomerSelect.value;
        const selectedDays = Array.from(document.querySelectorAll('#day-selection input[type="checkbox"]:checked'))
            .map(cb => parseInt(cb.value));
        
        if (!sourceCustomerId) {
            showNotification('❌ ' + somT('pick_source', 'Pick a customer to copy from'), 'error');
            return;
        }
        
        if (selectedDays.length === 0) {
            showNotification('❌ ' + somT('pick_days', 'Pick at least one day to copy'), 'error');
            return;
        }
        
        this.disabled = true;
        this.textContent = '📋 ' + somT('copying', 'Copying…');
        
        const sourceCustomerName = sourceCustomerSelect.options[sourceCustomerSelect.selectedIndex].text;
        const targetCustomerName = document.getElementById('target-customer-name').textContent;
        const dayText = selectedDays.map(somDayName).join(', ');
        
        fetch(window.location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action: 'copy_orders',
                source_customer_id: sourceCustomerId,
                target_customer_id: currentTargetCustomerId,
                selected_days: JSON.stringify(selectedDays)
            })
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                showNotification('✅ ' + somCount('copied', Number(data.copied) || 0, 'Copied 1 order from :from to :to (:days).', 'Copied :count orders from :from to :to (:days).', { from: sourceCustomerName.split(' (')[0], to: targetCustomerName, days: dayText }), 'success');
                hideModal();
                setTimeout(() => {
                    window.location.reload();
                }, 2000);
            } else {
                showNotification('❌ ' + somT('error', 'Error: :msg', { msg: data.error }), 'error');
            }
        })
        .catch(error => {
            showNotification('❌ ' + somT('network_error', 'Network error: :msg', { msg: error.message }), 'error');
        })
        .finally(() => {
            this.disabled = false;
            this.textContent = '📋 ' + somT('copy_orders', 'Copy orders');
        });
    });
    
    // Modal controls
    function showModal() {
        copyOrdersModal.style.display = 'block';
        modalOverlay.style.display = 'block';
        document.body.style.overflow = 'hidden';
        resetModal();
    }
    
    function hideModal() {
        copyOrdersModal.style.display = 'none';
        modalOverlay.style.display = 'none';
        document.body.style.overflow = '';
        resetModal();
    }
    
    function resetModal() {
        sourceCustomerSelect.value = '';
        hideDaySelection();
        hidePreview();
        copyConfirm.disabled = true;
    }
    
    function showDaySelection(availableDays) {
        // Reset all checkboxes
        document.querySelectorAll('#day-selection input[type="checkbox"]').forEach(cb => {
            cb.checked = false;
            cb.disabled = true;
            cb.parentElement.style.opacity = '0.5';
        });
        
        // For day-specific copy, only enable and auto-select the target day
        if (currentCopyType === 'day') {
            const targetCheckbox = document.querySelector(`#day-selection input[value="${currentTargetDay}"]`);
            if (targetCheckbox && availableDays.includes(currentTargetDay.toString())) {
                targetCheckbox.disabled = false;
                targetCheckbox.checked = true;
                targetCheckbox.parentElement.style.opacity = '1';
                
                // Disable all other days for single-day copy
                document.querySelectorAll('#day-selection input[type="checkbox"]').forEach(cb => {
                    if (cb.value != currentTargetDay) {
                        cb.disabled = true;
                        cb.parentElement.style.opacity = '0.3';
                    }
                });
                
                // Auto-update preview since day is pre-selected
                setTimeout(updatePreview, 100);
            }
        } else {
            // For copy all, enable all available days
            availableDays.forEach(day => {
                const checkbox = document.querySelector(`#day-selection input[value="${day}"]`);
                if (checkbox) {
                    checkbox.disabled = false;
                    checkbox.parentElement.style.opacity = '1';
                }
            });
        }
        
        // Update label based on copy type
        const daySelectionLabel = document.getElementById('day-selection-label');
        if (currentCopyType === 'day') {
            daySelectionLabel.textContent = somT('copy_day', 'Copy this one day:');
        } else {
            daySelectionLabel.textContent = somT('select_days', 'Days to copy:');
        }
        
        daySelection.style.display = 'block';
        if (currentCopyType !== 'day') {
            hidePreview();
        }
    }
    
    function hideDaySelection() {
        daySelection.style.display = 'none';
    }
    
    function hidePreview() {
        previewSection.style.display = 'none';
        copyConfirm.disabled = true;
    }
    
    function populateSourceCustomers() {
        // Clear existing options
        sourceCustomerSelect.innerHTML = '';
        const placeholderOption = document.createElement('option');
        placeholderOption.value = '';
        placeholderOption.textContent = somT('select_customer', 'Pick a customer…');
        sourceCustomerSelect.appendChild(placeholderOption);
        
        // Filter customers based on copy type
        let eligibleCustomers = [];
        
        if (currentCopyType === 'day') {
            // For day-specific copy, show customers who have orders on that specific day
            eligibleCustomers = customersData.filter(customer => {
                return customer.has_orders && 
                       customer.route_days.includes(currentTargetDay) &&
                       customer.id != currentTargetCustomerId;
            });
        } else {
            // For copy all, show all customers with any orders
            eligibleCustomers = customersData.filter(customer => {
                return customer.has_orders && customer.id != currentTargetCustomerId;
            });
        }
        
        // Add options
        eligibleCustomers.forEach(customer => {
            const option = document.createElement('option');
            option.value = customer.id;
            option.textContent = customer.name + ' (' + somZoneName(customer.zone) + ') - ' + customer.route_days.map(somDayName).join(', ');
            option.dataset.days = customer.route_days.join(',');
            option.dataset.zone = customer.zone;
            sourceCustomerSelect.appendChild(option);
        });
        
        // Show info message
        const sourceInfo = document.getElementById('source-info');
        const sourceNote = document.createElement('small');
        sourceNote.className = 'text-muted';
        sourceNote.textContent = eligibleCustomers.length === 0
            ? somT('source_none', 'No customer has orders to copy here.')
            : somCount('source_count', eligibleCustomers.length, '1 customer has orders to copy.', ':count customers have orders to copy.');
        sourceInfo.innerHTML = '';
        sourceInfo.appendChild(sourceNote);
        sourceInfo.style.display = 'block';
    }
    
    function updatePreview() {
        const selectedDays = Array.from(document.querySelectorAll('#day-selection input[type="checkbox"]:checked'))
            .map(cb => ({
                value: parseInt(cb.value),
                name: cb.dataset.dayName
            }));
        
        if (selectedDays.length === 0) {
            hidePreview();
            return;
        }
        
        const sourceCustomerId = sourceCustomerSelect.value;
        const sourceCustomerName = sourceCustomerSelect.options[sourceCustomerSelect.selectedIndex].text;
        
        // Show preview
        const previewItem = document.createElement('div');
        previewItem.className = 'preview-item';
        [
            [somT('copy_source', 'From'), sourceCustomerName],
            [somT('copy_target', 'To'), document.getElementById('target-customer-name').textContent],
            [somT('copy_days', 'Days'), selectedDays.map(function (d) { return d.name; }).join(', ')]
        ].forEach(function (pair) {
            const label = document.createElement('strong');
            label.textContent = pair[0] + ': ';
            previewItem.appendChild(label);
            previewItem.appendChild(document.createTextNode(pair[1]));
            previewItem.appendChild(document.createElement('br'));
        });
        const previewNote = document.createElement('em');
        previewNote.textContent = somT('copy_all_note', 'Every product with orders on these days is copied.');
        previewItem.appendChild(previewNote);
        const copyPreview = document.getElementById('copy-preview');
        copyPreview.innerHTML = '';
        copyPreview.appendChild(previewItem);
        previewSection.style.display = 'block';
        copyConfirm.disabled = false;
    }
    
    // Close modal events
    document.querySelector('.modal-close').addEventListener('click', hideModal);
    document.querySelector('.modal-cancel').addEventListener('click', hideModal);
    modalOverlay.addEventListener('click', hideModal);
    
    // Close modal on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape' && copyOrdersModal.style.display === 'block') {
            hideModal();
        }
    });
});
