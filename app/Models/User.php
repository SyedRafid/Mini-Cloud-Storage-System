<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class User extends Model
{
    protected $fillable = ['name', 'email', 'storage_limit', 'storage_used'];

    protected $casts = [
        'storage_limit' => 'integer',
        'storage_used'  => 'integer',
    ];

    // 500 MB in bytes
    const DEFAULT_STORAGE_LIMIT = 524288000;

    public function userFiles(): HasMany
    {
        return $this->hasMany(UserFile::class);
    }

    public function activeFiles(): HasMany
    {
        return $this->hasMany(UserFile::class)->whereNull('deleted_at');
    }

    public function getRemainingStorageAttribute(): int
    {
        return max(0, $this->storage_limit - $this->storage_used);
    }

    public function canUpload(int $fileSize): bool
    {
        return ($this->storage_used + $fileSize) <= $this->storage_limit;
    }
}
