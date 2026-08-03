<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiGuidePromptVersion extends Model
{
    protected $table = 'ai_guide_prompt_versions';
    protected $guarded = [];
    protected $dates = ['published_at'];
}
