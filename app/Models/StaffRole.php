<?php

namespace App\Models;

use App\Support\StaffPermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A named set of staff permissions. See App\Support\StaffPermissions and the staff_roles migration. */
class StaffRole extends Model
{
    public const SUPER_ADMIN = 'super-admin';

    public const MODERATOR = 'moderator';

    protected $fillable = ['slug', 'name', 'description', 'permissions'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'is_system' => 'boolean'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->slug === self::SUPER_ADMIN;
    }

    public function allows(string $permission): bool
    {
        $granted = $this->permissions ?? [];

        return in_array('*', $granted, true) || in_array($permission, $granted, true);
    }

    /** @return list<string> every permission this role gives */
    public function granted(): array
    {
        $granted = $this->permissions ?? [];

        return in_array('*', $granted, true) ? StaffPermissions::keys() : array_values(array_intersect(StaffPermissions::keys(), $granted));
    }

    public static function idFor(string $slug): ?int
    {
        return static::where('slug', $slug)->value('id');
    }
}
