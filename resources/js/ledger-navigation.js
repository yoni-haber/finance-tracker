// A Livewire request separates activating a figure from opening the native dialog.
// Keep the caller and both scroll positions until the dialog actually closes.
let reportOrigin;

document.addEventListener('click', event => {
    const button = event.target.closest('[data-report-figure]');
    if (!button) return;

    const scroller = button.closest('.overflow-x-auto');
    reportOrigin = { button, top: window.scrollY, scroller, left: scroller?.scrollLeft };
}, true);

document.addEventListener('close', event => {
    if (!reportOrigin || !event.target.closest('[data-report-detail]')) return;

    const { button, top, scroller, left } = reportOrigin;
    reportOrigin = null;
    requestAnimationFrame(() => {
        if (!button.isConnected) return;
        if (scroller) scroller.scrollLeft = left;
        window.scrollTo({ top, behavior: 'instant' });
        button.focus({ preventScroll: true });
    });
}, true);

document.addEventListener('livewire:navigating', () => { reportOrigin = null; });

function revealRow(selector, fallback) {
    requestAnimationFrame(() => {
        const target = [...document.querySelectorAll(selector)].find(node => node.getClientRects().length)
            ?? (fallback && document.querySelector(fallback));
        if (!target) return;
        target.focus({ preventScroll: true });
        target.scrollIntoView({ block: 'center', behavior: 'instant' });
    });
}

window.addEventListener('reveal-saved-entry', () => revealRow('[data-saved-row]'));
window.addEventListener('ledger-results-restored', () => revealRow('[data-results-count]'));
window.addEventListener('review-matches', () => revealRow('[data-unresolved-match]', '[data-import-row]'));

// Native tab navigation doesn't account for sticky panels laid over focused rows.
document.addEventListener('focusin', event => {
    const control = event.target;
    if (!control.closest('[data-import-row]')) return;

    requestAnimationFrame(() => {
        if (document.activeElement !== control) return;
        const bulk = document.querySelector('[data-statement-review] [aria-label="Bulk actions"]');
        const top = bulk && getComputedStyle(bulk).position === 'sticky' ? bulk.getBoundingClientRect().bottom : 0;
        const bottom = document.querySelector('[data-import-footer]')?.getBoundingClientRect().top ?? window.innerHeight;
        const rect = control.getBoundingClientRect();
        const delta = rect.bottom > bottom - 8 ? rect.bottom - bottom + 8 : Math.min(0, rect.top - top - 8);
        if (delta) window.scrollBy({ top: delta, behavior: 'instant' });
    });
});
