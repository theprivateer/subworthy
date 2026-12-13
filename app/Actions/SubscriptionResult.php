<?php

namespace App\Actions;

use App\Models\Subscription;

/**
 * What subscribing by URL came to: the subscription, the feeds a page advertises when it has none or several to
 * choose from, or why it was refused (a sentence for the reader).
 */
final readonly class SubscriptionResult
{
    /**
     * @param  list<array{href: string, title: ?string}>  $feedLinks
     */
    private function __construct(
        public ?Subscription $subscription = null,
        public array $feedLinks = [],
        public ?string $error = null,
    ) {}

    public static function subscribed(Subscription $subscription): self
    {
        return new self(subscription: $subscription);
    }

    /**
     * @param  list<array{href: string, title: ?string}>  $feedLinks
     */
    public static function choose(array $feedLinks): self
    {
        return new self(feedLinks: $feedLinks);
    }

    public static function refused(string $error): self
    {
        return new self(error: $error);
    }

    public function isSubscribed(): bool
    {
        return $this->subscription !== null;
    }

    public function isRefused(): bool
    {
        return $this->error !== null;
    }
}
