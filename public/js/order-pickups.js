document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('form[data-submit-lock]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (event.defaultPrevented) return;
            const button = form.querySelector('button[type="submit"]');
            if (button) button.disabled = true;
        });
    });

    const form = document.getElementById('pickup-scan-form');
    if (!form) return;

    const input = document.getElementById('package_code');
    const orderInput = document.getElementById('order_no');
    const feedback = document.getElementById('pickup-scan-feedback');
    const submit = form.querySelector('button[type="submit"]');
    const list = document.getElementById('pickup-package-list');
    const empty = document.getElementById('pickup-empty');
    if (window.matchMedia('(pointer: fine)').matches) input.focus();

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submit.disabled) return;
        submit.disabled = true;
        feedback.classList.remove('is-error', 'is-success');
        feedback.textContent = 'Menyimpan scan…';
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const result = await response.json().catch(() => ({}));
            if (!response.ok) {
                const errors = result.errors || {};
                feedback.textContent = Object.values(errors).flat()[0] || (response.status === 419
                    ? 'Sesi login berakhir. Muat ulang halaman.'
                    : result.message || 'Scan gagal. Coba lagi.');
                feedback.classList.add('is-error');
                (errors.order_no ? orderInput : input).focus();
                return;
            }

            const wrapper = document.createElement('div');
            wrapper.innerHTML = result.html;
            const card = wrapper.firstElementChild;
            if (card) list.prepend(card);
            empty.hidden = true;
            Object.entries(result.summary || {}).forEach(([key, value]) => {
                const target = document.querySelector(`[data-count="${key}"]`);
                if (target) target.textContent = value;
            });
            if (result.carrier_name) {
                const carrier = document.querySelector('[data-pickup-carrier]');
                if (carrier) carrier.textContent = result.carrier_name;
                const description = document.querySelector('.pickup-page .gf-master-desc');
                const mode = document.querySelector('.pickup-page')?.dataset.pickupMode;
                if (description) description.textContent = `${result.carrier_name} · ${mode === 'employee_dropoff' ? 'Diantar karyawan' : 'Diambil kurir'}`;
            }
            feedback.textContent = result.message;
            feedback.classList.add('is-success');
            input.value = '';
            orderInput.value = '';
            input.focus();
        } catch (_) {
            feedback.textContent = 'Koneksi gagal. Periksa daftar paket sebelum mengulangi scan.';
            feedback.classList.add('is-error');
            input.focus();
        } finally {
            submit.disabled = false;
        }
    });
});
