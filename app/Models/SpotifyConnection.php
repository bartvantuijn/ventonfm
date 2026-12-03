<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use RuntimeException;

class SpotifyConnection extends Model
{
    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'access_token',
        'refresh_token',
        'playback_key',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
        ];
    }

    public static function hasEncryptionKey(): bool
    {
        try {
            static::currentEncrypter();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public static function currentEncrypter(): Encrypter
    {
        // Keep saved tokens readable when the application key changes.
        $key = config('services.spotify.encryption_key', '');

        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }

        return new Encrypter($key, 'AES-256-CBC');
    }
}
