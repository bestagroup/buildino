import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
let JSDOM;
try { ({ JSDOM } = require(process.env.JSDOM_MODULE || 'jsdom')); } catch (error) {
    if (error.code !== 'MODULE_NOT_FOUND') throw error;
}
test('Jalali visible date refreshes slots from Gregorian hidden value and clears stale selection', { skip: !JSDOM && 'Set JSDOM_MODULE to an installed jsdom module' }, async () => {
    const dom = new JSDOM(`<body class="portal-resident"><div class="modal"><form data-portal-form="reservation"><div class="modal-body portal-form-grid">
    <label class="portal-field"><select name="facility_id"><option value="1">Pool</option></select></label>
    <label class="portal-field"><select name="unit_id"><option value="1">Unit</option></select></label>
    <label class="portal-field"><input id="visible-date"><input type="hidden" name="reservation_date" value="2099-01-01" data-buildino-gregorian-value="date"></label>
    <label class="portal-field"><input name="start_time"></label><label class="portal-field"><input name="end_time"></label>
    <label class="portal-field"><textarea name="description"></textarea></label></div><div class="modal-footer"><button type="submit">Save</button></div></form></div></body>`, { runScripts: 'outside-only', url: 'https://buildino.test' });
    const w = dom.window, calls = [];
    w.BuildinoPortalApi = async url => { calls.push(url); return { data: { facility_is_active: true, manual_allowed: false, slots: [{ id: 1, start_time: '10:00', end_time: '11:00', is_available: true, remaining_capacity: 1 }] } }; };
    for (const file of ['buildino-facility-booking.js','buildino-resident-workspace.js']) w.eval(readFileSync(new URL('../../public/js/'+file, import.meta.url), 'utf8'));
    const tick = () => new Promise(resolve => setTimeout(resolve, 0));
    w.document.querySelector('.modal').dispatchEvent(new w.Event('shown.bs.modal'));
    await tick();
    assert.equal(w.document.querySelectorAll('.facility-booking-slot').length, 1);
    const radio = w.document.querySelector('[name="resident_slot"]'); radio.checked = true; radio.dispatchEvent(new w.Event('change'));
    assert.equal(w.document.querySelector('[name="facility_time_slot_id"]').value, '1');
    w.document.querySelector('[name="reservation_date"]').value = '2099-01-02';
    w.document.querySelector('#visible-date').dispatchEvent(new w.Event('jdp:change', { bubbles: true }));
    await tick();
    assert.match(calls.at(-1), /2099-01-02/);
    assert.equal(w.document.querySelector('[name="facility_time_slot_id"]').value, '');
    dom.window.close();
});
