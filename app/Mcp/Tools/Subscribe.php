<?php

namespace App\Mcp\Tools;

use App\Actions\SubscribeByUrl;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('subscribe')]
#[Description('Subscribe to a feed by its address, or by a website\'s address when the site advertises one feed. When a site advertises several (or none), nothing is subscribed and the feeds it offers are listed: ask which one, then call subscribe again with its address. Subscribing to a feed you already have changes nothing. New posts start appearing in the next daily issue.')]
#[IsOpenWorld]
#[IsIdempotent]
class Subscribe extends SubworthyTool
{
    public function handle(Request $request, SubscribeByUrl $subscribeByUrl): Response|ResponseFactory
    {
        $request->validate(['url' => ['required', 'string', 'max:2048']]);

        $result = $subscribeByUrl($this->user($request)->id, trim((string) $request->get('url')));

        if ($result->isRefused()) {
            return Response::error($result->error);
        }

        if (! $result->isSubscribed()) {
            return count($result->feedLinks)
                ? self::reply('That site offers '.count($result->feedLinks).' feeds. Nothing was subscribed: ask which one, then subscribe to its address.', ['subscribed' => false, 'feeds' => $result->feedLinks])
                : Response::error('No feed was found at that address.');
        }

        $subscription = $result->subscription->load('feed');
        $new = $subscription->wasRecentlyCreated;

        return self::reply($new ? 'Subscribed.' : 'You already subscribe to that feed.', [
            'subscribed' => true,
            'already_subscribed' => ! $new,
            'subscription' => [
                'id' => $subscription->id,
                'title' => $subscription->feed->title,
                'feed_url' => $subscription->feed->url,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['url' => $schema->string()->description('The feed\'s address, or the website\'s.')->required()];
    }
}
