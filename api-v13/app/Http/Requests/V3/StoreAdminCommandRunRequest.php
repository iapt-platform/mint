<?php

namespace App\Http\Requests\V3;

use App\Services\V3\AdminCommandService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * `POST /v3/admin/command-runs` 的入参：启动一条白名单里的 artisan 命令。
 *
 * arguments / options 的键与各自的规则随 command 变，由 {@see AdminCommandService::rules()} 按白名单
 * （config `mint.admin_commands`）生成：不在白名单里的命令、没登记的参数一律 422。
 */
class StoreAdminCommandRunRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $command = $this->input('command');

        return app(AdminCommandService::class)->rules(is_string($command) ? $command : null);
    }
}
