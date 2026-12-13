<?php

namespace Tests\Feature;

use App\Ai\Agents\PostSummariser;
use App\Fetchers\ProducthuntFetcher;
use App\Jobs\CheckFeed;
use App\Jobs\FetchFullPost;
use App\Jobs\SummarisePost;
use App\Models\ArchivedPost;
use App\Models\Feed;
use App\Models\Post;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laminas\Feed\Reader\Reader;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

class CheckFeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Reader::reset();
        PostSummariser::fake();
    }

    protected function tearDown(): void
    {
        Reader::reset();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function bindMockResponse(string $xml): void
    {
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'application/rss+xml'], $xml)]);
        $stack = HandlerStack::create($mock);

        $this->app->bind(GuzzleClientInterface::class, fn () => new Client(['handler' => $stack]));
    }

    private function bind500Response(): void
    {
        // http_errors middleware is enabled by default — a 500 response becomes a ServerException.
        $mock = new MockHandler([new Response(500)]);
        $stack = HandlerStack::create($mock);

        $this->app->bind(GuzzleClientInterface::class, fn () => new Client(['handler' => $stack]));
    }

    private function feedXml(array $items = [], string $title = 'Test Feed', string $link = 'https://example.com', string $description = 'A test feed'): string
    {
        $itemsXml = implode("\n", array_map(fn ($i) => $this->feedItem($i), $items));

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
              <channel>
                <title>{$title}</title>
                <link>{$link}</link>
                <description>{$description}</description>
                {$itemsXml}
              </channel>
            </rss>
            XML;
    }

    private function feedItem(array $data): string
    {
        $guid = $data['guid'] ?? 'test-guid-'.uniqid();
        $title = $data['title'] ?? 'Test Post';
        $link = $data['link'] ?? 'https://example.com/post';
        $description = $data['description'] ?? 'Preview text';
        $content = $data['content'] ?? '<p>Full post content</p>';
        $pubDate = $data['pubDate'] ?? now()->subDay()->toRfc2822String();
        $enclosure = isset($data['enclosure']) ? "<enclosure url=\"{$data['enclosure']['url']}\" type=\"{$data['enclosure']['type']}\" length=\"1234\"/>" : '';

        return <<<XML
            <item>
              <guid isPermaLink="false">{$guid}</guid>
              <title>{$title}</title>
              <link>{$link}</link>
              <description>{$description}</description>
              <content:encoded><![CDATA[{$content}]]></content:encoded>
              <pubDate>{$pubDate}</pubDate>
              {$enclosure}
            </item>
            XML;
    }

    /**
     * The middle item omits <link>, so Post.url — a non-nullable column — comes back null and
     * the insert throws. A feed dropping a link on one item is an ordinary real-world defect,
     * and it must not cost the two good items either side of it.
     */
    private function feedXmlWithAnUnparsableItem(): string
    {
        $pubDate = now()->subDay()->toRfc2822String();

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/">
              <channel>
                <title>Test Feed</title>
                <link>https://example.com</link>
                <description>A test feed</description>
                <item>
                  <guid isPermaLink="false">good-1</guid>
                  <title>Good One</title>
                  <link>https://example.com/good-1</link>
                  <description>Preview</description>
                  <pubDate>{$pubDate}</pubDate>
                </item>
                <item>
                  <guid isPermaLink="false">broken</guid>
                  <title>Broken</title>
                  <description>Preview</description>
                  <pubDate>{$pubDate}</pubDate>
                </item>
                <item>
                  <guid isPermaLink="false">good-2</guid>
                  <title>Good Two</title>
                  <link>https://example.com/good-2</link>
                  <description>Preview</description>
                  <pubDate>{$pubDate}</pubDate>
                </item>
              </channel>
            </rss>
            XML;
    }

    // -------------------------------------------------------------------------
    // Post creation
    // -------------------------------------------------------------------------

    public function test_new_post_is_created_with_correct_fields(): void
    {
        $feed = Feed::factory()->create();

        $this->bindMockResponse($this->feedXml([
            [
                'guid' => 'unique-guid-1',
                'title' => 'My Post Title',
                'link' => 'https://example.com/my-post',
                'description' => 'Post preview',
                'content' => '<p>Post body</p>',
                'pubDate' => now()->subHour()->toRfc2822String(),
            ],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseHas('posts', [
            'feed_id' => $feed->id,
            'source_id' => 'unique-guid-1',
            'url' => 'https://example.com/my-post',
            'title' => 'My Post Title',
            'preview' => 'Post preview',
            'raw' => '<p>Post body</p>',
        ]);
    }

    /**
     * SQLite ignores varchar lengths, so the import alone can't show the PostgreSQL
     * failure this guards against: the column types are checked as well.
     */
    public function test_a_post_with_a_link_and_title_over_255_characters_is_imported(): void
    {
        $feed = Feed::factory()->create();
        $link = 'https://example.com/article?accessToken='.str_repeat('a', 400);
        $title = trim(str_repeat('Long title ', 30));

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'tag:example.com,2026:/linked//'.str_repeat('1', 300), 'title' => $title, 'link' => $link],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertSame($link, Post::sole()->url);
        $this->assertSame($title, Post::sole()->title);

        foreach (['posts' => ['source_id', 'url', 'title'], 'archived_posts' => ['source_id'], 'feeds' => ['title', 'link']] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame('text', Schema::getColumnType($table, $column), "{$table}.{$column} should be text");
            }
        }
    }

    public function test_archived_post_is_skipped(): void
    {
        $feed = Feed::factory()->create();

        ArchivedPost::factory()->create([
            'feed_id' => $feed->id,
            'source_id' => 'archived-guid',
        ]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'archived-guid', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseCount('posts', 0);
    }

    public function test_post_older_than_one_month_is_skipped(): void
    {
        $feed = Feed::factory()->create();

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'old-guid', 'pubDate' => now()->subMonths(2)->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseCount('posts', 0);
    }

    public function test_existing_post_is_not_duplicated(): void
    {
        $feed = Feed::factory()->create();

        Post::factory()->create([
            'feed_id' => $feed->id,
            'source_id' => 'existing-guid',
        ]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'existing-guid', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseCount('posts', 1);
    }

    public function test_refresh_posts_updates_existing_post_content(): void
    {
        $feed = Feed::factory()->create();

        Post::factory()->create([
            'feed_id' => $feed->id,
            'source_id' => 'refresh-guid',
            'title' => 'Old Title',
        ]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'refresh-guid', 'title' => 'Updated Title', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed, false, true);

        $this->assertDatabaseHas('posts', ['source_id' => 'refresh-guid', 'title' => 'Updated Title']);
        $this->assertDatabaseCount('posts', 1);
    }

    // -------------------------------------------------------------------------
    // First load — feed details
    // -------------------------------------------------------------------------

    public function test_first_load_updates_feed_title_link_description(): void
    {
        $feed = Feed::factory()->create(['title' => null, 'link' => null, 'description' => null]);

        $this->bindMockResponse($this->feedXml([], 'Imported Title', 'https://imported.example.com', 'Imported Description'));

        CheckFeed::dispatchSync($feed, true);

        $feed->refresh();
        $this->assertEquals('Imported Title', $feed->title);
        $this->assertEquals('https://imported.example.com', $feed->link);
        $this->assertEquals('Imported Description', $feed->description);
    }

    // -------------------------------------------------------------------------
    // next_check_at
    // -------------------------------------------------------------------------

    public function test_next_check_at_is_set_to_one_hour_on_success(): void
    {
        Carbon::setTestNow('2024-01-15 08:30:00');

        $feed = Feed::factory()->create();
        $this->bindMockResponse($this->feedXml());

        CheckFeed::dispatchSync($feed);

        $feed->refresh();
        $this->assertEquals('0930', $feed->next_check_at);

        Carbon::setTestNow();
    }

    public function test_next_check_at_is_set_to_15_minutes_on_failure(): void
    {
        Carbon::setTestNow('2024-01-15 08:30:00');

        $feed = Feed::factory()->create();
        $this->bind500Response();

        // The backoff is written before the exception propagates, so it survives the failure.
        try {
            CheckFeed::dispatchSync($feed);
            $this->fail('CheckFeed should rethrow so the queue can retry and record a failure.');
        } catch (ServerException) {
            // expected
        }

        $feed->refresh();
        $this->assertEquals('0845', $feed->next_check_at);

        Carbon::setTestNow();
    }

    // -------------------------------------------------------------------------
    // failure reporting
    // -------------------------------------------------------------------------

    /**
     * The job previously swallowed every exception and returned normally, which made $tries
     * and failed() unreachable — a feed broken for weeks was indistinguishable from a healthy
     * one.
     */
    public function test_a_failed_fetch_propagates_so_the_queue_can_retry(): void
    {
        $feed = Feed::factory()->create();
        $this->bind500Response();

        $this->expectException(ServerException::class);

        CheckFeed::dispatchSync($feed);
    }

    public function test_a_failed_fetch_is_logged_and_reaches_the_failed_handler(): void
    {
        Log::spy();

        $feed = Feed::factory()->create();
        $this->bind500Response();

        try {
            CheckFeed::dispatchSync($feed);
        } catch (ServerException) {
            // asserted below
        }

        // Each attempt records what went wrong...
        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context) => $message === 'CheckFeed attempt failed'
                && $context['feed_id'] === $feed->id
                && $context['error'] !== '');

        // ...and failed(), which the swallowed exception previously made unreachable, now runs.
        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn (string $message, array $context) => $message === 'CheckFeed failed'
                && $context['feed_id'] === $feed->id);
    }

    // -------------------------------------------------------------------------
    // failing feeds
    // -------------------------------------------------------------------------

    /**
     * @param  Response|\Throwable  $answer
     */
    private function bindAnswer($answer): void
    {
        $stack = HandlerStack::create(new MockHandler([$answer]));
        $this->app->bind(GuzzleClientInterface::class, fn () => new Client(['handler' => $stack]));
    }

    private function checkFails(Feed $feed): void
    {
        try {
            CheckFeed::dispatchSync($feed);
            $this->fail('The check should have failed.');
        } catch (\Throwable $e) {
            if ($e instanceof AssertionFailedError) {
                throw $e;
            }
        }
    }

    public function test_a_failed_check_records_when_and_why_but_keeps_checking_soon(): void
    {
        $this->travelTo('2026-12-13 08:30:00');
        $feed = Feed::factory()->create();
        $this->bind500Response();

        $this->checkFails($feed);

        $feed->refresh();
        $this->assertSame('2026-12-13 08:30:00', $feed->failing_since->toDateTimeString());
        $this->assertSame('The feed answered 500 Internal Server Error.', $feed->last_error);
        $this->assertFalse($feed->isCheckedDaily());
        $this->assertSame('0845', $feed->next_check_at);
    }

    public function test_a_feed_failing_for_a_day_is_checked_daily(): void
    {
        $this->travelTo('2026-12-13 08:30:00');
        $feed = Feed::factory()->create(['next_check_at' => '0830']);
        $feed->forceFill(['failing_since' => '2026-12-12 08:00:00'])->save();
        $this->bind500Response();

        $this->checkFails($feed);

        $feed->refresh();
        $this->assertTrue($feed->isCheckedDaily());
        $this->assertSame('2026-12-12 08:00:00', $feed->failing_since->toDateTimeString());
        $this->assertSame('0829', $feed->next_check_at);
    }

    public function test_a_feed_failing_for_less_than_a_day_is_not_checked_daily_yet(): void
    {
        $this->travelTo('2026-12-13 08:30:00');
        $feed = Feed::factory()->create();
        $feed->forceFill(['failing_since' => '2026-12-12 09:00:00'])->save();
        $this->bind500Response();

        $this->checkFails($feed);

        $this->assertFalse($feed->fresh()->isCheckedDaily());
    }

    public function test_a_gone_feed_is_checked_daily_straight_away(): void
    {
        $this->travelTo('2026-12-13 08:30:00');
        $feed = Feed::factory()->create();
        $this->bindAnswer(new Response(410));

        $this->checkFails($feed);

        $feed->refresh();
        $this->assertTrue($feed->isCheckedDaily());
        $this->assertSame('The feed answered 410 Gone.', $feed->last_error);
        $this->assertSame('0829', $feed->next_check_at);
    }

    public function test_a_daily_feed_that_fails_again_stays_daily(): void
    {
        $this->travelTo('2026-12-13 08:30:00');
        $feed = Feed::factory()->create();
        $feed->forceFill(['failing_since' => '2026-12-01 08:00:00', 'checked_daily_since' => '2026-12-02 08:00:00'])->save();
        $this->bindAnswer(new ClientException('Not Found', new Request('GET', $feed->url), new Response(404)));

        $this->checkFails($feed);

        $feed->refresh();
        $this->assertSame('2026-12-02 08:00:00', $feed->checked_daily_since->toDateTimeString());
        $this->assertSame('The feed answered 404 Not Found.', $feed->last_error);
        $this->assertSame('0829', $feed->next_check_at);
    }

    public function test_a_connection_failure_keeps_the_first_line_of_its_message(): void
    {
        $feed = Feed::factory()->create();
        $this->bindAnswer(new ConnectException("cURL error 6: Could not resolve host: gone.example\nmore detail", new Request('GET', $feed->url)));

        $this->checkFails($feed);

        $this->assertSame('cURL error 6: Could not resolve host: gone.example', $feed->fresh()->last_error);
    }

    public function test_a_successful_check_puts_a_daily_feed_back_on_the_hourly_schedule(): void
    {
        $this->travelTo('2026-12-13 08:30:00');
        $feed = Feed::factory()->create();
        $feed->forceFill(['failing_since' => '2026-12-01 08:00:00', 'checked_daily_since' => '2026-12-02 08:00:00', 'last_error' => 'The feed answered 404 Not Found.'])->save();
        $this->bindMockResponse($this->feedXml());

        CheckFeed::dispatchSync($feed);

        $feed->refresh();
        $this->assertNull($feed->failing_since);
        $this->assertNull($feed->checked_daily_since);
        $this->assertNull($feed->last_error);
        $this->assertSame('0930', $feed->next_check_at);
    }

    public function test_the_job_declares_retries_and_a_spaced_backoff(): void
    {
        $job = new CheckFeed(Feed::factory()->create());

        $this->assertSame(3, $job->tries);
        $this->assertSame([60, 300], $job->backoff());
    }

    // -------------------------------------------------------------------------
    // per-post isolation
    // -------------------------------------------------------------------------

    /**
     * One malformed item used to throw out of the import loop into the outer handler,
     * abandoning every remaining post in the feed.
     */
    public function test_one_unreadable_post_does_not_abandon_the_rest_of_the_feed(): void
    {
        $feed = Feed::factory()->create();
        $this->bindMockResponse($this->feedXmlWithAnUnparsableItem());

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseHas('posts', ['source_id' => 'good-1']);
        $this->assertDatabaseHas('posts', ['source_id' => 'good-2']);
    }

    public function test_next_check_at_still_advances_when_a_single_post_is_unreadable(): void
    {
        Carbon::setTestNow('2024-01-15 08:30:00');

        $feed = Feed::factory()->create();
        $this->bindMockResponse($this->feedXmlWithAnUnparsableItem());

        CheckFeed::dispatchSync($feed);

        $feed->refresh();
        $this->assertEquals('0930', $feed->next_check_at);

        Carbon::setTestNow();
    }

    // -------------------------------------------------------------------------
    // FetchFullPost dispatch
    // -------------------------------------------------------------------------

    public function test_fetch_full_post_is_dispatched_when_feed_has_a_fetcher(): void
    {
        Queue::fake([FetchFullPost::class]);

        $feed = Feed::factory()->create(['fetcher' => ProducthuntFetcher::class]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'fetcher-guid', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        Queue::assertPushed(FetchFullPost::class);
    }

    public function test_fetch_full_post_is_not_dispatched_when_feed_has_no_fetcher(): void
    {
        Queue::fake([FetchFullPost::class]);

        $feed = Feed::factory()->create(['fetcher' => null]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'no-fetcher-guid', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        Queue::assertNotPushed(FetchFullPost::class);
    }

    public function test_summarise_post_is_dispatched_when_feed_has_no_fetcher(): void
    {
        Queue::fake([SummarisePost::class]);

        $feed = Feed::factory()->create(['fetcher' => null]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'summarise-guid', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        Queue::assertPushed(SummarisePost::class);
    }

    public function test_summarise_post_is_not_dispatched_when_feed_has_a_fetcher(): void
    {
        Queue::fake([FetchFullPost::class, SummarisePost::class]);

        $feed = Feed::factory()->create(['fetcher' => ProducthuntFetcher::class]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'fetcher-summarise-guid', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed);

        Queue::assertNotPushed(SummarisePost::class);
    }

    public function test_refresh_does_not_resummarise_a_post_that_already_has_one(): void
    {
        Queue::fake([SummarisePost::class]);

        $feed = Feed::factory()->create(['fetcher' => null]);

        Post::factory()->create([
            'feed_id' => $feed->id,
            'source_id' => 'already-summarised',
            'summary' => 'Existing summary.',
            'themes' => ['technology'],
        ]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'already-summarised', 'title' => 'Updated Title', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed, false, true);

        // Refreshing re-imports the same RSS content, so paying to summarise it again is waste
        Queue::assertNotPushed(SummarisePost::class);
    }

    public function test_refresh_summarises_a_post_a_previous_run_left_unsummarised(): void
    {
        Queue::fake([SummarisePost::class]);

        $feed = Feed::factory()->create(['fetcher' => null]);

        Post::factory()->create([
            'feed_id' => $feed->id,
            'source_id' => 'never-summarised',
            'summary' => null,
            'themes' => null,
        ]);

        $this->bindMockResponse($this->feedXml([
            ['guid' => 'never-summarised', 'title' => 'Updated Title', 'pubDate' => now()->subHour()->toRfc2822String()],
        ]));

        CheckFeed::dispatchSync($feed, false, true);

        Queue::assertPushed(SummarisePost::class);
    }

    // -------------------------------------------------------------------------
    // Audio enclosures
    // -------------------------------------------------------------------------

    public function test_audio_url_is_stored_for_audio_enclosure(): void
    {
        $feed = Feed::factory()->create();

        $this->bindMockResponse($this->feedXml([
            [
                'guid' => 'audio-guid',
                'pubDate' => now()->subHour()->toRfc2822String(),
                'enclosure' => ['url' => 'https://example.com/episode.mp3', 'type' => 'audio/mpeg'],
            ],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseHas('posts', [
            'source_id' => 'audio-guid',
            'audio_url' => 'https://example.com/episode.mp3',
        ]);
    }

    public function test_audio_url_is_not_set_for_non_audio_enclosure(): void
    {
        $feed = Feed::factory()->create();

        $this->bindMockResponse($this->feedXml([
            [
                'guid' => 'video-guid',
                'pubDate' => now()->subHour()->toRfc2822String(),
                'enclosure' => ['url' => 'https://example.com/video.mp4', 'type' => 'video/mp4'],
            ],
        ]));

        CheckFeed::dispatchSync($feed);

        $this->assertDatabaseMissing('posts', ['audio_url' => 'https://example.com/video.mp4']);
    }
}
