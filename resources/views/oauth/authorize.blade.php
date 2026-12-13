{{--
    Passport's approval page, shown when a chat app (Claude, ChatGPT, Claude Code) asks to connect to Subworthy's MCP
    server as the signed-in reader. Approving redirects back to the app with a code; Passport checks auth_token
    against the session.
--}}
<x-guest-layout>
    <div class="row justify-content-center mt-4">

        <div class="col-md-7 col-xl-4 col-lg-5">

            <div class="d-flex justify-content-center py-4">
                <a href="{{ url('/') }}">
                    <x-subworthy-logo size="64" />
                </a>
            </div>

            <div class="card">
                <div class="card-body">
                    <h1 class="h5 mb-3">{{ __('Connect :app', ['app' => $client->name]) }}</h1>

                    <p>{{ __(':app wants to use Subworthy as you, :name.', ['app' => $client->name, 'name' => $user->username ?? $user->email]) }}</p>

                    <p class="mb-0">{{ __('It can read your issues, posts, subscriptions and read-later list, and it can subscribe and unsubscribe, change filters and save posts for later.') }}</p>

                    @php($redirect = request()->query('redirect_uri', $client->redirect_uris[0] ?? null))
                    @if ($redirect)
                        <p class="small text-muted mt-3 mb-0 text-break">{{ __('You\'ll go back to :address.', ['address' => parse_url($redirect, PHP_URL_HOST) ?: $redirect]) }}</p>
                    @endif
                </div>

                <div class="card-footer d-flex justify-content-end align-items-center gap-2">
                    <form method="POST" action="{{ route('passport.authorizations.deny') }}">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="state" value="">
                        <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
                        <input type="hidden" name="auth_token" value="{{ $authToken }}">
                        <button type="submit" class="btn btn-outline-secondary">{{ __('Cancel') }}</button>
                    </form>

                    <form method="POST" action="{{ route('passport.authorizations.approve') }}">
                        @csrf
                        <input type="hidden" name="state" value="">
                        <input type="hidden" name="client_id" value="{{ $client->getKey() }}">
                        <input type="hidden" name="auth_token" value="{{ $authToken }}">
                        <button type="submit" class="btn btn-dark">{{ __('Connect') }}</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</x-guest-layout>
