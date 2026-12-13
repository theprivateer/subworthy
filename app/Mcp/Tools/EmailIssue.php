<?php

namespace App\Mcp\Tools;

use App\Actions\EmailIssue as EmailIssueAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('email_issue')]
#[Description('Email one of your daily issues to you again, by its issue number (the number in the email, as the issues tool lists them). It goes to your own email address only, and doesn\'t change your daily issue. At most 5 an hour.')]
class EmailIssue extends SubworthyTool
{
    public const PER_HOUR = 5;

    public function handle(Request $request, EmailIssueAction $emailIssue): Response|ResponseFactory
    {
        $request->validate(['number' => ['required', 'integer', 'min:1']]);

        $user = $this->user($request);
        $issue = $user->issues()->where('edition', (int) $request->get('number'))->first();

        if (! $issue) {
            return Response::error('There is no issue '.$request->get('number').'. Issues are kept for a month; the issues tool lists the ones there are.');
        }

        $key = 'mcp-email-issue:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::PER_HOUR)) {
            return Response::error('You\'ve emailed '.self::PER_HOUR.' issues in the last hour. Try again in '.ceil(RateLimiter::availableIn($key) / 60).' minutes.');
        }

        RateLimiter::hit($key, 3600);
        $emailIssue($issue);

        return self::reply("Emailed issue {$issue->edition} to {$user->email}.", [
            'number' => $issue->edition,
            'emailed_to' => $user->email,
            'emailed_at' => $issue->emailed_at?->toIso8601String(),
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
