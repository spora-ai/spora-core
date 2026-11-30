<?php

declare(strict_types=1);

namespace Spora\Models;

use Delight\Auth\Role;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spora\Auth\UserRole;

/**
 * @property int         $id
 * @property string     $email
 * @property string     $username
 * @property int        $status
 * @property int        $verified
 * @property int        $registered
 * @property string|null $password
 * @property int|null   $resettable
 * @property int        $roles_mask
 * @property int        $force_logout
 * @property int|null    $last_login
 * @property string|null $name
 * @property \Illuminate\Support\Carbon|null $date_of_birth
 * @property string|null $about_me
 * @property float|null  $height_cm
 * @property float|null  $weight_kg
 * @property string|null $locale        Catalogue code, or null for "auto" — see {@see \Spora\I18n\LocaleResolver}. Written only by {@see \Spora\Http\UserLocaleController}.
 * @property-read Collection<int, PrincipalLocation> $locations
 * @method static User|null find(mixed $id, array $columns = ['*'])
 * @method static \Illuminate\Database\Eloquent\Builder where(string $column, mixed $operator = null, mixed $value = null)
 */
final class User extends Model
{
    /** @var string */
    protected $table = 'users';

    /** @var list<string> */
    protected $fillable = [
        'email',
        'password',
        'username',
        'status',
        'verified',
        'resettable',
        'roles_mask',
        'registered',
        'last_login',
        'force_logout',
        'name',
        'date_of_birth',
        'about_me',
        'height_cm',
        'weight_kg',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'date_of_birth' => 'date',
        'height_cm'     => 'float',
        'weight_kg'     => 'float',
    ];

    public function agent(): HasOne
    {
        return $this->hasOne(Agent::class);
    }

    /**
     * The locations saved for this user.
     *
     * The rows live on the principal (`principal_locations.principal_id`),
     * so the accessor walks the user's user-principal. A group-principal's
     * locations belong to the group, not to the user who happens to be in
     * it.
     *
     * The service layer reads them through `PrincipalLocationService`; this
     * is the model-level path for a caller that holds a `User`.
     */
    protected function locations(): Attribute
    {
        return Attribute::make(
            get: fn(): Collection => $this->principalLocations(),
        );
    }

    public function principal(): HasOne
    {
        return $this->hasOne(Principal::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'group_memberships')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(GroupMembership::class);
    }

    public function hasRole(int $role): bool
    {
        return (bool) ($this->roles_mask & $role);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::ADMIN);
    }

    public function canAccessConsole(): bool
    {
        return $this->isAdmin() || $this->hasRole(UserRole::CONSOLE);
    }

    public function canCreateGroup(): bool
    {
        return $this->isAdmin() || $this->hasRole(UserRole::CREATE_GROUP);
    }

    public function canCreateAgent(): bool
    {
        return $this->isAdmin() || $this->hasRole(UserRole::CREATE_AGENT);
    }

    /**
     * @return Collection<int, PrincipalLocation>
     */
    private function principalLocations(): Collection
    {
        $principal = $this->principal()->first();
        if (!$principal instanceof Principal) {
            return new Collection();
        }

        return $principal->locations()->get();
    }
}
