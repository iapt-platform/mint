<?php

namespace App\Http\Resources\V3;

use Illuminate\Http\Request;

/**
 * 管理后台可以启动的一条 artisan 命令（载荷来自 AdminCommandService::catalog()）。
 *
 * group：daily 每日任务 / weekly 每周任务（对应 documents/tasks.md）。
 * 参数 type：string / integer / boolean（只有选项会是，传 true 带上开关）/ date（Y-m-d）/ enum（取值见 values）。
 * description 取自命令自己的定义，可能是空串。
 */
class AdminCommandResource extends BaseResource
{
    /**
     * @param  Request  $request
     * @return array{
     *     name: string,
     *     description: string,
     *     group: 'daily'|'weekly'|'other',
     *     arguments: array<int, array{name: string, description: string, type: 'string'|'integer'|'boolean'|'date'|'enum', values: array<int, string>|null, required: bool, default: string|null}>,
     *     options: array<int, array{name: string, description: string, type: 'string'|'integer'|'boolean'|'date'|'enum', values: array<int, string>|null, required: bool, default: string|null}>
     * }
     */
    public function toArray($request): array
    {
        return $this->resource;
    }
}
