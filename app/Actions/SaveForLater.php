<?php

namespace App\Actions;

use App\Models\Post;
use App\Models\ReadLater;
use App\Models\User;

/**
 * Adds a post to, or takes it off, a reader's read-later list.
 */
class SaveForLater
{
    public function save(User $user, Post $post): ReadLater
    {
        return ReadLater::firstOrCreate(['user_id' => $user->id, 'post_id' => $post->id]);
    }

    public function remove(User $user, Post $post): void
    {
        ReadLater::query()
            ->where('user_id', $user->id)
            ->where('post_id', $post->id)
            ->delete();
    }
}
