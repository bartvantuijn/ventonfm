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

    public static function getStartingArtists(): Collection
    {
        // Count non-skipped listens of at least 30 seconds and their listening days.
        $tracks = static::query()
            ->where('ms_played', '>=', 30000)
            ->where(fn ($query) => $query->where('skipped', false)->orWhereNull('skipped'))
            ->select('artist', 'spotify_id')
            ->selectRaw('COUNT(*) AS plays, COUNT(DISTINCT DATE(played_at)) AS listening_days, MAX(played_at) AS last_played')
            ->groupBy('artist', 'spotify_id')
            ->get();

        // Use each artist's five strongest tracks to balance repetition and variety.
        $artists = $tracks->toBase()->groupBy('artist')->map(function (Collection $tracks, string $artist): array {
            $score = $tracks->map(function (ListeningEvent $track): float {
                $days = max(0, now()->diffInDays($track->last_played, true));

                // Repeated listening across days matters; older favourites retain some weight.
                return (log1p($track->plays) + log1p($track->listening_days)) * (0.5 + 0.5 * exp(-$days / 180));
            })->sortDesc()->take(5)->sum();

            return [
                'name' => $artist,
                'weight' => $score,
            ];
        })->sortByDesc('weight');

        // Limit history weights so they can be combined with Spotify and local likes.
        $highestScore = $artists->max('weight') ?: 1;

        return $artists->take(3)->map(fn (array $artist): array => [
            'name' => $artist['name'],
            'weight' => 2 * $artist['weight'] / $highestScore,
        ])->values();
    }
}
