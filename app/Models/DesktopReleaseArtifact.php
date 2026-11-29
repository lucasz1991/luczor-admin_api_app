<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DesktopReleaseArtifact extends Model
{
    protected $fillable = ['desktop_release_id', 'platform', 'filename', 'sha256', 'size', 'signature'];

    protected $casts = ['size' => 'integer'];

    protected $hidden = ['signature'];

    /** @return BelongsTo<DesktopRelease, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(DesktopRelease::class, 'desktop_release_id');
    }
}
