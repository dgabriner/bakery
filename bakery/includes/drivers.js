/**
 * Driver Management (drivers.php): standing routes by driver and weekday.
 *
 * Every driver's stops are in the page. Lanes not on the board are hidden, so
 * one customer's whole week can always be read from the page itself. Board
 * state (main driver, other lanes, day, focused customer, list filter) lives
 * in the URL. After a change of driver or day the page fetches itself with
 * that URL and swaps the [data-swap] regions, so the server stays the only
 * renderer and the board stays where it was.
 */
(function () {
    'use strict';

    const boot = window.__DRIVERS__ || {};
    const S = boot.strings || {};
    const maxStops = Number(boot.maxStops) > 0 ? Number(boot.maxStops) : 15;
    const holds = boot.holds || {};
    const dayNames = boot.dayNames || {};
    const dayShortNames = boot.dayShortNames || {};
    const driversById = boot.drivers || {};
    const customersById = boot.customers || {};
    const DAYS = [1, 2, 3, 4, 5, 6, 7];

    const state = {
        mainDriverId: Number(boot.selectedDriverId) || 0,
        readOnly: !!boot.viewingArchived,
        viewDay: Number(boot.viewDay) || 0,
        shown: new Set((boot.shownDriverIds || []).map(Number)),
        focusCustomerId: Number(boot.focusCustomerId) || 0,
        listFilter: boot.listFilter || 'off',
        search: '',
        collapsedZones: new Set(),
        busy: false
    };

    const bakeryAddress = '484 5th Street, San Francisco, CA';
    const routeStartMinutes = (6 * 60) + 40;
    const routeSaveQueues = new WeakMap();
    let suppressRouteClick = false;
    let drag = null;
    let handleDragActive = false;

    const $ = (selector, root) => (root || document).querySelector(selector);
    const $$ = (selector, root) => Array.from((root || document).querySelectorAll(selector));

    function fmt(template, params) {
        return String(template || '').replace(/:([a-z_]+)/gi, (match, key) =>
            params && Object.prototype.hasOwnProperty.call(params, key) ? String(params[key]) : match);
    }

    function countLabel(one, many, count) {
        return fmt(count === 1 ? one : many, { count });
    }

    function normalize(text) {
        return String(text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    }

    function activeDriver(id) {
        const driver = driversById[id];
        return driver && !driver.archived ? driver : null;
    }

    function driverName(id) {
        const driver = driversById[id];
        if (!driver) return '#' + id;
        return driver.archived ? fmt(S.archivedDriver, { name: driver.name }) : driver.name;
    }

    function escapeHtml(value) {
        return window.BakeryUI.escapeHtml(value);
    }

    // ---------------------------------------------------------------- time

    function formatDuration(totalMinutes) {
        const minutes = Math.max(0, Math.round(totalMinutes));
        const hours = Math.floor(minutes / 60);
        const remainder = minutes % 60;
        return hours ? hours + 'h ' + remainder + 'm' : remainder + 'm';
    }

    function formatClock(totalMinutes) {
        const minutesInDay = ((Math.round(totalMinutes) % 1440) + 1440) % 1440;
        const hours24 = Math.floor(minutesInDay / 60);
        const minutes = minutesInDay % 60;
        const suffix = hours24 >= 12 ? 'PM' : 'AM';
        const hours12 = hours24 % 12 || 12;
        return hours12 + ':' + String(minutes).padStart(2, '0') + ' ' + suffix;
    }

    function timeToMinutes(value) {
        if (!value) return null;
        const parts = String(value).split(':').map(Number);
        return Number.isFinite(parts[0]) ? (parts[0] * 60) + (parts[1] || 0) : null;
    }

    // ---------------------------------------------------------------- DOM reads

    function lanesRoot() {
        return document.getElementById('route-lanes');
    }

    function cardsIn(list) {
        return Array.from(list.children).filter(el => el.classList.contains('assigned-customer'));
    }

    function cellOf(el) {
        return el.closest('.day-cell');
    }

    function laneIsEditable(el) {
        const lane = el.closest('.route-lane');
        return !state.readOnly && !!lane && lane.dataset.archived !== '1';
    }

    /** customerId -> {day: driverId}, read from the stops in the page. */
    function buildWeekMap() {
        const map = new Map();
        const root = lanesRoot();
        if (!root) return map;
        $$('.assigned-customer', root).forEach(card => {
            const cell = cellOf(card);
            const id = card.dataset.customerId;
            if (!map.has(id)) map.set(id, {});
            map.get(id)[cell.dataset.day] = Number(cell.dataset.driverId);
        });
        return map;
    }

    /** One customer's week: per day, the driver, stop number and neighbours. */
    function readWeek(customerId) {
        const week = {};
        const root = lanesRoot();
        if (!root) return week;
        $$('.assigned-customer[data-customer-id="' + Number(customerId) + '"]', root).forEach(card => {
            const cell = cellOf(card);
            const cards = cardsIn(card.parentElement);
            const index = cards.indexOf(card);
            week[cell.dataset.day] = {
                driverId: Number(cell.dataset.driverId),
                card,
                index,
                total: cards.length,
                prev: cards[index - 1] || null,
                next: cards[index + 1] || null,
                arrival: card.dataset.arrival ? Number(card.dataset.arrival) : null
            };
        });
        return week;
    }

    function routeStopData(element) {
        return {
            element,
            id: Number(element.dataset.customerId),
            name: element.dataset.customerName,
            address: element.dataset.address,
            deliverBy: timeToMinutes(element.dataset.deliverBy),
            deliverAfter: timeToMinutes(element.dataset.deliverAfter),
            deliveryMinutes: Number(element.dataset.deliveryTime) || 20
        };
    }

    function getRouteStops(list) {
        return cardsIn(list).map(routeStopData);
    }

    // ---------------------------------------------------------------- URL state

    function stateUrl(overrides) {
        const opts = overrides || {};
        const main = opts.main !== undefined ? Number(opts.main) : state.mainDriverId;
        const shown = opts.shown !== undefined ? opts.shown : state.shown;
        const params = new URLSearchParams();
        params.set('driver_id', String(main));
        const withIds = Array.from(shown).map(Number).filter(id => id !== main && activeDriver(id));
        if (withIds.length) params.set('with', withIds.join(','));
        if (state.viewDay) params.set('day', String(state.viewDay));
        if (state.focusCustomerId) params.set('customer', String(state.focusCustomerId));
        if (state.listFilter !== 'off') params.set('list', state.listFilter);
        if (state.readOnly) params.set('show_archived', '1');
        return 'drivers.php?' + params.toString();
    }

    function syncUrl() {
        try {
            history.replaceState(null, '', stateUrl());
        } catch (e) { /* file:// or sandboxed frames */ }
    }

    // ---------------------------------------------------------------- route presentation

    function updateRoutePresentation(list, exactSchedule) {
        const stops = getRouteStops(list);
        const cell = cellOf(list);
        stops.forEach((stop, index) => {
            stop.element.querySelector('.route-position').textContent = index + 1;
            const up = stop.element.querySelector('[data-move="up"]');
            const down = stop.element.querySelector('[data-move="down"]');
            if (up) up.disabled = index === 0;
            if (down) down.disabled = index === stops.length - 1;
        });

        const count = cell.querySelector('.day-count');
        if (count) {
            count.textContent = fmt(S.stopLimit || ':stops / :limit', { stops: stops.length, limit: maxStops });
            const over = stops.length > maxStops;
            count.classList.toggle('is-over', over);
            count.title = over ? fmt(S.stopLimitOver || '', { limit: maxStops }) : '';
        }
        cell.classList.toggle('is-empty', !stops.length);
        cell.classList.toggle('is-over', stops.length > maxStops);

        const estimate = cell.querySelector('.route-estimate');
        const optimizeButton = cell.querySelector('.optimize-route-btn');
        if (!stops.length) {
            estimate.textContent = '';
            estimate.title = '';
            if (optimizeButton) optimizeButton.disabled = true;
            return;
        }
        if (optimizeButton) optimizeButton.disabled = !laneIsEditable(cell);

        // The routine estimate uses a 10-minute average per leg plus each
        // customer's service time, opening-window waits and the drive back.
        let routineFinish = routeStartMinutes;
        const routineArrivals = [];
        const routineDepartures = [];
        stops.forEach(stop => {
            routineFinish += 10;
            if (stop.deliverAfter !== null && routineFinish < stop.deliverAfter) {
                routineFinish = stop.deliverAfter;
            }
            routineArrivals.push(routineFinish);
            routineFinish += stop.deliveryMinutes;
            routineDepartures.push(routineFinish);
        });
        routineFinish += 10;
        const arrivals = exactSchedule ? exactSchedule.arrivals : routineArrivals;
        const departures = exactSchedule ? exactSchedule.departures : routineDepartures;
        stops.forEach((stop, index) => {
            const card = stop.element;
            card.dataset.arrival = String(Math.round(arrivals[index]));
            card.querySelector('.route-arrival-time').textContent = formatClock(arrivals[index]);
            card.title = fmt(S.arriveLeave, { arrive: formatClock(arrivals[index]), leave: formatClock(departures[index]) });
            const late = stop.deliverBy !== null && arrivals[index] > stop.deliverBy;
            card.classList.toggle('is-late', late);
            const lateFlag = card.querySelector('.stop-late-flag');
            if (lateFlag) {
                lateFlag.hidden = !late;
                lateFlag.title = late ? fmt(S.lateTitle, { time: formatClock(stop.deliverBy) }) : '';
            }
        });
        const estimatedMinutes = exactSchedule ? exactSchedule.totalMinutes : routineFinish - routeStartMinutes;
        estimate.textContent = (exactSchedule ? '' : '≈ ') + formatDuration(estimatedMinutes);
        estimate.title = fmt(exactSchedule ? S.estimateDirections : S.estimateRoutine, {
            time: formatClock(routeStartMinutes + estimatedMinutes)
        });
    }

    function presentAllRoutes() {
        $$('.customer-list').forEach(list => updateRoutePresentation(list, null));
    }

    // ---------------------------------------------------------------- server writes

    async function post(fields) {
        const response = await fetch('drivers.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams(fields).toString(),
            credentials: 'same-origin'
        });
        let result = null;
        try {
            result = await response.json();
        } catch (e) {
            throw new Error(S.errorGeneric);
        }
        if (!response.ok || !result || !result.success) {
            throw new Error((result && result.error) || S.errorGeneric);
        }
        return result;
    }

    function saveRouteOrder(list) {
        const cell = cellOf(list);
        const customerIds = getRouteStops(list).map(stop => stop.id);
        const estimate = cell.querySelector('.route-estimate');
        const previous = routeSaveQueues.get(list) || Promise.resolve();
        const next = previous.catch(() => {}).then(() => {
            estimate.classList.add('saving');
            return post({
                action: 'save_route_order',
                driver_id: cell.dataset.driverId,
                day_of_week: cell.dataset.day,
                customer_ids: JSON.stringify(customerIds)
            });
        }).finally(() => {
            estimate.classList.remove('saving');
        });
        routeSaveQueues.set(list, next);
        return next;
    }

    function completeManualReorder(list) {
        suppressRouteClick = true;
        updateRoutePresentation(list, null);
        saveRouteOrder(list).catch(error => {
            showMessage(error.message, 'error');
            refreshBoard();
        });
        if (state.focusCustomerId) renderFocus();
        setTimeout(() => { suppressRouteClick = false; }, 250);
    }

    function setBusy(busy) {
        state.busy = busy;
        document.body.classList.toggle('drivers-saving', busy);
        $$('#focus-week select').forEach(select => { select.disabled = busy || state.readOnly; });
    }

    /**
     * Put a customer on a driver's day (driverId 0 takes them off that day).
     * insertIndex places them at that stop number; otherwise the server keeps
     * the stop where it was for the same driver, or adds it at the end.
     * restore marks an Undo: the server puts the route row back without
     * seeding standing demand for that day.
     */
    async function assign(customerId, driverId, day, insertIndex, targetList, restore) {
        if (state.readOnly || state.busy) return false;
        let ok = false;
        setBusy(true);
        try {
            const fields = {
                action: 'save_route',
                driver_id: String(driverId),
                customer_id: String(customerId),
                day_of_week: String(day)
            };
            if (restore) fields.restore = '1';
            await post(fields);
            if (driverId > 0 && targetList && insertIndex !== null && insertIndex !== undefined) {
                const ids = cardsIn(targetList)
                    .map(card => Number(card.dataset.customerId))
                    .filter(id => id !== Number(customerId));
                ids.splice(Math.max(0, Math.min(insertIndex, ids.length)), 0, Number(customerId));
                await post({
                    action: 'save_route_order',
                    driver_id: String(driverId),
                    day_of_week: String(day),
                    customer_ids: JSON.stringify(ids)
                });
            }
            showMessage(S.saved, 'success');
            ok = true;
        } catch (error) {
            showMessage(error.message, 'error');
        } finally {
            await refreshBoard();
            setBusy(false);
        }
        return ok;
    }

    async function refreshBoard() {
        try {
            const response = await fetch(stateUrl(), { credentials: 'same-origin', cache: 'no-store' });
            const html = await response.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            $$('[data-swap]').forEach(region => {
                const fresh = doc.getElementById(region.id);
                if (fresh) region.innerHTML = fresh.innerHTML;
            });
        } catch (error) {
            window.location.reload();
            return;
        }
        presentAllRoutes();
        applyLanes();
        applyCollapsedZones();
        applyList();
        applyFocus();
        renderFocus();
    }

    // ---------------------------------------------------------------- optimize

    function directionsForStops(stops, optimizeWaypoints) {
        return new Promise((resolve, reject) => {
            if (typeof google === 'undefined' || !google.maps || !google.maps.DirectionsService) {
                reject(new Error(S.optimizeLoading));
                return;
            }
            const service = new google.maps.DirectionsService();
            service.route({
                origin: bakeryAddress,
                destination: bakeryAddress,
                waypoints: stops.map(stop => ({ location: stop.address, stopover: true })),
                optimizeWaypoints,
                travelMode: google.maps.TravelMode.DRIVING
            }, (result, status) => {
                if (status === 'OK') resolve(result);
                else reject(new Error(fmt(S.optimizeFailed, { status })));
            });
        });
    }

    function calculateRouteSchedule(result, stops) {
        const legs = result.routes[0].legs;
        let currentMinutes = routeStartMinutes;
        const arrivals = [];
        const departures = [];
        stops.forEach((stop, index) => {
            currentMinutes += legs[index].duration.value / 60;
            if (stop.deliverAfter !== null && currentMinutes < stop.deliverAfter) {
                currentMinutes = stop.deliverAfter;
            }
            arrivals.push(currentMinutes);
            currentMinutes += stop.deliveryMinutes;
            departures.push(currentMinutes);
        });
        if (legs[stops.length]) currentMinutes += legs[stops.length].duration.value / 60;
        return {
            totalMinutes: currentMinutes - routeStartMinutes,
            arrivals,
            departures,
            violations: stops.map((stop, index) => ({ stop, index, arrival: arrivals[index] }))
                .filter(item => item.stop.deliverBy !== null && item.arrival > item.stop.deliverBy)
        };
    }

    async function optimizeStandingRoute(button) {
        const cell = cellOf(button);
        const list = cell.querySelector('.customer-list');
        let stops = getRouteStops(list);
        if (!stops.length || !laneIsEditable(cell)) return;
        if (stops.length > 25) {
            showMessage(S.optimizeTooMany, 'error');
            return;
        }
        const missingAddress = stops.find(stop => !stop.address || stop.address.trim().length < 5);
        if (missingAddress) {
            showMessage(fmt(S.optimizeNeedsAddress, { name: missingAddress.name }), 'error');
            return;
        }

        const estimate = cell.querySelector('.route-estimate');
        button.disabled = true;
        button.textContent = S.optimizing;
        estimate.textContent = S.calculating;
        try {
            let result = await directionsForStops(stops, true);
            const optimizedIndexes = result.routes[0].waypoint_order || [];
            if (optimizedIndexes.length === stops.length) {
                stops = optimizedIndexes.map(index => stops[index]);
            }

            // Shortest drive first, then move late deadline stops earlier until
            // the windows are met or the order stops changing.
            const maxAdjustments = Math.min(20, stops.length * 2);
            for (let adjustment = 0; adjustment < maxAdjustments; adjustment++) {
                const schedule = calculateRouteSchedule(result, stops);
                if (!schedule.violations.length) break;
                const violation = schedule.violations
                    .filter(item => item.index > 0)
                    .sort((a, b) => (b.arrival - b.stop.deliverBy) - (a.arrival - a.stop.deliverBy))[0];
                if (!violation) break;
                const reordered = stops.slice();
                const moved = reordered.splice(violation.index, 1)[0];
                reordered.splice(violation.index - 1, 0, moved);
                stops = reordered;
                result = await directionsForStops(stops, false);
            }

            stops.forEach(stop => list.appendChild(stop.element));
            const schedule = calculateRouteSchedule(result, stops);
            updateRoutePresentation(list, schedule);
            await saveRouteOrder(list);
            const note = schedule.violations.length
                ? fmt(S.optimizeWindowsLeft, { count: schedule.violations.length })
                : S.optimizeWindowsMet;
            showMessage(fmt(S.optimizeDone, { count: stops.length, duration: formatDuration(schedule.totalMinutes) }) + ' ' + note, 'success');
            if (state.focusCustomerId) renderFocus();
        } catch (error) {
            updateRoutePresentation(list, null);
            showMessage(error.message, 'error');
        } finally {
            button.disabled = false;
            button.textContent = S.optimize;
        }
    }

    // ---------------------------------------------------------------- lanes and days

    function activeDriverIds() {
        return Object.keys(driversById).map(Number).filter(id => activeDriver(id))
            .sort((a, b) => driversById[a].name.localeCompare(driversById[b].name));
    }

    function dayList(driverId, day) {
        return document.querySelector('.route-lane[data-driver-id="' + Number(driverId) + '"] .day-cell[data-day="' + Number(day) + '"] .customer-list');
    }

    function applyLanes() {
        $$('.route-lane').forEach(lane => {
            lane.hidden = !state.shown.has(Number(lane.dataset.driverId));
        });
        $$('.lane-toggle').forEach(button => {
            button.setAttribute('aria-pressed', state.shown.has(Number(button.dataset.driverId)) ? 'true' : 'false');
        });
        const toggleAll = document.getElementById('lane-toggle-all');
        if (toggleAll) {
            const allShown = activeDriverIds().every(id => state.shown.has(id));
            toggleAll.textContent = allShown ? toggleAll.dataset.only : toggleAll.dataset.all;
        }
        const board = document.getElementById('route-board');
        if (board) board.classList.toggle('multi-lane', state.shown.size > 1);
    }

    function setShown(ids) {
        state.shown = new Set(Array.from(ids).map(Number).filter(id => id === state.mainDriverId || activeDriver(id)));
        state.shown.add(state.mainDriverId);
        applyLanes();
        applyList();
        renderFocus();
        revealFocusedStops();
        syncUrl();
    }

    function applyViewDay() {
        const board = document.getElementById('route-board');
        if (board) {
            board.classList.toggle('day-view', !!state.viewDay);
            board.dataset.viewDay = String(state.viewDay);
        }
        $$('.view-day-btn').forEach(button => {
            button.setAttribute('aria-pressed', Number(button.dataset.day) === state.viewDay ? 'true' : 'false');
        });
    }

    function setViewDay(day) {
        state.viewDay = Number(day) || 0;
        applyViewDay();
        applyList();
        renderFocus();
        revealFocusedStops();
        syncUrl();
    }

    // ---------------------------------------------------------------- customer list

    function applyCollapsedZones() {
        $$('.zone-group').forEach(group => {
            const title = group.querySelector('.zone-group-title');
            const collapsed = !!title && state.collapsedZones.has(title.textContent.trim());
            group.classList.toggle('collapsed', collapsed);
            const header = group.querySelector('.zone-group-header');
            if (header) header.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        });
    }

    function applyList() {
        const weekMap = buildWeekMap();
        const query = normalize(state.search);
        const daysInView = state.viewDay ? [state.viewDay] : DAYS;
        const counts = { off: 0, needs: 0, all: 0 };

        $$('.customer-item').forEach(item => {
            const id = item.dataset.customerId;
            const week = weekMap.get(id) || {};
            const orders = (customersById[id] && customersById[id].orders) || {};
            const onBoard = daysInView.some(day => week[day] && state.shown.has(week[day]));
            // Off these routes on at least one day in view (#221): in the whole
            // week a store on Wednesday stays listed so it can go on Monday; on
            // one day, only stores already on that day drop out.
            const offBoard = !daysInView.every(day => week[day] && state.shown.has(week[day]));
            const needsDriver = daysInView.some(day => orders[day] && !week[day]);
            const matches = !query || normalize(item.dataset.customerName).includes(query);
            if (matches) {
                counts.all++;
                if (offBoard) counts.off++;
                if (needsDriver) counts.needs++;
            }
            // A search finds anyone; the filter applies to an empty search.
            const passes = query
                ? matches
                : state.listFilter === 'all'
                    || (state.listFilter === 'off' && offBoard)
                    || (state.listFilter === 'needs' && needsDriver);
            item.hidden = !passes;
            item.classList.toggle('is-on-board', onBoard);
            $$('.wd', item).forEach(dot => {
                dot.classList.toggle('wd-dim', !!state.viewDay && Number(dot.dataset.day) !== state.viewDay);
            });
        });

        let anyVisible = false;
        $$('.zone-group').forEach(group => {
            const visible = $$('.customer-item', group).filter(item => !item.hidden).length;
            group.hidden = visible === 0;
            anyVisible = anyVisible || visible > 0;
            const count = group.querySelector('.zone-customer-count');
            if (count) count.textContent = countLabel(S.zoneCountOne, S.zoneCountMany, visible);
        });
        const empty = document.getElementById('customer-list-empty');
        if (empty) empty.hidden = anyVisible;

        const filter = document.getElementById('customer-filter');
        if (filter) {
            filter.classList.toggle('is-searching', !!query);
            $$('button[data-filter]', filter).forEach(button => {
                button.setAttribute('aria-pressed', button.dataset.filter === state.listFilter ? 'true' : 'false');
                if (button.dataset.filter === 'off') button.title = state.viewDay ? S.offDayTitle : S.offWeekTitle;
                const badge = button.querySelector('.filter-count');
                if (badge) badge.textContent = String(counts[button.dataset.filter]);
            });
        }
    }

    // ---------------------------------------------------------------- customer focus

    function applyFocus() {
        const id = state.focusCustomerId;
        $$('.is-focused').forEach(el => el.classList.remove('is-focused'));
        if (id) {
            $$('.assigned-customer[data-customer-id="' + id + '"], .customer-item[data-customer-id="' + id + '"]')
                .forEach(el => el.classList.add('is-focused'));
        }
        const page = $('.drivers-page');
        if (page) page.classList.toggle('has-focus', !!id);
        revealFocusedStops();
    }

    /** Scroll each day list that scrolls on its own to the focused customer. */
    function revealFocusedStops() {
        $$('.assigned-customer.is-focused').forEach(card => {
            const list = card.parentElement;
            if (!list || list.scrollHeight <= list.clientHeight + 1) return;
            list.scrollTop = Math.max(0, card.offsetTop - (list.clientHeight - card.offsetHeight) / 2);
        });
    }

    function setFocus(customerId) {
        const id = Number(customerId) || 0;
        state.focusCustomerId = id && customersById[id] ? id : 0;
        applyFocus();
        renderFocus();
        syncUrl();
    }

    function focusMeta(info) {
        const parts = [info.zone];
        if (info.address) parts.push(info.address);
        const after = timeToMinutes(info.deliverAfter);
        const by = timeToMinutes(info.deliverBy);
        if (after !== null) parts.push(fmt(S.windowAfter, { time: formatClock(after) }));
        if (by !== null) parts.push(fmt(S.windowBy, { time: formatClock(by) }));
        parts.push(fmt(S.service, { minutes: info.minutes || 20 }));
        if (!info.active) parts.push(S.inactive);
        return parts.join(' · ');
    }

    function driverOptions(selectedId) {
        let html = '<option value="0"' + (selectedId ? '' : ' selected') + '>' + escapeHtml(S.noDelivery) + '</option>';
        activeDriverIds().forEach(id => {
            html += '<option value="' + id + '"' + (id === selectedId ? ' selected' : '') + '>' + escapeHtml(driversById[id].name) + '</option>';
        });
        if (selectedId && !activeDriver(selectedId)) {
            html += '<option value="' + selectedId + '" selected disabled>' + escapeHtml(driverName(selectedId)) + '</option>';
        }
        return html;
    }

    function renderFocus() {
        const panel = document.getElementById('customer-focus');
        if (!panel) return;
        const id = state.focusCustomerId;
        const info = id ? customersById[id] : null;
        if (!info) {
            panel.hidden = true;
            document.body.style.paddingBottom = '';
            return;
        }

        const week = readWeek(id);
        const orders = info.orders || {};
        document.getElementById('focus-name').textContent = info.name;
        document.getElementById('focus-meta').textContent = focusMeta(info);

        const hiddenDriverIds = [];
        let html = '';
        DAYS.forEach(day => {
            const entry = week[day] || null;
            const hasOrder = !!orders[day];
            const driverId = entry ? entry.driverId : 0;
            const driver = driverId ? driversById[driverId] : null;
            const classes = ['focus-day'];
            if (entry) classes.push('is-routed');
            if (hasOrder && !entry) classes.push('is-missing');
            if (state.viewDay === day) classes.push('is-view-day');
            const style = driver ? ' style="--driver-color: ' + escapeHtml(driver.color) + '"' : '';

            // Only the unusual cases get a tag: an order with no driver, or a
            // stop with no standing order behind it.
            let tag = '';
            const late = !!entry && entry.card.classList.contains('is-late');
            if (late) classes.push('is-late');
            if (hasOrder && !entry) tag = '<span class="focus-tag is-missing">' + escapeHtml(S.missingDriver) + '</span>';
            else if (!hasOrder && entry) tag = '<span class="focus-tag">' + escapeHtml(S.noOrder) + '</span>';
            if (late) tag += '<span class="focus-tag is-late">' + escapeHtml(S.lateTag) + '</span>';

            html += '<div class="' + classes.join(' ') + '"' + style + ' data-day="' + day + '">';
            html += '<div class="focus-day-head"><span class="focus-day-name">' + escapeHtml(dayNames[day]) + '</span>' + tag + '</div>';
            html += '<select class="focus-driver-select" data-day="' + day + '" aria-label="' + escapeHtml(fmt(S.driverFor, { day: dayNames[day] })) + '"'
                + (state.readOnly || state.busy ? ' disabled' : '') + '>' + driverOptions(driverId) + '</select>';
            if (entry) {
                const where = fmt(S.stopOf, { n: entry.index + 1, total: entry.total })
                    + (entry.arrival !== null ? ' · ' + fmt(S.arrive, { time: formatClock(entry.arrival) }) : '');
                html += '<button type="button" class="focus-jump" data-day="' + day + '">' + escapeHtml(where) + '</button>';
                const neighbours = [
                    entry.prev ? fmt(S.after, { name: entry.prev.dataset.customerName }) : S.firstStop,
                    entry.next ? fmt(S.before, { name: entry.next.dataset.customerName }) : S.lastStop
                ];
                html += '<div class="focus-neighbours">' + neighbours.map(text => '<span>' + escapeHtml(text) + '</span>').join('') + '</div>';
                if (!state.shown.has(driverId) && activeDriver(driverId)) {
                    hiddenDriverIds.push(driverId);
                    html += '<button type="button" class="btn-link focus-show-lane" data-driver-id="' + driverId + '">'
                        + escapeHtml(fmt(S.showLane, { name: driver.name })) + '</button>';
                }
            }
            html += '</div>';
        });
        document.getElementById('focus-week').innerHTML = html;

        const showButton = document.getElementById('focus-show-drivers');
        const uniqueHidden = Array.from(new Set(hiddenDriverIds));
        if (uniqueHidden.length) {
            showButton.hidden = false;
            showButton.dataset.driverIds = uniqueHidden.join(',');
            showButton.textContent = fmt(S.showDrivers, { names: uniqueHidden.map(did => driversById[did].name).join(', ') });
        } else {
            showButton.hidden = true;
            showButton.dataset.driverIds = '';
        }

        panel.hidden = false;
        document.body.style.paddingBottom = (panel.offsetHeight + 16) + 'px';
    }

    function jumpToDay(day) {
        const entry = readWeek(state.focusCustomerId)[day];
        if (!entry) return;
        if (!state.shown.has(entry.driverId)) {
            setShown(new Set([...state.shown, entry.driverId]));
        }
        if (state.viewDay && state.viewDay !== Number(day)) setViewDay(day);
        entry.card.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
        entry.card.classList.remove('flash');
        void entry.card.offsetWidth;
        entry.card.classList.add('flash');
    }

    // ---------------------------------------------------------------- remove and move

    /**
     * Take a store off a driver's day, then offer Undo. Undo puts it back on
     * the same driver and day at the same stop number, through save_route and
     * save_route_order like any other placement, marked restore so the day's
     * standing demand is left as it was.
     */
    function removeStop(card) {
        if (!laneIsEditable(card)) return;
        const cell = cellOf(card);
        const customerId = Number(card.dataset.customerId);
        const driverId = Number(cell.dataset.driverId);
        const day = Number(cell.dataset.day);
        const index = cardsIn(card.parentElement).indexOf(card);
        const name = card.dataset.customerName || '';
        assign(customerId, 0, day).then(ok => {
            if (!ok || !driverId) return;
            showMessage(fmt(S.removedUndo, { name, day: dayNames[day] || day }), 'success', {
                label: S.undo,
                run: () => {
                    const list = document.querySelector('.day-cell[data-driver-id="' + driverId + '"][data-day="' + day + '"] .customer-list');
                    assign(customerId, driverId, day, list ? index : null, list, true);
                }
            });
        });
    }

    // The x needs two taps: the first arms it and shows "Remove?", the second removes.
    let armedDelete = null;
    let armedTimer = null;
    function disarmDelete() {
        clearTimeout(armedTimer);
        if (armedDelete) {
            armedDelete.classList.remove('is-armed');
            armedDelete.textContent = '\u00d7';
            if (armedDelete.dataset.ariaIdle) armedDelete.setAttribute('aria-label', armedDelete.dataset.ariaIdle);
        }
        armedDelete = null;
    }

    function tapDelete(button) {
        const card = button.closest('.assigned-customer');
        if (!card || !laneIsEditable(card) || state.busy) return;
        if (armedDelete === button) {
            disarmDelete();
            removeStop(card);
            return;
        }
        disarmDelete();
        armedDelete = button;
        button.classList.add('is-armed');
        button.textContent = S.removeArm || '\u00d7';
        // aria-label wins over the text, so say the armed state there too.
        button.dataset.ariaIdle = button.getAttribute('aria-label') || '';
        if (S.removeArm) button.setAttribute('aria-label', S.removeArm + ' ' + (button.dataset.ariaIdle || ''));
        armedTimer = setTimeout(disarmDelete, 4000);
    }

    function moveWithButton(button) {
        const item = button.closest('.assigned-customer');
        if (!laneIsEditable(item)) return;
        const list = item.parentElement;
        const sibling = button.dataset.move === 'up' ? item.previousElementSibling : item.nextElementSibling;
        if (!sibling) return;
        if (button.dataset.move === 'up') list.insertBefore(item, sibling);
        else list.insertBefore(sibling, item);
        completeManualReorder(list);
    }

    // ---------------------------------------------------------------- drag and drop

    function clearDropMarks() {
        $$('.drag-over').forEach(el => el.classList.remove('drag-over'));
        $$('.route-drop-target').forEach(el => el.classList.remove('route-drop-target'));
        $$('.drop-before').forEach(el => el.classList.remove('drop-before'));
        $$('.drop-at-end').forEach(el => el.classList.remove('drop-at-end'));
    }

    function dropIndex(list, clientY, excludeId) {
        const cards = cardsIn(list).filter(card => card.dataset.customerId !== String(excludeId));
        for (let i = 0; i < cards.length; i++) {
            const rect = cards[i].getBoundingClientRect();
            if (clientY < rect.top + rect.height / 2) return { index: i, before: cards[i] };
        }
        return { index: cards.length, before: null };
    }

    function listOrderKey(list) {
        return cardsIn(list).map(card => card.dataset.customerId).join(',');
    }

    document.addEventListener('dragstart', event => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const card = target.closest('.assigned-customer');
        if (card) {
            if (!laneIsEditable(card) || handleDragActive) { event.preventDefault(); return; }
            drag = {
                kind: 'stop',
                el: card,
                customerId: card.dataset.customerId,
                fromList: card.parentElement,
                startOrder: listOrderKey(card.parentElement),
                day: Number(cellOf(card).dataset.day),
                driverId: Number(cellOf(card).dataset.driverId)
            };
            card.classList.add('route-dragging');
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', card.dataset.customerId);
            return;
        }
        const chip = target.closest('.customer-item');
        if (chip) {
            if (state.readOnly) { event.preventDefault(); return; }
            drag = { kind: 'customer', el: chip, customerId: chip.dataset.customerId };
            chip.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'copyMove';
            event.dataTransfer.setData('text/plain', chip.dataset.customerId);
        }
    });

    document.addEventListener('dragover', event => {
        if (!drag) return;
        const target = event.target instanceof Element ? event.target : null;
        const cell = target ? target.closest('.day-cell') : null;
        if (!cell || !laneIsEditable(cell)) return;
        const list = cell.querySelector('.customer-list');
        const day = Number(cell.dataset.day);

        if (drag.kind === 'stop' && list === drag.fromList) {
            // Same day, same driver: reorder live, as before.
            event.preventDefault();
            const over = target.closest('.assigned-customer');
            if (!over || over === drag.el) return;
            $$('.route-drop-target').forEach(el => el.classList.remove('route-drop-target'));
            over.classList.add('route-drop-target');
            const rect = over.getBoundingClientRect();
            list.insertBefore(drag.el, event.clientY > rect.top + rect.height / 2 ? over.nextSibling : over);
            return;
        }
        // Another driver: only the same weekday (that is a move, not a copy).
        if (drag.kind === 'stop' && day !== drag.day) return;

        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        $$('.drag-over').forEach(el => { if (el !== cell) el.classList.remove('drag-over'); });
        cell.classList.add('drag-over');
        const spot = dropIndex(list, event.clientY, drag.customerId);
        $$('.drop-before').forEach(el => { if (el !== spot.before) el.classList.remove('drop-before'); });
        list.classList.toggle('drop-at-end', !spot.before);
        if (spot.before) spot.before.classList.add('drop-before');
    });

    document.addEventListener('dragleave', event => {
        const target = event.target instanceof Element ? event.target : null;
        const cell = target ? target.closest('.day-cell') : null;
        if (cell && !(event.relatedTarget instanceof Node && cell.contains(event.relatedTarget))) {
            cell.classList.remove('drag-over');
            $$('.drop-before', cell).forEach(el => el.classList.remove('drop-before'));
            $$('.drop-at-end', cell).forEach(el => el.classList.remove('drop-at-end'));
        }
    });

    document.addEventListener('drop', event => {
        if (!drag) return;
        const target = event.target instanceof Element ? event.target : null;
        const cell = target ? target.closest('.day-cell') : null;
        if (!cell || !laneIsEditable(cell)) return;
        event.preventDefault();
        const current = drag;
        const list = cell.querySelector('.customer-list');
        const day = Number(cell.dataset.day);
        const driverId = Number(cell.dataset.driverId);
        const spot = dropIndex(list, event.clientY, current.customerId);
        clearDropMarks();
        current.el.classList.remove('route-dragging', 'is-dragging');
        drag = null;

        if (current.kind === 'stop' && list === current.fromList) {
            if (listOrderKey(list) !== current.startOrder) completeManualReorder(list);
            return;
        }
        if (current.kind === 'stop' && day !== current.day) return;

        const existing = readWeek(current.customerId)[day];
        if (existing && existing.driverId === driverId) {
            // Already on this driver's day: just show where.
            setFocus(current.customerId);
            jumpToDay(day);
            return;
        }
        if (current.kind === 'customer' && existing) {
            const info = customersById[current.customerId] || {};
            const ok = window.confirm(fmt(S.moveConfirm, {
                customer: info.name || '',
                driver: driverName(existing.driverId),
                day: dayNames[day],
                target: driverName(driverId)
            }));
            if (!ok) return;
        }
        assign(current.customerId, driverId, day, spot.index, list);
    });

    document.addEventListener('dragend', () => {
        if (!drag) return;
        const current = drag;
        drag = null;
        clearDropMarks();
        current.el.classList.remove('route-dragging', 'is-dragging');
        // A live reorder that ended outside the list still counts.
        if (current.kind === 'stop' && current.el.parentElement === current.fromList
            && listOrderKey(current.fromList) !== current.startOrder) {
            completeManualReorder(current.fromList);
        }
    });

    // Pointer events make the drag handle work with a finger, mouse, or pen
    // (reorder within the same day). Dragging the rest of the card uses the
    // browser's drag and drop, which can also move a stop to another driver.
    document.addEventListener('pointerdown', event => {
        const handle = event.target instanceof Element ? event.target.closest('.route-drag-handle') : null;
        if (!handle || event.button > 0) return;
        const item = handle.closest('.assigned-customer');
        if (!laneIsEditable(item)) return;
        const list = item.parentElement;
        const startOrder = listOrderKey(list);
        const pointerId = event.pointerId;
        handleDragActive = true;
        item.classList.add('route-dragging');
        event.preventDefault();

        // Listen on the window: moving the card in the list drops any pointer
        // capture on the handle, so the handle alone would miss the release.
        const onMove = moveEvent => {
            if (moveEvent.pointerId !== pointerId) return;
            moveEvent.preventDefault();
            const under = document.elementFromPoint(moveEvent.clientX, moveEvent.clientY);
            const over = under ? under.closest('.assigned-customer') : null;
            if (!over || over === item || over.parentElement !== list) return;
            const rect = over.getBoundingClientRect();
            list.insertBefore(item, moveEvent.clientY > rect.top + rect.height / 2 ? over.nextSibling : over);
            $$('.route-drop-target').forEach(el => el.classList.remove('route-drop-target'));
            over.classList.add('route-drop-target');
        };
        const onEnd = endEvent => {
            if (endEvent.pointerId !== pointerId) return;
            handleDragActive = false;
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', onEnd);
            window.removeEventListener('pointercancel', onEnd);
            item.classList.remove('route-dragging');
            $$('.route-drop-target').forEach(el => el.classList.remove('route-drop-target'));
            if (listOrderKey(list) !== startOrder) completeManualReorder(list);
        };
        window.addEventListener('pointermove', onMove, { passive: false });
        window.addEventListener('pointerup', onEnd);
        window.addEventListener('pointercancel', onEnd);
    });

    // ---------------------------------------------------------------- clicks

    document.addEventListener('click', event => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;

        const mainLink = target.closest('a[data-main-link]');
        if (mainLink) {
            const newMain = Number(mainLink.dataset.driverId || mainLink.closest('[data-driver-id]').dataset.driverId);
            if (!newMain || event.metaKey || event.ctrlKey || event.shiftKey) return;
            event.preventDefault();
            const shown = new Set(state.shown);
            if (mainLink.dataset.mainLink === 'sidebar') shown.delete(state.mainDriverId);
            shown.add(newMain);
            window.location.href = stateUrl({ main: newMain, shown });
            return;
        }

        const deleteButton = target.closest('.delete-customer');
        if (deleteButton) {
            event.preventDefault();
            tapDelete(deleteButton);
            return;
        }
        if (armedDelete) disarmDelete();
        const moveButton = target.closest('.route-move-btn');
        if (moveButton) {
            event.preventDefault();
            moveWithButton(moveButton);
            return;
        }
        if (target.closest('.route-drag-handle')) return;

        const card = target.closest('.assigned-customer');
        if (card) {
            if (suppressRouteClick) return;
            const id = Number(card.dataset.customerId);
            setFocus(state.focusCustomerId === id ? 0 : id);
            return;
        }
        const chip = target.closest('.customer-item');
        if (chip) {
            const id = Number(chip.dataset.customerId);
            setFocus(state.focusCustomerId === id ? 0 : id);
            return;
        }

        const optimize = target.closest('.optimize-route-btn');
        if (optimize) {
            optimizeStandingRoute(optimize);
            return;
        }
        const dayButton = target.closest('.view-day-btn');
        if (dayButton) {
            setViewDay(dayButton.dataset.day);
            return;
        }
        const laneToggle = target.closest('.lane-toggle');
        if (laneToggle && !laneToggle.disabled) {
            const id = Number(laneToggle.dataset.driverId);
            const shown = new Set(state.shown);
            if (shown.has(id)) shown.delete(id); else shown.add(id);
            setShown(shown);
            return;
        }
        if (target.closest('#lane-toggle-all')) {
            const all = activeDriverIds();
            setShown(all.every(id => state.shown.has(id)) ? [state.mainDriverId] : all);
            return;
        }
        const laneHide = target.closest('.lane-hide');
        if (laneHide) {
            const shown = new Set(state.shown);
            shown.delete(Number(laneHide.dataset.driverId));
            setShown(shown);
            return;
        }
        const filterButton = target.closest('#customer-filter button[data-filter]');
        if (filterButton) {
            state.listFilter = filterButton.dataset.filter;
            if (state.search) {
                state.search = '';
                const search = document.getElementById('customer-search');
                if (search) search.value = '';
            }
            applyList();
            syncUrl();
            return;
        }
        const zoneHeader = target.closest('.zone-group-header');
        if (zoneHeader) {
            const group = zoneHeader.closest('.zone-group');
            const title = group.querySelector('.zone-group-title').textContent.trim();
            if (state.collapsedZones.has(title)) state.collapsedZones.delete(title);
            else state.collapsedZones.add(title);
            applyCollapsedZones();
            return;
        }

        if (target.closest('#focus-close')) {
            setFocus(0);
            return;
        }
        const showDrivers = target.closest('#focus-show-drivers');
        if (showDrivers) {
            const ids = (showDrivers.dataset.driverIds || '').split(',').map(Number).filter(Boolean);
            setShown(new Set([...state.shown, ...ids]));
            return;
        }
        const showLane = target.closest('.focus-show-lane');
        if (showLane) {
            setShown(new Set([...state.shown, Number(showLane.dataset.driverId)]));
            return;
        }
        const jump = target.closest('.focus-jump');
        if (jump) {
            jumpToDay(Number(jump.dataset.day));
        }
    });

    document.addEventListener('change', event => {
        const select = event.target instanceof Element ? event.target.closest('.focus-driver-select') : null;
        if (!select || !state.focusCustomerId) return;
        const driverId = Number(select.value);
        const day = Number(select.dataset.day);
        // A new driver gets the stop at the end of the day as it is shown.
        // Saving that order also fixes days whose stops never had one.
        const list = driverId ? dayList(driverId, day) : null;
        const endIndex = list ? cardsIn(list).filter(card => Number(card.dataset.customerId) !== state.focusCustomerId).length : null;
        assign(state.focusCustomerId, driverId, day, endIndex, list);
    });

    document.addEventListener('keydown', event => {
        const chip = event.target instanceof Element ? event.target.closest('.customer-item') : null;
        if (chip && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            chip.click();
            return;
        }
        if (event.key === 'Escape' && state.focusCustomerId) {
            const modalOpen = $$('.modal').some(modal => modal.style.display === 'block');
            if (!modalOpen) setFocus(0);
        }
    });

    const search = document.getElementById('customer-search');
    if (search) {
        search.addEventListener('input', () => {
            state.search = search.value;
            applyList();
        });
    }

    window.addEventListener('resize', () => {
        const panel = document.getElementById('customer-focus');
        if (panel && !panel.hidden) document.body.style.paddingBottom = (panel.offsetHeight + 16) + 'px';
    });

    // ---------------------------------------------------------------- driver records

    let isEditDriverMode = false;

    window.openDriverModal = function (id, name) {
        isEditDriverMode = !!id;
        document.getElementById('driverModalTitle').textContent = isEditDriverMode ? S.modalEdit : S.modalAdd;
        document.getElementById('driverSubmitBtn').textContent = isEditDriverMode ? S.update : S.create;
        document.getElementById('driverId').value = id || '';
        document.getElementById('driverName').value = name || '';
        document.getElementById('driverModal').style.display = 'block';
        document.getElementById('driverName').focus();
    };

    window.closeDriverModal = function () {
        document.getElementById('driverModal').style.display = 'none';
    };

    const driverForm = document.getElementById('driverForm');
    if (driverForm) {
        driverForm.addEventListener('submit', async function (event) {
            event.preventDefault();
            const formData = new FormData(this);
            formData.append('action', isEditDriverMode ? 'update' : 'create');
            try {
                const response = await fetch('drivers.php', { method: 'POST', body: formData });
                const result = await response.json();
                if (result.success) {
                    showMessage(result.message, 'success');
                    window.closeDriverModal();
                    setTimeout(() => {
                        window.location.href = isEditDriverMode
                            ? stateUrl()
                            : 'drivers.php?driver_id=' + result.id;
                    }, 600);
                } else {
                    showMessage(result.error || S.errorGeneric, 'error');
                }
            } catch (err) {
                showMessage(err.message, 'error');
            }
        });
    }

    async function driverAction(action, id, then) {
        const formData = new FormData();
        formData.append('action', action);
        formData.append('id', id);
        try {
            const response = await fetch('drivers.php', { method: 'POST', body: formData });
            const result = await response.json();
            if (result.success) {
                showMessage(result.message, 'success');
                setTimeout(() => { window.location.href = then; }, 600);
            } else {
                showMessage(result.error || S.errorGeneric, 'error');
            }
        } catch (err) {
            showMessage(err.message, 'error');
        }
    }

    window.deleteDriver = function (id, name) {
        if (!window.confirm(fmt(S.deleteConfirm, { name }))) return;
        driverAction('delete', id, 'drivers.php');
    };

    let pendingArchiveId = 0;

    function closeArchiveWarning() {
        const panel = document.getElementById('archive-warning');
        if (panel) panel.hidden = true;
        pendingArchiveId = 0;
    }

    window.archiveDriver = function (id, name) {
        const panel = document.getElementById('archive-warning');
        const hold = holds[id] || holds[String(id)] || { stores: 0, days: 0 };
        const stores = Number(hold.stores) || 0;
        const days = Number(hold.days) || 0;
        if (!panel) {
            driverAction('archive', id, 'drivers.php');
            return;
        }
        pendingArchiveId = Number(id) || 0;
        const body = document.getElementById('archive-warning-body');
        const holdLine = document.getElementById('archive-warning-hold');
        const link = document.getElementById('archive-warning-link');
        if (body) body.textContent = fmt(S.archiveConfirm, { name });
        if (holdLine) {
            holdLine.hidden = false;
            holdLine.textContent = stores > 0
                ? fmt(S.archiveHolds, { name: name, stores: stores, days: days })
                : fmt(S.archiveHoldsNone, { name: name });
        }
        if (link) {
            if (stores > 0) {
                link.hidden = false;
                link.href = 'standing_routes.php?view=board&driver_id=' + pendingArchiveId;
                link.textContent = S.archiveReview || link.textContent;
            } else {
                link.hidden = true;
            }
        }
        panel.hidden = false;
        const go = document.getElementById('archive-warning-go');
        if (go) go.focus();
    };

    const archiveCancel = document.getElementById('archive-warning-cancel');
    if (archiveCancel) archiveCancel.addEventListener('click', closeArchiveWarning);
    const archiveGo = document.getElementById('archive-warning-go');
    if (archiveGo) {
        archiveGo.addEventListener('click', function () {
            const id = pendingArchiveId;
            closeArchiveWarning();
            if (id > 0) driverAction('archive', id, 'drivers.php');
        });
    }
    const archivePanel = document.getElementById('archive-warning');
    if (archivePanel) {
        archivePanel.addEventListener('sf:overlay-close', closeArchiveWarning);
        archivePanel.addEventListener('click', function (event) {
            if (event.target === archivePanel) closeArchiveWarning();
        });
    }

    window.unarchiveDriver = function (id) {
        driverAction('unarchive', id, 'drivers.php?driver_id=' + id);
    };

    window.toggleArchivedSection = function (button) {
        const list = document.getElementById('archivedDriverList');
        const expanded = list.style.display !== 'none';
        list.style.display = expanded ? 'none' : 'block';
        button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
        button.querySelector('.archived-arrow').textContent = expanded ? '▼' : '▲';
    };

    let messageTimer = null;
    function showMessage(message, type, action) {
        const bar = document.getElementById('messageBar');
        if (!bar) return;
        document.getElementById('messageText').textContent = message;
        const oldAction = bar.querySelector('.message-action');
        if (oldAction) oldAction.parentNode.removeChild(oldAction);
        if (action && typeof action.run === 'function') {
            const actionButton = document.createElement('button');
            actionButton.type = 'button';
            actionButton.className = 'message-action';
            actionButton.textContent = action.label || '';
            actionButton.addEventListener('click', () => {
                clearTimeout(messageTimer);
                bar.style.display = 'none';
                if (actionButton.parentNode) actionButton.parentNode.removeChild(actionButton);
                action.run();
            });
            bar.appendChild(actionButton);
        }
        bar.className = 'message-bar ' + type;
        bar.style.display = 'block';
        if (window.BakeryUI && typeof window.BakeryUI.enhanceToast === 'function') {
            window.BakeryUI.enhanceToast(bar);
        }
        clearTimeout(messageTimer);
        messageTimer = setTimeout(() => { bar.style.display = 'none'; }, action ? 10000 : (type === 'error' ? 6000 : 2500));
    }

    window.addEventListener('click', event => {
        if (event.target === document.getElementById('driverModal')) window.closeDriverModal();
    });

    // Stops with no place in their route: place them from the driver's recent routes.
    const orderFillButton = document.querySelector('[data-order-fill-run]');
    if (orderFillButton) {
        const orderFillStatus = document.querySelector('[data-order-fill-status]');
        orderFillButton.addEventListener('click', async () => {
            if (!window.confirm(S.orderFillConfirm)) return;
            orderFillButton.disabled = true;
            if (orderFillStatus) orderFillStatus.textContent = S.orderFillWorking;
            try {
                const result = await post({ action: 'fill_route_order' });
                if (orderFillStatus) {
                    orderFillStatus.textContent = String(S.orderFillDone || '')
                        .replace(':stops', String(result.stops || 0))
                        .replace(':routes', String(result.routes || 0));
                }
                window.setTimeout(() => window.location.reload(), 900);
            } catch (error) {
                orderFillButton.disabled = false;
                if (orderFillStatus) orderFillStatus.textContent = '';
                showMessage(error.message || S.errorGeneric, 'error');
            }
        });
    }

    // ---------------------------------------------------------------- start

    try { localStorage.removeItem('preserveFilterDay'); } catch (e) { /* private mode */ }
    if (state.mainDriverId) state.shown.add(state.mainDriverId);
    presentAllRoutes();
    applyLanes();
    applyViewDay();
    applyList();
    if (state.focusCustomerId && !customersById[state.focusCustomerId]) state.focusCustomerId = 0;
    applyFocus();
    renderFocus();
}());
