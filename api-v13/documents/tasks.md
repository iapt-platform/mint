# task list

全部的消息队列和定时任务列表

## MQ workers

worker 不再自建队列，队列不存在会报错退出。部署或清空 RabbitMQ 后先建队列（队列列表见 `config/mint.php` 的 `mint.rabbitmq.queues`）：

```bash
php artisan app:create-queue
```

每条消息处理完无论成功失败都 ack，不重试、不进死信队列。
处理满 `MQ_CONSUMER_LOOP_LIMIT` 条（0 = 不限）或检测到 `.stop` 文件后 worker 退出，需要外部重新拉起。

```bash
# 队列 discussion
php artisan mq:discussion

# 队列 export_pali_chapter
php artisan mq:export.pali.chapter

# 队列 export_article
php artisan mq:export.article

# 队列 progress
php artisan mq:progress

# 队列 suggestion
php artisan mq:pr

# 队列 task
php artisan mq:task

# 队列 wbw-analyses
php artisan mq:wbw.analyses

# 队列 export_tipitaka：三藏下载，单部作品（几秒钟）
php artisan mq:export.tipitaka

# 队列 export_tipitaka_bulk：三藏下载，分类 / 整个 channel 打包（最大的 channel 约 4 分钟）
php artisan mq:export.tipitaka --bulk

# 队列 admin_command：管理后台（dashboard-v6 /admin/commands）启动的 artisan 命令，只能跑一个
php artisan mq:admin.command

```

`mq:admin.command` 在子进程里执行后台启动的命令（白名单见 `config/mint.php` 的 `mint.admin_commands`，
下面的每日 / 每周任务，另有几条按需手工跑的数据升级），一次一条，运行中约每 30 秒把输出末尾（64KB）写回 `admin_command_runs`。
**只能跑一个 worker**：启动时会把库里遗留的 running 行判为失败（上一个 worker 中途死掉了）。
每周任务可能跑几个小时，同样要调大 RabbitMQ 的 `consumer_timeout`。

三藏下载的两个 worker 要分开跑，打包才不会堵住单部作品。它们处理完一条才 ack。实测 cs6 整个 channel（282 部作品）的 html 打包 217 秒、zip 43.7 MiB、
内存峰值 172 MB（2026-11-22，段落缓存全冷；阅读段落冷启动优化之前是 2286 秒）。
数据库或渲染变慢时仍可能超过 RabbitMQ 的 `consumer_timeout`（默认 30 分钟），建议调大，否则跑到一半被服务端断开（开发机 `rabbitmq.conf` 是 333600000，约 92 小时）。
生成的文件存在默认磁盘的临时区 `{ATTACHMENTS_TEMPORARY_BUCKET_NAME}/tipitaka-exports/{channel}/{format}/{work-sn|category-id|channel}`
（生产是 S3，下载时 302 跳到 S3 临时链接）。路径只按范围定，Redis 里的导出状态（7 天，`mint.tipitaka_export`）过期或译文改了，
重新生成时覆盖同一个文件，不会积累旧文件。
中间文件在 `storage/app/tmp/tipitaka-export/`，跑完即删。
epub / docx 依赖服务器上的 `pandoc`（3.x，路径可用 `PANDOC_PATH` 指定）。

`ai_translate_v2`（`rabbitmq:consume`）待第二阶段重构 worker 后补上。`content` 队列已移除（无消费者，发送端已注释，见 `SentenceController@update` 的 FIXME）。

## every five minutes

```bash
php artisan app:index-open-search
```

## daily

start at: 16:00 UTC

```bash
# 更新单词首选意思
php artisan upgrade:dict.default.meaning

# 社区术语表（这个 channel 只由本任务维护；跑完会换 /v3/glossaries/community 的 ETag）
php artisan upgrade:community.term zh-Hans

# 导出离线数据
# 废弃 2026-12-07
# php artisan export:offline lzma

# AI 对话积分：把读经、编辑时长结算成积分。补齐上线以来所有漏结算的日子，
# 漏跑几天都没关系，下次跑会补上；可重复执行，不会重复入账。
# 任务出问题时管理员可在 dashboard-v6 /admin/credits 手工「补齐漏结算」或「重算某一天」（同一套逻辑）；
# 最近一次运行（任务或手工）也显示在那里
php artisan credits:settle-activity

```

## weekly

start at: Mon 16:00 UTC

```bash
# update corpus
# dir is option omit to storage/resources
# 废弃 2026-12-07
# php artisan app:update-corpus --dir=***

# index tipitaka
php artisan opensearch:index-tipitaka 0 --granularity=chapter

# index term
php artisan opensearch:index-term

# 逐词译数据库分析
php artisan upgrade:wbw.analyses

# 段落更新图
php artisan app:upgrade-progress

# 段落更新图
php artisan upgrade:chapter.dynamic.weekly

```
