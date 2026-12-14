(() => {
    const button = document.getElementById('apply-release');
    if (!button) return;
    button.addEventListener('click', async () => {
        button.disabled = true;
        const status = document.getElementById('release-progress');
        try {
            for (let step = Number(button.dataset.step); step < 9; step++) {
                const row = document.querySelector(`[data-release-step="${step}"]`);
                row.querySelector('[data-step-status]').dataset.state = 'running';
                row.querySelector('[data-step-status]').textContent = 'در حال اجرا…';
                status.textContent = `در حال اجرای مرحله ${step + 1} از 9`;
                const response = await fetch(button.dataset.url, {
                    method: 'POST', credentials: 'same-origin',
                    headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content},
                    body: JSON.stringify({step}),
                });
                if (!response.ok) throw new Error('اجرای مرحله تأیید نشد؛ صفحه را تازه و نتیجه ثبت‌شده را بررسی کنید.');
                const release = await response.json();
                const result = release.steps[step];
                row.querySelector('[data-step-status]').dataset.state = result.status;
                row.querySelector('[data-step-status]').textContent = result.status === 'succeeded' ? '✓ موفق' : '✕ ناموفق';
                row.querySelector('[data-step-output]').textContent = result.output;
                if (result.status !== 'succeeded') throw new Error('به‌روزرسانی متوقف شد؛ مراحل بعدی و اعلان اجرا نشدند.');
            }
            status.textContent = 'همه مراحل موفق بود؛ نسخه و اعلان مدیران ثبت شد.';
            window.location.reload();
        } catch (error) { status.textContent = error.message; }
    });
})();
