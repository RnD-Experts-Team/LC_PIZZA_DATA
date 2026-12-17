<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

class IncAuditLog extends Model
{
    protected $table = 'inc_audit_log';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;
}
