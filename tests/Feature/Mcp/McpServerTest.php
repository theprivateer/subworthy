<?php

namespace Tests\Feature\Mcp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private function listTools(): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }

    public function test_a_chat_app_has_to_sign_in(): void
    {
        $this->listTools()->assertUnauthorized();
    }

    public function test_a_token_without_the_mcp_scope_is_refused(): void
    {
        Passport::actingAs(User::factory()->create(), []);

        $this->listTools()->assertForbidden();
    }

    public function test_a_signed_in_chat_app_gets_every_tool_on_one_page(): void
    {
        Passport::actingAs(User::factory()->create(), ['mcp:use']);

        $names = collect($this->listTools()->assertOk()->json('result.tools'))->pluck('name')->all();

        $this->assertEqualsCanonicalizing([
            'account', 'issues', 'issue', 'email_issue', 'search_posts', 'subscriptions', 'read_later',
            'subscribe', 'unsubscribe', 'add_filter', 'remove_filter', 'save_for_later', 'remove_from_read_later',
        ], $names);
    }

    public function test_tools_say_whether_they_only_read_or_destroy(): void
    {
        Passport::actingAs(User::factory()->create(), ['mcp:use']);

        $tools = collect($this->listTools()->json('result.tools'))->keyBy('name');

        $this->assertTrue($tools['issue']['annotations']['readOnlyHint']);
        $this->assertArrayNotHasKey('readOnlyHint', (array) ($tools['email_issue']['annotations'] ?? []));
        $this->assertTrue($tools['unsubscribe']['annotations']['destructiveHint']);
        $this->assertTrue($tools['remove_filter']['annotations']['destructiveHint']);
        $this->assertTrue($tools['subscribe']['annotations']['openWorldHint']);
    }

    public function test_chat_apps_can_discover_how_to_sign_in(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('scopes_supported', ['mcp:use']);

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'));
    }

    public function test_the_approval_page_names_the_chat_app_and_the_reader(): void
    {
        $user = User::factory()->create(['username' => 'reader']);
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback']);

        $this->actingAs($user)
            ->get('/oauth/authorize?'.http_build_query([
                'client_id' => $client->getKey(),
                'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
                'response_type' => 'code',
                'scope' => 'mcp:use',
                'state' => 'abc',
                'code_challenge' => str_repeat('a', 43),
                'code_challenge_method' => 'S256',
            ]))
            ->assertOk()
            ->assertSee('Connect Claude')
            ->assertSee('use Subworthy as you, reader', false)
            ->assertSee('claude.ai');
    }
}
