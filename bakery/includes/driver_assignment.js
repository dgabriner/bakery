/* Driver Assignment board.
 * One script for the dated route board: date picking, moving stops between
 * drivers (Move menu, drag and drop, several at once), reordering, undo,
 * and a quiet refresh after each save instead of a full page reload.
 */
var CFG = window.__DRIVER_ASSIGNMENT__ || {};

// Kept for the modals below (edit, optimize, add stop).
var currentDriverId = null;
var currentAssignments = [];
var map = null;
var directionsService = null;
var directionsRenderer = null;
var geocoder = null;
var markers = [];
var bakeryAddress = '484 5th Street, San Francisco, CA';

/* ------------------------------------------------------------------ */
/* Small helpers                                                       */
/* ------------------------------------------------------------------ */

function daText(key, params) {
    var text = String((CFG.text || {})[key] || key);
    Object.keys(params || {}).forEach(function (name) {
        text = text.split(':' + name).join(String(params[name]));
    });
    return text;
}

function escapeRouteHtml(value) {
    return window.BakeryUI.escapeHtml(value);
}

function daStopsLabel(count) {
    return count === 1 ? daText('stops_one') : daText('stops_many', { count: count });
}

function daPost(params) {
    var body = new URLSearchParams();
    Object.keys(params).forEach(function (key) {
        var value = params[key];
        if (value === undefined || value === null) {
            return;
        }
        body.append(key, typeof value === 'object' ? JSON.stringify(value) : String(value));
    });
    return fetch('driver_assignment.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
        credentials: 'same-origin'
    }).then(function (response) {
        return response.text().then(function (text) {
            var data = null;
            try {
                data = JSON.parse(text);
            } catch (e) {
                data = null;
            }
            if (!data) {
                if (response.redirected && /login\.php/.test(response.url || '')) {
                    throw new Error(daText('signed_out'));
                }
                throw new Error(response.ok ? 'Unexpected reply from the server' : ('HTTP ' + response.status));
            }
            if (!response.ok && !data.needs_restore && !data.requires_delivered_confirmation) {
                throw new Error(data.error || data.message || ('HTTP ' + response.status));
            }
            return data;
        });
    });
}

function daDriverName(driverId) {
    var match = (CFG.drivers || []).find(function (d) { return Number(d.id) === Number(driverId); });
    if (match) {
        return match.name;
    }
    var section = document.querySelector('.driver-section[data-driver-id="' + driverId + '"]');
    return section ? (section.getAttribute('data-driver-name') || '') : '';
}

function daList(driverId) {
    return document.querySelector('.da-stops[data-driver-id="' + driverId + '"]');
}

function daStops(list) {
    return list ? Array.from(list.querySelectorAll(':scope > .da-stop')) : [];
}

function daStopCount(driverId) {
    return daStops(daList(driverId)).length;
}

function daStopLimitLine(name, stops) {
    var limit = parseInt(CFG.maxStops, 10) || 15;
    if (!(stops > limit)) {
        return '';
    }
    return String(CFG.stopLimitPattern || '__NAME__: __STOPS__ stops, limit __LIMIT__')
        .replace('__NAME__', name)
        .replace('__STOPS__', String(stops))
        .replace('__LIMIT__', String(limit));
}

function daClock(totalMinutes) {
    var minutesInDay = ((Math.round(totalMinutes) % 1440) + 1440) % 1440;
    var hours24 = Math.floor(minutesInDay / 60);
    var hours12 = hours24 % 12 || 12;
    var meridiem = (CFG.meridiem || ['AM', 'PM'])[hours24 >= 12 ? 1 : 0];
    return hours12 + ':' + String(minutesInDay % 60).padStart(2, '0') + ' ' + meridiem;
}

function daTimeString(totalMinutes) {
    var minutesInDay = ((Math.round(totalMinutes) % 1440) + 1440) % 1440;
    return String(Math.floor(minutesInDay / 60)).padStart(2, '0') + ':' + String(minutesInDay % 60).padStart(2, '0');
}

function daHaversineMinutes(a, b) {
    var lat1 = parseFloat(a.lat), lng1 = parseFloat(a.lng), lat2 = parseFloat(b.lat), lng2 = parseFloat(b.lng);
    var mph = Number(CFG.speedMph) || 0;
    if (![lat1, lng1, lat2, lng2].every(Number.isFinite) || mph <= 0) {
        return null;
    }
    if ((Math.abs(lat1) < 1e-6 && Math.abs(lng1) < 1e-6) || (Math.abs(lat2) < 1e-6 && Math.abs(lng2) < 1e-6)) {
        return null;
    }
    var rad = Math.PI / 180;
    var dLat = (lat2 - lat1) * rad;
    var dLng = (lng2 - lng1) * rad;
    var h = Math.pow(Math.sin(dLat / 2), 2) + Math.cos(lat1 * rad) * Math.cos(lat2 * rad) * Math.pow(Math.sin(dLng / 2), 2);
    var miles = 3958.8 * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(Math.max(0, 1 - h)));
    if (miles < 0.05) {
        return 1;
    }
    return Math.max(1, Math.round(miles / mph * 60));
}

/**
 * Arrival times for a route in its on-screen order, the same way the server
 * projects them: no drive to the first stop, then drive + time at each store.
 * A drive between the same two stores reuses the server's minutes.
 */
function daSchedule(list) {
    var section = list ? list.closest('.driver-section') : null;
    var clock = section ? (parseInt(section.getAttribute('data-start'), 10) || Number(CFG.routeStart) || 400) : (Number(CFG.routeStart) || 400);
    var previous = null;
    return daStops(list).map(function (stop) {
        var data = stop.dataset;
        var drive = 0;
        if (previous) {
            if (String(data.prev || '0') === String(previous.dataset.customerId) && Number(data.drive) > 0) {
                drive = Number(data.drive);
            } else {
                var straight = daHaversineMinutes(previous.dataset, data);
                drive = straight !== null ? straight : Math.max(1, Number(CFG.defaultDrive) || 10);
            }
        }
        clock += drive;
        var arrival = clock;
        clock += Math.max(0, Number(data.service) || 0);
        previous = stop;
        return arrival;
    });
}

function daRenumber(list) {
    if (!list) {
        return;
    }
    var stops = daStops(list);
    stops.forEach(function (stop, index) {
        var num = stop.querySelector('.da-stop-num');
        if (num) {
            num.textContent = String(index + 1);
        }
    });
    list.classList.toggle('is-empty', stops.length === 0);
    var driverId = list.getAttribute('data-driver-id');
    document.querySelectorAll('[data-da-count="' + driverId + '"]').forEach(function (el) {
        el.textContent = String(stops.length);
    });
}

function daShowLimit(driverId, extra) {
    var line = daStopLimitLine(daDriverName(driverId), daStopCount(driverId) + (extra || 0));
    if (line) {
        daToast(line, { type: 'warn' });
    }
}

/* ------------------------------------------------------------------ */
/* Toasts with Undo                                                    */
/* ------------------------------------------------------------------ */

function daToast(message, options) {
    options = options || {};
    var host = document.getElementById('da-toasts');
    if (!host) {
        window.alert(message);
        return null;
    }
    var toast = document.createElement('div');
    toast.className = 'da-toast da-toast-' + (options.type || 'success');
    toast.setAttribute('role', options.type === 'error' ? 'alert' : 'status');
    var text = document.createElement('span');
    text.className = 'da-toast-text';
    text.textContent = message;
    toast.appendChild(text);
    if (typeof options.undo === 'function') {
        var undo = document.createElement('button');
        undo.type = 'button';
        undo.className = 'da-toast-undo';
        undo.textContent = daText('undo');
        undo.addEventListener('click', function () {
            toast.remove();
            options.undo();
        });
        toast.appendChild(undo);
    }
    var close = document.createElement('button');
    close.type = 'button';
    close.className = 'da-toast-close';
    close.setAttribute('aria-label', daText('close'));
    close.innerHTML = '&times;';
    close.addEventListener('click', function () { toast.remove(); });
    toast.appendChild(close);
    host.appendChild(toast);
    while (host.children.length > 4) {
        host.removeChild(host.firstChild);
    }
    if (options.type !== 'error') {
        window.setTimeout(function () { toast.remove(); }, options.undo ? 12000 : 6000);
    }
    return toast;
}

function daFail(error) {
    if (error && error.message === 'cancelled') {
        return;
    }
    console.error(error);
    daToast(daText('failed', { error: (error && error.message) || String(error) }), { type: 'error' });
}

function daBusy(on) {
    document.body.classList.toggle('da-is-busy', !!on);
}

/* ------------------------------------------------------------------ */
/* Quiet refresh: re-read this page and swap the board in place        */
/* ------------------------------------------------------------------ */

function daCleanUrl() {
    var url = new URL(window.location.href);
    ['flash', 'msg', 'route_load', 'board'].forEach(function (key) { url.searchParams.delete(key); });
    return url;
}

function daRefresh() {
    var url = daCleanUrl();
    url.searchParams.set('board', 'json');
    var scrollY = window.scrollY;
    return fetch(url.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' } })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        })
        .then(function (data) {
            if (!data || !data.html || !data.config) {
                throw new Error('refresh');
            }
            var wrap = document.createElement('div');
            wrap.innerHTML = data.html;
            var root = wrap.querySelector('#da-board-root');
            if (!root) {
                throw new Error('refresh');
            }
            document.getElementById('da-board-root').replaceWith(root);
            var selectedDay = document.querySelector('.da-week-day.is-selected .da-week-stops');
            if (selectedDay && data.week_stops_label) {
                selectedDay.textContent = data.week_stops_label;
            }
            var configNode = document.getElementById('da-config');
            if (configNode) {
                configNode.textContent = JSON.stringify(data.config);
            }
            CFG = window.__DRIVER_ASSIGNMENT__ = data.config;
            daApplyCollapsed();
            daApplySearch();
            daUpdateSelection();
            window.scrollTo(0, scrollY);
        })
        .catch(function (error) {
            console.error('Driver assignment refresh failed', error);
            daToast(daText('refresh_failed'), { type: 'warn' });
        });
}

/* ------------------------------------------------------------------ */
/* Driver picker (the Move menu)                                       */
/* ------------------------------------------------------------------ */

var daPickerState = null;

function daClosePicker() {
    var picker = document.getElementById('da-picker');
    if (picker) {
        picker.hidden = true;
        picker.innerHTML = '';
    }
    if (daPickerState && daPickerState.anchor && document.body.contains(daPickerState.anchor)) {
        daPickerState.anchor.setAttribute('aria-expanded', 'false');
        if (daPickerState.returnFocus) {
            daPickerState.anchor.focus();
        }
    }
    daPickerState = null;
}

/**
 * options: { title, currentDriverId, onPick(driverId) }
 */
function daOpenPicker(anchor, options) {
    if (daPickerState && anchor && daPickerState.anchor === anchor) {
        // A second press on the same button closes the menu.
        daClosePicker();
        return;
    }
    daClosePicker();
    document.querySelectorAll('details.da-menu[open]').forEach(function (d) { d.open = false; });
    var picker = document.getElementById('da-picker');
    if (!picker) {
        return;
    }
    var current = Number(options.currentDriverId || 0);
    var html = '<div class="da-picker-title">' + escapeRouteHtml(options.title) + '</div><div class="da-picker-list">';
    (CFG.drivers || []).forEach(function (driver) {
        var id = Number(driver.id);
        var count = daStopCount(id);
        var meta = daStopsLabel(count);
        if (driver.finish && count > 0) {
            meta += ' · ' + daText('finish', { time: driver.finish });
        }
        var isCurrent = id === current;
        html += '<button type="button" role="menuitem" class="da-picker-option' + (isCurrent ? ' is-current' : '') + '"'
            + ' data-pick="' + id + '"' + (isCurrent ? ' disabled' : '')
            + ' style="--da-driver:' + escapeRouteHtml(driver.color || '#55606b') + '">'
            + '<span class="da-picker-dot" aria-hidden="true"></span>'
            + '<span class="da-picker-name">' + escapeRouteHtml(driver.name) + (isCurrent ? ' <em>(' + escapeRouteHtml(daText('this_route')) + ')</em>' : '') + '</span>'
            + '<span class="da-picker-meta">' + escapeRouteHtml(meta) + '</span>'
            + (driver.app ? '<span class="da-picker-app">' + escapeRouteHtml(driver.app) + '</span>' : '')
            + '</button>';
    });
    html += '</div>';
    picker.innerHTML = html;
    picker.hidden = false;
    daPickerState = { anchor: anchor, onPick: options.onPick, returnFocus: true };
    if (anchor) {
        anchor.setAttribute('aria-expanded', 'true');
    }

    var rect = anchor ? anchor.getBoundingClientRect() : { left: window.innerWidth / 2, right: window.innerWidth / 2, bottom: 120, top: 120 };
    var width = picker.offsetWidth;
    var height = picker.offsetHeight;
    if (window.innerWidth <= 640) {
        picker.style.left = '';
        picker.style.top = '';
    } else {
        var left = Math.min(Math.max(8, rect.right - width), window.innerWidth - width - 8);
        var top = rect.bottom + 6;
        if (top + height > window.innerHeight - 8) {
            top = Math.max(8, rect.top - height - 6);
        }
        picker.style.left = left + 'px';
        picker.style.top = top + 'px';
    }
    var first = picker.querySelector('.da-picker-option:not([disabled])');
    if (first) {
        first.focus();
    }
}

document.addEventListener('click', function (event) {
    var option = event.target.closest('.da-picker-option');
    if (option && daPickerState) {
        var pick = daPickerState.onPick;
        var driverId = Number(option.getAttribute('data-pick'));
        daPickerState.returnFocus = false;
        daClosePicker();
        if (typeof pick === 'function') {
            pick(driverId);
        }
        return;
    }
    if (daPickerState && !event.target.closest('#da-picker') && event.target !== daPickerState.anchor
        && !(daPickerState.anchor && daPickerState.anchor.contains(event.target))) {
        daPickerState.returnFocus = false;
        daClosePicker();
    }
    // One open menu at a time.
    var summary = event.target.closest('details.da-menu > summary');
    document.querySelectorAll('details.da-menu[open]').forEach(function (d) {
        if (!summary || d !== summary.parentElement) {
            if (!d.contains(event.target) || event.target.closest('[role="menuitem"]')) {
                d.open = false;
            }
        }
    });
});

window.addEventListener('resize', function () { if (daPickerState) { daClosePicker(); } });

/* ------------------------------------------------------------------ */
/* Driver out: spread a route across other drivers                     */
/* ------------------------------------------------------------------ */

function daNewChangeSet() {
    var bytes = new Uint8Array(8);
    (window.crypto || window.msCrypto).getRandomValues(bytes);
    return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
}

var daSplit = null;

/** Open the spread panel for a driver's open stops (or only the given ones). */
function daSplitOpen(fromId, onlyIds) {
    var opener = document.activeElement && document.activeElement.closest
        ? document.activeElement.closest('details.da-menu') : null;
    daSplit = {
        from: Number(fromId),
        only: onlyIds && onlyIds.length ? onlyIds.map(Number) : null,
        receivers: [],
        signature: '',
        changeSet: daNewChangeSet(),
        busy: false,
        seq: 0,
        notice: '',
        opener: opener ? opener.querySelector('summary') : null
    };
    var panel = document.getElementById('da-split');
    if (!panel) {
        return;
    }
    document.getElementById('da-split-title').textContent = daSplit.only
        ? daText('split_title_some', { count: daSplit.only.length, driver: daDriverName(fromId) })
        : daText('split_title', { driver: daDriverName(fromId) });
    document.getElementById('da-split-body').innerHTML = '<p class="da-split-loading">' + escapeRouteHtml(daText('split_loading')) + '</p>';
    document.getElementById('da-split-apply').disabled = true;
    panel.style.display = 'flex';
    var close = panel.querySelector('.close-btn');
    if (close) {
        close.focus();
    }
    daSplitLoad();
}

function daSplitClose() {
    var panel = document.getElementById('da-split');
    var opener = daSplit ? daSplit.opener : null;
    if (panel) {
        panel.style.display = 'none';
    }
    daSplit = null;
    if (opener && document.body.contains(opener)) {
        opener.focus();
    }
}

// Esc closes the panel; Tab stays inside it while it is open.
document.addEventListener('keydown', function (event) {
    var panel = document.getElementById('da-split');
    if (!daSplit || !panel || panel.style.display === 'none') {
        return;
    }
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        daSplitClose();
        return;
    }
    if (event.key === 'Tab') {
        var focusable = Array.from(panel.querySelectorAll('button:not([disabled]), input:not([disabled])'));
        if (!focusable.length) {
            return;
        }
        var first = focusable[0];
        var last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
}, true);

function daSplitOptions() {
    return {
        from_driver_id: daSplit.from,
        delivery_date: CFG.selectedDate,
        receivers: daSplit.receivers,
        only: daSplit.only
    };
}

function daSplitLoad() {
    var state = daSplit;
    var seq = ++state.seq;
    document.getElementById('da-split-apply').disabled = true;
    var params = daSplitOptions();
    params.action = 'split_plan';
    return daPost(params).then(function (data) {
        // Only the reply to the latest request counts.
        if (daSplit !== state || seq !== state.seq) {
            return;
        }
        if (!data.success) {
            throw new Error(data.error || 'Could not plan the move');
        }
        state.signature = data.signature;
        state.receivers = (data.receivers || []).map(Number);
        daSplitRender(data);
    }).catch(function (error) {
        if (daSplit !== state || seq !== state.seq) {
            return;
        }
        document.getElementById('da-split-body').innerHTML = '<p class="da-split-error" role="alert">' + escapeRouteHtml(error.message || String(error)) + '</p>'
            + daSplitReceiverPicker(state.receivers);
        document.getElementById('da-split-apply').disabled = true;
    });
}

function daSplitReceiverPicker(selected) {
    var html = '<fieldset class="da-split-receivers"><legend>' + escapeRouteHtml(daText('split_who')) + '</legend>';
    (CFG.drivers || []).forEach(function (driver) {
        var id = Number(driver.id);
        if (!daSplit || id === daSplit.from) {
            return;
        }
        var on = selected.indexOf(id) !== -1;
        html += '<label class="da-split-chip" style="--da-driver:' + escapeRouteHtml(driver.color || '#55606b') + '">'
            + '<input type="checkbox" data-da-split-receiver="' + id + '"' + (on ? ' checked' : '') + '> '
            + escapeRouteHtml(driver.name) + ' <span class="da-split-chip-meta">' + escapeRouteHtml(daStopsLabel(daStopCount(id))) + '</span></label>';
    });
    return html + '</fieldset>';
}

function daSplitArrow(before, after, warn) {
    var changed = String(before) !== String(after);
    return '<span class="da-split-num' + (warn ? ' is-over' : '') + '">' + escapeRouteHtml(String(before === '' ? '–' : before))
        + (changed ? ' → <strong>' + escapeRouteHtml(String(after === '' ? '–' : after)) + '</strong>' : '') + '</span>';
}

function daSplitRender(data) {
    var html = '';
    if (daSplit.notice) {
        html += '<p class="da-split-error" role="alert">' + escapeRouteHtml(daSplit.notice) + '</p>';
    }
    html += daSplitReceiverPicker(daSplit.receivers);
    html += '<table class="da-split-table"><thead><tr><th>' + escapeRouteHtml(daText('split_col_driver')) + '</th><th>'
        + escapeRouteHtml(daText('split_col_stops')) + '</th><th>' + escapeRouteHtml(daText('split_col_pieces')) + '</th><th>'
        + escapeRouteHtml(daText('split_col_done')) + '</th></tr></thead><tbody>';
    (data.drivers || []).forEach(function (row) {
        html += '<tr class="da-split-row-' + escapeRouteHtml(row.role) + '"><th scope="row">' + escapeRouteHtml(row.name) + '</th>'
            + '<td>' + daSplitArrow(row.before.stops, row.after.stops, row.over_limit) + '</td>'
            + '<td>' + daSplitArrow(row.before.pieces, row.after.pieces, false) + '</td>'
            + '<td>' + daSplitArrow(row.before.finish, row.after.finish, false) + '</td></tr>';
        if (row.added && row.added.length) {
            html += '<tr class="da-split-added"><td colspan="4">+ ' + row.added.map(function (stop) {
                return escapeRouteHtml(daText('split_added_stop', { store: stop.name, pieces: stop.pieces, position: stop.position }));
            }).join(', ') + '</td></tr>';
        }
        if (row.over_limit) {
            html += '<tr class="da-split-warn"><td colspan="4">' + escapeRouteHtml(daText('split_over', { driver: row.name, limit: data.max_stops })) + '</td></tr>';
        }
    });
    html += '</tbody></table><ul class="da-split-facts">'
        + '<li>' + escapeRouteHtml(daText('split_summary', { count: data.moved_stops, pieces: data.moved_pieces })) + '</li>'
        + '<li>' + escapeRouteHtml(daText('split_no_standing')) + '</li>'
        + '<li>' + escapeRouteHtml(daText('split_no_demand')) + '</li>';
    if (data.kept && data.kept.length) {
        html += '<li>' + escapeRouteHtml(daText('split_kept', { stores: data.kept.map(function (k) { return k.name; }).join(', ') })) + '</li>';
    }
    html += '<li class="da-split-estimate">' + escapeRouteHtml(daText('split_how', { limit: data.max_stops })) + ' '
        + escapeRouteHtml(daText('split_estimate')) + '</li></ul>';
    document.getElementById('da-split-body').innerHTML = html;
    var apply = document.getElementById('da-split-apply');
    apply.textContent = data.moved_stops === 1 ? daText('split_apply_one') : daText('split_apply', { count: data.moved_stops });
    apply.disabled = !(data.moved_stops > 0);
}

function daSplitApply() {
    if (!daSplit || daSplit.busy) {
        return;
    }
    var state = daSplit;
    state.busy = true;
    var apply = document.getElementById('da-split-apply');
    apply.disabled = true;
    var params = daSplitOptions();
    params.action = 'split_apply';
    params.signature = state.signature;
    params.change_set = state.changeSet;
    daBusy(true);
    daPost(params).then(function (data) {
        if (!data.success) {
            throw new Error(data.error || 'Could not move the stops');
        }
        daSplitClose();
        daToast(data.message || daText('split_done', { count: data.moved_stops }), {
            undo: (data.change_set && data.undo_available !== false) ? function () { daUndoChangeSet(data.change_set); } : null
        });
        return daRefresh();
    }).catch(function (error) {
        // The routes changed since the preview: say so inside the panel and
        // show the new plan to approve.
        state.busy = false;
        if (daSplit === state) {
            state.notice = (error && error.message) ? error.message : String(error);
            state.changeSet = daNewChangeSet();
            daSplitLoad();
        } else {
            daFail(error);
        }
    }).finally(function () { daBusy(false); });
}

/** Undo one saved route change on the server. */
function daUndoChangeSet(changeSet) {
    daBusy(true);
    return daPost({ action: 'undo_change_set', change_set: changeSet }).then(function (data) {
        if (!data.success) {
            throw new Error(data.error || 'Could not undo');
        }
        daToast(data.message || daText('undone'));
        if (data.kept_text) {
            daToast(data.kept_text, { type: 'warn' });
        }
        return daRefresh();
    }).catch(daFail).finally(function () { daBusy(false); });
}

document.addEventListener('change', function (event) {
    var box = event.target.closest('[data-da-split-receiver]');
    if (!box || !daSplit) {
        return;
    }
    var ids = Array.from(document.querySelectorAll('[data-da-split-receiver]:checked')).map(function (cb) {
        return Number(cb.getAttribute('data-da-split-receiver'));
    });
    daSplit.receivers = ids;
    daSplit.changeSet = daNewChangeSet();
    document.getElementById('da-split-apply').disabled = true;
    if (!ids.length) {
        document.getElementById('da-split-body').querySelectorAll('.da-split-table, .da-split-facts').forEach(function (n) { n.remove(); });
        return;
    }
    daSplitLoad();
});

/* ------------------------------------------------------------------ */
/* Moving stops between drivers                                        */
/* ------------------------------------------------------------------ */

function daSnapshot(orderIds) {
    var lists = {};
    var from = {};
    orderIds.forEach(function (id) {
        var stop = document.querySelector('.da-stop[data-order-id="' + id + '"]');
        var list = stop ? stop.closest('.da-stops') : null;
        if (!list) {
            return;
        }
        var driverId = Number(list.getAttribute('data-driver-id'));
        from[id] = driverId;
        if (!lists[driverId]) {
            lists[driverId] = daStops(list).map(function (s) {
                return { id: Number(s.dataset.orderId), time: s.dataset.scheduled || null };
            });
        }
    });
    return { from: from, lists: lists };
}

function daReorderPayload(list) {
    var driverId = Number(list.getAttribute('data-driver-id'));
    var times = daSchedule(list);
    return daStops(list).map(function (stop, index) {
        // Delivered and on-the-way stops keep the time already recorded.
        var time = stop.classList.contains('is-locked')
            ? (stop.dataset.scheduled || null)
            : (times[index] !== undefined ? daTimeString(times[index]) : null);
        return {
            daily_order_id: Number(stop.dataset.orderId),
            driver_id: driverId,
            route_order: index + 1,
            scheduled_delivery_time: time
        };
    });
}

function daSaveOrder(driverId, assignments) {
    return daPost({
        action: 'assign_orders',
        mode: 'reorder',
        driver_id: driverId,
        delivery_date: CFG.selectedDate,
        assignments: assignments
    }).then(function (data) {
        if (data && data.warning) {
            daToast(data.warning, { type: 'warn' });
        }
        return data;
    });
}

/** Say which stops a move left alone, and which moved stops have no bread. */
function daMoveNotes(data) {
    if (!data) {
        return;
    }
    if (data.skipped_text) {
        daToast(data.skipped_text, { type: 'warn' });
    }
    if (data.empty_text) {
        daToast(data.empty_text, { type: 'warn' });
    }
}

/**
 * Put moved stops back where they were: back to each driver, then the old
 * order. movedTo is the driver the stops were moved to; a stop someone has
 * moved again since is left where it is, and the reorder skips it.
 */
function daRestoreSnapshot(snapshot, movedTo) {
    var byDriver = {};
    Object.keys(snapshot.from).forEach(function (orderId) {
        var driverId = snapshot.from[orderId];
        (byDriver[driverId] = byDriver[driverId] || []).push(Number(orderId));
    });
    var chain = Promise.resolve();
    Object.keys(byDriver).forEach(function (driverId) {
        chain = chain.then(function () {
            var expected = {};
            if (movedTo) {
                byDriver[driverId].forEach(function (id) { expected[id] = Number(movedTo); });
            }
            return daPost({
                action: 'transfer_assignments',
                to_driver_id: driverId,
                delivery_date: CFG.selectedDate,
                daily_order_ids: byDriver[driverId],
                expected_from: movedTo ? expected : null
            }).then(function (data) {
                daMoveNotes(data);
                return data;
            }).catch(function (error) {
                // Those stops were moved again elsewhere; restore the rest.
                daToast(error.message || String(error), { type: 'warn' });
                return null;
            });
        }).then(function () {
            var previous = snapshot.lists[driverId] || [];
            if (!previous.length) {
                return null;
            }
            return daSaveOrder(Number(driverId), previous.map(function (row, index) {
                return { daily_order_id: row.id, driver_id: Number(driverId), route_order: index + 1, scheduled_delivery_time: row.time };
            }));
        });
    });
    return chain;
}

/**
 * Move stops to a driver. With beforeStop (drag and drop) the stops land at
 * that place in the route; otherwise they go to the end.
 */
function daMoveStops(orderIds, toDriverId, options) {
    options = options || {};
    orderIds = orderIds.map(Number).filter(function (id) {
        var stop = document.querySelector('.da-stop[data-order-id="' + id + '"]');
        if (!stop || stop.classList.contains('is-locked')) {
            return false;
        }
        var list = stop.closest('.da-stops');
        return list && Number(list.getAttribute('data-driver-id')) !== Number(toDriverId);
    });
    if (!orderIds.length) {
        daToast(daText('none_movable'), { type: 'warn' });
        return Promise.resolve(null);
    }
    var snapshot = daSnapshot(orderIds);
    var target = daList(toDriverId);
    var name = daDriverName(toDriverId);
    var firstName = '';
    var sourceLists = [];

    // Show the move right away; the refresh confirms it.
    orderIds.forEach(function (id) {
        var stop = document.querySelector('.da-stop[data-order-id="' + id + '"]');
        if (!firstName) {
            firstName = stop.getAttribute('data-name') || '';
        }
        var source = stop.closest('.da-stops');
        if (sourceLists.indexOf(source) === -1) {
            sourceLists.push(source);
        }
        var check = stop.querySelector('.da-stop-check');
        if (check) {
            check.checked = false;
        }
        if (target) {
            var anchor = options.beforeStop && options.beforeStop.parentNode === target ? options.beforeStop : target.querySelector(':scope > .da-drop-hint');
            target.insertBefore(stop, anchor);
            stop.classList.add('da-just-moved');
        }
    });
    sourceLists.forEach(daRenumber);
    daRenumber(target);
    daUpdateSelection();
    daBusy(true);

    return daPost({
        action: 'transfer_assignments',
        to_driver_id: toDriverId,
        delivery_date: CFG.selectedDate,
        daily_order_ids: orderIds,
        expected_from: snapshot.from,
        change_set: daNewChangeSet()
    }).then(function (data) {
        daMoveNotes(data);
        if (options.beforeStop && target) {
            return daSaveOrder(toDriverId, daReorderPayload(target)).then(function () { return data; });
        }
        return data;
    }).then(function (data) {
        var moved = (data && data.transferred_count) || orderIds.length;
        var skippedIds = ((data && data.skipped) || []).map(function (row) { return Number(row.daily_order_id); });
        var firstMoved = orderIds.filter(function (id) { return skippedIds.indexOf(id) === -1; })[0];
        var movedStop = firstMoved ? document.querySelector('.da-stop[data-order-id="' + firstMoved + '"]') : null;
        if (movedStop) {
            firstName = movedStop.getAttribute('data-name') || firstName;
        }
        var message = moved === 1
            ? daText('moved_one', { store: firstName, driver: name })
            : daText('moved_many', { count: moved, driver: name });
        daToast(message, {
            undo: function () {
                if (data && data.change_set) {
                    daUndoChangeSet(data.change_set);
                    return;
                }
                daBusy(true);
                daRestoreSnapshot(snapshot, toDriverId)
                    .then(function () { daToast(daText('undone')); return daRefresh(); })
                    .catch(daFail)
                    .finally(function () { daBusy(false); });
            }
        });
        var line = daStopLimitLine(name, daStopCount(toDriverId));
        if (line) {
            daToast(line, { type: 'warn' });
        }
        return daRefresh();
    }).catch(function (error) {
        daFail(error);
        return daRefresh();
    }).finally(function () {
        daBusy(false);
    });
}

/** Put orders that are not on a route onto a driver's route (at the end). */
function daAssignUnrouted(orderIds, toDriverId) {
    orderIds = orderIds.map(Number).filter(function (id) { return id > 0; });
    if (!orderIds.length) {
        return Promise.resolve(null);
    }
    var first = document.querySelector('.da-unrouted-item[data-order-id="' + orderIds[0] + '"]');
    var store = first ? first.getAttribute('data-name') : '';
    var name = daDriverName(toDriverId);
    daBusy(true);
    var request;
    if (orderIds.length === 1) {
        request = daPost({
            action: 'assign_unrouted',
            driver_id: toDriverId,
            delivery_date: CFG.selectedDate,
            daily_order_id: orderIds[0]
        });
    } else {
        request = daPost({
            action: 'assign_orders',
            mode: 'append',
            expect_unassigned: 1,
            driver_id: toDriverId,
            delivery_date: CFG.selectedDate,
            assignments: orderIds.map(function (id) {
                return { daily_order_id: id, driver_id: toDriverId, route_order: 0, scheduled_delivery_time: null };
            })
        });
    }
    return request.then(function (data) {
        daToast(orderIds.length === 1
            ? daText('assigned_one', { store: store, driver: name })
            : daText('assigned_many', { count: orderIds.length, driver: name }));
        var nextCount = data && data.stop_count ? Number(data.stop_count) : (daStopCount(toDriverId) + orderIds.length);
        var line = daStopLimitLine(name, nextCount);
        if (line) {
            daToast(line, { type: 'warn' });
        }
        return daRefresh();
    }).catch(function (error) {
        daFail(error);
        return daRefresh();
    }).finally(function () { daBusy(false); });
}

function daSaveReorder(list) {
    var driverId = Number(list.getAttribute('data-driver-id'));
    var snapshotOrder = (list.__daBefore || []).slice();
    daBusy(true);
    return daSaveOrder(driverId, daReorderPayload(list)).then(function () {
        daToast(daText('order_saved', { driver: daDriverName(driverId) }), {
            undo: snapshotOrder.length ? function () {
                daBusy(true);
                daSaveOrder(driverId, snapshotOrder.map(function (row, index) {
                    return { daily_order_id: row.id, driver_id: driverId, route_order: index + 1, scheduled_delivery_time: row.time };
                })).then(function () { daToast(daText('undone')); return daRefresh(); })
                    .catch(daFail)
                    .finally(function () { daBusy(false); });
            } : null
        });
        return daRefresh();
    }).catch(function (error) {
        daFail(error);
        return daRefresh();
    }).finally(function () { daBusy(false); });
}

function daOrderSnapshot(list) {
    return daStops(list).map(function (s) {
        return { id: Number(s.dataset.orderId), time: s.dataset.scheduled || null };
    });
}

function daUnassign(orderIds) {
    orderIds = orderIds.map(Number).filter(function (id) { return id > 0; });
    if (!orderIds.length || !window.confirm(CFG.unassignConfirm || 'Unassign?')) {
        return Promise.resolve(null);
    }
    var first = document.querySelector('.da-stop[data-order-id="' + orderIds[0] + '"]');
    var store = first ? first.getAttribute('data-name') : '';
    daBusy(true);
    var chain = Promise.resolve();
    orderIds.forEach(function (id) {
        chain = chain.then(function () {
            var stop = document.querySelector('.da-stop[data-order-id="' + id + '"]');
            var list = stop ? stop.closest('.da-stops') : null;
            return daPost({
                action: 'remove_assignment',
                daily_order_id: id,
                driver_id: list ? list.getAttribute('data-driver-id') : '',
                delivery_date: CFG.selectedDate
            });
        });
    });
    return chain.then(function () {
        daToast(orderIds.length === 1
            ? daText('unassigned', { store: store })
            : daText('unassigned', { store: daStopsLabel(orderIds.length) }));
        return daRefresh();
    }).catch(function (error) {
        daFail(error);
        return daRefresh();
    }).finally(function () { daBusy(false); });
}

/* ------------------------------------------------------------------ */
/* Selection                                                           */
/* ------------------------------------------------------------------ */

var daLastChecked = null;

function daSelectedRouted() {
    return Array.from(document.querySelectorAll('.da-stop-check:checked')).map(function (cb) { return Number(cb.value); });
}

function daSelectedUnrouted() {
    return Array.from(document.querySelectorAll('.da-unrouted-check:checked')).map(function (cb) { return Number(cb.value); });
}

function daUpdateSelection() {
    var routed = daSelectedRouted();
    var unrouted = daSelectedUnrouted();
    var total = routed.length + unrouted.length;
    var bar = document.getElementById('da-selection');
    document.querySelectorAll('.da-stop, .da-unrouted-item').forEach(function (row) {
        var cb = row.querySelector('.da-stop-check, .da-unrouted-check');
        row.classList.toggle('is-selected', !!(cb && cb.checked));
    });
    if (bar) {
        bar.hidden = total === 0;
        var count = document.getElementById('da-selection-count');
        if (count) {
            count.textContent = daText('selected', { count: total });
        }
        var unassignBtn = bar.querySelector('[data-da-unassign-selected]');
        if (unassignBtn) {
            unassignBtn.hidden = routed.length === 0;
        }
    }
    document.body.classList.toggle('da-has-selection', total > 0);
    var all = document.querySelectorAll('.da-unrouted-check');
    var selectAll = document.getElementById('select-all-unassigned');
    if (selectAll) {
        selectAll.checked = all.length > 0 && unrouted.length === all.length;
        selectAll.indeterminate = unrouted.length > 0 && unrouted.length < all.length;
    }
}

function daClearSelection() {
    document.querySelectorAll('.da-stop-check:checked, .da-unrouted-check:checked').forEach(function (cb) { cb.checked = false; });
    daLastChecked = null;
    daUpdateSelection();
}

function daMoveSelected(anchor) {
    var routed = daSelectedRouted();
    var unrouted = daSelectedUnrouted();
    var total = routed.length + unrouted.length;
    if (!total) {
        return;
    }
    var sources = {};
    routed.forEach(function (id) {
        var stop = document.querySelector('.da-stop[data-order-id="' + id + '"]');
        var list = stop ? stop.closest('.da-stops') : null;
        sources[list ? list.getAttribute('data-driver-id') : '0'] = true;
    });
    var sourceIds = Object.keys(sources);
    daOpenPicker(anchor, {
        title: daText('move_many_heading', { count: total }),
        currentDriverId: unrouted.length === 0 && sourceIds.length === 1 ? sourceIds[0] : 0,
        onPick: function (driverId) {
            var chain = Promise.resolve();
            if (unrouted.length) {
                chain = chain.then(function () { return daAssignUnrouted(unrouted, driverId); });
            }
            if (routed.length) {
                chain = chain.then(function () { return daMoveStops(routed, driverId); });
            }
            chain.then(daClearSelection);
        }
    });
}

/* ------------------------------------------------------------------ */
/* Search, collapse, keys                                              */
/* ------------------------------------------------------------------ */

function daApplySearch() {
    var input = document.getElementById('da-search');
    var query = input ? input.value.trim().toLowerCase() : '';
    var matches = 0;
    document.querySelectorAll('.da-stop, .da-unrouted-item').forEach(function (row) {
        var hit = !query || String(row.getAttribute('data-search') || '').indexOf(query) !== -1;
        row.classList.toggle('is-filtered-out', !hit);
        if (query && hit) {
            matches++;
        }
    });
    document.querySelectorAll('.da-driver, .da-unrouted, .da-idle').forEach(function (section) {
        var rows = section.querySelectorAll('.da-stop, .da-unrouted-item');
        var visible = section.querySelectorAll('.da-stop:not(.is-filtered-out), .da-unrouted-item:not(.is-filtered-out)');
        section.classList.toggle('is-search-miss', !!query && (rows.length === 0 || visible.length === 0));
        section.classList.toggle('is-searching', !!query);
    });
    var count = document.getElementById('da-search-count');
    if (count) {
        count.textContent = query ? (matches ? daText('search_count', { count: matches }) : daText('search_none')) : '';
    }
}

function daCollapsedIds() {
    try {
        return JSON.parse(window.localStorage.getItem('da.collapsed') || '[]').map(String);
    } catch (e) {
        return [];
    }
}

function daSetCollapsed(ids) {
    try {
        window.localStorage.setItem('da.collapsed', JSON.stringify(ids));
    } catch (e) {
        /* private mode */
    }
}

function daApplyCollapsed() {
    var collapsed = daCollapsedIds();
    document.querySelectorAll('.da-driver').forEach(function (section) {
        var id = section.getAttribute('data-driver-id');
        var isCollapsed = collapsed.indexOf(String(id)) !== -1;
        section.classList.toggle('is-collapsed', isCollapsed);
        var btn = section.querySelector('[data-da-toggle]');
        if (btn) {
            btn.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
        }
    });
}

function daToggle(driverId, force) {
    var ids = daCollapsedIds();
    var key = String(driverId);
    var isCollapsed = ids.indexOf(key) !== -1;
    var next = typeof force === 'boolean' ? force : !isCollapsed;
    ids = ids.filter(function (id) { return id !== key; });
    if (next) {
        ids.push(key);
    }
    daSetCollapsed(ids);
    daApplyCollapsed();
}

function daGoToDate(date) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(date || ''))) {
        return;
    }
    var year = parseInt(date.slice(0, 4), 10);
    if (year < 2020 || year > 2100) {
        return;
    }
    var url = daCleanUrl();
    url.searchParams.set('date', date);
    document.body.classList.add('da-is-leaving');
    window.location.href = url.toString();
}

function daModalOpen() {
    return Array.from(document.querySelectorAll('.modal-overlay')).some(function (m) { return m.style.display === 'flex'; });
}

document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') {
        if (daPickerState) {
            daClosePicker();
            return;
        }
        document.querySelectorAll('details.da-menu[open]').forEach(function (d) { d.open = false; });
        var search = document.getElementById('da-search');
        if (search && document.activeElement === search && search.value) {
            search.value = '';
            daApplySearch();
        }
        return;
    }
    if (daPickerState && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
        var options = Array.from(document.querySelectorAll('#da-picker .da-picker-option:not([disabled])'));
        var index = options.indexOf(document.activeElement);
        var next = event.key === 'ArrowDown' ? index + 1 : index - 1;
        if (options.length) {
            options[(next + options.length) % options.length].focus();
        }
        event.preventDefault();
        return;
    }

    var stop = event.target.closest ? event.target.closest('.da-stop') : null;
    if (stop && event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown') && !stop.classList.contains('is-locked')) {
        var list = stop.closest('.da-stops');
        var siblings = daStops(list);
        var at = siblings.indexOf(stop);
        var swap = event.key === 'ArrowUp' ? siblings[at - 1] : siblings[at + 1];
        if (swap && !swap.classList.contains('is-locked')) {
            if (!list.__daPending) {
                list.__daBefore = daOrderSnapshot(list);
            }
            if (event.key === 'ArrowUp') {
                list.insertBefore(stop, swap);
            } else {
                list.insertBefore(swap, stop);
            }
            daRenumber(list);
            event.target.focus();
            window.clearTimeout(list.__daPending);
            list.__daPending = window.setTimeout(function () {
                list.__daPending = null;
                daSaveReorder(list);
            }, 900);
        }
        event.preventDefault();
        return;
    }

    var tag = (event.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select' || event.target.isContentEditable) {
        if (event.target.id === 'da-date-input' && event.key === 'Enter') {
            daGoToDate(event.target.value);
        }
        if (event.target.id === 'da-search' && event.key === 'Enter') {
            var hit = document.querySelector('.da-stop:not(.is-filtered-out), .da-unrouted-item:not(.is-filtered-out)');
            if (hit) {
                var section = hit.closest('.da-driver');
                if (section && section.classList.contains('is-collapsed')) {
                    daToggle(section.getAttribute('data-driver-id'), false);
                }
                hit.scrollIntoView({ behavior: 'smooth', block: 'center' });
                hit.classList.add('da-flash');
                window.setTimeout(function () { hit.classList.remove('da-flash'); }, 1600);
            }
            event.preventDefault();
        }
        return;
    }
    if (event.ctrlKey || event.metaKey || event.altKey || daModalOpen()
        || (event.target.closest && event.target.closest('.da-menu, #da-picker, .modal-overlay, .da-stop, .da-unrouted-item, .da-selection'))) {
        return;
    }
    if (event.key === 'ArrowLeft') {
        daGoToDate(CFG.prevDate);
    } else if (event.key === 'ArrowRight') {
        daGoToDate(CFG.nextDate);
    } else if (event.key === 't' || event.key === 'T') {
        daGoToDate(CFG.todayDate);
    } else if (event.key === '/') {
        var box = document.getElementById('da-search');
        if (box) {
            event.preventDefault();
            box.focus();
            box.select();
        }
    }
});

/* ------------------------------------------------------------------ */
/* Page-level actions                                                  */
/* ------------------------------------------------------------------ */

function autoAssignFromStandingRoutes() {
    if (!window.confirm(CFG.buildConfirm)) {
        return;
    }
    daBusy(true);
    daPost({ action: 'create_orders_and_assign', delivery_date: CFG.selectedDate })
        .then(function (data) {
            if (!data.success) {
                throw new Error(data.error || 'Build failed');
            }
            daToast(data.message || 'OK');
            return daRefresh();
        })
        .catch(daFail)
        .finally(function () { daBusy(false); });
}

function saveAsStandingRoute() {
    if (!window.confirm(daText('save_weekday_confirm', { day: CFG.dayName }))) {
        return;
    }
    daBusy(true);
    daPost({ action: 'save_as_standing_route', delivery_date: CFG.selectedDate })
        .then(function (data) {
            if (!data.success) {
                throw new Error(data.error || 'Could not save');
            }
            daToast(data.message || 'OK');
            return daRefresh();
        })
        .catch(daFail)
        .finally(function () { daBusy(false); });
}

function assignFromStandingRoutes(driverId, button) {
    var add = parseInt(button && button.getAttribute('data-add-count'), 10) || 0;
    var message = (button && button.getAttribute('data-confirm')) || 'Add these standing stops back to the dated route?';
    var limit = daStopLimitLine(daDriverName(driverId), daStopCount(driverId) + add);
    if (!window.confirm(limit ? limit + '\n\n' + message : message)) {
        return;
    }
    daBusy(true);
    daPost({ action: 'sync_driver_route', driver_id: driverId, delivery_date: CFG.selectedDate })
        .then(function (data) {
            if (!data.success) {
                throw new Error(data.error || 'Could not restore route');
            }
            daToast(data.message || 'OK');
            return daRefresh();
        })
        .catch(daFail)
        .finally(function () { daBusy(false); });
}

function saveStandingRoute(selectEl) {
    var customerId = parseInt(selectEl.dataset.customerId, 10);
    var dayOfWeek = parseInt(selectEl.dataset.day, 10);
    var driverId = parseInt(selectEl.value, 10) || 0;
    if (!customerId || !dayOfWeek) {
        return;
    }
    selectEl.disabled = true;
    daPost({ action: 'save_standing_route', customer_id: customerId, day_of_week: dayOfWeek, driver_id: driverId })
        .then(function (data) {
            if (!data.success) {
                throw new Error(data.error || 'Could not save');
            }
            var info = (CFG.driversById || {})[String(driverId)];
            selectEl.style.setProperty('--da-driver', info ? info.color : '');
            if (!info) {
                selectEl.style.removeProperty('--da-driver');
            }
            if (dayOfWeek === Number(CFG.dayOfWeek)) {
                return daRefresh();
            }
            return null;
        })
        .catch(daFail)
        .finally(function () { selectEl.disabled = false; });
}

/* ------------------------------------------------------------------ */
/* Clicks (delegated, so they survive a refresh)                       */
/* ------------------------------------------------------------------ */

document.addEventListener('click', function (event) {
    var el;
    if ((el = event.target.closest('[data-da-move]'))) {
        var stop = el.closest('.da-stop');
        var list = stop.closest('.da-stops');
        var orderId = Number(el.getAttribute('data-da-move'));
        daOpenPicker(el, {
            title: daText('move_heading', { store: stop.getAttribute('data-name') || '' }),
            currentDriverId: list ? list.getAttribute('data-driver-id') : 0,
            onPick: function (driverId) { daMoveStops([orderId], driverId); }
        });
        return;
    }
    if ((el = event.target.closest('[data-da-assign]'))) {
        var row = el.closest('.da-unrouted-item');
        var unroutedId = Number(el.getAttribute('data-da-assign'));
        daOpenPicker(el, {
            title: daText('assign_heading', { store: row ? row.getAttribute('data-name') : '' }),
            onPick: function (driverId) { daAssignUnrouted([unroutedId], driverId); }
        });
        return;
    }
    if ((el = event.target.closest('[data-da-assign-to]'))) {
        daAssignUnrouted([Number(el.getAttribute('data-order'))], Number(el.getAttribute('data-da-assign-to')));
        return;
    }
    if ((el = event.target.closest('[data-da-split]'))) {
        var openMenu = el.closest('details');
        if (openMenu) {
            openMenu.open = false;
        }
        daSplitOpen(Number(el.getAttribute('data-da-split')), null);
        return;
    }
    if ((el = event.target.closest('[data-da-split-selected]'))) {
        var picked = daSelectedRouted();
        var owners = {};
        picked.forEach(function (id) {
            var stop = document.querySelector('.da-stop[data-order-id="' + id + '"]');
            var list = stop ? stop.closest('.da-stops') : null;
            if (list) {
                owners[list.getAttribute('data-driver-id')] = true;
            }
        });
        var ownerIds = Object.keys(owners);
        if (ownerIds.length !== 1) {
            daToast(daText('split_one_driver'), { type: 'warn' });
            return;
        }
        daSplitOpen(Number(ownerIds[0]), picked);
        return;
    }
    if ((el = event.target.closest('[data-da-split-apply]'))) {
        daSplitApply();
        return;
    }
    if ((el = event.target.closest('[data-da-split-close]'))) {
        daSplitClose();
        return;
    }
    if ((el = event.target.closest('[data-da-move-all]'))) {
        var fromId = Number(el.getAttribute('data-da-move-all'));
        var ids = daStops(daList(fromId)).filter(function (s) { return !s.classList.contains('is-locked'); })
            .map(function (s) { return Number(s.dataset.orderId); });
        if (!ids.length) {
            daToast(daText('none_movable'), { type: 'warn' });
            return;
        }
        var menu = el.closest('details');
        var anchor = menu ? menu.querySelector('summary') : el;
        daOpenPicker(anchor, {
            title: daText('move_many_heading', { count: ids.length }),
            currentDriverId: fromId,
            onPick: function (driverId) { daMoveStops(ids, driverId); }
        });
        return;
    }
    if ((el = event.target.closest('[data-da-select-all]'))) {
        daStops(daList(el.getAttribute('data-da-select-all'))).forEach(function (s) {
            var cb = s.querySelector('.da-stop-check');
            if (cb) {
                cb.checked = true;
            }
        });
        daUpdateSelection();
        return;
    }
    if ((el = event.target.closest('[data-da-unassign]'))) {
        daUnassign([Number(el.getAttribute('data-da-unassign'))]);
        return;
    }
    if ((el = event.target.closest('[data-da-move-selected]'))) {
        daMoveSelected(el);
        return;
    }
    if ((el = event.target.closest('[data-da-unassign-selected]'))) {
        daUnassign(daSelectedRouted()).then(daClearSelection);
        return;
    }
    if ((el = event.target.closest('[data-da-clear-selection]'))) {
        daClearSelection();
        return;
    }
    if ((el = event.target.closest('[data-da-add]'))) {
        openAddCustomerModal(Number(el.getAttribute('data-da-add')));
        return;
    }
    if ((el = event.target.closest('[data-da-optimize]'))) {
        optimizeRoute(Number(el.getAttribute('data-da-optimize')));
        return;
    }
    if ((el = event.target.closest('[data-da-edit]'))) {
        editAssignments(Number(el.getAttribute('data-da-edit')));
        return;
    }
    if ((el = event.target.closest('[data-da-restore]'))) {
        assignFromStandingRoutes(Number(el.getAttribute('data-da-restore')), el);
        return;
    }
    if ((el = event.target.closest('[data-da-build]'))) {
        autoAssignFromStandingRoutes();
        return;
    }
    if ((el = event.target.closest('[data-da-save-weekday]'))) {
        saveAsStandingRoute();
        return;
    }
    if ((el = event.target.closest('[data-da-toggle]'))) {
        daToggle(el.getAttribute('data-da-toggle'));
        return;
    }
    if ((el = event.target.closest('[data-da-collapse]'))) {
        var collapse = el.getAttribute('data-da-collapse') === 'all';
        daSetCollapsed(collapse ? Array.from(document.querySelectorAll('.da-driver')).map(function (s) { return s.getAttribute('data-driver-id'); }) : []);
        daApplyCollapsed();
        return;
    }
    if ((el = event.target.closest('[data-da-card]'))) {
        var target = document.getElementById('driver-' + el.getAttribute('data-da-card'));
        if (target) {
            event.preventDefault();
            daToggle(el.getAttribute('data-da-card'), false);
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            target.classList.add('da-flash');
            window.setTimeout(function () { target.classList.remove('da-flash'); }, 1600);
        }
        return;
    }
    if ((el = event.target.closest('.da-driver-head'))) {
        // Clicking the empty part of a header opens or closes the route.
        if (!event.target.closest('a, button, summary, details, input, select, label')) {
            daToggle(el.closest('.da-driver').getAttribute('data-driver-id'));
        }
    }
});

document.addEventListener('change', function (event) {
    var target = event.target;
    if (target.matches('.da-stop-check, .da-unrouted-check')) {
        if (window.__daShift && daLastChecked && daLastChecked !== target) {
            var group = target.closest('.da-stops, .da-unrouted-list');
            if (group && group.contains(daLastChecked)) {
                var boxes = Array.from(group.querySelectorAll('.da-stop-check, .da-unrouted-check'));
                var a = boxes.indexOf(daLastChecked);
                var b = boxes.indexOf(target);
                boxes.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function (cb) { cb.checked = target.checked; });
            }
        }
        daLastChecked = target;
        daUpdateSelection();
        return;
    }
    if (target.matches('[data-da-select-unrouted]')) {
        document.querySelectorAll('.da-unrouted-check').forEach(function (cb) {
            if (!cb.closest('.is-filtered-out')) {
                cb.checked = target.checked;
            }
        });
        daUpdateSelection();
        return;
    }
    if (target.matches('[data-da-standing]')) {
        saveStandingRoute(target);
        return;
    }
    if (target.id === 'da-date-input') {
        window.clearTimeout(target.__daTimer);
        target.__daTimer = window.setTimeout(function () { daGoToDate(target.value); }, 350);
    }
});

// Remember Shift for range selection (change events do not carry it).
document.addEventListener('click', function (event) { window.__daShift = !!event.shiftKey; }, true);

document.addEventListener('input', function (event) {
    if (event.target.id === 'da-search') {
        daApplySearch();
    }
    if (event.target.id === 'add-customer-search') {
        filterAddCustomerOptions();
    }
});

/* ------------------------------------------------------------------ */
/* Drag and drop (delegated)                                           */
/* ------------------------------------------------------------------ */

var daDrag = null;

function daDropMarker() {
    var marker = document.getElementById('da-drop-marker');
    if (!marker) {
        marker = document.createElement('li');
        marker.id = 'da-drop-marker';
        marker.className = 'da-drop-marker';
        marker.setAttribute('aria-hidden', 'true');
    }
    return marker;
}

function daClearDrag() {
    var marker = document.getElementById('da-drop-marker');
    if (marker) {
        marker.remove();
    }
    document.querySelectorAll('.is-drop-target').forEach(function (el) { el.classList.remove('is-drop-target'); });
    document.body.classList.remove('da-is-dragging');
    if (daDrag && daDrag.stop) {
        daDrag.stop.classList.remove('is-dragging');
    }
    daDrag = null;
}

document.addEventListener('dragstart', function (event) {
    var stop = event.target.closest ? event.target.closest('.da-stop[draggable="true"]') : null;
    if (!stop) {
        return;
    }
    var list = stop.closest('.da-stops');
    daDrag = { stop: stop, from: list, before: daOrderSnapshot(list) };
    stop.classList.add('is-dragging');
    document.body.classList.add('da-is-dragging');
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', stop.dataset.orderId || '');
});

document.addEventListener('dragover', function (event) {
    if (!daDrag) {
        return;
    }
    var card = event.target.closest('[data-da-card]');
    if (card) {
        event.preventDefault();
        document.querySelectorAll('.is-drop-target').forEach(function (el) { if (el !== card) { el.classList.remove('is-drop-target'); } });
        card.classList.add('is-drop-target');
        var stale = document.getElementById('da-drop-marker');
        if (stale) {
            stale.remove();
        }
        return;
    }
    var container = event.target.closest('.driver-section');
    var list = container ? container.querySelector('.da-stops') : null;
    if (!list) {
        return;
    }
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    document.querySelectorAll('.is-drop-target').forEach(function (el) { if (el !== container) { el.classList.remove('is-drop-target'); } });
    container.classList.add('is-drop-target');
    var before = null;
    var stops = daStops(list).filter(function (s) { return s !== daDrag.stop; });
    for (var i = 0; i < stops.length; i++) {
        var rect = stops[i].getBoundingClientRect();
        if (event.clientY < rect.top + rect.height / 2) {
            before = stops[i];
            break;
        }
    }
    var marker = daDropMarker();
    var anchor = before || list.querySelector(':scope > .da-drop-hint');
    if (marker.parentNode !== list || marker.nextSibling !== anchor) {
        list.insertBefore(marker, anchor);
    }
    daDrag.target = list;
    daDrag.beforeStop = before;
});

document.addEventListener('drop', function (event) {
    if (!daDrag) {
        return;
    }
    event.preventDefault();
    var drag = daDrag;
    var card = event.target.closest('[data-da-card]');
    daClearDrag();
    var orderId = Number(drag.stop.dataset.orderId);
    var fromDriver = Number(drag.from.getAttribute('data-driver-id'));
    if (card) {
        var cardDriver = Number(card.getAttribute('data-da-card'));
        if (cardDriver !== fromDriver) {
            daMoveStops([orderId], cardDriver);
        }
        return;
    }
    var target = drag.target;
    if (!target) {
        return;
    }
    var toDriver = Number(target.getAttribute('data-driver-id'));
    if (toDriver !== fromDriver) {
        daMoveStops([orderId], toDriver, { beforeStop: drag.beforeStop });
        return;
    }
    var anchor = drag.beforeStop || target.querySelector(':scope > .da-drop-hint');
    if (anchor === drag.stop || drag.stop.nextElementSibling === anchor) {
        return;
    }
    target.insertBefore(drag.stop, anchor);
    daRenumber(target);
    target.__daBefore = drag.before;
    daSaveReorder(target);
});

document.addEventListener('dragend', daClearDrag);

/* ------------------------------------------------------------------ */
/* Suggested order (Google Maps, loaded only when asked)               */
/* ------------------------------------------------------------------ */

var daMapsPromise = null;

function daLoadMaps() {
    if (typeof google !== 'undefined' && google.maps) {
        return Promise.resolve();
    }
    if (daMapsPromise) {
        return daMapsPromise;
    }
    daMapsPromise = new Promise(function (resolve, reject) {
        var script = document.createElement('script');
        script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(CFG.apiKey || '') + '&libraries=geometry';
        script.async = true;
        script.onload = function () { resolve(); };
        script.onerror = function () { daMapsPromise = null; reject(new Error('Google Maps did not load')); };
        document.head.appendChild(script);
    });
    return daMapsPromise;
}

function initMap() {
    if (typeof google === 'undefined' || typeof google.maps === 'undefined') {
        return;
    }
    map = new google.maps.Map(document.getElementById('route-map'), {
        zoom: 12,
        center: { lat: 37.7749, lng: -122.4194 },
        mapTypeId: 'roadmap'
    });
    directionsService = new google.maps.DirectionsService();
    directionsRenderer = new google.maps.DirectionsRenderer({ draggable: false, suppressMarkers: true });
    directionsRenderer.setMap(map);
    geocoder = new google.maps.Geocoder();
}

function optimizeRoute(driverId) {
    currentDriverId = driverId;
    daBusy(true);
    Promise.all([
        daLoadMaps(),
        daPost({ action: 'get_optimized_route', driver_id: driverId, delivery_date: CFG.selectedDate })
    ]).then(function (results) {
        var data = results[1];
        if (!data.success) {
            throw new Error(data.error || 'No route data');
        }
        showConstraintAwareRouteModal(data.orders);
    }).catch(daFail).finally(function () { daBusy(false); });
}

function showConstraintAwareRouteModal(orders) {
    document.getElementById('route-modal').style.display = 'flex';
    document.getElementById('route-info').innerHTML = '';
    if (!map) {
        initMap();
    }
    markers.forEach(function (marker) { marker.setMap(null); });
    markers = [];
    orders.forEach(function (order, index) {
        if (hasValidRouteCoordinates(order)) {
            markers.push(new google.maps.Marker({
                position: { lat: Number(order.latitude), lng: Number(order.longitude) },
                map: map,
                title: order.customer_name,
                label: String(index + 1)
            }));
        } else if (order.address && geocoder) {
            geocoder.geocode({ address: order.address }, function (results, status) {
                if (status === 'OK' && results[0]) {
                    markers.push(new google.maps.Marker({
                        position: results[0].geometry.location,
                        map: map,
                        title: order.customer_name,
                        label: String(index + 1)
                    }));
                }
            });
        }
    });
    optimizeConstraintAwareRoute(orders);
}

function hasValidRouteCoordinates(order) {
    var latitude = Number(order.latitude);
    var longitude = Number(order.longitude);
    return Number.isFinite(latitude) && Number.isFinite(longitude)
        && latitude >= -90 && latitude <= 90
        && longitude >= -180 && longitude <= 180
        && !(Math.abs(latitude) < 1e-6 && Math.abs(longitude) < 1e-6);
}

function routeLocationForOrder(order) {
    if (hasValidRouteCoordinates(order)) {
        return { lat: Number(order.latitude), lng: Number(order.longitude) };
    }
    return order.address;
}

function optimizeConstraintAwareRoute(orders) {
    var info = document.getElementById('route-info');
    if (!orders || orders.length === 0) {
        info.innerHTML = '<div class="alert alert-warning">' + escapeRouteHtml(daText('no_stops')) + '</div>';
        return;
    }
    var invalid = orders.filter(function (o) {
        return !hasValidRouteCoordinates(o) && (!o.address || o.address.trim().length < 10);
    });
    if (invalid.length > 0) {
        info.innerHTML = '<div class="alert alert-danger">' + invalid.map(function (o) {
            return escapeRouteHtml(o.customer_name + ': ' + (o.address || ''));
        }).join('<br>') + '</div>';
        return;
    }
    if (orders.length > 25) {
        info.innerHTML = '<div class="alert alert-danger">Too many stops (' + orders.length + ') to suggest an order. The limit is 25.</div>';
        return;
    }
    directionsService.route({
        origin: bakeryAddress,
        destination: bakeryAddress,
        waypoints: orders.map(function (order) { return { location: routeLocationForOrder(order), stopover: true }; }),
        optimizeWaypoints: true,
        travelMode: google.maps.TravelMode.DRIVING
    }, function (result, status) {
        if (status === 'OK') {
            fixConstraintViolations(result, orders);
        } else {
            info.innerHTML = '<div class="alert alert-danger">Route optimization failed: ' + escapeRouteHtml(status) + '</div>';
        }
    });
}

function fixConstraintViolations(result, orders) {
    var customerOrder = result.routes[0].waypoint_order.map(function (index) { return orders[index]; });
    iterativeConstraintFix({ customerOrder: customerOrder, result: result }, orders);
}

function iterativeConstraintFix(currentRoute, orders) {
    var iteration = 0;
    function processIteration() {
        iteration++;
        var routeWithTimes = calculateArrivalTimesForRoute(currentRoute.result, currentRoute.customerOrder);
        var violations = findConstraintViolationsInRoute(routeWithTimes);
        if (violations.length === 0 || iteration >= 50) {
            displayConstraintAwareRoute(currentRoute.result, currentRoute.customerOrder, orders, routeWithTimes, violations);
            return;
        }
        var fixable = violations.filter(function (v) {
            return currentRoute.customerOrder.findIndex(function (c) { return c.daily_order_id === v.customer.daily_order_id; }) > 0;
        });
        if (fixable.length === 0) {
            displayConstraintAwareRoute(currentRoute.result, currentRoute.customerOrder, orders, routeWithTimes, violations);
            return;
        }
        var largest = fixable.reduce(function (a, b) { return a.violationMinutes > b.violationMinutes ? a : b; });
        var idx = currentRoute.customerOrder.findIndex(function (c) { return c.daily_order_id === largest.customer.daily_order_id; });
        var newOrder = currentRoute.customerOrder.slice();
        var moved = newOrder.splice(idx, 1)[0];
        newOrder.splice(idx - 1, 0, moved);
        getRouteForOrder(newOrder).then(function (newRoute) {
            currentRoute = newRoute || currentRoute;
            processIteration();
        });
    }
    processIteration();
}

function routeStartDate() {
    var section = document.querySelector('.driver-section[data-driver-id="' + currentDriverId + '"]');
    var minutes = section ? (parseInt(section.getAttribute('data-start'), 10) || Number(CFG.routeStart) || 400) : (Number(CFG.routeStart) || 400);
    var start = new Date();
    start.setHours(Math.floor(minutes / 60), minutes % 60, 0, 0);
    return start;
}

function calculateArrivalTimesForRoute(result, customerOrder) {
    var route = result.routes[0];
    var currentTime = routeStartDate();
    return customerOrder.map(function (customer, idx) {
        var leg = route.legs[idx];
        currentTime = new Date(currentTime.getTime() + (leg.duration.value * 1000));
        var arrivalTime = new Date(currentTime);
        currentTime = new Date(currentTime.getTime() + ((customer.delivery_time || 20) * 60 * 1000));
        return { customer: customer, arrivalTime: arrivalTime, leg: leg, routeIndex: idx };
    });
}

function deadlineFor(value) {
    var deadline = new Date();
    var parts = String(value).split(':');
    deadline.setHours(parseInt(parts[0], 10), parseInt(parts[1], 10) || 0, 0, 0);
    return deadline;
}

function findConstraintViolationsInRoute(routeWithTimes) {
    var violations = [];
    routeWithTimes.forEach(function (stop) {
        if (stop.customer.deliver_by) {
            var deadline = deadlineFor(stop.customer.deliver_by);
            if (stop.arrivalTime > deadline) {
                violations.push({
                    customer: stop.customer,
                    violationMinutes: Math.ceil((stop.arrivalTime - deadline) / 60000)
                });
            }
        }
    });
    return violations;
}

function getRouteForOrder(customerOrder) {
    return new Promise(function (resolve) {
        directionsService.route({
            origin: bakeryAddress,
            destination: bakeryAddress,
            waypoints: customerOrder.map(function (order) { return { location: routeLocationForOrder(order), stopover: true }; }),
            optimizeWaypoints: false,
            travelMode: google.maps.TravelMode.DRIVING
        }, function (result, status) {
            resolve(status === 'OK' ? { customerOrder: customerOrder, result: result } : null);
        });
    });
}

function localeTime(date) {
    return window.bakeryLocaleTime ? window.bakeryLocaleTime(date) : daClock(date.getHours() * 60 + date.getMinutes());
}

function displayConstraintAwareRoute(result, customerOrder, orders, routeWithTimes, violations) {
    directionsRenderer.setDirections(result);
    var html = '<div class="route-stops"><h4>' + escapeRouteHtml(CFG.suggestHeading || '') + '</h4>'
        + '<p class="route-suggest-help">' + escapeRouteHtml(CFG.suggestHelp || '') + '</p>'
        + '<div class="draggable-route-list">';
    routeWithTimes.forEach(function (stop, idx) {
        var customer = stop.customer;
        var status = '';
        if (customer.deliver_by) {
            var deadline = deadlineFor(customer.deliver_by);
            var label = String(CFG.suggestBy || 'Deliver by __TIME__').replace('__TIME__', localeTime(deadline));
            var late = stop.arrivalTime > deadline;
            status = '<span class="' + (late ? 'constraint-violation' : 'constraint-ok') + '">' + escapeRouteHtml(label)
                + (late ? ' · +' + Math.ceil((stop.arrivalTime - deadline) / 60000) + ' min' : '') + '</span>';
        } else {
            status = '<span class="no-constraints">' + escapeRouteHtml(CFG.suggestNoTime || '') + '</span>';
        }
        html += '<div class="route-stop-item" draggable="true" data-index="' + idx + '" data-order-id="' + Number(customer.daily_order_id) + '">'
            + '<div class="drag-handle">⋮⋮</div>'
            + '<div class="stop-number">' + (idx + 1) + '</div>'
            + '<div class="stop-content"><strong>' + escapeRouteHtml(customer.customer_name) + '</strong><br>'
            + '<small>' + escapeRouteHtml(customer.address) + '</small><br>'
            + '<span class="stop-arrival">~' + escapeRouteHtml(localeTime(stop.arrivalTime)) + '</span> ' + status
            + '</div></div>';
    });
    html += '</div></div>';
    if (violations.length > 0) {
        html += '<div class="alert alert-warning">Some stops arrive after their deliver-by time. Start earlier or split the route.</div>';
    }
    document.getElementById('route-info').innerHTML = html;
    setupDragAndDrop(customerOrder);
    currentAssignments = customerOrder.map(function (order, idx) {
        return {
            daily_order_id: order.daily_order_id,
            driver_id: currentDriverId,
            route_order: idx + 1,
            scheduled_delivery_time: routeWithTimes[idx].arrivalTime.toTimeString().substring(0, 5)
        };
    });
}

function setupDragAndDrop(customerOrder) {
    var routeList = document.querySelector('.draggable-route-list');
    if (!routeList) {
        return;
    }
    var dragged = null;
    routeList.querySelectorAll('.route-stop-item').forEach(function (item) {
        item.addEventListener('dragstart', function (e) {
            dragged = item;
            item.classList.add('dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.stopPropagation();
        });
        item.addEventListener('dragend', function (e) {
            item.classList.remove('dragging');
            e.stopPropagation();
        });
        item.addEventListener('dragover', function (e) { e.preventDefault(); e.stopPropagation(); });
        item.addEventListener('drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!dragged || dragged === item) {
                return;
            }
            var items = Array.from(routeList.querySelectorAll('.route-stop-item'));
            if (items.indexOf(dragged) < items.indexOf(item)) {
                item.parentNode.insertBefore(dragged, item.nextSibling);
            } else {
                item.parentNode.insertBefore(dragged, item);
            }
            var newItems = Array.from(routeList.querySelectorAll('.route-stop-item'));
            newItems.forEach(function (row, index) {
                row.dataset.index = index;
                row.querySelector('.stop-number').textContent = index + 1;
            });
            var byId = {};
            customerOrder.forEach(function (o) { byId[String(o.daily_order_id)] = o; });
            var newOrder = newItems.map(function (row) { return byId[row.dataset.orderId]; }).filter(Boolean);
            getRouteForOrder(newOrder).then(function (newRoute) {
                if (!newRoute) {
                    return;
                }
                directionsRenderer.setDirections(newRoute.result);
                var times = calculateArrivalTimesForRoute(newRoute.result, newOrder);
                currentAssignments = newOrder.map(function (order, idx) {
                    return {
                        daily_order_id: order.daily_order_id,
                        driver_id: currentDriverId,
                        route_order: idx + 1,
                        scheduled_delivery_time: times[idx].arrivalTime.toTimeString().substring(0, 5)
                    };
                });
                newItems.forEach(function (row, idx) {
                    var arrival = row.querySelector('.stop-arrival');
                    if (arrival && times[idx]) {
                        arrival.textContent = '~' + localeTime(times[idx].arrivalTime);
                    }
                });
            });
        });
    });
}

function saveOptimizedRoute() {
    if (currentAssignments.length === 0) {
        return;
    }
    var assignments = currentAssignments.slice();
    var list = daList(currentDriverId);
    if (list) {
        list.__daBefore = daOrderSnapshot(list);
    }
    closeRouteModal();
    saveAssignments(assignments, 'reorder');
}

function closeRouteModal() {
    document.getElementById('route-modal').style.display = 'none';
    currentAssignments = [];
}

/* ------------------------------------------------------------------ */
/* Edit stop numbers and times (modal)                                 */
/* ------------------------------------------------------------------ */

function daEditRowInner(order, routeOrder, isLocked) {
    var off = isLocked ? ' disabled' : '';
    var numberLabel = escapeRouteHtml(daText('edit_stop_number'));
    var timeLabel = escapeRouteHtml(daText('edit_time'));
    var removeLabel = escapeRouteHtml(daText('remove'));
    return '<div class="assignment-info"><div class="customer-name">' + escapeRouteHtml(order.customer_name) + '</div>'
        + '<div class="customer-address">' + escapeRouteHtml(order.address) + '</div></div>'
        + '<div class="assignment-controls">'
        + '<input type="number" class="route-order-input" value="' + Number(routeOrder) + '" min="1" aria-label="' + numberLabel + '" title="' + numberLabel + '"' + off + '>'
        + '<input type="time" class="delivery-time-input" value="' + escapeRouteHtml(String(order.scheduled_delivery_time || '').substring(0, 5)) + '" aria-label="' + timeLabel + '" title="' + timeLabel + '"' + off + '>'
        + (isLocked ? '' : '<button type="button" class="btn btn-sm btn-outline-danger" onclick="removeAssignment(' + Number(order.id) + ')" aria-label="' + removeLabel + '" title="' + removeLabel + '">&times;</button>')
        + '</div>';
}

var daEditSeenIds = [];

function editAssignments(driverId) {
    currentDriverId = driverId;
    var driverOrders = (CFG.ordersByDriver || {})[driverId] || { orders: [] };
    daEditSeenIds = driverOrders.orders.map(function (order) { return Number(order.id); });
    var html = '<div class="edit-assignments"><h4>' + escapeRouteHtml(daDriverName(driverId)) + '</h4><div class="assignments-list">';
    driverOrders.orders.forEach(function (order) {
        var isLocked = ['delivered', 'in_transit'].indexOf(order.delivery_status || '') !== -1;
        html += '<div class="assignment-item' + (isLocked ? ' assignment-item-locked' : '') + '" data-order-id="' + Number(order.id) + '">'
            + daEditRowInner(order, Number(order.route_order) || 0, isLocked) + '</div>';
    });
    html += '</div>';
    var unrouted = (CFG.dailyOrders || []).filter(function (order) { return !order.assigned_driver_id; });
    if (unrouted.length) {
        html += '<div class="add-assignment"><select id="add-order-select" onchange="addAssignment(this.value)"><option value="">'
            + escapeRouteHtml(daText('edit_add')) + '</option>';
        unrouted.forEach(function (order) {
            html += '<option value="' + Number(order.id) + '">' + escapeRouteHtml(order.customer_name + ' - ' + (order.address || '')) + '</option>';
        });
        html += '</select></div>';
    }
    html += '</div>';
    document.getElementById('edit-assignments-content').innerHTML = html;
    document.getElementById('edit-modal').style.display = 'flex';
}

function addAssignment(orderId) {
    if (!orderId) {
        return;
    }
    var order = (CFG.dailyOrders || []).find(function (o) { return String(o.id) === String(orderId); });
    if (!order) {
        return;
    }
    var list = document.querySelector('#edit-assignments-content .assignments-list');
    var item = document.createElement('div');
    item.className = 'assignment-item';
    item.dataset.orderId = String(Number(orderId));
    item.innerHTML = daEditRowInner({ id: orderId, customer_name: order.customer_name, address: order.address, scheduled_delivery_time: '' },
        list.querySelectorAll('.assignment-item').length + 1, false);
    list.appendChild(item);
    document.getElementById('add-order-select').value = '';
}

function removeAssignment(orderId) {
    var item = document.querySelector('#edit-assignments-content .assignment-item[data-order-id="' + Number(orderId) + '"]');
    if (item) {
        item.remove();
    }
}

// mode: 'replace' rewrites the driver's route; 'reorder' keeps omitted stops;
// 'append' adds without clearing existing stops
function saveAssignments(assignments, mode) {
    var fromModal = !assignments;
    if (fromModal) {
        assignments = [];
        document.querySelectorAll('#edit-assignments-content .assignment-item').forEach(function (item) {
            var routeOrder = item.querySelector('.route-order-input').value;
            if (item.dataset.orderId && routeOrder) {
                assignments.push({
                    daily_order_id: item.dataset.orderId,
                    driver_id: currentDriverId,
                    route_order: routeOrder,
                    scheduled_delivery_time: item.querySelector('.delivery-time-input').value || null
                });
            }
        });
        mode = 'replace';
    }
    var saveMode = mode === 'append' || mode === 'reorder' ? mode : 'replace';
    var driverId = currentDriverId || (assignments[0] && assignments[0].driver_id);
    if (!driverId) {
        return;
    }
    if (assignments.length === 0 && saveMode !== 'replace') {
        return;
    }
    if (assignments.length === 0 && !window.confirm('Clear every movable stop from this driver\'s route for this date?')) {
        return;
    }
    daBusy(true);
    daPost({
        action: 'assign_orders',
        mode: saveMode,
        driver_id: driverId,
        delivery_date: CFG.selectedDate,
        assignments: assignments,
        seen_order_ids: fromModal ? daEditSeenIds : null
    }).then(function (data) {
        if (!data.success) {
            throw new Error(data.error || 'Could not save');
        }
        if (fromModal) {
            closeEditModal();
        }
        daToast(data.message || daText('order_saved', { driver: daDriverName(driverId) }));
        if (data.warning) {
            daToast(data.warning, { type: 'warn' });
        }
        var line = daStopLimitLine(daDriverName(driverId), Number(data.stop_count) || 0);
        if (line && saveMode !== 'append') {
            daToast(line, { type: 'warn' });
        }
        return daRefresh();
    }).catch(function (error) {
        // Refused because the route changed: close the editor and show the
        // board as it is now, so the next edit starts from the truth.
        daFail(error);
        if (fromModal) {
            closeEditModal();
        }
        return daRefresh();
    }).finally(function () { daBusy(false); });
}

function closeEditModal() {
    document.getElementById('edit-modal').style.display = 'none';
    currentDriverId = null;
}

/* ------------------------------------------------------------------ */
/* Add a stop (modal)                                                  */
/* ------------------------------------------------------------------ */

function buildStandingProductOptions(selectedId) {
    var byLine = {};
    (CFG.productsForStanding || []).forEach(function (p) {
        var line = p.product_line_name || 'Other';
        (byLine[line] = byLine[line] || []).push(p);
    });
    var html = '<option value="">…</option>';
    Object.keys(byLine).sort().forEach(function (line) {
        html += '<optgroup label="' + escapeRouteHtml(line) + '">';
        byLine[line].forEach(function (p) {
            var sel = parseInt(selectedId, 10) === parseInt(p.id, 10) ? ' selected' : '';
            html += '<option value="' + Number(p.id) + '"' + sel + '>' + escapeRouteHtml(p.name) + '</option>';
        });
        html += '</optgroup>';
    });
    return html;
}

function resetAddCustomerModal() {
    document.getElementById('add-customer-search').value = '';
    document.getElementById('add-customer-save-standing-route').checked = false;
    document.getElementById('add-customer-apply-pan-dulce').value = '0';
    document.getElementById('add-customer-standing-rows').innerHTML = '';
    document.getElementById('add-customer-status').textContent = '';
    var emptyActions = document.getElementById('add-customer-empty-actions');
    if (emptyActions) {
        emptyActions.hidden = true;
    }
    setAddCustomerStandingOptionsVisibility();
    filterAddCustomerOptions();
}

function setAddCustomerStandingOptionsVisibility() {
    var on = document.getElementById('add-customer-save-standing-route').checked;
    document.getElementById('add-customer-standing-section').hidden = !on;
    if (!on) {
        document.getElementById('add-customer-apply-pan-dulce').value = '0';
    }
}

function openAddCustomerModal(driverId) {
    driverId = parseInt(driverId, 10);
    document.getElementById('add-customer-driver-id').value = driverId > 0 ? String(driverId) : '';
    var driverSelect = document.getElementById('add-customer-driver-select');
    if (driverSelect && driverId > 0) {
        driverSelect.value = String(driverId);
    }
    resetAddCustomerModal();
    document.getElementById('add-customer-modal').style.display = 'flex';
    window.setTimeout(function () { document.getElementById('add-customer-search').focus(); }, 0);
}

function closeAddCustomerModal() {
    document.getElementById('add-customer-modal').style.display = 'none';
}

function filterAddCustomerOptions() {
    var searchEl = document.getElementById('add-customer-search');
    var selectEl = document.getElementById('add-customer-select');
    if (!searchEl || !selectEl) {
        return;
    }
    var query = searchEl.value.trim().toLowerCase();
    Array.from(selectEl.options).forEach(function (opt) {
        var blob = (opt.dataset.search || opt.textContent || '').toLowerCase();
        opt.hidden = query !== '' && blob.indexOf(query) === -1;
    });
    var visible = Array.from(selectEl.options).filter(function (opt) { return !opt.hidden; });
    if (visible.length > 0 && (!selectEl.value || (selectEl.selectedOptions[0] && selectEl.selectedOptions[0].hidden))) {
        selectEl.value = visible[0].value;
    }
}

function addStandingOrderRow(productId, quantity) {
    var row = document.createElement('div');
    row.className = 'add-customer-standing-row';
    row.innerHTML = '<select class="standing-product-select">' + buildStandingProductOptions(productId || '') + '</select>'
        + '<input type="number" class="standing-qty-input" min="1" step="1" value="' + (Number(quantity) || 1) + '">'
        + '<button type="button" class="btn btn-sm btn-outline-danger" onclick="this.closest(\'.add-customer-standing-row\').remove()">&times;</button>';
    document.getElementById('add-customer-standing-rows').appendChild(row);
    document.getElementById('add-customer-apply-pan-dulce').value = '0';
}

function applyPanDulceInAddModal() {
    document.getElementById('add-customer-standing-rows').innerHTML = '';
    document.getElementById('add-customer-apply-pan-dulce').value = '1';
    document.getElementById('add-customer-status').textContent = 'Pan Dulce ✓';
}

function collectStandingOrderLines() {
    if (!document.getElementById('add-customer-save-standing-route').checked) {
        return [];
    }
    var lines = [];
    document.querySelectorAll('#add-customer-standing-rows .add-customer-standing-row').forEach(function (row) {
        var productId = parseInt(row.querySelector('.standing-product-select').value, 10);
        var quantity = parseInt(row.querySelector('.standing-qty-input').value, 10);
        if (productId > 0 && quantity > 0) {
            lines.push({ product_id: productId, quantity: quantity });
        }
    });
    return lines;
}

function submitAddCustomerToRoute(extra) {
    extra = extra || {};
    var customerId = parseInt(document.getElementById('add-customer-select').value, 10);
    var driverId = parseInt(document.getElementById('add-customer-driver-select').value, 10);
    var saveStanding = document.getElementById('add-customer-save-standing-route').checked;
    var applyPanDulce = saveStanding && document.getElementById('add-customer-apply-pan-dulce').value === '1';
    var statusEl = document.getElementById('add-customer-status');
    if (!customerId || !driverId) {
        document.getElementById(customerId ? 'add-customer-driver-select' : 'add-customer-search').focus();
        return;
    }
    var assigned = parseInt((CFG.assignedCustomerIdsToday || {})[String(customerId)] || 0, 10);
    if (assigned > 0 && assigned === driverId && !extra.restoreStanding && !extra.keepEmpty) {
        statusEl.textContent = daDriverName(driverId) + ' ✓';
        return;
    }
    if (assigned > 0 && assigned !== driverId && !extra.restoreStanding && !extra.keepEmpty) {
        var option = document.querySelector('#add-customer-select option[value="' + customerId + '"]');
        var store = option ? option.textContent.trim().split(' - ')[0] : '';
        if (!window.confirm(daText('moved_one', { store: store, driver: daDriverName(driverId) }) + '?')) {
            return;
        }
    }
    statusEl.textContent = daText('working');
    var emptyActions = document.getElementById('add-customer-empty-actions');
    if (emptyActions && !extra.restoreStanding && !extra.keepEmpty) {
        emptyActions.hidden = true;
    }
    daPost({
        action: 'add_customer_to_route',
        customer_id: customerId,
        driver_id: driverId,
        delivery_date: CFG.selectedDate,
        save_standing_route: saveStanding ? '1' : '0',
        apply_pan_dulce: applyPanDulce ? '1' : '0',
        standing_order_lines: collectStandingOrderLines(),
        restore_standing: extra.restoreStanding ? '1' : null,
        keep_empty: extra.keepEmpty ? '1' : null
    }).then(function (data) {
        if (data && data.needs_restore) {
            document.getElementById('add-customer-empty-warning').textContent = data.message || CFG.emptyOrderWarning || '';
            if (emptyActions) {
                emptyActions.hidden = false;
            }
            statusEl.textContent = '';
            return null;
        }
        if (!data.success) {
            throw new Error(data.error || 'Could not add the stop');
        }
        closeAddCustomerModal();
        daToast(data.message || 'OK');
        var line = daStopLimitLine(daDriverName(driverId), daStopCount(driverId) + 1);
        if (line) {
            daToast(line, { type: 'warn' });
        }
        return daRefresh();
    }).catch(function (error) {
        statusEl.textContent = '';
        daFail(error);
    });
}

/* ------------------------------------------------------------------ */
/* Start                                                               */
/* ------------------------------------------------------------------ */

document.addEventListener('DOMContentLoaded', function () {
    var restoreBtn = document.getElementById('add-customer-restore-btn');
    if (restoreBtn) {
        restoreBtn.addEventListener('click', function () { submitAddCustomerToRoute({ restoreStanding: true }); });
    }
    var keepEmptyBtn = document.getElementById('add-customer-keep-empty-btn');
    if (keepEmptyBtn) {
        keepEmptyBtn.addEventListener('click', function () { submitAddCustomerToRoute({ keepEmpty: true }); });
    }
    document.querySelectorAll('.modal-overlay').forEach(function (overlay) {
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) {
                overlay.style.display = 'none';
            }
        });
    });

    daApplyCollapsed();
    daUpdateSelection();

    // A saved-flash URL should not show the message again on reload.
    var clean = daCleanUrl();
    if (clean.toString() !== window.location.href) {
        window.history.replaceState(null, '', clean.toString());
    }

    var page = document.getElementById('da-page');
    var focus = null;
    if (page && page.classList.contains('da-filter-unassigned')) {
        focus = document.getElementById('unassigned-orders');
    } else if (page && page.classList.contains('da-filter-failed')) {
        focus = document.querySelector('.da-stop.is-failed');
    } else if (/^#order-\d+$/.test(window.location.hash)) {
        focus = document.querySelector(window.location.hash);
    }
    if (focus) {
        var section = focus.closest('.da-driver');
        if (section && section.classList.contains('is-collapsed')) {
            daToggle(section.getAttribute('data-driver-id'), false);
        }
        window.setTimeout(function () {
            focus.scrollIntoView({ block: 'center' });
            focus.classList.add('da-flash');
        }, 50);
    }
});
