<?php

namespace App\Mcp\Tools;

use App\Models\Filter;
use App\Models\Subscription;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('subscriptions')]
#[Description('The feeds you subscribe to, in the order you added them: each with its id (for unsubscribe and add_filter), title, feed address, website, whether it\'s a YouTube channel and leaves out Shorts, and its filters (id, field, operator and pattern), and whether its feed is failing: since when, why, and whether Subworthy has dropped to checking it once a day (after a day of failures, or straight away when the feed is gone). A post matching any of a subscription\'s filters is left out of your issues.')]
#[IsReadOnly]
#[IsIdempotent]
class Subscriptions extends SubworthyTool
{
    public function handle(Request $request): ResponseFactory
    {
        $subscriptions = $this->user($request)->subscriptions()
            ->with('feed', 'filters')
            ->orderBy('id')
            ->get()
            ->map(fn (Subscription $subscription) => [
                'id' => $subscription->id,
                'title' => $subscription->feed_title,
                'feed_url' => $subscription->feed->url,
                'website' => $subscription->feed->link,
                'youtube' => $subscription->feed->isVideoFeed(),
                'exclude_shorts' => $subscription->exclude_shorts,
                'failing_since' => $subscription->feed->failing_since?->toIso8601String(),
                'last_error' => $subscription->feed->last_error,
                'checked_daily' => $subscription->feed->isCheckedDaily(),
                'filters' => $subscription->filters->map(fn (Filter $filter) => [
                    'id' => $filter->id,
                    'field' => $filter->field,
                    'operator' => $filter->operator,
                    'pattern' => $filter->pattern,
                ])->all(),
            ])
            ->all();

        return self::reply(count($subscriptions).' '.Str::plural('subscription', count($subscriptions)).'.', $subscriptions);
    }
}
