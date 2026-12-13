<?php

namespace Tests\Feature;

use App\Models\Feed;
use App\Models\Issue;
use App\Models\Post;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\NewIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ResendIssueTest extends TestCase
{
    use RefreshDatabase;

    private function issueFor(User $user, int $edition): Issue
    {
        $feed = Feed::factory()->create();
        Subscription::factory()->create(['user_id' => $user->id, 'feed_id' => $feed->id]);
        $post = Post::factory()->create(['feed_id' => $feed->id]);

        return Issue::factory()->create(['user_id' => $user->id, 'edition' => $edition, 'posts' => json_encode([$post->id])]);
    }

    public function test_it_resends_the_only_users_issue_by_its_number(): void
    {
        Notification::fake();
        Carbon::setTestNow('2026-12-13 02:00:00');
        $user = User::factory()->create(['last_delivered_at' => '2026-12-12 06:00:00']);
        $issue = $this->issueFor($user, 208);

        $this->artisan('issues:resend', ['edition' => 208])->assertSuccessful();

        Notification::assertSentTo($user, NewIssue::class, fn (NewIssue $notification) => $notification->toMail($user)->subject === 'Subworthy, Issue 208');
        $this->assertSame('2026-12-13 02:00:00', $issue->fresh()->emailed_at->toDateTimeString());
        $this->assertSame('2026-12-12 06:00:00', $user->fresh()->last_delivered_at->toDateTimeString());
        $this->assertSame(1, Issue::count());
    }

    public function test_it_picks_the_issue_by_number_not_database_id(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $second = $this->issueFor($user, 2);
        $first = $this->issueFor($user, 1);
        $this->assertSame(1, $second->id);

        $this->artisan('issues:resend', ['edition' => 1])->assertSuccessful();

        Notification::assertSentToTimes($user, NewIssue::class, 1);
        Notification::assertSentTo($user, NewIssue::class, fn (NewIssue $notification) => $notification->toMail($user)->subject === 'Subworthy, Issue 1');
        $this->assertNotNull($first->fresh()->emailed_at);
        $this->assertNull($second->fresh()->emailed_at);
    }

    public function test_it_needs_a_user_when_there_are_several(): void
    {
        Notification::fake();
        $this->issueFor(User::factory()->create(), 208);
        User::factory()->create();

        $this->artisan('issues:resend', ['edition' => 208])
            ->expectsOutputToContain('--user=')
            ->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_it_finds_the_user_by_email_or_username(): void
    {
        Notification::fake();
        $reader = User::factory()->create(['email' => 'reader@example.com', 'username' => 'reader']);
        $someoneElse = User::factory()->create();
        $this->issueFor($reader, 208);
        $this->issueFor($someoneElse, 208);

        $this->artisan('issues:resend', ['edition' => 208, '--user' => 'reader@example.com'])->assertSuccessful();
        $this->artisan('issues:resend', ['edition' => 208, '--user' => 'reader'])->assertSuccessful();

        Notification::assertSentToTimes($reader, NewIssue::class, 2);
        Notification::assertNotSentTo($someoneElse, NewIssue::class);
    }

    public function test_it_fails_clearly_for_an_unknown_user_or_issue_number(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reader@example.com']);
        $this->issueFor($user, 208);

        $this->artisan('issues:resend', ['edition' => 999])
            ->expectsOutputToContain('reader@example.com has no issue 999')
            ->assertFailed();

        $this->artisan('issues:resend', ['edition' => 208, '--user' => 'nobody'])
            ->expectsOutputToContain('There is no user with the email address or username nobody')
            ->assertFailed();

        Notification::assertNothingSent();
    }
}
