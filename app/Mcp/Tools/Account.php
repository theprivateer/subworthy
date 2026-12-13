<?php

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('account')]
#[Description('Who you are connected as: username, email, timezone, when the daily issue is delivered (local time and days of the week), whether delivery is paused, how many subscriptions and issues there are, and the public profile address.')]
#[IsReadOnly]
#[IsIdempotent]
class Account extends SubworthyTool
{
    private const array DAYS = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    public function handle(Request $request): ResponseFactory
    {
        $user = $this->user($request);

        $days = collect(str_split((string) $user->days_of_week))
            ->map(fn (string $day) => self::DAYS[(int) $day] ?? null)
            ->filter()
            ->values()
            ->all();

        $time = substr((string) $user->delivery_time_local, 0, 2).':'.substr((string) $user->delivery_time_local, 2, 2);

        return self::reply("Connected as {$user->username}. The daily issue goes out at {$time} ({$user->timezone}).", [
            'username' => $user->username,
            'email' => $user->email,
            'timezone' => $user->timezone,
            'delivery_time' => $time,
            'delivery_days' => $days,
            'paused' => $user->paused !== null,
            'subscriptions' => $user->subscriptions()->count(),
            'issues' => $user->issues()->count(),
            'profile_url' => url('@'.$user->username),
        ]);
    }
}
