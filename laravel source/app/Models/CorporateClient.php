<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CorporateClient extends Model
{
    use HasFactory;

    protected $fillable = ['agent_id', 'name', 'contact_email', 'phone'];

    protected function casts(): array
    {
        return [];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
}
