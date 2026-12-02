<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TrackFeedback extends Model
{
    public static function getTrackKey(string $title, string $artist): string
    {
        return hash('sha256', mb_strtolower(trim($title)) . '|' . mb_strtolower(trim($artist)));
    }
}
