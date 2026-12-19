import Chart from 'chart.js/auto';

const instances = new Map();
const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');
const chartAnimation = () => reducedMotion.matches ? false : { duration: 300, easing: 'easeOutCubic' };

reducedMotion.addEventListener('change', () => {
    for (const chart of instances.values()) {
        chart.stop();
        chart.options.animation = chartAnimation();
        chart.update('none');
    }
});

const themeColours = () => {
    const styles = getComputedStyle(document.documentElement);
    return {
        axis: styles.getPropertyValue('--color-app-muted').trim(),
        grid: styles.getPropertyValue('--color-app-border').trim(),
        income: styles.getPropertyValue('--color-finance-positive').trim(),
        spending: styles.getPropertyValue('--color-finance-negative').trim(),
        invested: styles.getPropertyValue('--color-finance-investment').trim(),
        savings: styles.getPropertyValue('--color-finance-savings').trim(),
    };
};

const seriesColour = (label, colours) => ({
    Income: colours.income,
    Assets: colours.income,
    Spending: colours.spending,
    Liabilities: colours.spending,
    Invested: colours.invested,
    Planned: colours.invested,
    'Net worth': colours.invested,
    Savings: colours.savings,
})[label];

const recolourCharts = () => {
    const colours = themeColours();

    for (const chart of instances.values()) {
        chart.options.scales.x.ticks.color = colours.axis;
        chart.options.scales.y.ticks.color = colours.axis;
        if (chart.options.scales.y.grid.display !== false) chart.options.scales.y.grid.color = colours.grid;
        chart.options.plugins.legend.labels.color = colours.axis;

        for (const dataset of chart.data.datasets) {
            const colour = seriesColour(dataset.label, colours);
            if (!colour) continue;
            dataset.borderColor = colour;
            dataset.backgroundColor = colour;
        }

        chart.update('none');
    }
};

let darkTheme = document.documentElement.classList.contains('dark');
new MutationObserver(() => {
    const nextDarkTheme = document.documentElement.classList.contains('dark');
    if (nextDarkTheme === darkTheme) return;
    darkTheme = nextDarkTheme;
    recolourCharts();
}).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
const destroyChart = (id) => {
    instances.get(id)?.destroy();
    instances.delete(id);
};

const renderChart = (id, config) => {
    const canvas = document.getElementById(id);
    const chart = instances.get(id);

    if (chart && chart.canvas === canvas) {
        // Keep legend choices and only interpolate values for matching months.
        const { labels, datasets } = config.data;
        const samePeriod = labels.length === chart.data.labels.length
            && labels.every((label, index) => label === chart.data.labels[index]);
        chart.data.labels = labels;
        datasets.forEach((dataset, index) => { chart.data.datasets[index].data = dataset.data; });
        chart.update(samePeriod ? 'default' : 'none');
        return;
    }

    destroyChart(id);
    if (!canvas) return;
    config.options.animation = chartAnimation();
    instances.set(id, new Chart(canvas, config));
};

const parseData = (element) => {
    try {
        return JSON.parse(element?.dataset.chartData ?? '{}');
    } catch (error) {
        console.error('Unable to parse chart data', error);
        return null;
    }
};

export const renderDashboardTrend = (chartData = parseData(document.getElementById('dashboardTrendChart'))) => {
    if (!chartData?.labels?.length || !document.getElementById('dashboardTrendChart')) {
        destroyChart('dashboardTrendChart');
        return;
    }

    const colours = themeColours();
    const axisColour = colours.axis;
    const gridColour = colours.grid;

    renderChart('dashboardTrendChart', {
        type: 'line',
        data: {
            labels: chartData.labels,
            datasets: [
                { label: 'Income', data: chartData.income, borderColor: colours.income, backgroundColor: colours.income, tension: 0.35 },
                { label: 'Spending', data: chartData.spending, borderColor: colours.spending, backgroundColor: colours.spending, tension: 0.35 },
                { label: 'Invested', data: chartData.invested, borderColor: colours.invested, backgroundColor: colours.invested, tension: 0.35 },
                { label: 'Savings', data: chartData.savings, borderColor: colours.savings, backgroundColor: colours.savings, tension: 0.35 },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { intersect: false, mode: 'index' },
            scales: {
                x: { ticks: { color: axisColour }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { color: axisColour, callback: (value) => value < 0 ? `−£${Math.abs(value)}` : `£${value}` }, grid: { color: gridColour } },
            },
            plugins: { legend: { position: 'bottom', labels: { color: axisColour, usePointStyle: true, boxWidth: 8 } } },
        },
    });
};

export const renderReportsChart = (chartData = parseData(document.getElementById('incomeVsExpensesChart'))) => {
    if (!chartData?.labels?.length || !document.getElementById('incomeVsExpensesChart')) {
        destroyChart('incomeVsExpensesChart');
        return;
    }

    const colours = themeColours();
    const axisColour = colours.axis;
    const gridColour = colours.grid;

    const points = values => values.map((value, index) =>
        chartData.availableMonths.includes(chartData.labels[index]) ? value : null
    );

    renderChart('incomeVsExpensesChart', {
        type: 'line',
        data: {
            labels: chartData.labels,
            datasets: [
                { label: 'Income', data: points(chartData.income), borderColor: colours.income, backgroundColor: colours.income, tension: 0.3 },
                { label: 'Spending', data: points(chartData.spending), borderColor: colours.spending, backgroundColor: colours.spending, tension: 0.3 },
                { label: 'Invested', data: points(chartData.invested), borderColor: colours.invested, backgroundColor: colours.invested, tension: 0.3 },
                { label: 'Savings', data: points(chartData.savings), borderColor: colours.savings, backgroundColor: colours.savings, tension: 0.3 },
            ],
        },
        options: {
            responsive: true,
            interaction: { intersect: false, mode: 'index' },
            elements: { point: { hitRadius: 12 } },
            onClick(event, _active, chart) {
                const [point] = chart.getElementsAtEventForMode(event, 'nearest', { intersect: true }, false);
                if (!point) return;

                const metric = chart.data.datasets[point.datasetIndex].label.toLowerCase();
                const row = document.querySelector(`#cash-flow-data [data-flow-month="${point.index}"]`);
                row?.querySelector(`[data-flow-metric="${metric}"]`)?.click();
            },
            onHover(event, _active, chart) {
                const hits = chart.getElementsAtEventForMode(event, 'nearest', { intersect: true }, false);
                chart.canvas.style.cursor = hits.length ? 'pointer' : '';
            },
            maintainAspectRatio: false,
            scales: {
                x: { ticks: { color: axisColour }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { color: axisColour, callback: (value) => value < 0 ? `−£${Math.abs(value)}` : `£${value}` }, grid: { color: gridColour } },
            },
            plugins: { legend: { position: 'bottom', labels: { color: axisColour, usePointStyle: true } } },
        },
    });
};

export const renderBudgetChart = (chartData = parseData(document.getElementById('budgetPerformanceChart'))) => {
    if (!chartData?.hasBudgets || !document.getElementById('budgetPerformanceChart')) {
        destroyChart('budgetPerformanceChart');
        return;
    }

    const colours = themeColours();
    const axisColour = colours.axis;
    renderChart('budgetPerformanceChart', {
        type: 'bar',
        data: {
            labels: chartData.labels,
            datasets: [
                { label: 'Planned', data: chartData.planned, backgroundColor: colours.invested, borderRadius: 5 },
                { label: 'Spending', data: chartData.spent, backgroundColor: colours.spending, borderRadius: 5 },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                x: { ticks: { color: axisColour }, grid: { display: false } },
                y: { beginAtZero: true, ticks: { color: axisColour, callback: (value) => `£${value}` }, grid: { display: false } },
            },
            plugins: { legend: { position: 'bottom', labels: { color: axisColour, usePointStyle: true } } },
        },
    });
};

export const renderNetWorthChart = (chartData = parseData(document.getElementById('netWorthChart'))) => {
    const colours = themeColours();
    const axisColour = colours.axis;
    const gridColour = colours.grid;
    const series = [
        { id: 'assetsChart', key: 'assets', label: 'Assets' },
        { id: 'liabilitiesChart', key: 'liabilities', label: 'Liabilities' },
        { id: 'netWorthChart', key: 'netWorth', label: 'Net worth' },
    ];

    for (const { id, key, label } of series) {
        if (!chartData?.labels?.length || !document.getElementById(id)) {
            destroyChart(id);
            continue;
        }

        const colour = seriesColour(label, colours);
        renderChart(id, {
            type: 'line',
            data: {
                labels: chartData.labels,
                datasets: [
                    { label, data: chartData[key], borderColor: colour, backgroundColor: colour, tension: 0.3 },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { intersect: false, mode: 'index' },
                scales: {
                    x: { ticks: { color: axisColour, maxTicksLimit: 3, maxRotation: 0 }, grid: { display: false } },
                    y: { beginAtZero: false, ticks: { color: axisColour, callback: (value) => `${value < 0 ? '−' : ''}£${Math.abs(value).toLocaleString('en-GB')}` }, grid: { color: gridColour } },
                },
                plugins: { legend: { display: false, labels: { color: axisColour } } },
            },
        });
    }
};

export const hydrateCharts = () => {
    for (const id of instances.keys()) {
        if (!document.getElementById(id)) destroyChart(id);
    }

    renderDashboardTrend();
    renderReportsChart();
    renderBudgetChart();
    renderNetWorthChart();
};
