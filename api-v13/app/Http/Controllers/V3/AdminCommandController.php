<?php

namespace App\Http\Controllers\V3;

use App\Http\Controllers\Controller;
use App\Http\Resources\V3\AdminCommandResource;
use App\Services\V3\AdminCommandService;

/**
 * 管理后台：可以启动的 artisan 命令（仅 root / administrator）。新资源，没有 v2 前身。
 * 白名单在 config `mint.admin_commands`，不在里面的命令不能从后台启动。
 */
class AdminCommandController extends Controller
{
    public function __construct(private readonly AdminCommandService $commands) {}

    /**
     * 列出可以启动的命令
     *
     * 白名单里的全部命令与各自允许的参数，按配置顺序，不分页（只有十来条）。前端据此渲染启动表单。
     */
    public function __invoke()
    {
        return AdminCommandResource::collection($this->commands->catalog());
    }
}
