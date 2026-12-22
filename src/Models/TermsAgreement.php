<?php

namespace Iquesters\UserManagement\Models;

use Illuminate\Database\Eloquent\Model;

/** One agreement to the Terms and Privacy policy: which version, when (Support\Terms::record). */
class TermsAgreement extends Model
{
    protected $table = 'user_terms_agreements';

    protected $fillable = ['user_id', 'version', 'accepted_at'];

    protected $casts = ['user_id' => 'integer', 'accepted_at' => 'datetime'];
}
