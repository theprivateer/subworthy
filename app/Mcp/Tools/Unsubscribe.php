<?php

namespace App\Mcp\Tools;

use App\Actions\Unsubscribe as UnsubscribeAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('unsubscribe')]
#[Description('Unsubscribe from a feed, by the subscription\'s id from the subscriptions tool. Its filters go with it, and its posts are taken out of your past issues too, as on the website. Confirm with the reader first.')]
#[IsDestructive]
class Unsubscribe extends SubworthyTool
{
    public function handle(Request $request, UnsubscribeAction $unsubscribe): Response|ResponseFactory
    {
        $request->validate(['subscription_id' => ['required', 'integer']]);

        $subscription = $this->subscription($this->user($request), (int) $request->get('subscription_id'));

        if (! $subscription) {
            return Response::error('You have no subscription with that id. The subscriptions tool lists them.');
        }

        $title = $subscription->feed_title;
        $unsubscribe($subscription);

        return self::reply("Unsubscribed from {$title}.", ['unsubscribed' => true, 'title' => $title]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['subscription_id' => $schema->integer()->description('The subscription\'s id.')->required()];
    }
}
