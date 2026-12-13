<?php

namespace App\Actions;

use App\Jobs\RemoveUnsubscribedArticlesFromIssues;
use App\Models\Subscription;

/**
 * Ends a subscription and takes its feed's posts out of the reader's past issues.
 */
class Unsubscribe
{
    public function __invoke(Subscription $subscription): void
    {
        $subscription->delete();

        dispatch(new RemoveUnsubscribedArticlesFromIssues($subscription->user));
    }
}
