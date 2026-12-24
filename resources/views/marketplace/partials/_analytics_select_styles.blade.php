    /* SelectField adapter: Blade filters follow the /design-system contract. */
    .gf-select-field { display: grid; align-content: start; gap: .32rem; min-width: 0; }
    .gf-select-field > label { color: var(--gf-color-muted, #667085); font-size: .68rem; font-weight: 750; }
    .gf-select-field > label span { color: var(--gf-color-danger, #d6455d); }
    .gf-select-field .ds-select-control { position: relative; display: flex; align-items: center; min-width: 0; min-height: var(--gf-touch-target, 44px); border: 1px solid var(--gf-color-line, #d0d5dd); border-radius: var(--gf-radius-control, 10px); background: var(--gf-color-surface, #fff); transition: border-color .18s ease, box-shadow .18s ease, background .18s ease; }
    .gf-select-field .ds-select-control:focus-within { border-color: var(--gf-color-brand, #5b5ce2); box-shadow: 0 0 0 3px rgba(91, 92, 226, .12); }
    .gf-select-field .ds-select-leading-icon { flex: 0 0 auto; margin-left: .7rem; color: var(--gf-color-muted, #98a2b3); font-size: .75rem; pointer-events: none; }
    .gf-select-field .ds-select-control select { flex: 1; min-width: 0; min-height: 42px; padding: .55rem 2rem .55rem .48rem; border: 0; border-radius: 9px; color: var(--gf-color-content, #344054); outline: 0; background: transparent; font: inherit; font-size: .7rem; font-weight: 700; appearance: none; cursor: pointer; }
    .gf-select-field .ds-select-control select:disabled { color: var(--gf-color-muted, #98a2b3); cursor: not-allowed; }
    .gf-select-field .ds-select-chevron { position: absolute; right: .7rem; color: var(--gf-color-muted, #98a2b3); font-size: .65rem; pointer-events: none; }
    .gf-select-field.is-disabled .ds-select-control { border-color: var(--gf-color-line, #e4e7ec); background: var(--gf-color-surface-muted, #f8fafc); }
    .gf-select-field.is-error .ds-select-control { border-color: var(--gf-color-danger, #d6455d); }
    .gf-select-field.is-error .ds-select-control:focus-within { box-shadow: 0 0 0 3px rgba(214, 69, 93, .12); }
    .gf-select-field .ds-select-hint, .gf-select-field .ds-select-error { display: block; font-size: .6rem; line-height: 1.35; }
    .gf-select-field .ds-select-hint { color: var(--gf-color-muted, #98a2b3); }
    .gf-select-field .ds-select-hint i { margin-right: .2rem; color: var(--gf-color-brand, #5b5ce2); }
    .gf-select-field .ds-select-error { color: var(--gf-color-danger, #d6455d); font-weight: 650; }
    .gf-select-field .ds-select-error i { margin-right: .2rem; }
    .an-hero-controls .gf-select-field .ds-select-control select { min-height: 42px; padding: .55rem 2rem .55rem .48rem; border: 0; border-radius: 9px; color: var(--gf-color-content, #101828); background: transparent; box-shadow: none; }
