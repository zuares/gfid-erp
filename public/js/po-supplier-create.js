document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('po-supplier-create-form');
    const modal = document.getElementById('po-supplier-modal');
    if (!form || !modal) return;

    const fields = [...form.querySelectorAll('.form-control')];
    const errorBox = document.getElementById('po-supplier-create-error');
    const status = document.getElementById('po-supplier-save-status');
    const submit = document.getElementById('po-supplier-save');
    const submitContent = submit.innerHTML;
    let saving = false;

    function clearFieldError(field) {
        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
        document.getElementById(`${field.id}-error`).textContent = '';
    }

    function showErrors(message, errors = {}) {
        errorBox.textContent = message;
        errorBox.hidden = false;
        fields.forEach(field => {
            const error = errors[field.name]?.[0];
            if (!error) return;
            field.classList.add('is-invalid');
            field.setAttribute('aria-invalid', 'true');
            document.getElementById(`${field.id}-error`).textContent = error;
        });
    }

    function setSaving(value) {
        saving = value;
        form.setAttribute('aria-busy', String(value));
        form.querySelectorAll('input, textarea, button').forEach(control => { control.disabled = value; });
        status.textContent = value ? 'Menyimpan supplier…' : '';
        if (value) submit.textContent = 'Menyimpan…';
        else submit.innerHTML = submitContent;
    }

    modal.addEventListener('shown.bs.modal', () => fields[0].focus());
    modal.addEventListener('hide.bs.modal', event => {
        if (saving) event.preventDefault();
    });
    fields.forEach(field => field.addEventListener('input', () => clearFieldError(field)));

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (saving) return;
        errorBox.hidden = true;
        fields.forEach(clearFieldError);
        const errors = {};
        fields.forEach(field => {
            field.value = field.value.trim();
            if (field.validity.valueMissing) errors[field.name] = ['Kolom ini wajib diisi.'];
            else if (field.validity.typeMismatch) errors[field.name] = ['Masukkan alamat email yang valid.'];
            else if (!field.validity.valid) errors[field.name] = ['Periksa kembali isian ini.'];
        });
        if (Object.keys(errors).length) {
            showErrors('Periksa isian supplier sebelum menyimpan.', errors);
            form.querySelector('.is-invalid')?.focus();
            return;
        }

        const payload = Object.fromEntries(fields.map(field => [field.name, field.value]));
        const csrf = form.querySelector('[name="_token"]').value;
        setSaving(true);
        let result;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(payload),
            });
            const data = await response.json().catch(() => null);
            if (!response.ok || !data?.ok || !data?.supplier?.id) {
                const message = response.status === 419 || response.status === 401
                    ? 'Sesi berakhir. Buka aplikasi di tab lain untuk login kembali, lalu coba simpan lagi.'
                    : response.status === 403
                        ? 'Anda tidak memiliki akses untuk menambah supplier.'
                        : data?.message || 'Supplier belum berhasil disimpan. Silakan coba lagi.';
                showErrors(message, data?.errors);
            } else {
                result = data;
            }
        } catch {
            showErrors('Koneksi terputus. Periksa koneksi lalu coba simpan kembali dengan kode yang sama.');
        } finally {
            setSaving(false);
        }

        if (result) {
            document.dispatchEvent(new CustomEvent('po:supplier-saved', { detail: result }));
            form.reset();
            window.bootstrap.Modal.getInstance(modal)?.hide();
        } else {
            (form.querySelector('.is-invalid') || errorBox).focus();
        }
    });
});
