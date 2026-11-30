<?php

namespace App\Models\Traits;

use Illuminate\Database\Eloquent\Builder;

trait LatestPerUrl
{
    public function scopeLatestPerUrl(Builder $query, string $timestamp): void
    {
        $table = $this->getTable();
        $query->whereNotExists(function ($newer) use ($table, $timestamp): void {
            $newer->selectRaw('1')->from($table.' as newer')
                ->whereColumn('newer.site_id', $table.'.site_id')
                ->whereColumn('newer.url_hash', $table.'.url_hash')
                ->where(function ($newer) use ($table, $timestamp): void {
                    $newer->whereColumn('newer.'.$timestamp, '>', $table.'.'.$timestamp)
                        ->orWhere(fn ($newer) => $newer->whereColumn('newer.'.$timestamp, $table.'.'.$timestamp)
                            ->whereColumn('newer.id', '>', $table.'.id'));
                });
        });
    }
}
