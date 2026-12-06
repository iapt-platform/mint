<?php

namespace App\Services\V3;

use App\Http\Api\Mq;

/**
 * 三藏下载的生成任务投递到 RabbitMQ，由 `mq:export.tipitaka` 消费。
 *
 * 分两个队列：单部作品（几秒钟）与打包（分类 / 整个 channel，大的要十分钟）各有自己的 worker——
 * 否则一个整库打包会把后面所有单部作品的下载堵上十分钟。
 * 队列在 `config/mint.rabbitmq.queues` 里定义（`app:create-queue` 按它建队列）；这里与 worker 都经 name()
 * 按键引用，配置里没有这个键就抛异常，不会悄悄往一个没人建、没人消费的队列里投。
 *
 * 单独成类只为测试能换掉它（`$this->mock(TipitakaExportQueue::class)`），不连真的 RabbitMQ。
 */
class TipitakaExportQueue
{
    /** 单部作品（false）或打包（true）的队列名 */
    public static function name(bool $bulk): string
    {
        $name = $bulk ? 'export_tipitaka_bulk' : 'export_tipitaka';
        if (! array_key_exists($name, config('mint.rabbitmq.queues', []))) {
            throw new \LogicException("queue [{$name}] is not defined in mint.rabbitmq.queues");
        }

        return $name;
    }

    public function push(string $exportId, bool $bulk): void
    {
        Mq::publish(self::name($bulk), ['id' => $exportId]);
    }
}
