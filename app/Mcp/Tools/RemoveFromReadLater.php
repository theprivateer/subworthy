<?php

namespace App\Mcp\Tools;

use App\Actions\SaveForLater as SaveForLaterAction;
use App\Models\Post;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('remove_from_read_later')]
#[Description('Take a post off your read-later list, by its id from the read_later tool. Taking off one that isn\'t there changes nothing.')]
#[IsIdempotent]
class RemoveFromReadLater extends SubworthyTool
{
    public function handle(Request $request, SaveForLaterAction $saveForLater): ResponseFactory
    {
        $request->validate(['post_id' => ['required', 'integer']]);

        $post = Post::find((int) $request->get('post_id'));

        if ($post) {
            $saveForLater->remove($this->user($request), $post);
        }

        return self::reply('It\'s not on your read-later list.', ['saved_for_later' => false, 'post_id' => (int) $request->get('post_id')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['post_id' => $schema->integer()->description('The post\'s id.')->required()];
    }
}
