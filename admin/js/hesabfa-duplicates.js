(function () {
    'use strict';

    var app = document.getElementById('hesabfa-dup-app');
    if (!app || !window.hesabfaDuplicates) return;

    var cfg = window.hesabfaDuplicates;
    var CHUNK = 50;
    var fa = new Intl.NumberFormat('fa-IR');
    var num = function (n) { return fa.format(n || 0); };

    var state = {
        type: 'name',
        page: 1,
        pages: 1,
        search: '',
        groups: [],
        keep: {},
        selected: {},
        busy: false,
        cancel: false
    };

    var el = {
        list: app.querySelector('.hesabfa-dup-list'),
        pagination: app.querySelector('.hesabfa-dup-pagination'),
        notice: app.querySelector('.hesabfa-dup-notice'),
        search: app.querySelector('.hesabfa-dup-search'),
        mode: app.querySelector('.hesabfa-dup-mode-select'),
        apply: app.querySelector('[data-action="apply"]'),
        auto: app.querySelector('[data-action="auto-clean"]'),
        modal: app.querySelector('.hesabfa-dup-modal'),
        modalTitle: app.querySelector('.hesabfa-dup-modal-title'),
        modalBody: app.querySelector('.hesabfa-dup-modal-body'),
        modalConfirm: app.querySelector('[data-modal="confirm"]'),
        modalCancel: app.querySelector('[data-modal="cancel"]'),
        progress: app.querySelector('.hesabfa-dup-progress'),
        progressBar: app.querySelector('.hesabfa-dup-progress-bar'),
        progressText: app.querySelector('.hesabfa-dup-progress-text')
    };

    var STATUS = {publish: 'منتشرشده', private: 'خصوصی', draft: 'پیش‌نویس', pending: 'در انتظار بررسی', future: 'زمان‌بندی‌شده'};

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    function post(action, data) {
        var body = new URLSearchParams();
        body.append('action', action);
        body.append('_ajax_nonce', cfg.nonce);
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (Array.isArray(v)) v.forEach(function (x) { body.append(k + '[]', x); });
            else body.append(k, v);
        });
        return fetch(cfg.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: body})
            .then(function (r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            })
            .then(function (json) {
                if (!json || !json.success) throw new Error((json && json.data && json.data.message) || 'خطای نامشخص');
                return json.data;
            });
    }

    function isCode() { return state.type === 'code'; }

    function notice(kind, html) {
        el.notice.className = 'hesabfa-dup-notice is-' + kind;
        el.notice.innerHTML = html;
        el.notice.hidden = false;
    }

    function setStat(name, value) {
        app.querySelectorAll('[data-stat="' + name + '"]').forEach(function (n) { n.textContent = num(value); });
    }

    function selectedIds() {
        return Object.keys(state.selected).filter(function (id) { return state.selected[id]; }).map(Number);
    }

    function memberById(id) {
        for (var i = 0; i < state.groups.length; i++) {
            for (var j = 0; j < state.groups[i].members.length; j++) {
                if (state.groups[i].members[j].id === id) return state.groups[i].members[j];
            }
        }
        return null;
    }

    function refreshSelectionUi() {
        var count = selectedIds().length;
        setStat('selected', count);
        el.apply.disabled = state.busy || count === 0;
        el.auto.disabled = state.busy;
        app.querySelectorAll('.hesabfa-dup-row').forEach(function (row) {
            var id = Number(row.dataset.id);
            var key = row.closest('.hesabfa-dup-group').dataset.key;
            var kept = state.keep[key] === id;
            row.classList.toggle('is-kept', kept);
            row.classList.toggle('is-selected', !!state.selected[id]);
            var cb = row.querySelector('.hesabfa-dup-check');
            cb.checked = !!state.selected[id];
            cb.disabled = kept || state.busy;
            row.querySelector('.hesabfa-dup-keep').disabled = state.busy;
        });
        app.querySelectorAll('.hesabfa-dup-group').forEach(function (g) {
            var n = g.querySelectorAll('.hesabfa-dup-row.is-selected').length;
            g.querySelector('[data-group-selected]').textContent = num(n);
        });
    }

    function suggest(group) {
        group.members.forEach(function (m) {
            state.selected[m.id] = m.id !== state.keep[group.key] && !(m.orders > 0);
        });
    }

    function renderGroups() {
        if (!state.groups.length) {
            el.list.innerHTML =
                '<div class="hesabfa-dup-empty"><span class="dashicons dashicons-yes-alt"></span>' +
                '<strong>' + (state.search ? 'موردی با این جستجو پیدا نشد.' : (isCode() ? 'هیچ کد حسابفایی به بیش از یک محصول متصل نیست.' : 'هیچ محصول تکراری پیدا نشد.')) + '</strong></div>';
            el.pagination.innerHTML = '';
            refreshSelectionUi();
            return;
        }

        el.list.innerHTML = state.groups.map(function (g) {
            var rows = g.members.map(function (m) {
                var stock = m.stock === null || m.stock === undefined ? '—' : num(m.stock);
                var orders = m.orders > 0
                    ? '<span class="hesabfa-dup-pill is-warn" title="این محصول در سفارش‌ها استفاده شده است">' + num(m.orders) + ' سفارش</span>'
                    : '<span class="hesabfa-dup-muted">—</span>';
                return '' +
                    '<tr class="hesabfa-dup-row" data-id="' + m.id + '">' +
                    '<td class="col-keep"><label class="hesabfa-dup-radio" title="' + (isCode() ? 'اتصال این محصول نگه داشته شود' : 'این محصول نگه داشته شود') + '">' +
                    '<input type="radio" class="hesabfa-dup-keep" name="keep-' + esc(g.key) + '" value="' + m.id + '"' + (g.keepId === m.id ? ' checked' : '') + '>' +
                    '<span>نگه‌دار</span></label></td>' +
                    '<td class="col-check"><input type="checkbox" class="hesabfa-dup-check" aria-label="انتخاب برای حذف"></td>' +
                    '<td class="col-name"><a href="' + esc(m.editUrl) + '" target="_blank" rel="noopener">' + esc(m.name) + '</a>' +
                    '<div class="hesabfa-dup-sub">#' + m.id + (m.sku ? ' · SKU: ' + esc(m.sku) : '') + (m.type === 'variation' ? ' · متغیر' : '') + '</div></td>' +
                    '<td><span class="hesabfa-dup-pill is-' + esc(m.status) + '">' + esc(STATUS[m.status] || m.status) + '</span></td>' +
                    '<td class="col-code">' + (m.code ? '<code>' + esc(m.code) + '</code>' : '<span class="hesabfa-dup-muted">بدون اتصال</span>') + '</td>' +
                    '<td>' + (m.price !== '' ? num(Number(m.price)) : '—') + '</td>' +
                    '<td>' + stock + '</td>' +
                    '<td>' + orders + '</td>' +
                    '<td class="hesabfa-dup-muted">' + esc(m.created) + '</td>' +
                    '</tr>';
            }).join('');

            return '' +
                '<section class="hesabfa-dup-group" data-key="' + esc(g.key) + '">' +
                '<header class="hesabfa-dup-group-head">' +
                '<div><h3>' + (isCode() ? 'کد <code>' + esc(g.title) + '</code>' : esc(g.title)) + '</h3>' +
                '<span class="hesabfa-dup-pill">' + num(g.count) + (isCode() ? ' محصول متصل' : ' نسخه') + '</span> ' +
                '<span class="hesabfa-dup-group-meta">انتخاب‌شده: <strong data-group-selected>0</strong></span></div>' +
                '<div class="hesabfa-dup-group-actions">' +
                '<button type="button" class="button-link" data-group-action="suggest">انتخاب پیشنهادی</button>' +
                '<button type="button" class="button-link" data-group-action="none">هیچ‌کدام</button>' +
                '</div></header>' +
                '<div class="hesabfa-dup-table-wrap"><table class="widefat hesabfa-dup-table">' +
                '<thead><tr><th class="col-keep">نگه‌دار</th><th class="col-check">' + (isCode() ? 'حذف اتصال' : 'حذف') + '</th><th>محصول</th><th>وضعیت</th><th>کد حسابفا</th><th>قیمت</th><th>موجودی</th><th>سفارش‌ها</th><th>تاریخ ایجاد</th></tr></thead>' +
                '<tbody>' + rows + '</tbody></table></div></section>';
        }).join('');

        renderPagination();
        refreshSelectionUi();
    }

    function renderPagination() {
        if (state.pages <= 1) { el.pagination.innerHTML = ''; return; }
        el.pagination.innerHTML =
            '<button type="button" class="button" data-page="' + (state.page - 1) + '"' + (state.page <= 1 ? ' disabled' : '') + '>‹ قبلی</button>' +
            '<span>صفحه ' + num(state.page) + ' از ' + num(state.pages) + '</span>' +
            '<button type="button" class="button" data-page="' + (state.page + 1) + '"' + (state.page >= state.pages ? ' disabled' : '') + '>بعدی ›</button>';
    }

    function applyTypeUi() {
        app.querySelectorAll('.hesabfa-dup-tab').forEach(function (t) {
            var active = t.dataset.type === state.type;
            t.classList.toggle('is-active', active);
            t.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        app.querySelectorAll('[data-only-type]').forEach(function (n) { n.hidden = n.dataset.onlyType !== state.type; });
        app.querySelector('[data-label-name]').classList.toggle('d-none', isCode());
        app.querySelector('[data-label-code]').classList.toggle('d-none', !isCode());
        app.querySelector('[data-stat-label="extra"]').textContent = isCode() ? 'اتصال اضافه' : 'محصول اضافه';
        el.auto.textContent = isCode() ? 'حذف خودکار اتصال‌های اضافه' : 'پاکسازی خودکار همه گروه‌ها';
    }

    var loadSeq = 0;
    function load(page) {
        var seq = ++loadSeq;
        state.page = page || 1;
        el.list.setAttribute('aria-busy', 'true');
        el.list.classList.add('is-loading');
        return post('hesabfa_adminDuplicatesList', {type: state.type, page: state.page, search: state.search})
            .then(function (data) {
                if (seq !== loadSeq) return;
                state.groups = data.groups;
                state.pages = data.pages;
                state.page = data.page;
                state.keep = {};
                state.selected = {};
                data.groups.forEach(function (g) { state.keep[g.key] = g.keepId; suggest(g); });
                state.totalExtra = data.totalExtra;
                setStat('groups', data.totalGroups);
                setStat('extra', data.totalExtra);
                renderGroups();
            })
            .catch(function (e) {
                if (seq !== loadSeq) return;
                el.list.innerHTML = '<div class="hesabfa-dup-empty is-error"><span class="dashicons dashicons-warning"></span><strong>دریافت فهرست با خطا مواجه شد: ' + esc(e.message) + '</strong></div>';
            })
            .finally(function () {
                if (seq !== loadSeq) return;
                el.list.setAttribute('aria-busy', 'false');
                el.list.classList.remove('is-loading');
            });
    }

    var modalResolve = null;
    function openModal(title, bodyHtml, confirmText, danger) {
        el.modalTitle.textContent = title;
        el.modalBody.innerHTML = bodyHtml;
        el.modalConfirm.textContent = confirmText;
        el.modalConfirm.hidden = false;
        el.modalConfirm.disabled = false;
        el.modalConfirm.classList.toggle('hesabfa-dup-danger', !!danger);
        el.modalCancel.textContent = 'انصراف';
        el.modalCancel.disabled = false;
        el.progress.hidden = true;
        el.modal.hidden = false;
        el.modalConfirm.focus();
        return new Promise(function (resolve) { modalResolve = resolve; });
    }

    function closeModal() {
        el.modal.hidden = true;
        if (modalResolve) { modalResolve(false); modalResolve = null; }
    }

    function progress(done, total, text) {
        el.progress.hidden = false;
        var pct = total > 0 ? Math.min(100, Math.round(done * 100 / total)) : 100;
        el.progressBar.style.width = pct + '%';
        el.progressText.textContent = text;
    }

    el.modalConfirm.addEventListener('click', function () {
        if (modalResolve) { var r = modalResolve; modalResolve = null; r(true); }
    });
    el.modalCancel.addEventListener('click', function () {
        if (state.busy) { state.cancel = true; el.modalCancel.disabled = true; el.modalCancel.textContent = 'در حال توقف…'; return; }
        closeModal();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !el.modal.hidden && !state.busy) closeModal();
    });

    function resultNotice(removed, skipped, extra) {
        var trash = !isCode() && el.mode.value === 'trash'
            ? ' <a href="' + esc(app.dataset.trashUrl) + '" target="_blank" rel="noopener">مشاهده زباله‌دان (امکان بازگرداندن)</a>' : '';
        var what = isCode() ? 'اتصال حذف شد' : (el.mode.value === 'trash' ? 'محصول به زباله‌دان منتقل شد' : 'محصول برای همیشه حذف شد');
        var html = '<strong>' + num(removed) + ' ' + what + '.</strong>' + trash;
        if (skipped && skipped.length) {
            html += '<details><summary>' + num(skipped.length) + ' مورد انجام نشد</summary><ul>' +
                skipped.slice(0, 50).map(function (s) { return '<li>#' + s.id + ': ' + esc(s.reason) + '</li>'; }).join('') + '</ul></details>';
        }
        if (extra) html += '<div>' + extra + '</div>';
        notice(skipped && skipped.length ? 'warning' : 'success', html);
    }

    function applySelected() {
        var ids = selectedIds();
        if (!ids.length || state.busy) return;
        var withOrders = ids.filter(function (id) { var m = memberById(id); return m && m.orders > 0; }).length;
        var permanent = !isCode() && el.mode.value === 'delete';

        var body = isCode()
            ? '<p>اتصال <strong>' + num(ids.length) + '</strong> محصول به حسابفا حذف می‌شود. خود محصولات حذف نمی‌شوند و در هر گروه، اتصال محصول «نگه‌دار» باقی می‌ماند.</p>'
            : '<p><strong>' + num(ids.length) + '</strong> محصول ' + (permanent ? '<strong class="hesabfa-dup-red">برای همیشه حذف</strong> می‌شود. این کار قابل بازگشت نیست.' : 'به زباله‌دان منتقل می‌شود و تا زمانی که زباله‌دان خالی نشود قابل بازگرداندن است.') + '</p>' +
              '<p>در هر گروه محصول «نگه‌دار» باقی می‌ماند و هیچ گروهی کاملاً حذف نمی‌شود.</p>';
        if (withOrders) {
            body += '<p class="hesabfa-dup-warn"><span class="dashicons dashicons-warning"></span> ' + num(withOrders) + ' مورد از انتخاب‌ها در سفارش‌ها استفاده شده است. سفارش‌ها باقی می‌مانند اما ارتباطشان با این محصولات قطع می‌شود.</p>';
        }

        openModal(isCode() ? 'حذف اتصال‌های تکراری' : 'حذف محصولات تکراری', body,
            isCode() ? 'حذف ' + num(ids.length) + ' اتصال' : (permanent ? 'حذف دائمی ' : 'انتقال ') + num(ids.length) + ' محصول' + (permanent ? '' : ' به زباله‌دان'), true)
            .then(function (ok) {
                if (!ok) return;
                runChunks(ids, permanent);
            });
    }

    function runChunks(ids, permanent) {
        state.busy = true;
        state.cancel = false;
        refreshSelectionUi();
        el.modalConfirm.hidden = true;
        el.modalCancel.textContent = 'توقف';
        var removed = 0, skipped = [], i = 0;

        function next() {
            if (state.cancel || i >= ids.length) return finish();
            var chunk = ids.slice(i, i + CHUNK);
            i += chunk.length;
            progress(i - chunk.length, ids.length, 'در حال پردازش… ' + num(i - chunk.length) + ' از ' + num(ids.length));
            return post('hesabfa_adminDuplicatesRemove', {type: state.type, mode: permanent ? 'delete' : 'trash', ids: chunk})
                .then(function (data) {
                    removed += data.done.length;
                    skipped = skipped.concat(data.skipped);
                    progress(i, ids.length, 'انجام شد: ' + num(removed) + ' از ' + num(ids.length));
                    return next();
                })
                .catch(function (e) {
                    skipped.push({id: '-', reason: 'خطا: ' + e.message});
                    return finish();
                });
        }

        function finish() {
            state.busy = false;
            el.modal.hidden = true;
            modalResolve = null;
            resultNotice(removed, skipped, state.cancel ? 'عملیات به درخواست شما متوقف شد.' : '');
            load(state.page);
        }

        next();
    }

    function autoClean() {
        if (state.busy) return;
        var permanent = !isCode() && el.mode.value === 'delete';
        var total = state.totalExtra || 0;

        var body = isCode()
            ? '<p>در همه گروه‌ها، اتصال محصول پیشنهادی (پرفروش‌ترین، منتشرشده یا قدیمی‌ترین) نگه داشته و اتصال بقیه به حسابفا حذف می‌شود. محصولات حذف نمی‌شوند.</p>'
            : '<p>در همه گروه‌ها، محصول پیشنهادی (پرفروش‌ترین، سپس منتشرشده، سپس قدیمی‌ترین) نگه داشته و بقیه ' +
              (permanent ? '<strong class="hesabfa-dup-red">برای همیشه حذف می‌شوند</strong>.' : 'به زباله‌دان منتقل می‌شوند.') + '</p>';
        body += '<p>محصولاتی که در سفارش‌ها استفاده شده‌اند حذف نمی‌شوند. می‌توانید هر زمان عملیات را متوقف کنید.</p>';

        openModal(isCode() ? 'حذف خودکار اتصال‌های اضافه' : 'پاکسازی خودکار همه گروه‌ها', body, 'شروع پاکسازی', true).then(function (ok) {
            if (!ok) return;
            state.busy = true;
            state.cancel = false;
            refreshSelectionUi();
            el.modalConfirm.hidden = true;
            el.modalCancel.textContent = 'توقف';
            var removed = 0, keptWithOrders = 0, offset = 0, start = total || 1;
            progress(0, start, 'در حال شروع…');

            function round() {
                if (state.cancel) return done('عملیات به درخواست شما متوقف شد.');
                return post('hesabfa_adminDuplicatesAuto', {type: state.type, mode: permanent ? 'delete' : 'trash', offset: offset})
                    .then(function (data) {
                        removed += data.removed;
                        keptWithOrders += data.keptWithOrders;
                        offset = data.offset;
                        setStat('groups', data.remainingGroups);
                        setStat('extra', data.remainingExtra);
                        progress(removed, Math.max(start, removed + data.remainingExtra), 'حذف‌شده: ' + num(removed) + ' · باقی‌مانده: ' + num(data.remainingExtra));
                        if (data.finished || (data.removed === 0 && data.processedGroups === 0)) return done('');
                        return round();
                    })
                    .catch(function (e) { return done('خطا: ' + esc(e.message)); });
            }

            function done(extra) {
                state.busy = false;
                el.modal.hidden = true;
                modalResolve = null;
                var more = keptWithOrders ? num(keptWithOrders) + ' محصول تکراری که در سفارش‌ها استفاده شده بود نگه داشته شد؛ می‌توانید آن‌ها را دستی بررسی کنید.' : '';
                resultNotice(removed, [], [extra, more].filter(Boolean).join(' '));
                load(1);
            }

            round();
        });
    }

    app.addEventListener('change', function (e) {
        var t = e.target;
        if (t.classList.contains('hesabfa-dup-check')) {
            state.selected[Number(t.closest('.hesabfa-dup-row').dataset.id)] = t.checked;
            refreshSelectionUi();
        } else if (t.classList.contains('hesabfa-dup-keep')) {
            var key = t.closest('.hesabfa-dup-group').dataset.key;
            var id = Number(t.value);
            state.keep[key] = id;
            state.selected[id] = false;
            refreshSelectionUi();
        } else if (t === el.mode) {
            el.apply.classList.toggle('hesabfa-dup-danger', el.mode.value === 'delete');
        }
    });

    app.addEventListener('click', function (e) {
        var t = e.target.closest('button');
        if (!t) return;
        if (t.classList.contains('hesabfa-dup-tab')) {
            if (state.busy || t.dataset.type === state.type) return;
            state.type = t.dataset.type;
            el.notice.hidden = true;
            applyTypeUi();
            load(1);
        } else if (t.dataset.page) {
            load(Number(t.dataset.page));
        } else if (t.dataset.action === 'select-suggested') {
            state.groups.forEach(suggest);
            refreshSelectionUi();
        } else if (t.dataset.action === 'clear-selection') {
            state.selected = {};
            refreshSelectionUi();
        } else if (t.dataset.action === 'apply') {
            applySelected();
        } else if (t.dataset.action === 'auto-clean') {
            autoClean();
        } else if (t.dataset.groupAction) {
            var key = t.closest('.hesabfa-dup-group').dataset.key;
            var group = state.groups.filter(function (g) { return g.key === key; })[0];
            if (!group) return;
            if (t.dataset.groupAction === 'suggest') suggest(group);
            else group.members.forEach(function (m) { state.selected[m.id] = false; });
            refreshSelectionUi();
        }
    });

    var searchTimer = null;
    el.search.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            state.search = el.search.value.trim();
            load(1);
        }, 400);
    });

    applyTypeUi();
    load(1);
})();
