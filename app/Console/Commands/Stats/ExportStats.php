<?php

namespace App\Console\Commands\Stats;

use App\Enums\StatType;
use App\Models\Stat;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;

class ExportStats extends Command
{
    private const int MAX_OPEN_HANDLES = 16;

    private const int WRITE_BUFFER_BYTES = 65536;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'stats:export
                            {--type=vehicleTotal : The stat type to export}
                            {--year= : Export only stats belonging to this ISO week-year (e.g. 2025)}
                            {--without-timestamps : Exclude created_at and updated_at columns}
                            {--path= : Directory where weekly CSV files will be written (defaults to storage/app/exports/stats)}
                            {--chunk=10000 : Number of primary key IDs to scan per query batch}
                            {--from-id= : Start exporting from this stat ID (inclusive)}
                            {--to-id= : Stop exporting at this stat ID (inclusive)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Export stats into weekly CSV files';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rawType = $this->option('type');
        $statType = is_string($rawType) ? StatType::tryFrom($rawType) : null;

        if ($statType === null) {
            $supported = implode(', ', StatType::values());
            $this->error(sprintf('Unsupported stat type [%s]. Supported types: %s.', is_scalar($rawType) ? (string) $rawType : '', $supported));

            return Command::FAILURE;
        }

        $year = $this->parseYearOption();

        if ($year === false) {
            $this->error('The --year option must be a valid 4-digit year (e.g. 2025).');

            return Command::FAILURE;
        }

        $chunkSize = $this->parsePositiveIntOption('chunk');

        if ($chunkSize === false || $chunkSize === null) {
            $this->error('The --chunk option must be a positive integer.');

            return Command::FAILURE;
        }

        $fromId = $this->parsePositiveIntOption('from-id');

        if ($fromId === false) {
            $this->error('The --from-id option must be a positive integer.');

            return Command::FAILURE;
        }

        $toId = $this->parsePositiveIntOption('to-id');

        if ($toId === false) {
            $this->error('The --to-id option must be a positive integer.');

            return Command::FAILURE;
        }

        if ($fromId !== null && $toId !== null && $fromId > $toId) {
            $this->error('The --from-id option cannot be greater than --to-id.');

            return Command::FAILURE;
        }

        $includeTimestamps = ! (bool) $this->option('without-timestamps');
        $outputDirectory = $this->resolveOutputDirectory();

        $connection = (new Stat)->getConnection();
        $wasLoggingQueries = $connection->logging();
        $connection->disableQueryLog();

        $openHandles = [];
        $initializedWeeks = [];

        try {
            $boundsQuery = Stat::query()->toBase()->selectRaw('MIN(id) as min_id, MAX(id) as max_id');

            if ($fromId !== null) {
                $boundsQuery->where('id', '>=', $fromId);
            }

            if ($toId !== null) {
                $boundsQuery->where('id', '<=', $toId);
            }

            $bounds = $boundsQuery->first();

            if ($bounds === null || $bounds->min_id === null || $bounds->max_id === null) {
                $this->info("No stats found to export for type [{$statType->value}].");

                return Command::SUCCESS;
            }

            $minId = (int) $bounds->min_id;
            $maxId = (int) $bounds->max_id;

            $dateTimeZone = new DateTimeZone((string) config('app.timezone', 'UTC'));
            $yearRange = null;

            if ($year !== null) {
                $yearStart = (new DateTimeImmutable('now', $dateTimeZone))
                    ->setISODate($year, 1)
                    ->setTime(0, 0, 0)
                    ->format('Y-m-d H:i:s');
                $yearEnd = (new DateTimeImmutable('now', $dateTimeZone))
                    ->setISODate($year + 1, 1)
                    ->setTime(0, 0, 0)
                    ->format('Y-m-d H:i:s');
                $yearRange = [$yearStart, $yearEnd];

                if (($maxId - $minId) > ($chunkSize * 4)) {
                    $narrowedBounds = $this->narrowIdBoundsForDateRange($minId, $maxId, $yearStart, $yearEnd, $chunkSize);

                    if ($narrowedBounds === null) {
                        $this->info("No stats found to export for type [{$statType->value}] in year [{$year}].");

                        return Command::SUCCESS;
                    }

                    [$minId, $maxId] = $narrowedBounds;
                }
            }

            $totalIdSpan = ($maxId - $minId) + 1;

            $selectColumns = $includeTimestamps
                ? ['id', 'data', 'created_at', 'updated_at']
                : ['id', 'data', 'created_at'];

            $headers = $statType->csvColumns($includeTimestamps);

            $weekCache = [];
            $directoryEnsured = false;
            $lastWeekKey = null;
            $lastHandle = null;
            $exportedRows = 0;
            $lastExportedId = null;

            $progressBar = $this->output->createProgressBar($totalIdSpan);
            $progressBar->setFormat(' %current%/%max% IDs [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %memory:6s%');
            $progressBar->start();

            $cursor = $minId;

            while ($cursor <= $maxId) {
                $batchEnd = min($cursor + $chunkSize - 1, $maxId);

                $query = Stat::query()->toBase()
                    ->select($selectColumns)
                    ->whereBetween('id', [$cursor, $batchEnd])
                    ->where('type', $statType->value);

                if ($yearRange !== null) {
                    $query->where('created_at', '>=', $yearRange[0])
                        ->where('created_at', '<', $yearRange[1]);
                }

                $rows = $query->orderBy('id')->get();

                if ($rows->isEmpty()) {
                    $nextId = Stat::query()->toBase()
                        ->where('id', '>', $batchEnd)
                        ->where('id', '<=', $maxId)
                        ->min('id');

                    if ($nextId === null) {
                        $progressBar->advance(($maxId - $cursor) + 1);
                        break;
                    }

                    $nextCursor = (int) $nextId;
                    $progressBar->advance($nextCursor - $cursor);
                    $cursor = $nextCursor;

                    continue;
                }

                foreach ($rows as $row) {
                    $decoded = json_decode((string) $row->data, true);
                    $data = is_array($decoded) ? $decoded : [];

                    $createdAt = $row->created_at !== null ? (string) $row->created_at : null;
                    $updatedAt = $includeTimestamps && $row->updated_at !== null ? (string) $row->updated_at : null;

                    $weekKey = $this->resolveWeekKey($createdAt, $data, $dateTimeZone, $weekCache);

                    if ($weekKey !== $lastWeekKey || $lastHandle === null) {
                        if (! $directoryEnsured) {
                            File::ensureDirectoryExists($outputDirectory);
                            $directoryEnsured = true;
                        }

                        $lastHandle = $this->getFileHandle(
                            $weekKey,
                            $statType,
                            $outputDirectory,
                            $headers,
                            $openHandles,
                            $initializedWeeks,
                        );
                        $lastWeekKey = $weekKey;
                    }

                    $csvRow = $statType->toCsvRow(
                        id: (int) $row->id,
                        data: $data,
                        includeTimestamps: $includeTimestamps,
                        createdAt: $createdAt,
                        updatedAt: $updatedAt,
                    );

                    if (fputcsv($lastHandle, $csvRow, ',', '"', '') === false) {
                        throw new RuntimeException("Failed writing stat [{$row->id}] to weekly CSV [{$weekKey}].");
                    }

                    $exportedRows++;
                    $lastExportedId = (int) $row->id;
                }

                $nextCursor = $batchEnd + 1;
                $progressBar->advance($nextCursor - $cursor);
                $cursor = $nextCursor;
            }

            $progressBar->finish();
            $this->newLine();

            if ($exportedRows === 0) {
                $message = $year !== null
                    ? "No stats found to export for type [{$statType->value}] in year [{$year}]."
                    : "No stats found to export for type [{$statType->value}].";

                $this->info($message);

                return Command::SUCCESS;
            }

            $this->info(sprintf(
                'Exported %s stat(s) into %d weekly CSV file(s) in [%s] (last ID: %d).',
                number_format($exportedRows),
                count($initializedWeeks),
                $outputDirectory,
                $lastExportedId,
            ));

            return Command::SUCCESS;
        } finally {
            $this->closeFileHandles($openHandles);

            if ($wasLoggingQueries) {
                $connection->enableQueryLog();
            }
        }
    }

    /**
     * Parse an optional 4-digit year CLI option.
     *
     * Returns null when omitted, the integer year when valid, or false when invalid.
     */
    private function parseYearOption(): int|false|null
    {
        $year = $this->parsePositiveIntOption('year');

        if ($year === null || $year === false) {
            return $year;
        }

        return ($year >= 1970 && $year <= 9999) ? $year : false;
    }

    /**
     * Narrow primary-key bounds for a chronological date window via binary search on id,
     * avoiding full-table scans when created_at is not indexed.
     *
     * @return array{0: int, 1: int}|null
     */
    private function narrowIdBoundsForDateRange(
        int $minId,
        int $maxId,
        string $rangeStart,
        string $rangeEnd,
        int $padding,
    ): ?array {
        $lowerId = $this->findLowerBoundId($minId, $maxId, $rangeStart);

        if ($lowerId === null) {
            return null;
        }

        $upperId = $this->findUpperBoundId($lowerId, $maxId, $rangeEnd);

        if ($upperId === null || $lowerId > $upperId) {
            return null;
        }

        return [
            max($minId, $lowerId - $padding),
            min($maxId, $upperId + $padding),
        ];
    }

    /**
     * Find the smallest primary key ID in [$minId, $maxId] with created_at >= $targetTimestamp.
     */
    private function findLowerBoundId(int $minId, int $maxId, string $targetTimestamp): ?int
    {
        $low = $minId;
        $high = $maxId;
        $result = null;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);

            $probe = Stat::query()->toBase()
                ->select(['id', 'created_at'])
                ->where('id', '>=', $mid)
                ->where('id', '<=', $high)
                ->whereNotNull('created_at')
                ->orderBy('id')
                ->first();

            if ($probe === null) {
                $high = $mid - 1;

                continue;
            }

            $probeId = (int) $probe->id;

            if ((string) $probe->created_at >= $targetTimestamp) {
                $result = $probeId;
                $high = $mid - 1;
            } else {
                $low = $probeId + 1;
            }
        }

        return $result;
    }

    /**
     * Find the largest primary key ID in [$minId, $maxId] with created_at < $targetTimestamp.
     */
    private function findUpperBoundId(int $minId, int $maxId, string $targetTimestamp): ?int
    {
        $low = $minId;
        $high = $maxId;
        $result = null;

        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);

            $probe = Stat::query()->toBase()
                ->select(['id', 'created_at'])
                ->where('id', '>=', $mid)
                ->where('id', '<=', $high)
                ->whereNotNull('created_at')
                ->orderBy('id')
                ->first();

            if ($probe === null) {
                $high = $mid - 1;

                continue;
            }

            $probeId = (int) $probe->id;

            if ((string) $probe->created_at < $targetTimestamp) {
                $result = $probeId;
                $low = $probeId + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return $result;
    }

    /**
     * Parse an optional positive integer CLI option.
     *
     * Returns null when omitted, the integer when valid, or false when invalid.
     */
    private function parsePositiveIntOption(string $name): int|false|null
    {
        $value = $this->option($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            return false;
        }

        $parsed = (int) $value;

        return $parsed >= 1 ? $parsed : false;
    }

    private function resolveOutputDirectory(): string
    {
        $path = $this->option('path');

        if (is_string($path) && trim($path) !== '') {
            $trimmed = trim($path);

            return rtrim($trimmed, '/\\') ?: DIRECTORY_SEPARATOR;
        }

        return storage_path('app/exports/stats');
    }

    /**
     * Resolve the ISO week key (e.g. "2026-W51") for a stat row, caching by calendar date.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $weekCache
     */
    private function resolveWeekKey(?string $createdAt, array $data, DateTimeZone $dateTimeZone, array &$weekCache): string
    {
        if ($createdAt !== null && strlen($createdAt) >= 10) {
            $date = substr($createdAt, 0, 10);

            if (isset($weekCache[$date])) {
                return $weekCache[$date];
            }

            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $dateTimeZone);

            if ($parsed !== false && $parsed->format('Y-m-d') === $date) {
                return $weekCache[$date] = $parsed->format('o-\WW');
            }
        }

        if (isset($data['time']) && is_numeric($data['time'])) {
            $timestamp = (int) $data['time'];
            $dateTime = (new DateTimeImmutable('@'.$timestamp))->setTimezone($dateTimeZone);
            $date = $dateTime->format('Y-m-d');

            return $weekCache[$date] ??= $dateTime->format('o-\WW');
        }

        return 'unknown';
    }

    /**
     * Return a buffered file handle for the given ISO week, maintaining a bounded LRU handle pool.
     *
     * @param  list<string>  $headers
     * @param  array<string, resource>  $openHandles
     * @param  array<string, true>  $initializedWeeks
     * @return resource
     */
    private function getFileHandle(
        string $weekKey,
        StatType $statType,
        string $outputDirectory,
        array $headers,
        array &$openHandles,
        array &$initializedWeeks,
    ) {
        if (isset($openHandles[$weekKey])) {
            $handle = $openHandles[$weekKey];
            unset($openHandles[$weekKey]);
            $openHandles[$weekKey] = $handle;

            return $handle;
        }

        if (count($openHandles) >= self::MAX_OPEN_HANDLES) {
            $oldestWeek = array_key_first($openHandles);

            fclose($openHandles[$oldestWeek]);
            unset($openHandles[$oldestWeek]);
        }

        $filePath = $outputDirectory.DIRECTORY_SEPARATOR."{$statType->value}_{$weekKey}.csv";
        $alreadyInitialized = isset($initializedWeeks[$weekKey]);
        $handle = @fopen($filePath, $alreadyInitialized ? 'ab' : 'wb');

        if ($handle === false) {
            throw new RuntimeException("Unable to open export file [{$filePath}] for writing.");
        }

        stream_set_write_buffer($handle, self::WRITE_BUFFER_BYTES);

        if (! $alreadyInitialized) {
            if (fputcsv($handle, $headers, ',', '"', '') === false) {
                fclose($handle);

                throw new RuntimeException("Failed writing CSV header to [{$filePath}].");
            }

            $initializedWeeks[$weekKey] = true;
        }

        $openHandles[$weekKey] = $handle;

        return $handle;
    }

    /**
     * Flush and close all open CSV file handles.
     *
     * @param  array<string, resource>  $openHandles
     */
    private function closeFileHandles(array &$openHandles): void
    {
        foreach ($openHandles as $handle) {
            fclose($handle);
        }

        $openHandles = [];
    }
}
