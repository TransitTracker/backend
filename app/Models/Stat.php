<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Events\ModelsPruned;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class Stat extends Model
{
    use MassPrunable;

    public int $prunableChunkSize = 10000;

    protected $guarded = [];

    protected $casts = [
        'data' => 'object',
    ];

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    /**
     * Get the prunable model query.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return static::where('created_at', '<=', $this->prunableCutoff());
    }

    /**
     * Prune old stats in bounded primary-key ranges to avoid full-table write locks
     * on recent rows when created_at is not indexed.
     */
    public function pruneAll(int $chunkSize = 10000): int
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Chunk size must be at least 1.');
        }

        $cutoff = $this->prunableCutoff();
        $cutoffString = $cutoff->toDateTimeString();

        $bounds = static::query()->toBase()
            ->selectRaw('MIN(id) as min_id, MAX(id) as max_id')
            ->first();

        if ($bounds === null || $bounds->min_id === null || $bounds->max_id === null) {
            return 0;
        }

        $cursor = (int) $bounds->min_id;
        $maxId = (int) $bounds->max_id;
        $total = 0;

        while ($cursor <= $maxId) {
            $batchEnd = min($cursor + $chunkSize - 1, $maxId);

            $range = static::query()->toBase()
                ->whereBetween('id', [$cursor, $batchEnd])
                ->selectRaw('MAX(id) as max_batch_id, MIN(created_at) as min_created_at')
                ->first();

            if ($range === null || $range->max_batch_id === null) {
                $nextId = static::query()->toBase()
                    ->where('id', '>', $batchEnd)
                    ->where('id', '<=', $maxId)
                    ->min('id');

                if ($nextId === null) {
                    break;
                }

                $cursor = (int) $nextId;

                continue;
            }

            if ($range->min_created_at !== null && Carbon::parse((string) $range->min_created_at)->lte($cutoff)) {
                $deleted = static::query()->toBase()
                    ->whereBetween('id', [$cursor, $batchEnd])
                    ->where('created_at', '<=', $cutoffString)
                    ->delete();

                if ($deleted > 0) {
                    $total += $deleted;

                    event(new ModelsPruned(static::class, $total));
                }
            }

            $cursor = $batchEnd + 1;
        }

        return $total;
    }

    protected function prunableCutoff(): Carbon
    {
        return now()->subMonth();
    }
}
