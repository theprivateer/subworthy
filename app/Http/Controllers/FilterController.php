<?php

namespace App\Http\Controllers;

use App\Actions\AddFilter;
use App\Models\Filter;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class FilterController extends Controller
{
    public function store(Request $request, Subscription $subscription, AddFilter $addFilter)
    {
        // Filters decide what is excluded from an issue, so writing one to a subscription
        // you do not own lets you silently empty someone else's newsletter.
        abort_if($subscription->user_id !== auth()->id(), 404);

        $validated = Validator::make($request->all(), AddFilter::rules())
            ->after(AddFilter::regexMustCompile(...))
            ->validate();

        $addFilter($subscription, $validated['field'], $validated['operator'], $validated['pattern']);

        flash('Filter created');

        return back();
    }

    public function update(Request $request, Filter $filter)
    {
        $this->authoriseFilter($filter);

        $rules = AddFilter::rules();

        $validated = Validator::make($request->all(), [
            'field_'.$filter->id => $rules['field'],
            'operator_'.$filter->id => $rules['operator'],
            'pattern_'.$filter->id => $rules['pattern'],
        ])->after(fn ($validator) => AddFilter::regexMustCompile($validator, 'operator_'.$filter->id, 'pattern_'.$filter->id))->validate();

        $filter->update([
            'field' => $validated['field_'.$filter->id],
            'operator' => $validated['operator_'.$filter->id],
            'pattern' => $validated['pattern_'.$filter->id],
        ]);

        flash('Filter updated');

        return back();
    }

    public function destroy(Request $request, Filter $filter)
    {
        $this->authoriseFilter($filter);

        $filter->delete();

        flash('Filter deleted');

        return back();
    }

    /**
     * A filter is owned through its subscription, so ownership is checked one hop up.
     * 404 rather than 403 matches SubscriptionController and avoids confirming that a
     * given filter id exists.
     */
    private function authoriseFilter(Filter $filter): void
    {
        abort_if($filter->subscription?->user_id !== auth()->id(), 404);
    }
}
