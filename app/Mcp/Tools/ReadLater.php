<?php

namespace App\Mcp\Tools;

use App\Models\ReadLater as ReadLaterItem;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read_later')]
#[Description('The posts you\'ve saved for later, oldest saved first, each with its id (for remove_from_read_later), title, feed, address, summary and themes.')]
#[IsReadOnly]
#[IsIdempotent]
class ReadLater extends SubworthyTool
{
    public function handle(Request $request): ResponseFactory
    {
        $user = $this->user($request);
        $titles = $user->subscriptions()->get()->keyBy('feed_id');

        $items = $user->readLaters()
            ->with('post.feed')
            ->oldest()
            ->get()
            ->filter(fn (ReadLaterItem $item) => $item->post !== null)
            ->map(fn (ReadLaterItem $item) => self::postData($item->post, [$item->post->id], $titles->get($item->post->feed_id)?->feed_title))
            ->values()
            ->all();

        return self::reply(count($items) ? count($items).' '.Str::plural('post', count($items)).' saved for later.' : 'Nothing is saved for later.', $items);
    }
}
