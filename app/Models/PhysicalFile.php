<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PhysicalFile extends Model
{
    protected $fillable = ['file_hash', 'file_size'];

    protected $casts = [
        'file_size' => 'integer',
    ];

    public function userFiles(): HasMany
    {
        return $this->hasMany(UserFile::class);
    }
}

