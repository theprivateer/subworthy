# AGENTS.md

This file provides guidance to AI coding assistants when working with code in this repository.

## What this app does

Subworthy is a Laravel 13 RSS/podcast aggregator that collects content from subscribed feeds and delivers it as a personalised daily newsletter email. Users subscribe to feed URLs (individually or via OPML upload), configure delivery schedules and per-subscription filters, and receive a single daily digest. Imported posts are summarised and categorised by an AI agent built on `laravel/ai`.

## Ways of working

Work follows Linear, a branch and a pull request, unless Phil says otherwise for a particular piece of work:

1. **An issue first.** Every piece of work, whether a feature, a fix or a change being discussed, starts as an issue in the Linear team **Subworthy** (SUB). Work in several connected parts gets a Linear **project** to hold its issues. Only pick up work that has an issue: if there isn't one, say so and create it first.
2. **A branch per issue.** Never work on `main`. Make the issue's branch from `main`, in a worktree under `~/Herd/subworthy-worktrees` (such as `~/Herd/subworthy-worktrees/sub-3`). Branch names start with what the work comes from:
   - **A Linear issue:** Linear's own branch name for it (the issue's `gitBranchName`, or **Copy git branch name**, Cmd + Shift + .), as it is: `feature/` then the issue's id and title, such as `feature/sub-123-fix-login-error`. Linear finds the issue from the id, so the PR shows on it.
   - **A skill run with no issue** (such as `simplify` or `code-review`): the skill's name and the run's date, such as `simplify/2026-12-13`. Anything it leaves undone goes in Linear as issues.
   - **Anything else without an issue,** when Phil has said to go ahead without one: `no-issue/` and a short name, such as `no-issue/fix-readme-typo`, or `chore/` for tooling and ways-of-working changes.
3. **A pull request to land it.** When it's ready for review, run the checks below, push the branch and open a PR (`gh pr create`) with `Fixes SUB-n` in its description. A branch can build on another's PR (stacked PRs). Work reaches `main` only when the PR is merged, and only Phil decides when that happens.

Merging into `main` doesn't deploy (see Deploying, below), but `main` is what the next deploy sends live, so a PR is merged only when it's ready to go live.

A new worktree has no `.env`, `vendor` or `node_modules`. Set one up as CI does: `cp .env.example .env && php artisan key:generate`, `composer install`, `php artisan passport:keys` (the MCP tests sign in with Passport), `npm ci && npm run build`. The tests don't need a database of their own (see Testing conventions).

## Before pushing

Before every push, run the checks and push only when they pass:

```shell
npm run build && composer ci:check
```

`composer ci:check` is Pint in test mode and the whole PHPUnit suite. GitHub Actions runs the same on pushes to `main` and on pull requests (see Continuous integration), but don't push and wait for it to find out. Say in the reply what was run and how it went; if something fails that isn't from the change being pushed, say so rather than pushing silently.

## Deploying

Forge's push-to-deploy is off, so pushing or merging `main` doesn't change production. The site is deployed by hand with the Forge CLI, through the `deploy-website` skill (`.claude/skills/deploy-website`): it checks whether what's changed since the live release affects the running site at all (docs, `.claude/` and tests alone don't), runs the checks, looks at migrations and anything the server needs first, deploys, and confirms the new commit is live. A deploy is a production change, migrations included, so it happens only when Phil asks or agrees.

## Development environment

This project runs under Laravel Herd. The scheduler and queue worker must be running to process feeds and dispatch issues:

```shell
php artisan schedule:work      # runs the scheduler every minute
php artisan queue:work         # processes queued jobs
```

Frontend assets use Vite:

```shell
npm run dev       # dev server with HMR
npm run build     # production build
```

## Common commands

```shell
php artisan migrate            # run migrations
composer ci:check              # Pint in test mode + the full test suite (run before every push)
php artisan test               # run full test suite
php artisan test --filter=Foo  # run a single test class or method
./vendor/bin/phpunit           # alternative test runner
php artisan tinker             # REPL
./vendor/bin/pint --dirty      # format changed files (Laravel preset)
composer lint                  # format everything with Pint

php artisan posts:backfill-summaries   # dispatch SummarisePost for posts missing summary/themes
php artisan issues:resend 208 --user=reader@example.com   # email an issue to its owner again, by edition
```

## Architecture

### Content pipeline

Feed checking and issue delivery are entirely queue-driven. The scheduler fires every minute and dispatches jobs based on stored timestamps:

1. **`CheckFeed` job** — imports an RSS/Atom feed via `laminas/laminas-feed` using a custom Guzzle HTTP client. Creates or updates `Post` records, skipping posts older than a month and any with an `ArchivedPost` tombstone. If the feed has a `fetcher` class set, dispatches `FetchFullPost`; otherwise dispatches `SummarisePost` directly. Updates `Feed.next_check_at` to the next hour on success, or +15 minutes on failure. When every attempt fails, `failed()` records `Feed.failing_since` and a short `Feed.last_error`; after `feeds.check_daily_after_hours` (24) of failures, or at once on 410 Gone, it sets `Feed.checked_daily_since` and the feed is checked once a day (`next_check_at` a minute before the time it failed). Any successful check clears all three and goes back to hourly. Readers see a feed that's checked daily on the home page and in the MCP `subscriptions` tool.
2. **`FetchFullPost` job** — runs a custom `FetcherContract` implementation to scrape additional content (e.g. `ProducthuntFetcher` scrapes Next.js JSON from the page). Stores result in `Post.fetched_raw`, then dispatches `SummarisePost` so the summary is built from the enriched content.
3. **`SummarisePost` job** — takes a post **id**, not a model, and returns early if the post is gone or the default AI provider has no key. Sends a truncated, tag-stripped copy of the content to the `PostSummariser` agent and writes `Post.summary` and `Post.themes`. Summaries below `feeds.summarise_min_words` are discarded; themes are always kept.
4. **`CreateDailyIssue` job** — collects posts since the user's `last_delivered_at` (two days back for a first issue), runs them through `PostFilterService`, stores surviving post IDs as JSON in an `Issue` record and advances `last_delivered_at` in one transaction, then dispatches `EmailDailyIssue`. `last_delivered_at` advances even when no issue is created, and before the email is sent, so a failed email never makes the next issue repeat this one's posts (as issue 209 repeated 208's in December 2026).
5. **`EmailDailyIssue` job** — runs the `EmailIssue` action, which calls `Issue::loadIssue()` to hydrate `issue_posts`, sends the `NewIssue` mail notification using the `mail.issue` Markdown template, and sets `Issue.emailed_at`. `emailed_at` stays null when the send throws, and is null for issues from before it was recorded (December 2026). The `issues:resend` command and the `email_issue` MCP tool send through the same action; neither creates an issue or moves `last_delivered_at`.

The scheduler (registered in `bootstrap/app.php` via `withSchedule`) skips users with a `paused` timestamp. It also runs `model:prune` daily — both `Post` and `Issue` are pruned after one month. Pruned posts are archived to `ArchivedPost` (feed_id + source_id only) to prevent re-importing. `RemoveUnsubscribedFeeds` also runs daily to delete feeds with no remaining subscribers, and `queue:prune-failed --hours=168` keeps a week of `failed_jobs`.

Unsubscribing dispatches `RemoveUnsubscribedArticlesFromIssues`, which rewrites the user's existing `Issue.posts` arrays to drop that feed's posts.

### OPML import

`FeedController::import` validates an `.opml`/`.xml` upload (max 1 MB), stores it on the `local` disk, and dispatches `ProcessOpmlImport`. That job parses the file with `simplexml_load_string` under `LIBXML_NONET`, recurses nested `<outline>` nodes, de-dupes the `xmlUrl` values, and dispatches one `ImportOpmlFeed` per URL — always deleting the stored file in a `finally` block. `ImportOpmlFeed` verifies the URL is readable as a feed before calling `SubscribeToFeed`, which runs the first `CheckFeed` inline (`checkFeedImmediately: true`) so titles are populated straight away.

`SubscribeToFeed` (`app/Actions/SubscribeToFeed.php`) is the single entry point for creating a `Feed` + `Subscription` pair — feeds are de-duplicated on `protocol_less_url`. Use it rather than creating those records directly.

### AI summarisation

`App\Ai\Agents\PostSummariser` is a `laravel/ai` agent with `HasStructuredOutput`, returning `summary` (string) and `themes` (array of strings). It carries `#[UseCheapestModel]`. Provider credentials live in `config/ai.php`; `ai.default` is `openai`. Tuning knobs are in `config/feeds.php`:

- `feeds.refresh_posts` (`REFRESH_POSTS`) — re-import already-seen posts on scheduled checks
- `feeds.summarise_min_words` (`POST_SUMMARY_MIN_WORDS`) — below this, the summary is dropped but themes are kept
- `feeds.summarise_max_characters` (`POST_SUMMARY_MAX_CHARACTERS`) — content truncation before the provider call

Both `SummarisePost` and `BackfillPostSummaries` guard on `config("ai.providers.".config('ai.default').".key")`, so the app works with no key configured — posts simply fall back to their RSS preview.

### Feed extensibility

Two fields on `Feed` allow per-feed customisation:
- `Feed.formatter` — fully-qualified class name implementing `FormatterContract`. If null, `DefaultFormatter` is used, which runs content through `HTMLPurifier`, adds `target="_blank"` to links, and resolves relative image URLs.
- `Feed.fetcher` — fully-qualified class name implementing `FetcherContract`. Dispatched as `FetchFullPost` after `CheckFeed` stores the raw RSS content. See `ProducthuntFetcher` for an example.

### Filtering

`PostFilterService` evaluates per-subscription `Filter` records against each post. A filter has `field`, `operator`, and `pattern`; `Filter::FIELDS` and `Filter::OPERATORS` are the only values `AddFilter` accepts (the service reads `$post->{$field}`), and it refuses a regex that doesn't compile, which would otherwise throw in `CreateDailyIssue`. The operator (e.g. `contains`, `does_not_contain`, `regex`) maps to a method via `_camelCase` dynamic dispatch. If any filter returns true, the post is excluded from the issue.

### User delivery schedule

`User.delivery_time_local` (e.g. `0800`) combined with `User.timezone` is converted to UTC `delivery_time` on save. The scheduler matches `delivery_time` against the current UTC minute. `days_of_week` is a string of ISO day numbers (1–7); `strpos` checks whether the current day is included.

### Data model summary

- `User` → many `Subscription`, `Issue`, `ReadLater`; `paused` is a nullable timestamp the scheduler checks (no UI sets it); Passport tokens for chat apps (`HasApiTokens`, `OAuthenticatable`)
- `Feed` → many `Subscription` (shared across users); `tld` is used by `DefaultFormatter` to resolve root-relative image paths; `failing_since`, `last_error` and `checked_daily_since` track a failing feed (on `Feed`, since feeds are shared)
- `Subscription` → belongs to `User` + `Feed`; has many `Filter`; `title` overrides `Feed.title` when set
- `Post` → belongs to `Feed`; `raw` holds original RSS HTML; `fetched_raw` holds scraper output; `summary` and `themes` (JSON, cast to array) hold AI output
- `Issue` → belongs to `User`; `edition` is the issue number readers see, unique per user (not the id); `posts` JSON column holds included post IDs; `posts_excluded` holds filtered-out IDs; `emailed_at` is when its email last went. `loadIssue()` puts `issue_posts` on the model as an attribute, so don't `save()` an issue after loading it
- `ArchivedPost` — tombstone record (feed_id + source_id) to block re-import of pruned posts

`Post::getBodyAttribute()` and `getPreviewAttribute()` render through the feed's formatter on access — they are not stored columns.

### Frontend

Bootstrap 5 + Alpine.js (bundled via Livewire). SCSS compiled via Vite from `resources/scss/style.scss`. Livewire 4 is installed, but the one component — `Article` (`app/Livewire/Article.php` plus `resources/views/livewire/article.blade.php`) — is still a class-based v3-style component rather than a single-file component. It handles inline article expansion and read-later toggling without page reloads.

### MCP server

`App\Mcp\Servers\SubworthyServer` (`laravel/mcp`) is served at `/mcp` from `routes/ai.php`, behind `auth:api` (Passport), the `mcp:use` scope and the `mcp` rate limit. Chat apps find out how to sign in from the `.well-known` routes `Mcp::oauthRoutes()` registers, register themselves at `oauth/register` (throttled), and are approved by the reader on `resources/views/oauth/authorize.blade.php`. Passport's token lifetimes are set in `AppServiceProvider::configurePassport()`.

The tools are in `app/Mcp/Tools`, extending `SubworthyTool`. Each acts as the reader who connected and only ever reaches their own subscriptions, filters, issues and read-later list; posts are reached through the reader's subscriptions, since feeds and posts are shared. Issues are looked up by `edition` (the number in the email), never by id. Tools that change things call the same actions as the website (`SubscribeByUrl`, `Unsubscribe`, `AddFilter`, `SaveForLater`, `EmailIssue` in `app/Actions`), so a rule added to one applies to both. `email_issue` only ever sends to the reader's own address and is limited to `App\Mcp\Tools\EmailIssue::PER_HOUR` sends an hour per reader.

Keep the MCP server in step with the website: when a feature is added or its behaviour changes (a new rule, field, limit or refusal), say in the plan whether a tool, its description or the server's instructions should change too. Tests are in `tests/Feature/Mcp`.

### Public profile

Users have a public profile at `/@{username}` showing their issue archive. Issues are also publicly accessible at `/issue/{issue}`. Link tracking goes through `/link/{user}/{post}`.

### Testing conventions

Tests are PHPUnit, almost all under `tests/Feature`. They extend `Tests\TestCase` and add the `RefreshDatabase` trait per class when they touch the database. `phpunit.xml` forces in-memory SQLite (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), array cache/session, the array mailer, the sync queue, `HONEYPOT_ENABLED=false` and a dummy `OPENAI_API_KEY` (so `SummarisePost` runs against `PostSummariser::fake()` rather than returning early). Real environment variables still win over `phpunit.xml`, which is how CI points the suite at a migrated SQLite file instead. Use the model factories in `database/factories` rather than building rows by hand.

The PHP `tidy` extension changes what HTMLPurifier outputs when `Output.TidyFormat` is on, and GitHub's runners have it while Herd and production don't. `DefaultFormatter` leaves that option off so output is the same everywhere.

### Continuous integration

`.github/workflows/ci.yml` runs on pushes to `main` and on pull requests: a `lint` job running `pint --test` with `continue-on-error` (report only in CI, though `composer ci:check` fails on it locally), and a `tests` job that builds the frontend (`@vite` in the layouts means views cannot render without a manifest), migrates a SQLite database, and runs `php artisan test --compact`.

### Known gotchas

- `Feed::boot()` derives `tld` in a `saving` hook from `link ?? url`; never set it manually.
- `Feed::getWebsiteAttribute()` has a self-comparison bug (marked in the source) that makes it always return `tld`.
- `Feed.next_check_at` and `User.delivery_time` are 4-character `Hi` strings, not datetimes — the scheduler compares them as strings against `Carbon::now()->format('Hi')`.
- Text a feed supplies goes in `text` columns, not `string` (`varchar(255)`), since a feed can send any length: `posts.source_id`, `url` and `title`, `archived_posts.source_id`, and `feeds.title` and `link`. PostgreSQL refuses a longer value and SQLite doesn't, so the tests won't catch a `string` column here; `CheckFeedTest` checks these column types. (A 410-character gift link kept one post out of every issue in December 2026.)
- `PostFilterService::filter()` returns `true` when a post should be **excluded**.
- Jobs that run after content is written (`SummarisePost`) take an id rather than a model, so they read the current row instead of a stale serialised copy. Follow that pattern for anything queued behind a write.

## Framework rules

Detailed rules for Laravel and Livewire live in `.claude/rules/` and auto-load when working on matching files — no `@` imports needed here:

- `.claude/rules/laravel.md` — loads for all `**/*.php` files
- `.claude/rules/livewire.md` — loads for `app/Livewire/**` and `resources/views/livewire/**`

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain — don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== livewire/core rules ===

# Livewire

- Livewire allows you to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
