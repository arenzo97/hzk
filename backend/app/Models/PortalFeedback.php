<?php

namespace App\Models;

use App\Enums\FeedbackStatus;
use Database\Factories\PortalFeedbackFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PortalFeedback extends Model
{
    /** @use HasFactory<PortalFeedbackFactory> */
    use HasFactory;

    protected $table = 'portal_feedback';

    protected $fillable = ['user_id', 'subject', 'message', 'status', 'resolved_at', 'resolved_by'];

    protected function casts(): array
    {
        return [
            'status' => FeedbackStatus::class,
            'resolved_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
