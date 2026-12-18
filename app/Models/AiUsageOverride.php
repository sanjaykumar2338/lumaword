<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'daily_limit', 'monthly_limit'])]
class AiUsageOverride extends Model
{
    protected function casts(): array
    {
        return ['daily_limit' => 'integer', 'monthly_limit' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
