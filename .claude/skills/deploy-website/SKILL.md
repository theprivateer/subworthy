---
name: deploy-website
description: Deploy Subworthy to production on Forge with the Forge CLI - decide whether what's merged into main since the live release needs a deploy at all, run the checks, check migrations and anything the server needs first, trigger the deploy, and confirm the new commit is live. Use when asked to deploy, ship or release Subworthy, after merging PRs that change the running site, or to ask whether main needs deploying.
---

# Deploying Subworthy

Merging into `main` doesn't deploy: push-to-deploy is off in Forge (since 2026-12-13). A deploy is triggered by hand,
and only when what's changed affects the running site. Deploying is a production change, migrations included, so
deploy only when Phil asks, or after asking him.

- **Server:** `personal-ai-apps` (Forge id 1186722, `forge@165.245.204.17`). **Site:** `subworthy.philstephens.com`
  (Forge id 3538349).
- Each release is a git checkout, so the live commit is
  `ssh forge@165.245.204.17 'git -C ~/subworthy.philstephens.com/current rev-parse HEAD'`.

## Steps

1. **What's live, and what isn't.** Get the live commit as above. `git fetch -q`, then
   `git log --oneline <live>..origin/main` and `git diff --stat <live> origin/main`.
2. **Does it need a deploy?** Only if something the running site uses changed. These don't, on their own:
   `.claude/`, `.agents/`, `.codex/`, `AGENTS.md`, `README.md`, `.gitignore`, `.github/`, `boost.json` and test-only
   changes (`tests/`, `phpunit.xml`). `git diff --name-only <live> origin/main` minus those is what would go live. If
   nothing is left, say so and stop: there's nothing to deploy.
3. **Can it go live?**
   - Migrations: `git diff --name-only <live> origin/main -- database/migrations`. Say what each does; they run on
     deploy. A destructive one (dropping or renaming a column or table) needs Phil's explicit OK.
   - Anything that needs setting on the server first (a new environment variable, a daemon, a schedule): say so.
     Never change the server's `.env` (no `forge env:push`).
   - The daily issue goes out at the minute in `users.delivery_time` (UTC). Don't deploy within a few minutes of it.
4. **The checks,** on `main` as it is on GitHub: `git switch main && git pull --ff-only`, then
   `npm run build && composer ci:check`. Stop if they fail.
5. **Ask** (unless Phil already said to deploy this): the commits, what changes for readers, migrations, and
   anything the server needs.
6. **Deploy:** `forge deploy subworthy.philstephens.com`. One at a time; never two deploys back to back.
7. **Confirm it's live:** the live commit (step 1) must be `origin/main`'s head, `php artisan migrate:status` on the
   server must show nothing pending, and `storage/logs/laravel.log` must have no new errors other than the usual
   feed fetch failures (`CheckFeed`, 404s, timeouts, unresolvable hosts). If it failed,
   `forge deploy:logs subworthy.philstephens.com`, and say what it said. Don't retry blindly.
8. **Say** the commit that's live, what it brought, and anything Phil should try.

## The Forge CLI and the server

- `forge` is installed globally with Composer (`laravel/forge-cli`, pinned to 2.0.4). It reports itself as 2.0.0 and
  warns it's out of date: ignore that warning.
- If the server context is lost, `forge server:switch 1186722`.
- Config is cached on the server, so a change to its `.env` takes effect only after a deploy or
  `php artisan config:cache`. That's Phil's to do; say so when it's needed.
- Use `ssh` for the read-only checks above. Anything else that reaches production (`tinker` that writes, the
  restarts, `env:pull`/`env:push`, `database:shell`) only when Phil asks, and never `env:push`.
