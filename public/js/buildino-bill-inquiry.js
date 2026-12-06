(() => {
    const root = document.querySelector('[data-bill-inquiry]');
    if (!root) return;
    const form = root.querySelector('form'), result = root.querySelector('dl'), message = root.querySelector('[data-inquiry-message]'), payment = root.querySelector('[data-inquiry-payment]');
    let quote = null, busy = false, revision = 0;
    const fields = () => Object.fromEntries(new FormData(form));
    const reset = () => { revision++; quote = null; result.hidden = payment.hidden = true; message.textContent = ''; };
    form.addEventListener('change', reset); form.addEventListener('input', reset);
    async function request(url, data) {
        const response = await fetch(url, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content}, body: JSON.stringify(data)});
        const payload = await response.json();
        if (!response.ok) throw new Error(payload.message || 'درخواست انجام نشد.');
        return payload.data;
    }
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (busy || !form.reportValidity()) return;
        reset(); const version = revision, data = fields(); busy = true;
        message.textContent = 'در حال استعلام…';
        try {
            const value = await request(`/api/v1/buildings/${data.building}/bill-payments/inquiry`, data);
            if (version !== revision) return;
            quote = {...data, ...value}; result.replaceChildren();
            const entries = [['مبلغ بدهی (ریال)', new Intl.NumberFormat('en-US').format(value.amount)], ['تاریخ صدور', value.details.date], ['شروع دوره', value.details['info.previousReadingDate']], ['پایان دوره', value.details['info.currentReadingDate']], ['شماره دوره', value.details['info.period']]];
            for (const [label, text] of entries) { const dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = label; dd.textContent = text; result.append(dt, dd); }
            result.hidden = false; payment.hidden = value.amount <= 0; message.textContent = 'استعلام دریافت شد؛ اعتبار نتیجه ۱۰ دقیقه است.';
        } catch (error) { if (version === revision) message.textContent = error.message; }
        finally { busy = false; }
    });
    payment.addEventListener('click', async () => {
        if (busy || !quote) return;
        if (!window.confirm('مبلغ قبض در کیف پول ساختمان مسدود و درخواست پرداخت ثبت شود؟')) return;
        busy = true; payment.disabled = true;
        try { await request(`/api/v1/buildings/${quote.building}/bill-payments`, quote); quote = null; payment.hidden = true; message.textContent = 'درخواست ثبت شد. وضعیت را در پرداخت قبوض پیگیری کنید.'; }
        catch (error) { quote = null; payment.hidden = true; message.textContent = `${error.message} پیش از تلاش مجدد، سوابق پرداخت قبوض را بررسی کنید.`; }
        finally { busy = false; payment.disabled = false; }
    });
})();
