<?php

namespace App\Http\Requests\V3;

use App\Models\AdminCommandRun;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `GET /v3/admin/command-runs` 的入参：后台启动过的命令。
 */
class IndexAdminCommandRunRequest extends FormRequest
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
        return [
            'filter.command' => ['sometimes', 'string', 'max:64'],
            'filter.status' => ['sometimes', Rule::in(AdminCommandRun::STATUSES)],
            'page' => ['integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:100'],
        ];
    }
}
