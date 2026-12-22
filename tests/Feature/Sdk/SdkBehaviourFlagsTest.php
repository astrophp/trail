<?php

use Astro\Trail\Tests\Fixtures\Agents\AssistantAgent;
use Astro\Trail\Tests\Fixtures\Agents\RememberingAgent;
use Astro\Trail\Tests\Fixtures\Agents\ResearcherAgent;
use Astro\Trail\Tests\Fixtures\Capture\Approvals;
use Astro\Trail\Tests\Fixtures\Capture\Failures;
use Astro\Trail\Tests\Fixtures\Capture\Streams;
use Astro\Trail\Tests\Fixtures\Conversations\ConversationParticipant;
use Astro\Trail\Tests\Fixtures\Sdk\FakeAnthropic;
use Astro\Trail\Tests\Fixtures\Sdk\Sdk;
use Astro\Trail\Tests\Fixtures\Tools\ApprovalTool;
use Astro\Trail\Tests\Fixtures\Tools\CallbackTool;
use Astro\Trail\Tests\Fixtures\Tools\LookupTool;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Ai;
use Laravel\Ai\Approvals\Decision;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Responses\Data\ToolCall;

/*
|--------------------------------------------------------------------------
| The SDK behaviour flags against the installed SDK
|--------------------------------------------------------------------------
|
| Each flag in Sdk is read from the version Composer installed. These tests
| make the SDK do the thing each flag describes and check that the flag agrees
| with what the SDK did, so a flag set against the wrong release fails here
| rather than as a confusing failure somewhere else.
|
*/

function sdkFlagDisagrees(string $flag, string $observed): string
{
    return "Sdk::{$flag}() disagrees with the SDK's behaviour: laravel/ai ".Sdk::version()." {$observed}.";
}

it('says whether a tool that throws ends the run', function () {
    FakeAnthropic::script([
        FakeAnthropic::toolUse([['id' => 'toolu_1', 'name' => 'explode', 'input' => []]]),
        FakeAnthropic::text('ok'),
    ]);

    Failures::outcome(fn () => (new AssistantAgent([new CallbackTool('explode', fn () => throw new RuntimeException('Tool broke'))]))->prompt('Hi'));

    $timeline = $this->sdk->timeline();
    $carriedOn = array_slice($timeline, array_search('ToolFailed(explode)', $timeline, true) + 1, 1) === ['StartingStep#1'];

    expect($carriedOn)->toBe(Sdk::recoversFromToolFailures(), sdkFlagDisagrees('recoversFromToolFailures', $carriedOn
        ? 'ran another step after the tool failed'
        : 'ended the run when the tool failed'))
        ->and($this->sdk->of(AgentFailed::class))->toHaveCount($carriedOn ? 0 : 1);
});

it('says whether a sub-agent that throws fails its agent tool', function () {
    AssistantAgent::fake([new ToolCall('call_1', 'ResearcherAgent', ['task' => 'Dig']), 'Done']);
    ResearcherAgent::fake([fn () => throw new RuntimeException('boom')]);

    (new AssistantAgent([new ResearcherAgent]))->prompt('Hi');

    $failed = count($this->sdk->of(ToolFailed::class)) === 1 && $this->sdk->of(ToolInvoked::class) === [];

    expect($failed)->toBe(Sdk::failsAgentToolWithSubAgent(), sdkFlagDisagrees('failsAgentToolWithSubAgent', $failed
        ? 'failed the agent tool'
        : 'returned the failure as the agent tool\'s result'));
});

it('says whether the title of a new conversation is an agent run of its own', function () {
    $this->migrateSdkTables();
    config(['ai.conversations.generate_title' => true]);
    FakeAnthropic::script([FakeAnthropic::text('Hello'), FakeAnthropic::text('A Short Title')]);

    (new RememberingAgent)->forUser(new ConversationParticipant)->prompt('Hi');

    $runs = count($this->sdk->of(PromptingAgent::class));

    expect($runs === 2)->toBe(Sdk::reportsTitleCallAsAgentRun(), sdkFlagDisagrees('reportsTitleCallAsAgentRun', "fired PromptingAgent {$runs} times"));
});

it('says whether a 401 raises InvalidApiKeyException', function () {
    FakeAnthropic::script([FakeAnthropic::error(401, 'Invalid key')]);

    $thrown = Failures::thrown(fn () => (new AssistantAgent)->prompt('Hi'));

    expect($thrown)->toBeInstanceOf(RequestException::class)
        ->and($thrown::class === 'Laravel\\Ai\\Exceptions\\InvalidApiKeyException')
        ->toBe(Sdk::raisesInvalidApiKey(), sdkFlagDisagrees('raisesInvalidApiKey', 'raised '.$thrown::class.' for a 401'));
});

it('says whether a streamed step hands over the input of a tool call as it is written', function () {
    FakeAnthropic::script([
        FakeAnthropic::toolUse([['id' => 'toolu_1', 'name' => 'lookup', 'input' => ['query' => 'x']]]),
        FakeAnthropic::text('ok'),
    ]);

    [$received] = Streams::drain((new AssistantAgent([new LookupTool]))->stream('Hi'));

    $beforeCall = array_slice($received, 0, array_search('ToolCall', $received, true));
    $streamed = $beforeCall === ['StreamStart', 'ToolInputStart', 'ToolInputDelta'];

    expect($streamed)->toBe(Sdk::streamsToolInput(), sdkFlagDisagrees('streamsToolInput', 'handed over ['.implode(', ', $beforeCall).'] before the ToolCall'));
});

it('says whether a resumed run sends the tool results in the order of the calls', function () {
    $this->migrateSdkTables();
    $user = new ConversationParticipant;

    // The gated call comes first, so the call that runs before the pause is the second one.
    FakeAnthropic::script([FakeAnthropic::toolUse([
        ['id' => 'toolu_1', 'name' => 'delete_records', 'input' => ['table' => 'users']],
        ['id' => 'toolu_2', 'name' => 'lookup', 'input' => ['query' => 'x']],
    ])]);
    $paused = Approvals::agent([new ApprovalTool, new LookupTool], $user)->prompt('Do both');

    $anthropic = FakeAnthropic::script([FakeAnthropic::text('Done')]);
    Approvals::agent([new ApprovalTool, new LookupTool], $user, $paused->conversationId)->prompt(Decision::approveAll());

    $sent = array_column(last($anthropic->requests()[0]['messages'])['content'], 'tool_use_id');

    expect($sent)->toEqualCanonicalizing(['toolu_1', 'toolu_2'])
        ->and($sent === ['toolu_1', 'toolu_2'])->toBe(Sdk::ordersResumedToolResultsByCall(), sdkFlagDisagrees('ordersResumedToolResultsByCall', 'sent the results as ['.implode(', ', $sent).']'));
});

it('says whether a failed step reports the usage of its stream', function () {
    FakeAnthropic::script([FakeAnthropic::streamError('partial', usage: ['input_tokens' => 100, 'output_tokens' => 1])]);

    Streams::drain((new AssistantAgent)->stream('Hi'));

    $usage = get_object_vars($this->sdk->sole(StepFailed::class)->event)['usage'] ?? null;

    expect($usage !== null)->toBe(Sdk::reportsUsageOfFailedSteps(), sdkFlagDisagrees('reportsUsageOfFailedSteps', $usage === null
        ? 'reported no usage for a stream that failed'
        : 'reported the usage of a stream that failed'));
});

it('says whether a stream that closes before its finish event fails its step', function () {
    FakeAnthropic::script([FakeAnthropic::streamCutShort('partial')]);

    [, $failure] = Streams::drain((new AssistantAgent)->stream('Hi'));

    expect($failure !== null)->toBe(Sdk::failsStreamsCutShort(), sdkFlagDisagrees('failsStreamsCutShort', $failure === null
        ? 'completed a stream that was cut short'
        : 'raised '.$failure::class.' for a stream that was cut short'));
});

it('says whether the laravel-cloud and open-responses drivers exist', function (string $driver) {
    config(['ai.providers.gateway' => ['driver' => $driver, 'key' => 'test-key', 'url' => 'https://gateway.test']]);

    $failure = Failures::outcome(fn () => Ai::textProvider('gateway'));

    expect($failure === null)->toBe(Sdk::hasGatewayProviders(), sdkFlagDisagrees('hasGatewayProviders', $failure === null
        ? "has the {$driver} driver"
        : "raised {$failure->getMessage()}"));
})->with(['laravel-cloud', 'open-responses']);
