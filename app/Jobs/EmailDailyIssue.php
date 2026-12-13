<?php

namespace App\Jobs;

use App\Actions\EmailIssue;
use App\Models\Issue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class EmailDailyIssue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @var Issue
     */
    private $issue;

    /**
     * Create a new job instance.
     */
    public function __construct(Issue $issue)
    {
        $this->issue = $issue;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(EmailIssue $emailIssue)
    {
        $emailIssue($this->issue);
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error('EmailDailyIssue failed', [
            'issue_id' => $this->issue->id,
            'error' => $exception?->getMessage(),
        ]);
    }
}
