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

    protected $fillable = ['user_id', 'theme', 'news', 'role', 'team'];

    protected $casts = ['news' => 'boolean'];
}
