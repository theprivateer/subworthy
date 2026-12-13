<?php

namespace App\Jobs;

use App\Models\ArchivedPost;
use App\Models\Feed;
use App\Models\Post;
use App\Reader\GuzzleClient;
use Carbon\Carbon;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laminas\Feed\Reader\Reader;

class CheckFeed implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    /**
     * @var Feed
     */
    private $feed;

    /**
     * @var bool
     */
    private $firstLoad;

    private $result;

    private $purifier;

    /**
     * @var false
     */
    private $refresh_posts;

    /**
     * Create a new job instance.
     *
     * @param  bool  $firstLoad
     */
    public function __construct(Feed $feed, $firstLoad = false, $refresh_posts = false)
    {
        $this->feed = $feed;
        $this->firstLoad = $firstLoad;
        $this->refresh_posts = $refresh_posts;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $start = Carbon::now();

        Reader::setHttpClient(new GuzzleClient);

        try {
            $this->result = Reader::import($this->feed->url);

            if ($this->firstLoad || is_null($this->feed->title)) {
                $this->updateFeedDetails();
            }

            foreach ($this->result as $post) {
                $this->processPostSafely($post);
            }

            // next_check_at stores a 4-digit 24-hour time string (Hi format, e.g. "0930"),
            // not a full datetime. The scheduler compares it against the current UTC time string.
            $this->feed->next_check_at = $start->addHour()->format('Hi');

            // Any success puts a failing feed back on the hourly schedule.
            $this->feed->failing_since = null;
            $this->feed->checked_daily_since = null;
            $this->feed->last_error = null;

            $this->feed->save();
        } catch (\Throwable $e) {
            // On failure, back off 15 minutes rather than a full hour to retry sooner. This is
            // written before rethrowing because an uncaught exception would otherwise leave
            // next_check_at on its old slot, stalling the feed for a full day. A feed that is
            // already checked daily stays daily.
            $this->feed->next_check_at = $this->feed->isCheckedDaily()
                ? self::sameTimeTomorrow($start)
                : $start->addMinutes(15)->format('Hi');
            $this->feed->save();

            Log::warning('CheckFeed attempt failed', [
                'feed_id' => $this->feed->id,
                'url' => $this->feed->url,
                'attempt' => $this->attempts(),
                'error' => $e->getMessage(),
            ]);

            // Rethrowing is what gives $tries and failed() any meaning. Swallowing the
            // exception here made the job report success on every error, so it never retried,
            // never recorded a failure, and a feed broken for weeks looked healthy.
            throw $e;
        }
    }

    /**
     * Retries are only useful here if they are spaced out — a feed that just refused a
     * connection is unlikely to answer differently a millisecond later.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    /**
     * A single malformed item must not cost the rest of the feed. Before this, one bad post
     * threw out of the loop into the outer handler and abandoned every remaining item.
     */
    private function processPostSafely($data): void
    {
        try {
            $this->processPost($data);
        } catch (\Throwable $e) {
            Log::warning('CheckFeed skipped an unreadable post', [
                'feed_id' => $this->feed->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function updateFeedDetails()
    {
        $this->feed->title = $this->result->getTitle();
        $this->feed->link = $this->result->getLink();
        $this->feed->description = $this->result->getDescription();

        $this->feed->save();
    }

    private function processPost($data)
    {
        // Stops us from repopulating old posts that have been pruned
        if (ArchivedPost::query()
            ->where('source_id', $data->getId())
            ->where('feed_id', $this->feed->id)
            ->exists()) {
            return;
        }

        // Skip posts older than a month — matches the pruning window — so that a first-load
        // of a feed with years of history doesn't flood the queue or the database.
        // TODO: set the pruning duration in config
        if (Carbon::parse($data->getDateCreated())->lte(now()->subMonth())) {
            return;
        }

        $post = Post::query()
            ->where('source_id', $data->getId())
            ->where('feed_id', $this->feed->id)
            ->first();

        // $refresh_posts forces re-importing content for existing posts, used when a
        // formatter or fetcher changes and existing post bodies need to be regenerated.
        if (! $post || $this->refresh_posts) {
            $raw = $data->getContent();

            $preview = $data->getDescription();

            // TODO: find any relative paths and add full domain

            $insert = [
                'feed_id' => $this->feed->id,
                'source_id' => $data->getId(),
                'url' => $data->getLink(),
                'title' => $data->getTitle(),
                'preview' => trim($preview),
                'raw' => trim($raw), // keep the raw HTML for re-parsing/purifying later
                'published_at' => Carbon::parse($data->getDateCreated()),
                'modified_at' => Carbon::parse($data->getDateModified()),
            ];

            if ($this->isAudioRSS($data)) {
                $insert['audio_url'] = optional($data->getEnclosure())->url;
            }

            $isNewPost = ! $post;

            if ($isNewPost) {
                $post = Post::create($insert);
            } else {
                $post->update($insert);
            }

            // If there is a custom fetcher for this feed, trigger that now.
            // FetchFullPost will dispatch SummarisePost once enriched content is available.
            if ($this->feed->fetcher) {
                dispatch(new FetchFullPost($post, (new $this->feed->fetcher)));
            } elseif ($isNewPost || blank($post->summary) || blank($post->themes)) {
                // A refresh re-imports the same RSS content for posts we already hold, so an
                // existing summary is still valid — re-summarising the whole archive every time
                // refresh_posts is switched on would repeat the entire AI spend for nothing.
                // Posts a previous run left unsummarised are still picked up.
                SummarisePost::dispatch($post->id);
            }
        }
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error('CheckFeed failed', [
            'feed_id' => $this->feed->id,
            'url' => $this->feed->url,
            'attempts' => $this->attempts(),
            'error' => $exception?->getMessage(),
        ]);

        $this->recordFailedCheck($exception);
    }

    /**
     * Every attempt failed, so the check failed. A feed failing for long enough, or one that's gone, moves to a
     * daily check rather than failing every 15 minutes, all day, for good.
     */
    private function recordFailedCheck(?\Throwable $exception): void
    {
        $feed = Feed::find($this->feed->id);

        if (! $feed) {
            return;
        }

        $now = Carbon::now();
        $feed->failing_since ??= $now;
        $feed->last_error = $exception ? self::describeFailure($exception) : 'The check failed.';

        $failingTooLong = $feed->failing_since->lte($now->copy()->subHours((int) config('feeds.check_daily_after_hours', 24)));

        if (! $feed->isCheckedDaily() && ($failingTooLong || self::isGone($exception))) {
            $feed->checked_daily_since = $now;
        }

        if ($feed->isCheckedDaily()) {
            $feed->next_check_at = self::sameTimeTomorrow($now);
        }

        $feed->save();
    }

    /**
     * next_check_at is a time of day, so a slot that has just passed comes round again tomorrow. A minute earlier
     * than now, so a schedule run later this same minute doesn't pick the feed straight up again.
     */
    private static function sameTimeTomorrow(Carbon $now): string
    {
        return $now->copy()->subMinute()->format('Hi');
    }

    private static function isGone(?\Throwable $exception): bool
    {
        for ($e = $exception; $e; $e = $e->getPrevious()) {
            if ($e instanceof RequestException && $e->getResponse()?->getStatusCode() === 410) {
                return true;
            }
        }

        return false;
    }

    /**
     * A short reason a reader can make sense of, rather than Guzzle's message with the response body in it.
     */
    private static function describeFailure(\Throwable $exception): string
    {
        if ($exception instanceof RequestException && $response = $exception->getResponse()) {
            return trim('The feed answered '.$response->getStatusCode().' '.$response->getReasonPhrase()).'.';
        }

        $firstLine = trim(Str::before(trim($exception->getMessage()), "\n"));

        return Str::limit($firstLine !== '' ? $firstLine : class_basename($exception), 250);
    }

    private function isAudioRSS($post)
    {
        if (! $post->getEnclosure()) {
            return false;
        }

        if (strpos($post->getEnclosure()->type, 'audio') !== false) {
            return true;
        }

        return false;
    }
}
