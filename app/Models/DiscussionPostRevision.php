<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscussionPostRevision extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['parent_post_id' => 'integer', 'revision' => 'integer', 'hidden' => 'boolean', 'attachments' => 'encrypted:array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
