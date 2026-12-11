(() => {
    const root = document.querySelector('[data-announcement-page]'); if (!root) return;
    const form = root.querySelector('form'), list = root.querySelector('[data-notice-list]'), report = root.querySelector('[data-notice-report]'), status = root.querySelector('[data-notice-status]');
    let busy = false, revision = 0;
    const building = form.elements.building_id, block = form.elements.block_id;
    const allBlocks = Array.from(block.options).map(option => option.cloneNode(true));
    const el = (tag, text) => { const node = document.createElement(tag); node.textContent = text; return node; };
    const request = async (path, method = 'GET', body) => {
        const response = await fetch('/api/v1/announcements' + path, { method, credentials: 'same-origin', headers: {Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content}, body: body ? JSON.stringify(body) : undefined });
        const data = await response.json(); if (!response.ok) throw Error(data.message || 'درخواست انجام نشد.'); return data;
    };
    const showReport = rows => { report.replaceChildren(); for (const row of rows) report.append(el('p', `واحد ${row.unit_number}: ${row.read_at ? 'خوانده‌شده در ' + row.read_at : row.delivered > 0 ? 'هنوز خوانده نشده' : 'مخاطب فعال یا اعلان تحویل‌شده ندارد'}`)); if (!rows.length) report.append(el('p', 'هنوز منتشر نشده است.')); };
    async function load() {
        const ticket = ++revision; list.replaceChildren(); report.replaceChildren(); if (!building.value) return;
        try {
            const payload = await request('?per_page=100&building_id=' + encodeURIComponent(building.value)); if (ticket !== revision) return;
            for (const row of payload.data) {
                const card = el('article', ''); card.className = 'card p-3 mt-3'; card.append(el('h3', row.title), el('p', row.content));
                const read = el('button', 'گزارش خواندن'); read.type = 'button'; read.className='btn btn-light'; read.onclick = async () => { try { const data = await request(`/${row.id}/deliveries`); if (ticket === revision) showReport(data.data); } catch (e) { status.textContent=e.message; } }; card.append(read);
                if (!row.published_at) {
                    const publish = el('button', 'انتشار برای مخاطبان انتخاب‌شده'); publish.type='button'; publish.className='btn btn-primary';
                    publish.onclick = async () => { if (busy || !confirm('اطلاعیه برای مالکین و ساکنین فعلی واحدهای انتخاب‌شده منتشر شود؟ پس از انتشار متن قابل ویرایش نیست.')) return; busy=true; publish.disabled=true; try { const data=await request(`/${row.id}/publish`, 'POST', {block_id:block.value || null}); await load(); showReport(data.data); } catch(e) {status.textContent=e.message;} finally {busy=false;publish.disabled=false;} }; card.append(publish);
                }
                list.append(card);
            }
        } catch(e) { if (ticket === revision) status.textContent=e.message; }
    }
    const changeBuilding = () => { block.replaceChildren(...allBlocks.filter(o => !o.value || o.dataset.building === building.value).map(o=>o.cloneNode(true))); block.dispatchEvent(new Event('change', {bubbles:true})); load(); };
    building.addEventListener('change', changeBuilding);
    form.addEventListener('submit', async event => { event.preventDefault(); if(busy || !form.reportValidity())return;busy=true;try { const data=Object.fromEntries(new FormData(form)); await request('', 'POST', {building_id:data.building_id,title:data.title,content:data.content,is_active:true}); form.elements.title.value='';form.elements.content.value='';status.textContent='ثبت شد؛ برای ارسال به مخاطبان، انتشار را بزنید.';await load(); }catch(e){status.textContent=e.message;}finally{busy=false;} });
    changeBuilding();
})();
