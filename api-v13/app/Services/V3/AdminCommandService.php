<?php

namespace App\Services\V3;

use App\Console\Commands\MqAdminCommand;
use App\Exceptions\BusinessException;
use App\Models\AdminCommandRun;
use App\Services\UserService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\Console\Command\Command;
use Throwable;

/**
 * 管理后台启动 artisan 命令（`/v3/admin/commands`、`/v3/admin/command-runs`）。
 *
 * 流程：后台 POST → 校验命令在白名单（config `mint.admin_commands`）、参数合规 → 建一行 queued →
 * 投递 `admin_command` 队列 → worker `mq:admin.command` 取出 → {@see self::run()} 在子进程里跑
 * `php artisan <命令> …`（参数以数组传给 proc_open，不经 shell），期间定期把输出末尾写回库 → 成功 / 失败。
 *
 * worker 一次只跑一条，同一条命令排了多少个都是依次执行，不会并发；所以只拦「命令与参数完全相同」的任务
 * 还在排队或运行时再启动（409，防重复点击），参数不同的照常排队（如 book 1–217 由前端逐个启动，建 217 个）。
 * worker 启动时把遗留的 running 行判为失败（上一个 worker 中途死掉了），所以只能跑一个 worker。
 */
class AdminCommandService
{
    public function __construct(private readonly AdminCommandQueue $queue) {}

    /**
     * 白名单里的命令，按配置顺序。说明、必填、默认值取自命令自己的定义。
     *
     * @return list<array{
     *     name: string,
     *     description: string,
     *     group: string,
     *     arguments: list<array{name: string, description: string, type: string, values: list<string>|null, required: bool, default: string|null}>,
     *     options: list<array{name: string, description: string, type: string, values: list<string>|null, required: bool, default: string|null}>
     * }>
     */
    public function catalog(): array
    {
        $commands = Artisan::all();
        $items = [];
        foreach (config('mint.admin_commands', []) as $name => $spec) {
            $command = $commands[$name] ?? throw new \LogicException("admin command [{$name}] does not exist");
            $definition = $command->getDefinition();

            $arguments = [];
            foreach ($spec['arguments'] ?? [] as $arg => $param) {
                $input = $definition->getArgument($arg);
                $arguments[] = $this->describe($arg, $param, $input->getDescription(), $input->isRequired(), $input->getDefault());
            }
            $options = [];
            foreach ($spec['options'] ?? [] as $opt => $param) {
                $input = $definition->getOption($opt);
                $options[] = $this->describe($opt, $param, $input->getDescription(), false, $input->acceptValue() ? $input->getDefault() : null);
            }

            $items[] = [
                'name' => $name,
                'description' => $command->getDescription(),
                'group' => $spec['group'] ?? 'other',
                'arguments' => $arguments,
                'options' => $options,
            ];
        }

        return $items;
    }

    /**
     * 启动请求的校验规则（给 FormRequest 用）。命令不在白名单时只校验命令名本身。
     *
     * 位置参数按命令定义的顺序传给 artisan，所以后面的给了、前面的就必须给。
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(?string $command): array
    {
        return [
            'command' => ['required', 'string', Rule::in(array_keys(config('mint.admin_commands', [])))],
            ...$this->paramRules($command),
        ];
    }

    /**
     * 某条命令的 arguments / options 规则。命令不在白名单时为空。
     *
     * @return array<string, array<int, mixed>>
     */
    private function paramRules(?string $command): array
    {
        $spec = is_string($command) ? config('mint.admin_commands', [])[$command] ?? null : null;
        if ($spec === null) {
            return [];
        }
        $rules = [];

        $definition = Artisan::all()[$command]->getDefinition();
        $argNames = array_keys($spec['arguments'] ?? []);
        $optNames = array_keys($spec['options'] ?? []);
        $rules['arguments'] = ['sometimes', 'array:'.implode(',', $argNames)];
        $rules['options'] = ['sometimes', 'array:'.implode(',', $optNames)];

        foreach ($argNames as $i => $arg) {
            $later = array_map(fn ($n) => "arguments.{$n}", array_slice($argNames, $i + 1));
            $presence = $definition->getArgument($arg)->isRequired()
                ? ['required']
                : ($later ? ['nullable', 'required_with:'.implode(',', $later)] : ['nullable']);
            $rules["arguments.{$arg}"] = [...$presence, ...$this->typeRules($spec['arguments'][$arg])];
        }
        foreach ($optNames as $opt) {
            $rules["options.{$opt}"] = ['nullable', ...$this->typeRules($spec['options'][$opt])];
        }

        return $rules;
    }

    /**
     * 后台启动一条命令：建行、投递队列。前端批量（如 book 1–217）就是逐个调用，每次一行、一条消息。
     *
     * @param  array<string, mixed>  $arguments  已按 {@see self::rules()} 校验
     * @param  array<string, mixed>  $options  已按 {@see self::rules()} 校验
     *
     * @throws BusinessException 409 同命令同参数的任务还在排队或运行；503 队列不可用
     */
    public function start(string $operatorUid, string $command, array $arguments, array $options): AdminCommandRun
    {
        $arguments = $this->normalize($arguments, $command, 'arguments');
        $options = $this->normalize($options, $command, 'options');
        $key = $this->paramKey($arguments, $options);
        $active = AdminCommandRun::where('command', $command)->whereIn('status', AdminCommandRun::ACTIVE)->get(['arguments', 'options']);
        if ($active->contains(fn (AdminCommandRun $row) => $this->paramKey($row->arguments, $row->options) === $key)) {
            throw new BusinessException(
                __('messages.admin_command_active', ['command' => $this->commandLine($command, $arguments, $options)]),
                409,
                'admin-command-active',
            );
        }

        $run = AdminCommandRun::create([
            'uid' => (string) Str::uuid(),
            'command' => $command,
            'arguments' => $arguments,
            'options' => $options,
            'status' => AdminCommandRun::QUEUED,
            'operator_uid' => $operatorUid,
        ]);

        try {
            $this->queue->push($run->uid);
        } catch (Throwable $e) {
            Log::error('admin-command: publish failed', ['run' => $run->uid, 'command' => $command, 'error' => $e->getMessage()]);
            $run->update(['status' => AdminCommandRun::FAILED, 'finished_at' => now(), 'output' => '[queue unavailable]']);
            throw new BusinessException(__('messages.admin_command_queue_unavailable'), 503, 'admin-command-queue-unavailable');
        }

        return $run->load(UserService::eagerLoadActor('operator')[0]);
    }

    /**
     * 启动记录，最新的在前。列表不带输出（一条最多 64KB），看输出取单条。
     *
     * @param  array{command?: string, status?: string}  $filter
     */
    public function list(array $filter, int $perPage): LengthAwarePaginator
    {
        return AdminCommandRun::query()
            ->select(['id', 'uid', 'command', 'arguments', 'options', 'status', 'exit_code', 'operator_uid', 'started_at', 'finished_at', 'created_at', 'updated_at'])
            ->with(UserService::eagerLoadActor('operator')[0])
            ->when($filter['command'] ?? null, fn ($q, $command) => $q->where('command', $command))
            ->when($filter['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    public function find(string $uid): AdminCommandRun
    {
        return AdminCommandRun::where('uid', $uid)->with(UserService::eagerLoadActor('operator')[0])->firstOrFail();
    }

    /**
     * worker 启动时调用：上一个 worker 留下的 running 行不会再有人更新，判为失败。
     *
     * 前提是只有一个 worker：有第二个时会把它正在跑的也判掉。原因与改成支持并发的 TODO 见
     * {@see MqAdminCommand}。
     */
    public function failAbandoned(): int
    {
        return AdminCommandRun::where('status', AdminCommandRun::RUNNING)->update([
            'status' => AdminCommandRun::FAILED,
            'finished_at' => now(),
        ]);
    }

    /**
     * worker 跑一条：子进程执行命令，定期写回输出末尾，结束时记退出码。只处理 queued 的行（重复投递的消息直接忽略）。
     */
    public function run(string $uid): void
    {
        $run = AdminCommandRun::where('uid', $uid)->first();
        if ($run === null || $run->status !== AdminCommandRun::QUEUED) {
            return;
        }
        $run->update(['status' => AdminCommandRun::RUNNING, 'started_at' => now()]);

        $tailBytes = (int) config('mint.admin_command.output_tail_bytes');
        $flushEvery = (int) config('mint.admin_command.flush_every');
        $output = '';
        $flushedAt = time();
        $append = function (string $chunk) use (&$output, &$flushedAt, $tailBytes, $flushEvery, $run) {
            $output = self::tail($output.$chunk, $tailBytes);
            if (time() - $flushedAt >= $flushEvery) {
                $run->update(['output' => $output]);
                $flushedAt = time();
            }
        };

        try {
            $result = Process::path(base_path())->forever()
                ->run($this->argv($run), fn (string $type, string $chunk) => $append($chunk));
            $exitCode = $result->exitCode();
            if ($output === '') {
                // 回调没收到东西（如 Process::fake）时取结果里的输出；正常情况下回调已按 stdout / stderr 交错的顺序收全
                $output = self::tail($result->output().$result->errorOutput(), $tailBytes);
            }
        } catch (Throwable $e) {
            Log::error('admin-command: process failed', ['run' => $run->uid, 'command' => $run->command, 'error' => $e->getMessage()]);
            $append("\n[".$e->getMessage()."]\n");
            $exitCode = null;
        }

        $run->update([
            'status' => $exitCode === Command::SUCCESS ? AdminCommandRun::SUCCEEDED : AdminCommandRun::FAILED,
            'exit_code' => $exitCode,
            'output' => $output,
            'finished_at' => now(),
        ]);
        Log::info('admin-command: finished', ['run' => $run->uid, 'command' => $run->command, 'exit_code' => $exitCode]);
    }

    /**
     * 子进程的命令行：选项写成 `--name=value`，布尔选项只写 `--name`；位置参数按白名单顺序（即命令定义顺序）
     * 放在 `--` 之后，以 `-` 开头的值也不会被当成选项。
     *
     * @return list<string>
     */
    public function argv(AdminCommandRun $run): array
    {
        $argv = [PHP_BINARY, 'artisan', $run->command, '--no-interaction', '--no-ansi'];
        foreach ($run->options as $name => $value) {
            $argv[] = $value === true ? "--{$name}" : "--{$name}={$value}";
        }
        if ($run->arguments) {
            $argv[] = '--';
            foreach ($run->arguments as $value) {
                $argv[] = (string) $value;
            }
        }

        return $argv;
    }

    /**
     * 去掉空值、按白名单顺序排、布尔选项只留 true，统一成字符串（布尔除外）。
     *
     * @param  array<string, mixed>  $values
     * @return array<string, string|true>
     */
    private function normalize(array $values, string $command, string $kind): array
    {
        $normalized = [];
        // 命令名里有点（upgrade:chapter.dynamic.weekly），不能拼进 config() 的点号路径
        foreach (config('mint.admin_commands', [])[$command][$kind] ?? [] as $name => $param) {
            $value = $values[$name] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if ($param['type'] === 'boolean') {
                if (filter_var($value, FILTER_VALIDATE_BOOL)) {
                    $normalized[$name] = true;
                }

                continue;
            }
            $normalized[$name] = (string) $value;
        }

        return $normalized;
    }

    /**
     * @param  array{type: string, values?: list<string>, rules?: list<string>}  $param
     * @return list<mixed>
     */
    private function typeRules(array $param): array
    {
        $type = match ($param['type']) {
            'string' => ['string'],
            'integer' => ['integer'],
            'boolean' => ['boolean'],
            'date' => ['date_format:Y-m-d'],
            'enum' => [Rule::in($param['values'] ?? [])],
            default => throw new \LogicException("unknown admin command param type [{$param['type']}]"),
        };

        return [...$type, ...($param['rules'] ?? [])];
    }

    /**
     * @param  array{type: string, values?: list<string>}  $param
     * @return array{name: string, description: string, type: string, values: list<string>|null, required: bool, default: string|null}
     */
    private function describe(string $name, array $param, string $description, bool $required, mixed $default): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'type' => $param['type'],
            'values' => $param['values'] ?? null,
            'required' => $required,
            'default' => is_scalar($default) ? (string) $default : null,
        ];
    }

    /**
     * 比较两组参数是否相同用的键。normalize() 已按白名单顺序排好、值统一成字符串 / true，直接序列化即可。
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $options
     */
    private function paramKey(array $arguments, array $options): string
    {
        return json_encode([$arguments, $options]);
    }

    /**
     * 给人看的命令行（409 提示里用），与前端显示的一致：选项在前，位置参数在后。
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $options
     */
    private function commandLine(string $command, array $arguments, array $options): string
    {
        $parts = [$command];
        foreach ($options as $name => $value) {
            $parts[] = $value === true ? "--{$name}" : "--{$name}={$value}";
        }

        return implode(' ', [...$parts, ...array_map('strval', array_values($arguments))]);
    }

    /** 只留末尾 $bytes 字节，不切断多字节字符 */
    private static function tail(string $text, int $bytes): string
    {
        return strlen($text) <= $bytes ? $text : mb_strcut($text, strlen($text) - $bytes, $bytes, 'UTF-8');
    }
}
