<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoerReviewCategory extends Model
{
    public $timestamps = false;

    protected $fillable = ['goer_review_id', 'position', 'name', 'points', 'total_points', 'score'];

    protected $casts = ['score' => 'float'];
}
