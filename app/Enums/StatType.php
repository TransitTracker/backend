<?php

namespace App\Enums;

enum StatType: string
{
    case VehicleTotal = 'vehicleTotal';

    /**
     * Get the CSV header columns for this stat type.
     *
     * @return list<string>
     */
    public function csvColumns(bool $includeTimestamps = true): array
    {
        $columns = match ($this) {
            self::VehicleTotal => ['id', 'agency', 'count', 'time'],
        };

        if ($includeTimestamps) {
            $columns[] = 'created_at';
            $columns[] = 'updated_at';
        }

        return $columns;
    }

    /**
     * Format a stat row into CSV values matching {@see self::csvColumns()}.
     *
     * @param  array<string, mixed>  $data
     * @return list<int|float|string|null>
     */
    public function toCsvRow(
        int|string $id,
        array $data,
        bool $includeTimestamps = true,
        ?string $createdAt = null,
        ?string $updatedAt = null,
    ): array {
        $row = match ($this) {
            self::VehicleTotal => [
                $id,
                isset($data['agency']) && is_scalar($data['agency']) ? (string) $data['agency'] : null,
                isset($data['count']) && is_numeric($data['count']) ? (int) $data['count'] : null,
                isset($data['time']) && is_numeric($data['time']) ? (int) $data['time'] : null,
            ],
        };

        if ($includeTimestamps) {
            $row[] = $createdAt;
            $row[] = $updatedAt;
        }

        return $row;
    }

    /**
     * Get all supported stat type values.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
