(() => {
    'use strict';
    const request = (...args) => window.BuildinoCoreFlows.request(...args);
    const make = (tag, cls, text) => {
        const node = document.createElement(tag); node.className = cls || '';
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const dateLabel = value => new Date(`${value}T12:00:00`).toLocaleDateString('fa-IR');
    const translations = {
            'The selected facility time slot has reached capacity.': 'ظرفیت این سانس تکمیل شده است؛ سانس دیگری انتخاب کنید.',
            'The selected facility time overlaps an existing reservation.': 'این بازه با رزرو دیگری تداخل دارد.',
            'The selected facility is inactive.': 'این امکان در حال حاضر فعال نیست.',
            'The selected time slot is inactive.': 'این سانس غیرفعال شده است.',
            'The selected time slot is not available on this date.': 'این سانس در تاریخ انتخاب‌شده در دسترس نیست.',
            'Facility reservations must be in the future.': 'زمان سانس گذشته است؛ سانس آینده را انتخاب کنید.',
            'The reservation does not satisfy the minimum advance time.': 'مهلت لازم پیش از شروع سانس رعایت نشده است.',
            'The reservation is beyond the maximum advance booking window.': 'این تاریخ خارج از بازه مجاز رزرو است.',
            'The reservation duration is shorter than the facility minimum.': 'مدت سانس کمتر از حداقل مدت مجاز است.',
            'The reservation duration exceeds the facility maximum.': 'مدت سانس از حداکثر مدت مجاز بیشتر است.',
            'The facility is unavailable during the selected blackout period.': 'امکان در این بازه به‌طور موقت تعطیل است.',
            'This unit has reached the maximum number of active facility reservations.': 'سهمیه رزرو فعال این واحد تکمیل شده است.',
            'This unit has reached the daily reservation limit.': 'سهمیه رزرو روزانه این واحد تکمیل شده است.',
            'This unit has reached the weekly reservation limit.': 'سهمیه رزرو هفتگی این واحد تکمیل شده است.',
            'This unit has reached the monthly reservation limit.': 'سهمیه رزرو ماهانه این واحد تکمیل شده است.',
            'This unit has reached the maximum number of active facility reservations for this day.': 'سهمیه رزرو فعال روزانه این واحد تکمیل شده است.',
            'The requested time is outside the active facility schedule.': 'زمان انتخاب‌شده خارج از برنامه فعال امکان است.',
    };
    const days = ['یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه', 'شنبه'];
    const review = (change, previous = [], error = '') => new Promise(resolve => {
        const dialog = make('dialog', 'facility-change-dialog');
        dialog.setAttribute('aria-labelledby', 'facility-change-title');
        const title = make('h3', '', 'تغییر زمان رزروهای باز'); title.id = 'facility-change-title';
        dialog.append(title, make('p', '', 'برنامه جدید پس از تأیید اعمال می‌شود. برای هر رزرو، تاریخ و سانس جدید را بررسی کنید. مبلغ و وضعیت پرداخت رزرو تغییر نمی‌کند.'));
        if (error) { const alert = make('p', 'ownership-alert ownership-alert--error', error); alert.setAttribute('role', 'alert'); dialog.append(alert); }
        const activeDays = [...new Set(change.slots.map(slot => slot.day_of_week))].map(day => days[day]).join('، ');
        if (activeDays) dialog.append(make('p', 'ownership-form-hint', `روزهای دارای سانس جایگزین: ${activeDays}`));
        const form = make('form'), rows = [];
        const calendar = window.BuildinoJalaliDatepicker;
        const jalali = Boolean(calendar?.jalaliToServer && calendar?.serverToJalali);
        for (const row of change.reservations) {
            const old = previous.find(item => item.id === row.id) || row;
            const group = make('fieldset', 'facility-change-row');
            group.append(make('legend', '', `واحد ${row.unit ?? '—'} · ${row.user || 'کاربر'} · رزرو ${row.id}`),
                make('p', '', `زمان قبلی: ${dateLabel(row.old_date)} · ${row.old_start} تا ${row.old_end}`));
            const fields = make('div', 'ownership-form-grid');
            const dateWrap = make('label', 'ownership-field'), date = make('input');
            date.type = 'text'; date.required = true; date.dir = 'ltr'; date.autocomplete = 'off';
            date.setAttribute('aria-label', `تاریخ جایگزین رزرو ${row.id}`);
            date.value = jalali ? calendar.serverToJalali(old.reservation_date, 'date') : old.reservation_date;
            date.placeholder = jalali ? '۱۴۰۵/۰۹/۱۵' : '2026-12-06';
            const serverDate = () => jalali ? calendar.jalaliToServer(date.value, 'date') : (/^\d{4}-\d{2}-\d{2}$/.test(date.value) ? date.value : null);
            dateWrap.append(make('span', '', jalali ? 'تاریخ جایگزین شمسی (سال/ماه/روز)' : 'تاریخ جایگزین میلادی (YYYY-MM-DD)'), date);
            const slotWrap = make('label', 'ownership-field'), select = make('select'); select.required = true;
            select.setAttribute('aria-label', `سانس جایگزین رزرو ${row.id}`);
            slotWrap.append(make('span', '', 'سانس جایگزین در تاریخ انتخاب‌شده'), select);
            const fill = (selected = select.value) => {
                const value = serverDate(), day = value ? new Date(`${value}T12:00:00`).getDay() : null;
                date.setCustomValidity(value ? '' : 'تاریخ معتبر را با قالب مشخص‌شده وارد کنید.');
                select.replaceChildren(new Option('انتخاب سانس', ''));
                for (const slot of change.slots.filter(slot => slot.day_of_week === day)) {
                    select.add(new Option(`${days[slot.day_of_week]} · ${slot.start_time} تا ${slot.end_time}`, slot.id));
                }
                select.value = String(selected || '');
                window.BuildinoSelect2?.refresh(select);
            };
            date.addEventListener('input', () => fill());
            date.addEventListener('change', () => fill());
            fill(old.facility_time_slot_id);
            fields.append(dateWrap, slotWrap); group.append(fields); form.append(group);
            rows.push({ id: row.id, select, serverDate, date });
        }
        if (!change.slots.length) form.append(make('p', 'ownership-alert', 'سانس فعال جایگزینی وجود ندارد؛ انصراف دهید و ابتدا برنامه و سانس جایگزین را ایجاد کنید.'));
        const actions = make('div', 'ownership-editor__actions');
        const cancel = make('button', 'ownership-button', 'انصراف؛ حفظ برنامه قبلی'); cancel.type = 'button';
        const confirm = make('button', 'ownership-button ownership-button--primary', 'تأیید تغییر برنامه و جابه‌جایی رزروها'); confirm.type = 'submit'; confirm.disabled = !change.slots.length;
        actions.append(cancel, confirm); form.append(actions); dialog.append(form);
        const focus = document.activeElement;
        const finish = result => { dialog.close(); window.BuildinoSelect2?.destroy?.(dialog); dialog.remove(); focus?.focus(); resolve(result); };
        cancel.addEventListener('click', () => finish(null));
        dialog.addEventListener('cancel', event => { event.preventDefault(); finish(null); });
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!form.reportValidity()) return;
            finish(rows.map(row => ({ id: row.id, reservation_date: row.serverDate(), facility_time_slot_id: Number(row.select.value) })));
        });
        document.querySelector('[data-facility-page]').append(dialog);
        dialog.showModal(); window.BuildinoSelect2?.enhance(dialog);
    });
    window.BuildinoFacilityScheduleChange = {
        async submit(url, data) {
            let change = null, moves = [], feedback = '';
            for (;;) {
                if (change) {
                    const selected = await review(change, moves, feedback);
                    if (!selected) throw Object.assign(new Error('تغییرات اعمال نشد.'), { cancelled: true, status: 409 });
                    moves = selected;
                }
                try {
                    return await request(url, { method: 'PATCH', body: JSON.stringify({ ...data,
                        ...(change ? { confirmation_token: change.token, reservation_moves: moves } : {}) }) });
                } catch (error) {
                    if (error.status === 409 && error.payload?.code === 'FACILITY_SCHEDULE_CONFIRMATION_REQUIRED') {
                        change = error.payload.change; moves = []; feedback = error.message;
                    } else if (change && error.status === 422) {
                        feedback = Object.entries(error.errors || {}).flatMap(([key, messages]) => {
                            const index = key.match(/^reservation_moves\.(\d+)\./)?.[1];
                            const prefix = index !== undefined && moves[index] ? `رزرو ${moves[index].id}: ` : '';
                            return (Array.isArray(messages) ? messages : [messages]).map(message => prefix + (translations[message] || message));
                        }).join('؛ ') || error.message;
                    } else throw error;
                }
            }
        },
    };
})();
