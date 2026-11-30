<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseFaqWithdrawal extends Model
{
    protected $guarded = [];

    protected $hidden = ['reason'];

    protected function casts(): array
    {
        return ['course_faq_id' => 'integer', 'faq_revision' => 'integer', 'public_version' => 'integer', 'actor_id' => 'integer', 'reason' => 'encrypted'];
    }
}
