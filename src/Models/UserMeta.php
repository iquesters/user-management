<?php

namespace Iquesters\UserManagement\Models;

use Iquesters\Foundation\Support\Author;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserMeta extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'user_metas';

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'ref_parent',
        'meta_key',
        'meta_value',
        'status',
        'created_by',
        'updated_by',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'ref_parent' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    /** Saved by the person signed in, else by the system, unless the code names someone (foundation Support\Author). */
    protected static function booted(): void
    {
        static::saving(function (self $meta) {
            if (! $meta->isDirty('updated_by') || $meta->updated_by === null) {
                $meta->updated_by = Author::current();
            }
            if (! $meta->exists && $meta->created_by === null) {
                $meta->created_by = Author::current();
            }
        });
    }

    /**
     * The attributes that should have default values.
     *
     * @var array
     */
    protected $attributes = [
        'status' => 'unknown',
        'created_by' => null,
        'updated_by' => null,
    ];
}
