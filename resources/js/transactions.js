let focusAmount = false;

function transactionForm() {
    return {
        shortcuts: [],
        request: 0,

        focusTarget() {
            this.shortcuts = [];
            const target = focusAmount ? '#transaction-amount' : '[data-transaction-heading]';
            focusAmount = false;
            return target;
        },

        async suggest() {
            const request = ++this.request;
            const type = this.$wire.type;
            const description = this.$wire.description ?? '';
            const shortcuts = await this.$wire.categoryShortcuts(type, description);
            if (request === this.request && type === this.$wire.type && description === (this.$wire.description ?? '')) {
                const matches = shortcuts.filter(item => item.suggested);
                this.shortcuts = matches.length ? matches : shortcuts;
            }
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('transactionForm', transactionForm);
});

document.addEventListener('keydown', event => {
    if (event.key !== 'n' || event.defaultPrevented || event.repeat || event.isComposing
        || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
        || event.target.isContentEditable || event.target.closest('input, select, textarea, [role="textbox"], [role="menu"]')
        || document.querySelector('dialog[open], [popover]:popover-open')) return;

    const button = document.querySelector('[data-new-transaction]');
    if (button) {
        event.preventDefault();
        focusAmount = matchMedia('(pointer: fine)').matches;
        button.click();
    }
});
