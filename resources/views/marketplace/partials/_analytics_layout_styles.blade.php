    /* Shared content width and gutters for monthly and annual analytics. */
    .an-page {
        box-sizing: border-box;
        width: 100%;
        min-width: 0;
        max-width: 1480px;
        margin-inline: auto;
        padding-inline: clamp(.75rem, 1.6vw, 1.5rem);
    }
    @media (min-width: 768px) {
        .app-main .page-wrap:has(.an-page) { max-width: none; }
        .app-main .dash:has(.an-page) { width: 100%; max-width: none; }
    }
    @media (max-width: 760px) {
        .an-page { padding-inline: .5rem; }
    }

    .an-page .an-hero {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: .75rem;
        min-height: 0;
        margin: 0 0 1rem;
        padding: 1rem 1.15rem;
        border: 1px solid var(--gf-color-line, #e4e7ec);
        border-radius: var(--gf-radius-card, 16px);
        background: linear-gradient(120deg, color-mix(in srgb, var(--gf-color-brand, #5b5ce2) 6%, var(--gf-color-surface, #fff)), var(--gf-color-surface, #fff));
        box-shadow: var(--gf-shadow-sm, 0 1px 2px #0001);
    }
    .an-page .an-hero-heading { display: flex; align-items: center; gap: .75rem; min-width: 0; }
    .an-page .an-hero-title { margin: .15rem 0 0; color: var(--gf-color-content, #101828); font-size: clamp(1.5rem, 2.5vw, 2.2rem); font-weight: 800; line-height: 1.12; letter-spacing: -.045em; }
    .an-page .an-hero-sub { margin: .3rem 0 0; color: var(--gf-color-muted, #667085); font-size: .875rem; line-height: 1.5; }
    .an-page .an-hero-meta { display: flex; gap: .4rem; }
    .an-page .an-hero-chip { font-size: .75rem; font-weight: 650; }
    .an-page .an-hero-controls {
        position: relative;
        z-index: 2;
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: .8rem;
        width: 100%;
        margin: 0 0 var(--gf-space-section, 24px);
        padding: 1rem 1.1rem;
        border: 1px solid var(--gf-color-line, #e4e7ec);
        border-radius: var(--gf-radius-card, 16px);
        background: var(--gf-color-surface, #fff);
    }
    .an-page .an-filter-intro { padding: 0 0 .7rem; border-bottom: 1px solid var(--gf-color-line, #e4e7ec); }
    .an-page .an-filter-intro strong { color: var(--gf-color-content, #101828); font-size: .875rem; font-weight: 700; }
    .an-page .an-filter-intro small { color: var(--gf-color-muted, #667085); font-size: .75rem; }
    .an-page .an-filter-fields { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.35fr) minmax(0, 1.2fr) auto; align-items: end; gap: .7rem; }
    .an-page.annual-report .an-filter-fields { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1.35fr) auto; }
    .an-page .an-filter-fields > * { min-width: 0; }
    .an-page .an-filter-fields .an-btn { min-height: 44px; }
    .an-profitability-grid { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: .7rem; }
    .an-profitability-grid .an-pulse { min-width: 0; overflow-wrap: anywhere; }
    .an-page :is(button, a, input, select, summary):focus-visible { outline: 2px solid var(--gf-color-brand, #5b5ce2); outline-offset: 2px; }
    @media (max-width: 1100px) {
        .an-page .an-filter-fields, .an-page.annual-report .an-filter-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .an-page .an-filter-fields > .an-btn { width: 100%; }
        .an-page:not(.annual-report) .an-filter-fields > .an-btn { grid-column: 1 / -1; }
    }
    @media (max-width: 600px) {
        .an-page .an-hero, .an-page .an-hero-controls { padding: .8rem; }
        .an-page .an-hero { gap: .6rem; }
        .an-page .an-filter-fields > :is(.an-period-picker, .an-btn, :has(#anCompare)) { grid-column: 1 / -1; }
    }
    @media (max-width: 760px) {
        .an-profitability-grid { grid-template-columns: repeat(2,minmax(0,1fr)); }
    }
