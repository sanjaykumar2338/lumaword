<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Cashier\Billable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use Billable, HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'trial_ends_at' => 'datetime',
            'manual_premium_until' => 'datetime',
            'youtube_privacy_accepted_at' => 'datetime',
        ];
    }

    public function sermons(): HasMany
    {
        return $this->hasMany(Sermon::class);
    }

    public function devotionals(): HasMany
    {
        return $this->hasMany(Devotional::class);
    }

    public function bibleStudies(): HasMany
    {
        return $this->hasMany(BibleStudy::class);
    }

    public function readingPlans(): HasMany
    {
        return $this->hasMany(UserReadingPlan::class);
    }

    public function sermonConversations(): HasMany
    {
        return $this->hasMany(SermonConversation::class);
    }

    public function youtubeConnection(): HasOne
    {
        return $this->hasOne(YoutubeConnection::class);
    }

    public function dailyActivities(): HasMany
    {
        return $this->hasMany(DailyActivity::class);
    }

    public function devotionalReminderPreference(): HasOne
    {
        return $this->hasOne(DevotionalReminderPreference::class);
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function notificationPreference(): HasOne
    {
        return $this->hasOne(NotificationPreference::class);
    }

    public function mobilePurchases(): HasMany
    {
        return $this->hasMany(MobilePurchase::class);
    }

    public function devotionalReminderDeliveries(): HasMany
    {
        return $this->hasMany(DevotionalReminderDelivery::class);
    }

    public function sermonCompanionReminderDeliveries(): HasMany
    {
        return $this->hasMany(SermonCompanionReminderDelivery::class);
    }

    public function aiUsageReservations(): HasMany
    {
        return $this->hasMany(AiUsageReservation::class);
    }

    public function aiUsageOverride(): HasOne
    {
        return $this->hasOne(AiUsageOverride::class);
    }

    public function sermonCompanions(): HasMany
    {
        return $this->hasMany(SermonCompanion::class);
    }

    public function betaFeedback(): HasMany
    {
        return $this->hasMany(BetaFeedback::class);
    }
}
