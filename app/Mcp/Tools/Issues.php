<?php

namespace App\Mcp\Tools;

use App\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('issues')]
#[Description('Your recent daily issues, newest first: each with its issue number (the number in the email, which the issue tool takes), its date, how many posts it had, its web address and when it was emailed (empty if it wasn\'t, or if it\'s from before Subworthy recorded that in December 2026). Issues are kept for a month.')]
#[IsReadOnly]
#[IsIdempotent]
class Issues extends SubworthyTool
{
    public function handle(Request $request): ResponseFactory
    {
        $request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:50']]);

        $issues = $this->user($request)->issues()
            ->latest('edition')
            ->limit((int) ($request->get('limit') ?? 10))
            ->get()
            ->map(fn (Issue $issue) => [
                'number' => $issue->edition,
                'date' => $issue->issue_date?->toDateString(),
                'posts' => count(json_decode((string) $issue->posts, true) ?: []),
                'url' => route('issue', $issue),
                'emailed_at' => $issue->emailed_at?->toIso8601String(),
            ])
            ->all();

        return self::reply(count($issues) ? count($issues).' '.Str::plural('issue', count($issues)).', newest first.' : 'There are no issues yet.', $issues);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(50)->description('How many to list (10 by default, 50 at most).')];
    }
}
