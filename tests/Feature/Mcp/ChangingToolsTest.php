<?php

namespace Tests\Feature\Mcp;

use App\Jobs\CheckFeed;
use App\Jobs\RemoveUnsubscribedArticlesFromIssues;
use App\Mcp\Servers\SubworthyServer;
use App\Mcp\Tools\AddFilter;
use App\Mcp\Tools\RemoveFilter;
use App\Mcp\Tools\RemoveFromReadLater;
use App\Mcp\Tools\SaveForLater;
use App\Mcp\Tools\Subscribe;
use App\Mcp\Tools\Unsubscribe;
use App\Models\Feed;
use App\Models\Filter;
use App\Models\Post;
use App\Models\Subscription;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laminas\Feed\Reader\Reader;
use Tests\TestCase;

class ChangingToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();
        Reader::reset();

        $this->reader = User::factory()->create();
        $this->subscription = Subscription::factory()->create(['user_id' => $this->reader->id]);
    }

    protected function tearDown(): void
    {
        Reader::reset();
        parent::tearDown();
    }

    /**
     * @param  list<Response>  $responses
     */
    private function fetchesReturn(array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $this->app->bind(GuzzleClientInterface::class, fn () => new Client(['handler' => $stack]));
    }

    private static function rss(): Response
    {
        return new Response(200, ['Content-Type' => 'application/rss+xml'], '<?xml version="1.0"?><rss version="2.0"><channel><title>New Feed</title><link>https://example.com</link><description>d</description></channel></rss>');
    }

    public function test_subscribe_subscribes_to_a_feed_address(): void
    {
        Queue::fake([CheckFeed::class]);
        $this->fetchesReturn([self::rss()]);

        SubworthyServer::actingAs($this->reader)->tool(Subscribe::class, ['url' => 'https://example.com/feed.xml'])
            ->assertOk()
            ->assertStructuredContentPath('subscribed', true)
            ->assertStructuredContentPath('already_subscribed', false);

        $this->assertDatabaseHas('feeds', ['url' => 'https://example.com/feed.xml']);
        $this->assertSame(2, $this->reader->subscriptions()->count());
    }

    public function test_subscribe_lists_the_feeds_when_a_site_offers_several(): void
    {
        $links = '<link rel="alternate" type="application/rss+xml" title="Posts" href="https://example.com/posts.xml"><link rel="alternate" type="application/rss+xml" title="Links" href="https://example.com/links.xml">';
        $this->fetchesReturn([new Response(500), new Response(200, ['Content-Type' => 'text/html'], "<html><head>{$links}</head></html>")]);

        SubworthyServer::actingAs($this->reader)->tool(Subscribe::class, ['url' => 'https://example.com'])
            ->assertOk()
            ->assertStructuredContentPath('subscribed', false)
            ->assertStructuredContentPath('feeds.1.href', 'https://example.com/links.xml');

        $this->assertSame(1, $this->reader->subscriptions()->count());
    }

    public function test_subscribe_refuses_an_internal_address(): void
    {
        config(['feeds.block_private_urls' => true]);

        SubworthyServer::actingAs($this->reader)->tool(Subscribe::class, ['url' => 'http://127.0.0.1/feed'])
            ->assertHasErrors(['That URL could not be subscribed to.']);

        $this->assertSame(1, $this->reader->subscriptions()->count());
    }

    public function test_unsubscribe_ends_the_readers_subscription_and_cleans_their_issues(): void
    {
        Queue::fake([RemoveUnsubscribedArticlesFromIssues::class]);

        SubworthyServer::actingAs($this->reader)->tool(Unsubscribe::class, ['subscription_id' => $this->subscription->id])
            ->assertOk();

        $this->assertModelMissing($this->subscription);
        Queue::assertPushed(RemoveUnsubscribedArticlesFromIssues::class);
    }

    public function test_unsubscribe_cannot_reach_another_readers_subscription(): void
    {
        $theirs = Subscription::factory()->create();

        SubworthyServer::actingAs($this->reader)->tool(Unsubscribe::class, ['subscription_id' => $theirs->id])
            ->assertHasErrors(['You have no subscription with that id.']);

        $this->assertModelExists($theirs);
    }

    public function test_add_filter_adds_one_the_form_could(): void
    {
        SubworthyServer::actingAs($this->reader)->tool(AddFilter::class, [
            'subscription_id' => $this->subscription->id,
            'field' => 'title',
            'operator' => 'does not contain',
            'pattern' => 'sponsored',
        ])->assertOk();

        $this->assertDatabaseHas('filters', ['subscription_id' => $this->subscription->id, 'field' => 'title', 'operator' => 'does not contain', 'pattern' => 'sponsored']);
    }

    public function test_add_filter_refuses_other_fields_and_broken_regexes(): void
    {
        SubworthyServer::actingAs($this->reader)->tool(AddFilter::class, [
            'subscription_id' => $this->subscription->id, 'field' => 'raw', 'operator' => 'contains', 'pattern' => 'x',
        ])->assertHasErrors();

        SubworthyServer::actingAs($this->reader)->tool(AddFilter::class, [
            'subscription_id' => $this->subscription->id, 'field' => 'title', 'operator' => 'regex', 'pattern' => '/unclosed(/',
        ])->assertHasErrors(['That isn\'t a valid regular expression.']);

        $this->assertDatabaseCount('filters', 0);
    }

    public function test_add_filter_cannot_reach_another_readers_subscription(): void
    {
        $theirs = Subscription::factory()->create();

        SubworthyServer::actingAs($this->reader)->tool(AddFilter::class, [
            'subscription_id' => $theirs->id, 'field' => 'title', 'operator' => 'contains', 'pattern' => 'x',
        ])->assertHasErrors(['You have no subscription with that id.']);

        $this->assertDatabaseCount('filters', 0);
    }

    public function test_remove_filter_removes_only_the_readers_own(): void
    {
        $mine = Filter::factory()->create(['subscription_id' => $this->subscription->id]);
        $theirs = Filter::factory()->create();

        SubworthyServer::actingAs($this->reader)->tool(RemoveFilter::class, ['filter_id' => $theirs->id])
            ->assertHasErrors(['You have no filter with that id.']);
        SubworthyServer::actingAs($this->reader)->tool(RemoveFilter::class, ['filter_id' => $mine->id])
            ->assertOk();

        $this->assertModelMissing($mine);
        $this->assertModelExists($theirs);
    }

    public function test_save_for_later_saves_a_post_from_the_readers_feeds_once(): void
    {
        $post = Post::factory()->create(['feed_id' => $this->subscription->feed_id]);

        SubworthyServer::actingAs($this->reader)->tool(SaveForLater::class, ['post_id' => $post->id])->assertOk();
        SubworthyServer::actingAs($this->reader)->tool(SaveForLater::class, ['post_id' => $post->id])->assertOk();

        $this->assertDatabaseCount('read_laters', 1);
        $this->assertDatabaseHas('read_laters', ['user_id' => $this->reader->id, 'post_id' => $post->id]);
    }

    public function test_save_for_later_refuses_a_post_from_a_feed_the_reader_does_not_follow(): void
    {
        $post = Post::factory()->create(['feed_id' => Feed::factory()]);

        SubworthyServer::actingAs($this->reader)->tool(SaveForLater::class, ['post_id' => $post->id])
            ->assertHasErrors(['There is no post with that id in your subscriptions.']);

        $this->assertDatabaseCount('read_laters', 0);
    }

    public function test_remove_from_read_later_takes_off_only_the_readers_own(): void
    {
        $post = Post::factory()->create(['feed_id' => $this->subscription->feed_id]);
        $someoneElse = User::factory()->create();
        $this->reader->readLaters()->create(['post_id' => $post->id]);
        $someoneElse->readLaters()->create(['post_id' => $post->id]);

        SubworthyServer::actingAs($this->reader)->tool(RemoveFromReadLater::class, ['post_id' => $post->id])->assertOk();

        $this->assertDatabaseMissing('read_laters', ['user_id' => $this->reader->id]);
        $this->assertDatabaseHas('read_laters', ['user_id' => $someoneElse->id, 'post_id' => $post->id]);
    }
}
