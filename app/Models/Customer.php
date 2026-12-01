<?php

namespace App\Models;

use App\Traits\HasProfilePictureTrait;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Customer extends Authenticatable implements HasMedia
{
    use HasApiTokens, HasFactory, HasProfilePictureTrait, InteractsWithMedia, Notifiable, SoftDeletes;

    protected $fillable = ['first_name', 'last_name', 'email', 'email_verified_at', 'username', 'password', 'phone', 'timezone', 'balance', 'image', 'is_active', 'is_guest', 'customer_level_id', 'school_unit_id', 'credit_limit'];

    protected $hidden = [
        'username',
        'password',
        'remember_token',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
    ];

    protected $appends = [
        'profile_photo_url',
        'has_verified_email',
        'full_name',
    ];

    public function registerMediaConversions(?Media $media = null): void
    {
        $this
            ->addMediaConversion('thumb')
            ->fit(Fit::Contain, 300, 300)
            ->nonQueued();
    }

    public function address(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(CustomerSocialAccount::class);
    }

    public function reseller(): BelongsTo
    {
        return $this->belongsTo(Reseller::class);
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->profile_photo_url;
    }

    public function getHasVerifiedEmailAttribute(): ?bool
    {
        return $this->email_verified_at !== null;
    }

    public function getFullNameAttribute(): string
    {
        return $this->first_name.' '.$this->last_name;
    }

    public function balances(): HasMany
    {
        return $this->hasMany(Balance::class);
    }

    public function customerLevel(): BelongsTo
    {
        return $this->belongsTo(CustomerLevel::class);
    }

    public function schoolUnit(): BelongsTo
    {
        return $this->belongsTo(SchoolUnit::class);
    }

    public function installments(): HasMany
    {
        return $this->hasMany(Installment::class);
    }

    public function productReviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    public function getEffectiveCreditLimitAttribute(): float
    {
        return (float) ($this->credit_limit ?? $this->customerLevel?->default_credit_limit ?? 0);
    }

    public function getOutstandingBalanceAttribute(): float
    {
        $installmentOutstanding = (float) $this->installments()
            ->where('status', 'active')
            ->sum('total_amount') -
            $this->installments()
                ->where('status', 'active')
                ->sum('paid_amount');

        $fullBillingOutstanding = (float) Transaction::query()
            ->where('customer_id', $this->id)
            ->where('payment_method', 'limit_kredit')
            ->where('payment_type', 'full')
            ->whereIn('billing_status', ['pending', 'submitted', 'failed'])
            ->get()
            ->sum(fn (Transaction $transaction): float => (float) $transaction->total_amount);

        return max(0, $installmentOutstanding) + $fullBillingOutstanding;
    }

    public function getRemainingCreditLimitAttribute(): float
    {
        return $this->effective_credit_limit - $this->outstanding_balance;
    }

    public function canCreateInstallment(float $amount): bool
    {
        return $this->remaining_credit_limit >= $amount;
    }

    public function scopeWithLevel($query, $levelId)
    {
        return $query->where('customer_level_id', $levelId);
    }

    public function scopeUnbanned($query)
    {
        return $query->where('is_banned', false);
    }

    public function scopeBanned($query)
    {
        return $query->where('is_banned', true);
    }

    // user yang memiliki level user e.g: reseller, agent, distributor
    public function scopeResellerUser($query, $resellerId = null)
    {
        if ($resellerId) {
            return $query->where('reseller_id', $resellerId);
        }

        return $query->whereNotNull('reseller_id');
    }

    public function scopeNormalUser($query)
    {
        return $query->whereNull('reseller_id');
    }

    // user yang memiliki level user e.g: reseller, agent, distributor
    public function scopeCustomerLevel($query, $levelId = null)
    {
        if ($levelId) {
            return $query->where('customer_level_id', $levelId);
        }
    }
}
