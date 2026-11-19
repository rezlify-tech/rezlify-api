<?php

namespace App\Models;

use App\Support\ImageStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A photo on a portfolio project. */
class PortfolioPhoto extends Model
{
    public $timestamps = false;

    protected $fillable = ['path', 'width', 'height', 'sort_order'];

    protected function casts(): array
    {
        return ['width' => 'integer', 'height' => 'integer', 'sort_order' => 'integer'];
    }

    public function url(): ?string
    {
        return ImageStore::url($this->path);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(PortfolioProject::class, 'portfolio_project_id');
    }
}
