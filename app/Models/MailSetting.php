<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;

class MailSetting extends Model
{
    protected $table = 'mail_settings';

    protected $fillable = [
        'mailer',
        'host',
        'port',
        'encryption',
        'username',
        'password',
        'webhook_url',
        'api_key',
        'from_address',
        'from_name',
        'app_base_url',
        'reset_expire_minutes',
        'is_active',
        'last_tested_at',
        'last_test_status',
        'last_test_error',
        'updated_by',
    ];

    protected $hidden = [
        'password',
        'api_key',
    ];

    protected $appends = [
        'has_password',
        'has_api_key',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'password' => 'encrypted',
            'api_key' => 'encrypted',
            'reset_expire_minutes' => 'integer',
            'is_active' => 'boolean',
            'last_tested_at' => 'datetime',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Never expose the encrypted password; indicate whether one is stored.
     */
    public function getHasPasswordAttribute(): bool
    {
        return !empty($this->attributes['password']);
    }

    /**
     * Never expose the encrypted API key / Apps Script secret; indicate whether one is stored.
     */
    public function getHasApiKeyAttribute(): bool
    {
        return !empty($this->attributes['api_key']);
    }

    /**
     * Return the active mail configuration singleton, initializing safe defaults if empty.
     */
    public static function current(): self
    {
        $setting = static::query()->orderBy('id')->first();
        if ($setting) {
            return $setting;
        }

        return static::create([
            'mailer' => 'smtp',
            'host' => 'smtp.gmail.com',
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'bachirvillamar@gmail.com',
            'from_address' => 'bachirvillamar@gmail.com',
            'from_name' => 'Jupiter ERP — Villamar',
            'reset_expire_minutes' => 60,
            'is_active' => true,
        ]);
    }

    /**
     * Safely decrypt the stored SMTP password for runtime mailer configuration only.
     */
    public function decryptedPassword(): ?string
    {
        if (empty($this->attributes['password'])) {
            return null;
        }

        try {
            $value = $this->password;
            return is_string($value) && $value !== '' ? $value : null;
        } catch (DecryptException $e) {
            Log::warning('[MailSetting] Failed to decrypt stored SMTP password: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Safely decrypt the stored HTTPS API key / Apps Script shared secret for runtime dispatch only.
     */
    public function decryptedApiKey(): ?string
    {
        if (empty($this->attributes['api_key'])) {
            return null;
        }

        try {
            $value = $this->api_key;
            return is_string($value) && $value !== '' ? $value : null;
        } catch (DecryptException $e) {
            Log::warning('[MailSetting] Failed to decrypt stored API key: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Safe serialization guaranteed never to expose the SMTP password or API key.
     *
     * @return array<string, mixed>
     */
    public function toSafeArray(): array
    {
        return [
            'id' => $this->id,
            'mailer' => $this->mailer ?: 'smtp',
            'host' => $this->host,
            'port' => (int) ($this->port ?: 587),
            'encryption' => $this->encryption,
            'username' => $this->username,
            'has_password' => $this->has_password,
            'webhook_url' => $this->webhook_url,
            'has_api_key' => $this->has_api_key,
            'from_address' => $this->from_address,
            'from_name' => $this->from_name,
            'app_base_url' => $this->app_base_url,
            'reset_expire_minutes' => (int) ($this->reset_expire_minutes ?: 60),
            'is_active' => (bool) $this->is_active,
            'last_tested_at' => $this->last_tested_at?->toIso8601String(),
            'last_test_status' => $this->last_test_status,
            'last_test_error' => $this->last_test_error,
            'updated_by' => $this->updated_by,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
