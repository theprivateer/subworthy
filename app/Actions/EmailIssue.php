<?php

namespace App\Actions;

use App\Models\Issue;
use App\Notifications\NewIssue;

/**
 * Emails an issue to its owner, and only its owner, then records when it went. Used for the daily send and for
 * sending an issue again; it never creates an issue or moves the reader's last_delivered_at.
 */
class EmailIssue
{
    public function __invoke(Issue $issue): void
    {
        $issue->loadIssue();

        $issue->user->notify(new NewIssue($issue));

        // loadIssue() leaves issue_posts on the model as an attribute, so the model itself can't be saved.
        $emailedAt = now();
        Issue::query()->whereKey($issue->getKey())->update(['emailed_at' => $emailedAt]);
        $issue->setAttribute('emailed_at', $emailedAt)->syncOriginalAttribute('emailed_at');
    }
}
