<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\Account;
use App\Mcp\Tools\AddFilter;
use App\Mcp\Tools\EmailIssue;
use App\Mcp\Tools\Issues;
use App\Mcp\Tools\ReadLater;
use App\Mcp\Tools\RemoveFilter;
use App\Mcp\Tools\RemoveFromReadLater;
use App\Mcp\Tools\SaveForLater;
use App\Mcp\Tools\SearchPosts;
use App\Mcp\Tools\ShowIssue;
use App\Mcp\Tools\Subscribe;
use App\Mcp\Tools\Subscriptions;
use App\Mcp\Tools\Unsubscribe;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Subworthy')]
#[Version('1.0.0')]
#[Instructions(<<<'MARKDOWN'
    Subworthy collects posts from the RSS feeds a reader subscribes to and emails them once a day as an issue. Each
    issue has a number, shown in the email; use that number with the issue tool, not a database id. Issues and posts
    are kept for a month. Posts have a short AI summary and broad themes when they could be summarised.

    You act as the reader who connected, on their own subscriptions, filters, issues and read-later list only.
    Confirm before unsubscribing: it also takes that feed's posts out of their past issues. The email_issue tool emails
    an issue to the reader's own address again, such as one the issues tool shows wasn't emailed.
    MARKDOWN)]
class SubworthyServer extends Server
{
    /** Every tool on one page: not every chat app follows the list's cursor. */
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        Account::class,
        Issues::class,
        ShowIssue::class,
        EmailIssue::class,
        SearchPosts::class,
        Subscriptions::class,
        ReadLater::class,
        Subscribe::class,
        Unsubscribe::class,
        AddFilter::class,
        RemoveFilter::class,
        SaveForLater::class,
        RemoveFromReadLater::class,
    ];
}
