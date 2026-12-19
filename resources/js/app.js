import { installUiFeedback } from './ui-feedback';
import { installFigureMotion } from './figures';
import { focusTransactionAmountOnOpen } from './transactions';
import './ledger-navigation';

let chartsPromise;

const loadCharts = () => chartsPromise ??= import('./charts.js');

const hydrateChartsIfPresent = () => {
    if (!chartsPromise && !document.querySelector('canvas[data-chart-data]')) return;

    void loadCharts().then(({ hydrateCharts }) => hydrateCharts());
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', hydrateChartsIfPresent, { once: true });
} else {
    hydrateChartsIfPresent();
}

// Livewire replaces the root attributes before Flux reapplies the theme on navigated.
// Restore it in the same swap, including when returning to a cached page.
document.addEventListener('livewire:navigating', ({ detail }) => {
    detail.onSwap(() => document.documentElement.classList.toggle('dark', window.Flux.dark));
});

document.addEventListener('livewire:navigated', hydrateChartsIfPresent);

document.addEventListener('livewire:init', () => {
    installFigureMotion(window.Livewire);
    installUiFeedback({ document, Livewire: window.Livewire, requestAnimationFrame });

    window.Livewire.on('dashboard-trend-updated', async (payload) => {
        const { renderDashboardTrend } = await loadCharts();
        renderDashboardTrend(payload.chartData ?? payload);
    });

    window.Livewire.on('reports-chart-data', async (payload) => {
        const { renderReportsChart, renderBudgetChart, renderNetWorthChart } = await loadCharts();
        renderReportsChart(payload.chartData ?? payload);
        renderBudgetChart(payload.budgetData);
        renderNetWorthChart(payload.netWorthData);
    });
});

document.addEventListener('keydown', event => {
    if (event.key.toLowerCase() !== 'n' || event.defaultPrevented || event.repeat || event.isComposing
        || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
        || !(event.target instanceof Element) || event.target.isContentEditable || event.target.closest('input, select, textarea, [role="textbox"], [role="combobox"], [role="menu"], [role="listbox"]')
        || document.querySelector('dialog[open], [popover]:popover-open')) return;

    const action = document.querySelector('.app-page-header [aria-keyshortcuts="N"]');
    if (!action || action.matches(':disabled, [aria-disabled="true"], [inert]') || !action.getClientRects().length) return;

    event.preventDefault();
    if (action.hasAttribute('data-new-transaction')) focusTransactionAmountOnOpen();
    action.click();
});
