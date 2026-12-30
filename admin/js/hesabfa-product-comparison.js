(function () {
    'use strict';

    const root = document.getElementById('hesabfa-comparison');
    if (!root) return;
    const text = window.hesabfaComparison;
    const el = name => document.getElementById('hs-compare-' + name);
    const format = new Intl.NumberFormat(document.documentElement.lang || undefined, {maximumFractionDigits: 8});
    const pageSize = 25;
    let run = null;
    let timer;
    let searchTimer;
    let job = null;
    let writeTimer;
    const selected = new Set();

    function fieldsFor(row) {
        if (!run.complete || row.review) return null;
        const mode = el('mode').value;
        const payload = {id: row.id};
        if ((mode === 'price' || mode === 'both') && run.enabled.price && row.priceDiff && row.priceToken) {
            payload.price = row.priceToken;
        }
        if ((mode === 'stock' || mode === 'both') && run.enabled.stock && row.stockDiff && row.stockToken) {
            payload.stock = row.stockToken;
        }
        return payload.price || payload.stock ? payload : null;
    }

    function setupActions() {
        const {price, stock} = run.enabled;
        const mode = el('mode');
        mode.value = '';
        mode.querySelector('[value=price]').disabled = !price;
        mode.querySelector('[value=stock]').disabled = !stock;
        mode.querySelector('[value=both]').disabled = !price || !stock;
        el('policy').textContent = !price && !stock ? text.disabled :
            [!price ? text.priceOff : !stock ? text.stockOff : '', text.policy].filter(Boolean).join(' ');
        el('actions').hidden = run.differences === 0;
    }

    function controls() {
        const locked = !run.complete || !!job;
        el('start').disabled = !run.done || !!job;
        el('mode').disabled = locked || !(run.enabled.price || run.enabled.stock);
        el('stop').hidden = !job;
        el('stop').disabled = !!job && job.stop;
        el('selected').disabled = locked || !selected.size;
        el('selected').textContent = text.selected + ' (' + format.format(selected.size) + ')';
        el('all').disabled = locked || !run.eligible;
        el('all').textContent = text.all + ' (' + format.format(run.eligible) + ')';
        const visible = run.visible.filter(row => fieldsFor(row));
        const checked = visible.filter(row => selected.has(row)).length;
        const box = el('select-page');
        box.disabled = locked || !visible.length;
        box.checked = visible.length > 0 && visible.length === checked;
        box.indeterminate = checked > 0 && checked < visible.length;
    }

    function actionCells(tr, row) {
        const eligible = fieldsFor(row);
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.setAttribute('aria-label', text.selectRow + ' ' + row.id);
        checkbox.disabled = !!job || !eligible;
        checkbox.checked = selected.has(row);
        checkbox.addEventListener('change', () => {
            if (checkbox.checked) selected.add(row);
            else selected.delete(row);
            controls();
        });
        tr.insertCell(0).appendChild(checkbox);
        const td = tr.insertCell();
        if (row.review) {
            td.textContent = text.skipped;
            td.className = 'hs-compare-review';
        } else if (!row.priceDiff && !row.stockDiff) {
            td.textContent = row.applied ? text.updated : '—';
        } else if (el('mode').value && !eligible) {
            td.textContent = text.skip;
        } else {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button button-small';
            button.textContent = text.update;
            button.setAttribute('aria-label', text.one + ' ' + row.id);
            if (!eligible) button.title = run.done ? el('policy').textContent : text.pending;
            button.disabled = !!job || !eligible;
            button.addEventListener('click', () => startUpdate('one', row));
            td.appendChild(button);
        }
    }

    function startUpdate(scope, single) {
        if (job || !run.complete || !el('mode').value) return;
        const candidates = single ? [single] : (scope === 'all' ? run.rows : Array.from(selected));
        const products = candidates.filter(row => fieldsFor(row));
        if (!products.length) return;
        const label = el('mode').selectedOptions[0].textContent;
        const detail = single ? single.title + ' (#' + single.id + ')' :
            (scope === 'all' ? text.global : text.confirmSelected);
        if (!window.confirm([text.confirm, label + ' — ' + text[scope] + ' (' + format.format(products.length) + ')', detail].join('\n'))) return;
        job = {
            products, mode: el('mode').value, offset: 0, updated: 0, matched: 0, skipped: 0,
            retries: 0, pending: false, stop: false, next: 0
        };
        renderTable();
        scheduleUpdate(Math.max(0, run.readyAt - Date.now()), text.working);
    }

    function showOutcome(message) {
        const outcome = el('outcome');
        outcome.hidden = false;
        outcome.textContent = [message, format.format(job.offset) + ' / ' + format.format(job.products.length),
            text.updated + ' ' + format.format(job.updated), text.matched + ' ' + format.format(job.matched),
            text.skipped + ' ' + format.format(job.skipped)].join('  ·  ');
    }

    function finishUpdate(message, reset = false) {
        clearTimeout(writeTimer);
        showOutcome(message + (job.skipped ? ' ' + text.recheck : ''));
        if (reset) {
            run.complete = false;
            selected.clear();
        }
        job = null;
        run.filter = null;
        run.eligible = run.rows.filter(row => fieldsFor(row)).length;
        renderCounts();
        renderTable();
    }

    function scheduleUpdate(ms, message) {
        clearTimeout(writeTimer);
        if (job.stop) return finishUpdate(text.stopped);
        job.next = Date.now() + ms;
        job.message = message;
        showOutcome(message);
        if (!document.hidden) writeTimer = setTimeout(writeBatch, ms);
    }

    function recordResult(row, result) {
        selected.delete(row);
        if (result.state === 'skipped') {
            row.review = true;
            job.skipped++;
            return;
        }
        if (result.state === 'updated') job.updated++;
        else job.matched++;
        row.applied = true;
        if (result.price != null) {
            row.price = row.remotePrice = result.price;
            row.priceDiff = false;
            run.prices--;
        }
        if (result.stock != null) {
            row.stock = row.remoteStock = result.stock;
            row.stockDiff = false;
            run.stocks--;
        }
        if (!row.priceDiff && !row.stockDiff) run.differences--;
    }

    async function writeBatch() {
        if (!job || job.pending || document.hidden) return;
        job.pending = true;
        showOutcome(text.working);
        try {
            const rows = job.products.slice(job.offset, job.offset + run.updateSize);
            const payload = rows.map(fieldsFor);
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({
                    action: 'hesabfa_adminApplyDifferences', _ajax_nonce: window.hesabfaAdmin.nonce,
                    context: run.context, mode: job.mode, rows: JSON.stringify(payload)
                })
            });
            if (response.status === 403) return finishUpdate(text.expired, true);
            if (!response.ok) return finishUpdate(text.uncertain, true);
            const data = await response.json();
            if (data.state === 'blocked' || data.state === 'restart') return finishUpdate(text.blocked, true);
            if (data.state === 'wait') return scheduleUpdate(Math.max(5, Number(data.retryAfter) || 5) * 1000, text.wait);
            if (data.state === 'busy') {
                if (++job.retries > 3) return finishUpdate(text.stopped);
                return scheduleUpdate(Math.max(10 * job.retries, Number(data.retryAfter) || 5) * 1000, text.wait);
            }
            if (data.state === 'limit') {
                if (++job.retries > 3) return finishUpdate(text.limitStop);
                return scheduleUpdate(Math.max(12 * Math.pow(2, job.retries - 1), (Number(data.retryAfter) || 0) + 1) * 1000, text.limit);
            }
            if (data.state !== 'ok' || !Array.isArray(data.results) || data.results.length !== rows.length ||
                !data.results.every((r, i) => r.id === rows[i].id && (r.state === 'skipped' ||
                    (['updated', 'matched'].includes(r.state) && !!payload[i].price === (r.price != null)
                        && !!payload[i].stock === (r.stock != null))))) {
                return finishUpdate(text.uncertain, true);
            }
            data.results.forEach((result, i) => recordResult(rows[i], result));
            job.offset += rows.length;
            job.retries = 0;
            const ms = Math.max(5, Number(data.retryAfter) || 5) * 1000;
            run.readyAt = Date.now() + ms;
            if (job.offset >= job.products.length) return finishUpdate(text.complete);
            renderCounts();
            renderTable();
            scheduleUpdate(ms, text.wait);
        } catch (error) {
            if (job) finishUpdate(text.uncertain, true);
        } finally {
            if (job) job.pending = false;
        }
    }

    el('mode').addEventListener('change', () => {
        selected.clear();
        run.eligible = run.rows.filter(row => fieldsFor(row)).length;
        renderTable();
    });
    el('select-page').addEventListener('change', () => {
        for (const row of run.visible) {
            if (!fieldsFor(row)) continue;
            if (el('select-page').checked) selected.add(row);
            else selected.delete(row);
        }
        renderTable();
    });
    el('selected').addEventListener('click', () => startUpdate('selected'));
    el('all').addEventListener('click', () => startUpdate('all'));
    el('stop').addEventListener('click', () => {
        if (!job) return;
        job.stop = true;
        if (!job.pending) finishUpdate(text.stopped);
        else controls();
    });

    function normalize(value) {
        return value.toLowerCase().replace(/[۰-۹٠-٩]/g, char => String(char.charCodeAt(0) % 16)).trim();
    }

    function cell(tr, value, different) {
        const td = tr.insertCell();
        if (different) td.className = 'hs-compare-diff';
        const content = document.createElement('bdi');
        content.textContent = value;
        td.appendChild(content);
        return td;
    }

    function renderRow(row) {
        const tr = el('rows').insertRow();
        const td = tr.insertCell();
        const title = document.createElement(row.editId ? 'a' : 'span');
        if (row.editId) {
            title.href = text.editUrl + '?post=' + row.editId + '&action=edit';
            title.target = '_blank';
            title.rel = 'noopener noreferrer';
        }
        const id = document.createElement('bdi');
        id.dir = 'ltr';
        id.textContent = '(#' + row.id + ')';
        title.append(row.title + ' ', id);
        td.appendChild(title);
        cell(tr, row.code);
        const amount = (value, empty) => value == null ? empty : format.format(value);
        cell(tr, amount(row.price, text.unset), row.priceDiff);
        cell(tr, amount(row.remotePrice, text.unavailable), row.priceDiff);
        cell(tr, row.managed ? amount(row.stock, text.unset) : text.unmanaged, row.stockDiff);
        cell(tr, row.managed ? amount(row.remoteStock, text.unavailable) : '—', row.stockDiff);
        actionCells(tr, row);
    }

    function renderTable() {
        if (!run) return;
        const filter = el('filter').value;
        const query = normalize(el('search').value);
        if (filter !== run.filter || query !== run.query) {
            run.filter = filter;
            run.query = query;
            run.indexed = 0;
            run.matched = [];
            run.page = 0;
        }
        const matched = run.matched;
        while (run.indexed < run.rows.length) {
            const row = run.rows[run.indexed++];
            if (filter === 'all' ? !(row.priceDiff || row.stockDiff) : !row[filter]) continue;
            if (query && !row.search.includes(query)) continue;
            matched.push(row);
        }
        const pages = Math.ceil(matched.length / pageSize);
        run.page = Math.max(0, Math.min(run.page, pages - 1));
        el('rows').replaceChildren();
        const offset = run.page * pageSize;
        run.visible = matched.slice(offset, offset + pageSize);
        run.visible.forEach(renderRow);
        controls();
        el('grid').hidden = !matched.length;
        el('empty').hidden = matched.length > 0 || (!run.rows.length && !query && filter === 'all');
        el('empty').textContent = text.empty;
        el('pages').hidden = pages < 2;
        el('page').textContent = format.format(run.page + 1) + ' / ' + format.format(pages);
        el('prev').disabled = run.page === 0;
        el('next').disabled = run.page + 1 >= pages;
    }

    function renderCounts() {
        const total = run.done ? run.processed : Math.max(Number(root.dataset.total), run.processed);
        el('progress').max = total || 1;
        el('progress').value = run.processed;
        el('count').textContent = format.format(run.processed) + ' / ' + format.format(total);
        for (const key of ['differences', 'prices', 'stocks', 'incomplete']) {
            el(key).textContent = format.format(run[key]);
        }
    }

    function update(message) {
        el('start').disabled = !run.done;
        el('pause').hidden = run.done;
        el('pause').textContent = run.paused ? text.resume : text.pause;
        el('status').textContent = run.paused ? (run.reason || text.paused) : message;
    }

    function pause(reason) {
        clearTimeout(timer);
        run.paused = true;
        run.reason = reason;
        update();
    }

    function schedule(seconds, message) {
        clearTimeout(timer);
        run.next = Date.now() + seconds * 1000;
        run.message = message;
        update(message);
        if (!run.paused && !document.hidden) {
            timer = setTimeout(checkBatch, seconds * 1000);
        }
    }

    function finish(message) {
        run.done = true;
        run.paused = false;
        el('start').textContent = text.again;
        update(message);
    }

    async function checkBatch() {
        if (!run || run.done || run.paused || run.pending || document.hidden) return;
        run.pending = true;
        update(text.checking);
        try {
            const response = await fetch(window.ajaxurl, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({
                    action: 'hesabfa_adminCompareProducts',
                    _ajax_nonce: window.hesabfaAdmin.nonce,
                    cursor: String(run.cursor),
                    context: run.context
                })
            });
            if (response.status === 403) return finish(text.expired);
            if (!response.ok) return pause(text.failed);
            const data = await response.json();
            if (data.state === 'restart') return finish(text.restart);
            if (data.state === 'wait') return schedule(Math.max(5, data.retryAfter), text.wait);
            if (data.state === 'limit') {
                if (++run.retries > 3) return pause(text.limitStop);
                return schedule(Math.max(12 * Math.pow(2, run.retries - 1), data.retryAfter + 1), text.limit);
            }
            if (data.state !== 'ok' || !Array.isArray(data.rows) || (!data.done && data.cursor <= run.cursor)) {
                return pause(text.failed);
            }
            run.retries = 0;
            run.cursor = data.cursor;
            run.context = data.context;
            run.processed += data.processed;
            for (const row of data.rows) {
                row.search = normalize(row.title + ' ' + row.code + ' ' + row.id);
                run.rows.push(row);
                if (row.priceDiff || row.stockDiff) run.differences++;
                if (row.priceDiff) run.prices++;
                if (row.stockDiff) run.stocks++;
                if (row.incomplete) run.incomplete++;
            }
            if (data.done) {
                run.complete = true;
                run.enabled = data.enabled || {};
                run.updateSize = Math.max(1, Math.min(20, Number(data.updateSize) || 20));
                run.readyAt = Date.now() + Math.max(5, Number(data.retryAfter) || 5) * 1000;
                setupActions();
                let message = !run.processed ? text.none : text.done;
                if (run.incomplete) {
                    message += ' ' + text.unknown;
                    if (!run.differences) el('filter').value = 'incomplete';
                } else if (run.processed && !run.differences) {
                    message += ' ' + text.equal;
                }
                finish(message);
            } else {
                schedule(Math.max(5, data.retryAfter), text.wait);
            }
            renderCounts();
            renderTable();
        } catch (error) {
            pause(text.failed);
        } finally {
            run.pending = false;
        }
    }

    function resume() {
        if (!run || run.done || run.paused || run.pending) return;
        schedule(Math.max(0, run.next - Date.now()) / 1000, run.message);
    }

    el('start').addEventListener('click', function () {
        if (job || (run && !run.done)) return;
        selected.clear();
        el('actions').hidden = true;
        el('outcome').hidden = true;
        el('mode').value = '';
        run = {
            complete: false, enabled: {}, eligible: 0,
            pending: false, paused: false, done: false, next: 0, retries: 0, cursor: 0, context: '',
            page: 0, processed: 0, rows: [], differences: 0, prices: 0, stocks: 0, incomplete: 0
        };
        el('results').hidden = false;
        el('filter').value = 'all';
        el('search').value = '';
        renderCounts();
        renderTable();
        checkBatch();
    });
    el('pause').addEventListener('click', function () {
        if (!run.paused) return pause('');
        run.paused = false;
        run.retries = 0;
        update(text.checking);
        resume();
    });
    document.addEventListener('visibilitychange', function () {
        if (job) {
            if (document.hidden) clearTimeout(writeTimer);
            else if (!job.pending) scheduleUpdate(Math.max(0, job.next - Date.now()), job.message);
            return;
        }
        if (document.hidden) clearTimeout(timer);
        else resume();
    });
    el('filter').addEventListener('change', () => { run.page = 0; renderTable(); });
    el('search').addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => { run.page = 0; renderTable(); }, 180);
    });
    el('prev').addEventListener('click', () => { run.page--; renderTable(); });
    el('next').addEventListener('click', () => { run.page++; renderTable(); });
})();
