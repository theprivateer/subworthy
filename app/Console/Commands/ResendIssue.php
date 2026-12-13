<?php

namespace App\Console\Commands;

use App\Actions\EmailIssue;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

#[Signature('issues:resend {edition : The issue number, as in the email (not the database id)} {--user= : The owner\'s email address or username; needed when there is more than one user}')]
#[Description('Email an issue to its owner again, by its issue number')]
class ResendIssue extends Command
{
    public function handle(EmailIssue $emailIssue): int
    {
        $user = $this->owner();

        if (! $user) {
            return self::FAILURE;
        }

        $edition = (int) $this->argument('edition');
        $issue = $user->issues()->where('edition', $edition)->first();

        if (! $issue) {
            error("{$user->email} has no issue {$edition}. Issues are kept for a month.");

            return self::FAILURE;
        }

        $emailIssue($issue);

        info("Sent issue {$edition} to {$user->email}.");

        return self::SUCCESS;
    }

    private function owner(): ?User
    {
        $who = $this->option('user');

        if (filled($who)) {
            $user = User::query()->where('email', $who)->orWhere('username', $who)->first();

            if (! $user) {
                error("There is no user with the email address or username {$who}.");
            }

            return $user;
        }

        if (User::query()->count() === 1) {
            return User::query()->first();
        }

        error('Issue numbers belong to each user: say whose issue it is with --user=<email or username>.');

        return null;
    }
}
