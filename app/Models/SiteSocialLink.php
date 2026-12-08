<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteSocialLink extends Model
{
    protected $fillable = ['platform', 'url', 'position'];

    /** platform => web address a bare handle or number is placed in. */
    public const PLATFORMS = [
        'facebook' => 'https://facebook.com/',
        'instagram' => 'https://instagram.com/',
        'x' => 'https://x.com/',
        'tiktok' => 'https://tiktok.com/@',
        'youtube' => 'https://youtube.com/@',
        'linkedin' => 'https://linkedin.com/company/',
        'telegram' => 'https://t.me/',
        'whatsapp' => 'https://wa.me/',
        'website' => 'https://',
    ];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Turns what the owner typed (a full link, "@handle" or a phone number) into a safe https link.
     * Returns null for an empty value or a platform we don't offer.
     */
    public static function normalise(string $platform, string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || ! isset(self::PLATFORMS[$platform])) {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            $url = preg_replace('#^http://#i', 'https://', $value);
        } elseif ($platform === 'whatsapp') {
            $number = preg_replace('/\D+/', '', $value);
            if ($number === '') {
                return null;
            }
            // Nigerian numbers are often typed 0803…; chats need the country code.
            $number = str_starts_with($number, '0') ? '234'.substr($number, 1) : $number;
            $url = self::PLATFORMS['whatsapp'].$number;
        } else {
            $url = self::PLATFORMS[$platform].ltrim($value, '@/');
        }

        return filter_var($url, FILTER_VALIDATE_URL) !== false ? mb_substr($url, 0, 300) : null;
    }
}
