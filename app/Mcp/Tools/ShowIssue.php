<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('issue')]
#[Description('One of your daily issues by its issue number (the number in the email, as the issues tool lists them), with its posts grouped by feed: each post\'s id, title, address, when it was published, its summary (or the start of the post when it has none), its themes, and whether it\'s saved for later. Posts from feeds you have since unsubscribed from are left out, as on the website.')]
#[IsReadOnly]
#[IsIdempotent]
class ShowIssue extends SubworthyTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $request->validate(['number' => ['required', 'integer', 'min:1']]);

        $user = $this->user($request);
        $issue = $user->issues()->where('edition', (int) $request->get('number'))->first();

        if (! $issue) {
            return Response::error('There is no issue '.$request->get('number').'. Issues are kept for a month; the issues tool lists the ones there are.');
        }

        $issue->loadIssue();
        $saved = self::savedPostIds($user);

        $feeds = $issue->issue_posts
            ->map(fn ($posts) => [
                'feed' => $posts->first()->feed_title,
                'posts' => $posts->map(fn ($post) => self::postData($post, $saved, $post->feed_title))->values()->all(),
            ])
            ->values()
            ->all();

        $count = array_sum(array_map(fn (array $feed) => count($feed['posts']), $feeds));

        return self::reply("Issue {$issue->edition}, {$issue->issue_date?->toFormattedDayDateString()}: {$count} ".Str::plural('post', $count).' from '.count($feeds).' '.Str::plural('feed', count($feeds)).'.', [
            'number' => $issue->edition,
            'date' => $issue->issue_date?->toDateString(),
            'url' => route('issue', $issue),
            'feeds' => $feeds,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['number' => $schema->integer()->min(1)->description('The issue number, as in the email.')->required()];
    }
}
