(function ($) {
    'use strict';

    var hesabfaNonce = (window.hesabfaAdmin && window.hesabfaAdmin.nonce) ? window.hesabfaAdmin.nonce : '';

    function parseAjaxResponse(response) {
        return typeof response === 'string' ? JSON.parse(response) : response;
    }

    $(function () {
        $('.hesabfa-admin-ui .progress').hide();
        var btn = document.getElementById('hesabfa-test-webhook');
        var result = document.getElementById('hesabfa-test-webhook-result');
        if (!btn || !result) return;

        btn.addEventListener('click', function () {
            btn.disabled = true;
            result.textContent = hesabfaAdmin.webhookTesting;

            var data = new URLSearchParams();
            data.append('action', 'hesabfa_adminTestWebhook');
            data.append('_ajax_nonce', hesabfaNonce);

            fetch(ajaxurl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: data.toString()
            })
                .then(function (res) { return res.json(); })
                .then(function (res) {
                    var notice = document.createElement('div');
                    notice.className = 'notice ' + (res.success ? 'notice-success' : 'notice-error');
                    notice.textContent = res.message;
                    result.replaceChildren(notice);
                })
                .catch(function () {
                    result.textContent = hesabfaAdmin.webhookTestFailed;
                })
                .finally(function () {
                    btn.disabled = false;
                });
        });
    });

    $(function () {
        var searchInput = document.getElementById('hesabfa-log-search');
        var errorsOnly = document.getElementById('hesabfa-log-errors-only');
        var table = document.getElementById('hesabfa-log-table');
        var noMatches = document.getElementById('hesabfa-log-no-matches');
        if (!searchInput || !errorsOnly || !table || !noMatches) return;

        var rows = table.querySelectorAll('tbody tr');
        function filterLogs() {
            var term = searchInput.value.trim().toLowerCase();
            var hasMatches = false;
            rows.forEach(function (row) {
                var matches = row.dataset.search.indexOf(term) !== -1 &&
                    (!errorsOnly.checked || row.classList.contains('hesabfa-log-row-error'));
                row.hidden = !matches;
                hasMatches = hasMatches || matches;
            });
            noMatches.hidden = hasMatches;
        }

        searchInput.addEventListener('input', filterLogs);
        errorsOnly.addEventListener('change', filterLogs);
        filterLogs();
    });

    $.ajaxPrefilter(function (options) {
        if (!hesabfaNonce || !options.url || options.url.indexOf('admin-ajax.php') === -1) return;
        var data = options.data;
        if (typeof data === 'string') {
            if (/(^|&)action=hesabfa_admin[A-Z]/.test(data) && data.indexOf('_ajax_nonce=') === -1) {
                options.data = data + (data ? '&' : '') + '_ajax_nonce=' + encodeURIComponent(hesabfaNonce);
            }
        }
    });

    function resumeJobIfPending(storageKey, formSelector, submitSelector, progressSelector, progressBarSelector, buttonBusyHtml, poll) {
        const state = loadJobState(storageKey);
        if (!state || !state.guid || !$(formSelector).length) return;

        $(submitSelector).attr('disabled', 'disabled');
        $(submitSelector).removeClass('button-primary');
        $(submitSelector).html(buttonBusyHtml);
        $(submitSelector + ' i.spinner').show();
        $(progressSelector).show();
        $(progressBarSelector).css('width', 0 + '%').attr('aria-valuenow', 0);

        poll(state.guid, state.total, state.updateCount, state.expectedCount, 0);
    }

    function toggleDefaultBankCode() {
        var value = $('input[name="hesabfa_payment_option"]:checked').val();

        var field = $('#hesabfa_default_payment_method_code')
            .closest('tr');

        if (value === 'yes') {
            field.show();
        } else {
            field.hide();
        }
    }

    $(toggleDefaultBankCode);

    $(document).on(
        'change',
        'input[name="hesabfa_payment_option"]',
        toggleDefaultBankCode
    );

    function toggleSingleContactForAllInvoicesField() {
        var checked = $(
            '#hesabfa_invoice_save_for_one_person_in_hesabfa'
        ).is(':checked');

        $('#hesabfa_invoice_save_for_one_person_in_hesabfa_code')
            .closest('tr')
            .toggle(checked);
    }

    $(toggleSingleContactForAllInvoicesField);

    $(document).on(
        'change',
        '#hesabfa_invoice_save_for_one_person_in_hesabfa',
        toggleSingleContactForAllInvoicesField
    );

    function toggleFreightOption() {
        var selected = $(
            'input[name="hesabfa_invoice_freight"]:checked'
        ).val();

        $('#hesabfa_invoice_freight_code')
            .closest('tr')
            .toggle(selected === '1');

        $('#hesabfa_invoice_freight_contact_code')
            .closest('tr')
            .toggle(selected === '2');
    }

    $(toggleFreightOption);

    $(document).on(
        'change',
        'input[name="hesabfa_invoice_freight"]',
        toggleFreightOption
    );

    function showJobNoteIfUsed(progressBarSelector, usedJob) {
        if (!usedJob) return;
        const $note = $(progressBarSelector).closest('.hesabfa-progress').next('.hesabfa-job-note');
        if ($note.length) {
            $note.show();
        } else {
            $(progressBarSelector).closest('.hesabfa-progress')
                .after('<p class="hesabfa-p hesabfa-job-note">این بخش به دلیل حجم بالا به صورت Job در حسابفا پردازش شد.</p>');
        }
    }

    function saveJobState(storageKey, state) {
        try {
            localStorage.setItem(storageKey, JSON.stringify(state));
        } catch (e) {  }
    }

    function loadJobState(storageKey) {
        try {
            const raw = localStorage.getItem(storageKey);
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function clearJobState(storageKey) {
        try {
            localStorage.removeItem(storageKey);
        } catch (e) {  }
    }

    const productJobKey = 'hesabfa_export_job_products';
    let currentProductJob = null;
    let productBusy = false;

    function restoreProductJob() {
        const saved = loadJobState(productJobKey);
        const pending = window.hesabfaAdmin && window.hesabfaAdmin.pendingProductJobs;
        if (saved && saved.guid && Array.isArray(pending) && pending.includes(saved.guid)) {
            return saved;
        }
        clearJobState(productJobKey);
        return null;
    }

    function startProductExport(event) {
        if (event) event.preventDefault();
        if (productBusy) return false;
        productBusy = true;
        currentProductJob = currentProductJob || restoreProductJob();
        $('#hesabfa-product-export-error').prop('hidden', true);
        $('#hesabfa-export-product-submit').prop('disabled', true).removeClass('button-primary')
            .html('<i class="ofwc-spinner"></i> خروج محصولات...');
        $('#exportProductsProgress').show();
        $('#exportProductsProgressBar').addClass('hesabfa-waiting').attr('aria-valuenow', null);
        $('#exportProductsStatus').prop('hidden', false).text(currentProductJob
            ? 'در حال دریافت وضعیت خروج محصولات…' : 'در حال بررسی کالاهای لینک‌نشده…');
        if (currentProductJob) {
            const state = currentProductJob;
            pollExportProductsJob(state.guid, state.total, state.updateCount, state.expectedCount);
        } else {
            exportProducts(1, 1, 1, 0);
        }
        return false;
    }

    function finishProductJob(guid) {
        currentProductJob = null;
        const saved = loadJobState(productJobKey);
        if (saved && saved.guid === guid) clearJobState(productJobKey);
    }

    // The form can be visible while a slower footer script still blocks DOM ready.
    $(document).on('click', '#hesabfa-export-product-submit', startProductExport);
    $(document).on('submit', '#hesabfa_export_products', startProductExport);
    $(function () {
        if (productBusy || !$('#hesabfa_export_products').length) return;
        currentProductJob = restoreProductJob();
        if (currentProductJob) startProductExport();
    });

    function exportProducts(batch, totalBatch, total, updateCount) {
        requestProductExport({
            action: 'hesabfa_adminExportProducts', batch, totalBatch, total, updateCount
        }, 0);
    }

    function pollExportProductsJob(guid, total, updateCount, expectedCount) {
        requestProductExport({
            action: 'hesabfa_adminExportProductsJobStatus', guid, total, updateCount, expectedCount
        }, 0);
    }

    function requestProductExport(data, retries) {
        const $button = $('#hesabfa-export-product-submit');
        const $bar = $('#exportProductsProgressBar');
        const polling = !!data.guid;
        const reset = function () {
            productBusy = false;
            $button.text('خروجی محصولات').prop('disabled', false).addClass('button-primary');
            $bar.removeClass('hesabfa-waiting');
            $('#exportProductsProgress').hide();
            $('#exportProductsStatus').prop('hidden', true);
        };
        const stop = function (message) {
            reset();
            const error = message || 'پاسخ ارسال کالا مشخص نیست. پیش از ارسال مجدد، وضعیت کالاها را در حسابفا بررسی کنید.';
            $('#hesabfa-product-export-error p').text(error);
            $('#hesabfa-product-export-error').prop('hidden', false);
            alert(error);
        };
        const retry = function (seconds, message) {
            if (retries >= 3) {
                stop(message || 'دریافت وضعیت ارسال کالا ممکن نشد. برای پیگیری، صفحه را دوباره بارگذاری کنید.');
                return;
            }
            const delay = Math.max(Number(seconds) || 0, (seconds ? 11 : 2) * Math.pow(2, retries));
            $button.text('تلاش مجدد پس از ' + delay + ' ثانیه');
            setTimeout(() => {
                $button.text('در حال ارسال محصولات…');
                requestProductExport(data, retries + 1);
            }, delay * 1000);
        };
        const unknown = function () {
            if (polling) retry(0);
            else stop();
        };

        $.post((window.hesabfaAdmin && window.hesabfaAdmin.ajaxUrl) || ajaxurl, data, function (response) {
            let res;
            try {
                res = parseAjaxResponse(response);
            } catch (e) {
                unknown();
                return;
            }
            if (!res || typeof res.Success !== 'boolean') {
                unknown();
                return;
            }
            if (polling && res.JobInactive) {
                finishProductJob(data.guid);
                reset();
                return;
            }
            if (!res.Success && (res.RetryAfter > 0 || (polling && res.JobPending))) {
                retry(res.RetryAfter, res.Message);
                return;
            }

            showJobNoteIfUsed('#exportProductsProgressBar', res.UseJobMethod);
            const batch = Number(res.Batch) || 1;
            const pages = Number(res.TotalBatch) || 1;
            const percent = res.JobPending ? Math.min(100, Math.max(0, Number(res.JobPercent) || 0)) : 100;
            const progress = Math.round(((batch - 1) * 100 + percent) / pages);
            if (res.Success) {
                const stage = 'دستهٔ ' + batch.toLocaleString('fa-IR') + ' از ' + pages.toLocaleString('fa-IR');
                if (progress === 0) {
                    $('#exportProductsStatus').text(stage + '، در حال پردازش در حسابفا…');
                } else {
                    $bar.removeClass('hesabfa-waiting').css('width', progress + '%').attr('aria-valuenow', progress);
                    $('#exportProductsStatus').text(stage + '، ' + progress.toLocaleString('fa-IR') + '٪');
                }
            }

            if (res.JobPending && res.JobGuid) {
                const state = {
                    guid: res.JobGuid, total: res.Total, updateCount: res.UpdateCount,
                    expectedCount: res.JobItemCount || data.expectedCount || 0
                };
                currentProductJob = state;
                saveJobState(productJobKey, state);
                setTimeout(() => {
                    pollExportProductsJob(state.guid, state.total, state.updateCount, state.expectedCount);
                }, 2000);
                return;
            }
            if (polling) finishProductJob(data.guid);
            if (res.Success && batch < pages) {
                setTimeout(() => exportProducts(batch + 1, pages, res.Total, res.UpdateCount), 600);
                return;
            }
            if (!res.Success) {
                stop(res.Message || 'ارسال کالا انجام نشد. گزارش افزونه را بررسی کنید.');
                return;
            }
            setTimeout(() => top.location.replace(res.RedirectUrl), 1000);
        }).fail(unknown);
    }

    $(function () {

        $('#hesabfa_import_products').submit(function () {

            $('#hesabfa-import-product-submit').attr('disabled', 'disabled');
            $('#hesabfa-import-product-submit').removeClass('button-primary');
            $('#hesabfa-import-product-submit').html('<i class="ofwc-spinner"></i> در حال ورود کالاها از حسابفا, لطفاً صبر کنید...');
            $('#hesabfa-import-product-submit i.spinner').show();

            $('#importProductsProgress').show();
            $('#importProductsProgressBar').css('width', 0 + '%').attr('aria-valuenow', 0);

            importProducts(1, 1, 1, 0);

            return false;
        });
    });

    function importProducts(batch, totalBatch, total, updateCount, attempt, waits) {
        attempt = attempt || 0;
        waits = waits || 0;

        var data = {
            'action': 'hesabfa_adminImportProducts',
            'batch': batch,
            'totalBatch': totalBatch,
            'total': total,
            'updateCount': updateCount
        };

        const retry = function () {
            if (attempt >= 5) {
                alert('خطا در وارد کردن محصولات: درخواست چند بار با خطا مواجه شد. لطفاً دوباره تلاش کنید.');
                top.location.reload();
                return;
            }
            setTimeout(() => {
                importProducts(batch, totalBatch, total, updateCount, attempt + 1);
            }, 2000);
        };

        $.post(ajaxurl, data, function (response) {
            if ('failed' === response) {
                alert('خطا در وارد کردن محصولات');
                return false;
            }

            let res;
            try {
                res = parseAjaxResponse(response);
            } catch (e) {
                retry();
                return false;
            }

            if (res.busy) {

                if (waits >= 100) {
                    alert('خطا در وارد کردن محصولات: سرور هنوز در حال پردازش درخواست قبلی است. لطفاً چند دقیقه بعد دوباره تلاش کنید.');
                    top.location.reload();
                    return false;
                }
                setTimeout(() => {
                    importProducts(batch, totalBatch, total, updateCount, attempt, waits + 1);
                }, 3000);
                return false;
            }

            if (res.error) {
                top.location.replace(res.redirectUrl);
                return false;
            }

            res.batch = parseInt(res.batch);
            if (res.batch < res.totalBatch) {
                let progress = (res.batch * 100) / res.totalBatch;
                progress = Math.round(progress);
                $('#importProductsProgressBar').css('width', progress + '%').attr('aria-valuenow', progress);
                importProducts(res.batch + 1, res.totalBatch, res.total, res.updateCount, 0);
                return false;
            } else {
                $('#importProductsProgressBar').css('width', 100 + '%').attr('aria-valuenow', 100);
                setTimeout(() => {
                    top.location.replace(res.redirectUrl);
                }, 1000);
                return false;
            }
        }).fail(function () {
            retry();
        });
    }

    const openingButton = '#hesabfa-export-product-opening-quantity-submit';
    const openingForm = '#hesabfa_export_products_opening_quantity';
    const openingAction = 'hesabfa_adminExportProductsOpeningQuantity';
    let openingBusy = false;
    let openingGuid = (window.hesabfaAdmin && window.hesabfaAdmin.openingJob || {}).jobGuid || '';

    function startOpeningQuantity(event) {
        if (event) event.preventDefault();
        const $button = $(openingButton);
        if (openingBusy || !$button.length || $button.prop('disabled')) return false;
        openingBusy = true;
        $button.prop('disabled', true).removeClass('button-primary')
            .html('<i class="ofwc-spinner"></i> استخراج موجودی اول دوره…');
        $('#exportProductsOpeningQuantityProgress').show();
        $('#exportProductsOpeningQuantityProgressBar').addClass('hesabfa-waiting')
            .css('width', '0%').attr('aria-valuenow', null);
        $('#exportProductsOpeningQuantityStatus').prop('hidden', false)
            .text(openingGuid ? 'در حال دریافت نتیجه از حسابفا…' : 'در حال بررسی موجودی و قیمت کالاهای متصل…');
        requestOpeningQuantity(openingGuid ? {action: openingAction + 'JobStatus', guid: openingGuid}
            : {action: openingAction, batch: 1}, 0);
        return false;
    }

    $(document).on('click', openingButton, startOpeningQuantity);
    $(document).on('submit', openingForm, startOpeningQuantity);
    $(function () {
        if (openingGuid && $(openingForm).length) startOpeningQuantity();
    });

    function requestOpeningQuantity(data, attempt) {
        const $status = $('#exportProductsOpeningQuantityStatus');
        const $bar = $('#exportProductsOpeningQuantityProgressBar');
        const number = value => Number(value).toLocaleString('fa-IR');
        const progress = (percent, text) => {
            $bar.removeClass('hesabfa-waiting').css('width', percent + '%').attr('aria-valuenow', percent);
            $status.text(text);
        };
        const stop = message => {
            openingBusy = false;
            $('#exportProductsOpeningQuantityProgress').hide();
            $bar.removeClass('hesabfa-waiting');
            $status.text(message);
            $(openingButton).text(openingGuid ? 'پیگیری نتیجه در حسابفا' : 'استخراج موجودی اول دوره')
                .prop('disabled', false).addClass('button-primary');
        };
        const unknown = () => stop(data.guid
            ? 'دریافت نتیجه ممکن نشد. برای بررسی همان عملیات، «پیگیری نتیجه در حسابفا» را بزنید.'
            : 'پاسخ معتبری از سرور نرسید. پیش از هر تلاش دوباره، گزارش خطاهای ووکامرس و موجودی اول دوره در حسابفا را بررسی کنید.');

        // A failed submission may already have reached Hesabfa. Never replay it automatically.
        $.ajax({
            type: 'POST', url: (window.hesabfaAdmin && window.hesabfaAdmin.ajaxUrl) || ajaxurl,
            data: data, dataType: 'json', timeout: 120000
        }).fail(unknown).done(function (res) {
            if (!res || typeof res.error !== 'boolean') return unknown();
            if (res.error) {
                if (res.errorType === 'unknownJob' || res.errorType === 'alreadyDone') {
                    stop('این عملیات دیگر در صف پیگیری نیست. صفحه را تازه کنید و وضعیت موجودی را در حسابفا ببینید.');
                    $(openingButton).prop('disabled', true);
                    return;
                }
                openingGuid = '';
                if (res.errorType === 'expired') {
                    stop('آماده‌سازی متوقف شد. فهرست کالاها دیگر معتبر نیست. صفحه را دوباره بارگذاری کنید.');
                    return;
                }
                if (res.errorType === 'noProduct') {
                    stop('کالای متصل با موجودی و قیمت بیشتر از صفر پیدا نشد. چیزی به حسابفا ارسال نشد.');
                    return;
                }
                if (res.errorType === 'shareholderError' && res.redirectUrl) {
                    top.location.replace(res.redirectUrl);
                    return;
                }
                stop('ثبت موجودی تأیید نشد. قبل از تکرار، گزارش رویدادها و موجودی اول دوره را در حسابفا بررسی کنید.');
                return;
            }
            if (res.jobPending) {
                openingGuid = res.jobGuid || data.guid;
                if (!openingGuid) return unknown();
                const percent = Math.min(100, Math.max(0, Number(res.jobPercent) || 0));
                progress(80 + Math.floor(percent * 0.19), 'بررسی کالاها تمام شد. در حال ثبت در حسابفا…'
                    + (percent ? ' ' + number(percent) + '٪ از مرحلهٔ ثبت' : ''));
                if (attempt >= 300) return stop('هنوز نتیجه‌ای نرسیده است. برای بررسی دوباره، «پیگیری نتیجه در حسابفا» را بزنید.');
                setTimeout(() => requestOpeningQuantity({action: openingAction + 'JobStatus', guid: openingGuid}, attempt + 1), 2000);
                return;
            }
            if (res.done && res.redirectUrl) {
                openingGuid = '';
                progress(100, 'موجودی اول دوره برای ' + number(res.updateCount) + ' کالا ثبت شد.');
                setTimeout(() => top.location.replace(res.redirectUrl), 1000);
                return;
            }
            if (!data.guid && res.run && res.batch === data.batch && res.batch < res.totalBatch && res.total > 0) {
                progress(Math.floor(80 * res.checked / res.total),
                    number(res.checked) + ' از ' + number(res.total) + ' کالا بررسی شد. '
                    + number(res.prepared) + ' کالا آمادهٔ ارسال است.');
                requestOpeningQuantity({action: openingAction, batch: res.batch + 1, run: res.run}, 0);
                return;
            }
            unknown();
        });
    }

    $(function () {

        $('#hesabfa_export_customers').submit(function () {

            $('#hesabfa-export-customer-submit').attr('disabled', 'disabled');
            $('#hesabfa-export-customer-submit').removeClass('button-primary');
            $('#hesabfa-export-customer-submit').html('<i class="ofwc-spinner"></i> خروجی مشتریان، لطفاً صبر کنید...');
            $('#hesabfa-export-customer-submit i.spinner').show();

            $('#exportCustomersProgress').show();
            $('#exportCustomersProgressBar').css('width', 0 + '%').attr('aria-valuenow', 0);

            exportCustomers(1, 1, 1, 0);

            return false;
        });
    });

    function exportCustomers(batch, totalBatch, total, updateCount) {
        const data = {
            'action': 'hesabfa_adminExportCustomers',
            'batch': batch,
            'totalBatch': totalBatch,
            'total': total,
            'updateCount': updateCount
        };
        $.post(ajaxurl, data, function (response) {
            if (response !== 'failed') {
                const res = parseAjaxResponse(response);

                showJobNoteIfUsed('#exportCustomersProgressBar', res.usedJob);

                if (res.error && res.message) {
                    alert(res.message);
                }

                if (res.jobPending && res.jobGuid) {

                    const percent = res.jobPercent ? Math.round(res.jobPercent) : 0;
                    $('#exportCustomersProgressBar').css('width', percent + '%').attr('aria-valuenow', percent);
                    saveJobState('hesabfa_export_job_customers', {
                        guid: res.jobGuid, total: res.total, updateCount: res.updateCount, expectedCount: res.jobItemCount || 0
                    });
                    setTimeout(() => {
                        pollExportCustomersJob(res.jobGuid, res.total, res.updateCount, res.jobItemCount || 0, 0);
                    }, 2000);
                    return false;
                }

                res.batch = parseInt(res.batch);
                if (res.batch < res.totalBatch) {
                    let progress = (res.batch * 100) / res.totalBatch;
                    progress = Math.round(progress);
                    $('#exportCustomersProgressBar').css('width', progress + '%').attr('aria-valuenow', progress);
                    exportCustomers(res.batch + 1, res.totalBatch, res.total, res.updateCount);
                    return false;
                } else {
                    $('#exportCustomersProgressBar').css('width', 100 + '%').attr('aria-valuenow', 100);
                    setTimeout(() => {
                        top.location.replace(res.redirectUrl);
                    }, 1000);
                    return false;
                }
            } else {
                alert('خطا در استخراج مشتریان');
                return false;
            }
        });
    }

    function pollExportCustomersJob(guid, total, updateCount, expectedCount, attempt) {
        attempt = attempt || 0;

        if (attempt > 300) {
            alert('پردازش این خروجی در حسابفا بیش از حد معمول طول کشیده است. هیچ خطایی رخ نداده و پردازش در حسابفا همچنان در حال انجام است. برای مشاهده نتیجه، همین صفحه را رفرش کنید.');
            return;
        }

        const data = {
            'action': 'hesabfa_adminExportCustomersJobStatus',
            'guid': guid,
            'total': total,
            'updateCount': updateCount,
            'expectedCount': expectedCount
        };
        $.post(ajaxurl, data, function (response) {
            const res = parseAjaxResponse(response);

            showJobNoteIfUsed('#exportCustomersProgressBar', res.usedJob);

            if (res.jobPending) {
                const percent = res.jobPercent ? Math.round(res.jobPercent) : 0;
                $('#exportCustomersProgressBar').css('width', percent + '%').attr('aria-valuenow', percent);
                saveJobState('hesabfa_export_job_customers', {
                    guid: guid, total: res.total || total, updateCount: res.updateCount, expectedCount: expectedCount
                });
                setTimeout(() => {
                    pollExportCustomersJob(guid, res.total || total, res.updateCount, expectedCount, attempt + 1);
                }, 2000);
                return;
            }

            clearJobState('hesabfa_export_job_customers');

            if (res.error && res.message) {
                alert(res.message);
            }

            $('#exportCustomersProgressBar').css('width', 100 + '%').attr('aria-valuenow', 100);
            setTimeout(() => {
                top.location.replace(res.redirectUrl);
            }, 1000);
        });
    }

    $(function () {

        $('#hesabfa_sync_changes').submit(function () {

            $('#hesabfa-sync-changes-submit').attr('disabled', 'disabled');
            $('#hesabfa-sync-changes-submit').removeClass('button-primary');
            $('#hesabfa-sync-changes-submit').html('<i class="ofwc-spinner"></i> همسان سازی تغییرات...');
            $('#hesabfa-sync-changes-submit i.spinner').show();

            var data = {
                'action': 'hesabfa_adminSyncChanges'
            };

            $.post(ajaxurl, data).done(function (response) {
                if (typeof response === 'string' && response.includes('changesSyncResult=')) {
                    top.location.replace(response);
                } else {
                    alert('خطا در همگام‌سازی تغییرات');
                }
            }).fail(function () {
                alert('پاسخ سرور دریافت نشد. گزارش همگام‌سازی را بررسی کنید.');
            }).always(function () {
                $('#hesabfa-sync-changes-submit').prop('disabled', false).addClass('button-primary').text('همسان‌سازی تغییرات');
            });

            return false;
        });
    });

    $(function () {

        $('#hesabfa_sync_products').submit(function () {

            $('#hesabfa-sync-products-submit').attr('disabled', 'disabled');
            $('#hesabfa-sync-products-submit').removeClass('button-primary');
            $('#hesabfa-sync-products-submit').html('<i class="ofwc-spinner"></i> همسان سازی محصولات...');
            $('#hesabfa-sync-products-submit i.spinner').show();

            $('#syncProductsProgress').show();
            $('#syncProductsProgressBar').css('width', 0 + '%').attr('aria-valuenow', 0);

            syncProducts(1, 1, 1);

            return false;
        });
    });

    function syncProducts(batch, totalBatch, total, failedUrl) {
        const data = { action: 'hesabfa_adminSyncProducts', batch, totalBatch, total };
        const failed = function () {
            $('#hesabfa-sync-products-submit').prop('disabled', false).addClass('button-primary').text('همسان‌سازی محصولات');
            alert('خطا در همگام‌سازی محصولات. گزارش افزونه را بررسی کنید.');
        };
        $.post(ajaxurl, data, null, 'json').done(function (res) {
            if (!res || Number(res.batch) !== batch || !Number(res.totalBatch) || !res.redirectUrl) {
                failed();
                return;
            }
            const errorUrl = res.error ? res.redirectUrl : failedUrl;
            const progress = Math.round(batch * 100 / res.totalBatch);
            $('#syncProductsProgressBar').css('width', progress + '%').attr('aria-valuenow', progress);
            if (batch < res.totalBatch) {
                syncProducts(batch + 1, res.totalBatch, res.total, errorUrl);
            } else {
                top.location.replace(errorUrl || res.redirectUrl);
            }
        }).fail(failed);
    }

    $(function () {

        $('#hesabfa_sync_orders').submit(function () {

            $('#hesabfa-sync-orders-submit').attr('disabled', 'disabled');
            $('#hesabfa-sync-orders-submit').removeClass('button-primary');
            $('#hesabfa-sync-orders-submit').html('<i class="ofwc-spinner"></i> همسان سازی سفارشات...');
            $('#hesabfa-sync-orders-submit i.spinner').show();

            $('#syncOrdersProgress').show();
            $('#syncOrdersProgressBar').css('width', 0 + '%').attr('aria-valuenow', 0);

            syncOrders(1, 1, 1, 0);

            return false;
        });
    });

    function syncOrders(batch, totalBatch, total, updateCount) {
        var date = $('#hesabfa_sync_order_date').val();
        var endDate = $('#hesabfa_sync_order_end_date').val();

        const data = {
            'action': 'hesabfa_adminSyncOrders',
            'date': date,
            'endDate': endDate,
            'batch': batch,
            'totalBatch': totalBatch,
            'total': total,
            'updateCount': updateCount,
        };

        $.post(ajaxurl, data, function (response) {
            if (response !== 'failed') {
                const res = parseAjaxResponse(response);
                res.batch = parseInt(res.batch);
                if(res.batch) $('#syncOrdersStatistics').text(`پارت: ${res.batch} از ${res.totalBatch} - تعداد کل: ${res.total}`);
                if (res.batch < res.totalBatch) {
                    let progress = (res.batch * 100) / res.totalBatch;
                    progress = Math.round(progress);
                    $('#syncOrdersProgressBar').css('width', progress + '%').attr('aria-valuenow', progress);
                    syncOrders(res.batch + 1, res.totalBatch, res.total, res.updateCount);
                    return false;
                } else {
                    $('#syncOrdersProgressBar').css('width', 100 + '%').attr('aria-valuenow', 100);
                    setTimeout(() => {
                        top.location.replace(res.redirectUrl);
                    }, 1000);
                    return false;
                }
            } else {
                alert('خطا در همگام سازی سفارشات');
                return false;
            }
        });
    }

    $(function () {

        $('#hesabfa_update_products').submit(function () {
            const button = $('#hesabfa-update-products-submit');
            const originalLabel = button.html();
            button.prop('disabled', true).removeClass('button-primary')
                .html('<i class="ofwc-spinner"></i> بروزرسانی محصولات...');

            $('#updateProductsProgress').show();
            $('#updateProductsProgressBar').css('width', 0 + '%').attr('aria-valuenow', 0);

            updateProducts(1, 1, 1, function (message) {
                alert(message);
                button.prop('disabled', false).addClass('button-primary').html(originalLabel);
                $('#updateProductsProgress').hide();
            });

            return false;
        });
    });

    function updateProducts(batch, totalBatch, total, showError) {
        var data = {
            'action': 'hesabfa_adminUpdateProducts',
            'batch': batch,
            'totalBatch': totalBatch,
            'total': total
        };
        $.post(ajaxurl, data, function (res) {
            if (res.error) {
                showError(res.message || `به‌روزرسانی محصولات در دستهٔ ${res.batch} از ${res.totalBatch} متوقف شد. لاگ افزونه را بررسی کنید.`);
                return;
            }

            if (res.batch < res.totalBatch) {
                const progress = Math.round((res.batch * 100) / res.totalBatch);
                $('#updateProductsProgressBar').css('width', progress + '%').attr('aria-valuenow', progress);
                updateProducts(res.batch + 1, res.totalBatch, res.total, showError);
                return;
            }

            $('#updateProductsProgressBar').css('width', 100 + '%').attr('aria-valuenow', 100);
            top.location.replace(res.redirectUrl);
        }, 'json').fail(function (xhr) {
            const status = xhr.status ? ` (HTTP ${xhr.status})` : '';
            showError(`دریافت پاسخ دستهٔ ${batch} به‌روزرسانی محصولات ناموفق بود${status}.`);
        });
    }

    $(function () {

        const nav = document.getElementById('hesabfa-nav');
        if (nav) {
            const toggle = nav.previousElementSibling;
            toggle.hidden = false;
            toggle.addEventListener('click', () => {
                toggle.setAttribute('aria-expanded', toggle.getAttribute('aria-expanded') !== 'true');
            });
        }

        // Register only while there are changes, so normal navigation can use the back/forward cache.
        function warnOnExit(event) {
            event.preventDefault();
            event.returnValue = true;
        }
        function protectEdits(dirty) {
            if (dirty) window.addEventListener('beforeunload', warnOnExit);
            else window.removeEventListener('beforeunload', warnOnExit);
        }

        const settings = document.getElementById('hesabfa_form');
        if (settings && settings.closest('.hesabfa-page')) {
            const message = document.createElement('span');
            message.className = 'hesabfa-unsaved';
            message.setAttribute('role', 'status');
            settings.querySelector('.submit').appendChild(message);
            const fields = Array.from(settings.elements).filter(el => el.name && !['hidden', 'submit'].includes(el.type));
            const read = el => {
                if (el.type === 'checkbox' || el.type === 'radio') return el.checked;
                if (el.multiple) return JSON.stringify(Array.from(el.selectedOptions, option => option.value));
                return el.value;
            };
            const initial = fields.map(read);
            function updateSettings() {
                const dirty = fields.some((field, i) => read(field) !== initial[i]);
                protectEdits(dirty);
                message.textContent = dirty ? hesabfaAdmin.unsavedChanges : '';
            }
            settings.addEventListener('input', updateSettings);
            settings.addEventListener('change', updateSettings);
            settings.addEventListener('submit', () => protectEdits(false));
            window.addEventListener('pageshow', updateSettings);
        }

        const manual = document.getElementById('hesabfa_sync_products_manually');
        if (!manual) return;
        document.getElementById('pageRpp').addEventListener('change', () => {
            document.getElementById('pageNumber').value = '1';
        });

        const codes = Array.from(manual.querySelectorAll('.code-input'));
        const feedback = document.getElementById('hesabfa-code-feedback');
        const submit = document.getElementById('hesabfa_sync_products_manually-submit');
        if (!submit) return;

        function showEdits() {
            let count = 0;
            codes.forEach(input => {
                const changed = input.value !== input.defaultValue;
                const row = input.closest('tr');
                const state = row.querySelector('.hesabfa-code-state');
                state.textContent = changed ? (input.value.trim() ? 'ویرایش شده' : 'قطع اتصال') :
                    (input.defaultValue ? 'متصل' : 'بدون اتصال');
                row.classList.toggle('is-edited', changed);
                if (changed) count++;
            });
            protectEdits(count > 0);
            feedback.classList.remove('is-error', 'is-saved');
            feedback.textContent = count ? count.toLocaleString('fa-IR') + ' تغییر ذخیره نشده' : '';
        }
        manual.addEventListener('input', event => {
            event.target.removeAttribute('aria-invalid');
            showEdits();
        });
        window.addEventListener('pageshow', event => {
            if (event.persisted) showEdits();
        });
        showEdits();

        // Use a one-time, tab-local message after loading the normalized codes from WordPress.
        const savedKey = 'hesabfa.manual.saved.' + window.location.pathname;
        try {
            const savedAt = Number(sessionStorage.getItem(savedKey));
            sessionStorage.removeItem(savedKey);
            if (Date.now() - savedAt < 30000 && !feedback.textContent) {
                feedback.classList.add('is-saved');
                feedback.textContent = 'تغییرات این صفحه ذخیره شد.';
            }
        } catch (err) { /* Storage may be disabled. */ }

        function busy(saving) {
            submit.disabled = saving;
            codes.forEach(input => { input.readOnly = saving; });
        }
        function showFailure(messages) {
            busy(false);
            feedback.classList.add('is-error');
            feedback.textContent = messages.join('\n');
            feedback.focus();
        }

        manual.addEventListener('submit', function (event) {
            event.preventDefault();
            if (submit.disabled) return;
            busy(true);
            feedback.classList.remove('is-error', 'is-saved');
            feedback.textContent = 'در حال ذخیره…';
            const data = {
                action: 'hesabfa_adminSyncProductsManually',
                itemsData: codes.map(input => ({ productId: input.id, code: input.value }))
            };
            const failed = () => showFailure(['نتیجه ذخیره دریافت نشد. اتصال را بررسی و دوباره تلاش کنید.']);
            $.post(ajaxurl, data, function (response) {
                let result;
                try {
                    result = parseAjaxResponse(response);
                } catch (err) {
                    return failed();
                }
                if (!result || typeof result.error !== 'boolean') return failed();
                if (result.error) {
                    const missing = Array.isArray(result.notFoundCodes) ? result.notFoundCodes : [];
                    const messages = Array.isArray(result.conflicts) ? result.conflicts.slice() : [];
                    if (missing.length) messages.push('این کدها در حسابفا پیدا نشدند. ' + missing.join('، '));
                    if (!messages.length) return failed();
                    codes.forEach(input => {
                        if (missing.includes(input.value.trim())) input.setAttribute('aria-invalid', 'true');
                        else input.removeAttribute('aria-invalid');
                    });
                    // The server may have applied valid links and removals independently.
                    messages.push('ممکن است بخشی از تغییرات ثبت شده باشد. موارد بالا را بررسی و دوباره ذخیره کنید.');
                    return showFailure(messages);
                }
                protectEdits(false);
                try { sessionStorage.setItem(savedKey, String(Date.now())); } catch (err) { /* Optional. */ }
                const destination = new URL(window.location.href);
                destination.searchParams.delete('data');
                window.location.replace(destination.href);
            }).fail(failed);
        });
    });

    $(function bindInvoiceButtons() {
        $(".btn-submit-invoice").on( "click", function() {
            var orderId = $(this).attr("data-order-id");

            var btnEl = $('.btn-submit-invoice[data-order-id=' + orderId + ']');

            if (btnEl.hasClass('disabled')) {
                return false;
            }

            btnEl.attr('aria-disabled', true);
            btnEl.addClass('disabled');
            btnEl.html('ثبت فاکتور...');

            submitInvoice(orderId);
        });

        $(".btn-remove-invoice").on( "click", function() {
            var orderId = $(this).attr("data-order-id");

            var btnEl = $('.btn-remove-invoice[data-order-id=' + orderId + ']');

            btnEl.attr('aria-disabled', true);
            btnEl.addClass('disabled');
            btnEl.html('حذف فاکتور...');

            RemoveInvoice(orderId);
        });
    });

    function submitInvoice(orderId) {
        var data = {
            'action': 'hesabfa_adminSubmitInvoice',
            'orderId': orderId
        };
        $.post(ajaxurl, data, function (response) {
            let res = null;
            try {
                res = parseAjaxResponse(response);
            } catch (e) {
                res = null;
            }
            if (res === true) {
                location.reload();
            } else {
                alert('خطا در ثبت فاکتور. جزئیات در لاگ افزونه ثبت شده است.');
                location.reload();
            }
        }).fail(function () {
            alert('خطا در ثبت فاکتور');
            location.reload();
        });
    }

    function RemoveInvoice(orderId) {
        var data = {
            'action': 'hesabfa_adminRemoveInvoice',
            'orderId': orderId
        };
        $.post(ajaxurl, data, function (response) {
            if ('failed' !== response) {
                const res = parseAjaxResponse(response);

                location.reload();
            } else {
                alert('خطا در حذف فاکتور');
                return false;
            }
        });
    }

    $(function () {

        $('#hesabfa-clear-plugin-data').click(function () {
            if (confirm('هشدار: با انجام این عملیات کلیه اطلاعات افزونه شامل روابط بین کالاها، مشتریان و فاکتور ها و همینطور تنظیمات افزونه حذف می گردد.' +
                'آیا از انجام این عملیات مطمئن هستید؟')) {
                $('#hesabfa-clear-plugin-data').addClass('disabled');
                $('#hesabfa-clear-plugin-data').html('حذف دیتای افزونه...');
                var data = {
                    'action': 'hesabfa_adminClearPluginData'
                };
                $.post(ajaxurl, data, function (response) {
                    $('#hesabfa-clear-plugin-data').removeClass('disabled');
                    $('#hesabfa-clear-plugin-data').html('حذف داده‌های افزونه');
                    if ('failed' !== response) {
                        alert('دیتای افزونه با موفقیت حذف شد.');
                        return false;
                    } else {
                        alert('خطا در هنگام حذف دیتای افزونه.');
                        return false;
                    }
                });
            } else {

            }
            return false;
        });

        $('#hesabfa-install-plugin-data').click(function () {
            if (confirm('با انجام این عملیات تنظیمات پیش فرض افزونه بازیابی می گردد. ' +
                'در صورت وجود اطلاعات ارتباطی نسخه قدیم افزونه در این سایت، آن اطلاعات نیز ' +
                'به صورت پردازش دسته‌ای به نسخه جدید منتقل می‌شود. آیا از انجام این عملیات مطمئن هستید؟')) {
                $('#hesabfa-install-plugin-data').addClass('disabled');
                $('#hesabfa-install-plugin-data').html('در حال نصب/انتقال...');
                $('#hesabfaInstallPluginDataProgress').show();
                $('#hesabfaInstallPluginDataProgressBar').css('width', 0 + '%').attr('aria-valuenow', 0);

                migrateLegacyPluginData(1, {product: 0, customer: 0, order: 0, returnOrder: 0, skipped: 0});
            } else {

            }
            return false;
        });

        $('input[name="hesabfa-remove-links-mode"]').change(function () {
            if ($('input[name="hesabfa-remove-links-mode"]:checked').val() === 'range') {
                $('#hesabfa-remove-links-range').show();
            } else {
                $('#hesabfa-remove-links-range').hide();
            }
        });

        $('#hesabfa-remove-links-submit').click(function () {
            var objectType = $('#hesabfa-remove-links-type').val();
            var mode = $('input[name="hesabfa-remove-links-mode"]:checked').val();
            var fromId = $('#hesabfa-remove-links-from').val();
            var toId = $('#hesabfa-remove-links-to').val();

            if (mode === 'range') {
                if (!fromId || !toId) {
                    alert('لطفا بازه شناسه ووکامرس را وارد کنید.');
                    return false;
                }
                if (parseInt(fromId, 10) > parseInt(toId, 10)) {
                    alert('شناسه شروع باید کوچکتر یا مساوی شناسه پایان باشد.');
                    return false;
                }
            }

            var confirmMsg = mode === 'range'
                ? 'هشدار: ارتباط این نوع رکورد با حسابفا در بازه انتخاب شده حذف می گردد. آیا از انجام این عملیات مطمئن هستید؟'
                : 'هشدار: کلیه ارتباطات ذخیره شده این نوع رکورد با حسابفا حذف می گردد. آیا از انجام این عملیات مطمئن هستید؟';

            if (!confirm(confirmMsg)) {
                return false;
            }

            $('#hesabfa-remove-links-submit').addClass('disabled');
            $('#hesabfa-remove-links-submit').html('در حال حذف...');

            var data = {
                'action': 'hesabfa_adminRemoveLinks',
                'objectType': objectType,
                'mode': mode,
                'fromId': fromId,
                'toId': toId
            };

            $.post(ajaxurl, data, function (response) {
                $('#hesabfa-remove-links-submit').removeClass('disabled');
                $('#hesabfa-remove-links-submit').html('حذف لینک ها');

                var res = null;
                try {
                    res = parseAjaxResponse(response);
                } catch (e) {
                    res = null;
                }

                if (res && res.success) {
                    alert('عملیات با موفقیت انجام شد. تعداد ' + res.deleted + ' ارتباط حذف شد.');
                } else {
                    alert('خطا در هنگام حذف ارتباطات.');
                }
            });

            return false;
        });
    });

    function migrateLegacyPluginData(batch, totals) {
        var data = {
            'action': 'hesabfa_adminInstallPluginData',
            'batch': batch
        };

        $.post(ajaxurl, data, function (response) {
            var res = null;
            try {
                res = parseAjaxResponse(response);
            } catch (e) {
                res = null;
            }

            if (!res || !res.Success || !res.Stats) {
                finishMigrateLegacyPluginData(false);
                return;
            }

            Object.keys(totals).forEach(function (key) {
                totals[key] += res.Stats[key];
            });
            var progress = res.TotalBatch > 0 ? Math.round((res.Batch * 100) / res.TotalBatch) : 100;
            $('#hesabfaInstallPluginDataProgressBar').css('width', progress + '%').attr('aria-valuenow', progress);

            if (res.Batch < res.TotalBatch) {
                migrateLegacyPluginData(res.Batch + 1, totals);
                return;
            }

            $('#hesabfaInstallPluginDataProgressBar').css('width', 100 + '%').attr('aria-valuenow', 100);
            finishMigrateLegacyPluginData(true, {Total: res.Total, Stats: totals});
        }).fail(function () {
            finishMigrateLegacyPluginData(false);
        });
    }

    function finishMigrateLegacyPluginData(success, res) {
        $('#hesabfa-install-plugin-data').removeClass('disabled');
        $('#hesabfa-install-plugin-data').html('نصب داده‌های افزونه');

        if (!success) {
            alert('خطا در هنگام نصب/انتقال دیتای افزونه.');
            return;
        }

        var stats = (res && res.Stats) || {};
        var total = (res && res.Total) || 0;

        if (total > 0) {
            alert(
                'دیتای افزونه با موفقیت نصب شد و اطلاعات ارتباطی نسخه قدیم منتقل شد.\n' +
                'محصولات: ' + (stats.product || 0) + '\n' +
                'مشتریان: ' + (stats.customer || 0) + '\n' +
                'فاکتورها: ' + (stats.order || 0) + '\n' +
                'فاکتورهای برگشتی: ' + (stats.returnOrder || 0) + '\n' +
                'رد شده (رکورد قدیمی که دیگر در سایت وجود ندارد): ' + (stats.skipped || 0)
            );
        } else {
            alert('دیتای افزونه با موفقیت نصب شد. اطلاعات ارتباطی نسخه قدیم افزونه در این سایت یافت نشد.');
        }
    }

    $(function () {

        $(".hesabfa-item-save").on('click', function () {
            const productId = $("#panel_product_data_hesabfa").data('product-id');
            const attributeId = $(this).data('id');
            const code = $("#hesabfa-item-" + attributeId).val();
            var data = {
                'action': 'hesabfa_adminChangeProductCode',
                'productId': productId,
                'attributeId': attributeId,
                'code': code,
            };
            $(this).prop('disabled', true);
            const _this = this;
            $.post(ajaxurl, data, function (response) {
                $(_this).prop('disabled', false);
                if ('failed' !== response) {
                    const res = parseAjaxResponse(response);
                    alert(res.error ? res.message : 'کد کالای متصل با موفقیت تغییر کرد.');
                    return false;
                } else {
                    alert('خطا در هنگام تغییر کد کالای متصل.');
                    return false;
                }
            });
        });

        $(".hesabfa-item-delete-link").on('click', function (){
            const productId = $("#panel_product_data_hesabfa").data('product-id');
            const attributeId = $(this).data('id');
            var data = {
                'action': 'hesabfa_adminDeleteProductLink',
                'productId': productId,
                'attributeId': attributeId,
            };
            $(this).prop('disabled', true);
            const _this = this;
            $.post(ajaxurl, data, function (response) {
                $(_this).prop('disabled', false);
                if ('failed' !== response) {
                    const res = parseAjaxResponse(response);

                    if (!res.error) $("#hesabfa-item-" + attributeId).val('');
                    setTimeout(function (){
                        alert(res.error ? res.message : 'ارتباط محصول با موفقیت حذف شد');
                    }, 100);
                    return false;
                } else {
                    alert('خطا در هنگام حذف ارتباط');
                    return false;
                }
            });
        });

        $("#hesabfa-delete-contact-link").on('click', function (e) {
            e.preventDefault();

            if (!confirm('آیا از حذف ارتباط این شخص با حسابفا مطمئن هستید؟')) {
                return false;
            }

            const $btn = $(this);
            const data = {
                'action': 'hesabfa_adminDeleteContactLink',
                'user_id': $btn.data('user-id')
            };

            $btn.prop('disabled', true);
            $.post(ajaxurl, data, function (response) {
                $btn.prop('disabled', false);

                var res = null;
                try {
                    res = parseAjaxResponse(response);
                } catch (err) {
                    res = null;
                }

                if (res && res.success) {
                    $('#user_hesabfa_code').val('');
                    alert('ارتباط این شخص با حسابفا با موفقیت حذف شد.');
                } else {
                    alert('خطا در هنگام حذف ارتباط.');
                }
            }).fail(function () {
                $btn.prop('disabled', false);
                alert('خطا در هنگام حذف ارتباط.');
            });

            return false;
        });

        $(".hesabfa-item-update").on('click', function (){
            const productId = $("#panel_product_data_hesabfa").data('product-id');
            const attributeId = $(this).data('id');
            var data = {
                'action': 'hesabfa_adminUpdateProduct',
                'productId': productId,
                'attributeId': attributeId
            };
            $(this).prop('disabled', true);
            const _this = this;
            $.post(ajaxurl, data, function (response) {
                if ('failed' !== response) {
                    const res = parseAjaxResponse(response);
                    if(res.error) {
                        $(_this).prop('disabled', false);
                        alert(res.message);
                        return false;
                    }

                    location.reload();
                    return false;
                } else {
                    $(_this).prop('disabled', false);
                    alert('خطا در هنگام بروزرسانی محصول');
                    return false;
                }
            });
        });

        $("#hesabfa-item-save-all").on('click', function (){
            const productId = $("#panel_product_data_hesabfa").data('product-id');
            const itemsCode = $(".hesabfa-item-code");
            const itemsData = [];
            for (let i = 0; i < itemsCode.length; i++) {
                const item = itemsCode[i];
                const attributeId = $(item).data('id');
                const code = $(item).val();
                itemsData.push({attributeId: attributeId, code: code});
            }

            var data = {
                'action': 'hesabfa_adminChangeProductsCode',
                'productId': productId,
                'itemsData': itemsData
            };
            $(this).prop('disabled', true);
            const _this = this;
            $.post(ajaxurl, data, function (response) {
                $(_this).prop('disabled', false);
                if ('failed' !== response) {
                    const res = parseAjaxResponse(response);
                    alert(res.error ? res.message : 'کد کالاهای متصل با موفقیت تغییر کرد.');
                    location.reload();
                    return false;
                } else {
                    alert('خطا در هنگام تغییر کد کالاهای متصل');
                    return false;
                }
            });
        });

        $("#hesabfa-item-delete-link-all").on('click', function (){
            const productId = $("#panel_product_data_hesabfa").data('product-id');
            var data = {
                'action': 'hesabfa_adminDeleteProductsLink',
                'productId': productId
            };
            $(this).prop('disabled', true);
            const _this = this;
            $.post(ajaxurl, data, function (response) {
                const result = parseAjaxResponse(response);
                if (!result || result.error !== false) {
                    alert(result && result.message ? result.message : 'خطا در هنگام حذف ارتباط');
                    return;
                }
                $("#panel_product_data_hesabfa .hesabfa-item-code").val('');
                $('[id^="hesabfa_hesabfa_item_code_"]').val('');
                alert('ارتباط محصولات با موفقیت حذف شد.');
            }, 'json').fail(function () {
                alert('خطا در هنگام حذف ارتباط');
            }).always(function () {
                $(_this).prop('disabled', false);
            });
        });

        $("#hesabfa-item-update-all").on('click', function (){
            const productId = $("#panel_product_data_hesabfa").data('product-id');
            var data = {
                'action': 'hesabfa_adminUpdateProductAndVariations',
                'productId': productId
            };
            $(this).prop('disabled', true);
            const _this = this;
            $.post(ajaxurl, data, function (response) {
                $(_this).prop('disabled', false);
                if ('failed' !== response) {
                    const res = parseAjaxResponse(response);
                    if(res.error)
                    {
                        alert(res.message);
                        return false;
                    }
                    window.location.reload();
                    return false;
                } else {
                    alert('خطا در هنگام بروزرسانی محصول');
                    return false;
                }
            });
        });
    });

    $(function (){
        let radio           = $('input:radio[name="addFieldsRadio"]');
        let radioChecked    = $('input:radio[name="addFieldsRadio"]:checked');
        let textInput       = $('.contact_text_input');

        if(radioChecked.val() === '2'){
            textInput.prop( "disabled", false );
        }else {
            textInput.prop( "disabled", true );
        }
        $(radio).on('click',function (){
            if($(this).val() === '2'){
                textInput.prop( "disabled", false );
            }else {
                textInput.prop( "disabled", true );
            }
        });

    });

    $(function resumeOtherJobs() {
        resumeJobIfPending(
            'hesabfa_export_job_customers', '#hesabfa_export_customers', '#hesabfa-export-customer-submit',
            '#exportCustomersProgress', '#exportCustomersProgressBar',
            '<i class="ofwc-spinner"></i> خروجی مشتریان، لطفاً صبر کنید...', pollExportCustomersJob
        );
    });
})(jQuery);

jQuery(function ($) {
    'use strict';
    $(document).on('mouseenter focusin', '.hesabfa-help', function () {
        var box = $(this).find('.hesabfa-help-box');
        if (!box.length) return;
        box.removeClass('hesabfa-help-below');
        box[0].style.removeProperty('--hf-shift');
        var r = box[0].getBoundingClientRect();
        var w = document.documentElement.clientWidth;
        const shift = Math.max(8 - r.left, Math.min(0, w - 8 - r.right));
        box[0].style.setProperty('--hf-shift', shift + 'px');
        if (r.top < 40) box.addClass('hesabfa-help-below');
    });
});
