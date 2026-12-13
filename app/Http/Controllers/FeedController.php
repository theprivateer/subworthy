<?php

namespace App\Http\Controllers;

use App\Actions\ExportSubscriptions;
use App\Actions\SubscribeByUrl;
use App\Jobs\ProcessOpmlImport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rules\File;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FeedController extends Controller
{
    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create(Request $request) {}

    /**
     * Store a newly created resource in storage.
     *
     * @return Response
     */
    public function store(Request $request, SubscribeByUrl $subscribeByUrl): RedirectResponse|View
    {
        $data = $request->validate(['url' => 'required|string']);

        $result = $subscribeByUrl($request->user()->id, $data['url']);

        if ($result->isRefused()) {
            return back()->withErrors($result->error);
        }

        if (! $result->isSubscribed()) {
            return view('feed.create', [
                'feedLinks' => $result->feedLinks,
            ]);
        }

        if ($result->subscription->wasRecentlyCreated === true) {
            flash('Subscription created');
        } else {
            flash('A Subscription to this Feed already exists');
        }

        return redirect()->route('home');
    }

    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'opml' => [
                'required',
                File::types(['opml', 'xml'])->max('1mb'),
            ],
        ]);

        // Persist the upload only long enough for the parser job to read it; the job is
        // responsible for deleting the file after success or failure.
        $path = $data['opml']->store('opml-imports', 'local');

        dispatch(new ProcessOpmlImport($request->user()->id, $path));

        flash('OPML import queued. Your subscriptions will appear as the import runs.');

        return redirect()->route('home');
    }

    public function export(Request $request, ExportSubscriptions $exportSubscriptions): StreamedResponse
    {
        return $exportSubscriptions($request->user()->id);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function show($id)
    {
        //
    }
}
