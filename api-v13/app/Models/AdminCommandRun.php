<?php

namespace App\Models;

use App\Services\V3\AdminCommandService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * 管理后台启动的一次 artisan 命令（`admin_command_runs` 表）。只给 v3 用，读写经 {@see AdminCommandService}。
 *
 * @property string $uid
 * @property string $command
 * @property array<string, string> $arguments
 * @property array<string, string|bool> $options
 * @property string $status
 * @property int|null $exit_code
 * @property string|null $output
 * @property string $operator_uid
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AdminCommandRun extends Model
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const STATUSES = [self::QUEUED, self::RUNNING, self::SUCCEEDED, self::FAILED];

    /** 还没结束的状态：同一条命令有这样的行就不准再启动 */
    public const ACTIVE = [self::QUEUED, self::RUNNING];

    protected $fillable = [
        'uid', 'command', 'arguments', 'options', 'status', 'exit_code', 'output', 'operator_uid', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'options' => 'array',
            'exit_code' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(UserInfo::class, 'operator_uid', 'userid');
    }
}
