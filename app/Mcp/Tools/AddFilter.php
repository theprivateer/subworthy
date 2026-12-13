<?php

namespace App\Mcp\Tools;

use App\Actions\AddFilter as AddFilterAction;
use App\Models\Filter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_filter')]
#[Description('Add a filter to a subscription, so its posts that match are left out of your issues from the next one on. field is "title" or "body"; operator is "contains", "equals", "regex", "does not contain", "does not equal" or "regex (no match)", and text patterns are matched without regard to case. A regex pattern is a PHP regular expression with its delimiters, such as /sponsored/i, and one that isn\'t valid is refused. A post is left out when any one of its subscription\'s filters matches.')]
class AddFilter extends SubworthyTool
{
    public function handle(Request $request, AddFilterAction $addFilter): Response|ResponseFactory
    {
        $request->validate(['subscription_id' => ['required', 'integer'], ...AddFilterAction::rules()]);

        $subscription = $this->subscription($this->user($request), (int) $request->get('subscription_id'));

        if (! $subscription) {
            return Response::error('You have no subscription with that id. The subscriptions tool lists them.');
        }

        $filter = $addFilter($subscription, (string) $request->get('field'), (string) $request->get('operator'), (string) $request->get('pattern'));

        return self::reply("Added the filter to {$subscription->feed_title}.", [
            'id' => $filter->id,
            'subscription_id' => $subscription->id,
            'field' => $filter->field,
            'operator' => $filter->operator,
            'pattern' => $filter->pattern,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subscription_id' => $schema->integer()->description('The subscription\'s id.')->required(),
            'field' => $schema->string()->enum(array_keys(Filter::FIELDS))->description('What to test.')->required(),
            'operator' => $schema->string()->enum(Filter::OPERATORS)->description('How to test it.')->required(),
            'pattern' => $schema->string()->description('The text or regular expression.')->required(),
        ];
    }
}
