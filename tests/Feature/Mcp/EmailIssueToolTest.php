<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\SubworthyServer;
use App\Mcp\Tools\EmailIssue;
use App\Models\Issue;
use App\Models\User;
use App\Notifications\NewIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class EmailIssueToolTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->reader = User::factory()->create(['email' => 'reader@example.com', 'last_delivered_at' => '2026-12-12 06:00:00']);
    }

    public function test_it_emails_the_readers_own_issue_to_them(): void
    {
        $issue = Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 208]);

        SubworthyServer::actingAs($this->reader)->tool(EmailIssue::class, ['number' => 208])
            ->assertOk()
            ->assertSee('Emailed issue 208 to reader@example.com.')
            ->assertStructuredContentPath('emailed_to', 'reader@example.com');

        Notification::assertSentTo($this->reader, NewIssue::class);
        $this->assertNotNull($issue->fresh()->emailed_at);
        $this->assertSame('2026-12-12 06:00:00', $this->reader->fresh()->last_delivered_at->toDateTimeString());
    }

    public function test_it_cannot_reach_another_readers_issue(): void
    {
        $theirs = User::factory()->create();
        Issue::factory()->create(['user_id' => $theirs->id, 'edition' => 208]);

        SubworthyServer::actingAs($this->reader)->tool(EmailIssue::class, ['number' => 208])
            ->assertHasErrors(['There is no issue 208.']);

        Notification::assertNothingSent();
    }

    public function test_it_allows_a_few_an_hour(): void
    {
        Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 208]);

        for ($i = 0; $i < EmailIssue::PER_HOUR; $i++) {
            SubworthyServer::actingAs($this->reader)->tool(EmailIssue::class, ['number' => 208])->assertOk();
        }

        SubworthyServer::actingAs($this->reader)->tool(EmailIssue::class, ['number' => 208])
            ->assertHasErrors(['You\'ve emailed 5 issues in the last hour.']);

        Notification::assertSentToTimes($this->reader, NewIssue::class, EmailIssue::PER_HOUR);
    }
}
