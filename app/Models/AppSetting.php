<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class AppSetting extends Model
{
    public const HARGA_TAMPIL_GLOBAL = 'harga_tampil_global';

    protected $fillable = ['key', 'value'];

    private static function cacheKey(string $key): string
    {
        return 'app_setting.'.$key;
    }

    /**
     * Ambil nilai pengaturan (disimpan sebagai JSON, di-cache hingga diubah lewat put()).
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $row = Cache::rememberForever(static::cacheKey($key), function () use ($key): array {
            $setting = static::query()->where('key', $key)->first();

            return ['exists' => $setting !== null, 'value' => $setting?->value];
        });

        if (! $row['exists'] || $row['value'] === null) {
            return $default;
        }

        return json_decode($row['value'], true);
    }

    public static function put(string $key, mixed $value): void
    {
        static::query()->updateOrCreate(['key' => $key], ['value' => json_encode($value)]);

        Cache::forget(static::cacheKey($key));
    }

    /**
     * Saklar global tampilan harga ke publik (bawaan: tampil).
     */
    public static function publicPricesEnabled(): bool
    {
        return (bool) static::get(static::HARGA_TAMPIL_GLOBAL, true);
    }
}
