<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CalendarText extends Model
{
    protected $fillable = ['calendar_module_id', 'calendar_entry_id', 'body', 'updated_by'];

    public function module(): BelongsTo
    {
        return $this->belongsTo(CalendarModule::class, 'calendar_module_id');
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(CalendarEntry::class, 'calendar_entry_id');
    }
}
