<?php
// includes/footer.php
$flashMessages = $flash ?? (function_exists('getFlash') ? getFlash() : []);
?>
    </div><!-- /.lms-content -->
</div><!-- /.lms-main -->
</div><!-- /.lms-app -->

<!-- Toast Container -->
<div class="lms-toast-container" id="toastContainer"></div>

<!-- Confirm Modal (Theme-Based) -->
<div class="lms-modal-overlay lms-confirm-overlay" id="lmsConfirmOverlay" aria-hidden="true">
    <div class="lms-modal" role="dialog" aria-modal="true" aria-labelledby="lmsConfirmTitle">
        <div class="lms-modal-header">
            <div class="lms-modal-title" id="lmsConfirmTitle">Confirm</div>
            <button type="button" class="lms-modal-close" id="lmsConfirmClose" aria-label="Close">
                <i class="bi bi-x"></i>
            </button>
        </div>
        <div class="lms-modal-body">
            <div id="lmsConfirmMessage" style="color:var(--text-muted);"></div>
        </div>
        <div class="lms-modal-footer">
            <button type="button" class="btn-lms btn-lms-ghost" id="lmsConfirmCancel">Cancel</button>
            <button type="button" class="btn-lms btn-lms-primary" id="lmsConfirmOk">Confirm</button>
        </div>
    </div>
</div>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>

<script>
// ── Sidebar Toggle (mobile) ──────────────────────────────────
const sidebar = document.getElementById('lmsSidebar');
const sidebarToggle = document.getElementById('sidebarToggle');
if (sidebar && sidebarToggle) {
    const DESKTOP_MQ = '(min-width: 993px)';
    const sidebarMedia = window.matchMedia(DESKTOP_MQ);
    const STORAGE_KEY = 'dowera_sidebar_hidden';

    const isDesktop = () => sidebarMedia.matches;
    const applyDesktopState = (hidden) => {
        document.body.classList.toggle('sidebar-hidden', !!hidden);
    };
    const updateToggleIcon = () => {
        const icon = sidebarToggle.querySelector('i');
        if (!icon) return;
        if (isDesktop()) {
            icon.className = document.body.classList.contains('sidebar-hidden')
                ? 'bi bi-chevron-double-right'
                : 'bi bi-chevron-double-left';
        } else {
            icon.className = sidebar.classList.contains('open') ? 'bi bi-x-lg' : 'bi bi-list';
        }
    };

    try {
        const savedHidden = localStorage.getItem(STORAGE_KEY) === '1';
        if (isDesktop()) applyDesktopState(savedHidden);
        else applyDesktopState(false);
    } catch (e) {}
    updateToggleIcon();

    sidebarToggle.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        if (isDesktop()) {
            const hidden = !document.body.classList.contains('sidebar-hidden');
            applyDesktopState(hidden);
            try { localStorage.setItem(STORAGE_KEY, hidden ? '1' : '0'); } catch (err) {}
        } else {
            sidebar.classList.toggle('open');
        }
        updateToggleIcon();
    });

    // Close mobile sidebar on outside click
    document.addEventListener('click', (e) => {
        if (!isDesktop() &&
            sidebar.classList.contains('open') &&
            !sidebar.contains(e.target) &&
            !sidebarToggle.contains(e.target)) {
            sidebar.classList.remove('open');
            updateToggleIcon();
        }
    });

    window.addEventListener('resize', () => {
        if (isDesktop()) {
            sidebar.classList.remove('open');
            try {
                const savedHidden = localStorage.getItem(STORAGE_KEY) === '1';
                applyDesktopState(savedHidden);
            } catch (e) {}
        } else {
            applyDesktopState(false);
        }
        updateToggleIcon();
    });
}

// ── UI Counts (AJAX) ─────────────────────────────────────────
(function () {
    const elPending = document.getElementById('sidebarPendingBadge');
    const elDue = document.getElementById('sidebarDueFollowupsBadge');
    const elNotif = document.getElementById('topbarUnreadNotifBadge');
    if (!elPending && !elDue && !elNotif) return;

    function setBadge(el, value) {
        if (!el) return;
        const n = Number(value || 0);
        if (Number.isFinite(n) && n > 0) {
            el.textContent = String(n);
            el.style.display = 'inline-flex';
        } else {
            el.textContent = '';
            el.style.display = 'none';
        }
    }

    fetch('<?= BASE_URL ?>pages/api/ui_counts.php', { credentials: 'same-origin' })
        .then(r => (r && r.ok) ? r.json() : null)
        .then(data => {
            if (!data) return;
            setBadge(elPending, data.pending_inquiries);
            setBadge(elDue, data.due_followups);
            setBadge(elNotif, data.unread_notifications);
        })
        .catch(() => {});
})();

// Live notifications (bell dropdown + toast + redirect)
(function () {
    const wrap = document.getElementById('notifWrap');
    const btn = document.getElementById('notifBtn');
    const dd = document.getElementById('notifDropdown');
    const listEl = document.getElementById('notifList');
    const markAllBtn = document.getElementById('notifMarkAllBtn');
    const badgeEl = document.getElementById('topbarUnreadNotifBadge');
    if (!wrap || !btn || !dd || !listEl || !markAllBtn || !badgeEl) return;

    const API_URL = '<?= BASE_URL ?>pages/api/notifications.php';
    const SEEN_KEY = 'dowera_seen_notif_ids';
    const BROWSER_NOTIF_KEY = 'dowera_browser_notif_asked';
    let initialLoaded = false;
    let seen = {};

    function esc(s) {
        return String(s || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function canUseBrowserNotif() {
        return typeof window.Notification !== 'undefined';
    }

    function ensureBrowserNotifPermission() {
        if (!canUseBrowserNotif()) return Promise.resolve('denied');
        if (Notification.permission === 'granted' || Notification.permission === 'denied') {
            return Promise.resolve(Notification.permission);
        }
        return Notification.requestPermission().then((p) => {
            try { localStorage.setItem(BROWSER_NOTIF_KEY, '1'); } catch (e) {}
            return p;
        }).catch(() => 'denied');
    }

    function showBrowserNotification(title, body, url) {
        if (!canUseBrowserNotif() || Notification.permission !== 'granted') return;
        try {
            const n = new Notification(String(title || 'DOWERA Systems'), {
                body: String(body || ''),
                icon: '<?= BASE_URL ?>assets/img/dowera_logo.png',
                tag: 'dowera-' + String(url || Date.now()),
                renotify: true
            });
            n.onclick = function () {
                try { window.focus(); } catch (e) {}
                if (url) window.location.href = url;
                try { n.close(); } catch (e2) {}
            };
            setTimeout(() => { try { n.close(); } catch (e) {} }, 12000);
        } catch (e) {}
    }

    function loadSeen() {
        try {
            const raw = sessionStorage.getItem(SEEN_KEY);
            const arr = JSON.parse(raw || '[]');
            if (!Array.isArray(arr)) return {};
            const out = {};
            arr.forEach((id) => {
                const n = Number(id);
                if (Number.isFinite(n) && n > 0) out[n] = 1;
            });
            return out;
        } catch (e) {
            return {};
        }
    }

    function saveSeen() {
        try {
            const ids = Object.keys(seen)
                .map((id) => Number(id))
                .filter((id) => Number.isFinite(id) && id > 0)
                .sort((a, b) => b - a)
                .slice(0, 300);
            const compact = {};
            ids.forEach((id) => { compact[id] = 1; });
            seen = compact;
            sessionStorage.setItem(SEEN_KEY, JSON.stringify(ids));
        } catch (e) {}
    }

    function shouldAlertNotif(n) {
        const id = Number(n && n.id ? n.id : 0);
        if (id <= 0 || !!n.is_read) return false;
        // Toast once per session
        return !seen[id];
    }

    function markAlerted(n) {
        const id = Number(n && n.id ? n.id : 0);
        if (id <= 0) return;
        seen[id] = 1;
        saveSeen();
    }

    function setUnreadBadge(value) {
        const n = Number(value || 0);
        if (Number.isFinite(n) && n > 0) {
            badgeEl.textContent = String(n);
            badgeEl.style.display = 'inline-flex';
        } else {
            badgeEl.textContent = '';
            badgeEl.style.display = 'none';
        }
    }

    function removeProdToast(id) {
        const container = document.getElementById('toastContainer');
        if (!container) return;
        const el = container.querySelector('[data-prod-notif-id="' + String(id) + '"]');
        if (el) el.remove();
    }

    function clearAllProdToasts() {
        const container = document.getElementById('toastContainer');
        if (!container) return;
        container.querySelectorAll('[data-prod-notif-id]').forEach((el) => el.remove());
    }

    function syncPersistentProductionNotifs(items) {
        const container = document.getElementById('toastContainer');
        if (!container || !Array.isArray(items)) return;

        const activeUnreadProdIds = new Set();
        items.forEach((n) => {
            if (!n || n.is_read || n.reference_type !== 'production') return;
            const id = Number(n.id || 0);
            if (id <= 0) return;
            activeUnreadProdIds.add(String(id));

            const t = esc(n.title || 'Production Notification');
            const mHtml = esc(n.message || '').replace(/\n/g, '<br>');
            const dt = esc(n.created_at_formatted || n.created_at || '');
            const url = esc(n.url || '<?= BASE_URL ?>pages/production.php');
            const msgSig = String(n.message || '');

            let toast = container.querySelector('[data-prod-notif-id="' + String(id) + '"]');
            if (toast) {
                // Same notif id: refresh body when project-wise message changes
                if (toast.getAttribute('data-msg-sig') === msgSig) return;
                toast.setAttribute('data-msg-sig', msgSig);
                const bodyEl = toast.querySelector('[data-role="prod-notif-body"]');
                if (bodyEl) bodyEl.innerHTML = mHtml;
                return;
            }

            toast = document.createElement('div');
            toast.className = 'lms-toast info';
            toast.setAttribute('data-prod-notif-id', String(id));
            toast.setAttribute('data-msg-sig', msgSig);
            toast.style.flexDirection = 'column';
            toast.style.alignItems = 'stretch';
            toast.style.gap = '8px';
            toast.style.maxWidth = '380px';
            toast.innerHTML = `
                <div style="display:flex;align-items:flex-start;gap:10px;">
                    <i class="bi bi-info-circle-fill" style="color:#60a5fa;font-size:1.1rem;flex-shrink:0;margin-top:2px;"></i>
                    <div style="flex:1;min-width:0;">
                        <div style="font-weight:700;font-size:13px;line-height:1.3;">${t}</div>
                        ${mHtml ? `<div data-role="prod-notif-body" style="font-size:12px;opacity:.9;margin-top:4px;line-height:1.4;max-height:220px;overflow:auto;">${mHtml}</div>` : ''}
                    </div>
                </div>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding-top:6px;border-top:1px solid rgba(148,163,184,0.22);">
                    <span style="font-size:11px;opacity:.7;white-space:nowrap;"><i class="bi bi-clock me-1"></i>${dt}</span>
                    <div style="display:flex;align-items:center;gap:6px;">
                        <a href="${url}" class="btn btn-sm btn-outline-secondary py-0 px-2" style="font-size:11px;">View</a>
                        <button type="button" class="btn btn-sm btn-primary py-0 px-2" data-role="prod-mark-read" style="font-size:11px;">Mark as read</button>
                    </div>
                </div>
            `;
            const markBtn = toast.querySelector('[data-role="prod-mark-read"]');
            if (markBtn) {
                markBtn.addEventListener('click', function () {
                    // Optimistic: remove toast immediately, no waiting on "Marking..."
                    toast.remove();
                    const cur = Number(badgeEl.textContent || 0);
                    if (Number.isFinite(cur) && cur > 0) setUnreadBadge(cur - 1);
                    callApi('mark_read', { id: id }, 'POST')
                        .then((data) => {
                            if (data && typeof data.unread !== 'undefined') {
                                setUnreadBadge(data.unread);
                            }
                            // Soft refresh dropdown list only if open (no toast rebuild delay)
                            if (dd.classList.contains('open')) {
                                refresh(false, true);
                            }
                        })
                        .catch(() => {
                            showToast('Failed to mark notification as read', 'error', 2500);
                            refresh(false, true);
                        });
                });
            }
            container.appendChild(toast);
        });

        container.querySelectorAll('[data-prod-notif-id]').forEach((el) => {
            const id = el.getAttribute('data-prod-notif-id');
            if (!activeUnreadProdIds.has(id)) el.remove();
        });
    }

    function renderList(items) {
        if (!Array.isArray(items) || items.length === 0) {
            listEl.innerHTML = '<div class="notif-dd-empty">No notifications yet.</div>';
            return;
        }
        listEl.innerHTML = items.map((n) => {
            const unread = n && !n.is_read ? ' unread' : '';
            const title = esc(n && n.title ? n.title : 'Notification');
            const msg = esc(n && n.message ? n.message : '').replace(/\n/g, '<br>');
            const ago = esc(n && n.time_ago ? n.time_ago : '');
            const dt = esc(n && n.created_at_formatted ? n.created_at_formatted : '');
            const metaText = dt && ago ? `${dt} · ${ago}` : (dt || ago);
            const url = esc(n && n.url ? n.url : '<?= BASE_URL ?>pages/dashboard.php');
            const id = Number(n && n.id ? n.id : 0);
            return `
                <a href="${url}" class="notif-item${unread}" data-id="${id}" data-url="${url}">
                    <div class="notif-item-title">${title}</div>
                    <div class="notif-item-msg">${msg}</div>
                    <div class="notif-item-meta">${metaText}</div>
                </a>
            `;
        }).join('');
    }

    async function callApi(action, payload, method) {
        const useMethod = method || 'GET';
        if (useMethod === 'POST') {
            const fd = new FormData();
            fd.append('action', action);
            Object.keys(payload || {}).forEach((k) => fd.append(k, String(payload[k])));
            const res = await fetch(API_URL, { method: 'POST', body: fd, credentials: 'same-origin' });
            const text = await res.text();
            let data = null;
            try { data = JSON.parse(text); } catch (e) { data = null; }
            if (!res.ok || !data || data.ok === false) throw new Error((data && data.msg) ? data.msg : 'Notification request failed');
            return data;
        }
        const qs = new URLSearchParams({ action: action });
        Object.keys(payload || {}).forEach((k) => qs.set(k, String(payload[k])));
        const res = await fetch(API_URL + '?' + qs.toString(), { credentials: 'same-origin' });
        const text = await res.text();
        let data = null;
        try { data = JSON.parse(text); } catch (e) { data = null; }
        if (!res.ok || !data || data.ok === false) throw new Error((data && data.msg) ? data.msg : 'Notification request failed');
        return data;
    }

    async function refresh(showLiveToast, forceRender) {
        try {
            const data = await callApi('list', { limit: 30 }, 'GET');
            const items = Array.isArray(data.notifications) ? data.notifications : [];
            setUnreadBadge(data.unread || 0);
            syncPersistentProductionNotifs(items);

            if (forceRender || dd.classList.contains('open') || !initialLoaded) {
                renderList(items);
            }

            if (!initialLoaded) {
                items.forEach((n) => {
                    const id = Number(n && n.id ? n.id : 0);
                    if (id <= 0) return;
                    seen[id] = 1;
                });
                saveSeen();
                initialLoaded = true;
                return;
            }

            if (showLiveToast) {
                let hasAlert = false;
                items.forEach((n) => {
                    if (!shouldAlertNotif(n)) return;
                    markAlerted(n);
                    hasAlert = true;
                    const t = String(n.title || 'Notification');
                    const m = String(n.message || '');
                    const url = String(n.url || '<?= BASE_URL ?>pages/dashboard.php');
                    if (n.reference_type !== 'production') {
                        showToast(t + (m ? (': ' + m) : ''), 'info', 5000);
                    }
                    showBrowserNotification(t, m, url);
                    try {
                        window.dispatchEvent(new CustomEvent('dowera:new-notification', { detail: n }));
                    } catch (e2) {}
                });
                if (hasAlert) {
                    renderList(items);
                }
            }
        } catch (e) {}
    }

    seen = loadSeen();

    // Ask browser permission once (or when user opens bell)
    if (canUseBrowserNotif() && Notification.permission === 'default') {
        try {
            if (localStorage.getItem(BROWSER_NOTIF_KEY) !== '1') {
                // Wait for a user gesture soon; also ask on first bell click below
            }
        } catch (e) {}
    }

    btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        ensureBrowserNotifPermission();
        const willOpen = !dd.classList.contains('open');
        if (willOpen && typeof window.closeTopbarSettings === 'function') {
            window.closeTopbarSettings();
        }
        dd.classList.toggle('open');
        if (dd.classList.contains('open')) refresh(false, true);
    });

    markAllBtn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        clearAllProdToasts();
        setUnreadBadge(0);
        callApi('mark_all_read', {}, 'POST')
            .then(() => {
                showToast('All notifications marked as read', 'success', 1800);
                if (dd.classList.contains('open')) refresh(false, true);
            })
            .catch(() => {
                showToast('Failed to mark notifications', 'error', 2500);
                refresh(false, true);
            });
    });

    listEl.addEventListener('click', function (e) {
        const item = e.target.closest('.notif-item');
        if (!item) return;
        e.preventDefault();
        const id = Number(item.getAttribute('data-id') || 0);
        const url = item.getAttribute('data-url') || '<?= BASE_URL ?>pages/dashboard.php';
        const go = () => { window.location.href = url; };
        if (id > 0) {
            removeProdToast(id);
            callApi('mark_read', { id: id }, 'POST').finally(go);
        } else {
            go();
        }
    });

    document.addEventListener('click', function (e) {
        if (!wrap.contains(e.target)) dd.classList.remove('open');
    });

    window.refreshTopbarNotifications = function (showToast) {
        refresh(!!showToast, true);
    };

    refresh(false, true);
    setInterval(() => refresh(true, false), 10000);

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') refresh(true, true);
    });
    window.addEventListener('focus', function () {
        refresh(true, false);
    });
})();

// —— Global DataTable (theme-wise for all grid views) ————————————————
(function () {
    if (!window.jQuery || !jQuery.fn || !jQuery.fn.DataTable) return;
    const $ = window.jQuery;

    const shouldSkipTable = ($table) => {
        if (!$table || !$table.length) return true;
        if ($table.attr('data-no-datatable') === '1') return true;
        if ($table.hasClass('no-datatable')) return true;
        if ($table.closest('.no-datatable').length) return true;
        const id = ($table.attr('id') || '').toLowerCase();
        if (id === 'ordertable' || id === 'permmatrix') return true;
        if (!$table.find('thead th').length) return true;
        return false;
    };

    const toPlainText = (html) => {
        return $('<div>').html(html).text().replace(/\s+/g, ' ').trim();
    };

    const addColumnFilters = ($table, dtApi) => {
        const rawMaxFilters = $table.attr('data-dt-max-filters');
        const maxFilters = rawMaxFilters === undefined || rawMaxFilters === null || rawMaxFilters === ''
            ? 0
            : Number(rawMaxFilters);
        if (maxFilters <= 0) return;

        const $wrap = $table.closest('.dataTables_wrapper');
        if (!$wrap.length) return;
        if ($wrap.prev('.dt-theme-filters').length) return;

        const $row = $('<div class="dt-theme-filters d-flex flex-wrap gap-2"></div>');
        let added = 0;

        dtApi.columns().every(function (colIdx) {
            if (added >= maxFilters) return;
            const headerText = toPlainText(this.header().innerHTML).toLowerCase();
            if (!headerText || headerText === '#' || headerText === 'action' || headerText === 'actions') return;

            const seen = {};
            const unique = [];
            this.data().each(function (d) {
                const txt = toPlainText(d);
                if (!txt) return;
                const key = txt.toLowerCase();
                if (!seen[key]) {
                    seen[key] = true;
                    unique.push(txt);
                }
            });

            if (unique.length < 2 || unique.length > 30) return;
            unique.sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));

            const label = headerText.length > 18 ? headerText.slice(0, 18) + '…' : headerText;
            const $select = $('<select class="dt-col-filter"><option value="">All ' + label + '</option></select>');
            unique.forEach((v) => {
                const esc = $.fn.dataTable.util.escapeRegex(v);
                $('<option>').val(esc).text(v).appendTo($select);
            });

            $select.on('change', () => {
                const val = $select.val();
                this.search(val ? '^' + val + '$' : '', true, false).draw();
            });

            $row.append($('<div class="dt-col-filter-wrap"></div>').append($select));
            added += 1;
        });

        if (added > 0) {
            $wrap.before($row);
        }
    };

    $('table').each(function () {
        const $table = $(this);
        if (shouldSkipTable($table)) return;
        if ($.fn.dataTable.isDataTable(this)) return;

        const attrFlag = (name, defVal) => {
            const raw = $table.attr(name);
            if (raw === undefined || raw === null || raw === '') return defVal;
            const v = String(raw).toLowerCase();
            return !(v === '0' || v === 'false' || v === 'no');
        };
        const enableSearch = attrFlag('data-dt-search', true);
        const enableLength = attrFlag('data-dt-length', true);
        const enableInfo = attrFlag('data-dt-info', true);
        const enableOrdering = attrFlag('data-dt-ordering', true);

        const noSort = [];
        $table.find('thead th').each(function (idx) {
            const txt = toPlainText($(this).text()).toLowerCase();
            if ($(this).hasClass('no-sort') || txt === 'action' || txt === 'actions' || txt === '#') {
                noSort.push(idx);
            }
        });

        const pageLen = parseInt($table.data('dtPageLength') || '10', 10);
        const topLeft = enableSearch ? "<'col-md-6'f>" : '';
        const topRight = enableLength ? "<'col-md-6 d-flex justify-content-md-end'l>" : '';
        const topRow = (topLeft || topRight) ? ("<'row g-2 mb-2'" + topLeft + topRight + ">") : '';
        const bottomLeft = enableInfo ? "<'col-md-5'i>" : '';
        const domLayout =
            topRow +
            "rt" +
            "<'row g-2 mt-2'" + bottomLeft + "<'col-md-7 d-flex justify-content-md-end'p>>";

        const opts = {
            responsive: true,
            autoWidth: false,
            ordering: enableOrdering,
            searching: enableSearch,
            paging: true,
            info: enableInfo,
            lengthChange: enableLength,
            order: [],
            pageLength: Number.isFinite(pageLen) && pageLen > 0 ? pageLen : 10,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
            dom: domLayout,
            language: {
                search: '',
                searchPlaceholder: 'Search records...',
                lengthMenu: 'Show _MENU_',
                info: 'Showing _START_ to _END_ of _TOTAL_ entries',
                infoEmpty: 'Showing 0 to 0 of 0 entries',
                zeroRecords: 'No matching records found',
                paginate: { previous: 'Prev', next: 'Next' }
            }
        };
        if (noSort.length) {
            opts.columnDefs = [{ targets: noSort, orderable: false }];
        }

        const dt = $table.DataTable(opts);
        addColumnFilters($table, dt);
    });
})();

// ── Theme Confirm Modal (replaces window.confirm) ─────────────
(function () {
    const overlay = document.getElementById('lmsConfirmOverlay');
    const titleEl = document.getElementById('lmsConfirmTitle');
    const msgEl = document.getElementById('lmsConfirmMessage');
    const okBtn = document.getElementById('lmsConfirmOk');
    const cancelBtn = document.getElementById('lmsConfirmCancel');
    const closeBtn = document.getElementById('lmsConfirmClose');
    if (!overlay || !titleEl || !msgEl || !okBtn || !cancelBtn || !closeBtn) return;

    let resolver = null;
    let lastActive = null;

    function close(result) {
        overlay.classList.remove('active');
        overlay.setAttribute('aria-hidden', 'true');
        if (typeof resolver === 'function') resolver(result);
        resolver = null;
        if (lastActive && typeof lastActive.focus === 'function') lastActive.focus();
        lastActive = null;
    }

    function open(opts) {
        const o = opts || {};
        titleEl.textContent = o.title || 'Confirm';
        msgEl.textContent = o.message || 'Are you sure?';
        okBtn.textContent = o.okText || 'Confirm';
        cancelBtn.textContent = o.cancelText || 'Cancel';
        lastActive = document.activeElement;

        overlay.classList.add('active');
        overlay.setAttribute('aria-hidden', 'false');
        setTimeout(() => okBtn.focus(), 0);

        return new Promise((resolve) => {
            resolver = resolve;
        });
    }

    okBtn.addEventListener('click', () => close(true));
    cancelBtn.addEventListener('click', () => close(false));
    closeBtn.addEventListener('click', () => close(false));

    overlay.addEventListener('click', (e) => {
        if (e.target === overlay) close(false);
    });

    document.addEventListener('keydown', (e) => {
        if (overlay.classList.contains('active') && e.key === 'Escape') close(false);
    });

    // Expose as global
    window.lmsConfirm = open;

    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (!(form instanceof HTMLFormElement)) return;
        const msg = form.getAttribute('data-confirm');
        if (!msg) return;

        e.preventDefault();

        open({
            title: form.getAttribute('data-confirm-title') || 'Confirm',
            message: msg,
            okText: form.getAttribute('data-confirm-ok') || 'Confirm',
            cancelText: form.getAttribute('data-confirm-cancel') || 'Cancel'
        }).then((ok) => {
            if (ok) form.submit();
        });
    }, true);
})();

// ── Toast Helper ─────────────────────────────────────────────
function showToast(message, type = 'success', duration = 3500) {
    const aliases = { ok: 'success', err: 'error', danger: 'error' };
    type = aliases[type] || type;
    const icons = {
        success: 'bi-check-circle-fill',
        error:   'bi-x-circle-fill',
        warning: 'bi-exclamation-triangle-fill',
        info:    'bi-info-circle-fill'
    };
    const colors = {
        success: '#4ade80',
        error:   '#f87171',
        warning: '#fbbf24',
        info:    '#60a5fa'
    };
    const toast = document.createElement('div');
    toast.className = `lms-toast ${type}`;
    toast.innerHTML = `
        <i class="bi ${icons[type] || 'bi-info-circle-fill'}" style="color:${colors[type]};font-size:1.1rem;flex-shrink:0;"></i>
        <span style="flex:1;">${message}</span>
        <button onclick="this.parentElement.remove()" style="background:none;border:none;color:rgba(255,255,255,0.4);cursor:pointer;padding:0;font-size:1rem;line-height:1;">
            <i class="bi bi-x"></i>
        </button>
    `;
    document.getElementById('toastContainer').appendChild(toast);
    setTimeout(() => {
        toast.style.transition = 'opacity 0.4s,transform 0.4s';
        toast.style.opacity = '0';
        toast.style.transform = 'translateX(20px)';
        setTimeout(() => toast.remove(), 400);
    }, duration);
}

// ── Session Flash Toasts ─────────────────────────────────────
(function () {
    const msgs = <?php echo json_encode($flashMessages, JSON_UNESCAPED_SLASHES); ?>;
    if (!Array.isArray(msgs) || msgs.length === 0) return;
    msgs.forEach(m => {
        if (!m || !m.message) return;
        const t = (m.type !== undefined && m.type !== null && String(m.type).trim() !== '') ? String(m.type) : 'info';
        // Let showToast() handle aliases (ok/err/danger -> success/error)
        showToast(String(m.message), t);
    });
})();

// ── URL Param Toast ──────────────────────────────────────────
(function () {
    const params = new URLSearchParams(window.location.search);
    if (params.get('success')) showToast(decodeURIComponent(params.get('success')), 'success');
    if (params.get('error'))   showToast(decodeURIComponent(params.get('error')), 'error');
})();

// ── Select2 (production + shared) ────────────────────────────
(function () {
    if (!window.jQuery || !jQuery.fn.select2) return;
    function initSelect2(ctx) {
        jQuery((ctx || document)).find('select.js-select2').each(function () {
            const $el = jQuery(this);
            if ($el.hasClass('select2-hidden-accessible')) return;
            const $modal = $el.closest('.modal');
            const searchOff = String($el.data('search') || '') === 'off';
            const clearOff = String($el.data('allow-clear') || '') === 'off';
            $el.select2({
                theme: 'bootstrap-5',
                width: '100%',
                placeholder: $el.data('placeholder') || 'Select',
                allowClear: clearOff ? false : !$el.prop('required'),
                minimumResultsForSearch: searchOff ? Infinity : 0,
                dropdownParent: $modal.length ? $modal : jQuery(document.body)
            });
        });
    }
    jQuery(function () { initSelect2(document); });
    window.initDoweraSelect2 = initSelect2;
})();
</script>
</body>
</html>
