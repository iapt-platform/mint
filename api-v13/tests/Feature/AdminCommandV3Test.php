<?php

use App\Models\AdminCommandRun;
use App\Models\UserInfo;
use App\Services\V3\AdminCommandQueue;
use App\Services\V3\AdminCommandService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * v3 管理后台启动 artisan 命令（仅 root / administrator）：
 *
 *   GET  /api/v3/admin/commands             白名单
 *   GET  /api/v3/admin/command-runs         启动记录
 *   POST /api/v3/admin/command-runs         启动
 *   GET  /api/v3/admin/command-runs/{run}   单条（带输出）
 *
 * 队列换成 mock，不连 RabbitMQ；worker 执行用 Process::fake，不真的起子进程。
 * 这里断言的是形状而非契约（spectator 尚未安装，见 v3-resource skill 第 3 步）。
 */
function commandAdmin(): string
{
    $uid = makeStudio('cmdadmin-'.Str::random(6));
    UserInfo::where('userid', $uid)->update(['role' => json_encode(['administrator'])]);

    return $uid;
}

function commandRun(array $extra = []): AdminCommandRun
{
    return AdminCommandRun::create([
        'uid' => (string) Str::uuid(), 'command' => 'opensearch:index-term', 'arguments' => [], 'options' => [],
        'status' => AdminCommandRun::QUEUED, 'operator_uid' => (string) Str::uuid(), ...$extra,
    ]);
}

/* ------------------------------------------------------------------ 权限 */

it('requires login', function (string $method, string $path) {
    $this->json($method, "/api/v3/admin/{$path}")->assertUnauthorized();
})->with([
    ['GET', 'commands'], ['GET', 'command-runs'], ['POST', 'command-runs'], ['GET', 'command-runs/'.Str::uuid()],
]);

it('forbids non-admin users', function (string $method, string $path) {
    $this->json($method, "/api/v3/admin/{$path}", [], authHeader(makeStudio('plain-'.Str::random(5))))->assertForbidden();
})->with([
    ['GET', 'commands'], ['GET', 'command-runs'], ['POST', 'command-runs'], ['GET', 'command-runs/'.Str::uuid()],
]);

/* ------------------------------------------------------------------ 白名单 */

it('lists the whitelisted commands with their parameters', function () {
    $data = $this->getJson('/api/v3/admin/commands', authHeader(commandAdmin()))->assertOk()->json('data');

    expect(array_column($data, 'name'))->toBe(array_keys(config('mint.admin_commands')));
    $tipitaka = collect($data)->firstWhere('name', 'opensearch:index-tipitaka');
    expect($tipitaka['group'])->toBe('weekly')
        ->and($tipitaka['description'])->not->toBe('')
        ->and($tipitaka['arguments'][0])->toMatchArray(['name' => 'book', 'type' => 'integer', 'required' => true])
        ->and(collect($tipitaka['options'])->firstWhere('name', 'granularity'))
        ->toMatchArray(['type' => 'enum', 'values' => ['all', 'chapter', 'paragraph'], 'default' => 'all']);
});

it('keeps the whitelist in step with the command definitions', function () {
    $commands = Artisan::all();
    foreach (config('mint.admin_commands') as $name => $spec) {
        expect($commands)->toHaveKey($name);
        $definition = $commands[$name]->getDefinition();
        // 登记的位置参数顺序必须与命令定义一致（按顺序拼命令行）
        $declared = array_keys($spec['arguments'] ?? []);
        expect($declared)->toBe(array_slice(array_keys($definition->getArguments()), 0, count($declared)), $name);
        // 必填的位置参数都要登记，否则从后台永远启动不了
        foreach ($definition->getArguments() as $arg) {
            if ($arg->isRequired()) {
                expect($declared)->toContain($arg->getName());
            }
        }
        foreach ($spec['options'] ?? [] as $opt => $param) {
            expect($definition->hasOption($opt))->toBeTrue("{$name} --{$opt}")
                ->and($param['type'] === 'boolean')->toBe(! $definition->getOption($opt)->acceptValue(), "{$name} --{$opt}");
        }
    }
});

/* ------------------------------------------------------------------ 启动 */

it('queues a whitelisted command', function () {
    $this->mock(AdminCommandQueue::class)->shouldReceive('push')->once();
    $admin = commandAdmin();

    $data = $this->postJson('/api/v3/admin/command-runs', [
        'command' => 'opensearch:index-tipitaka',
        'arguments' => ['book' => 93],
        'options' => ['granularity' => 'paragraph', 'resume' => true, 'test' => false, 'para' => null],
    ], authHeader($admin))->assertCreated()->json('data');

    expect($data)->toMatchArray(['command' => 'opensearch:index-tipitaka', 'status' => 'queued', 'exit_code' => null])
        ->and($data['arguments'])->toBe(['book' => '93'])
        ->and($data['options'])->toBe(['granularity' => 'paragraph', 'resume' => true])
        ->and($data['operator']['id'])->toBe($admin)
        ->and($data)->not->toHaveKey('output');
    expect(AdminCommandRun::where('uid', $data['id'])->value('status'))->toBe('queued');
});

it('keeps the parameters of commands whose names contain dots', function () {
    $this->mock(AdminCommandQueue::class)->shouldReceive('push')->once();

    $this->postJson('/api/v3/admin/command-runs', [
        'command' => 'upgrade:chapter.dynamic.weekly',
        'options' => ['book' => 93, 'test' => true],
    ], authHeader(commandAdmin()))->assertCreated()->assertJsonPath('data.options', ['book' => '93', 'test' => true]);
});

it('rejects commands and parameters outside the whitelist', function (array $body, string $field) {
    $this->mock(AdminCommandQueue::class)->shouldNotReceive('push');

    $this->postJson('/api/v3/admin/command-runs', $body, authHeader(commandAdmin()))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(AdminCommandRun::count())->toBe(0);
})->with([
    'not whitelisted' => [['command' => 'migrate:fresh'], 'command'],
    'missing command' => [[], 'command'],
    'missing required argument' => [['command' => 'opensearch:index-tipitaka'], 'arguments.book'],
    'unknown argument' => [['command' => 'opensearch:index-term', 'arguments' => ['x' => 1]], 'arguments'],
    'unknown option' => [['command' => 'opensearch:index-term', 'options' => ['force' => true]], 'options'],
    'wrong type' => [['command' => 'opensearch:index-tipitaka', 'arguments' => ['book' => 'abc']], 'arguments.book'],
    'bad enum' => [['command' => 'opensearch:index-tipitaka', 'arguments' => ['book' => 1], 'options' => ['granularity' => 'bogus']], 'options.granularity'],
    'bad date' => [['command' => 'credits:settle-activity', 'options' => ['date' => '2026/12/01']], 'options.date'],
]);

it('refuses to start a command whose identical run is still queued or running', function (string $status) {
    $this->mock(AdminCommandQueue::class)->shouldNotReceive('push');
    commandRun(['status' => $status, 'options' => ['word' => 'dhamma']]);

    $this->postJson('/api/v3/admin/command-runs', ['command' => 'opensearch:index-term', 'options' => ['word' => 'dhamma']], authHeader(commandAdmin()))
        ->assertStatus(409)->assertJsonPath('type', fn ($type) => str_ends_with($type, 'admin-command-active'));
})->with(['queued', 'running']);

it('queues the same command with different parameters', function () {
    $this->mock(AdminCommandQueue::class)->shouldReceive('push')->once();
    commandRun(['status' => AdminCommandRun::RUNNING, 'options' => ['word' => 'dhamma']]);

    $this->postJson('/api/v3/admin/command-runs', ['command' => 'opensearch:index-term', 'options' => ['word' => 'sati']], authHeader(commandAdmin()))
        ->assertCreated();
});

it('allows another run once the previous one finished', function () {
    $this->mock(AdminCommandQueue::class)->shouldReceive('push')->once();
    commandRun(['status' => AdminCommandRun::FAILED]);

    $this->postJson('/api/v3/admin/command-runs', ['command' => 'opensearch:index-term'], authHeader(commandAdmin()))->assertCreated();
});

it('marks the run failed and answers 503 when the queue is down', function () {
    $this->mock(AdminCommandQueue::class)->shouldReceive('push')->andThrow(new RuntimeException('connection refused'));

    $this->postJson('/api/v3/admin/command-runs', ['command' => 'app:upgrade-progress'], authHeader(commandAdmin()))
        ->assertStatus(503);
    expect(AdminCommandRun::sole()->status)->toBe('failed');
});

/* ------------------------------------------------------------------ 查看 */

it('lists runs newest first without output, filterable by status', function () {
    commandRun(['status' => 'succeeded', 'output' => 'old', 'created_at' => now()->subHour()]);
    $latest = commandRun(['status' => 'running', 'output' => 'new']);
    $admin = commandAdmin();

    $all = $this->getJson('/api/v3/admin/command-runs', authHeader($admin))->assertOk();
    expect($all->json('meta.total'))->toBe(2)
        ->and($all->json('data.0.id'))->toBe($latest->uid)
        ->and($all->json('data.0'))->not->toHaveKey('output');

    $running = $this->getJson('/api/v3/admin/command-runs?filter[status]=running', authHeader($admin))->assertOk();
    expect($running->json('meta.total'))->toBe(1);

    $this->getJson('/api/v3/admin/command-runs?filter[status]=bogus', authHeader($admin))->assertUnprocessable();
});

it('shows one run with its output', function () {
    $run = commandRun(['status' => 'succeeded', 'exit_code' => 0, 'output' => "indexed 3 terms\n"]);

    $this->getJson("/api/v3/admin/command-runs/{$run->uid}", authHeader(commandAdmin()))
        ->assertOk()->assertJsonPath('data.output', "indexed 3 terms\n")->assertJsonPath('data.exit_code', 0);
    $this->getJson('/api/v3/admin/command-runs/'.Str::uuid(), authHeader(commandAdmin()))->assertNotFound();
});

/* ------------------------------------------------------------------ worker */

it('builds the command line with options before arguments', function () {
    $run = commandRun(['command' => 'upgrade:community.term', 'arguments' => ['lang' => 'zh-Hans', 'word' => '-x'], 'options' => ['fresh' => true, 'word' => 'a b']]);

    expect(array_slice(app(AdminCommandService::class)->argv($run), 1))
        ->toBe(['artisan', 'upgrade:community.term', '--no-interaction', '--no-ansi', '--fresh', '--word=a b', '--', 'zh-Hans', '-x']);
});

it('runs a queued command and records the outcome', function (int $exitCode, string $status) {
    Process::fake(['*' => Process::result(output: "working\n", exitCode: $exitCode)]);
    $run = commandRun(['options' => ['fresh' => true]]);

    app(AdminCommandService::class)->run($run->uid);

    $run->refresh();
    expect($run->status)->toBe($status)
        ->and($run->exit_code)->toBe($exitCode)
        ->and($run->output)->toBe("working\n")
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull();
    Process::assertRan(fn (PendingProcess $process) => in_array('opensearch:index-term', $process->command, true)
        && in_array('--fresh', $process->command, true));
})->with([[0, 'succeeded'], [1, 'failed']]);

it('ignores runs that are not queued', function () {
    Process::fake();
    $run = commandRun(['status' => AdminCommandRun::SUCCEEDED]);

    app(AdminCommandService::class)->run($run->uid);

    Process::assertNothingRan();
    expect($run->refresh()->status)->toBe('succeeded');
});

it('fails runs left running by a dead worker', function () {
    $running = commandRun(['status' => AdminCommandRun::RUNNING]);
    $queued = commandRun(['command' => 'app:upgrade-progress']);

    expect(app(AdminCommandService::class)->failAbandoned())->toBe(1)
        ->and($running->refresh()->status)->toBe('failed')
        ->and($queued->refresh()->status)->toBe('queued');
});
