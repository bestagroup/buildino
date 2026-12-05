(() => {
    'use strict';
    const root = document.querySelector('[data-period-page]');
    if (!root) return;
    const $ = key => root.querySelector(`[data-period-${key}]`);
    const config = window.BuildinoPeriodConfig;
    const buildings = new Map(config.buildings.map(row => [String(row.id), row]));
    const form = $('form'), buildingSelect = $('building');
    const request = (...args) => window.BuildinoCoreFlows.request(...args);
    const labels = { draft: 'پیش‌نویس', calculating: 'در حال محاسبه', calculated: 'محاسبه‌شده', issued: 'صادرشده', closed: 'بسته‌شده', cancelled: 'لغوشده' };
    const number = value => value === undefined || value === null ? '—' : Number(value).toLocaleString('fa-IR');
    const date = value => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? new Date(`${value}T12:00:00`).toLocaleDateString('fa-IR', { year: 'numeric', month: 'long', day: 'numeric' }) : 'تعیین نشده';
    const node = (tag, cls, text) => { const el = document.createElement(tag); el.className = cls || ''; if (text !== undefined) el.textContent = text; return el; };
    const building = () => buildings.get(buildingSelect.value);
    const field = key => form.elements.namedItem(key);
    const visibleField = key => { const el = field(key); return el.type === 'hidden' ? el.previousElementSibling : el; };
    const value = key => field(key).value.trim();
    const refresh = select => window.BuildinoSelect2?.refresh(select);
    const monthNames = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    const selectedMonths = new Set();
    let templateKey = '', batchTicket = 0, batchTimer = null, batchPreviewKey = '';
    const months = () => [...selectedMonths].sort((a, b) => a - b);
    const batchData = () => ({ year: Number(value('year')), months: months(), ...Object.fromEntries(['period_start', 'period_end', 'due_date'].map(key => [key, value(key)])) });
    let review = null;
    let records = [], selected = null, detailId = null, editingId = null, returnView = 'directory', action = null;
    let page = 1, lastPage = 1, total = 0, listTicket = 0, detailTicket = 0, busy = false, loadingList = false, loadingDetail = false, dirty = false;
    const message = (kind, text = '') => {
        for (const key of ['error', 'success']) { $(key).hidden = kind !== key || !text; $(key).textContent = kind === key ? text : ''; }
    };
    const translations = {
        'This charge period overlaps an existing period.': 'بازه این دوره با دوره دیگری در همین ساختمان هم‌پوشانی دارد. تاریخ‌ها را اصلاح کنید.',
        'Only a draft charge period can be edited.': 'فقط دوره پیش‌نویس قابل ویرایش است. وضعیت دوره را به‌روزرسانی کنید.',
        'Only draft or calculated charge periods can be recalculated.': 'محاسبه فقط برای دوره پیش‌نویس یا محاسبه‌شده امکان‌پذیر است.',
        'Charge period must be calculated before issuance.': 'قبل از صدور صورتحساب، محاسبه شارژ دوره را انجام دهید.',
        'No active unit exists for this building.': 'در این ساختمان واحد فعالی برای محاسبه شارژ وجود ندارد.',
    };
    const translate = text => translations[text] || text;
    const clearFieldErrors = () => {
        root.querySelectorAll('[data-period-field-error]').forEach(el => { el.hidden = true; el.textContent = ''; });
        form.querySelectorAll('[aria-invalid]').forEach(el => el.removeAttribute('aria-invalid'));
    };
    const showFieldError = (key, text) => {
        const el = visibleField(key), feedback = root.querySelector(`[data-period-field-error="${key}"]`);
        if (feedback) { feedback.textContent = text; feedback.hidden = false; }
        el.setAttribute('aria-invalid', 'true');
    };
    const report = (error, inForm = false) => {
        const errors = Object.entries(error.errors || {}), lines = errors.flatMap(([, texts]) => Array.isArray(texts) ? texts : [texts]).map(translate);
        message('error', lines.join('؛ ') || (error.status ? translate(error.message) : 'ارتباط با سرور برقرار نشد. اگر عملیات ثبت یا اجرا کرده‌اید، پیش از تکرار، وضعیت دوره را به‌روزرسانی کنید.'));
        let first;
        if (inForm) for (const [key, texts] of errors) if (field(key)) { showFieldError(key, translate(Array.isArray(texts) ? texts[0] : texts)); first ||= visibleField(key); }
        (first || $('error')).focus();
    };
    const canCalculate = () => Boolean(selected && building()?.canCalculate && ['draft', 'calculated'].includes(selected.status));
    const canIssue = () => Boolean(selected?.status === 'calculated' && building()?.canIssue);
    const sync = () => {
        root.setAttribute('aria-busy', String(busy));
        root.querySelectorAll('button').forEach(el => el.disabled = busy);
        buildingSelect.disabled = busy; refresh(buildingSelect);
        $('fields').disabled = busy;
        $('new').hidden = !building()?.canCreate;
        $('formulas').hidden = !building()?.canViewFormulas;
        $('directory').setAttribute('aria-busy', String(loadingList));
        $('prev').disabled = busy || loadingList || page <= 1;
        $('next').disabled = busy || loadingList || page >= lastPage;
        $('edit').hidden = !(selected?.status === 'draft' && building()?.canUpdate);
        $('calculate').hidden = !canCalculate();
        $('calculate').textContent = selected?.status === 'calculated' ? 'محاسبه مجدد شارژ' : 'محاسبه شارژ';
        $('calculate').classList.toggle('ownership-button--primary', selected?.status !== 'calculated');
        $('issue').hidden = !canIssue();
        $('invoice-link').hidden = !building()?.canViewInvoices || !['issued', 'closed'].includes(selected?.status);
        const smsLink = $('sms-link');
        smsLink.hidden = busy || loadingDetail || !building()?.canSendSms || !['issued', 'closed'].includes(selected?.status);
        if (!smsLink.hidden) {
            const url = new URL(config.smsUrl, window.location.origin);
            url.searchParams.set('building_id', buildingSelect.value);
            url.searchParams.set('period_id', selected.id);
            smsLink.href = url.href;
        } else smsLink.removeAttribute('href');
        $('detail').setAttribute('aria-busy', String(loadingDetail || busy));
        $('save').textContent = busy ? 'در حال ذخیره…' : editingId ? 'ذخیره تغییرات دوره' : `ذخیره ${number(selectedMonths.size)} دوره انتخاب‌شده`;
        $('action-submit').textContent = busy ? 'در حال اجرا…' : action === 'issue' ? 'تأیید و صدور صورتحساب‌ها' : 'تأیید و محاسبه';
        $('action-submit').disabled = busy || (action === 'calculate' && (!review || review.errors.length > 0));
    };
    const showView = (name, focus = true) => {
        window.jalaliDatepicker?.hide();
        for (const key of ['location', 'directory', 'editor', 'detail']) $(key).hidden = key !== name;
        $('resume').hidden = !building();
        if (focus) root.querySelector(`#period-${name}-title`)?.focus();
    };
    const badge = (el, status) => { el.dataset.state = status; el.textContent = labels[status] || 'وضعیت نامشخص'; };
    const renderList = () => {
        $('list').replaceChildren();
        const search = $('search').value.trim(), status = $('filter').value;
        const filtered = records.filter(row => (!search || row.title.includes(search)) && (!status || row.status === status));
        $('list-status').textContent = records.length ? `${number(filtered.length)} دوره در این صفحه · ${number(total)} دوره در ساختمان` : 'هنوز دوره‌ای در این صفحه وجود ندارد.';
        if (!filtered.length) $('list').append(node('p', 'ownership-empty', records.length ? 'دوره‌ای مطابق این جست‌وجو در صفحه فعلی پیدا نشد. فیلتر را تغییر دهید یا صفحات دیگر را ببینید.' : building()?.canCreate ? 'برای شروع، یک دوره شارژ جدید تعریف کنید.' : 'دوره‌ای برای نمایش ثبت نشده است.'));
        for (const row of filtered) {
            const item = node('article', 'period-record'), copy = node('div'), actions = node('div', 'period-record__actions');
            copy.append(node('h4', '', row.title), node('p', '', `${date(row.period_start)} تا ${date(row.period_end)}`), node('p', '', `سررسید پرداخت: ${date(row.due_date)}`));
            const state = node('span', 'period-badge'); badge(state, row.status);
            const open = node('button', 'ownership-button', 'مشاهده و ادامه'); open.type = 'button';
            open.addEventListener('click', () => { if (!busy) openDetail(row.id); }); open.disabled = busy;
            actions.append(state, open); item.append(copy, actions); $('list').append(item);
        }
        $('pagination').textContent = `صفحه ${number(page)} از ${number(lastPage)}`;
    };
    async function loadList(target = page) {
        if (!building()) return;
        const ticket = ++listTicket; loadingList = true; records = []; $('list').replaceChildren();
        $('pagination').textContent = ''; $('list-status').textContent = 'در حال دریافت دوره‌های شارژ…'; sync();
        try {
            const payload = await request(`/api/v1/buildings/${buildingSelect.value}/charge-periods?page=${target}`);
            if (ticket !== listTicket) return;
            records = payload.data; page = payload.meta?.current_page || 1; lastPage = payload.meta?.last_page || 1; total = payload.meta?.total ?? records.length;
            renderList();
        } catch (error) { if (ticket === listTicket) { $('list-status').textContent = 'دریافت دوره‌ها انجام نشد؛ به‌روزرسانی را بزنید.'; report(error); } }
        finally { if (ticket === listTicket) { loadingList = false; sync(); } }
    }
    const renderDetail = () => {
        if (!selected) return;
        $('detail-title').textContent = selected.title;
        $('detail-context').textContent = building()?.title || '';
        badge($('status'), selected.status);
        $('start').textContent = date(selected.period_start); $('end').textContent = date(selected.period_end); $('due').textContent = date(selected.due_date);
        $('calculations').textContent = number(selected.calculations_count);
        $('allocations').textContent = number(selected.expense_allocations_count);
        $('invoices').textContent = number(selected.invoices_count);
        const finished = ['issued', 'closed'].includes(selected.status), current = selected.status === 'calculated' || finished ? 2 : 1;
        root.querySelectorAll('[data-period-stage]').forEach(el => {
            const index = Number(el.dataset.periodStage), cancelled = selected.status === 'cancelled';
            el.classList.toggle('is-current', !finished && !cancelled && index === current);
            el.classList.toggle('is-complete', !cancelled && (finished || index < current));
            if (!finished && !cancelled && index === current) el.setAttribute('aria-current', 'step'); else el.removeAttribute('aria-current');
        });
        const guidance = {
            draft: ['آماده محاسبه شارژ', 'محاسبه بر اساس فرمول‌های فعال ساختمان و هزینه‌های ثبت‌شده در بازه دوره انجام می‌شود. در این مرحله هنوز صورتحساب صادر نمی‌شود.'],
            calculating: ['محاسبه در حال انجام است', 'برای مشاهده نتیجه، وضعیت دوره را دوباره دریافت کنید. تا مشخص‌شدن نتیجه، عملیات را تکرار نکنید.'],
            calculated: ['محاسبه انجام شده؛ نوبت صدور است', 'تعداد محاسبات و سهم‌های هزینه در بالا نمایش داده شده است. با صدور، صورتحساب واحدها ایجاد می‌شود. محاسبه مجدد، نتیجه محاسبه قبلی را جایگزین می‌کند.'],
            issued: ['صورتحساب‌های دوره صادر شده‌اند', 'این دوره دیگر قابل ویرایش یا محاسبه مجدد نیست. مبالغ و جزئیات را در بخش صورتحساب‌ها بررسی کنید.'],
            closed: ['دوره بسته شده است', 'اطلاعات این دوره برای مشاهده سوابق در دسترس است.'],
            cancelled: ['دوره لغو شده است', 'برای این وضعیت، عملیات محاسبه یا صدور در دسترس نیست.'],
        }[selected.status] || ['وضعیت دوره نیاز به بررسی دارد', 'برای دریافت آخرین وضعیت، اطلاعات دوره را به‌روزرسانی کنید.'];
        $('next-title').textContent = guidance[0];
        $('next-hint').textContent = guidance[1] + (selected.status === 'draft' && !building()?.canCalculate ? ' محاسبه باید توسط کاربری با مجوز محاسبه انجام شود.' : selected.status === 'calculated' && !building()?.canIssue ? ' صدور باید توسط کاربری با مجوز صدور انجام شود.' : '');
        $('detail-status').textContent = ''; $('detail-body').hidden = false; $('detail-retry').hidden = true;
        action = null; $('confirm').hidden = true; $('detail-actions').hidden = false; sync();
    };
    async function openDetail(id, keepMessage = false) {
        const ticket = ++detailTicket; detailId = id; selected = null; loadingDetail = true; action = null;
        if (!keepMessage) message('', '');
        $('detail-title').textContent = 'جزئیات دوره'; $('detail-context').textContent = building()?.title || '';
        $('detail-body').hidden = true; $('detail-retry').hidden = true; $('detail-status').textContent = 'در حال دریافت آخرین وضعیت دوره…';
        showView('detail'); sync();
        try {
            const payload = await request(`/api/v1/charge-periods/${id}`);
            if (ticket !== detailTicket) return;
            selected = payload.data; renderDetail();
        } catch (error) { if (ticket === detailTicket) { $('detail-status').textContent = 'اطلاعات دوره دریافت نشد.'; $('detail-retry').hidden = false; report(error); } }
        finally { if (ticket === detailTicket) { loadingDetail = false; sync(); } }
    }
    const setDate = (key, dateValue) => {
        const el = visibleField(key);
        el.value = field(key).type === 'hidden' ? window.BuildinoJalaliDatepicker.serverToJalali(dateValue, 'date') : dateValue || '';
        el.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const previewBatch = async () => {
        const data = batchData(), key = JSON.stringify(data), ticket = ++batchTicket;
        batchPreviewKey = '';
        const target = $('batch-preview'); target.replaceChildren();
        if (editingId || !data.months.length || !data.period_start || !data.period_end || !data.due_date) return false;
        target.append(node('p', '', 'در حال بررسی تاریخ‌های دوره‌ها…'));
        try {
            const result = await request(`/api/v1/buildings/${buildingSelect.value}/charge-periods/batch-preview`, { method: 'POST', body: key });
            if (ticket !== batchTicket || editingId || key !== JSON.stringify(batchData())) return false;
            target.replaceChildren(node('h4', '', 'دوره‌هایی که ذخیره خواهند شد'));
            const wrapper = node('div', 'period-preview-table'), table = node('table'), head = node('thead'), body = node('tbody'), header = node('tr');
            ['دوره', 'شروع', 'پایان', 'سررسید پرداخت'].forEach(text => { const cell = node('th', '', text); cell.scope = 'col'; header.append(cell); });
            head.append(header);
            for (const row of result.data) { const tr = node('tr'); [row.title, date(row.period_start), date(row.period_end), date(row.due_date)].forEach(text => tr.append(node('td', '', text))); body.append(tr); }
            table.append(head, body); wrapper.append(table); target.append(wrapper); batchPreviewKey = key;
            return true;
        } catch (error) {
            if (ticket === batchTicket) target.replaceChildren(node('p', 'ownership-alert ownership-alert--error', Object.values(error.errors || {}).flat().join('؛ ') || error.message || 'بررسی دوره‌ها انجام نشد.'));
            return false;
        }
    };
    const scheduleBatchPreview = () => {
        clearTimeout(batchTimer); batchTicket++; batchPreviewKey = '';
        if (!editingId && !$('editor').hidden) batchTimer = setTimeout(previewBatch, 300);
    };
    const syncMonths = () => {
        const chosen = months(), year = Number(value('year')), first = chosen[0], key = first ? `${year}/${first}` : '';
        $('months').querySelectorAll('button').forEach(button => {
            const month = Number(button.dataset.month), checked = selectedMonths.has(month);
            button.setAttribute('aria-pressed', String(checked));
            button.textContent = (checked ? '✓ ' : '') + monthNames[month - 1];
        });
        $('template-hint').textContent = first ? `تاریخ شروع و پایان را برای ${monthNames[first - 1]} ${number(year)} وارد کنید؛ الگو به سایر ماه‌های انتخاب‌شده منتقل می‌شود. پایان ماه و اسفند کبیسه خودکار تنظیم می‌شوند.` : 'حداقل یک ماه را انتخاب کنید.';
        if (key && key !== templateKey) {
            const calendar = window.BuildinoJalaliDatepicker;
            const convert = (y, m, d) => calendar.jalaliToServer(`${y}/${String(m).padStart(2, '0')}/${String(d).padStart(2, '0')}`, 'date');
            setDate('period_start', convert(year, first, 1));
            setDate('period_end', convert(year, first, 31) || convert(year, first, 30) || convert(year, first, 29));
            setDate('due_date', convert(first === 12 ? year + 1 : year, first === 12 ? 1 : first + 1, 5));
        }
        templateKey = key; scheduleBatchPreview(); sync();
    };
    monthNames.forEach((name, index) => {
        const button = node('button', 'period-month', name); button.type = 'button'; button.dataset.month = String(index + 1); button.setAttribute('aria-pressed', 'false');
        button.addEventListener('click', () => { if (busy) return; const month = index + 1; selectedMonths.has(month) ? selectedMonths.delete(month) : selectedMonths.add(month); dirty = true; syncMonths(); });
        $('months').append(button);
    });
    field('year').addEventListener('change', syncMonths);
    const openEditor = record => {
        if (busy || (record ? !building()?.canUpdate || record.status !== 'draft' : !building()?.canCreate)) return;
        ++detailTicket; loadingDetail = false; editingId = record?.id || null; returnView = record ? 'detail' : 'directory';
        clearTimeout(batchTimer); batchTicket++; batchPreviewKey = ''; templateKey = ''; selectedMonths.clear();
        $('batch-preview').replaceChildren(); $('batch').hidden = Boolean(record); $('batch-preview').hidden = Boolean(record); $('title-wrap').hidden = !record;
        form.reset(); window.BuildinoJalaliDatepicker?.enhance(form); clearFieldErrors(); message('', '');
        field('title').value = record?.title || '';
        for (const key of ['period_start', 'period_end', 'due_date']) setDate(key, record?.[key] || '');
        if (!record) field('year').value = String(Math.min(1410, Math.max(1404, Number(new Intl.DateTimeFormat('en-u-ca-persian', { year: 'numeric' }).format(new Date()).match(/\d+/)?.[0]) || 1404)));
        dirty = false; $('editor-title').textContent = record ? 'ویرایش دوره پیش‌نویس' : 'تعریف دوره جدید';
        refresh(field('year'));
        $('editor-context').textContent = building()?.title || ''; showView('editor'); if (!record) syncMonths(); sync(); (record ? field('title') : field('year')).focus();
    };
    const validForm = () => {
        clearFieldErrors();
        let first;
        if (!editingId && !selectedMonths.size) { message('error', 'حداقل یک ماه را برای ایجاد دوره انتخاب کنید.'); $('months').querySelector('button').focus(); return false; }
        for (const key of [...(editingId ? ['title'] : ['year']), 'period_start', 'period_end', 'due_date']) {
            const el = visibleField(key);
            if (!value(key) || !el.checkValidity()) { showFieldError(key, key === 'title' ? 'عنوان دوره را وارد کنید (حداکثر ۲۵۵ حرف).' : 'تاریخ معتبر را از تقویم انتخاب کنید.'); first ||= el; }
        }
        if (!first && value('period_end') < value('period_start')) { showFieldError('period_end', 'پایان دوره نباید قبل از شروع آن باشد.'); first = visibleField('period_end'); }
        if (!first && value('due_date') < value('period_end')) { showFieldError('due_date', 'سررسید پرداخت باید هم‌زمان با پایان دوره یا پس از آن باشد.'); first = visibleField('due_date'); }
        first?.focus(); return !first;
    };
    form.addEventListener('input', () => { dirty = true; scheduleBatchPreview(); });
    form.addEventListener('change', () => { dirty = true; scheduleBatchPreview(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !(editingId ? building()?.canUpdate && selected?.status === 'draft' : building()?.canCreate) || !validForm()) return;
        window.jalaliDatepicker?.hide();
        busy = true; sync(); message('', '');
        try {
            clearTimeout(batchTimer);
            const data = editingId ? Object.fromEntries(['title', 'period_start', 'period_end', 'due_date'].map(key => [key, value(key)])) : batchData();
            if (!editingId && batchPreviewKey !== JSON.stringify(data) && !await previewBatch()) return;
            const payload = await request(editingId ? `/api/v1/charge-periods/${editingId}` : `/api/v1/buildings/${buildingSelect.value}/charge-periods/batch`, {
                method: editingId ? 'PATCH' : 'POST', body: JSON.stringify(data),
            });
            dirty = false;
            if (editingId) { message('success', 'تغییرات دوره ذخیره شد.'); await openDetail(payload.data.id, true); }
            else { message('success', `${number(payload.data.length)} دوره به‌صورت یکجا ثبت شد؛ محاسبه و صدور هر دوره جداگانه انجام می‌شود.`); showView('directory'); await loadList(1); }
        } catch (error) { report(error, true); }
        finally { busy = false; sync(); }
    });
    const renderPreview = data => {
        const target = $('preview'); target.replaceChildren();
        const currency = { IRR: 'ریال', IRT: 'تومان' }[data.currency] || data.currency;
        const amount = value => `${number(value)} ${currency}`;
        const section = (title, headers, rows, empty) => {
            target.append(node('h5', '', title));
            if (!rows.length) { target.append(node('p', 'ownership-form-hint', empty)); return; }
            const wrapper = node('div', 'period-preview-table');
            const table = node('table'), head = node('thead'), body = node('tbody'), header = node('tr');
            for (const label of headers) { const cell = node('th', '', label); cell.scope = 'col'; header.append(cell); }
            head.append(header);
            for (const values of rows) { const row = node('tr'); for (const value of values) row.append(node('td', '', value ?? '—')); body.append(row); }
            table.append(head, body); wrapper.append(table); target.append(wrapper);
        };
        target.append(node('p', 'ownership-form-hint', `تعداد واحدهای فعال: ${number(data.unit_count)}. مبالغ زیر ورودی محاسبه‌اند؛ سهم نهایی هر واحد پس از محاسبه مشخص می‌شود.`));
        const payment = { paid: 'پرداخت‌شده', unpaid: 'پرداخت‌نشده' };
        section('قبض‌ها و هزینه‌های قابل محاسبه', ['عنوان / دسته', 'شماره قبض یا فاکتور', 'تاریخ', 'مبلغ', 'وضعیت پرداخت', 'فرمول تقسیم'], data.expenses.map(row => [row.title + (row.category ? ` / ${row.category}` : ''), row.invoice_number || '—', date(row.date), amount(row.amount), payment[row.payment_status] || 'مشخص نشده', row.formula || 'فرمول معتبر ندارد']), 'هزینه قطعی در بازه این دوره ثبت نشده است.');
        section('مبالغ ثابت تکرارشونده', ['فرمول', 'مبلغ هر واحد', 'جمع واحدهای فعال'], data.fixed_formulas.map(row => [row.title, amount(row.per_unit), amount(row.total)]), 'فرمول ثابت فعالی برای این ساختمان وجود ندارد.');
        target.append(node('p', 'ownership-form-hint', `جمع هزینه‌های دوره: ${amount(data.expense_total)} · جمع مبالغ ثابت: ${amount(data.fixed_total)} · مجموع ورودی: ${amount(data.expense_total + data.fixed_total + (data.scheduled_debt_total || 0))}`));
        section('اقساط بدهی / طلب واحد در این دوره', ['سند', 'شناسه واحد', 'شماره قسط', 'مبلغ'], (data.scheduled_debts || []).map(row => [row.number, number(row.unit_id), number(row.sequence), amount(row.amount)]), 'قسطی برای این دوره ثبت نشده است.');
        section('مانده صورتحساب‌های صادرشده واحدها؛ مستقل از هزینه‌های دوره', ['صورتحساب', 'شناسه واحد', 'بدهی پرداخت‌نشده', 'طلب باقی‌مانده'], (data.account_invoices || []).map(row => [row.number, number(row.unit_id), amount(row.outstanding), amount(row.credit)]), 'مانده بدهی یا بستانکاری صادرشده وجود ندارد.');
        target.append(node('p', 'ownership-form-hint', `مانده بدهی قبلی: ${amount(data.prior_debt_total || 0)} · طلب باقی‌مانده: ${amount(data.remaining_credit_total || 0)}. این مبالغ دوباره به ردیف‌های شارژ اضافه نمی‌شوند؛ پس از صدور، بستانکاری از صورتحساب‌های واحد کسر و جمع بدهی در پنل ساکن به‌روز می‌شود. پیش‌نویس‌ها تا زمان صدور اثر مالی ندارند.`));
        if (data.formulas_without_expenses?.length) target.append(node('p', 'ownership-form-hint', 'برای این فرمول‌های فعال، هزینه قطعی در دوره ثبت نشده است؛ احتمال فراموشی قبض را بررسی کنید: ' + data.formulas_without_expenses.join('، ')));
        const statuses = { draft: 'پیش‌نویس', approved: 'تأییدشده ولی ثبت قطعی نشده', cancelled: 'لغوشده' };
        section('هزینه‌های همین بازه که در محاسبه وارد نمی‌شوند', ['عنوان', 'تاریخ', 'مبلغ', 'علت'], data.excluded_expenses.map(row => [row.title, date(row.date), amount(row.amount), statuses[row.status] || row.status]), 'همه هزینه‌های ثبت‌شده در این بازه قطعی هستند، یا هزینه‌ای وجود ندارد.');
        section('صورتحساب‌های موجود این دوره؛ ورودی هزینه نیستند', ['شماره صورتحساب', 'شناسه واحد', 'وضعیت', 'مبلغ'], data.existing_invoices.map(row => [row.number, number(row.unit_id), ({ draft: 'پیش‌نویس', issued: 'صادرشده', partial: 'بخشی پرداخت‌شده', paid: 'تسویه‌شده', overdue: 'سررسید گذشته', cancelled: 'لغوشده', void: 'باطل‌شده' })[row.status] || row.status, amount(row.total)]), 'هنوز صورتحسابی برای این دوره ساخته نشده است؛ صدور پس از محاسبه انجام می‌شود.');
        for (const error of data.errors) target.append(node('p', 'ownership-alert ownership-alert--error', error));
        target.append(node('p', 'ownership-form-hint', 'پیش از تأیید، کامل بودن قبض‌ها و فرمول‌های ثابت را بررسی کنید. برای افزودن مورد فراموش‌شده، بازگردید و پس از ثبت آن دوباره محاسبه شارژ را بزنید.'));
    };
    const confirmAction = async kind => {
        if (busy || loadingDetail || (kind === 'calculate' ? !canCalculate() : !canIssue())) return;
        action = kind; message('', ''); $('confirm').hidden = false; $('detail-actions').hidden = true;
        review = null; $('preview').replaceChildren(); $('preview').hidden = kind !== 'calculate';
        $('confirm-title').textContent = kind === 'issue' ? 'صورتحساب‌های این دوره صادر شوند؟' : selected.status === 'calculated' ? 'محاسبه قبلی جایگزین شود؟' : 'شارژ این دوره محاسبه شود؟';
        $('confirm-copy').textContent = `دوره «${selected.title}» · ${date(selected.period_start)} تا ${date(selected.period_end)}. ` + (kind === 'issue' ? 'این اقدام صورتحساب واحدها را ایجاد می‌کند و دوره دیگر قابل ویرایش نخواهد بود.' : 'فرمول‌های فعال و هزینه‌های ثبت‌شده ساختمان مبنای محاسبه‌اند. این اقدام به‌تنهایی صورتحساب صادر نمی‌کند.');
        sync(); $('confirm-title').focus();
        if (kind === 'calculate') {
            busy = true; sync(); $('preview').textContent = 'در حال دریافت اقلام دوره…';
            try {
                const payload = await request(`/api/v1/charge-periods/${selected.id}/preview`);
                review = payload.data; renderPreview(review);
            } catch (error) { $('preview').textContent = 'فهرست اقلام دریافت نشد؛ بازگردید و دوباره تلاش کنید.'; report(error); }
            finally { busy = false; sync(); }
        }
    };
    $('action-submit').addEventListener('click', async () => {
        if (busy || !action || (action === 'calculate' ? !canCalculate() : !canIssue())) return;
        if (action === 'calculate' && (!review || review.errors.length)) return;
        const kind = action, id = selected.id; busy = true; sync();
        try {
            const payload = await request(`/api/v1/charge-periods/${id}/${kind}`, { method: 'POST', ...(kind === 'calculate' ? { body: JSON.stringify({ review_token: review.review_token }) } : {}) });
            selected = payload.data; renderDetail(); message('success', kind === 'issue' ? 'عملیات صدور دوره انجام شد؛ تعداد صورتحساب‌های ثبت‌شده در بالا نمایش داده می‌شود.' : 'محاسبه شارژ دوره انجام شد. نتیجه را بررسی و در صورت آماده‌بودن، صورتحساب‌ها را صادر کنید.');
        } catch (error) { report(error); await openDetail(id, true); }
        finally { busy = false; sync(); }
    });
    $('action-cancel').addEventListener('click', () => { if (!busy) { const previous = action; action = null; $('confirm').hidden = true; $('detail-actions').hidden = false; $(previous === 'issue' ? 'issue' : 'calculate').focus(); } });
    $('calculate').addEventListener('click', () => confirmAction('calculate'));
    $('issue').addEventListener('click', () => confirmAction('issue'));
    $('edit').addEventListener('click', () => { if (selected) openEditor(selected); });
    $('new').addEventListener('click', () => openEditor(null));
    $('cancel').addEventListener('click', () => {
        if (busy || dirty && !window.confirm('تغییرات ذخیره‌نشده کنار گذاشته شوند؟')) return;
        dirty = false; message('', ''); showView(returnView); if (returnView === 'directory') loadList();
    });
    $('close').addEventListener('click', () => { if (!busy) { ++detailTicket; loadingDetail = false; message('', ''); showView('directory'); loadList(); } });
    $('detail-retry').addEventListener('click', () => { if (!busy && detailId) openDetail(detailId); });
    $('detail-reload').addEventListener('click', () => { if (!busy && detailId) openDetail(detailId); });
    $('reload').addEventListener('click', () => { if (!busy) { message('', ''); loadList(); } });
    $('prev').addEventListener('click', () => { if (!busy && !loadingList && page > 1) loadList(page - 1); });
    $('next').addEventListener('click', () => { if (!busy && !loadingList && page < lastPage) loadList(page + 1); });
    $('search').addEventListener('input', () => { if (!loadingList) renderList(); });
    $('filter').addEventListener('change', () => { if (!loadingList) renderList(); });
    $('change-building').addEventListener('click', () => { if (!busy) { ++listTicket; loadingList = false; message('', ''); showView('location'); sync(); } });
    $('resume').addEventListener('click', () => { if (!busy && building()) { showView('directory'); loadList(); } });
    buildingSelect.addEventListener('change', () => {
        if (busy) return;
        clearTimeout(batchTimer); batchTicket++; batchPreviewKey = '';
        ++listTicket; ++detailTicket; selected = null; records = []; loadingDetail = false; loadingList = false; page = 1; dirty = false;
        $('search').value = ''; $('filter').value = ''; refresh($('filter')); message('', '');
        $('building-label').textContent = building()?.title || ''; showView(building() ? 'directory' : 'location'); sync();
        if (building()) loadList(1);
    });
    window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
    const initial = String(config.initialBuildingId || '');
    if (buildings.has(initial)) buildingSelect.value = initial;
    else if (buildingSelect.options.length === 2) buildingSelect.selectedIndex = 1;
    if (buildingSelect.value) { refresh(buildingSelect); buildingSelect.dispatchEvent(new Event('change')); }
    else sync();
})();
