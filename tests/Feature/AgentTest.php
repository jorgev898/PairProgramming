<?php

namespace Tests\Feature;

use App\Models\PairSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.langraph.url' => 'https://agent.test',
            'services.langraph.key' => 'secret-key',
            'services.langraph.agent_id' => 'secret-agent',
        ]);
        Http::preventStrayRequests();
    }

    private function room(array $attributes = []): PairSession
    {
        return PairSession::create($attributes + [
            'code' => 'ABC123', 'driver' => 'Ana', 'navigator' => 'Luis', 'status' => 'active',
        ]);
    }

    private function asParticipant(string $name = 'Ana'): static
    {
        return $this->actingAs(User::factory()->create())->withSession(['username_ABC123' => $name]);
    }

    public function test_room_page_does_not_expose_the_agent_credentials(): void
    {
        $this->room();

        $this->asParticipant()->get('/room/ABC123')
            ->assertOk()
            ->assertDontSee('secret-key')
            ->assertDontSee('secret-agent')
            ->assertDontSee('agent.test');
    }

    public function test_message_creates_a_thread_and_streams_the_reply(): void
    {
        $room = $this->room();
        Http::fake([
            'agent.test/threads' => Http::response(['thread_id' => 't-1']),
            'agent.test/threads/t-1/runs/stream' => Http::response("data: {\"content\":\"hi\"}\n\n"),
        ]);

        $response = $this->asParticipant()->postJson('/room/ABC123/agent/message', ['text' => 'Hello']);

        $response->assertOk();
        $this->assertSame("data: {\"content\":\"hi\"}\n\n", $response->streamedContent());
        $this->assertSame('t-1', $room->fresh()->thread_id);
        Http::assertSent(fn ($request) => $request->hasHeader('X-Api-Key', 'secret-key')
            && str_ends_with($request->url(), '/runs/stream')
            && $request['assistant_id'] === 'secret-agent'
            && $request['input']['messages'][0]['content'] === 'Hello');
    }

    public function test_message_reuses_the_existing_thread(): void
    {
        $this->room(['thread_id' => 't-9']);
        Http::fake(['agent.test/threads/t-9/runs/stream' => Http::response("data: {}\n\n")]);

        $this->asParticipant('Luis')->postJson('/room/ABC123/agent/message', ['text' => 'Hello'])->assertOk();

        Http::assertSentCount(1);
    }

    public function test_only_participants_can_use_the_agent(): void
    {
        $this->room(['thread_id' => 't-9']);
        Http::fake();

        $this->asParticipant('Stranger')->postJson('/room/ABC123/agent/message', ['text' => 'Hello'])->assertForbidden();
        $this->getJson('/room/ABC123/agent/state')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_agent_failures_and_missing_configuration_are_reported_without_details(): void
    {
        $this->room(['thread_id' => 't-9']);
        Http::fake(['agent.test/*' => Http::response('upstream secret detail', 500)]);

        $this->asParticipant()->postJson('/room/ABC123/agent/message', ['text' => 'Hello'])
            ->assertStatus(502)->assertDontSee('upstream secret detail');

        config(['services.langraph.key' => null]);
        $this->postJson('/room/ABC123/agent/message', ['text' => 'Hello'])->assertStatus(503);
    }

    public function test_state_returns_only_the_thread_messages(): void
    {
        $this->room(['thread_id' => 't-9']);
        Http::fake(['agent.test/threads/t-9/state' => Http::response([
            'values' => ['messages' => [['type' => 'ai', 'content' => 'hi']]], 'metadata' => ['x' => 1],
        ])]);

        $this->asParticipant()->getJson('/room/ABC123/agent/state')
            ->assertOk()->assertExactJson(['messages' => [['type' => 'ai', 'content' => 'hi']]]);
    }
}
