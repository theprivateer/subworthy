# Subworthy

Subworthy is a Laravel RSS and podcast aggregator that turns a set of subscribed feeds into a single personalised newsletter email. Users subscribe to feed URLs (individually or by uploading an OPML export), set the time and days they want their digest, apply per-subscription filters to drop content they don't care about, and receive one daily issue. Each issue is also kept as a browsable archive on a public profile page.

## Features

- **Feed subscriptions** — subscribe by URL; if the URL isn't a feed, Laminas' feed-link discovery is used to find one, and multiple candidates are presented as a choice.
- **OPML import** — upload an `.opml`/`.xml` export (up to 1 MB). Parsing, de-duplication, and per-feed validation happen on the queue, so nested folder structures import without blocking the request.
- **Scheduled daily digests** — per-user delivery time, timezone, and days of the week. Users with a `paused` timestamp are skipped by the scheduler.
- **Per-subscription filters** — `contains`, `does not contain`, `equals`, `does not equal`, `regex`, and `regex (no match)` against a post's title or body. A single matching filter excludes the post. A regex that doesn't compile is refused.
- **AI summaries and themes** — `SummarisePost` sends article content to the configured provider (via `laravel/ai`) and stores a short excerpt plus 1–3 broad topic categories on the post. Summaries are discarded for posts under a word threshold; themes are kept for every post.
- **Custom fetchers and formatters** — feeds can name a class to scrape richer content than the RSS body provides, or to change how the stored HTML is rendered.
- **Read Later** — save posts from an issue and revisit them at `/readlater`.
- **Chat apps (MCP)** — connect Claude, ChatGPT or another MCP client at `/mcp` to read your issues, posts and subscriptions, and to email an issue to you again, subscribe, unsubscribe, change filters and save posts for later.
- **Public archive** — `/@{username}` lists a user's issues; individual issues are publicly viewable; outbound links pass through a tracking redirect.
- **Automatic housekeeping** — posts and issues are pruned after a month (pruned posts leave a tombstone so they aren't re-imported), feeds with no subscribers are deleted, failed jobs are kept for a week, and a feed that has failed for a day (or answers 410 Gone) is checked once a day and flagged on your subscriptions until it works again.
- **`posts:backfill-summaries` command** — dispatch summary/theme generation for existing posts, interactively or via flags.
- **`issues:resend` command** — email an issue to its owner again, by its issue number.

## Project structure

```
app/
  Actions/          What the website and the MCP server share: SubscribeToFeed (feed +
                    subscription creation), SubscribeByUrl, Unsubscribe, AddFilter, SaveForLater
  Ai/Agents/        PostSummariser — laravel/ai agent with structured output
  Console/Commands/ BackfillPostSummaries
  Fetchers/         FetcherContract, AbstractFetcher, ProducthuntFetcher
  Filters/          PostFilterService — evaluates Filter records against a Post
  Formatters/       FormatterContract, DefaultFormatter (HTMLPurifier + URL fixes)
  Http/Controllers/ Feed, Subscription, Filter, Issue, ReadLater, Link, Home, Auth, User
  Jobs/             CheckFeed, FetchFullPost, SummarisePost, CreateDailyIssue,
                    EmailDailyIssue, ProcessOpmlImport, ImportOpmlFeed,
                    RemoveUnsubscribedFeeds, RemoveUnsubscribedArticlesFromIssues
  Livewire/         Article — inline expansion and read-later toggling
  Mcp/              SubworthyServer and its tools, for chat apps (routes/ai.php)
  Models/           User, Feed, Subscription, Filter, Post, Issue, ArchivedPost, ReadLater
  Notifications/    NewIssue — the digest email
  Reader/           GuzzleClient — HTTP client for laminas-feed
  View/             Layout components and the ReadLater view composer
  functions.php     flash() and timezone_list() helpers (autoloaded)
bootstrap/app.php   Routing, middleware, and the every-minute scheduler
config/feeds.php    Feed refresh and post-summary tuning
config/ai.php       AI provider credentials and defaults
resources/scss/     Bootstrap 5 theme compiled by Vite
resources/views/    Blade templates, including mail/issue.blade.php
routes/web.php      Application routes (auth routes in routes/auth.php)
routes/ai.php       The MCP server at /mcp and its OAuth discovery routes
tests/Feature/      The bulk of the suite — jobs, controllers, models, filters
```

## Getting started

### Prerequisites

- PHP 8.3 or newer (developed and tested on 8.4)
- Composer
- Node.js and npm
- SQLite, MySQL, or PostgreSQL
- [Laravel Herd](https://herd.laravel.com/) — recommended; it serves the site at `https://subworthy.test`

### Installation

```shell
git clone <repository-url> subworthy
cd subworthy
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Set your database connection in `.env`. For SQLite:

```shell
touch database/database.sqlite
```

```dotenv
DB_CONNECTION=sqlite
```

Then run the migrations, create the keys Passport signs chat apps' tokens with, and build the frontend:

```shell
php artisan migrate
php artisan passport:keys
npm run build
```

### Environment variables

| Variable | Required | Description |
|---|---|---|
| `APP_KEY` | Yes | Generated by `php artisan key:generate`. |
| `APP_URL` | Yes | Base URL — used for links in the digest email. |
| `DB_CONNECTION` | Yes | `sqlite`, `mysql`, or `pgsql`. |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | For MySQL/Postgres | Standard Laravel database credentials. |
| `QUEUE_CONNECTION` | Recommended | Use `database` (or Redis/SQS) in any real setup — the content pipeline is queue-driven, and `sync` makes feed checks run inline. |
| `MAIL_MAILER` | Yes | `log` is fine locally. `mailgun` is supported via `symfony/mailgun-mailer`. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Yes | Sender identity for digests. |
| `MAILGUN_DOMAIN`, `MAILGUN_SECRET`, `MAILGUN_ENDPOINT` | If using Mailgun | Mailgun credentials. |
| `OPENAI_API_KEY` | Optional | Enables AI summaries and themes. Without it, `SummarisePost` returns early and posts fall back to their RSS preview. |
| `TRACK_ARTICLE_LINKS` | Optional | Routes article links through Subworthy to record interactions. Set to `false` to link directly to the source. Default `true`. |
| `POST_SUMMARY_MIN_WORDS` | Optional | Posts shorter than this keep their themes but have the summary discarded. Default `50`. |
| `POST_SUMMARY_MAX_CHARACTERS` | Optional | Content is truncated to this length before being sent to the provider. Default `12000`. |
| `REFRESH_POSTS` | Optional | When `true`, scheduled `CheckFeed` runs re-import already-seen posts. Default `false`. |
| `HONEYPOT_ENABLED` | Optional | Spam protection on public forms. Default `true`; disabled during tests. |

`config/ai.php` defines providers for Anthropic, Gemini, Groq, Ollama, OpenRouter, xAI and others alongside OpenAI. OpenAI is the default (`ai.default`); switch it and set that provider's key to use a different one.

### Running locally

Herd serves the site automatically at `https://subworthy.test`. Feeds are only imported and issues only sent while the scheduler and a queue worker are running:

```shell
php artisan schedule:work      # runs the scheduler every minute
php artisan queue:work         # processes queued jobs
```

For frontend work:

```shell
npm run dev       # Vite dev server with HMR
npm run build     # production build
```

## Usage

### Adding feeds

Sign up, verify your email, then add a feed URL from the home page. If the URL is a website rather than a feed, Subworthy looks for feed links on the page and either subscribes directly (one match) or asks you to choose. A `Feed` record is shared across all users who subscribe to the same URL; your `Subscription` holds your own title override and filters.

To bulk-import, upload an OPML file on the account page. The upload is stored briefly, parsed on the queue, and each `xmlUrl` is validated as a real feed before a subscription is created.

### Delivery schedule

On the account page, pick a timezone, a delivery time in 15-minute slots, and the days of the week you want issues. `delivery_time_local` (`Hi`, e.g. `0800`) is converted to a UTC `delivery_time` whenever the user is saved; the scheduler compares that string to the current UTC minute and checks that today's ISO day number appears in `days_of_week`.

### Filters

Each subscription can carry any number of filters, made up of a post `field`, an `operator`, and a `pattern`. `PostFilterService` runs them when the issue is built — a post matching any filter is recorded in `posts_excluded` instead of `posts`.

### Chat apps (MCP)

Subworthy is an [MCP](https://modelcontextprotocol.io) server at `/mcp`, so a chat app such as Claude or ChatGPT can use it as you. Add it as a custom connector with the address `https://<your Subworthy>/mcp`; the chat app sends you to Subworthy to sign in and approve it (OAuth through Laravel Passport, with the `mcp:use` scope), and then acts as you, on your own issues, subscriptions, filters and read-later list only.

| Tool | What it does |
|---|---|
| `account` | Who you're connected as, and when your issue goes out |
| `issues` | Your recent issues, by issue number (the number in the email), and when each was emailed |
| `issue` | One issue by its number, with its posts grouped by feed |
| `email_issue` | Email an issue to you again, by its number (your own address only, 5 an hour) |
| `search_posts` | Recent posts from your feeds, by words or theme |
| `subscriptions` | Your subscriptions and their filters, and whether each feed is failing |
| `read_later` | Your read-later list |
| `subscribe` | Subscribe to a feed or a website's feed (lists the choices when a site offers several) |
| `unsubscribe` | Unsubscribe, which also takes that feed's posts out of your past issues |
| `add_filter`, `remove_filter` | Change a subscription's filters |
| `save_for_later`, `remove_from_read_later` | Change your read-later list |

The tools call the same actions as the website (`app/Actions`), so the rules are the same either way. Access tokens last a day and are refreshed for up to 90 days.

### Backfilling summaries

```shell
php artisan posts:backfill-summaries                        # interactive prompts
php artisan posts:backfill-summaries --feed=all --limit=100 # non-interactive
php artisan posts:backfill-summaries --feed=3 --force       # re-summarise a feed
```

Without `--force`, only posts missing a summary or themes are dispatched. Posts with no stored content are skipped and reported. The command fails fast if the default provider has no API key.

### Sending an issue again

```shell
php artisan issues:resend 208                            # when there's only one user
php artisan issues:resend 208 --user=reader@example.com  # or --user=<username>
```

The number is the one in the email, not the database id; each user's issues are numbered separately. It sends to the issue's owner only, and doesn't create an issue or change `last_delivered_at`.

### Writing a fetcher

A fetcher scrapes content the feed doesn't include. Implement `FetcherContract`, then set the fully-qualified class name on `Feed.fetcher`:

```php
namespace App\Fetchers;

use App\Models\Post;

class ExampleFetcher extends AbstractFetcher implements FetcherContract
{
    public function fetch(Post $post)
    {
        // Scrape $post->url and write the result to $post->fetched_raw
    }
}
```

`CheckFeed` dispatches `FetchFullPost` for feeds with a fetcher, and `FetchFullPost` dispatches `SummarisePost` afterwards so the summary is generated from the enriched content. See `ProducthuntFetcher`, which reads the page's `__NEXT_DATA__` JSON.

### Writing a formatter

A formatter turns stored HTML into what's rendered. Implement `FormatterContract` and set `Feed.formatter`; leaving it null uses `DefaultFormatter`, which purifies the HTML down to a small tag allowlist, adds `target="_blank"` to links, and rewrites root-relative image paths onto the feed's domain.

## How it works

### Content pipeline

The scheduler runs every minute and dispatches work from stored timestamps:

1. Feeds whose `next_check_at` (a 4-character `Hi` string) matches the current UTC minute are dispatched as `CheckFeed` jobs.
2. **`CheckFeed`** imports the feed with `laminas/laminas-feed` over a custom Guzzle client, creating or updating `Post` records. Posts older than a month, and posts with a matching `ArchivedPost` tombstone, are skipped. It then advances `next_check_at` by an hour, or by 15 minutes if the import threw. When every attempt fails, it records `failing_since` and a short `last_error` on the feed; after `feeds.check_daily_after_hours` (`FEED_CHECK_DAILY_AFTER_HOURS`, 24) of failures, or straight away on 410 Gone, it sets `checked_daily_since` and checks the feed once a day. A successful check clears all three.
3. **`FetchFullPost`** runs the feed's `FetcherContract` implementation and stores the result in `Post.fetched_raw`.
4. **`SummarisePost`** sends the post's content to the `PostSummariser` agent and stores the returned `summary` and `themes`. It is dispatched by `FetchFullPost` when a fetcher exists, and directly by `CheckFeed` otherwise.
5. Users whose `delivery_time` matches the current minute, whose `days_of_week` includes today, and who aren't paused, receive a `CreateDailyIssue` job.
6. **`CreateDailyIssue`** collects posts created since `last_delivered_at` (or the last two days for a first issue), splits them with `PostFilterService`, and — if anything survived — creates an `Issue` holding the post IDs as JSON and advances `last_delivered_at` in one transaction, then dispatches `EmailDailyIssue`. `last_delivered_at` advances either way, and before the email is sent, so a failed email doesn't make the next issue repeat it; send it again with `issues:resend`.
7. **`EmailDailyIssue`** sends the issue through the `EmailIssue` action: it hydrates the issue via `Issue::loadIssue()`, sends the `NewIssue` notification, rendered from `resources/views/mail/issue.blade.php`, and records `emailed_at`.

Daily jobs prune `Post` and `Issue` records older than a month and remove feeds with no remaining subscribers. Unsubscribing also dispatches `RemoveUnsubscribedArticlesFromIssues`, which strips that feed's posts from the user's existing issues.

### Data model

| Model | Notes |
|---|---|
| `User` | Auth, delivery schedule, timezone, optional `paused` timestamp |
| `Feed` | Shared across users; URL, `tld`, optional `fetcher`/`formatter` class, `next_check_at`; `failing_since`, `last_error` and `checked_daily_since` while it's failing |
| `Subscription` | Joins User + Feed; optional title override; has many Filters |
| `Post` | Belongs to Feed; `raw` = original RSS HTML, `fetched_raw` = scraper output, `summary` + `themes` = AI output |
| `Issue` | Belongs to User; `posts` JSON = included post IDs, `posts_excluded` = filtered-out IDs; `emailed_at` = when its email last went |
| `ArchivedPost` | Tombstone (feed_id + source_id) preventing re-import after pruning |
| `ReadLater` | Joins User + Post |
| `Filter` | Belongs to Subscription; field + operator + pattern |

### Public routes

- `/@{username}` — public profile and issue archive
- `/issue/{issue}` — publicly viewable issue
- `/link/{user}/{post}` — tracked redirect to the original article

## Testing

The suite is PHPUnit, split into `tests/Unit` and `tests/Feature`, with almost all coverage in the feature suite. `phpunit.xml` runs it on in-memory SQLite, so it never touches the database in `.env`. It also forces array cache/session, the array mailer and the sync queue, disables the honeypot, and sets a dummy `OPENAI_API_KEY` so the summary tests run against the faked agent.

```shell
composer ci:check                       # Pint in test mode + the full suite: run before every push
php artisan test                        # full suite
php artisan test --compact              # compact output
php artisan test --filter=CheckFeedTest # a single class or method
./vendor/bin/phpunit                    # alternative runner
```

## Building

```shell
npm run build     # compiles resources/scss and resources/js into public/build
```

Frontend changes won't appear until either `npm run dev` or `npm run build` has run.

## Code style

PHP is formatted with Laravel Pint, and StyleCI is configured with the `laravel` preset (`no_unused_imports` disabled).

```shell
./vendor/bin/pint            # format everything
./vendor/bin/pint --dirty    # only changed files
./vendor/bin/pint --test     # check without writing
```

## Continuous integration

`.github/workflows/ci.yml` runs on pushes to `main` and on every pull request:

- **Pint (report only)** — runs `./vendor/bin/pint --test` and writes the result to the job summary. Style violations never fail the build.
- **PHPUnit** — installs dependencies, builds the frontend (the Blade layouts use `@vite`, so views can't render without a manifest), creates and migrates a SQLite database, then runs `php artisan test --compact`.

There is no deployment pipeline; CI only lints and tests.

## Deployment

Deployment is manual. At minimum it needs:

1. `composer install --no-dev --optimize-autoloader` and `npm ci && npm run build`
2. `php artisan migrate --force`, and once, `php artisan passport:keys` (or set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`) so chat apps can sign in
3. `php artisan config:cache route:cache view:cache` (or `php artisan optimize`)
4. A persistent queue worker (`php artisan queue:work`) and a cron entry running `php artisan schedule:run` every minute — without both, no feeds are checked and no issues are sent
5. `APP_DEBUG=false` and a real mail transport

## Contributing

There is no `CONTRIBUTING.md`. Match the existing conventions: run Pint before committing, and add or update tests alongside any behaviour change. CI reports style issues but only fails on test failures.

## License

Released under the [MIT License](LICENSE).
