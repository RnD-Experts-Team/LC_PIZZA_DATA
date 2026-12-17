<?php

namespace App\Models\Incentives;

use Illuminate\Database\Eloquent\Model;

/** Someone from the "who worked where" file without a dashboard account yet. */
class IncPendingPerson extends Model
{
    protected $table = 'inc_pending_people';

    protected $guarded = ['id'];

    protected $casts = ['assignments' => 'array', 'shift' => 'integer', 'given_user_id' => 'integer'];

    public static function matchKey(?string $email, string $name): string
    {
        $email = trim((string) $email);

        return $email !== '' ? 'email:' . mb_strtolower($email) : 'name:' . mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));
    }
}
