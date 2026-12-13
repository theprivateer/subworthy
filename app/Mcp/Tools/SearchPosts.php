<?php

namespace App\Mcp\Tools;

use App\Models\Post;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_posts')]
#[Description('Recent posts from the feeds you subscribe to, newest first, whether or not they made it into an issue: by words in the title or summary (query), by theme (such as "technology"; themes come from the AI summary), or both. Posts are kept for a month. Each has its id (for save_for_later), title, feed, address, summary, themes and whether it\'s saved for later.')]
#[IsReadOnly]
#[IsIdempotent]
class SearchPosts extends SubworthyTool
{
    public function handle(Request $request): ResponseFactory
    {
        $request->validate([
            'query' => ['nullable', 'string', 'max:200'],
            'theme' => ['nullable', 'string', 'max:50'],
            'days' => ['nullable', 'integer', 'min:1', 'max:31'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = $this->user($request);
        $query = trim((string) $request->get('query'));
        $theme = mb_strtolower(trim((string) $request->get('theme')));

        $posts = $this->posts($user)
            ->with('feed')
            ->where('created_at', '>=', now()->subDays((int) ($request->get('days') ?? 7)))
            ->when($query !== '', fn ($posts) => $posts->where(function ($posts) use ($query) {
                $posts->whereLike('title', "%{$query}%")->orWhereLike('summary', "%{$query}%");
            }))
            ->when($theme !== '', fn ($posts) => $posts->whereJsonContains('themes', $theme))
            ->latest('published_at')
            ->limit((int) ($request->get('limit') ?? 20))
            ->get();

        $saved = self::savedPostIds($user);
        $titles = $user->subscriptions()->get()->keyBy('feed_id');

        $items = $posts
            ->map(fn (Post $post) => self::postData($post, $saved, $titles->get($post->feed_id)?->feed_title))
            ->all();

        return self::reply(count($items) ? count($items).' '.Str::plural('post', count($items)).', newest first.' : 'No posts match.', $items);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words to find in the title or summary.'),
            'theme' => $schema->string()->description('A theme, such as "technology" or "politics".'),
            'days' => $schema->integer()->min(1)->max(31)->description('How many days back to look (7 by default, 31 at most).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('How many to list (20 by default, 50 at most).'),
        ];
    }
}
