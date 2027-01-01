<?php

declare(strict_types=1);

use App\Models\BankStatementImport;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ImportedTransaction;
use App\Models\NetWorthEntry;
use App\Models\Note;
use App\Models\Transaction;
use App\Models\User;
use Pest\Browser\Api\PendingAwaitablePage;

function loginForBrowserTest(User $user): PendingAwaitablePage
{
    $pendingAwaitablePage = visit('/login');
    $pendingAwaitablePage->type('input[type="email"]', $user->email)
        ->type('input[type="password"]', 'password')
        ->click('@login-button')
        ->assertPathIs('/dashboard');

    return $pendingAwaitablePage;
}

it('reviews rejected CSV records and pages without losing selection', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $import = BankStatementImport::factory()->for($user)->parsed()->create(['rejected_rows' => [4 => 'Invalid date']]);
    ImportedTransaction::factory(26)->for($import)->create(['date' => '2026-11-01', 'amount' => '1.25']);

    $page = loginForBrowserTest($user)
        ->navigate('/statements/review/' . $import->id)
        ->resize($width, 844)
        ->click('1 CSV row rejected')
        ->assertSee('Row 4 · Invalid date')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(filename: 'rejected-rows-' . $width)
        ->click('Select visible')
        ->assertSee('25 selected')
        ->click('Next')
        ->assertSee('Page 2 of 2')
        ->assertSee('25 selected')
        ->assertScript('document.querySelectorAll("[data-import-row]").length', 1)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true);
    $page->screenshot(filename: 'statement-pages-' . $width)
        ->click('Previous')
        ->assertSee('Page 1 of 2')
        ->assertSee('Deselect visible');
})->with([1440, 390]);

it('reviews statement rows with clear selection and import scope', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $category = Category::factory()->for($user)->expense()->create(['name' => 'Groceries']);
    $import = BankStatementImport::factory()->for($user)->parsed()->create(['original_filename' => 'October statement.csv']);
    $expense = ImportedTransaction::factory()->for($import, 'bankStatementImport')->create([
        'description' => 'NEIGHBOURHOOD MARKET', 'amount' => -46.80,
    ]);
    ImportedTransaction::factory()->for($import, 'bankStatementImport')->create([
        'description' => 'CLIENT INVOICE', 'amount' => 325,
    ]);
    $possibleMatches = ImportedTransaction::factory()->for($import, 'bankStatementImport')->count(2)->create([
        'description' => 'COFFEE KIOSK', 'amount' => -8.50, 'date' => today(), 'hash' => 'possible-match',
    ]);
    ImportedTransaction::factory()->for($import, 'bankStatementImport')->duplicate()->create([
        'description' => 'LOCAL BOOKSHOP', 'amount' => -28.75,
    ]);

    $webpage = loginForBrowserTest($user)
        ->navigate('/statements/review/' . $import->id)
        ->resize($width, $width === 390 ? 844 : 1000)
        ->assertSee('Review statement')
        ->assertSee('−£46.80')
        ->assertSee('+£325.00')
        ->assertSee('Checkboxes are for bulk actions only.')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(filename: 'statement-review-' . $width . '-light');
    $webpage->script('window.Flux.appearance = "dark"');
    $webpage->screenshot(filename: 'statement-review-' . $width . '-dark');

    if ($width === 390) {
        $webpage->assertVisible('#review-filter')
            ->assertSee('5 transactions · 4 to import · 1 duplicate')
            ->assertSee('£261.20')
            ->assertScript('document.querySelector("[data-import-row]").getBoundingClientRect().top < 600', true)
            ->click('Statement details')->assertSee('Net amount excludes skipped duplicates.')
            ->click('Statement details');
    } else {
        $webpage->assertVisible('[data-review-filter="all"]')->assertSee('Total transactions');
    }

    $webpage->click('Select visible')
        ->assertSee('4 selected')
        ->assertDisabled('#bulk-import-category');

    if ($width === 390) {
        $webpage->assertSee('Import all 4')
            ->click('[data-bulk-jump]')
            ->assertScript('document.activeElement.id', 'bulk-actions');
    }

    $webpage->click('Deselect visible')
        ->assertDontSee('4 selected')
        ->assertSeeIn('[data-included-matches]', '2 possible matches included');

    if ($width === 390) {
        $webpage->click('[data-included-matches]')
            ->assertSelected('#review-filter', 'possible')
            ->assertScript('document.activeElement.matches("[data-import-row]")', true);
    } else {
        $webpage->click('[data-review-filter="possible"]');
    }

    $webpage->assertSee('Showing 2 of 5 transactions')
        ->assertScript(<<<'JS'
            (() => {
                const rows = [...document.querySelectorAll('[data-import-row] input[type="checkbox"]')];
                const labels = rows.map(row => row.getAttribute('aria-label'));
                return new Set(labels).size === 2 && labels.every(label => label.includes('COFFEE KIOSK') && label.includes('−£8.50'));
            })()
            JS, true)
        ->click('Select visible')
        ->assertSee('2 selected')
        ->select('#bulk-import-category', '')
        ->assertSee('2 selected')
        ->assertNoJavaScriptErrors()
        ->select('#bulk-import-category', (string) $category->id)
        ->assertSee('Category assigned to 2 transactions.')
        ->assertDontSee('2 selected')
        ->click('[data-import-trigger]')
        ->assertSee('Import 4 transactions?')
        ->assertSee('2 possible matching entries will be included.')
        ->click('Back to review');

    if ($width === 390) {
        $webpage->select('#review-filter', 'all');
    } else {
        $webpage->click('[data-review-filter="all"]');
    }

    $webpage->click('[data-import-row="' . $expense->id . '"] button[wire\\:click^="editTransaction"]')
        ->assertSee('Save or cancel your changes before continuing.')
        ->assertDisabled('[data-import-trigger]')
        ->type('#edit-description-' . $expense->id, 'Updated market')
        ->click('Save changes')
        ->assertSee('UPDATED MARKET')
        ->assertEnabled('[data-import-trigger]')
        ->assertNoJavaScriptErrors();

    expect($expense->fresh()?->description)->toBe('UPDATED MARKET');
    expect($possibleMatches->fresh()->pluck('category_id')->all())->toBe([$category->id, $category->id]);
    expect(Transaction::forUser($user->id)->count())->toBe(0);
})->with([1440, 390]);

it('logs in and follows Livewire navigation between the main pages', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();

    loginForBrowserTest($user)
        ->click('Transactions')
        ->assertPathIs('/transactions')
        ->assertSee('Search transactions')
        ->click('Reports')
        ->assertPathIs('/reports')
        ->assertSee('Cash flow over time')
        ->assertNoJavaScriptErrors();
});

it('keeps page actions beside the title and the shared snapshot date above the figures', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    NetWorthEntry::factory()->for($user)->create(['date' => today()->subMonthNoOverflow(), 'assets' => 6800, 'liabilities' => 1350, 'net_worth' => 5450]);
    NetWorthEntry::factory()->for($user)->create(['date' => today(), 'assets' => 7000, 'liabilities' => 1234, 'net_worth' => 5766]);
    $travel = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
    Category::factory()->subcategoryOf($travel)->create(['name' => 'Rail']);
    $fund = Category::factory()->for($user)->expense()->create(['name' => 'Pension', 'expense_treatment' => Category::TREATMENT_INVESTMENT]);
    $saving = Category::factory()->for($user)->expense()->create(['name' => 'Rainy day', 'expense_treatment' => Category::TREATMENT_SAVING]);
    Budget::factory()->for($user)->for($travel)->create(['amount' => 65]);
    Budget::factory()->for($user)->for($fund)->create(['amount' => 200]);
    $user->transactions()->createMany([
        ['date' => today(), 'type' => 'income', 'description' => 'Salary', 'amount' => 3500],
        ['date' => today(), 'type' => 'expense', 'description' => 'Train', 'amount' => 55, 'category_id' => $travel->id],
        ['date' => today(), 'type' => 'expense', 'description' => 'Pension', 'amount' => 120, 'category_id' => $fund->id],
        ['date' => today(), 'type' => 'expense', 'description' => 'Reserve', 'amount' => 250, 'category_id' => $saving->id],
    ]);
    $user->plannedPayments()->create(['name' => 'Renewal', 'amount' => 42, 'first_due_on' => today(), 'frequency' => 'quarterly']);
    $page = loginForBrowserTest($user)->resize($width, 900);
    $page->script('window.Flux.appearance = "dark"');
    $page->assertSee('£3,325.00')->assertVisible('[aria-label="Monthly summary"].finance-panel')
        ->assertScript(<<<'JS'
            (() => {
                const projected = document.querySelector('.monthly-remainder');
                const actual = projected.nextElementSibling.querySelector('.text-finance-savings');
                return actual !== null && getComputedStyle(projected).color === getComputedStyle(actual).color;
            })()
            JS, true)
        ->screenshotElement('[aria-label="Monthly summary"]', 'dashboard-summary-' . $width);

    foreach (['dashboard', 'transactions', 'budgets', 'reports', 'categories', 'net-worth'] as $route) {
        if ($route !== 'dashboard') {
            $page->navigate('/' . $route);
        }
        if ($route === 'dashboard' || $route === 'transactions') {
            $page->assertSeeIn('header [data-new-transaction]', '+ New transaction');
        }
        if ($route !== 'reports') {
            $page->assertVisible('header .app-button-primary')
                ->assertScript(<<<'JS'
                    (() => {
                        const header = document.querySelector('.app-page-header');
                        const heading = header.querySelector('h1').getBoundingClientRect();
                        const action = header.querySelector('.app-button-primary').getBoundingClientRect();
                        return Math.abs(heading.top + heading.height / 2 - action.top - action.height / 2) < 2 &&
                            action.left - heading.right >= 12 && Math.abs(header.getBoundingClientRect().right - action.right) < 2;
                    })()
                    JS, true);
        }

        if (in_array($route, ['dashboard', 'transactions', 'budgets', 'reports'], true)) {
            $page->assertScript(<<<'JS'
                (() => {
                    const header = document.querySelector('.app-page-header');
                    const title = header.querySelector('h1').getBoundingClientRect();
                    const period = header.querySelector('[aria-label="Previous month"]').getBoundingClientRect();
                    return Math.abs(period.left - title.left) < 2 && period.top >= title.bottom + 12 &&
                        Math.abs(period.top - header.getBoundingClientRect().top - (innerWidth < 640 ? 56 : 60)) < 2;
                })()
                JS, true);
        }
        $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
            ->assertNoJavaScriptErrors();

        if (in_array($route, ['dashboard', 'budgets'], true)) {
            $page->assertScript(<<<'JS'
                (() => {
                    const bars = [...document.querySelectorAll('[role="progressbar"]')].filter(bar => bar.offsetWidth);
                    return bars.length > 0 && bars.every(bar => {
                        const fill = bar.firstElementChild;
                        const expected = bar.getBoundingClientRect().width * Number(bar.getAttribute('aria-valuenow')) / 100;
                        return fill.offsetWidth === bar.offsetWidth && Math.abs(fill.getBoundingClientRect().width - expected) < 0.1;
                    });
                })()
                JS, true);
        }

        if ($route === 'transactions') {
            $page->assertSee('£120.00')->assertSee('£250.00')
                ->assertScript(<<<'JS'
                    (() => {
                        const amounts = [...document.querySelectorAll('.finance-ink')].filter(node => node.offsetWidth);
                        return amounts.length === 4 && new Set(amounts.map(node => getComputedStyle(node).color)).size === 4;
                    })()
                    JS, true);
        } elseif ($route === 'budgets') {
            $page->assertVisible('[data-finance="invested"].finance-panel')
                ->assertScript(<<<'JS'
                    (() => {
                        const limits = [...document.querySelectorAll('.finance-panel h2 + span')];
                        const copy = document.querySelector('[data-budget-controls] button').getBoundingClientRect();
                        const filter = document.querySelector('[data-budget-controls] select').getBoundingClientRect();
                        return Math.abs(copy.top + copy.height / 2 - filter.top - filter.height / 2) < 2 &&
                            copy.right + 8 <= filter.left && limits.length === 2 &&
                            limits.every(limit => Number(getComputedStyle(limit).fontWeight) >= 500);
                    })()
                    JS, true);
        } elseif ($route === 'reports') {
            $page->assertScript(<<<'JS'
                (() => {
                    const header = document.querySelector('.app-page-header');
                    const title = header.querySelector('h1').getBoundingClientRect();
                    const month = header.querySelector('[aria-label="Month"]').getBoundingClientRect();
                    const range = header.querySelector('#report-range').getBoundingClientRect();
                    const mode = header.querySelector('#report-mode').getBoundingClientRect();
                    if (innerWidth < 640) return range.top > month.bottom && mode.top > month.bottom;
                    const aligned = field => Math.abs(field.top + field.height / 2 - title.top - title.height / 2) < 2;
                    return aligned(range) && aligned(mode) && range.left > title.right + 12 &&
                        Math.abs(mode.right - header.getBoundingClientRect().right) < 2;
                })()
                JS, true);
        } elseif ($route === 'categories') {
            $page->assertSeeIn('.finance-tag[data-finance="savings"]', 'Saving')
                ->assertScript(<<<'JS'
                    (() => {
                        const child = document.querySelector('[aria-label="Edit category Rail"]').closest('li');
                        const parent = child.closest('ul').previousElementSibling;
                        return parent.offsetHeight <= 76 && child.offsetHeight <= 70 &&
                            [parent, child].every(row => row.querySelector('a').offsetHeight >= 40 &&
                                [...row.querySelectorAll('button')].every(button => button.offsetHeight >= (innerWidth < 640 ? 44 : 36)));
                    })()
                    JS, true);
        }
        $page->screenshot(filename: $route . '-overview-' . $width);
    }

    $page->assertSee('Latest snapshot · ' . today()->format('j M Y'))->assertSee('£5,766.00')
        ->assertSeeIn('[data-change="assets"]', '+£200.00 (+2.94%)')
        ->assertSeeIn('[data-change="liabilities"].text-finance-positive', '−£116.00 (−8.59%)');
    if ($width === 1440) {
        $page->assertScript(<<<'JS'
            (() => {
                const table = document.querySelector('[data-flux-main] table');
                return [table.tHead.rows[0], table.tBodies[0].rows[0]].every(row =>
                    [...row.cells].slice(1, 4).every(cell => getComputedStyle(cell).textAlign === 'right'));
            })()
            JS, true);
    } else {
        $page->assertScript('document.querySelector("article").offsetHeight <= 125', true)
            ->click('article:first-child button:has-text("Show details")')
            ->assertSee('Hide details')
            ->click('Hide details');
    }
    $menu = $width === 1440 ? 'tbody tr:first-child [data-payment-menu]' : 'article:first-child [data-payment-menu]';
    $page->navigate('/upcoming-payments')->assertSee('Renewal')->assertSee('£42.00')
        ->assertSeeIn($menu, 'More')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertScript(<<<'JS'
            (() => {
                const bars = [...document.querySelectorAll('[data-payment-actions]')].filter(bar => bar.offsetWidth);
                const menus = bars.map(bar => bar.querySelector('[data-payment-menu]').getBoundingClientRect());
                const centres = bars.map(bar => {
                    const action = bar.firstElementChild.getBoundingClientRect();
                    return action.left + action.width / 2;
                });
                return bars.length > 1 && bars.every(bar => bar.offsetHeight === bars[0].offsetHeight) &&
                    menus.every(menu => menu.right === menus[0].right) &&
                    centres.every(centre => Math.abs(centre - centres[0]) < 1);
            })()
            JS, true)
        ->screenshot(filename: 'upcoming-' . $width);

    if ($width === 1440) {
        foreach ([1024, 1440] as $desktopWidth) {
            $page->resize($desktopWidth, 900)
                ->assertScript('document.querySelector(".app-page-header p span").getClientRects().length', 1)
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true);
        }
    }

    $page->click($menu)
        ->assertAttribute($menu, 'aria-expanded', 'true')
        ->click('[role="menuitem"]:visible:has-text("Record transaction")')->assertVisible('#paid-amount')
        ->click('dialog[open] button:has-text("Cancel")')
        ->click('[data-payment-actions]:visible button:has-text("Mark done")')
        ->assertSee('Payment marked done.')
        ->click('header [aria-keyshortcuts="N"]')
        ->assertVisible('#plan-name')->click('dialog[open] button:has-text("Cancel")')
        ->assertDontSee('Payment marked done.')
        ->click('button:has-text("Undo")')
        ->assertSee('Payment plan restored.')
        ->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('saves and clears one dashboard notepad without refreshing charts', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $pendingAwaitablePage = loginForBrowserTest($user);
    $pendingAwaitablePage->script('window.noteChartRefreshes = 0; window.Livewire.on("dashboard-trend-updated", () => window.noteChartRefreshes++)');
    $pendingAwaitablePage->type('#dashboard-note-body', "Compare renewal quotes\nCall the bank")
        ->assertSee('Unsaved changes')
        ->click('button:has-text("Save note")')
        ->assertSee('Note saved.')
        ->assertDontSee('Unsaved changes')
        ->assertScript('window.noteChartRefreshes', 0);

    expect($user->note()->sole()->body)->toBe("Compare renewal quotes\nCall the bank");
    $pendingAwaitablePage->type('#dashboard-note-body', 'Call the bank tomorrow')
        ->assertSee('Unsaved changes')
        ->assertDontSee('Note saved.')
        ->click('button:has-text("Save note")')
        ->assertSee('Note saved.')
        ->assertDontSee('Unsaved changes')
        ->assertScript('document.querySelector("#dashboard-note-body").defaultValue', 'Call the bank tomorrow')
        ->assertScript('window.noteChartRefreshes', 0);
    expect($user->note()->count())->toBe(1);
    expect($user->note()->sole()->body)->toBe('Call the bank tomorrow');

    $pendingAwaitablePage->click('#dashboard-note-body')
        ->keys('#dashboard-note-body', ['ControlOrMeta+a', 'Backspace'])
        ->assertValue('#dashboard-note-body', '')
        ->assertSee('Unsaved changes')
        ->click('button:has-text("Save note")')
        ->assertSee('Note cleared.')
        ->assertValue('#dashboard-note-body', '')
        ->assertScript('window.noteChartRefreshes', 0)
        ->assertNoJavaScriptErrors();
    expect(Note::where('user_id', $user->id)->exists())->toBeFalse();
});

it('keeps the notepad below payments and usable on small screens', function (int $width, bool $dark): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $body = "Remember to compare renewal quotes.\nCall the bank before Friday.\n" . str_repeat('LongReminder', 150);
    $user->note()->create(['body' => $body]);

    $webpage = loginForBrowserTest($user)->resize($width, 900);
    $webpage->script($dark ? 'window.Flux.appearance = "dark"' : 'window.Flux.appearance = "light"');
    $webpage->assertScript('document.documentElement.classList.contains("dark")', $dark)
        ->type('#dashboard-note-body', $body . "\nUnsaved thought")
        ->click('button[aria-label="Previous month"]')
        ->assertSelected('select[aria-label="Month"]', now()->subMonthNoOverflow()->format('n'))
        ->assertSelected('select[aria-label="Year"]', now()->subMonthNoOverflow()->format('Y'))
        ->assertVisible('[aria-label="' . now()->subMonthNoOverflow()->format('F Y') . ' overview"]')
        ->assertValue('#dashboard-note-body', $body . "\nUnsaved thought")
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertScript(<<<'JS'
            (() => {
                const card = name => document.querySelector(`section[aria-labelledby="dashboard-${name}-heading"]`).getBoundingClientRect();
                const notes = card('notes');
                const payments = card('upcoming');
                const activity = card('activity');
                const attention = card('attention');

                if (window.innerWidth < 768) {
                    return attention.bottom < payments.top && payments.bottom < activity.top && activity.bottom < notes.top;
                }

                const gap = activity.top - attention.bottom;
                return gap > 0 && Math.abs(notes.top - payments.bottom - gap) < 1
                    && Math.abs(notes.left - payments.left) < 1 && activity.right < notes.left;
            })()
            JS, true)
        ->assertScript('(() => { const note = document.querySelector("#dashboard-note-body"); return note.scrollWidth <= note.clientWidth; })()', true)
        ->assertScript('document.querySelector("section[aria-labelledby=dashboard-notes-heading] button").innerText.trim()', 'Save note');
    $webpage->script('document.querySelector("#dashboard-note-body").scrollTop = 0');
    $webpage->screenshotElement('div.grid:has(> section[aria-labelledby="dashboard-attention-heading"])', 'notepad-' . $width . '-' . ($dark ? 'dark' : 'light'))
        ->click('#dashboard-note-body')
        ->keys('#dashboard-note-body', 'Tab')
        ->assertScript('document.activeElement?.innerText?.trim()', 'Save note')
        ->keys('button:has-text("Save note")', 'Enter')
        ->assertSee('Note saved.')
        ->assertNoJavaScriptErrors();
})->with([[1440, false], [1440, true], [390, false], [390, true]]);

it('keeps transaction fields at least 16px in both orientations to prevent iPhone focus zoom', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $webpage = loginForBrowserTest($user)
        ->resize(402, 874)
        ->assertSeeIn('[data-new-transaction]', '+ New transaction')
        ->click('[data-new-transaction]')
        ->assertVisible('#transaction-amount')
        ->click('Repeat this transaction')
        ->assertVisible('#transaction-frequency')
        ->click('Set an end date')
        ->assertVisible('#transaction-recurrence-end');

    // The computed font size is the part of Safari's focus zoom behaviour we can test in Chromium.
    foreach ([[402, 874], [874, 402]] as [$width, $height]) {
        $webpage->resize($width, $height)
            ->assertScript(<<<'JS'
                ['amount', 'direction', 'date', 'category', 'description', 'frequency', 'recurrence-end', 'search']
                    .every(name => parseFloat(getComputedStyle(document.getElementById('transaction-' + name)).fontSize) >= 16)
                JS, true)
            ->assertScript('document.querySelector("dialog[open]").scrollWidth <= document.querySelector("dialog[open]").clientWidth', true);
    }

    $webpage->resize(1440, 900)
        ->assertScript('getComputedStyle(document.querySelector("#transaction-amount")).fontSize', '14px')
        ->assertNoJavaScriptErrors();
});

it('shows focused validation and saves a transaction from its modal', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $webpage = loginForBrowserTest($user)
        ->assertSeeIn('[data-new-transaction]', '+ New transaction')
        ->click('[data-new-transaction]')
        ->assertPathIs('/transactions')
        ->assertVisible('dialog[open]');

    $webpage->click('dialog[open] button[type="submit"]')
        ->assertVisible('dialog[open] [data-action-error]')
        ->assertScript('document.activeElement?.hasAttribute("data-action-error")', true);

    $webpage->type('#transaction-amount', '42.50')
        ->type('#transaction-description', 'Browser test groceries')
        ->click('dialog[open] button[type="submit"]')
        ->assertMissing('dialog[open]')
        ->assertSeeIn('[data-action-feedback]', 'Transaction saved successfully.')
        ->click('[data-action-feedback] button:has-text("View saved entry")')
        ->assertMissing('[data-action-feedback]')
        ->assertScript('document.activeElement.matches("[data-saved-row]") && document.activeElement.textContent.includes("Browser test groceries")', true)
        ->assertNoJavaScriptErrors();

    expect(Transaction::query()->where('user_id', $user->id)->where('description', 'Browser test groceries')->where('amount', 42.50)->exists())->toBeTrue();
});

it('opens a new transaction from the dashboard shortcut', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    loginForBrowserTest($user)->keys('[data-new-transaction]', 'n')
        ->assertPathIs('/transactions')->assertVisible('#transaction-amount')
        ->assertScript('document.activeElement.id', 'transaction-amount')
        ->assertNoJavaScriptErrors();
});

it('keeps the current appearance during both page swaps and history restores', function (): void {
    $page = loginForBrowserTest(User::factory()->withoutTwoFactor()->create())->resize(1440, 900);
    $page->script(<<<'JS'
        window.Flux.appearance = 'dark';
        window.swapThemes = [];
        window.periodFades = [];
        // Force layout as soon as the new controls are inserted, before the theme is restored.
        document.addEventListener('livewire:navigating', event => {
            event.detail.onSwap(() => document.querySelector('.app-period-select').getBoundingClientRect());
        }, { capture: true });
        document.addEventListener('livewire:navigating', event => {
            event.detail.onSwap(() => window.swapThemes.push(document.documentElement.classList.contains('dark')));
        });
        document.addEventListener('transitionrun', event => {
            if (event.target.matches('.app-period-select') && ['color', 'background-color'].includes(event.propertyName)) {
                window.periodFades.push(event.propertyName);
            }
        });
        JS);
    $month = today()->startOfMonth()->subMonth();
    $year = today()->year - 1;
    $searchPeriod = 'document.querySelector("#transaction-search-scope").selectedOptions[0].label';
    $page->assertScript('document.documentElement.classList.contains("dark")', true)
        ->click('Transactions')->assertPathIs('/transactions')
        ->assertScript('window.swapThemes[0]', true)
        ->select('select[aria-label="Month"]', $month->format('n'))
        ->assertScript($searchPeriod, $month->format('F') . ' ' . today()->year)
        ->select('select[aria-label="Year"]', (string) $year)
        ->assertScript($searchPeriod, $month->format('F') . ' ' . $year);
    $page->script('window.Flux.appearance = "light"');
    $page->assertScript('document.documentElement.classList.contains("dark")', false)
        ->back()->assertPathIs('/dashboard')
        ->assertScript('window.swapThemes[1]', false)
        ->assertScript('window.periodFades.length', 0)
        ->assertNoJavaScriptErrors();
});

it('saves an explicit ledger confirmation with a net worth snapshot', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    loginForBrowserTest($user)->navigate('/net-worth')
        ->keys('header [aria-keyshortcuts="N"]', 'n')
        ->type('input[aria-label="New asset name"]', 'Cash')
        ->type('input[aria-label="New asset amount in pounds"]', '100')
        ->click('dialog[open] [data-flux-checkbox]')
        ->click('dialog[open] button[type="submit"]')
        ->assertSee('Latest snapshot')
        ->assertNoJavaScriptErrors();

    expect($user->netWorthEntries()->sole()->ledger_confirmed)->toBeTrue();
});

it('uses N for the current page create action and leaves an open form alone', function (): void {
    $page = loginForBrowserTest(User::factory()->withoutTwoFactor()->create());
    $page->script('window.Flux.appearance = "dark"');
    foreach ([
        '/transactions' => '#transaction-amount',
        '/budgets' => '#budget-amount',
        '/categories' => '#category-name',
        '/net-worth' => '#networth-snapshot-date',
        '/upcoming-payments' => '#plan-name',
        '/statements/bank-profiles' => '#profile-name',
    ] as $route => $field) {
        $page->navigate($route)
            ->keys('header [aria-keyshortcuts="N"]', 'n')
            ->assertVisible($field)
            ->assertScript('document.querySelectorAll("dialog[open]").length', 1)
            ->assertScript(<<<'JS'
                (() => {
                    const dialog = document.querySelector('dialog[open]');
                    const actions = dialog.querySelector('.app-form-actions');
                    return document.documentElement.classList.contains('dark') &&
                        getComputedStyle(actions).backgroundColor === getComputedStyle(dialog).backgroundColor;
                })()
                JS, true)
            ->assertNoJavaScriptErrors();
    }
    $page->type('#profile-name', 'New bank')
        ->assertValue('#profile-name', 'New bank')
        ->assertScript('document.querySelectorAll("dialog[open]").length', 1);
    $page->navigate('/reports')->assertMissing('header [aria-keyshortcuts="N"]');
});

it('opens quick entry from the keyboard and offers categories without overriding a choice', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $food = Category::factory()->for($user)->expense()->create(['name' => 'Groceries']);
    $travel = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
    Category::factory()->subcategoryOf($travel)->create(['name' => 'Rail']);
    Transaction::factory()->for($user)->for($food)->create(['type' => 'expense', 'description' => 'Corner shop', 'date' => today()]);
    $page = loginForBrowserTest($user)->click('Transactions')->resize(1440, 900)
        ->select('select[aria-label="Category filter"]', (string) $travel->id)
        ->assertSee('No transactions found for this period with the active filters.')
        ->keys('[data-new-transaction]', 'n')->assertVisible('#transaction-amount')
        ->assertScript('document.activeElement.id', 'transaction-amount')
        ->assertSelected('#transaction-category', (string) $travel->id)
        ->type('#transaction-amount', '7.50')
        ->type('#transaction-description', 'Corner shop')
        ->assertSee('Suggested')
        ->assertSelected('#transaction-category', (string) $travel->id)
        ->assertScript(<<<'JS'
            (() => {
                const dialog = document.querySelector('dialog[open]');
                const submit = dialog.querySelector('button[type="submit"]').getBoundingClientRect();
                return dialog.scrollHeight <= dialog.clientHeight && submit.bottom <= dialog.getBoundingClientRect().bottom;
            })()
            JS, true)
        ->screenshot(filename: 'transaction-suggestion')
        ->click('dialog[open] button:has-text("Groceries")')
        ->assertSelected('#transaction-category', (string) $food->id);

    $page->click('dialog[open] button[type="submit"]')
        ->assertSee('Transaction saved successfully.')->assertMissing('dialog[open]')
        ->click('button:has-text("View saved entry")')
        ->assertScript('document.activeElement.matches("[data-saved-row]")', true)
        ->click('Back to previous results')
        ->assertSelected('select[aria-label="Category filter"]', (string) $travel->id)
        ->assertScript('document.activeElement.matches("[data-results-count]")', true)
        ->type('#transaction-search', 'n')->assertMissing('dialog[open]')
        ->assertMissing('[data-action-feedback]')
        ->assertScript('document.activeElement.id', 'transaction-search')
        ->assertNoJavaScriptErrors();

    expect($user->transactions()->where('amount', '7.50')->sole()->category_id)->toBe($food->id);
});

it('keeps amounts and row actions visible when searching the selected month', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $travel = Category::factory()->for($user)->expense()->create(['name' => 'Rail']);
    $user->transactions()->create([
        'date' => today(), 'type' => 'expense', 'amount' => 12, 'description' => 'Station shop', 'category_id' => $travel->id,
    ]);
    $user->transactions()->create(['date' => today(), 'type' => 'income', 'amount' => 30, 'description' => 'Station refund']);

    $page = loginForBrowserTest($user)->click('Transactions')->resize($width, 900)
        ->assertSee('Station shop')->assertSee('£12.00')->assertSee('£30.00')
        ->assertDontSee('Duplicate')
        ->assertScript(<<<'JS'
            ['£12.00', '£30.00'].every(amount => [...document.querySelectorAll('tbody td.tabular-nums, article .tabular-nums')]
                .some(cell => cell.textContent.includes(amount) && cell.checkVisibility() && cell.getBoundingClientRect().right <= innerWidth))
            JS, true)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(filename: 'transaction-ledger-' . $width);

    if ($width === 390) {
        $page->assertScript('document.querySelector("[data-ledger-menu]").closest("article").offsetHeight < 105', true)
            ->assertScript('document.querySelector("[data-ledger-menu]").offsetHeight >= 44', true)
            ->click('article:first-child [data-ledger-menu]')
            ->assertSee('Delete')
            ->click('[role="menuitem"]:visible:has-text("Edit")')
            ->assertVisible('#transaction-amount')
            ->click('dialog[open] button:has-text("Cancel")');
    } else {
        $page->assertSee('Edit')->assertSee('Delete');
    }

    $page->select('#transaction-search-scope', 'month')->type('#transaction-search', 'Station')
        ->assertSee('2 results')->assertSee('including scheduled entries')
        ->assertSee('£12.00')->assertSee('£30.00')->assertNoJavaScriptErrors();
})->with([390, 1440]);

it('searches historical occurrences and applies the type filter', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    Transaction::factory()->for($user)->create(['description' => 'Browser test salary', 'type' => Transaction::TYPE_INCOME, 'date' => now()]);
    Transaction::factory()->for($user)->recurring('weekly')->create(['description' => 'Browser test rent', 'type' => Transaction::TYPE_EXPENSE, 'date' => today()->subWeeks(2)]);
    Transaction::factory()->for($user)->create(['description' => 'Browser test future', 'date' => today()->addDay()]);

    $webpage = loginForBrowserTest($user)
        ->click('Transactions')
        ->resize($width, 900)
        ->select('#transaction-search-scope', 'history')
        ->type('#transaction-search', 'Browser test')
        ->assertSee('4 results')
        ->assertSee('Browser test salary')
        ->assertSee('Browser test rent')
        ->assertSee('Recurring occurrence')
        ->assertDontSee('Browser test future')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->screenshot(filename: 'transaction-history-' . $width);

    if ($width < 640) {
        $webpage->click('article:has-text("Browser test rent") [data-ledger-menu] >> nth=0')
            ->click('[role="menuitem"]:visible:has-text("Edit occurrence")')
            ->assertSelected('#transaction-edit-scope', 'only')
            ->assertSee('This payment becomes a separate entry.')
            ->click('dialog[open] button:has-text("Cancel")')
            ->assertScript('document.getElementById("ledger-filters").offsetHeight === 0', true)
            ->click('[data-toggle-filters]');
    }

    $webpage->select('select[aria-label="Transaction type filter"]', Transaction::TYPE_INCOME)
        ->assertSee('1 result')
        ->assertSee('Browser test salary')
        ->assertDontSee('Browser test rent')
        ->select('#transaction-search-scope', 'month')
        ->assertSee('including scheduled entries')
        ->assertValue('#transaction-search', 'Browser test')
        ->assertSelected('select[aria-label="Transaction type filter"]', Transaction::TYPE_INCOME)
        ->assertSee('Browser test salary')
        ->assertNoJavaScriptErrors();
})->with([390, 1440]);

it('updates report totals and separate net worth charts when the range changes', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    Transaction::factory()->for($user)->create(['type' => Transaction::TYPE_INCOME, 'amount' => 100, 'date' => now()->startOfMonth()]);
    Transaction::factory()->for($user)->create(['type' => Transaction::TYPE_INCOME, 'amount' => 400, 'date' => now()->subMonths(4)->startOfMonth()]);
    foreach (range(1, 6) as $index) {
        $category = Category::factory()->for($user)->expense()->create(['name' => 'Spending category ' . $index]);
        Transaction::factory()->for($user)->for($category)->create(['type' => Transaction::TYPE_EXPENSE, 'amount' => 10, 'date' => today()]);
        if ($index === 1) {
            Budget::factory()->for($user)->for($category)->create(['amount' => 100]);
        }
    }

    foreach ([6 => [50000, 10000], 5 => [51000, 9500], 4 => [52000, 9000]] as $monthsAgo => [$assets, $liabilities]) {
        NetWorthEntry::factory()->for($user)->create([
            'date' => today()->startOfMonth()->subMonths($monthsAgo),
            'assets' => $assets, 'liabilities' => $liabilities, 'net_worth' => $assets - $liabilities,
        ]);
    }

    $webpage = loginForBrowserTest($user)->resize($width, 1000)
        ->assertVisible('#dashboardTrendChart')
        ->assertScript(<<<'JS'
            (() => {
                const trend = document.querySelector('[aria-labelledby="dashboard-trend-heading"]');
                const spending = document.querySelector('section[aria-labelledby="dashboard-spending-heading"]');
                const rows = [...spending.querySelectorAll('tbody tr')].filter(row => row.offsetHeight);
                const bottom = trend.getBoundingClientRect().bottom;
                const gap = bottom - trend.querySelector('details').getBoundingClientRect().bottom;
                return rows.length === 5 && rows.every(row => row.offsetHeight <= 52 && row.querySelector('a').offsetHeight >= 40)
                    && gap <= parseFloat(getComputedStyle(trend).paddingBottom) + 2
                    && (innerWidth < 1280 ? spending.getBoundingClientRect().top > bottom : spending.getBoundingClientRect().bottom === bottom);
            })()
            JS, true)
        ->screenshotElement('div:has(> section[aria-labelledby="dashboard-trend-heading"])', 'dashboard-trend-' . $width)
        ->click('View all category data')->assertSee('Show top five')
        ->click('Show top five')->assertSee('View all category data');

    $webpage->script(<<<'JS'
        window.rolledFigures = [];
        document.addEventListener('animationstart', event => {
            if (event.animationName !== 'roll-digit') return;
            const total = event.target.closest('[data-figure]');
            if (total && event.target.closest('[aria-hidden="true"]')) {
                window.rolledFigures.push(total.dataset.figure + ' ' + total.textContent.trim());
            }
        });
        JS);
    $webpage->click('[aria-label="Previous month"]')
        ->assertSeeIn('.monthly-remainder', '£0.00')
        ->assertScript('window.rolledFigures.includes("savings £0.00")', true)
        ->click('[aria-label="Next month"]')
        ->assertSeeIn('.monthly-remainder', '£40.00')
        ->assertScript('window.rolledFigures.includes("savings £40.00")', true)
        ->click('Explore reports')
        ->assertSeeIn('section[aria-labelledby="report-summary-heading"] .grid > div:first-child', '£500.00')
        ->assertSeeIn('section[aria-labelledby="report-summary-heading"] .grid > div:nth-child(2)', '12% of income')
        ->assertVisible('#incomeVsExpensesChart')
        ->assertVisible('#assetsChart')->assertVisible('#liabilitiesChart')->assertVisible('#netWorthChart');

    $webpage->select('#report-range', '3_months')
        ->assertSeeIn('section[aria-labelledby="report-summary-heading"] .grid > div:first-child', '£100.00')
        ->assertScript('window.rolledFigures.includes("range-income £100.00")', true)
        ->assertSeeIn('section[aria-labelledby="report-summary-heading"] .grid > div:nth-child(2)', '60% of income')
        ->assertScript('document.querySelector("#incomeVsExpensesChart").getContext("2d").getImageData(0, 0, document.querySelector("#incomeVsExpensesChart").width, document.querySelector("#incomeVsExpensesChart").height).data.some((value, index) => index % 4 === 3 && value > 0)', true)
        ->assertSee('No snapshots in this range.')
        ->assertMissing('#assetsChart')->assertMissing('#liabilitiesChart')->assertMissing('#netWorthChart');

    $webpage->select('#report-range', '12_months')
        ->assertSeeIn('section[aria-labelledby="report-summary-heading"] .grid > div:nth-child(2)', '12% of income')
        ->assertScript('window.rolledFigures.includes("range-income £500.00")', true)
        ->assertMissing('[data-figure="range-income"] .figure-roll')
        ->assertVisible('#assetsChart')->assertVisible('#liabilitiesChart')->assertVisible('#netWorthChart')
        ->assertScript('Array.from(document.querySelectorAll("section[aria-labelledby=net-worth-heading] canvas")).filter(canvas => canvas.getContext("2d").getImageData(0, 0, canvas.width, canvas.height).data.some((value, index) => index % 4 === 3 && value > 0)).length', 3)
        ->assertScript(<<<'JS'
            (() => {
                const changes = document.querySelector('[aria-labelledby="category-changes-heading"]').getBoundingClientRect();
                const budgets = document.querySelector('[aria-labelledby="budgets-heading"]').getBoundingClientRect();
                return innerWidth < 1280 ? changes.bottom < budgets.top :
                    changes.top === budgets.top && changes.bottom === budgets.bottom;
            })()
            JS, true)
        ->screenshotElement('div:has(> section[aria-labelledby="budgets-heading"])', 'report-cards-' . $width)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true);
    $webpage->script(<<<'JS'
        window.budgetChartSize = document.querySelector('#budgetPerformanceChart').getBoundingClientRect();
        window.closedChangesHeight = document.querySelector('[aria-labelledby="category-changes-heading"]').offsetHeight;
        JS);
    $webpage->click('#budget-data summary')
        ->assertVisible('#budget-data table')
        ->assertScript('document.querySelector("[aria-labelledby=category-changes-heading]").offsetHeight <= window.closedChangesHeight', true)
        ->assertScript('(() => { const chart = document.querySelector("#budgetPerformanceChart").getBoundingClientRect(); return Math.abs(chart.width - window.budgetChartSize.width) < 1 && Math.abs(chart.height - window.budgetChartSize.height) < 1; })()', true)
        ->click('#budget-data summary');
    $webpage->script('window.Flux.appearance = "light"');
    $webpage->screenshotElement('section[aria-labelledby="net-worth-heading"]', 'net-worth-' . $width . '-light');
    $webpage->script('window.Flux.appearance = "dark"');
    $webpage->screenshotElement('section[aria-labelledby="net-worth-heading"]', 'net-worth-' . $width . '-dark')
        ->assertNoJavaScriptErrors();
})->with([1440, 390]);

it('rolls the signed balance down for a larger shortfall and up for equal-sized savings', function (): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $month = today()->startOfMonth();
    $user->transactions()->createMany([
        ['date' => $month, 'type' => 'expense', 'amount' => 100],
        ['date' => $month->copy()->subMonth(), 'type' => 'expense', 'amount' => 200],
        ['date' => $month->copy()->subMonths(2), 'type' => 'income', 'amount' => 200],
    ]);
    $page = loginForBrowserTest($user)->navigate('/reports')
        ->assertAttribute('[data-figure="savings"]', 'data-figure-value', '-10000');
    $page->script(<<<'JS'
        window.balanceRolls = {};
        document.addEventListener('animationstart', event => {
            const balance = event.target.closest('[data-figure="savings"]');
            if (balance && event.animationName === 'roll-digit') {
                window.balanceRolls[balance.dataset.figureValue] = event.target.style.getPropertyValue('--offset');
            }
        });
        JS);
    $page->click('[aria-label="Previous month"]')
        ->assertScript('window.balanceRolls["-20000"]', '-100%')
        ->click('[aria-label="Previous month"]')
        ->assertScript('window.balanceRolls["20000"]', '100%')
        ->assertSeeIn('[data-figure="savings"]', '£200.00')
        ->assertNoJavaScriptErrors();
});

it('compares months and drills into report figures without losing the chosen range', function (int $width): void {
    $user = User::factory()->withoutTwoFactor()->create();
    $month = today()->startOfMonth();
    $travel = Category::factory()->for($user)->expense()->create(['name' => 'Travel']);
    Budget::factory()->for($user)->for($travel)->create(['amount' => 200]);
    $fund = Category::factory()->for($user)->expense()->create(['expense_treatment' => Category::TREATMENT_INVESTMENT]);
    $user->transactions()->create([
        'date' => $month->copy()->subMonth(), 'type' => 'expense', 'amount' => 120, 'category_id' => $fund->id,
    ]);
    foreach ([0 => 3500, 1 => 3300, 2 => 3200, 12 => 3000] as $offset => $salary) {
        $user->transactions()->create(['date' => $month->copy()->subMonths($offset), 'type' => 'income', 'amount' => $salary, 'description' => 'Monthly salary']);
    }
    foreach (['Travel' => [275, 110], 'Groceries' => [320, 417], 'Utilities' => [90, 125], 'Cafés' => [35, 62], 'Clothing' => [10, 21], 'Housing' => [1100, 1100]] as $name => $amounts) {
        $category = $name === 'Travel' ? $travel : Category::factory()->for($user)->expense()->create(['name' => $name]);
        foreach ($amounts as $i => $amount) {
            $user->transactions()->create([
                'date' => $month->copy()->subMonths(1 - $i), 'type' => 'expense', 'amount' => $amount,
                'description' => $i ? 'Current ' . $name : 'Previous ' . $name, 'category_id' => $category->id,
            ]);
        }
    }
    foreach ([0 => 6500, 1 => 6200] as $offset => $value) {
        NetWorthEntry::factory()->for($user)->create([
            'date' => $month->copy()->subMonths($offset), 'assets' => $value + 500, 'liabilities' => 500, 'net_worth' => $value,
        ]);
    }

    $page = loginForBrowserTest($user)->click('Reports')->resize($width, 900)
        ->select('#report-range', '3_months')
        ->assertSee('Biggest decreases')->assertSee('Biggest increases')
        ->assertSee('Average monthly spending')->assertSee('+£300.00');
    $page->script('window.Flux.appearance = "dark"');
    $page->assertSeeIn('[aria-labelledby="month-heading"]', '£1,665.00 projected savings')
        ->assertSeeIn('.finance-summary .text-finance-investment', '£120.00')
        ->assertSeeIn('.finance-comparison [data-finance="invested"] td:last-child', '−£120.00')
        ->assertScript(<<<'JS'
            (() => {
                const summary = document.querySelector('.finance-summary .text-finance-investment');
                const change = document.querySelector('.finance-comparison [data-finance="invested"] td:last-child');
                return getComputedStyle(change).color === getComputedStyle(summary).color;
            })()
            JS, true)
        ->assertScript(<<<'JS'
            (() => {
                const metrics = [...document.querySelectorAll('[aria-labelledby="report-summary-heading"] .finance-panel')];
                const rows = [...document.querySelectorAll('.finance-comparison tbody tr')];
                const summary = document.querySelector('.finance-summary [aria-live]');
                const total = summary.querySelector('strong').parentElement.getBoundingClientRect();
                const change = summary.querySelector('div.finance-context').getBoundingClientRect();
                return metrics.length === 4 && new Set(metrics.map(node => getComputedStyle(node).backgroundColor)).size === 4 &&
                    rows.map(row => row.dataset.finance).join() === 'income,spending,invested,savings,savings' &&
                    new Set(rows.map(row => getComputedStyle(row).backgroundColor)).size === 4 &&
                    !document.querySelector('.finance-change-bar') &&
                    (innerWidth < 640 ? change.left === total.left : Math.abs(change.left - total.right) <= 20);
            })()
            JS, true)
        ->screenshot(filename: 'monthly-report-dark-' . $width);
    $page->script('window.Flux.appearance = "light"');
    $page->assertScript(<<<'JS'
        (() => {
            const card = document.getElementById('month-heading').closest('section');
            const style = getComputedStyle(card);
            const available = card.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            const description = card.querySelector('[aria-live="polite"] > p:last-of-type');
            return Math.abs(description.getBoundingClientRect().width - available) < 1;
        })()
        JS, true)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth', true)
        ->assertSeeIn('[data-change="assets"]', '+£300.00 (+4.48%)')
        ->assertSeeIn('[data-change="liabilities"]', '£0.00 (0.00%)')
        ->assertScript(<<<'JS'
            (() => {
                const amounts = [...document.querySelectorAll('[aria-labelledby="net-worth-heading"] [data-change]')];
                const boxes = amounts.map(amount => amount.getBoundingClientRect());
                return boxes.length === 3 && boxes.every(box => innerWidth < 640
                    ? Math.abs(box.right - boxes[0].right) < 1
                    : Math.abs(box.top - boxes[0].top) < 1);
            })()
            JS, true)
        ->assertDontSee('Clothing')
        ->screenshot(filename: 'monthly-report-' . $width)
        ->screenshotElement('[aria-labelledby="category-changes-heading"]', 'report-spending-changes-' . $width)
        ->screenshotElement('[aria-labelledby="net-worth-heading"] > div:first-of-type', 'report-snapshot-' . $width)
        ->click('View all changes')->assertSee('Clothing')
        ->click('button[aria-label^="Travel"][aria-label$="£275.00"]')
        ->assertVisible('dialog[open]')->assertSeeIn('dialog[open]', 'Previous Travel')
        ->assertDontSee('Current Travel')
        ->click('Back to report')->assertMissing('dialog[open]')
        ->select('#report-comparison', 'year')->assertSee('Year-on-year')
        ->assertSeeIn('.finance-comparison [data-finance="invested"] td:last-child.app-muted', '£0.00')
        ->click('#cash-flow-data summary')
        ->click('[data-flow-month="2"] [data-flow-metric="savings"]')
        ->assertSeeIn('dialog[open]', 'Monthly salary')
        ->assertSeeIn('dialog[open]', 'Current Travel')
        ->screenshot(filename: 'report-breakdown-' . $width)
        ->click('Back to report')->assertMissing('dialog[open]')
        ->assertVisible('#cash-flow-data[open] table')
        ->assertScript('document.activeElement.matches(\'[data-flow-month="2"] [data-flow-metric="savings"]\')', true)
        ->assertSelected('#report-comparison', 'year')
        ->assertSelected('#report-range', '3_months')->assertNoJavaScriptErrors();

    // Activate the rightmost income point on the rendered chart, without a Chart.js test hook.
    $page->script(<<<'JS'
        const canvas = document.getElementById('incomeVsExpensesChart');
        canvas.scrollIntoView({block: 'center', behavior: 'instant'});
        const box = canvas.getBoundingClientRect();
        const {width, height} = canvas;
        const data = canvas.getContext('2d').getImageData(0, 0, width, height).data;
        const colour = getComputedStyle(document.documentElement).getPropertyValue('--color-finance-positive').trim();
        const rgb = parseInt(colour.slice(1), 16);
        for (let x = width - 1; x > width * 0.75; --x) {
            let found = false;
            for (let y = 0; y < height * 0.5; ++y) {
                const i = (y * width + x) * 4;
                if (data[i + 3] === 255 && ((data[i] << 16) | (data[i + 1] << 8) | data[i + 2]) === rgb) {
                    canvas.dispatchEvent(new MouseEvent('click', {bubbles:true, clientX:box.left + x * box.width / width, clientY:box.top + y * box.height / height}));
                    found = true;
                    break;
                }
            }
            if (found) break;
        }
        JS);
    $page->assertSeeIn('dialog[open]', 'Monthly salary')
        ->assertSeeIn('dialog[open]', '£3,500.00')
        ->assertDontSee('Current Travel')->assertNoJavaScriptErrors();
})->with([1440, 390]);
