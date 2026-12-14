(() => {
    'use strict';
    const root = document.querySelector('[data-building-setup]');
    if (!root) return;
    const config = window.BuildinoBuildingSetupConfig;
    const engine = window.BuildinoBuildingSetupEngine;
    const form = root.querySelector('[data-setup-form]');
    const query = (selector) => root.querySelector(selector);
    const key = `buildino.building-setup.${config.actorId}.${config.initialBuildingId || 'all'}.${config.initialComplexId || 'all'}${config.startNew ? '.new' : ''}`;
    const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
    const fa = (number) => Number(number).toLocaleString('fa-IR');
    const digits = (value) => String(value).replace(/[۰-۹٠-٩]/g, (digit) => String('۰۱۲۳۴۵۶۷۸۹'.includes(digit) ? '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit) : '٠١٢٣٤٥٦٧٨٩'.indexOf(digit)));
    const newBlock = (title = 'طبقات') => ({ title, startFloor: 1, unitsPerFloor: 2, defaultArea: '', defaultBedrooms: '', usage: 'residential', floors: [] });
    const freshDraft = () => {
        const chosen = config.buildings.find((building) => Number(building.id) === Number(config.initialBuildingId)) || (config.buildings.length === 1 ? config.buildings[0] : null);
        const block = newBlock(); engine.resizeFloors(block, 3);
        const complex = config.complexes.find((item) => Number(item.id) === Number(config.initialComplexId));
        return { token: crypto.randomUUID(), mode: config.startNew || complex && !config.initialBuildingId ? 'new' : config.buildings.length ? 'existing' : 'new', buildingId: chosen?.id || '', title: '', complexMode: complex || (!config.canCreateComplex && !config.canAddStandalone) ? 'existing' : 'standalone', complexId: complex?.id || (config.complexes.length === 1 ? config.complexes[0].id : ''), complexTitle: '', provinceId: '', cityId: '', province: '', city: '', address: '', postalCode: '', parkingCount: 0, storageCount: 0, blocks: [block], started: false, loadedBuildingId: null };
    };
    let draft = freshDraft();
    let step = 0;
    let furthest = 0;
    let busy = false;
    let completed = false;
    let ratePauseUntil = 0;
    let restored = false;
    try {
        const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (saved?.version === 3 && Array.isArray(saved.draft?.blocks) && saved.draft.blocks.length <= 20 && saved.draft.blocks.every((block) => Array.isArray(block.floors) && block.floors.length <= 100 && block.floors.every((floor) => Array.isArray(floor.units) && floor.units.length <= 2000))) {
            draft = saved.draft;
            if (!draft.started) {
                for (const block of draft.blocks) {
                    block.unitsPerFloor = Math.max(1, Math.min(100, Number(block.unitsPerFloor) || 1));
                    for (const floor of block.floors) {
                        if (!floor.existing && !floor.units.length) engine.resizeUnits(block, floor, 1);
                    }
                }
            }
            step = draft.started ? 2 : Math.max(0, Math.min(2, Number(saved.step) || 0)); furthest = step; restored = true;
        }
    } catch { /* A broken or unavailable browser draft does not block setup. */ }
    const persist = () => { try { sessionStorage.setItem(key, JSON.stringify({ version: 3, draft, step })); } catch {} };
    const clearError = () => { query('[data-setup-error]').hidden = true; };
    const errorMessage = (message, field) => {
        const error = query('[data-setup-error]'); error.textContent = message; error.hidden = false;
        const input = field && form.elements.namedItem(field);
        if (input instanceof HTMLElement) { input.setAttribute('aria-invalid', 'true'); (input.parentElement.querySelector('.select2-selection') || input).focus(); }
        else error.scrollIntoView({ block: 'center', behavior: 'smooth' });
    };
    const pauseIfNeeded = async () => {
        while (Date.now() < ratePauseUntil) {
            const message = `ادامه کار تا ${fa(Math.ceil((ratePauseUntil - Date.now()) / 1000))} ثانیه دیگر…`;
            query('[data-setup-saving-label]').textContent = message;
            query('[data-setup-step-status]').textContent = message;
            await new Promise((resolve) => window.setTimeout(resolve, 1000));
        }
    };
    const api = async (path, options = {}) => {
        const standalone = path === 'setup-standalone';
        const batch = /^setup-units\/(\d+)$/.exec(path);
        const url = batch ? new URL(config.completeUrl + '/floors/' + batch[1] + '/units', location.origin)
            : standalone ? new URL(config.completeUrl + '/standalone', location.origin) : new URL(path, config.apiBase + '/');
        const base = new URL(`${config.apiBase}/`);
        if (url.origin !== window.location.origin || (!batch && !standalone && !url.pathname.startsWith(base.pathname))) throw new Error('مسیر دریافت اطلاعات معتبر نیست.');
        await pauseIfNeeded();
        let response;
        try { response = await fetch(url, { credentials: 'same-origin', ...options, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrfToken } }); }
        catch { throw new Error('ارتباط برقرار نشد. اطلاعات ثبت‌شده حفظ شده‌اند؛ دوباره ادامه دهید.'); }
        const remaining = response.headers.get('x-ratelimit-remaining');
        if (remaining !== null && Number(remaining) <= 2) ratePauseUntil = Date.now() + 62000;
        let payload;
        try { payload = response.headers.get('content-type')?.includes('application/json') ? await response.json() : null; }
        catch { throw new Error('پاسخ ثبت کامل دریافت نشد. با «ادامه ثبت»، وضعیت ذخیره‌شده بررسی می‌شود.'); }
        if (!response.ok) {
            const error = new Error(response.status === 401 || response.status === 419 ? 'نشست شما پایان یافته است. دوباره وارد شوید و این راه‌اندازی را ادامه دهید.'
                : response.status === 403 ? 'مجوز انجام این کار را برای ساختمان انتخاب‌شده ندارید.'
                : response.status === 429 ? 'کمی صبر کنید و سپس «ادامه ثبت» را بزنید.'
                : Object.values(payload?.errors || {}).flat().join('؛ ') || payload?.message || 'ثبت کامل نشد؛ دوباره ادامه دهید.');
            error.status = response.status;
            if (response.status === 429) ratePauseUntil = Date.now() + (Number(response.headers.get('retry-after')) || 60) * 1000;
            throw error;
        }
        return payload;
    };
    const syncLocations = (reset = false) => {
        const province = config.locations.find((item) => item.id === String(draft.provinceId));
        if (reset) draft.cityId = '';
        const cityInput = form.elements.namedItem('cityId');
        cityInput.replaceChildren(new Option(province ? 'انتخاب شهر' : 'ابتدا استان را انتخاب کنید', ''));
        for (const city of province?.cities || []) cityInput.add(new Option(city.label, city.id));
        cityInput.value = String(draft.cityId || '');
        const city = province?.cities.find((item) => item.id === String(draft.cityId));
        draft.province = province?.name || ''; draft.city = city?.name || '';
        cityInput.disabled = !province || draft.started;
        window.BuildinoSelect2?.refresh(cityInput);
    };
    const syncBasics = () => {
        const existing = draft.mode === 'existing';
        const building = config.buildings.find((item) => String(item.id) === String(draft.buildingId));
        draft.structureType = existing ? building?.structureType || null : draft.complexMode === 'standalone' ? 'standalone' : 'complex_block';
        draft.updateExisting = existing && Boolean(building?.canUpdate);
        if (existing && building && String(draft.detailsBuildingId) !== String(building.id)) {
            Object.assign(draft, { existingTitle: building.title, existingAddress: building.address || '', existingPostalCode: building.postalCode || '', existingParkingCount: building.parkingCount || 0, existingStorageCount: building.storageCount || 0, detailsBuildingId: building.id });
            draft.existingOriginal = { title: building.title, address: building.address || null, postal_code: building.postalCode || null, parking_count: building.parkingCount || 0, storage_count: building.storageCount || 0 };
        }
        const label = draft.structureType === 'complex_block' ? 'بلوک' : 'ساختمان';
        query('[data-setup-new-title-label]').textContent = `نام ${label}`;
        query('[data-setup-existing-title-label]').textContent = `نام ${label}`;
        query('[data-setup-context]').textContent = building?.structureType === 'complex_block' ? `${building.complexTitle} ← ${building.title} ← طبقات ← واحدها${building.complexType === 'unlinked' ? '؛ اتصال به مجتمع هنوز تأیید نشده است.' : ''}` : building?.structureType === 'standalone' ? `${building.title} ← طبقات ← واحدها` : 'ساختار قبلی حفظ می‌شود؛ فقط طبقات و واحدهای تازه اضافه می‌شوند.';
        query('[data-setup-existing-details]').hidden = !draft.updateExisting;
        for (const input of query('[data-setup-existing-details]').querySelectorAll('[data-setup-field]')) {
            input.disabled = !draft.updateExisting || draft.started;
            input.value = draft[input.dataset.setupField] ?? '';
        }
        query('[data-setup-add-block]').hidden = Boolean(draft.structureType);
        query('[data-setup-existing]').hidden = !existing;
        query('[data-setup-new]').hidden = existing;
        query('[data-setup-complex-name]').hidden = draft.complexMode !== 'new';
        query('[data-setup-complex-existing]').hidden = draft.complexMode !== 'existing';
        query('[data-setup-location]').hidden = draft.complexMode === 'existing';
    };
    const counter = (attribute, value, minimum, label) => `<div class="setup-counter">
        <button type="button" data-count-step="-1" ${value <= minimum || draft.started ? 'disabled' : ''} aria-label="کاهش ${esc(label)}">−</button>
        <input type="number" ${attribute} value="${Number(value)}" ${draft.started ? 'disabled' : ''} min="${minimum}" max="100" step="1" aria-label="${esc(label)}">
        <button type="button" data-count-step="1" ${value >= 100 || draft.started ? 'disabled' : ''} aria-label="افزایش ${esc(label)}">+</button>
    </div>`;
    const floorCounter = floor => counter('data-floor-count', floor.units.length,
        Math.max(1, floor.units.filter(unit => unit.existing).length), 'تعداد واحدهای ' + floor.title);
    const renderBlocks = () => {
        const host = query('[data-setup-blocks]'); window.BuildinoSelect2?.destroy(host);
        host.innerHTML = draft.blocks.map((block, index) => `<article class="setup-block" data-block="${index}">
            <div class="setup-block__header"><h4>${esc(block.title)}${block.existing ? '<span class="setup-badge">ثبت‌شده</span>' : ''}</h4>${!block.existing && draft.blocks.length > 1 ? '<button type="button" class="setup-button setup-button--danger" data-block-remove>حذف از پیش‌نویس</button>' : ''}</div>
            <p class="setup-block__preview">${fa(block.floors.length)} طبقه · ${fa(block.floors.reduce((sum, floor) => sum + floor.units.length, 0))} واحد</p>
            <div class="setup-fields setup-count-fields">
                <div class="setup-field"><span>تعداد طبقات</span>${counter('data-block-field="floorCount"', block.floors.length || 1, Math.max(1, block.floors.filter((floor) => floor.existing).length), 'تعداد طبقات')}</div>
                <div class="setup-field"><span>تعداد واحد در هر طبقه</span>${counter('data-block-field="unitsPerFloor"', block.unitsPerFloor, 1, 'واحدهای هر طبقه')}</div>
            </div>
            <details class="setup-block__more" data-block-options ${block.optionsOpen ? 'open' : ''}>
                <summary>تنظیمات بیشتر <small>کاربری و مشخصات واحدها</small></summary>
                <div class="setup-fields setup-default-fields">
                    ${block.existing || draft.structureType ? '' : `<label class="setup-field setup-wide"><span>نام بلوک</span><input type="text" data-block-field="title" value="${esc(block.title)}" maxlength="255"></label>`}
                    <label class="setup-field"><span>کاربری واحدهای جدید</span><select data-block-field="usage" data-required="1">${Object.entries({ residential: 'مسکونی', commercial: 'تجاری', office: 'اداری', other: 'سایر' }).map(([value,label]) => `<option value="${value}" ${block.usage === value ? 'selected' : ''}>${label}</option>`).join('')}</select></label>
                    <label class="setup-field"><span>متراژ معمول واحدها <small>اختیاری</small></span><input type="number" data-block-field="defaultArea" value="${esc(block.defaultArea)}" min="0" step="0.01" placeholder="مثلاً ۱۰۰ مترمربع"></label>
                    <label class="setup-field"><span>تعداد اتاق معمول <small>اختیاری</small></span><input type="number" data-block-field="defaultBedrooms" value="${esc(block.defaultBedrooms)}" min="0" max="50" step="1"></label>
                </div>
            </details>
            <p class="setup-note">${block.existing ? 'طبقات و واحدهای ثبت‌شده محفوظ‌اند. در گام بعد می‌توانید واحدهای تازه را اصلاح کنید.' : 'برای تغییر تعداد واحدهای یک طبقه خاص، در گام بعد همان طبقه را باز کنید.'}</p>
        </article>`).join('');
        const totals = engine.totals(draft.blocks);
        query('[data-setup-structure-summary]').textContent = `پیش‌نمایش: ${draft.structureType ? '' : `${fa(totals.blocks)} بخش، `}${fa(totals.floors)} طبقه و ${fa(totals.units)} واحد`;
        window.BuildinoSelect2?.enhance(host);
    };
    const renderTotals = () => {
        const count = engine.totals(draft.blocks);
        query('[data-setup-totals]').innerHTML = `${draft.structureType ? '' : `<span>${fa(count.blocks)} بخش</span>`}<span>${fa(count.floors)} طبقه</span><span>${fa(count.units)} واحد</span>`;
    };
    const unitPeople = unit => ['owner', 'resident'].map(kind => {
        const phone = engine.normalizeMobile(unit[`${kind}_mobile`]), samePerson = kind === 'resident' && phone && phone === engine.normalizeMobile(unit.owner_mobile);
        const label = kind === 'owner' ? 'مالک' : 'ساکن';
        return `<section class="setup-unit-person" data-person-details="${kind}" ${!phone ? 'hidden' : ''}><h6>مشخصات ${label}</h6>
            <p class="setup-person-owner-note" ${!samePerson ? 'hidden' : ''}>مالک، ساکن همین واحد است.</p>
            <div class="setup-unit-person__names" ${samePerson ? 'hidden' : ''}>${[['first_name', 'نام'], ['last_name', 'نام خانوادگی']].map(([key, title]) => `<label class="setup-field"><span>${title} ${label} <span class="setup-required" aria-hidden="true">*</span></span><input type="text" aria-required="true" data-unit-field="${kind}_${key}" value="${esc(unit[`${kind}_${key}`] || '')}" maxlength="100" autocomplete="off"></label>`).join('')}</div>
            ${kind === 'resident' ? `<label class="setup-field"><span>تعداد ساکنان واحد <span class="setup-required" aria-hidden="true">*</span></span><input type="number" aria-required="true" data-unit-field="resident_count" value="${esc(unit.resident_count || '')}" min="1" max="1000" step="1"></label>` : ''}</section>`;
    }).join('');
    const mountFloor = details => {
        const host = details.querySelector('[data-floor-cards]');
        if (host.childElementCount) return;
        const blockIndex = Number(details.closest('[data-block]').dataset.block);
        const floorIndex = Number(details.dataset.floor);
        const floor = draft.blocks[blockIndex].floors[floorIndex];
        const selected = config.buildings.find(item => String(item.id) === String(draft.buildingId));
        const canOwner = draft.mode === 'existing' ? selected?.canSetupOwners : config.canSetupOwners;
        const canResident = draft.mode === 'existing' ? selected?.canSetupResidents : config.canSetupResidents;
        host.innerHTML = `<div class="setup-unit-grid${floor.units.length > 4 ? ' setup-unit-grid--list' : ''}" style="--setup-unit-columns:${Math.max(1, Math.min(4, floor.units.length))}">${floor.units.map((unit, unitIndex) => `<article class="setup-unit-card" data-unit="${unitIndex}" aria-labelledby="setup-unit-${blockIndex}-${floorIndex}-${unitIndex}">
                        <header class="setup-unit-card__header"><h5 id="setup-unit-${blockIndex}-${floorIndex}-${unitIndex}" class="setup-unit-card__title">واحد ${esc(unit.unit_number)}</h5><span class="setup-badge" data-status="${unit.existing ? 'saved' : 'draft'}">${unit.existing ? 'ثبت‌شده' : 'جدید'}</span></header>
                        <div class="setup-unit-card__fields">
                            <label class="setup-field"><span>شماره واحد</span><input type="text" data-unit-field="unit_number" value="${esc(unit.unit_number)}" maxlength="100" ${unit.existing ? 'readonly' : ''}></label>
                            <label class="setup-field"><span>متراژ <small>مترمربع</small></span><input type="number" data-unit-field="area" value="${esc(unit.area)}" min="0" step="0.01" ${unit.existing ? 'readonly' : ''}></label>
                            <label class="setup-field"><span>اتاق</span><input type="number" data-unit-field="bedrooms" value="${esc(unit.bedrooms)}" min="0" max="50" step="1" ${unit.existing ? 'readonly' : ''}></label>
                            ${[['owner', 'شماره موبایل مالک', canOwner], ['resident', 'شماره موبایل ساکن', canResident]].filter(([, , allowed]) => allowed).map(([kind, label]) => `<label class="setup-field setup-field--contact"><span>${label} <small>اختیاری</small></span><input type="tel" data-unit-field="${kind}_mobile" value="${esc(unit[`${kind}_mobile`] || '')}" maxlength="20" dir="ltr" inputmode="tel" placeholder="09xxxxxxxxx" autocomplete="off"></label>`).join('')}
                        </div>
                        ${(canOwner || canResident) ? `<div class="setup-unit-people">${unit.existing ? '<p class="setup-note">برای افزودن افراد، شماره وارد کنید؛ ارتباط‌های قبلی واحد حفظ می‌شوند.</p>' : ''}${unitPeople(unit)}</div>` : ''}
                    </article>`).join('')}</div>${!floor.units.length ? '<p class="setup-note">این طبقه واحدی ندارد. با دکمه + واحد اضافه کنید.</p>' : ''}`;
    };
    const renderUnits = (keepOpen = false) => {
        const open = new Set([...root.querySelectorAll('[data-setup-units] details[open]')]
            .map(el => el.closest('[data-block]').dataset.block + ':' + el.dataset.floor));
        renderTotals();
        query('[data-setup-units]').innerHTML = draft.blocks.map((block, blockIndex) => `<div class="setup-unit-group" data-block="${blockIndex}">
            ${draft.structureType ? '' : `<h4>${esc(block.title)}</h4>`}${block.floors.map((floor, floorIndex) => `<details class="setup-floor" data-floor="${floorIndex}" ${(keepOpen ? open.has(blockIndex + ':' + floorIndex) : floorIndex === 0) ? 'open' : ''}>
                <summary><span class="setup-floor__title">${esc(floor.title)}</span><span class="setup-badge">${fa(floor.units.length)} واحد</span>${floor.existing ? '<span class="setup-badge">ثبت‌شده</span>' : ''}</summary>
                <div class="setup-floor__content">
                    <div class="setup-floor__header"><div class="setup-field"><span>تعداد واحدهای این طبقه</span>${floorCounter(floor)}</div></div>
                    <div data-floor-cards></div>
                </div>
            </details>`).join('')}
        </div>`).join('');
        root.querySelectorAll('[data-setup-units] details[open]').forEach(mountFloor);
    };
    const renderReview = () => {
        const count = engine.totals(draft.blocks);
        const building = config.buildings.find((item) => Number(item.id) === Number(draft.buildingId));
        const title = draft.mode === 'existing' ? draft.existingTitle || building?.title || 'مورد انتخاب‌شده' : draft.title;
        const context = draft.mode === 'existing'
            ? building?.structureType === 'standalone' ? 'ساختمان مستقل' : building?.complexTitle || ''
            : draft.complexMode === 'existing' ? config.complexes.find((item) => Number(item.id) === Number(draft.complexId))?.title || ''
            : draft.complexMode === 'standalone' ? 'ساختمان مستقل' : draft.complexTitle;
        const existing = draft.blocks.reduce((sum, block) => sum + block.floors.reduce((total, floor) => total + floor.units.filter((unit) => unit.existing).length, 0), 0);
        query('[data-setup-review]').innerHTML = `<div class="setup-review"><div class="setup-review__building"><h4>${esc(title)}</h4><p>${esc(context)}</p><p>${esc(draft.mode === 'existing' ? draft.existingAddress || building?.address || '' : [draft.province, draft.city, draft.address].filter(Boolean).join('، '))}</p></div>${draft.blocks.map((block) => `<div class="setup-review__row"><strong>${esc(block.title)}</strong><span>${fa(block.floors.length)} طبقه · ${fa(block.floors.reduce((sum, floor) => sum + floor.units.length, 0))} واحد</span></div>`).join('')}<div class="setup-review__row"><strong>جمع کل</strong><span>${fa(count.units)} واحد، شامل ${fa(existing)} واحد ثبت‌شده و ${fa(count.units - existing)} واحد جدید</span></div><p class="setup-note">ساختار هر بخش پس از ثبت حفظ می‌شود. اگر ارتباط قطع شد، از همین صفحه ادامه دهید.</p></div>`;
    };
    const updateNavigation = () => {
        const links = [...root.querySelectorAll('[data-setup-step-link]')];
        links.forEach((button, index) => { button.disabled = busy || draft.started || index > furthest; button.classList.toggle('is-complete', index < step); if (index === step) button.setAttribute('aria-current', 'step'); else button.removeAttribute('aria-current'); });
        query('[data-setup-previous]').hidden = step === 0 || draft.started;
        query('[data-setup-previous]').disabled = busy;
        query('[data-setup-next]').disabled = busy;
        query('[data-setup-next]').textContent = ['ادامه به طبقات', 'مشاهده واحدها', draft.started ? 'ادامه ثبت' : 'ثبت و راه‌اندازی'][step];
        query('[data-setup-step-status]').textContent = `گام ${fa(step + 1)} از ۳`;
        query('[data-setup-reset]').disabled = busy;
        form.querySelectorAll('[data-unit-field]').forEach(input => {
            input.disabled = busy;
            if (draft.started && !/^(?:owner_|resident_)/.test(input.dataset.unitField)) input.readOnly = true;
        });
    };
    const showStep = (index, focus = true) => {
        step = index; furthest = Math.max(furthest, index);
        root.querySelectorAll('[data-setup-step]').forEach((panel) => { panel.hidden = Number(panel.dataset.setupStep) !== step; });
        if (step === 1) renderBlocks();
        if (step === 2) { renderUnits(); renderReview(); }
        updateNavigation(); persist();
        if (focus) { query(`[data-setup-step="${step}"] h3`).focus({ preventScroll: true }); query('.setup-steps').scrollIntoView({ block: 'start', behavior: 'smooth' }); }
    };
    const checkThrough = (last) => {
        const error = engine.validate(draft).find((item) => item.step <= last);
        if (error) { showStep(error.step); errorMessage(error.message, error.field); return false; }
        return true;
    };
    const loadExisting = async () => {
        if (draft.mode !== 'existing' || String(draft.loadedBuildingId) === String(draft.buildingId)) return;
        if (!config.buildings.some((building) => String(building.id) === String(draft.buildingId))) throw new Error('ساختمان را از فهرست ساختمان‌های خودتان انتخاب کنید.');
        const blocks = await engine.readStructure(api, draft.buildingId);
        for (const block of blocks) if (!block.floors.length) engine.resizeFloors(block, 3);
        draft.blocks = blocks.length ? blocks : [newBlock()];
        if (!blocks.length) engine.resizeFloors(draft.blocks[0], 3);
        draft.loadedBuildingId = draft.buildingId;
    };
    const showCompleted = (result, focus = true) => {
        completed = true;
        clearError();
        form.hidden = true; query('.setup-steps').hidden = true; query('[data-setup-resume]').hidden = true;
        const success = query('[data-setup-success]'); success.hidden = false;
        query('[data-setup-success-summary]').textContent = `${fa(result.floors)} طبقه و ${fa(result.units)} واحد آماده است.`;
        const canAddSibling = config.complexes.some((item) => Number(item.id) === Number(result.complexId));
        query('[data-setup-another]').hidden = !config.canCreateBuilding;
        query('[data-setup-another]').textContent = canAddSibling ? 'افزودن بلوک دیگر به همین مجتمع' : 'راه‌اندازی مجموعه دیگر';
        query('[data-setup-another]').dataset.complexId = canAddSibling ? result.complexId : '';
        for (const [selector, base, allowed] of [
            ['[data-setup-ownership]', config.ownershipUrl, result.canManageOwnership ?? config.canManageOwnership],
            ['[data-setup-invite]', config.invitationsUrl, result.canInvite ?? config.canInvite],
        ]) {
            const link = query(selector); link.hidden = !allowed || !result.firstUnitId;
            if (!link.hidden) { const url = new URL(base, location.origin); url.searchParams.set('unit_id', result.firstUnitId); url.searchParams.set('building_id', result.buildingId); link.href = url.pathname + url.search; }
        }
        query('[data-setup-unit-link]').href = `${config.unitsUrl}?building_id=${result.buildingId}`;
        const url = new URL(location.href); url.searchParams.set('building_id', result.buildingId); url.searchParams.delete('complex_id'); url.searchParams.delete('new');
        history.replaceState(null, '', url);
        try { sessionStorage.removeItem(key); } catch {}
        query('.setup-intro .eyebrow').textContent = 'راه‌اندازی تکمیل شده';
        query('.setup-intro h2').textContent = 'ساختار مجموعه آماده است';
        query('.setup-intro p').textContent = 'برای ادامه مدیریت واحدها، از گزینه‌های زیر استفاده کنید.';
        if (focus) success.querySelector('h3').focus();
    };
    const submitSetup = async () => {
        if (!checkThrough(2)) return;
        draft.started = true; persist(); busy = true; updateNavigation();
        query('[data-setup-saving]').hidden = false;
        form.setAttribute('aria-busy', 'true');
        query('[data-setup-saving-label]').textContent = 'در حال بررسی و ثبت ساختار…';
        try {
            const result = await engine.execute({ ...draft, batchUnits: true, useStandalone: config.canAddStandalone && !config.canCreateComplex }, api, ({ done, total, label }) => {
                query('[data-setup-progress]').value = Math.round(done / Math.max(total, 1) * 100);
                query('[data-setup-saving-label]').textContent = `در حال ثبت: ${label}`;
                query('[data-setup-saving-count]').textContent = `${fa(done)} از ${fa(total)} بخش بررسی و ثبت شد`;
            });
            const completion = await fetch(`${config.completeUrl}/${result.buildingId}/complete`, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrfToken }, body: JSON.stringify({ people: result.people || [] }) });
            const details = await completion.json().catch(() => null);
            if (!completion.ok || details?.completed !== true) {
                throw new Error(Object.values(details?.errors || {}).flat().join('؛ ') || (completion.status === 403 ? 'برای ساخت حساب یا ثبت ارتباط افراد در این ساختمان دسترسی کافی ندارید.' : completion.status === 401 || completion.redirected ? 'نشست شما پایان یافته است؛ دوباره وارد شوید و ثبت را ادامه دهید.' : 'ساختار ذخیره شد اما تأیید نهایی کامل نشد. دوباره «ادامه ثبت» را بزنید.'));
            }
            showCompleted(result);
        } catch (error) {
            renderUnits();
            query('[data-setup-saving-label]').textContent = 'ثبت متوقف شد؛ بخش‌های ثبت‌شده محفوظ‌اند.';
            errorMessage(error.message);
        } finally { busy = false; form.removeAttribute('aria-busy'); updateNavigation(); }
    };
    form.addEventListener('submit', async (event) => {
        event.preventDefault(); if (busy || completed) return; clearError();
        if (step === 2) { await submitSetup(); return; }
        if (!checkThrough(step)) return;
        if (step === 0) {
            busy = true; updateNavigation(); query('[data-setup-next]').textContent = 'در حال آماده‌سازی…'; form.setAttribute('aria-busy', 'true');
            try { await loadExisting(); } catch (error) { errorMessage(error.message); return; } finally { busy = false; form.removeAttribute('aria-busy'); updateNavigation(); }
        }
        showStep(step + 1);
    });
    const fieldChanged = (event) => {
        const input = event.target;
        if (draft.started || !input.matches('[data-setup-field]')) return;
        const field = input.dataset.setupField;
        if (input.type === 'radio' && !input.checked) return;
        draft[field] = input.value;
        input.removeAttribute('aria-invalid'); clearError();
        if (field === 'mode' || field === 'buildingId') { draft.loadedBuildingId = null; furthest = 0; if (field === 'mode' && draft.mode === 'new') { draft.blocks = [newBlock()]; engine.resizeFloors(draft.blocks[0], 3); } }
        if (['mode', 'buildingId', 'complexMode', 'complexId'].includes(field)) syncBasics();
        if (field === 'provinceId') syncLocations(true);
        if (field === 'cityId') syncLocations();
        persist(); updateNavigation();
    };
    form.addEventListener('input', fieldChanged);
    form.addEventListener('change', fieldChanged);
    form.addEventListener('input', (event) => {
        if (busy || !event.target.matches('[data-unit-field]')) return;
        const personField = /^(?:owner_|resident_)/.test(event.target.dataset.unitField);
        if (draft.started && !personField) return;
        const floor = draft.blocks[Number(event.target.closest('[data-block]').dataset.block)].floors[Number(event.target.closest('[data-floor]').dataset.floor)];
        const unit = floor.units[Number(event.target.closest('[data-unit]').dataset.unit)];
        if (!unit.existing || personField) {
            const field =
                event.target.dataset.unitField;

            unit[field] =
                field === 'unit_number'
                    ? digits(event.target.value)
                    : event.target.value;

            if (field === 'unit_number') {
                unit.auto_numbered = false;
                event.target.closest('[data-unit]').querySelector('.setup-unit-card__title').textContent = `واحد ${unit[field]}`;
            }
            if (field.endsWith('_mobile')) {
                const card = event.target.closest('[data-unit]');
                for (const kind of ['owner', 'resident']) {
                    const phone = engine.normalizeMobile(unit[`${kind}_mobile`]), panel = card.querySelector(`[data-person-details="${kind}"]`);
                    if (!panel) continue;
                    panel.hidden = !phone;
                    const samePerson = kind === 'resident' && phone && phone === engine.normalizeMobile(unit.owner_mobile);
                    panel.querySelector('.setup-unit-person__names').hidden = Boolean(samePerson);
                    panel.querySelector('.setup-person-owner-note').hidden = !samePerson;
                }
            }
        }
        clearError(); persist();
    });
    form.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.matches('.setup-counter input')) {
            event.preventDefault();
            event.target.blur();
        }
    });
    form.addEventListener('change', (event) => {
        const input = event.target;
        if (draft.started || !input.matches('[data-block-field], [data-floor-count]')) return;
        const blockIndex = Number(input.closest('[data-block]').dataset.block);
        const block = draft.blocks[blockIndex];
        const previousBlock = JSON.stringify(block);
        const count = digits(input.value).trim();
        if (input.closest('.setup-counter') && (!/^\d+$/.test(count) || Number(count) < 1 || Number(count) > 100)) {
            input.value = input.defaultValue;
            errorMessage('تعداد را به صورت عدد صحیح بین ۱ و ۱۰۰ وارد کنید.');
            return;
        }
        if (input.hasAttribute('data-floor-count')) {
            engine.resizeUnits(block, block.floors[Number(input.closest('[data-floor]').dataset.floor)], count);
        } else {
            const field = input.dataset.blockField;
            if (field === 'floorCount') engine.resizeFloors(block, count);
            else if (field === 'unitsPerFloor') engine.resizeAllUnits(block, count);
            else if (field === 'title') { if (!block.existing) block.title = input.value.trim(); }
            else {
                const previous = block[field]; block[field] = input.value;
                const unitField = { defaultArea: 'area', defaultBedrooms: 'bedrooms', usage: 'usage_type' }[field];
                for (const floor of block.floors) for (const unit of floor.units) if (!unit.existing && (unit[unitField] === '' || String(unit[unitField]) === String(previous))) unit[unitField] = input.value;
            }
        }
        const exceeded = engine.totals(draft.blocks).units > 10000;
        if (exceeded) draft.blocks[blockIndex] = JSON.parse(previousBlock);
        if (step === 1) {
            renderBlocks();
        } else {
            renderUnits(true);
            renderReview();
        }
        if (exceeded) {
            errorMessage('در هر بار راه‌اندازی حداکثر ۱۰٬۰۰۰ واحد اضافه کنید.');
            return;
        }
        clearError(); persist();
    });
    form.addEventListener('toggle', (event) => {
        if (event.target.matches('details.setup-floor')) {
            if (event.target.open) {
                mountFloor(event.target);
                updateNavigation();
            } else {
                event.target.querySelector('[data-floor-cards]').replaceChildren();
            }
            return;
        }
        if (event.target.matches('[data-setup-optional]') && !draft.started) {
            draft.optionalOpen = event.target.open;
            persist();
            return;
        }
        if (!event.target.matches('[data-block-options]') || draft.started) return;
        const block = draft.blocks[Number(event.target.closest('[data-block]').dataset.block)];
        if (!block) return;
        block.optionsOpen = event.target.open;
        persist();
    }, true);
    form.addEventListener('click', (event) => {
        const counterButton = event.target.closest('[data-count-step]');
        if (counterButton && !draft.started) { const input = counterButton.parentElement.querySelector('input'); input.value = Math.max(Number(input.min || 0), Math.min(Number(input.max || 100), Number(digits(input.value)) + Number(counterButton.dataset.countStep))); input.dispatchEvent(new Event('change', { bubbles: true })); }
        const remove = event.target.closest('[data-block-remove]');
        if (remove && !draft.started) { const index = Number(remove.closest('[data-block]').dataset.block); if (!draft.blocks[index].existing && draft.blocks.length > 1) draft.blocks.splice(index, 1); renderBlocks(); persist(); }
    });
    query('[data-setup-add-block]').addEventListener('click', () => {
        if (draft.started || draft.blocks.length >= 20) return;
        let number = draft.blocks.length + 1;
        while (draft.blocks.some((block) => block.title === `بلوک ${fa(number)}`)) number++;
        const block = newBlock(`بلوک ${fa(number)}`); engine.resizeFloors(block, 3); draft.blocks.push(block); renderBlocks(); persist();
    });
    query('[data-setup-previous]').addEventListener('click', () => { if (!busy && !draft.started && step > 0) { clearError(); showStep(step - 1); } });
    root.querySelectorAll('[data-setup-step-link]').forEach((button) => button.addEventListener('click', () => { const index = Number(button.dataset.setupStepLink); if (!busy && !draft.started && index <= furthest && (index <= step || checkThrough(index - 1))) { clearError(); showStep(index); } }));
    const reset = () => { if (busy) return; try { sessionStorage.removeItem(key); } catch {} window.location.assign(window.location.pathname); };
    query('[data-setup-reset]').addEventListener('click', reset);
    query('[data-setup-another]').addEventListener('click', () => { if (busy || !config.canCreateBuilding) return; const id = query('[data-setup-another]').dataset.complexId; window.location.assign(id ? `${location.pathname}?complex_id=${encodeURIComponent(id)}` : `${location.pathname}?new=1`); });
    for (const input of form.querySelectorAll('[data-setup-field]')) { if (input.type === 'radio') input.checked = input.value === draft.mode; else if (input.name !== 'cityId') input.value = draft[input.dataset.setupField] ?? ''; }
    query('[data-setup-optional]').open = draft.optionalOpen ?? Boolean(draft.address || draft.postalCode || Number(draft.parkingCount) || Number(draft.storageCount));
    syncBasics(); syncLocations();
    if (config.completedSetup) showCompleted(config.completedSetup, false);
    else {
        showStep(step, false);
        query('[data-setup-resume]').hidden = !restored;
        if (draft.started) query('[data-setup-resume]').hidden = false;
    }
    if (!completed && !config.canCreateBuilding && draft.mode === 'new') errorMessage('برای این حساب ساختمانی در دسترس نیست. از مدیر مجتمع بخواهید دسترسی ساختمان را بررسی کند.');
    window.addEventListener('beforeunload', (event) => { if (busy) { event.preventDefault(); event.returnValue = ''; } });
    root.dataset.setupReady = 'true';
})();
