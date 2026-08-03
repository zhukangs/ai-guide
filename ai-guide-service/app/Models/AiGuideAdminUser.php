<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiGuideAdminUser extends Model
{
    protected $table = 'ai_guide_admin_users';
    protected $guarded = [];
    protected $hidden = ['password'];
    protected $casts = ['enabled' => 'boolean'];
    protected $dates = ['last_login_at'];

    public function permissions(): array
    {
        $permissions = json_decode((string) $this->permissions_json, true);
        return is_array($permissions) ? $permissions : [];
    }
}
