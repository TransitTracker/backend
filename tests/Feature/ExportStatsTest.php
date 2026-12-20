<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ExportStatsTest extends TestCase
{
    private string $exportPath;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.timezone' => 'America/Toronto',
        ]);

        Schema::create('stats', function (Blueprint $table) {
            $table->increments('id');
            $table->string('type');
            $table->string('data');
            $table->unsignedInteger('region_id')->nullable();
            $table->timestamps();
        });

        $this->exportPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'stats-export-test-'.Str::uuid();
    }

    protected function tearDown(): void
    {
        if (File::isDirectory($this->exportPath)) {
            File::deleteDirectory($this->exportPath);
        }

        parent::tearDown();
    }

    public function test_exports_vehicle_total_stats_into_weekly_csv_files_with_timestamps_by_default(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 142, 'agency' => 'stm', 'time' => 1766984399], JSON_THROW_ON_ERROR),
                'created_at' => '2025-12-28 23:59:59',
                'updated_at' => '2025-12-28 23:59:59',
            ],
            [
                'id' => 2,
                'type' => 'otherStat',
                'data' => json_encode(['foo' => 'bar'], JSON_THROW_ON_ERROR),
                'created_at' => '2025-12-28 23:59:59',
                'updated_at' => '2025-12-28 23:59:59',
            ],
            [
                'id' => 3,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 0, 'agency' => 'exo', 'time' => 1766984400], JSON_THROW_ON_ERROR),
                'created_at' => '2025-12-29 00:00:00',
                'updated_at' => '2025-12-29 00:00:05',
            ],
            [
                'id' => 4,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 88, 'agency' => 'ttc', 'time' => 1767070800], JSON_THROW_ON_ERROR),
                'created_at' => '2025-12-30 10:15:00',
                'updated_at' => '2025-12-30 10:15:00',
            ],
        ]);

        $this->artisan('stats:export', [
            '--type' => 'vehicleTotal',
            '--path' => $this->exportPath,
        ])->assertSuccessful();

        $week52Path = $this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2025-W52.csv';
        $week01Path = $this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W01.csv';

        $this->assertFileExists($week52Path);
        $this->assertFileExists($week01Path);

        $this->assertSame([
            ['id', 'agency', 'count', 'time', 'created_at', 'updated_at'],
            ['1', 'stm', '142', '1766984399', '2025-12-28 23:59:59', '2025-12-28 23:59:59'],
        ], $this->readCsv($week52Path));

        $this->assertSame([
            ['id', 'agency', 'count', 'time', 'created_at', 'updated_at'],
            ['3', 'exo', '0', '1766984400', '2025-12-29 00:00:00', '2025-12-29 00:00:05'],
            ['4', 'ttc', '88', '1767070800', '2025-12-30 10:15:00', '2025-12-30 10:15:00'],
        ], $this->readCsv($week01Path));
    }

    public function test_excludes_created_at_and_updated_at_when_without_timestamps_flag_is_set(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 10,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 55, 'agency' => 'rtl', 'time' => 1767632400], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-05 12:00:00',
                'updated_at' => '2026-01-05 12:00:01',
            ],
        ]);

        $this->artisan('stats:export', [
            '--type' => 'vehicleTotal',
            '--without-timestamps' => true,
            '--path' => $this->exportPath,
        ])->assertSuccessful();

        $filePath = $this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W02.csv';

        $this->assertFileExists($filePath);
        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['10', 'rtl', '55', '1767632400'],
        ], $this->readCsv($filePath));
    }

    public function test_handles_sparse_id_gaps_small_chunks_and_id_range_bounds(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 2,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 10, 'agency' => 'stm', 'time' => 1767632400], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-05 12:00:00',
                'updated_at' => '2026-01-05 12:00:00',
            ],
            [
                'id' => 5,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 20, 'agency' => 'stm', 'time' => 1767632460], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-05 12:01:00',
                'updated_at' => '2026-01-05 12:01:00',
            ],
            [
                'id' => 500,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 30, 'agency' => 'stm', 'time' => 1767632520], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-05 12:02:00',
                'updated_at' => '2026-01-05 12:02:00',
            ],
            [
                'id' => 1000,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 40, 'agency' => 'stm', 'time' => 1767632580], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-05 12:03:00',
                'updated_at' => '2026-01-05 12:03:00',
            ],
        ]);

        $this->artisan('stats:export', [
            '--path' => $this->exportPath,
            '--chunk' => 2,
            '--from-id' => 5,
            '--to-id' => 500,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        $filePath = $this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W02.csv';

        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['5', 'stm', '20', '1767632460'],
            ['500', 'stm', '30', '1767632520'],
        ], $this->readCsv($filePath));
    }

    public function test_falls_back_to_data_time_in_app_timezone_and_unknown_week_when_created_at_is_missing(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 12, 'agency' => 'stm', 'time' => 1767574800], JSON_THROW_ON_ERROR),
                'created_at' => null,
                'updated_at' => null,
            ],
            [
                'id' => 2,
                'type' => 'vehicleTotal',
                'data' => '{invalid-json',
                'created_at' => null,
                'updated_at' => null,
            ],
        ]);

        $this->artisan('stats:export', [
            '--path' => $this->exportPath,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['1', 'stm', '12', '1767574800'],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W01.csv'));

        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['2', '', '', ''],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_unknown.csv'));
    }

    public function test_reopens_evicted_weekly_handles_without_duplicate_headers_and_overwrites_on_rerun(): void
    {
        $rows = [];
        $baseMonday = new \DateTimeImmutable('2026-01-05 12:00:00', new \DateTimeZone('America/Toronto'));

        for ($week = 0; $week < 18; $week++) {
            $date = $baseMonday->modify("+{$week} weeks");

            $rows[] = [
                'id' => $week + 1,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => $week, 'agency' => 'stm', 'time' => $date->getTimestamp()], JSON_THROW_ON_ERROR),
                'created_at' => $date->format('Y-m-d H:i:s'),
                'updated_at' => $date->format('Y-m-d H:i:s'),
            ];
        }

        // Revisit the first week after more than 16 other weeks forced its handle to be evicted.
        $rows[] = [
            'id' => 19,
            'type' => 'vehicleTotal',
            'data' => json_encode(['count' => 999, 'agency' => 'exo', 'time' => $baseMonday->getTimestamp() + 60], JSON_THROW_ON_ERROR),
            'created_at' => '2026-01-05 12:01:00',
            'updated_at' => '2026-01-05 12:01:00',
        ];

        DB::table('stats')->insert($rows);

        $this->artisan('stats:export', [
            '--path' => $this->exportPath,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        // Re-running should overwrite cleanly rather than appending duplicate rows.
        $this->artisan('stats:export', [
            '--path' => $this->exportPath,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        $firstWeekPath = $this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W02.csv';

        $this->assertCount(18, File::files($this->exportPath));
        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['1', 'stm', '0', (string) $baseMonday->getTimestamp()],
            ['19', 'exo', '999', (string) ($baseMonday->getTimestamp() + 60)],
        ], $this->readCsv($firstWeekPath));
    }

    public function test_reports_when_no_matching_stats_exist_without_creating_files(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'otherStat',
                'data' => json_encode(['count' => 5], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-05 12:00:00',
                'updated_at' => '2026-01-05 12:00:00',
            ],
        ]);

        $this->artisan('stats:export', [
            '--type' => 'vehicleTotal',
            '--path' => $this->exportPath,
        ])
            ->expectsOutput('No stats found to export for type [vehicleTotal].')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($this->exportPath);
    }

    public function test_rejects_unsupported_stat_type(): void
    {
        $this->artisan('stats:export', [
            '--type' => 'unsupportedType',
            '--path' => $this->exportPath,
        ])
            ->expectsOutput('Unsupported stat type [unsupportedType]. Supported types: vehicleTotal.')
            ->assertFailed();
    }

    public function test_exports_only_stats_matching_the_requested_iso_week_year_without_boundary_overlap(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 10, 'agency' => 'stm', 'time' => 1735534799], JSON_THROW_ON_ERROR),
                'created_at' => '2024-12-29 23:59:59',
                'updated_at' => '2024-12-29 23:59:59',
            ],
            [
                'id' => 2,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 20, 'agency' => 'stm', 'time' => 1735534800], JSON_THROW_ON_ERROR),
                'created_at' => '2024-12-30 00:00:00',
                'updated_at' => '2024-12-30 00:00:00',
            ],
            [
                'id' => 3,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 30, 'agency' => 'exo', 'time' => 1766984399], JSON_THROW_ON_ERROR),
                'created_at' => '2025-12-28 23:59:59',
                'updated_at' => '2025-12-28 23:59:59',
            ],
            [
                'id' => 4,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 40, 'agency' => 'ttc', 'time' => 1766984400], JSON_THROW_ON_ERROR),
                'created_at' => '2025-12-29 00:00:00',
                'updated_at' => '2025-12-29 00:00:00',
            ],
            [
                'id' => 5,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 50, 'agency' => 'ttc', 'time' => 1767366000], JSON_THROW_ON_ERROR),
                'created_at' => '2026-01-02 10:00:00',
                'updated_at' => '2026-01-02 10:00:00',
            ],
        ]);

        $this->artisan('stats:export', [
            '--year' => 2025,
            '--path' => $this->exportPath,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        $this->assertFileDoesNotExist($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2024-W52.csv');
        $this->assertFileExists($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2025-W01.csv');
        $this->assertFileExists($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2025-W52.csv');
        $this->assertFileDoesNotExist($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W01.csv');

        $this->artisan('stats:export', [
            '--year' => 2026,
            '--path' => $this->exportPath,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['2', 'stm', '20', '1735534800'],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2025-W01.csv'));

        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['3', 'exo', '30', '1766984399'],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2025-W52.csv'));

        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['4', 'ttc', '40', '1766984400'],
            ['5', 'ttc', '50', '1767366000'],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2026-W01.csv'));
    }

    public function test_narrows_large_id_span_via_binary_search_when_year_is_specified(): void
    {
        DB::table('stats')->insert([
            [
                'id' => 1,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 1, 'agency' => 'stm', 'time' => 1685577600], JSON_THROW_ON_ERROR),
                'created_at' => '2023-06-01 00:00:00',
                'updated_at' => '2023-06-01 00:00:00',
            ],
            [
                'id' => 50,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 2, 'agency' => 'stm', 'time' => 1717200000], JSON_THROW_ON_ERROR),
                'created_at' => '2024-06-01 00:00:00',
                'updated_at' => '2024-06-01 00:00:00',
            ],
            [
                'id' => 120,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 3, 'agency' => 'exo', 'time' => 1725148800], JSON_THROW_ON_ERROR),
                'created_at' => '2024-09-01 00:00:00',
                'updated_at' => '2024-09-01 00:00:00',
            ],
            [
                'id' => 250,
                'type' => 'vehicleTotal',
                'data' => json_encode(['count' => 4, 'agency' => 'ttc', 'time' => 1748736000], JSON_THROW_ON_ERROR),
                'created_at' => '2025-06-01 00:00:00',
                'updated_at' => '2025-06-01 00:00:00',
            ],
        ]);

        $this->artisan('stats:export', [
            '--year' => 2024,
            '--chunk' => 2,
            '--path' => $this->exportPath,
            '--without-timestamps' => true,
        ])->assertSuccessful();

        $this->assertCount(2, File::files($this->exportPath));
        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['50', 'stm', '2', '1717200000'],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2024-W22.csv'));
        $this->assertSame([
            ['id', 'agency', 'count', 'time'],
            ['120', 'exo', '3', '1725148800'],
        ], $this->readCsv($this->exportPath.DIRECTORY_SEPARATOR.'vehicleTotal_2024-W35.csv'));

        $this->artisan('stats:export', [
            '--year' => 2027,
            '--chunk' => 2,
            '--path' => $this->exportPath,
        ])
            ->expectsOutput('No stats found to export for type [vehicleTotal] in year [2027].')
            ->assertSuccessful();
    }

    public function test_rejects_invalid_year_option(): void
    {
        $this->artisan('stats:export', ['--year' => '25'])
            ->expectsOutput('The --year option must be a valid 4-digit year (e.g. 2025).')
            ->assertFailed();

        $this->artisan('stats:export', ['--year' => 'abc'])
            ->expectsOutput('The --year option must be a valid 4-digit year (e.g. 2025).')
            ->assertFailed();
    }

    public function test_rejects_invalid_numeric_options(): void
    {
        $this->artisan('stats:export', ['--chunk' => 0])
            ->expectsOutput('The --chunk option must be a positive integer.')
            ->assertFailed();

        $this->artisan('stats:export', ['--from-id' => 'abc'])
            ->expectsOutput('The --from-id option must be a positive integer.')
            ->assertFailed();

        $this->artisan('stats:export', ['--from-id' => 50, '--to-id' => 10])
            ->expectsOutput('The --from-id option cannot be greater than --to-id.')
            ->assertFailed();
    }

    /**
     * @return list<list<string|null>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        $this->assertNotFalse($handle);

        $rows = [];

        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = $row;
        }

        fclose($handle);

        return $rows;
    }
}
