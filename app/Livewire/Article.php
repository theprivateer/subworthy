<?php

namespace App\Livewire;

use App\Actions\SaveForLater;
use Livewire\Component;

class Article extends Component
{
    public $post;

    public $readLater;

    public $user;

    public $authUser;

    public $fullArticle = false;

    public $readingLater = false;

    public $showReadLaterButton = false;

    public $showRemove = false;

    public $showExpiry = false;

    public function mount()
    {
        // Issues are publicly accessible. $user is always the issue owner; $authUser is the
        // currently logged-in visitor (or null for a guest). Only show the read-later button when the
        // viewer is looking at their own issue.
        if ($this->authUser) {
            if ($this->authUser->id == $this->user->id) {
                $this->showReadLaterButton = true;

                $readLaters = $this->authUser->readLaters->pluck('post_id')->all();

                if (in_array($this->post->id, $readLaters)) {
                    $this->readingLater = true;
                }
            }
        }
    }

    public function render()
    {
        return view('livewire.article');
    }

    public function showFull()
    {
        $this->fullArticle = true;

        $this->dispatch('postOpened', id: 'post_'.$this->post->id);
    }

    public function showPreview()
    {
        $this->fullArticle = false;

        $this->dispatch('postClosed', id: 'post_'.$this->post->uuid);
    }

    public function readLater()
    {
        // Verify the viewer is the issue owner — prevents creating read-laters for other users.
        if (! auth()->check() || auth()->id() !== $this->user->id) {
            abort(403);
        }

        app(SaveForLater::class)->save(auth()->user(), $this->post);

        $this->readingLater = true;
    }

    public function removeReadLater()
    {
        if (! auth()->check() || auth()->id() !== $this->user->id) {
            abort(403);
        }

        app(SaveForLater::class)->remove(auth()->user(), $this->post);

        $this->readingLater = false;
    }
}
