<?php

namespace App\Console\Commands;

use App\Http\Api\Mq;
use App\Services\V3\AdminCommandQueue;
use App\Services\V3\AdminCommandService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * 管理后台启动的 artisan 命令（`/v3/admin/command-runs`）的 worker：在子进程里执行，回写状态与输出。
 *
 * 一次只跑一条（prefetch 1），跑完才 ack。**只能跑一个**：启动时会把库里遗留的 running 行判为失败
 * （上一个 worker 中途死掉了，没人会再更新它们），两个 worker 会互相把对方正在跑的判掉。
 * 每周任务可能跑上几个小时，RabbitMQ 的 `consumer_timeout` 要比它长。
 *
 * 不走队列直接跑一条（排查用）：`php artisan mq:admin.command --id=<启动记录 id>`。
 */
#[Signature('mq:admin.command {--id= : 不连队列，直接执行这一条}')]
#[Description('管理后台启动的 artisan 命令')]
class MqAdminCommand extends Command
{
    public function handle(AdminCommandService $commands): int
    {
        if ($id = $this->option('id')) {
            $commands->run((string) $id);

            return self::SUCCESS;
        }

        if ($abandoned = $commands->failAbandoned()) {
            $this->warn("marked {$abandoned} abandoned run(s) as failed");
        }

        $queue = AdminCommandQueue::name();
        $this->info(" [*] Waiting for {$queue}. To exit press CTRL+C");
        Mq::worker($queue, function ($message) use ($commands) {
            if (! is_object($message) || ! is_string($message->id ?? null)) {
                return 1;
            }
            $commands->run($message->id);
            $this->info("done {$message->id}");

            return 0;
        });

        return self::SUCCESS;
    }
}
