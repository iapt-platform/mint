<?php

namespace App\Http\Resources\V3;

use App\Http\Resources\Concerns\ResolvesActor;
use App\Models\AdminCommandRun;
use Illuminate\Http\Request;

/**
 * 后台启动的一次 artisan 命令。**本类不查库**：operator 由 Service 预加载。
 *
 * output 只在单条（`GET /v3/admin/command-runs/{run}`）与新建的响应里有：命令输出的末尾（最多 64KB），
 * 运行中大约每 30 秒刷新一次；列表不带。
 *
 * @mixin AdminCommandRun
 */
class AdminCommandRunResource extends BaseResource
{
    use ResolvesActor;

    /**
     * @param  Request  $request
     * @return array{
     *     id: string,
     *     command: string,
     *     arguments: array<string, string>,
     *     options: array<string, mixed>,
     *     status: 'queued'|'running'|'succeeded'|'failed',
     *     exit_code: int|null,
     *     output?: string|null,
     *     operator: array{id: string, nickName: string, userName: string, realName: string, sn: int, avatar: string|null, roles: array|null}|null,
     *     started_at: string|null,
     *     finished_at: string|null,
     *     created_at: string,
     *     updated_at: string
     * }
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uid,
            'command' => $this->command,
            'arguments' => (object) $this->arguments,
            'options' => (object) $this->options,
            'status' => $this->status,
            'exit_code' => $this->exit_code,
            'output' => $this->whenHas('output'),
            'operator' => $this->operator ? $this->actor($this->operator) : null,
            'started_at' => $this->started_at?->toIso8601ZuluString(),
            'finished_at' => $this->finished_at?->toIso8601ZuluString(),
            'created_at' => $this->created_at->toIso8601ZuluString(),
            'updated_at' => $this->updated_at->toIso8601ZuluString(),
        ];
    }
}
