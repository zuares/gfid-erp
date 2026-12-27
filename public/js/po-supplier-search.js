document.addEventListener('DOMContentLoaded', () => {
    const select = document.getElementById('po-supplier');
    const input = document.getElementById('po-supplier-search');
    const list = document.getElementById('po-supplier-options');
    const form = document.getElementById('po-create-form');
    if (!select || !input || !list || !form) return;

    let matches = [];
    let activeIndex = -1;
    const label = option => option?.textContent?.trim() || '';

    function close() {
        list.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        activeIndex = -1;
    }

    function choose(option) {
        select.value = option.value;
        input.value = label(option);
        input.setCustomValidity('');
        input.setAttribute('aria-invalid', 'false');
        select.dispatchEvent(new Event('change', { bubbles: true }));
        close();
    }

    function highlight(index) {
        if (!matches.length) return;
        activeIndex = (index + matches.length) % matches.length;
        list.querySelectorAll('.po-supplier-option').forEach((button, i) => {
            button.classList.toggle('is-active', i === activeIndex);
            button.setAttribute('aria-selected', String(i === activeIndex));
        });
        const active = list.querySelectorAll('.po-supplier-option')[activeIndex];
        input.setAttribute('aria-activedescendant', active.id);
        active.scrollIntoView({ block: 'nearest' });
    }

    function render(query = '') {
        const needle = query.trim().toLocaleLowerCase('id');
        matches = [...select.options].filter(option => option.value && label(option).toLocaleLowerCase('id').includes(needle));
        list.replaceChildren();
        activeIndex = -1;
        input.removeAttribute('aria-activedescendant');
        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'po-supplier-empty';
            empty.textContent = 'Supplier tidak ditemukan';
            list.appendChild(empty);
        }
        matches.forEach((option, index) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.id = `po-supplier-option-${option.value}`;
            button.className = 'po-supplier-option';
            button.setAttribute('role', 'option');
            button.setAttribute('aria-selected', 'false');
            const [code, ...name] = label(option).split(' — ');
            button.textContent = name.length ? name.join(' — ') : code;
            if (name.length) {
                const small = document.createElement('span');
                small.className = 'po-supplier-option-code';
                small.textContent = code;
                button.appendChild(small);
            }
            button.addEventListener('mousedown', event => event.preventDefault());
            button.addEventListener('click', () => choose(option));
            list.appendChild(button);
        });
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    input.value = select.value ? label(select.selectedOptions[0]) : '';
    input.addEventListener('focus', () => { input.select(); render(input.value === label(select.selectedOptions[0]) ? '' : input.value); });
    input.addEventListener('input', () => {
        select.value = '';
        input.setCustomValidity('');
        input.setAttribute('aria-invalid', 'false');
        render(input.value);
    });
    input.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (list.hidden) render(input.value);
            highlight(activeIndex + (event.key === 'ArrowDown' ? 1 : -1));
        } else if (event.key === 'Enter' && !list.hidden) {
            event.preventDefault();
            if (activeIndex >= 0) choose(matches[activeIndex]);
            else if (matches.length === 1) choose(matches[0]);
        } else if (event.key === 'Escape') {
            close();
        }
    });
    input.addEventListener('blur', () => {
        close();
        if (select.value && input.value !== label(select.selectedOptions[0])) select.value = '';
    });
    select.addEventListener('change', () => {
        input.value = select.value ? label(select.selectedOptions[0]) : '';
        input.setCustomValidity('');
        input.setAttribute('aria-invalid', 'false');
        close();
    });
    form.addEventListener('submit', event => {
        if (select.value) return;
        event.preventDefault();
        input.setCustomValidity('Pilih supplier dari daftar.');
        input.setAttribute('aria-invalid', 'true');
        input.reportValidity();
        input.focus();
        render(input.value);
    }, true);
});
