<?php

use App\Mcp\Servers\SubworthyServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;
use Laravel\Passport\Http\Middleware\CheckToken;

// OAuth discovery for chat apps. Not throttled: a client makes several of these requests when it signs in, and one
// refused falls back to guessed addresses that don't exist.
Mcp::oauthRoutes(registration: false);

// Dynamic client registration is public by design and creates a row each time, so it's throttled.
Route::post('oauth/register', OAuthRegisterController::class)->middleware('throttle:10,1')->name('mcp.oauth.register');

Mcp::web('/mcp', SubworthyServer::class)->middleware(['auth:api', 'throttle:mcp', CheckToken::using('mcp:use')]);
