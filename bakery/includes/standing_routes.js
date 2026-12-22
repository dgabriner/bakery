/*
 * Standing Routes (standing_routes.php).
 *   By store:     filter chips, search, zone; driver dropdowns and Set buttons save one row
 *                 and swap in the re-rendered row. No full-page reload.
 *   Driver board: day picker, find, drag a store onto a driver, click a store to set its week.
 * Every write goes through save_route or apply_suggested on standing_routes.php.
 */
(function () {
    'use strict';

    var root = document.getElementById('sr-root');
    if (!root) return;

    var T = {};
    try { T = JSON.parse(root.getAttribute('data-i18n') || '{}'); } catch (e) { T = {}; }
    var LIMIT = parseInt(root.getAttribute('data-limit'), 10) || 15;
    var toastEl = document.getElementById('sr-toast');
    var toastTimer = null;

    function t(key, params) {
        var text = Object.prototype.hasOwnProperty.call(T, key) ? String(T[key]) : key;
        return text.replace(/:([a-z_]+)/g, function (whole, name) {
            return params && Object.prototype.hasOwnProperty.call(params, name) ? String(params[name]) : whole;
        });
    }

    function dayName(day) { return (T.days && T.days[day]) || String(day); }

    function toast(message, tone) {
        if (!toastEl) return;
        toastEl.textContent = message;
        toastEl.className = 'sr-toast' + (tone ? ' is-' + tone : '');
        if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
            window.BakeryUI.enhanceToast(toastEl);
        }
        toastEl.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.hidden = true; }, tone === 'error' ? 7000 : 3500);
    }

    // Kept as a named function: the stop limit (route settings, 15 by default) is
    // an upper limit per driver per day. Shown as a toast, never a blocking alert.
    window.bakeryWarnStandingStopLimit = function bakeryWarnStandingStopLimit(name, stops, limit) {
        if (!name || stops <= limit) return;
        toast(T.stop_limit
            ? t('stop_limit', { name: name, stops: stops, limit: limit })
            : name + ': ' + stops + ' stops, limit ' + limit, 'warn');
    };

    function post(params) {
        var body = new URLSearchParams();
        Object.keys(params).forEach(function (k) { body.append(k, params[k]); });
        return fetch('standing_routes.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        }).then(function (response) {
            return response.json().catch(function () {
                return { success: false, error: 'HTTP ' + response.status };
            });
        }).then(function (data) {
            if (!data || !data.success) {
                throw new Error((data && data.error) || 'Unknown error');
            }
            return data;
        });
    }

    function lower(s) { return String(s || '').toLowerCase(); }

    if (root.getAttribute('data-view') === 'board') {
        initBoard();
    } else {
        initStores();
    }

    /* ------------------------------------------------------------------ By store */

    function initStores() {
        var table = document.getElementById('sr-stores');
        if (!table) return;
        var search = document.getElementById('sr-store-search');
        var zoneFilter = document.getElementById('sr-filter-zone');
        var chips = Array.prototype.slice.call(document.querySelectorAll('.sr-chip'));
        var shown = document.getElementById('sr-shown');
        var empty = document.getElementById('sr-empty');
        var chip = table.getAttribute('data-chip') || 'all';
        var keepId = null;

        function chipStatuses() {
            var active = chips.filter(function (c) { return c.getAttribute('data-chip') === chip; })[0];
            var raw = active ? active.getAttribute('data-statuses') : '';
            return raw ? raw.split(' ') : [];
        }

        function applyFilters() {
            var q = lower(search && search.value).trim();
            var zone = zoneFilter ? zoneFilter.value : '';
            var statuses = chipStatuses();
            var total = 0;
            var visible = 0;
            table.querySelectorAll('tbody.sr-zone').forEach(function (group) {
                var groupVisible = 0;
                group.querySelectorAll('tr.sr-row').forEach(function (row) {
                    total++;
                    var rowStatuses = row.getAttribute('data-statuses') || '';
                    var ok = (!q || (row.getAttribute('data-name') || '').indexOf(q) !== -1)
                        && (!zone || row.getAttribute('data-zone') === zone)
                        && (statuses.length === 0 || statuses.some(function (s) { return rowStatuses.indexOf(' ' + s + ' ') !== -1; }));
                    if (keepId && row.getAttribute('data-customer-id') === keepId) ok = true;
                    row.hidden = !ok;
                    if (ok) groupVisible++;
                });
                group.hidden = groupVisible === 0;
                visible += groupVisible;
            });
            table.setAttribute('data-chip', chip);
            if (shown) shown.textContent = t('shown_count', { n: visible, total: total });
            if (empty) empty.hidden = visible > 0;
        }

        function setChip(next) {
            chip = next;
            keepId = null;
            chips.forEach(function (c) {
                var on = c.getAttribute('data-chip') === chip;
                c.classList.toggle('is-active', on);
                c.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            applyFilters();
        }

        chips.forEach(function (c) {
            c.addEventListener('click', function () { setChip(c.getAttribute('data-chip')); });
        });
        if (search) {
            search.addEventListener('input', function () {
                // A name search looks at every store, whatever the chip.
                if (search.value.trim() !== '' && chip !== 'all') {
                    setChip('all');
                } else {
                    keepId = null;
                    applyFilters();
                }
            });
        }
        if (zoneFilter) zoneFilter.addEventListener('change', function () { keepId = null; applyFilters(); });

        function recount() {
            var counts = { add: 0, change: 0, ask: 0, orders: 0, fill: 0, match: 0 };
            var load = {};
            table.querySelectorAll('.sr-cell').forEach(function (cell) {
                var s = cell.getAttribute('data-status');
                if (Object.prototype.hasOwnProperty.call(counts, s)) counts[s]++;
                var sel = cell.querySelector('.sr-pill');
                if (sel && sel.value !== '0') {
                    var key = sel.value + '-' + cell.getAttribute('data-day');
                    load[key] = (load[key] || 0) + 1;
                }
            });
            counts.needs = counts.add + counts.change + counts.ask + counts.orders;
            counts.all = table.querySelectorAll('tr.sr-row').length;
            chips.forEach(function (c) {
                var key = c.getAttribute('data-chip');
                var n = counts[key] || 0;
                var span = c.querySelector('.sr-chip-n');
                if (span) span.textContent = String(n);
                c.hidden = n === 0 && key !== 'needs' && key !== 'all' && key !== chip;
            });
            document.querySelectorAll('[data-load]').forEach(function (td) {
                var n = load[td.getAttribute('data-load')] || 0;
                td.textContent = n > 0 ? String(n) : '';
                td.classList.toggle('is-over', n > LIMIT);
            });
            return load;
        }

        function driverName(id) {
            var row = document.querySelector('.sr-load-table tr[data-driver-id="' + id + '"] th');
            return row ? row.textContent.trim() : '';
        }

        function swapRow(oldRow, html) {
            var customerId = oldRow.getAttribute('data-customer-id');
            if (!html) {
                oldRow.parentNode.removeChild(oldRow);
                keepId = null;
            } else {
                var holder = document.createElement('tbody');
                holder.innerHTML = html;
                var fresh = holder.querySelector('tr');
                oldRow.parentNode.replaceChild(fresh, oldRow);
                // Keep the store you just changed on screen until the filters change.
                keepId = customerId;
                fresh.classList.add('is-saved');
                setTimeout(function () { fresh.classList.remove('is-saved'); }, 1600);
            }
            var load = recount();
            applyFilters();
            return load;
        }

        function busy(row, on) {
            row.classList.toggle('is-busy', on);
            row.querySelectorAll('select, button').forEach(function (el) { el.disabled = on; });
        }

        function checkLimit(load, driverId, day) {
            if (!driverId || driverId === '0') return;
            var n = load[driverId + '-' + day] || 0;
            window.bakeryWarnStandingStopLimit(driverName(driverId), n, LIMIT);
        }

        table.addEventListener('change', function (e) {
            var select = e.target.closest('.sr-pill');
            if (!select) return;
            var row = select.closest('tr.sr-row');
            var prev = select.getAttribute('data-prev') || '0';
            var driverId = select.value;
            var day = select.getAttribute('data-day');
            busy(row, true);
            post({
                action: 'save_route',
                customer_id: select.getAttribute('data-customer-id'),
                driver_id: driverId,
                day_of_week: day,
                render: 'row'
            }).then(function (data) {
                var load = swapRow(row, data.row_html);
                toast(t('saved'), 'ok');
                checkLimit(load, driverId, day);
            }).catch(function (err) {
                busy(row, false);
                select.value = prev;
                toast(t('save_failed', { error: err.message }), 'error');
            });
        });

        table.addEventListener('click', function (e) {
            var btn = e.target.closest('.sr-apply, .sr-apply-store');
            if (!btn) return;
            var row = btn.closest('tr.sr-row');
            var params = { action: 'apply_suggested', customer_id: btn.getAttribute('data-customer-id'), render: 'row' };
            if (btn.classList.contains('sr-apply')) params.day_of_week = btn.getAttribute('data-day');
            busy(row, true);
            post(params).then(function (data) {
                swapRow(row, data.row_html);
                toast(t('saved'), 'ok');
            }).catch(function (err) {
                busy(row, false);
                toast(t('save_failed', { error: err.message }), 'error');
            });
        });
    }

    /* -------------------------------------------------------------- Driver board */

    function initBoard() {
        var grid = document.getElementById('srb-grid');
        if (!grid) return;
        var dayButtons = Array.prototype.slice.call(document.querySelectorAll('.srb-day'));
        var search = document.getElementById('srb-search');
        var pool = document.getElementById('srb-pool-chips');
        var poolDetails = document.getElementById('srb-pool-details');
        var poolTitle = document.getElementById('srb-pool-title');
        var poolEmpty = document.getElementById('srb-pool-empty');
        var dialog = document.getElementById('srb-dialog');
        var day = 0;
        var drag = null;
        var weekCustomer = null;

        function cell(driverId, d) {
            return grid.querySelector('.srb-cell[data-driver-id="' + driverId + '"][data-day="' + d + '"]');
        }

        function rowName(driverId) {
            var row = grid.querySelector('tr[data-driver-id="' + driverId + '"]');
            return row ? row.getAttribute('data-driver-name') : '';
        }

        function updateCount(td) {
            if (!td) return;
            var n = td.querySelectorAll('.srb-stop').length;
            var box = td.querySelector('.srb-count');
            box.setAttribute('data-n', String(n));
            box.textContent = n > 0 ? t(n === 1 ? 'board_stop_one' : 'board_stops', { n: n }) : '';
            if (n > LIMIT) {
                var over = document.createElement('span');
                over.className = 'srb-over';
                over.textContent = t('board_over', { limit: LIMIT });
                box.appendChild(document.createTextNode(' '));
                box.appendChild(over);
            }
            td.classList.toggle('is-over', n > LIMIT);
        }

        function stopNode(info, driverName, d) {
            var li = document.createElement('li');
            li.className = 'srb-stop z-' + info.zoneKey + ' is-new';
            li.draggable = true;
            li.setAttribute('data-customer-id', info.id);
            li.setAttribute('data-name', info.name);
            li.setAttribute('data-zone', info.zone);
            li.setAttribute('data-zone-key', info.zoneKey);
            li.setAttribute('data-sort', info.sort);
            var name = document.createElement('button');
            name.type = 'button';
            name.className = 'srb-stop-name';
            name.title = info.zone;
            name.textContent = info.name;
            var x = document.createElement('button');
            x.type = 'button';
            x.className = 'srb-x';
            x.setAttribute('aria-label', t('board_remove', { store: info.name, driver: driverName, day: dayName(d) }));
            x.innerHTML = '&times;';
            li.appendChild(name);
            li.appendChild(x);
            setTimeout(function () { li.classList.remove('is-new'); }, 1600);
            return li;
        }

        function customerInfo(id) {
            var chip = pool && pool.querySelector('.srb-chip[data-customer-id="' + id + '"]');
            var src = chip || grid.querySelector('.srb-stop[data-customer-id="' + id + '"]');
            if (!src) return null;
            var zone = src.getAttribute('data-zone') || '';
            var zoneKey = src.getAttribute('data-zone-key') || 'unzoned';
            var name = src.getAttribute('data-name') || '';
            return {
                id: String(id),
                name: name,
                zone: zone,
                zoneKey: zoneKey,
                sort: ((zoneKey === 'unzoned' ? '~' : zone) + '|' + name).toLowerCase(),
                orderDays: chip ? (chip.getAttribute('data-order-days') || '') : ''
            };
        }

        // Mirror the server: one standing driver per store per day.
        function place(info, driverId, d) {
            var touched = [];
            grid.querySelectorAll('.srb-cell[data-day="' + d + '"] .srb-stop[data-customer-id="' + info.id + '"]').forEach(function (li) {
                touched.push(li.closest('.srb-cell'));
                li.parentNode.removeChild(li);
            });
            if (driverId && driverId !== '0') {
                var target = cell(driverId, d);
                if (target) {
                    var list = target.querySelector('.srb-stops');
                    var node = stopNode(info, rowName(driverId), d);
                    var before = null;
                    list.querySelectorAll('.srb-stop').forEach(function (li) {
                        if (!before && (li.getAttribute('data-sort') || '') > info.sort) before = li;
                    });
                    list.insertBefore(node, before);
                    touched.push(target);
                }
            }
            touched.forEach(updateCount);
            refreshPool();
            applySearch();
        }

        function setStanding(customerId, driverId, d) {
            var info = customerInfo(customerId);
            return post({ action: 'save_route', customer_id: customerId, driver_id: driverId, day_of_week: d }).then(function () {
                if (info) place(info, String(driverId), String(d));
                if (driverId && String(driverId) !== '0') {
                    var n = cell(driverId, d) ? cell(driverId, d).querySelectorAll('.srb-stop').length : 0;
                    toast(t('board_moved', { store: info ? info.name : '', driver: rowName(driverId), day: dayName(d) }), 'ok');
                    window.bakeryWarnStandingStopLimit(rowName(driverId), n, LIMIT);
                } else {
                    toast(t('board_removed', { store: info ? info.name : '', day: dayName(d) }), 'ok');
                }
            }).catch(function (err) {
                toast(t('save_failed', { error: err.message }), 'error');
                throw err;
            });
        }

        /* Day picker */
        function setDay(next) {
            day = String(next);
            root.setAttribute('data-day', day);
            dayButtons.forEach(function (b) {
                var on = b.getAttribute('data-day') === day;
                b.classList.toggle('is-active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            if (window.history && window.history.replaceState) {
                var url = new URL(window.location.href);
                if (day === '0') url.searchParams.delete('day'); else url.searchParams.set('day', day);
                window.history.replaceState(null, '', url.toString());
            }
            if (poolDetails && day !== '0') poolDetails.open = true;
            refreshPool();
            applySearch();
        }
        dayButtons.forEach(function (b) {
            b.addEventListener('click', function () { setDay(b.getAttribute('data-day')); });
        });

        /* Customer pool: in a day view it lists the stores with no driver that day,
           standing-order stores first. */
        function refreshPool() {
            if (!pool) return;
            var chips = pool.querySelectorAll('.srb-chip');
            if (day === '0') {
                chips.forEach(function (chip) {
                    chip.classList.remove('has-orders', 'is-routed');
                    chip.removeAttribute('data-off');
                });
                poolTitle.textContent = t('board_pool_all', { n: chips.length });
                if (poolEmpty) poolEmpty.hidden = true;
                return;
            }
            var routed = {};
            grid.querySelectorAll('.srb-cell[data-day="' + day + '"] .srb-stop').forEach(function (li) {
                routed[li.getAttribute('data-customer-id')] = true;
            });
            var open = 0;
            chips.forEach(function (chip) {
                var id = chip.getAttribute('data-customer-id');
                var isRouted = !!routed[id];
                chip.classList.toggle('is-routed', isRouted);
                if (isRouted) chip.setAttribute('data-off', '1'); else chip.removeAttribute('data-off');
                chip.classList.toggle('has-orders', !isRouted && (chip.getAttribute('data-order-days') || '').indexOf(' ' + day + ' ') !== -1);
                if (!isRouted) open++;
            });
            poolTitle.textContent = t('board_pool_day', { day: dayName(day), n: open });
            if (poolEmpty) poolEmpty.hidden = open > 0;
        }

        /* Find a store: matching stops stay bright, the pool narrows. */
        function applySearch() {
            var q = lower(search && search.value).trim();
            grid.classList.toggle('is-searching', q !== '');
            grid.querySelectorAll('.srb-stop').forEach(function (li) {
                li.classList.toggle('is-match', q !== '' && lower(li.getAttribute('data-name')).indexOf(q) !== -1);
            });
            if (pool) {
                pool.querySelectorAll('.srb-chip').forEach(function (chip) {
                    var off = chip.getAttribute('data-off') === '1';
                    chip.hidden = off || (q !== '' && lower(chip.getAttribute('data-name')).indexOf(q) === -1);
                });
            }
            if (q !== '' && poolDetails) poolDetails.open = true;
        }
        if (search) search.addEventListener('input', applySearch);

        /* Drag a pool store onto any driver and day. Drag a stop to another driver on the same day. */
        document.addEventListener('dragstart', function (e) {
            var src = e.target.closest && e.target.closest('.srb-chip, .srb-stop');
            if (!src || !src.draggable) return;
            var fromCell = src.closest('.srb-cell');
            drag = {
                id: src.getAttribute('data-customer-id'),
                day: fromCell ? fromCell.getAttribute('data-day') : null,
                driver: fromCell ? fromCell.getAttribute('data-driver-id') : null
            };
            src.classList.add('is-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', drag.id);
        });
        document.addEventListener('dragend', function (e) {
            var src = e.target.closest && e.target.closest('.srb-chip, .srb-stop');
            if (src) src.classList.remove('is-dragging');
            grid.querySelectorAll('.is-target').forEach(function (td) { td.classList.remove('is-target'); });
            drag = null;
        });
        function dropAllowed(td) {
            if (!drag || !td || td.getAttribute('data-archived') === '1') return false;
            if (drag.day === null) return true;
            return td.getAttribute('data-day') === drag.day && td.getAttribute('data-driver-id') !== drag.driver;
        }
        grid.addEventListener('dragover', function (e) {
            var td = e.target.closest('.srb-cell');
            if (!dropAllowed(td)) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            td.classList.add('is-target');
        });
        grid.addEventListener('dragleave', function (e) {
            var td = e.target.closest('.srb-cell');
            if (td && !td.contains(e.relatedTarget)) td.classList.remove('is-target');
        });
        grid.addEventListener('drop', function (e) {
            var td = e.target.closest('.srb-cell');
            if (!dropAllowed(td)) return;
            e.preventDefault();
            td.classList.remove('is-target');
            var id = drag.id;
            drag = null;
            setStanding(id, td.getAttribute('data-driver-id'), td.getAttribute('data-day')).catch(function () {});
        });

        /* Remove asks first: one click used to drop a store from the route with no way back. */
        grid.addEventListener('click', function (e) {
            var x = e.target.closest('.srb-x');
            if (x) {
                var li = x.closest('.srb-stop');
                var td = x.closest('.srb-cell');
                var question = t('board_remove_confirm', {
                    store: li.getAttribute('data-name'),
                    driver: rowName(td.getAttribute('data-driver-id')),
                    day: dayName(td.getAttribute('data-day'))
                });
                if (window.confirm(question)) {
                    setStanding(li.getAttribute('data-customer-id'), '0', td.getAttribute('data-day')).catch(function () {});
                }
                return;
            }
            var name = e.target.closest('.srb-stop-name');
            if (name) openWeek(name.closest('.srb-stop').getAttribute('data-customer-id'));
        });
        if (pool) {
            pool.addEventListener('click', function (e) {
                var chip = e.target.closest('.srb-chip');
                if (chip) openWeek(chip.getAttribute('data-customer-id'));
            });
        }

        /* Week dialog: one dropdown per day, each change saves right away. Works on a phone. */
        function openWeek(customerId) {
            if (!dialog || typeof dialog.showModal !== 'function') return;
            var info = customerInfo(customerId);
            if (!info) return;
            weekCustomer = info;
            document.getElementById('srb-dialog-title').textContent = info.name;
            document.getElementById('srb-dialog-record').href = 'customer_record.php?customer_id=' + encodeURIComponent(info.id);
            dialog.querySelectorAll('select[data-day]').forEach(function (select) {
                var d = select.getAttribute('data-day');
                var here = grid.querySelector('.srb-cell[data-day="' + d + '"] .srb-stop[data-customer-id="' + info.id + '"]');
                var driverId = here ? here.closest('.srb-cell').getAttribute('data-driver-id') : '0';
                select.querySelectorAll('option[data-archived]').forEach(function (o) { o.parentNode.removeChild(o); });
                if (driverId !== '0' && !select.querySelector('option[value="' + driverId + '"]')) {
                    var o = document.createElement('option');
                    o.value = driverId;
                    o.disabled = true;
                    o.setAttribute('data-archived', '1');
                    o.textContent = t('archived', { driver: rowName(driverId) });
                    select.appendChild(o);
                }
                select.value = driverId;
                select.setAttribute('data-prev', driverId);
                select.className = 'sr-pill sr-d' + slotOf(driverId);
                var tr = select.closest('tr');
                var state = tr.querySelector('.srb-week-state');
                state.textContent = '';
                state.className = 'srb-week-state';
                var hasOrders = info.orderDays.indexOf(' ' + d + ' ') !== -1;
                tr.querySelector('.srb-week-orders').hidden = !hasOrders;
                tr.classList.toggle('needs-driver', hasOrders && driverId === '0');
            });
            dialog.showModal();
        }

        function slotOf(driverId) {
            var dot = grid.querySelector('tr[data-driver-id="' + driverId + '"] .sr-dot');
            var m = dot ? /sr-d(\d)/.exec(dot.className) : null;
            return m ? m[1] : '0';
        }

        if (dialog) {
            dialog.addEventListener('change', function (e) {
                var select = e.target.closest('select[data-day]');
                if (!select || !weekCustomer) return;
                var d = select.getAttribute('data-day');
                var prev = select.getAttribute('data-prev') || '0';
                var next = select.value;
                var state = select.closest('tr').querySelector('.srb-week-state');
                select.disabled = true;
                state.textContent = '…';
                state.className = 'srb-week-state';
                setStanding(weekCustomer.id, next, d).then(function () {
                    select.setAttribute('data-prev', next);
                    select.className = 'sr-pill sr-d' + slotOf(next);
                    var tr = select.closest('tr');
                    tr.classList.toggle('needs-driver', !tr.querySelector('.srb-week-orders').hidden && next === '0');
                    state.textContent = t('saved');
                    state.className = 'srb-week-state is-ok';
                }).catch(function () {
                    select.value = prev;
                    state.textContent = t('board_not_moved');
                    state.className = 'srb-week-state is-error';
                }).then(function () {
                    select.disabled = false;
                });
            });
            dialog.addEventListener('click', function (e) {
                // A click on the backdrop closes the dialog.
                if (e.target === dialog) dialog.close();
            });
        }

        var startDay = new URLSearchParams(window.location.search).get('day');
        setDay(/^[1-7]$/.test(startDay || '') ? startDay : '0');
    }
})();
