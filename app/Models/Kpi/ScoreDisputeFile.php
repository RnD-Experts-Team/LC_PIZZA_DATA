<?php

namespace App\Models\Kpi;

use Illuminate\Database\Eloquent\Model;

/** A file sent with a dispute, on the public disk. */
class ScoreDisputeFile extends Model
{
    protected $fillable = ['dispute_id', 'file_path', 'original_name', 'mime_type'];
}
