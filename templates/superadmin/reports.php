<?php
/**
 * Consolidated Reports (/superadmin/reports) — SA.3b-2.
 *
 * Plain GET parameters with server-side validation, shareable URLs, zero-JS compatibility,
 * and read-only org_contract views. No CSV export and no margin-percentage column.
 *
 * @var \Gfh\Core\View\SuperAdminView $this
 * @var \Gfh\Core\View\SuperAdminAssetUrls $assets
 * @var string $basePath
 * @var array<string, mixed> $report
 */

use Gfh\Core\Support\Decimal;
use Gfh\Core\Support\Format;
use Gfh\Core\Service\SuperAdminConsolidationService;
use Gfh\Core\Service\SuperAdminReportsService;

$report ??= [];
$valid = (bool) ($report['valid'] ?? true);
$errors = is_array($report['errors'] ?? null) ? $report['errors'] : [];
$inputs = is_array($report['inputs'] ?? null) ? $report['inputs'] : [];
$availableOrgs = is_array($report['available_orgs'] ?? null) ? $report['available_orgs'] : [];
$periodInfo = is_array($report['period'] ?? null) ? $report['period'] : null;
$totals = is_array($report['totals'] ?? null) ? $report['totals'] : null;
$breakdownRows = is_array($report['breakdown_rows'] ?? null) ? $report['breakdown_rows'] : [];
$includedOrgs = is_array($report['organizations'] ?? null) ? $report['organizations'] : [];
$excludedOrgs = is_array($report['excluded'] ?? null) ? $report['excluded'] : [];
$stages = is_array($report['stages'] ?? null) ? $report['stages'] : [];
$measures = is_array($report['measures'] ?? null) ? $report['measures'] : [];
$allDown = (bool) ($report['all_down'] ?? false);

$selectedType = (string) ($inputs['type'] ?? 'month');
$selectedTab = (string) ($inputs['tab'] ?? 'breakdown');
$compareOn = (bool) ($inputs['compare'] ?? false);
$selectedOrgs = is_array($inputs['orgs'] ?? null) ? $inputs['orgs'] : [];

$reportsUrl = $basePath . '/superadmin/reports';

$buildTabUrl = static function (string $tabKey) use ($reportsUrl, $inputs, $selectedType, $compareOn, $selectedOrgs): string {
    $params = [
        'type' => $selectedType,
        'tab' => $tabKey,
    ];
    foreach (['date', 'month', 'year', 'from', 'to'] as $field) {
        $val = (string) ($inputs[$field] ?? '');
        if ($val !== '') {
            $params[$field] = $val;
        }
    }
    if ($compareOn) {
        $params['compare'] = '1';
    }
    if ($selectedOrgs !== []) {
        $params['orgs'] = $selectedOrgs;
    }

    return $reportsUrl . '?' . http_build_query($params);
};

$formatVariance = static function (array $org): string {
    $comp = is_array($org['comparison'] ?? null) ? $org['comparison'] : [];
    $delta = $comp['net_revenue_delta'] ?? null;
    $pct = $comp['net_revenue_pct_change'] ?? null;
    if (!is_string($delta)) {
        return '—';
    }
    $num = Decimal::parse($delta, 2) ?? 0;
    $sign = $num > 0 ? '+' : '';
    $money = $sign . Format::peso($delta);
    if (!is_string($pct)) {
        return $money . ' (no prior)';
    }
    $pctNum = Decimal::parse($pct, 1) ?? 0;
    $pctSign = $pctNum > 0 ? '+' : '';

    return sprintf('%s (%s%s%%)', $money, $pctSign, $pct);
};

$this->layout('layout');
$this->start('title');
echo $this->e('Consolidated Reports');
$this->end();

$this->start('head');
?>
    <script src="<?= $this->e($assets->shared('js/vendor/chart.js')) ?>" defer></script>
    <script type="module" src="<?= $this->e($assets->url('js/charts.js')) ?>"></script>
<?php
$this->end();
?>
<?= $this->partial('partials/page-header', [
    'title' => 'Consolidated Reports',
    'subtitle' => 'Group reporting built only from documented organization reporting views.',
]) ?>

<section class="card sa-filter-card" aria-labelledby="sa-reports-filters-heading">
    <h2 class="visually-hidden" id="sa-reports-filters-heading">Report filters</h2>
    <form class="sa-reports-form" method="get" action="<?= $this->e($reportsUrl) ?>">
        <input type="hidden" name="tab" value="<?= $this->e($selectedTab) ?>">

        <div class="sa-form-row">
            <div class="field sa-filter-field">
                <label for="report-type">Period type</label>
                <select id="report-type" name="type"<?= isset($errors['period']) ? ' aria-invalid="true" aria-describedby="err-period"' : '' ?>>
<?php foreach (SuperAdminReportsService::PERIOD_TYPES as $typeKey => $typeLabel): ?>
                    <option value="<?= $this->e($typeKey) ?>"<?= $selectedType === $typeKey ? ' selected' : '' ?>><?= $this->e($typeLabel) ?></option>
<?php endforeach; ?>
                </select>
<?php if (isset($errors['period'])): ?>
                <p class="field-error" id="err-period"><?= $this->e($errors['period']) ?></p>
<?php endif; ?>
            </div>

            <div class="field sa-filter-field" data-period-for="day"<?= $selectedType !== 'day' ? ' hidden' : '' ?>><label for="report-date">Day (YYYY-MM-DD)</label>
                <input id="report-date" type="date" name="date" value="<?= $this->e((string) ($inputs['date'] ?? '')) ?>"<?= isset($errors['date']) ? ' aria-invalid="true" aria-describedby="err-date"' : '' ?>>
<?php if (isset($errors['date'])): ?>
                <p class="field-error" id="err-date"><?= $this->e($errors['date']) ?></p>
<?php endif; ?>
            </div>

            <div class="field sa-filter-field" data-period-for="month"<?= $selectedType !== 'month' ? ' hidden' : '' ?>><label for="report-month">Month (YYYY-MM)</label>
                <input id="report-month" type="month" name="month" value="<?= $this->e((string) ($inputs['month'] ?? '')) ?>"<?= isset($errors['month']) ? ' aria-invalid="true" aria-describedby="err-month"' : '' ?>>
<?php if (isset($errors['month'])): ?>
                <p class="field-error" id="err-month"><?= $this->e($errors['month']) ?></p>
<?php endif; ?>
            </div>

            <div class="field sa-filter-field" data-period-for="year"<?= $selectedType !== 'year' ? ' hidden' : '' ?>><label for="report-year">Year (YYYY)</label>
                <input id="report-year" type="text" inputmode="numeric" maxlength="4" name="year" placeholder="2026" value="<?= $this->e((string) ($inputs['year'] ?? '')) ?>"<?= isset($errors['year']) ? ' aria-invalid="true" aria-describedby="err-year"' : '' ?>>
<?php if (isset($errors['year'])): ?>
                <p class="field-error" id="err-year"><?= $this->e($errors['year']) ?></p>
<?php endif; ?>
            </div>

            <div class="field sa-filter-field" data-period-for="range"<?= in_array($selectedType, ['day', 'month', 'year'], true) ? ' hidden' : '' ?>><label for="report-from">Range start</label>
                <input id="report-from" type="date" name="from" value="<?= $this->e((string) ($inputs['from'] ?? '')) ?>"<?= isset($errors['from']) ? ' aria-invalid="true" aria-describedby="err-from"' : '' ?>>
<?php if (isset($errors['from'])): ?>
                <p class="field-error" id="err-from"><?= $this->e($errors['from']) ?></p>
<?php endif; ?>
            </div>

            <div class="field sa-filter-field" data-period-for="range"<?= in_array($selectedType, ['day', 'month', 'year'], true) ? ' hidden' : '' ?>><label for="report-to">Range end</label>
                <input id="report-to" type="date" name="to" value="<?= $this->e((string) ($inputs['to'] ?? '')) ?>"<?= isset($errors['to']) ? ' aria-invalid="true" aria-describedby="err-to"' : '' ?>>
<?php if (isset($errors['to'])): ?>
                <p class="field-error" id="err-to"><?= $this->e($errors['to']) ?></p>
<?php endif; ?>
            </div>
                </div>
        <script>
        (function () {
            var sel = document.getElementById('report-type');
            if (!sel) return;
            function sync() {
                var t = sel.value;
                var target = (t === 'day' || t === 'month' || t === 'year') ? t : 'range';
                document.querySelectorAll('[data-period-for]').forEach(function (el) {
                    el.hidden = el.getAttribute('data-period-for') !== target;
                });
            }
            sel.addEventListener('change', sync);
        })();
        </script>

<?php if ($availableOrgs !== []): ?>
        <fieldset class="sa-chip-fieldset">
            <legend class="sa-kicker">Organizations (leave all unchecked for all active)</legend>
            <div class="sa-chip-group">
<?php foreach ($availableOrgs as $org): ?>
<?php $checked = in_array((string) $org['slug'], $selectedOrgs, true); ?>
                <label class="sa-chip<?= $checked ? ' is-selected' : '' ?>">
                    <input type="checkbox" name="orgs[]" value="<?= $this->e((string) $org['slug']) ?>"<?= $checked ? ' checked' : '' ?>>
                    <span><?= $this->e((string) $org['name']) ?></span>
                </label>
<?php endforeach; ?>
            </div>
        </fieldset>
<?php endif; ?>

        <div class="sa-reports-form__footer">
            <label class="sa-switch">
                <input type="checkbox" name="compare" value="1"<?= $compareOn ? ' checked' : '' ?>>
                <span>Compare to prior period</span>
            </label>

            <div class="sa-filter-actions">
                <button class="button button--primary sa-filter-btn" type="submit">Apply</button>
                <a class="button button--secondary sa-filter-btn" href="<?= $this->e($reportsUrl) ?>">Reset</a>
            </div>
        </div>
    </form>
</section>

<?php if (!$valid): ?>
<div class="sa-flash sa-flash--danger" role="alert">
    <p class="sa-flash__title">Please correct the highlighted period fields</p>
    <ul class="sa-error-list">
<?php foreach ($errors as $msg): ?>
        <li><?= $this->e((string) $msg) ?></li>
<?php endforeach; ?>
    </ul>
</div>
<?php else: ?>
<?php
    $includedCount = (int) ($totals['included_count'] ?? 0);
    $excludedCount = (int) ($totals['excluded_count'] ?? 0);
    $selectedTotal = $includedCount + $excludedCount;
    $periodLabel = (string) ($periodInfo['label'] ?? '');
    $periodRange = Format::date((string) ($periodInfo['from'] ?? '')) . ' – ' . Format::date((string) ($periodInfo['to'] ?? ''));
    $priorRange = Format::date((string) ($periodInfo['prior_from'] ?? '')) . ' – ' . Format::date((string) ($periodInfo['prior_to'] ?? ''));
?>

<div class="sa-section__head">
    <div>
        <p class="sa-kicker"><?= $this->e($periodLabel) ?> · <?= $this->e($periodRange) ?> (Asia/Manila)</p>
<?php if ($compareOn): ?>
        <p class="sa-muted">Comparing against prior period: <?= $this->e($priorRange) ?></p>
<?php endif; ?>
    </div>
    <p class="sa-inclusion-note">
        Totals include <?= $this->e((string) $includedCount) ?> of <?= $this->e((string) $selectedTotal) ?> active <?= $this->e($selectedTotal === 1 ? 'organization' : 'organizations') ?>.
    </p>
</div>

<?php if ($excludedOrgs !== []): ?>
<div class="sa-flash sa-flash--warn" role="status">
    <p class="sa-flash__title">Organizations excluded from totals (<?= $this->e((string) count($excludedOrgs)) ?>)</p>
    <ul class="sa-error-list">
<?php foreach ($excludedOrgs as $ex): ?>
        <li>
            <strong><?= $this->e((string) ($ex['name'] ?? $ex['slug'] ?? '')) ?></strong>
            (<code class="sa-mono"><?= $this->e((string) ($ex['slug'] ?? '')) ?></code>) —
            <?= $this->e((string) ($ex['label'] ?? 'Unavailable')) ?>:
            <?= $this->e((string) ($ex['message'] ?? '')) ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<nav class="sa-tabs" aria-label="Report views">
<?php foreach (SuperAdminReportsService::TABS as $tabKey => $tabLabel): ?>
<?php $isCurrent = $selectedTab === $tabKey; ?>
    <a class="sa-tab<?= $isCurrent ? ' is-active' : '' ?>" href="<?= $this->e($buildTabUrl($tabKey)) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?>><?= $this->e($tabLabel) ?></a>
<?php endforeach; ?>
</nav>

<?php if ($allDown): ?>
<div class="card sa-notice-card">
    <p class="sa-notice-card__text">All selected organizations are currently unreachable or not connected. Check their reader connections on the Organizations page.</p>
</div>
<?php elseif ($selectedTab === 'breakdown'): ?>
<?php
    $hasSales = (bool) ($totals['has_sales'] ?? false);
    $chartLabels = [];
    $chartSales = [];
    $chartGp = [];
    foreach ($breakdownRows as $row) {
        $chartLabels[] = (string) ($row['label'] ?? '');
        $chartSales[] = (string) ($row['net_revenue'] ?? '0');
        $chartGp[] = (string) ($row['gross_profit'] ?? '0');
    }
?>
<?php if (!$hasSales): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => SuperAdminConsolidationService::NO_SALES_LABEL,
        'body' => 'No completed online orders or POS sales were recorded for the selected period and organizations.',
    ]) ?>
<?php else: ?>
    <section class="card sa-detail-card sa-section" aria-labelledby="sa-report-trend-heading">
        <div class="card__header">
            <div>
                <h2 class="card__title" id="sa-report-trend-heading">Period breakdown trend</h2>
                <p class="sa-muted"><?= $this->e($periodLabel) ?> · Net Sales (VAT-excl.) and Gross Profit</p>
            </div>
        </div>
        <div class="sa-chart-wrap">
            <canvas data-chart="line" data-chart-labels="<?= $this->e(implode('|', $chartLabels)) ?>" data-chart-series="<?= $this->e('Net Sales (₱):' . implode(',', $chartSales) . ';Gross Profit (₱):' . implode(',', $chartGp)) ?>" aria-label="Period breakdown trend for <?= $this->e($periodLabel) ?>" role="img"></canvas>
        </div>
    </section>

    <div class="card data-table-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th scope="col">Period</th>
                        <th scope="col" class="sa-cell-num">Net Sales</th>
                        <th scope="col" class="sa-cell-num">Gross Profit</th>
                        <th scope="col" class="sa-cell-num">Cost</th>
                        <th scope="col" class="sa-cell-num">Units</th>
                        <th scope="col" class="sa-cell-num">Orders</th>
                        <th scope="col" class="sa-cell-num">Cost completeness</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($breakdownRows as $row): ?>
                    <tr>
                        <td><?= $this->e((string) $row['label']) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::peso((string) $row['net_revenue'])) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) $row['gross_profit_display']) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::peso((string) $row['cost'])) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::qty((string) $row['units'])) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ((int) $row['orders'])) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) $row['cost_complete_display']) ?></td>
                    </tr>
<?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="sa-table-total">
                        <th scope="row">Total</th>
                        <td class="sa-cell-num"><?= $this->e(Format::peso((string) ($totals['net_revenue'] ?? '0.00'))) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ($totals['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::peso((string) ($totals['cost'] ?? '0.00'))) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::qty((string) ($totals['units'] ?? '0'))) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ((int) ($totals['orders'] ?? 0))) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ($totals['cost_complete_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php elseif ($selectedTab === 'comparison'): ?>
<?php
    $hasSales = (bool) ($totals['has_sales'] ?? false);
    $compLabels = [];
    $compGp = [];
    $compSales = [];
    foreach ($includedOrgs as $org) {
        $compLabels[] = (string) ($org['name'] ?? $org['slug'] ?? '');
        $compGp[] = (string) ($org['gross_profit'] ?? '0');
        $compSales[] = (string) ($org['net_revenue'] ?? '0');
    }
?>
<?php if ($includedOrgs === [] || !$hasSales): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => SuperAdminConsolidationService::NO_SALES_LABEL,
        'body' => 'No sales figures are available to compare across the selected organizations in this period.',
    ]) ?>
<?php else: ?>
    <section class="card sa-detail-card sa-section" aria-labelledby="sa-report-comp-heading">
        <div class="card__header">
            <div>
                <h2 class="card__title" id="sa-report-comp-heading">Organization comparison</h2>
                <p class="sa-muted"><?= $this->e($periodLabel) ?> · Gross Profit and Net Sales by organization</p>
            </div>
        </div>
        <div class="sa-chart-wrap">
            <canvas data-chart="bar" data-chart-labels="<?= $this->e(implode('|', $compLabels)) ?>" data-chart-series="<?= $this->e('Gross Profit (₱):' . implode(',', $compGp) . ';Net Sales (₱):' . implode(',', $compSales)) ?>" aria-label="Organization comparison of Gross Profit and Net Sales" role="img"></canvas>
        </div>
    </section>

    <div class="card data-table-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th scope="col">Organization</th>
                        <th scope="col" class="sa-cell-num">Gross Profit</th>
                        <th scope="col" class="sa-cell-num">Net Sales</th>
                        <th scope="col" class="sa-cell-num">Sales share</th>
                        <th scope="col" class="sa-cell-num">Orders</th>
                        <th scope="col" class="sa-cell-num">Cost completeness</th>
<?php if ($compareOn): ?>
                        <th scope="col" class="sa-cell-num">Net Sales variance</th>
<?php endif; ?>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($includedOrgs as $org): ?>
                    <tr>
                        <td>
                            <a class="sa-table-link" href="<?= $this->e($basePath . '/superadmin/organizations/' . rawurlencode((string) $org['slug'])) ?>"><?= $this->e((string) $org['name']) ?></a>
                            <span class="sa-cell-sub">As of <?= $this->e((string) ($org['as_of_manila'] ?? '—')) ?></span>
                        </td>
                        <td class="sa-cell-num"><?= $this->e((string) ($org['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::peso((string) ($org['net_revenue'] ?? '0.00'))) ?></td>
                        <td class="sa-cell-num"><?= $org['sales_share_pct'] !== null ? $this->e((string) $org['sales_share_pct'] . '%') : '—' ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ((int) ($org['orders'] ?? 0))) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ($org['cost_complete_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
<?php if ($compareOn): ?>
                        <td class="sa-cell-num"><?= $this->e($formatVariance($org)) ?></td>
<?php endif; ?>
                    </tr>
<?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="sa-table-total">
                        <th scope="row">Total</th>
                        <td class="sa-cell-num"><?= $this->e((string) ($totals['gross_profit_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
                        <td class="sa-cell-num"><?= $this->e(Format::peso((string) ($totals['net_revenue'] ?? '0.00'))) ?></td>
                        <td class="sa-cell-num">100.0%</td>
                        <td class="sa-cell-num"><?= $this->e((string) ((int) ($totals['orders'] ?? 0))) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ($totals['cost_complete_display'] ?? SuperAdminConsolidationService::NO_SALES_LABEL)) ?></td>
<?php if ($compareOn): ?>
                        <td class="sa-cell-num"><?= $this->e($formatVariance($totals)) ?></td>
<?php endif; ?>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php elseif ($selectedTab === 'stages'): ?>
<?php if ($stages === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No order-stage rows yet',
        'body' => 'Connected organizations have no configured order progress stages in their reporting contract.',
    ]) ?>
<?php else: ?>
    <div class="card data-table-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th scope="col">Organization</th>
                        <th scope="col">Native stage</th>
                        <th scope="col">Stage key</th>
                        <th scope="col">Mapped group</th>
                        <th scope="col" class="sa-cell-num">Order count</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($stages as $stage): ?>
                    <tr>
                        <td><?= $this->e((string) $stage['org_name']) ?></td>
                        <td><?= $this->e((string) $stage['stage_label']) ?></td>
                        <td><code class="sa-mono"><?= $this->e((string) $stage['stage_key']) ?></code></td>
                        <td><?= $this->partial('partials/badge', ['label' => (string) $stage['mapped_group_label'], 'tone' => (string) $stage['mapped_group_tone']]) ?></td>
                        <td class="sa-cell-num"><?= $this->e((string) ((int) $stage['order_count'])) ?></td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php elseif ($selectedTab === 'measures'): ?>
<?php if ($measures === []): ?>
    <?= $this->partial('partials/empty-state', [
        'title' => 'No extension measures',
        'body' => 'No extension measures are currently reported by the selected organizations.',
    ]) ?>
<?php else: ?>
    <div class="card data-table-card">
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th scope="col">Organization</th>
                        <th scope="col">Measure</th>
                        <th scope="col" class="sa-cell-num">Value</th>
                        <th scope="col">Unit</th>
                        <th scope="col">As of</th>
                    </tr>
                </thead>
                <tbody>
<?php foreach ($measures as $measure): ?>
                    <tr>
                        <td><?= $this->e((string) $measure['org_name']) ?></td>
                        <td>
                            <span><?= $this->e((string) $measure['label']) ?></span>
                            <span class="sa-cell-sub"><code class="sa-mono"><?= $this->e((string) $measure['measure_key']) ?></code></span>
                        </td>
                        <td class="sa-cell-num"><?= $this->e((string) $measure['value_display']) ?></td>
                        <td><?= $this->e((string) $measure['unit']) ?></td>
                        <td class="sa-cell-nowrap"><?= $this->e((string) $measure['as_of_manila']) ?></td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
