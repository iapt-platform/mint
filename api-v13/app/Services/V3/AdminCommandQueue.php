<?php

namespace App\Services\V3;

use App\Http\Api\Mq;

/**
 * 管理后台启动的命令投递到 RabbitMQ 的 `admin_command` 队列，由 `mq:admin.command` 消费。
 *
 * 单独成类只为测试能换掉它（`$this->mock(AdminCommandQueue::class)`），不连真的 RabbitMQ。
 */
class AdminCommandQueue
{
    public const NAME = 'admin_command';

    public static function name(): string
    {
        if (! array_key_exists(self::NAME, config('mint.rabbitmq.queues', []))) {
            throw new \LogicException('queue ['.self::NAME.'] is not defined in mint.rabbitmq.queues');
        }

        return self::NAME;
    }

    public function push(string $runUid): void
    {
        Mq::publish(self::name(), ['id' => $runUid]);
    }
}
