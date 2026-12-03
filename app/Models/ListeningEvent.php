<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ListeningEvent extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'played_at' => 'datetime',
            'skipped' => 'boolean',
        ];
    }

    public static function getStartingTracks(): Collection
    {
        $tracks = static::query()
            ->where('ms_played', '>=', 30000)
            ->where(fn ($query) => $query->where('skipped', false)->orWhereNull('skipped'))
            ->select('title', 'artist')
            ->selectRaw('COUNT(*) AS plays, COUNT(DISTINCT DATE(played_at)) AS listening_days, MAX(played_at) AS last_played')
            ->groupBy('title', 'artist')
            ->get();

        $tracks = $tracks->toBase()->map(function (self $track): array {
            $days = max(0, now()->diffInDays($track->last_played, true));

            // Repeated listening across days matters; older favourites retain some weight.
            return [
                'title' => $track->title,
                'artist' => $track->artist,
                'recording_mbid' => null,
                'weight' => (log1p($track->plays) + log1p($track->listening_days)) * (0.5 + 0.5 * exp(-$days / 180)),
            ];
        })->sortByDesc('weight');
        $highestScore = $tracks->max('weight') ?: 1;

        return $tracks->take(10)->map(fn (array $track): array => [
            ...$track,
            'weight' => 2 * $track['weight'] / $highestScore,
        ])->values();
    }
}
