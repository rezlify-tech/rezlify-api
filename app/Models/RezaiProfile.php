<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** A person's choices in Rezlify AI. Having one means the setup screens are done. */
class RezaiProfile extends Model
{
    use HasUlids;

    public const ROLES = ['business', 'creator', 'designer', 'developer', 'church_ngo', 'sales', 'student', 'other'];

    public const TEAMS = ['1', '2-9', '10-49', '50-199', '200+'];

    protected $fillable = ['user_id', 'theme', 'news', 'role', 'team', 'business'];

    protected $casts = ['news' => 'boolean', 'business' => 'array'];

    /** What can be saved about a business, and what each is called when the builder reads it. */
    public const BUSINESS = ['name' => 'Business name', 'phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'email' => 'Email',
        'address' => 'Address', 'hours' => 'Opening hours', 'services' => 'Services and prices', 'links' => 'Social media and links'];

    public function businessText(): string
    {
        $lines = [];
        foreach (self::BUSINESS as $key => $label) {
            $value = trim((string) ($this->business[$key] ?? ''));
            if ($value !== '') {
                $lines[] = "{$label}: {$value}";
            }
        }

        return implode("\n", $lines);
    }
}
