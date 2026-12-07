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
 * 一次只跑一条（prefetch 1），跑完才 ack。每周任务可能跑上几个小时，RabbitMQ 的 `consumer_timeout` 要比它长。
 *
 * **只能跑一个 worker**，两个原因：
 * 1. 启动时 {@see AdminCommandService::failAbandoned()} 把库里所有 running 行判为失败（假定是上一个 worker
 *    死掉留下的）。第二个 worker 启动会把第一个正在跑的任务也判掉：后台显示失败而命令其实还在跑，
 *    409 查重（只看 queued / running）也随之失效，同参数的任务能再排进来并发执行。
 * 2. 409 只拦「命令 + 参数都相同」，参数不同的照常排队（如 book 1–217），前提是同一条命令的这些任务串行执行。
 *    多个 worker 会让它们并发，而白名单里都是全库批处理，有的带断点缓存（opensearch:index-term、
 *    app:upgrade-progress），并发会互相踩。
 *
 * TODO: 需要并发时改两处：
 * - 「遗留」改用心跳判断：运行中定期更新 updated_at，超过一段时间没更新才算 worker 死了，不再启动时一刀切；
 * - 同一条命令加锁（如 Redis 按命令名），同命令不论参数都不并发，不同命令可以并行。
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
