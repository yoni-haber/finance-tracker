const errors = '[data-action-error], [data-flux-error]';
const messages = '[data-action-feedback]';

const firstVisible = (root, selector) => [...root.querySelectorAll(selector)]
    .find((element) => element.getClientRects().length > 0);

export function revealFeedback(root) {
    const dialog = root.querySelector('dialog[open]');
    const scope = dialog ?? root;
    const target = firstVisible(scope, errors) ?? firstVisible(scope, messages);

    if (!target) return;

    target.setAttribute('tabindex', '-1');
    target.focus({ preventScroll: true });
    target.scrollIntoView({ block: 'nearest', behavior: 'instant' });
}

export function installUiFeedback({ document, Livewire, requestAnimationFrame }) {
    Livewire.hook('commit', ({ component, commit, succeed }) => {
        // Field updates and background polling must not interrupt typing or scrolling.
        if (!commit.calls.some(({ method }) => !['$refresh', 'checkImportStatus', 'viewSavedEntry', 'updateSelectedPeriod', 'inspect', 'categoryShortcuts'].includes(method))) return;

        succeed(() => requestAnimationFrame(() => revealFeedback(component.el)));
    });

    document.addEventListener('livewire:navigated', () => requestAnimationFrame(() => revealFeedback(document)));
}
