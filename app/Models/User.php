<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name', 'username', 'password', 'role', 'cabang_id',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected $casts = [
        'password' => 'hashed',
    ];

    public function cabang()
    {
        return $this->belongsTo(Cabang::class);
    }

    public function mraItemStocks(): HasMany
    {
        return $this->hasMany(MraItemStock::class);
    }

    public function isAdminHo(): bool
    {
        return $this->role === 'admin_ho';
    }

    public function isMra(): bool
    {
        return $this->role === 'mra';
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['admin', 'adh'], true);
    }

    public function canViewAllData(): bool
    {
        return in_array($this->role, ['admin_ho', 'admin'], true);
    }

    public function isStaffCabang(): bool
    {
        return $this->role === 'staff_cabang';
    }

    public function roleLabel(): string
    {
        return match ($this->role) {
            'admin_ho' => 'Administrator',
            'admin' => 'Admin',
            'adh' => 'ADH',
            'mra' => 'MRA',
            default => 'Staff Cabang',
        };
    }
}
