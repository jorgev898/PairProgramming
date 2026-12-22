<?php

namespace App\Http\Controllers;

use App\Models\PairSession;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Server-side proxy for the LangGraph agent.
 *
 * The browser only talks to these endpoints, so the LangGraph URL, API key
 * and agent id never leave the server.
 */
class AgentController extends Controller
{
    /** Sends a message to the agent and streams the reply back as server-sent events. */
    public function message(Request $request, string $code): StreamedResponse|JsonResponse
    {
        $request->validate(['text' => ['required', 'string', 'max:8000']]);

        $session = $this->participantSession($code);

        if (! $this->isConfigured()) {
            return response()->json(['error' => 'The AI agent is not configured.'], 503);
        }

        try {
            $threadId = $this->threadFor($session);

            $upstream = $this->client()
                ->withOptions(['stream' => true])
                ->timeout(120)
                ->post($this->threadUrl($threadId, 'runs/stream'), [
                    'assistant_id' => config('services.langraph.agent_id'),
                    'input' => ['messages' => [['type' => 'human', 'content' => $request->input('text')]]],
                    'stream_mode' => 'messages',
                ]);
            $upstream->throw();
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'The AI agent is unavailable. Please try again.'], 502);
        }

        $body = $upstream->toPsrResponse()->getBody();

        return response()->stream(function () use ($body) {
            try {
                while (! $body->eof() && ! connection_aborted()) {
                    // Line by line: larger reads wait for a full buffer and delay the reply.
                    echo Utils::readLine($body);
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }
            } catch (\Throwable $e) {
                report($e);
            } finally {
                $body->close();
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no', // stops nginx from buffering the stream
        ]);
    }

    /** Returns the thread state. The room uses it when a stream ends without text. */
    public function state(string $code): JsonResponse
    {
        $session = $this->participantSession($code);

        if (! $this->isConfigured() || ! $session->thread_id) {
            return response()->json(['messages' => []]);
        }

        try {
            $response = $this->client()->timeout(30)->get($this->threadUrl($session->thread_id, 'state'))->throw();
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'The AI agent is unavailable. Please try again.'], 502);
        }

        return response()->json(['messages' => $response->json('values.messages') ?? []]);
    }

    /** Finds the room and checks that the current user is its driver or navigator. */
    private function participantSession(string $code): PairSession
    {
        $code = strtoupper($code);
        $session = PairSession::where('code', $code)->firstOrFail();
        $name = session('username_'.$code);

        abort_unless($name && in_array($name, [$session->driver, $session->navigator], true), 403);

        return $session;
    }

    /** Both participants share one thread, so the first one saved wins. */
    private function threadFor(PairSession $session): string
    {
        if (! $session->thread_id) {
            $threadId = $this->client()->timeout(30)
                ->withBody('{}', 'application/json')
                ->post($this->baseUrl().'/threads')
                ->throw()
                ->json('thread_id');

            throw_unless($threadId, \RuntimeException::class, 'LangGraph did not return a thread id.');

            PairSession::whereKey($session->getKey())->whereNull('thread_id')->update(['thread_id' => $threadId]);
            $session->refresh();
        }

        return $session->thread_id;
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders([
            'X-Api-Key' => config('services.langraph.key'),
            'X-Auth-Scheme' => 'langsmith-api-key',
        ]);
    }

    private function isConfigured(): bool
    {
        return filled(config('services.langraph.url'))
            && filled(config('services.langraph.key'))
            && filled(config('services.langraph.agent_id'));
    }

    private function baseUrl(): string
    {
        return rtrim(config('services.langraph.url'), '/');
    }

    private function threadUrl(string $threadId, string $path): string
    {
        return $this->baseUrl().'/threads/'.rawurlencode($threadId).'/'.$path;
    }
}
