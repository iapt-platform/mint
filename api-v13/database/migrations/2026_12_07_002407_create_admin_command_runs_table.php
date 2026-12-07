<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 管理后台启动的 artisan 命令：一次启动一行。后台建行并投递到 RabbitMQ（admin_command 队列），
     * worker（mq:admin.command）取出后在子进程里跑命令，回写状态与输出。可启动的命令见 config mint.admin_commands。
     */
    public function up(): void
    {
        Schema::create('admin_command_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique()->comment('对外 id');
            $table->string('command', 64)->comment('artisan 命令名，须在 mint.admin_commands 白名单里');
            $table->json('arguments')->comment('位置参数 {名字: 值}，已按白名单校验');
            $table->json('options')->comment('选项 {名字: 值}，布尔选项值为 true');
            $table->string('status', 16)->default('queued')->comment('queued 排队 / running 运行中 / succeeded 成功 / failed 失败');
            $table->integer('exit_code')->nullable()->comment('命令退出码；没跑完或没启动成功为空');
            $table->text('output')->nullable()->comment('命令输出的末尾（最多 64KB），运行中定期刷新');
            $table->uuid('operator_uid')->comment('启动人（user_infos.userid）');
            $table->timestampTz('started_at')->nullable()->comment('worker 开始运行的时间');
            $table->timestampTz('finished_at')->nullable()->comment('结束时间（成功或失败）');
            $table->timestamps();

            $table->index(['command', 'status']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_command_runs');
    }
};
