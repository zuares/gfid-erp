    /* Design System header + filter adapter for the Blade analytics page. */
    .an-hero {
        align-items: center;
        min-height: 0;
        margin: 0 0 .8rem;
        padding: 1.25rem 1.4rem;
        border: 1px solid #e0e2fb;
        border-radius: var(--gf-radius-card, 16px);
        background: linear-gradient(120deg, #f4f3ff 0%, var(--gf-color-surface, #fff) 52%, #edfcff 100%);
        box-shadow: var(--gf-shadow-sm, 0 1px 2px rgba(16, 24, 40, .04));
    }
    .an-hero-copy { min-width: 0; }
    .an-hero-heading { display: flex; align-items: flex-start; gap: .72rem; }
    .an-hero-mark { display: grid; flex: 0 0 42px; width: 42px; height: 42px; place-items: center; border-radius: 13px; color: #fff; background: linear-gradient(145deg, var(--gf-color-brand, #5b5ce2), var(--gf-color-accent, #13b8c4)); box-shadow: 0 8px 16px rgba(91, 92, 226, .2); font-size: 1rem; }
    .an-hero-eyebrow { display: inline-flex; align-items: center; gap: .35rem; margin: 0 0 .25rem; color: var(--gf-color-brand-strong, #4142bb); font-size: .62rem; font-weight: 850; letter-spacing: .09em; text-transform: uppercase; }
    .an-hero-eyebrow-dot { width: 6px; height: 6px; border-radius: 50%; background: var(--gf-color-accent, #13b8c4); box-shadow: 0 0 0 4px rgba(19, 184, 196, .12); }
    .an-hero-title { margin: 0; color: var(--gf-color-content, #101828); font-size: clamp(1.35rem, 1.8vw, 1.7rem); font-weight: 820; letter-spacing: -.045em; line-height: 1.08; }
    .an-hero-title i { color: inherit; }
    .an-hero-sub { max-width: 620px; margin: .38rem 0 0; color: var(--gf-color-muted, #667085); font-size: .72rem; line-height: 1.45; }
    .an-hero-meta { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .35rem; flex: 0 0 auto; }
    .an-hero-chip { display: inline-flex; align-items: center; gap: .32rem; min-height: 30px; padding: .34rem .55rem; border: 1px solid #dfe1ff; border-radius: 999px; color: var(--gf-color-brand-strong, #4142bb); background: rgba(255,255,255,.72); font-size: .6rem; font-weight: 800; white-space: nowrap; }
    .an-hero-chip i { color: var(--gf-color-brand, #5b5ce2); }
    .an-hero-chip-muted { border-color: #bcecef; color: #11737b; background: #effdfd; }
    .an-hero-chip-muted i { color: var(--gf-color-accent, #13b8c4); }
    .an-hero-controls { display: grid; grid-template-columns: minmax(190px, .65fr) minmax(0, 2.35fr); align-items: center; gap: .9rem; width: 100%; margin: 0 0 .2rem; padding: .8rem; border: 1px solid var(--gf-color-line, #e4e7ec); border-top: 3px solid var(--gf-color-brand, #5b5ce2); border-radius: var(--gf-radius-card, 16px); background: var(--gf-color-surface, #fff); box-shadow: var(--gf-shadow-sm, 0 1px 2px rgba(16, 24, 40, .04)); }
    .an-filter-intro { display: flex; align-items: center; gap: .55rem; min-width: 0; padding: .25rem .45rem; }
    .an-filter-icon { display: grid; flex: 0 0 30px; width: 30px; height: 30px; place-items: center; border-radius: 9px; color: var(--gf-color-brand-strong, #4142bb); background: #eeefff; font-size: .78rem; }
    .an-filter-intro strong { display: block; color: var(--gf-color-content, #101828); font-size: .68rem; font-weight: 820; }
    .an-filter-intro small { display: block; margin-top: .15rem; color: var(--gf-color-muted, #667085); font-size: .58rem; line-height: 1.35; }
    .an-filter-fields { display: grid; grid-template-columns: minmax(125px, .9fr) minmax(145px, 1.1fr) minmax(180px, 1.3fr) minmax(150px, 1.1fr) auto; align-items: end; gap: .55rem; min-width: 0; }
    .an-hero-controls .an-field { width: auto; min-width: 0; }
    .an-hero-controls .an-field label { display: flex; align-items: center; gap: .25rem; margin: 0 0 .28rem .1rem; color: var(--gf-color-muted, #667085); font-size: .58rem; font-weight: 820; letter-spacing: .055em; line-height: 1; text-transform: uppercase; }
    .an-hero-controls .an-field label i { color: var(--gf-color-brand, #5b5ce2); font-size: .68rem; }
    .an-hero-controls .an-field input, .an-hero-controls .an-field select { width: 100%; min-width: 0; min-height: var(--gf-touch-target, 44px); padding: .45rem .65rem; border: 1px solid #d0d5dd; border-radius: var(--gf-radius-control, 10px); color: var(--gf-color-content, #101828); background: var(--gf-color-surface, #fff); font-size: .7rem; font-weight: 700; outline: none; transition: border-color .18s ease, box-shadow .18s ease, background .18s ease; }
    .an-hero-controls .an-field input:hover, .an-hero-controls .an-field select:hover { border-color: #b9baf4; }
    .an-hero-controls .an-field input:focus, .an-hero-controls .an-field select:focus { border-color: var(--gf-color-brand, #5b5ce2); box-shadow: 0 0 0 3px rgba(91, 92, 226, .12); }
    .an-period-field input { color: var(--gf-color-brand-strong, #4142bb) !important; background: #f8f7ff !important; font-weight: 800 !important; cursor: pointer; }
    .an-filter-fields .an-btn { width: auto; min-height: var(--gf-touch-target, 44px); border-radius: var(--gf-radius-control, 10px); padding-inline: .78rem; white-space: nowrap; }
    .an-hero-controls .an-btn-dark { border-color: var(--gf-color-brand, #5b5ce2); color: #fff; background: var(--gf-color-brand, #5b5ce2); box-shadow: 0 6px 12px rgba(91, 92, 226, .16); }
    .an-hero-controls .an-btn-dark:hover { border-color: var(--gf-color-brand-strong, #4142bb); color: #fff; background: var(--gf-color-brand-strong, #4142bb); }
    @media (max-width: 1120px) { .an-hero-controls { grid-template-columns: 1fr; gap: .55rem; } .an-filter-intro { padding-inline: .25rem; } }
    @media (max-width: 900px) { .an-filter-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); } .an-filter-fields .an-btn { width: 100%; } }
    @media (max-width: 760px) { .an-hero { align-items: flex-start; flex-direction: column; gap: .85rem; padding: 1rem; } .an-hero-meta { justify-content: flex-start; } .an-hero-controls { padding: .7rem; } .an-filter-fields { grid-template-columns: 1fr; } .an-filter-fields .an-btn { width: 100%; } }
    @media (prefers-reduced-motion: reduce) { .an-hero-controls .an-field input, .an-hero-controls .an-field select { transition: none; } }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero { border-color: rgba(129, 140, 248, .4); background: linear-gradient(120deg, rgba(49, 46, 129, .38) 0%, #1e293b 56%, rgba(6, 78, 59, .28) 100%); }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-title, :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-filter-intro strong { color: #f8fafc; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-eyebrow { color: #c7c8f5; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-sub, :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-filter-intro small { color: #cbd5e1; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-chip { border-color: rgba(129, 140, 248, .45); color: #dfe1ff; background: rgba(15, 23, 42, .42); }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-chip-muted { border-color: rgba(45, 212, 191, .35); color: #99f6e4; background: rgba(6, 78, 59, .25); }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-controls { border-color: #334155; background: #1e293b; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-controls .an-field input, :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-hero-controls .an-field select { border-color: #475569; color: #f8fafc; background: #0f172a; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-period-field input { color: #dfe1ff !important; background: rgba(49, 46, 129, .28) !important; }
