<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\SubworthyServer;
use App\Mcp\Tools\Account;
use App\Mcp\Tools\Issues;
use App\Mcp\Tools\ReadLater;
use App\Mcp\Tools\SearchPosts;
use App\Mcp\Tools\ShowIssue;
use App\Mcp\Tools\Subscriptions;
use App\Models\Feed;
use App\Models\Filter;
use App\Models\Issue;
use App\Models\Post;
use App\Models\ReadLater as ReadLaterItem;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReadingToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private Feed $feed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = User::factory()->create(['username' => 'reader', 'timezone' => 'Australia/Brisbane', 'delivery_time_local' => '1600', 'days_of_week' => '135']);
        $this->feed = Feed::factory()->create(['title' => 'Example Blog']);
        Subscription::factory()->create(['user_id' => $this->reader->id, 'feed_id' => $this->feed->id]);
    }

    public function test_account_says_who_is_connected_and_when_the_issue_goes_out(): void
    {
        SubworthyServer::actingAs($this->reader)->tool(Account::class)
            ->assertOk()
            ->assertStructuredContent(fn ($content) => $content
                ->where('username', 'reader')
                ->where('delivery_time', '16:00')
                ->where('delivery_days', ['Monday', 'Wednesday', 'Friday'])
                ->where('subscriptions', 1)
                ->etc());
    }

    public function test_issues_lists_the_readers_own_by_issue_number_newest_first(): void
    {
        Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 207, 'posts' => json_encode([1, 2])]);
        Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 208, 'posts' => json_encode([3])]);
        Issue::factory()->create(['edition' => 999]);

        SubworthyServer::actingAs($this->reader)->tool(Issues::class)
            ->assertOk()
            ->assertStructuredContentCount(2, 'items')
            ->assertStructuredContentPath('items.0.number', 208)
            ->assertStructuredContentPath('items.1.posts', 2);
    }

    public function test_issues_says_which_were_emailed(): void
    {
        Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 207, 'emailed_at' => '2026-12-11 06:00:00']);
        Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 208]);

        SubworthyServer::actingAs($this->reader)->tool(Issues::class)
            ->assertOk()
            ->assertStructuredContentPath('items.0.emailed_at', null)
            ->assertStructuredContentPath('items.1.emailed_at', '2026-12-11T06:00:00+00:00');
    }

    public function test_issue_shows_one_by_its_number_with_posts_grouped_by_feed(): void
    {
        $saved = Post::factory()->create(['feed_id' => $this->feed->id, 'title' => 'Saved one', 'summary' => 'A short summary.', 'themes' => ['technology']]);
        $other = Post::factory()->create(['feed_id' => $this->feed->id, 'title' => 'Another']);
        ReadLaterItem::factory()->create(['user_id' => $this->reader->id, 'post_id' => $saved->id]);
        Issue::factory()->create(['user_id' => $this->reader->id, 'edition' => 208, 'posts' => json_encode([$saved->id, $other->id])]);

        SubworthyServer::actingAs($this->reader)->tool(ShowIssue::class, ['number' => 208])
            ->assertOk()
            ->assertStructuredContentPath('number', 208)
            ->assertStructuredContentPath('feeds.0.feed', 'Example Blog')
            ->assertStructuredContentCount(2, 'feeds.0.posts')
            ->assertStructuredContent(fn ($content) => $content
                ->where('feeds.0.posts', fn ($posts) => collect($posts)->contains(fn ($post) => $post['title'] === 'Saved one'
                    && $post['summary'] === 'A short summary.'
                    && $post['themes'] === ['technology']
                    && $post['saved_for_later'] === true))
                ->etc());
    }

    public function test_issue_numbers_belong_to_each_reader(): void
    {
        Issue::factory()->create(['edition' => 208]);

        SubworthyServer::actingAs($this->reader)->tool(ShowIssue::class, ['number' => 208])
            ->assertHasErrors(['There is no issue 208.']);
    }

    public function test_search_posts_finds_by_words_and_theme_in_the_readers_feeds_only(): void
    {
        Post::factory()->create(['feed_id' => $this->feed->id, 'title' => 'Laravel news', 'themes' => ['technology']]);
        Post::factory()->create(['feed_id' => $this->feed->id, 'title' => 'Election day', 'themes' => ['politics']]);
        Post::factory()->create(['title' => 'Laravel elsewhere', 'themes' => ['technology']]);

        SubworthyServer::actingAs($this->reader)->tool(SearchPosts::class, ['query' => 'laravel'])
            ->assertStructuredContentCount(1, 'items')
            ->assertStructuredContentPath('items.0.title', 'Laravel news');

        SubworthyServer::actingAs($this->reader)->tool(SearchPosts::class, ['theme' => 'politics'])
            ->assertStructuredContentCount(1, 'items')
            ->assertStructuredContentPath('items.0.title', 'Election day');
    }

    public function test_subscriptions_lists_each_with_its_filters(): void
    {
        $subscription = $this->reader->subscriptions()->first();
        Filter::factory()->create(['subscription_id' => $subscription->id, 'field' => 'title', 'operator' => 'contains', 'pattern' => 'sponsored']);
        Subscription::factory()->create();

        SubworthyServer::actingAs($this->reader)->tool(Subscriptions::class)
            ->assertStructuredContentCount(1, 'items')
            ->assertStructuredContentPath('items.0.id', $subscription->id)
            ->assertStructuredContentPath('items.0.title', 'Example Blog')
            ->assertStructuredContentPath('items.0.filters.0.pattern', 'sponsored')
            ->assertStructuredContentPath('items.0.checked_daily', false)
            ->assertStructuredContentPath('items.0.last_error', null);
    }

    public function test_subscriptions_says_when_a_feed_is_failing(): void
    {
        $this->feed->forceFill(['failing_since' => '2026-12-01 08:00:00', 'checked_daily_since' => '2026-12-02 08:00:00', 'last_error' => 'The feed answered 410 Gone.'])->save();

        SubworthyServer::actingAs($this->reader)->tool(Subscriptions::class)
            ->assertStructuredContentPath('items.0.failing_since', '2026-12-01T08:00:00+00:00')
            ->assertStructuredContentPath('items.0.last_error', 'The feed answered 410 Gone.')
            ->assertStructuredContentPath('items.0.checked_daily', true);
    }

    public function test_read_later_lists_the_readers_saved_posts(): void
    {
        $post = Post::factory()->create(['feed_id' => $this->feed->id, 'title' => 'Saved one']);
        ReadLaterItem::factory()->create(['user_id' => $this->reader->id, 'post_id' => $post->id]);
        ReadLaterItem::factory()->create();

        SubworthyServer::actingAs($this->reader)->tool(ReadLater::class)
            ->assertStructuredContentCount(1, 'items')
            ->assertStructuredContentPath('items.0.title', 'Saved one');
    }
}
