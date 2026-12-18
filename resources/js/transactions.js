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

export function focusTransactionAmountOnOpen() {
    focusAmount = matchMedia('(pointer: fine)').matches;
}
