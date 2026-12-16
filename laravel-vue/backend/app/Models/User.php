<?php

namespace App\Models;

use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    protected $fillable = ['name', 'email', 'password', 'role', 'is_active'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'locked_until' => 'immutable_datetime',
        ];
    }

    public function dealerships(): BelongsToMany
    {
        return $this->belongsToMany(Dealership::class)->orderBy('dealerships.id');
    }

    public function isGroupAdmin(): bool
    {
        return $this->role === UserRole::GroupAdmin;
    }

    /** @return list<int> dealership ids this user may see */
    public function visibleDealershipIds(): array
    {
        $query = $this->isGroupAdmin() ? Dealership::query() : $this->dealerships();

        return $query->orderBy('dealerships.id')->pluck('dealerships.id')->map(fn ($id) => (int) $id)->all();
    }

    public function canSeeDealership(int $dealershipId): bool
    {
        return $this->isGroupAdmin() || $this->dealerships()->whereKey($dealershipId)->exists();
    }
}
