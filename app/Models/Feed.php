<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use League\Uri\Uri;

class Feed extends Model
{
    use HasFactory;

    protected $fillable = [
        'url',
        'protocol_less_url',
        'title',
        'link',
        'description',
        'tld',
        'fetcher',
        'formatter',
        'next_check_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'failing_since' => 'datetime',
            'checked_daily_since' => 'datetime',
        ];
    }

    /**
     * Whether the feed has failed for long enough that it's only checked once a day.
     */
    public function isCheckedDaily(): bool
    {
        return $this->checked_daily_since !== null;
    }

    public static function boot()
    {
        parent::boot();

        static::saving(function ($model) {
            // link is the feed's website homepage; url is the RSS/Atom feed URL.
            // Prefer the homepage when available so relative image paths resolve correctly.
            $uri = Uri::createFromString($model->link ?? $model->url);

            $model->tld = $uri->getScheme().'://'.$uri->getHost();
        });
    }

    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function isVideoFeed(): bool
    {
        $uri = Uri::createFromString($this->url);
        $host = Str::lower($uri->getHost());

        return ($host === 'youtube.com' || Str::endsWith($host, '.youtube.com'))
            && $uri->getPath() === '/feeds/videos.xml';
    }

    public function getWebsiteAttribute(): string
    {
        if ($this->isVideoFeed() && filled($this->getAttribute('link'))) {
            return $this->getAttribute('link');
        }

        return $this->getAttribute('tld');
    }
}
