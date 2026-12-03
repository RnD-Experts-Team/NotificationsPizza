<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;


class User extends Authenticatable
{
    use HasFactory, Notifiable;
    protected $fillable = [
        'id',
        'name',
        'email',
    ];

    protected $hidden = [
        'remember_token',
    ];

    /**
     * Users $userId may @mention, per services.announcements.mentions.scope:
     * `all` = everyone; `same_store` = users sharing an active store with
     * them (a user assigned to all stores sees, and is seen by, everyone).
     */
    public function scopeMentionableBy(Builder $query, int $userId): Builder
    {
        if (config('services.announcements.mentions.scope') !== 'same_store') {
            return $query;
        }

        $stores = UserStoreRole::query()
            ->where('user_id', $userId)
            ->where('active', true)
            ->pluck('store_id');

        if ($stores->contains(fn ($store) => $store === null || $store === 'all')) {
            return $query;
        }

        return $query->whereIn('id', function ($sub) use ($stores) {
            $sub->select('user_id')
                ->from('user_store_roles')
                ->where('active', true)
                ->where(function ($w) use ($stores) {
                    $w->whereIn('store_id', $stores->all())
                        ->orWhere('store_id', 'all')
                        ->orWhereNull('store_id');
                });
        });
    }
}
