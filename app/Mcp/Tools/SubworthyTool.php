<?php

namespace App\Mcp\Tools;

use App\Models\Post;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * What Subworthy's tools share. Each answers as the reader who connected, and only ever with their own issues,
 * subscriptions and read-later list. Feeds and posts are shared between readers, so posts are only reachable
 * through the reader's subscriptions.
 */
abstract class SubworthyTool extends Tool
{
    protected function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * A sentence for the chat app to read out, with the data as structured content.
     *
     * @param  array<array-key, mixed>  $data
     */
    protected static function reply(string $summary, array $data): ResponseFactory
    {
        $data = array_is_list($data) ? ['items' => $data] : $data;

        return Response::make([Response::text($summary), Response::json($data)])->withStructuredContent($data);
    }

    protected function subscription(User $user, int $id): ?Subscription
    {
        return Subscription::with('feed')->where('user_id', $user->id)->find($id);
    }

    /**
     * Posts from the feeds the reader subscribes to.
     *
     * @return Builder<Post>
     */
    protected function posts(User $user): Builder
    {
        return Post::query()->whereIn('feed_id', $user->subscriptions()->select('feed_id'));
    }

    /**
     * @param  list<int>  $savedPostIds
     * @return array<string, mixed>
     */
    protected static function postData(Post $post, array $savedPostIds, ?string $feedTitle = null): array
    {
        return [
            'id' => $post->id,
            'title' => $post->display_title,
            'feed' => $feedTitle ?? $post->feed?->title,
            'url' => $post->url,
            'published_at' => $post->published_at ? (string) $post->published_at : null,
            'summary' => filled($post->summary) ? $post->summary : Str::words(trim(strip_tags($post->preview)), 60),
            'themes' => $post->themes ?? [],
            'saved_for_later' => in_array($post->id, $savedPostIds, true),
        ];
    }

    /**
     * @return list<int>
     */
    protected static function savedPostIds(User $user): array
    {
        return $user->readLaters()->pluck('post_id')->map(fn ($id) => (int) $id)->all();
    }
}
