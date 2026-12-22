<?php

namespace Iquesters\UserManagement\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\System\Traits\HasMetas;

class OtpAttempt extends Model
{
    use HasFactory;
    use HasMetas;

    protected $table = 'otp_attempts';

    protected $fillable = [
        'identifier_type',
        'identifier_value',
        'delivery_channel',
        'code_hash',
        'expires_at',
        'attempt_count',
        'max_attempts',
        'consumed_at',
        'last_sent_at',
        'request_ip',
        'user_agent',
        'delivery_status',
        'delivery_status_updated_at',
        'provider_message_id',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'attempt_count' => 'integer',
        'max_attempts' => 'integer',
        'expires_at' => 'datetime',
        'consumed_at' => 'datetime',
        'last_sent_at' => 'datetime',
        'delivery_status_updated_at' => 'datetime',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    protected $attributes = [
        'status' => 'active',
        'created_by' => null,
        'updated_by' => null,
    ];

    public function metas(): HasMany
    {
        return $this->hasMany(OtpAttemptMeta::class, 'ref_parent');
    }
}
