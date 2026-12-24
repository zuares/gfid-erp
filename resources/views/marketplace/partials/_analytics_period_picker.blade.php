@php
    $periodAnnual = $annualActive ?? false;
    $periodToday = now();
    try {
        $periodStart = $periodAnnual
            ? $periodToday->copy()->setDate($annualYear ?? $periodToday->year, 1, 1)
            : \Carbon\Carbon::parse($filters['date_from'] ?? $periodToday->copy()->startOfMonth());
        $periodEnd = $periodAnnual ? $periodStart->copy()->endOfMonth()
            : \Carbon\Carbon::parse($filters['date_to'] ?? $periodToday);
    } catch (\Throwable $e) {
        $periodStart = $periodToday->copy()->startOfMonth();
        $periodEnd = $periodToday->copy();
    }
    $periodIsMonth = $periodStart->isStartOfMonth() &&
        ($periodEnd->isEndOfMonth() || $periodEnd->isSameDay($periodToday));
    $periodMonths = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    $periodLabel = $periodAnnual ? 'Tahunan · '.$periodStart->year
        : ($periodIsMonth ? $periodMonths[$periodStart->month - 1].' '.$periodStart->year
            : $periodStart->format('d/m/Y').' – '.$periodEnd->format('d/m/Y'));
@endphp
<div class="an-period-picker" data-analytics-period data-today="{{ $periodToday->toDateString() }}"
     data-url="{{ route('marketplace.analytics') }}" data-mode="{{ $periodAnnual ? 'annual' : 'monthly' }}"
     data-custom="{{ !$periodAnnual && !$periodIsMonth ? '1' : '0' }}">
    <span class="an-period-label" id="analyticsPeriodLabel">Periode laporan</span>
    <details>
        <summary aria-labelledby="analyticsPeriodLabel analyticsPeriodValue">
            <i class="bi bi-calendar3" aria-hidden="true"></i>
            <span id="analyticsPeriodValue">{{ $periodLabel }}</span>
            <i class="bi bi-chevron-down" aria-hidden="true"></i>
        </summary>
        <div class="an-period-popover">
            <div class="an-period-modes" role="group" aria-label="Jenis periode">
                <button type="button" data-period-mode="monthly" aria-pressed="{{ $periodAnnual ? 'false' : 'true' }}">Bulanan</button>
                <button type="button" data-period-mode="annual" aria-pressed="{{ $periodAnnual ? 'true' : 'false' }}">Tahunan</button>
            </div>
            <div data-period-year-field>
                <label class="an-period-input-label" for="analyticsPeriodYear">Tahun</label>
                <select id="analyticsPeriodYear" class="form-select" data-period-year>
                    @for($periodYear = $periodToday->year; $periodYear >= 2000; $periodYear--)
                        <option value="{{ $periodYear }}" @selected($periodYear === $periodStart->year)>{{ $periodYear }}</option>
                    @endfor
                </select>
            </div>
            <div data-period-months>
                <div class="an-period-input-label">Bulan</div>
                <div class="an-period-month-grid">
                    @foreach($periodMonths as $index => $monthName)
                        <button type="button" data-period-month="{{ $index + 1 }}" aria-pressed="{{ $periodStart->month === $index + 1 ? 'true' : 'false' }}">{{ $monthName }}</button>
                    @endforeach
                </div>
                <button type="button" class="an-period-custom-toggle" data-period-custom>Gunakan rentang tanggal</button>
            </div>
            <div data-period-range hidden>
                <div data-period-flatpickr-field hidden>
                    <label class="an-period-input-label" for="analyticsPeriodRange">Rentang tanggal</label>
                    <input class="form-control" type="text" id="analyticsPeriodRange" data-period-flatpickr data-gf-date="off" placeholder="Pilih tanggal awal dan akhir" autocomplete="off">
                </div>
                <div data-period-native>
                    <label class="an-period-input-label" for="analyticsPeriodFrom">Dari</label>
                    <input class="form-control" type="date" id="analyticsPeriodFrom" value="{{ $periodStart->toDateString() }}" data-period-from data-gf-date="off">
                    <label class="an-period-input-label" for="analyticsPeriodTo">Sampai</label>
                    <input class="form-control" type="date" id="analyticsPeriodTo" value="{{ $periodEnd->toDateString() }}" data-period-to data-gf-date="off">
                </div>
                <button type="button" class="an-period-custom-toggle" data-period-months-back>Pilih per bulan</button>
            </div>
            <p class="an-period-error" data-period-error role="status" hidden></p>
            <button type="button" class="ds-btn ds-btn-primary an-period-apply" data-period-apply>Terapkan periode</button>
        </div>
    </details>
</div>
<style>
    .an-period-picker { min-width:0; position:relative; }
    .an-period-label, .an-period-input-label { display:block; color:var(--gf-color-muted,#667085); font-size:.72rem; font-weight:750; margin:0 0 .3rem; }
    .an-period-picker summary { display:flex; align-items:center; gap:.5rem; min-height:44px; padding:.45rem .7rem; border:1px solid var(--gf-color-line,#d0d5dd); border-radius:var(--gf-radius-control,10px); background:var(--gf-color-surface,#fff); color:var(--gf-color-content,#101828); font-size:.8rem; font-weight:700; cursor:pointer; list-style:none; }
    .an-period-picker summary::-webkit-details-marker { display:none; }
    .an-period-picker summary span { flex:1; min-width:0; }
    .an-period-picker summary i:first-child { color:var(--gf-color-brand,#5b5ce2); }
    .an-period-picker details[open] summary i:last-child { transform:rotate(180deg); }
    .an-period-popover { box-sizing:border-box; position:absolute; top:calc(100% + .4rem); left:0; z-index:1050; width:min(320px,calc(100vw - 24px)); overflow:auto; padding:.9rem; display:grid; gap:.6rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:var(--gf-radius-card,14px); background:var(--gf-color-surface,#fff); color:var(--gf-color-content,#101828); box-shadow:0 8px 28px #0002; }
    .an-period-modes, .an-period-month-grid { display:grid; gap:.35rem; }
    .an-period-modes { grid-template-columns:repeat(2,minmax(0,1fr)); }
    .an-period-month-grid { grid-template-columns:repeat(3,minmax(0,1fr)); }
    .an-period-modes button, .an-period-month-grid button { min-height:40px; padding:.3rem; border:1px solid var(--gf-color-line,#e4e7ec); border-radius:8px; background:var(--gf-color-surface,#fff); color:inherit; font-size:.75rem; font-weight:650; }
    .an-period-modes button[aria-pressed="true"], .an-period-month-grid button[aria-pressed="true"] { background:var(--gf-color-brand,#5b5ce2); color:#fff; border-color:transparent; }
    .an-period-month-grid button:disabled { opacity:.4; cursor:not-allowed; }
    .an-period-custom-toggle { border:0; background:transparent; color:var(--gf-color-brand-strong,#4142bb); text-decoration:underline; font-size:.75rem; padding:.45rem 0; }
    .an-period-apply { width:100%; }
    .an-period-error { color:var(--gf-color-danger,#b42318); font-size:.75rem; margin:0; }
    .an-period-picker [hidden] { display:none !important; }
    .an-period-picker :focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
    @media(max-width:760px) { .an-period-popover { width:min(100%,calc(100vw - 24px)); } }
</style>
<script>
(() => {
    const picker = document.querySelector('[data-analytics-period]');
    if (!picker) return;
    const find = selector => picker.querySelector(selector);
    const details = find('details');
    const popover = find('.an-period-popover');
    const year = find('[data-period-year]');
    const today = picker.dataset.today;
    let mode = picker.dataset.mode;
    let custom = picker.dataset.custom === '1';
    let rangeCalendar = null;
    const positionPopover = () => {
        if (!details.open) return;
        const anchor = picker.getBoundingClientRect();
        const width = popover.getBoundingClientRect().width;
        const below = window.innerHeight - anchor.bottom - 8;
        const above = anchor.top - 8;
        const openAbove = below < 260 && above > below;
        popover.style.left = Math.max(12 - anchor.left, Math.min(0, window.innerWidth - 12 - anchor.left - width)) + 'px';
        popover.style.top = openAbove ? 'auto' : 'calc(100% + .4rem)';
        popover.style.bottom = openAbove ? 'calc(100% + .4rem)' : 'auto';
        popover.style.maxHeight = Math.max(120, (openAbove ? above : below) - 8) + 'px';
    };
    document.addEventListener('DOMContentLoaded', () => {
        if (typeof window.flatpickr !== 'function') return;
        const from = find('[data-period-from]');
        const to = find('[data-period-to]');
        rangeCalendar = window.flatpickr(find('[data-period-flatpickr]'), {
            mode:'range', dateFormat:'j M Y', allowInput:false, disableMobile:true,
            locale:window.flatpickr.l10ns?.id || 'default',
            defaultDate:[from.value,to.value].filter(Boolean),
            onChange(dates, value, instance) {
                from.value = dates[0] ? instance.formatDate(dates[0],'Y-m-d') : '';
                to.value = dates[1] ? instance.formatDate(dates[1],'Y-m-d') : '';
            }
        });
        find('[data-period-flatpickr-field]').hidden = false;
        find('[data-period-native]').hidden = true;
    }, {once:true});
    let month = Number(find('[data-period-month][aria-pressed="true"]')?.dataset.periodMonth || 1);
    const render = () => {
        if (mode !== 'monthly' || !custom) rangeCalendar?.close();
        picker.querySelectorAll('[data-period-mode]').forEach(button => {
            button.setAttribute('aria-pressed', String(button.dataset.periodMode === mode));
        });
        find('[data-period-year-field]').hidden = mode === 'monthly' && custom;
        find('[data-period-months]').hidden = mode !== 'monthly' || custom;
        find('[data-period-range]').hidden = mode !== 'monthly' || !custom;
        picker.querySelectorAll('[data-period-month]').forEach(button => {
            const value = Number(button.dataset.periodMonth);
            button.disabled = Number(year.value) === Number(today.slice(0,4)) && value > Number(today.slice(5,7));
            button.setAttribute('aria-pressed', String(value === month));
        });
        find('[data-period-error]').hidden = true;
    };
    picker.querySelectorAll('[data-period-mode]').forEach(button => button.addEventListener('click', () => {
        mode = button.dataset.periodMode;
        custom = false;
        render();
    }));
    picker.querySelectorAll('[data-period-month]').forEach(button => button.addEventListener('click', () => {
        month = Number(button.dataset.periodMonth);
        render();
    }));
    year.addEventListener('change', () => {
        if (Number(year.value) === Number(today.slice(0,4))) month = Math.min(month, Number(today.slice(5,7)));
        render();
    });
    find('[data-period-custom]').addEventListener('click', () => {
        custom = true;
        render();
        (rangeCalendar ? find('[data-period-flatpickr]') : find('[data-period-from]')).focus();
    });
    find('[data-period-months-back]').addEventListener('click', () => { custom = false; render(); year.focus(); });
    find('[data-period-apply]').addEventListener('click', () => {
        const url = new URL(picker.dataset.url, location.href);
        url.search = location.search;
        const params = url.searchParams;
        const platform = document.getElementById('anPlatform') || document.getElementById('annualPlatform');
        const store = document.getElementById('anStore') || document.getElementById('annualStore');
        [[platform,'platform'],[store,'store_id']].forEach(([field,key]) => {
            if (!field) return;
            if (field.value) params.set(key,field.value);
            else params.delete(key);
        });
        if (mode === 'annual') {
            params.set('report','annual');
            params.set('year',year.value);
            params.delete('date_from');
            params.delete('date_to');
        } else {
            let from, to;
            if (custom) {
                from = find('[data-period-from]').value;
                to = find('[data-period-to]').value;
                if (!from || !to || from > to) {
                    const error = find('[data-period-error]');
                    error.textContent = 'Pilih rentang tanggal yang valid.';
                    error.hidden = false;
                    return;
                }
            } else {
                const y = Number(year.value);
                const m = String(month).padStart(2,'0');
                from = y + '-' + m + '-01';
                const lastDay = new Date(y,month,0).getDate();
                to = y + '-' + m + '-' + String(lastDay).padStart(2,'0');
                if (from.slice(0,7) === today.slice(0,7)) to = today;
            }
            params.delete('report');
            params.delete('year');
            params.set('date_from',from);
            params.set('date_to',to);
            if (!params.has('compare_mode')) params.set('compare_mode','prev_month');
        }
        location.assign(url.toString());
    });
    details.addEventListener('toggle', () => {
        if (!details.open) rangeCalendar?.close();
        else positionPopover();
    });
    window.addEventListener('resize', positionPopover);
    document.addEventListener('click', event => {
        if (!picker.contains(event.target) && !rangeCalendar?.calendarContainer.contains(event.target)) details.open = false;
    });
    picker.addEventListener('keydown', event => {
        if (event.key === 'Escape' && details.open) {
            if (rangeCalendar?.isOpen) {
                event.preventDefault();
                event.stopPropagation();
                find('[data-period-flatpickr]').focus();
                rangeCalendar.close();
                return;
            }
            details.open = false;
            find('summary').focus();
        }
    }, true);
    render();
})();
</script>
