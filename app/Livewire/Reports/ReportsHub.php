<?php

declare(strict_types=1);

namespace App\Livewire\Reports;

use App\Livewire\Concerns\InteractsWithSelectedPeriod;
use App\Models\NetWorthEntry;
use App\Models\Transaction;
use App\Support\CashFlowSeries;
use App\Support\MonthlyFlow;
use App\Support\NetWorthSummary;
use App\Support\ReportComparison;
use App\Support\ReportInsights;
use App\Support\SelectedPeriod;
use App\Support\TransactionReport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Reports')]
class ReportsHub extends Component
{
    use InteractsWithSelectedPeriod;

    public string $range = '12_months';

    public string $transactionMode = 'projected';

    public string $compareWith = 'month';

    /** @var array<string, mixed> */
    #[Locked]
    public array $comparison = [];

    /** @var array<string, mixed>|null */
    private ?array $detail = null;

    /** @var array<string, list<(float|int|string)>> */
    public array $chartData = [];

    /** @var array<string, mixed> */
    public array $netWorthChartData = [];

    /** @var array<string, int|null> */
    public array $insights = [];

    /** @var list<array{category: string, category_id: int, current: int, previous: int, change: int}> */
    public array $categoryChanges = [];

    /** @var array{labels: list<string>, planned: list<float>, spent: list<float>, hasBudgets: bool} */
    public array $budgetData = ['labels' => [], 'planned' => [], 'spent' => [], 'hasBudgets' => false];

    private function userId(): int
    {
        return Auth::user()->id ?? abort(401);
    }

    public function mount(): void
    {
        $this->refreshTransactionReports($this->userId());
    }

    #[On('period-changed')]
    public function updateSelectedPeriod(int $month, int $year): void
    {
        $this->applyPeriod(SelectedPeriod::clamp($month, $year));
        $this->refreshTransactionReports($this->userId());
    }

    public function render(): View
    {
        return view('livewire.reports.hub', [
            'detail' => $this->detail,
            'reportPeriod' => $this->selectedPeriod(),
            'past' => $this->selectedPeriod()->startOfMonth()->endOfMonth()->isPast(),
            'snapshot' => $this->netWorthChartData['labels'] ? NetWorthSummary::forUser($this->userId(), $this->selectedPeriod()->startOfMonth()->endOfMonth()) : null,
            'rangeOptions' => $this->rangeOptions(),
        ]);
    }

    public function updatedCompareWith(): void
    {
        $this->refreshTransactionReports($this->userId());
    }

    public function updatedRange(): void
    {
        $userId = $this->userId();

        if (!array_key_exists($this->range, $this->rangeOptions())) {
            $this->range = '12_months';
        }

        $this->refreshTransactionReports($userId);
    }

    public function updatedTransactionMode(): void
    {
        if (!in_array($this->transactionMode, ['actual', 'projected', 'recorded'], true)) {
            $this->transactionMode = 'projected';
        }

        $this->refreshTransactionReports($this->userId());
    }

    private function refreshTransactionReports(int $userId): void
    {
        $endMonth = $this->selectedPeriod()->startOfMonth();
        if (!$this->selectedPeriod()->isCurrentMonth() && $this->transactionMode === 'actual') {
            $this->transactionMode = 'projected';
        }
        $monthsCount = match ($this->range) {
            '3_months' => 3,
            '6_months' => 6,
            'ytd' => $endMonth->month,
            default => 12,
        };
        $firstMonth = $endMonth->subMonths($monthsCount - 1);
        $transactionStart = $endMonth->subYear();
        $cutoff = $this->transactionMode === 'actual' ? CarbonImmutable::now()->endOfDay() : $endMonth->endOfMonth();
        $transactions = $this->transactionMode === 'recorded'
            ? TransactionReport::recordedForRange($userId, $transactionStart, $cutoff)
            : TransactionReport::projectedForRange($userId, $transactionStart, $cutoff);

        $this->chartData = CashFlowSeries::fromTransactions($transactions, $endMonth, $monthsCount);
        $this->insights = ReportInsights::summary($this->chartData);
        $this->comparison = ReportComparison::build($transactions, $cutoff, $this->transactionMode, $this->compareWith);
        $this->compareWith = $this->comparison['basis'];
        $this->categoryChanges = $this->comparison['changes'];
        $this->chartData['availableMonths'] = array_values(array_intersect($this->chartData['labels'], $this->comparison['availableMonths']));
        unset($this->comparison['changes'], $this->comparison['availableMonths']);
        $this->budgetData = ReportInsights::budgets($userId, $transactions, $endMonth, $monthsCount);
        $this->netWorthChartData = $this->buildNetWorthChartData($userId, $firstMonth, $endMonth);

        $this->dispatch('reports-chart-data', chartData: $this->chartData, budgetData: $this->budgetData, netWorthData: $this->netWorthChartData);
    }

    /** Chart offsets use whole historical months. Comparison links use their displayed cutoff. */
    public function inspect(string $period, string $metric, ?int $categoryId = null): void
    {
        $userId = $this->userId();
        abort_unless(in_array($metric, ['income', 'spending', 'invested', 'savings'], true), 404);
        $through = CarbonImmutable::parse($this->comparison['currentThrough']);
        if ($period === 'previous') {
            $through = CarbonImmutable::parse($this->comparison['previousThrough']);
        } elseif ($period !== 'current') {
            abort_unless(in_array($period, array_map(strval(...), range(0, 11)), true), 404);
            if ($period !== '0') {
                $through = $through->startOfMonth()->subMonths((int) $period)->endOfMonth();
            }
        }
        $rows = $this->transactionMode === 'recorded'
            ? TransactionReport::recordedForRange($userId, $through->startOfMonth(), $through)
            : TransactionReport::projectedForRange($userId, $through->startOfMonth(), $through);
        $entries = $rows->filter(static function (Transaction $row) use ($metric, $categoryId): bool {
            $bucket = MonthlyFlow::metric($row);

            return $bucket !== null && ($metric === 'savings' || $metric === $bucket)
                && ($categoryId === null || ReportInsights::categoryId($row) === $categoryId);
        })->sortByDesc('date');

        $this->detail = [
            'label' => ReportComparison::label($through),
            'metric' => $metric,
            'category' => $categoryId === null ? null : ReportInsights::categoryName($entries->first()),
            'entries' => $entries,
            'totals' => MonthlyFlow::totals($entries),
        ];
        $this->dispatch('report-detail-open');
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildNetWorthChartData(int $userId, CarbonImmutable $firstMonth, CarbonImmutable $endMonth): array
    {
        $entries = NetWorthEntry::where('user_id', $userId)
            ->whereDate('date', '>=', $firstMonth)
            ->whereDate('date', '<=', min($endMonth->endOfMonth()->toDateString(), today()->toDateString()))
            ->orderBy('date')
            ->get();

        return [
            'labels' => $entries->pluck('date')->map(fn ($date) => $date->format('j M Y'))->all(),
            'netWorth' => $entries->pluck('net_worth')->map(fn ($value): float => (float) $value)->all(),
            'assets' => $entries->pluck('assets')->map(fn ($value): float => (float) $value)->all(),
            'liabilities' => $entries->pluck('liabilities')->map(fn ($value): float => (float) $value)->all(),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function rangeOptions(): array
    {
        return [
            '3_months' => 'Last 3 Months',
            '6_months' => 'Last 6 Months',
            '12_months' => 'Last 12 Months',
            'ytd' => 'Year to Date',
        ];
    }
}
