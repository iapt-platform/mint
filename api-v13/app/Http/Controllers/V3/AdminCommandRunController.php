<?php

namespace App\Http\Controllers\V3;

use App\Http\Controllers\Concerns\ResolvesCurrentUser;
use App\Http\Controllers\Controller;
use App\Http\Requests\V3\IndexAdminCommandRunRequest;
use App\Http\Requests\V3\StoreAdminCommandRunRequest;
use App\Http\Resources\V3\AdminCommandRunResource;
use App\Services\V3\AdminCommandService;

/**
 * 管理后台：启动 artisan 命令并查看运行状态（仅 root / administrator）。新资源，没有 v2 前身。底层表 `admin_command_runs`。
 *
 * 启动只是建行并投递 RabbitMQ（`admin_command` 队列），由 worker `mq:admin.command` 在子进程里执行；
 * 前端轮询单条或列表看状态。
 */
class AdminCommandRunController extends Controller
{
    use ResolvesCurrentUser;

    public function __construct(private readonly AdminCommandService $commands) {}

    /**
     * 列出启动记录
     *
     * 最新的在前，不带命令输出（看输出取单条）。
     *
     * @queryParam filter[command] string 命令名
     * @queryParam filter[status] string 状态。Enum: queued,running,succeeded,failed
     * @queryParam page integer 页码。Default: 1
     * @queryParam per_page integer 每页数量，最大 100。Default: 20
     */
    public function index(IndexAdminCommandRunRequest $request)
    {
        return AdminCommandRunResource::collection(
            $this->commands->list($request->validated('filter', []), $request->integer('per_page', 20))
        );
    }

    /**
     * 启动一条命令
     *
     * 命令须在白名单里（`GET /v3/admin/commands`），参数按白名单校验。建好后排队，由 worker 依次执行。
     * 同一条命令、参数也完全相同的任务还在排队或运行时 409（参数不同的照常排队，如 book 1–217 逐个启动）。
     *
     * @bodyParam command string required 命令名，如 opensearch:index-term
     * @bodyParam arguments array<string,string> 位置参数 {名字: 值}，名字与类型见 `GET /v3/admin/commands`
     * @bodyParam options array<string,mixed> 选项 {名字: 值}；布尔选项传 true 表示带上开关
     *
     * @responseStatus 201 已排队
     * @responseStatus 409 同命令同参数的任务还在排队或运行
     * @responseStatus 503 任务队列不可用，没有排上
     */
    public function store(StoreAdminCommandRunRequest $request)
    {
        $run = $this->commands->start(
            $this->currentUser($request)['user_uid'],
            $request->validated('command'),
            $request->validated('arguments', []),
            $request->validated('options', []),
        );

        return AdminCommandRunResource::make($run);
    }

    /**
     * 查看一次启动
     *
     * 含命令输出的末尾（最多 64KB；运行中大约每 30 秒刷新一次）。
     */
    public function show(string $run)
    {
        return AdminCommandRunResource::make($this->commands->find($run));
    }
}
