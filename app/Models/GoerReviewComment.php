<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoerReviewComment extends Model
{
    public $timestamps = false;

    protected $fillable = ['goer_review_answer_id', 'position', 'kind', 'comment'];
}
