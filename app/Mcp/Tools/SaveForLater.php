<?php

namespace App\Mcp\Tools;

use App\Actions\SaveForLater as SaveForLaterAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('save_for_later')]
#[Description('Save a post to your read-later list, by its id from the issue or search_posts tools. The post has to be from a feed you subscribe to. Saving one that\'s already saved changes nothing.')]
#[IsIdempotent]
class SaveForLater extends SubworthyTool
{
    public function handle(Request $request, SaveForLaterAction $saveForLater): Response|ResponseFactory
    {
        $request->validate(['post_id' => ['required', 'integer']]);

        $user = $this->user($request);
        $post = $this->posts($user)->find((int) $request->get('post_id'));

        if (! $post) {
            return Response::error('There is no post with that id in your subscriptions.');
        }

        $saveForLater->save($user, $post);

        return self::reply("Saved \"{$post->display_title}\" for later.", ['saved_for_later' => true, 'post_id' => $post->id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['post_id' => $schema->integer()->description('The post\'s id.')->required()];
    }
}
