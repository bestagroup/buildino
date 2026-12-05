import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
const source = readFileSync(new URL('../../public/js/buildino-facility-schedule-change.js', import.meta.url), 'utf8');
const change = { token: 'a'.repeat(64), reservations: [{ id: 8, unit: '12', user: 'ساکن', old_date: '2026-12-06', old_start: '10:00', old_end: '11:00', reservation_date: '2026-12-06', facility_time_slot_id: 4 }], slots: [{ id: 4, day_of_week: 0, start_time: '11:00', end_time: '12:00' }, { id: 5, day_of_week: 1, start_time: '12:00', end_time: '13:00' }] };
const conflict = (payload = change) => Object.assign(new Error('رزروهای باز'), { status: 409, payload: { code: 'FACILITY_SCHEDULE_CONFIRMATION_REQUIRED', change: payload } });
async function browser(send) {
    const { JSDOM } = await import(process.env.JSDOM_MODULE);
    const dom = new JSDOM('<div data-facility-page></div>', { url: 'http://localhost', runScripts: 'dangerously' });
    dom.window.HTMLDialogElement.prototype.showModal = function () { this.open = true; };
    dom.window.HTMLDialogElement.prototype.close = function () { this.open = false; };
    dom.window.BuildinoCoreFlows = { request: send };
    dom.window.eval(source);
    return dom;
}
const tick = () => new Promise(resolve => setTimeout(resolve, 0));
const submit = dom => dom.window.document.querySelector('dialog form').dispatchEvent(new dom.window.Event('submit', { cancelable: true }));

test('cancelled preview never confirms a schedule change', { skip: !process.env.JSDOM_MODULE }, async () => {
    let writes = 0;
    const dom = await browser(async () => { writes++; throw conflict(); });
    try {
        const result = dom.window.BuildinoFacilityScheduleChange.submit('/schedule', { is_active: false }).catch(error => error);
        await tick();
        assert.match(dom.window.document.querySelector('dialog').textContent, /واحد 12/);
        dom.window.document.querySelector('dialog button[type=button]').click();
        assert.equal((await result).cancelled, true); assert.equal(writes, 1);
    } finally { dom.window.close(); }
});

test('manager explicitly chooses date and slot; stale consent is reviewed again', { skip: !process.env.JSDOM_MODULE }, async () => {
    const writes = [];
    const dom = await browser(async (url, options) => {
        const data = JSON.parse(options.body); writes.push(data);
        if (writes.length === 1) throw conflict();
        if (writes.length === 2) throw conflict({ ...change, token: 'b'.repeat(64) });
        return { data: { id: 1 } };
    });
    try {
        const result = dom.window.BuildinoFacilityScheduleChange.submit('/schedule', { is_active: false }); await tick();
        let date = dom.window.document.querySelector('dialog input'); date.value = '2026-12-07'; date.dispatchEvent(new dom.window.Event('input'));
        let slot = dom.window.document.querySelector('dialog select'); assert.equal(slot.options.length, 2); slot.value = '5';
        submit(dom); await tick();
        assert.equal(writes[1].reservation_moves[0].facility_time_slot_id, 5);
        assert.equal(writes[1].reservation_moves[0].reservation_date, '2026-12-07');
        assert.ok(dom.window.document.querySelector('dialog'), 'Stale consent must not auto-confirm');
        submit(dom); await result;
        assert.equal(writes[2].confirmation_token, 'b'.repeat(64));
        assert.equal(dom.window.document.querySelector('dialog'), null);
    } finally { dom.window.close(); }
});

test('capacity rejection retains moves for correction, zero replacements disables confirmation', { skip: !process.env.JSDOM_MODULE }, async () => {
    let calls = 0;
    const dom = await browser(async () => { calls++; if (calls === 1) throw conflict(); throw Object.assign(new Error('ظرفیت تکمیل است'), { status: 422 }); });
    try {
        const result = dom.window.BuildinoFacilityScheduleChange.submit('/slot', { capacity: 1 }).catch(error => error);
        await tick(); submit(dom); await tick();
        assert.match(dom.window.document.querySelector('[role=alert]').textContent, /ظرفیت/);
        assert.equal(dom.window.document.querySelector('select').value, '4');
        dom.window.document.querySelector('button[type=button]').click(); await result;
    } finally { dom.window.close(); }
    const empty = await browser(async () => { throw conflict({ ...change, slots: [] }); });
    try {
        const result = empty.window.BuildinoFacilityScheduleChange.submit('/slot', {}).catch(error => error); await tick();
        assert.equal(empty.window.document.querySelector('button[type=submit]').disabled, true);
        empty.window.document.querySelector('button[type=button]').click(); await result;
    } finally { empty.window.close(); }
});
