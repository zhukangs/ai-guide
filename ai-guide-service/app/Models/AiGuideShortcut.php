<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiGuideShortcut extends Model
{
    protected $table = 'ai_guide_shortcuts';
    protected $guarded = [];
    protected $casts = ['enabled' => 'boolean'];
}
