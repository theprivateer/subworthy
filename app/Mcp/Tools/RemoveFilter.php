<?php

namespace App\Mcp\Tools;

use App\Models\Filter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('remove_filter')]
#[Description('Remove one of your filters, by its id from the subscriptions tool. Posts it would have left out appear in your issues from the next one on.')]
#[IsDestructive]
class RemoveFilter extends SubworthyTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $request->validate(['filter_id' => ['required', 'integer']]);

        $filter = Filter::query()
            ->whereHas('subscription', fn ($subscriptions) => $subscriptions->where('user_id', $this->user($request)->id))
            ->find((int) $request->get('filter_id'));

        if (! $filter) {
            return Response::error('You have no filter with that id. The subscriptions tool lists them.');
        }

        $filter->delete();

        return self::reply('Removed the filter.', ['removed' => true, 'id' => $filter->id]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['filter_id' => $schema->integer()->description('The filter\'s id.')->required()];
    }
}
