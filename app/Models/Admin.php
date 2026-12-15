<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Admin extends Authenticatable
{
    use Notifiable;

    protected $fillable = ['name', 'email', 'password', 'role', 'accessible_menus'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password'         => 'hashed',
            'accessible_menus' => 'array',
        ];
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function canAccessMenu(string $key): bool
    {
        // 売上・請求管理は一旦本人（黒川さん）だけに限定する暫定措置。
        // 他の管理者にも開放する際はこの特例を削除するだけでよい。
        if ($key === 'billing') {
            return $this->email === 'info@mkgrp.biz';
        }

        if ($this->isAdmin()) return true;
        return in_array($key, $this->accessible_menus ?? []);
    }
}
