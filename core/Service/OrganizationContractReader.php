<?php

declare(strict_types=1);

namespace Gfh\Core\Service;

use Gfh\Core\Support\Logger;

/**
 * Read-only Super Admin reader for an organization's org_contract views.
 *
 * Exposes typed methods that read only org_contract.contract_info, org_contract.daily_sales,
 * org_contract.kpis, org_contract.order_stage_counts, org_contract.alerts, and org_contract.measures
 * through OrganizationReaderFactory (gfh_reader). Memoizes results per organization per request,
 * enforces contract_version === 1, and logs only exception class + organization slug on errors.
 */
final class OrganizationContractReader
{
    public const SUPPORTED_CONTRACT_VERSION = 1;
    private const CACHE_TTL_SECONDS = 60;

    /** @var array<string, OrganizationContractResult> */
    private array $results = [];

    public function __construct(
        private readonly OrganizationReaderFactory $factory,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Reads org_contract.contract_info and verifies contract_version === 1.
     * Data shape when ok: array{contract_version: int, as_of: ?string, org_migration_version: int}.
     */
    public function contractInfo(string $slug): OrganizationContractResult
    {
        $cacheKey = $slug . ':contract_info';
        if (isset($this->results[$cacheKey])) {
            return $this->results[$cacheKey];
        }
        $cached = self::readDiskCache($cacheKey);
        if ($cached !== null) {
            return $this->results[$cacheKey] = $cached;
        }

        $opened = $this->factory->open($slug);
        if ($opened['state'] === OrganizationContractResult::STATE_NOT_CONNECTED) {
            return $this->results[$cacheKey] = OrganizationContractResult::notConnected();
        }
        if ($opened['pdo'] === null) {
            return $this->results[$cacheKey] = OrganizationContractResult::unreachable();
        }

        try {
            $statement = $opened['pdo']->prepare(
                'SELECT contract_version, as_of, org_migration_version FROM org_contract.contract_info LIMIT 1',
            );
            $statement->execute();
            $row = $statement->fetch();
        } catch (\Throwable $exception) {
            $this->logReadFailure($slug, $exception::class);

            return $this->results[$cacheKey] = OrganizationContractResult::unreachable();
        }

        if (!is_array($row)) {
            return $this->results[$cacheKey] = OrganizationContractResult::contractMismatch();
        }

        $version = (int) ($row['contract_version'] ?? 0);
        $asOf = isset($row['as_of']) && (string) $row['as_of'] !== '' ? (string) $row['as_of'] : null;

        if ($version !== self::SUPPORTED_CONTRACT_VERSION) {
            return $this->results[$cacheKey] = OrganizationContractResult::contractMismatch($asOf);
        }

        $ok = OrganizationContractResult::ok([
            'contract_version' => $version,
            'as_of' => $asOf,
            'org_migration_version' => (int) ($row['org_migration_version'] ?? 0),
        ], $asOf);
        self::writeDiskCache($cacheKey, $ok);
        return $this->results[$cacheKey] = $ok;
    }

    /**
     * Reads org_contract.kpis.
     * Data shape when ok: list<array{kpi_key: string, label: string, value: string, as_of: ?string}>.
     */
    public function kpis(string $slug): OrganizationContractResult
    {
        return $this->readView($slug, 'kpis', function (\PDO $pdo, OrganizationContractResult $contract): OrganizationContractResult {
            $statement = $pdo->prepare(
                'SELECT kpi_key, label, value, as_of FROM org_contract.kpis ORDER BY kpi_key ASC',
            );
            $statement->execute();

            $rows = [];
            $asOf = $contract->asOf;
            foreach ($statement->fetchAll() as $row) {
                $rowAsOf = isset($row['as_of']) && (string) $row['as_of'] !== '' ? (string) $row['as_of'] : $contract->asOf;
                if ($asOf === null && $rowAsOf !== null) {
                    $asOf = $rowAsOf;
                }
                $rows[] = [
                    'kpi_key' => (string) ($row['kpi_key'] ?? ''),
                    'label' => (string) ($row['label'] ?? ''),
                    'value' => (string) ($row['value'] ?? '0'),
                    'as_of' => $rowAsOf,
                ];
            }

            return OrganizationContractResult::ok($rows, $asOf);
        });
    }

    /**
     * Reads org_contract.order_stage_counts.
     * Data shape when ok: list<array{stage_key: string, stage_label: string, mapped_group: string, sort_order: int, order_count: int}>.
     */
    public function orderStageCounts(string $slug): OrganizationContractResult
    {
        return $this->readView($slug, 'order_stage_counts', function (\PDO $pdo, OrganizationContractResult $contract): OrganizationContractResult {
            $statement = $pdo->prepare(
                'SELECT stage_key, stage_label, mapped_group, sort_order, order_count '
                . 'FROM org_contract.order_stage_counts ORDER BY sort_order ASC, stage_key ASC',
            );
            $statement->execute();

            $rows = [];
            foreach ($statement->fetchAll() as $row) {
                $rows[] = [
                    'stage_key' => (string) ($row['stage_key'] ?? ''),
                    'stage_label' => (string) ($row['stage_label'] ?? ''),
                    'mapped_group' => (string) ($row['mapped_group'] ?? ''),
                    'sort_order' => (int) ($row['sort_order'] ?? 0),
                    'order_count' => (int) ($row['order_count'] ?? 0),
                ];
            }

            return OrganizationContractResult::ok($rows, $contract->asOf);
        });
    }

    /**
     * Reads org_contract.alerts.
     * Data shape when ok: list<array{alert_type: string, severity: string, entity: string, entity_id: string, message: string, raised_at: ?string}>.
     */
    public function alerts(string $slug): OrganizationContractResult
    {
        return $this->readView($slug, 'alerts', function (\PDO $pdo, OrganizationContractResult $contract): OrganizationContractResult {
            $statement = $pdo->prepare(
                "SELECT alert_type, severity, entity, entity_id, message, raised_at "
                . "FROM org_contract.alerts "
                . "ORDER BY CASE severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END ASC, raised_at DESC, entity_id ASC",
            );
            $statement->execute();

            $rows = [];
            foreach ($statement->fetchAll() as $row) {
                $rows[] = [
                    'alert_type' => (string) ($row['alert_type'] ?? ''),
                    'severity' => (string) ($row['severity'] ?? ''),
                    'entity' => (string) ($row['entity'] ?? ''),
                    'entity_id' => (string) ($row['entity_id'] ?? ''),
                    'message' => (string) ($row['message'] ?? ''),
                    'raised_at' => isset($row['raised_at']) && (string) $row['raised_at'] !== '' ? (string) $row['raised_at'] : null,
                ];
            }

            return OrganizationContractResult::ok($rows, $contract->asOf);
        });
    }

    /**
     * Reads org_contract.measures.
     * Data shape when ok: list<array{measure_key: string, label: string, value: ?string, unit: ?string, as_of: ?string}>.
     */
    public function measures(string $slug): OrganizationContractResult
    {
        return $this->readView($slug, 'measures', function (\PDO $pdo, OrganizationContractResult $contract): OrganizationContractResult {
            $statement = $pdo->prepare(
                'SELECT measure_key, label, value, unit, as_of FROM org_contract.measures ORDER BY measure_key ASC',
            );
            $statement->execute();

            $rows = [];
            $asOf = $contract->asOf;
            foreach ($statement->fetchAll() as $row) {
                $rowAsOf = isset($row['as_of']) && (string) $row['as_of'] !== '' ? (string) $row['as_of'] : $contract->asOf;
                if ($asOf === null && $rowAsOf !== null) {
                    $asOf = $rowAsOf;
                }
                $rows[] = [
                    'measure_key' => (string) ($row['measure_key'] ?? ''),
                    'label' => (string) ($row['label'] ?? ''),
                    'value' => isset($row['value']) && $row['value'] !== null ? (string) $row['value'] : null,
                    'unit' => isset($row['unit']) && $row['unit'] !== null ? (string) $row['unit'] : null,
                    'as_of' => $rowAsOf,
                ];
            }

            return OrganizationContractResult::ok($rows, $asOf);
        });
    }

    /**
     * Reads org_contract.daily_sales for an inclusive Asia/Manila calendar date range (YYYY-MM-DD).
     * Data shape when ok: list<array{
     *     date: string,
     *     net_revenue: string,
     *     cost: string,
     *     gross_profit: string,
     *     units: string,
     *     orders: int,
     *     cost_complete_pct: ?string,
     * }>.
     */
    public function dailySales(string $slug, string $from, string $to): OrganizationContractResult
    {
        if (!self::isValidDateString($from) || !self::isValidDateString($to) || $from > $to) {
            throw new \InvalidArgumentException('dailySales requires valid YYYY-MM-DD dates with from <= to.');
        }

        return $this->readView(
            $slug,
            'daily_sales:' . $from . ':' . $to,
            function (\PDO $pdo, OrganizationContractResult $contract) use ($from, $to): OrganizationContractResult {
                $statement = $pdo->prepare(
                    'SELECT date, net_revenue, cost, gross_profit, units, orders, cost_complete_pct '
                    . 'FROM org_contract.daily_sales '
                    . 'WHERE date >= :from AND date <= :to '
                    . 'ORDER BY date ASC',
                );
                $statement->execute([
                    'from' => $from,
                    'to' => $to,
                ]);

                $rows = [];
                foreach ($statement->fetchAll() as $row) {
                    $date = (string) ($row['date'] ?? '');
                    if ($date === '' || $date < $from || $date > $to) {
                        continue;
                    }

                    $pct = $row['cost_complete_pct'] ?? null;
                    $rows[] = [
                        'date' => $date,
                        'net_revenue' => isset($row['net_revenue']) && $row['net_revenue'] !== null ? (string) $row['net_revenue'] : '0.00',
                        'cost' => isset($row['cost']) && $row['cost'] !== null ? (string) $row['cost'] : '0.00',
                        'gross_profit' => isset($row['gross_profit']) && $row['gross_profit'] !== null ? (string) $row['gross_profit'] : '0.00',
                        'units' => isset($row['units']) && $row['units'] !== null ? (string) $row['units'] : '0.000',
                        'orders' => (int) ($row['orders'] ?? 0),
                        'cost_complete_pct' => $pct !== null && (string) $pct !== '' ? (string) $pct : null,
                    ];
                }

                return OrganizationContractResult::ok($rows, $contract->asOf);
            },
        );
    }

    /**
     * @param callable(\PDO, OrganizationContractResult): OrganizationContractResult $reader
     */
    private function readView(string $slug, string $view, callable $reader): OrganizationContractResult
    {
        $cacheKey = $slug . ':' . $view;
        if (isset($this->results[$cacheKey])) {
            return $this->results[$cacheKey];
        }
        $cached = self::readDiskCache($cacheKey);
        if ($cached !== null) {
            return $this->results[$cacheKey] = $cached;
        }

        // Verify contract_version === 1 once per organization per request before reading any other view.
        $contract = $this->contractInfo($slug);
        if (!$contract->isOk()) {
            return $this->results[$cacheKey] = $contract;
        }

        $opened = $this->factory->open($slug);
        if ($opened['pdo'] === null) {
            return $this->results[$cacheKey] = OrganizationContractResult::unreachable();
        }

        try {
            $result = $reader($opened['pdo'], $contract);
            if ($result->isOk()) {
                self::writeDiskCache($cacheKey, $result);
            }
            return $this->results[$cacheKey] = $result;
        } catch (\Throwable $exception) {
            $this->logReadFailure($slug, $exception::class);

            return $this->results[$cacheKey] = OrganizationContractResult::unreachable();
        }
    }

    private static function isValidDateString(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    private function logReadFailure(string $slug, string $exceptionClass): void
    {
        $this->logger->error('Organization contract read failed.', [
            'organization' => $slug,
            'exception' => $exceptionClass,
        ]);
    }

    public function invalidate(string $slug): void
    {
        $prefix = $slug . ':';
        foreach (array_keys($this->results) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->results[$key]);
            }
        }
        self::clearSlug($slug);
    }

    public static function clearSlug(string $slug): void
    {
        $dir = sys_get_temp_dir() . '/gfh-contract-cache';
        if (!is_dir($dir)) {
            return;
        }
        $safeSlug = preg_replace('/[^a-z0-9_-]/i', '_', $slug) ?: 'org';
        foreach (glob($dir . '/' . $safeSlug . '--*.cache') ?: [] as $file) {
            @unlink($file);
        }
    }

    public static function clearCache(): void
    {
        $dir = sys_get_temp_dir() . '/gfh-contract-cache';
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*.cache') ?: [] as $file) {
            @unlink($file);
        }
    }

    private static function cacheFile(string $key): string
    {
        $slug = explode(':', $key, 2)[0];
        $safeSlug = preg_replace('/[^a-z0-9_-]/i', '_', $slug) ?: 'org';

        return sys_get_temp_dir() . '/gfh-contract-cache/' . $safeSlug . '--' . md5($key) . '.cache';
    }

    private static function readDiskCache(string $key): ?OrganizationContractResult
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }
        $file = self::cacheFile($key);
        if (!is_file($file) || (time() - (int) @filemtime($file)) >= self::CACHE_TTL_SECONDS) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $val = @unserialize($raw, ['allowed_classes' => [OrganizationContractResult::class]]);
        return $val instanceof OrganizationContractResult ? $val : null;
    }

    private static function writeDiskCache(string $key, OrganizationContractResult $result): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $dir = sys_get_temp_dir() . '/gfh-contract-cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents(self::cacheFile($key), serialize($result), LOCK_EX);
    }
}