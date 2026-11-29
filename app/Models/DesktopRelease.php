<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DesktopRelease extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_WITHDRAWN = 'withdrawn';

    public const MODES = ['offer', 'auto'];

    protected $fillable = ['version', 'notes', 'status', 'mode', 'published_at', 'published_by', 'withdrawn_at'];

    protected $casts = [
        'published_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    /** @return HasMany<DesktopReleaseArtifact, $this> */
    public function artifacts(): HasMany
    {
        return $this->hasMany(DesktopReleaseArtifact::class);
    }

    /** @return BelongsTo<User, $this> */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
