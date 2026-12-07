<?php

use \WikipaliApi\Api\AdminApi;
use \WikipaliApi\Model\PostApiV3AdminCommandRunsRequest;

/*
 * v3 管理后台 · 运行命令：/v3/admin/commands、/v3/admin/command-runs（+/{run}）（仅 root / administrator）。
 *
 * **只在 local 上跑**，其余服务器（含线上）整个文件 SKIP（admin_commands_local_only()）。
 *
 * 401 / 403 用普通测试账号；读用 admin_token()（没配就 SKIP）。
 * **不在任何服务器上真的启动命令**：白名单里都是全库批处理，而且服务器上没跑 worker 时任务会一直排队、
 * 之后同一条命令一律 409。写只测 422（校验在建行之前，不写库），走 admin_write_token()。
 */

/** 本文件的用例只在 local 服务器上跑 */
function admin_commands_local_only(): void
{
    if ((config()['server_key'] ?? null) !== 'local') {
        skip('admin/commands 用例只在 local 上跑');
    }
}

/* ---- 无 token → 401 ---- */

test('GET /v3/admin/commands（无 token）→ 401', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class)->getApiV3AdminCommandsWithHttpInfo());
    assert_status(401, $res, 'commands');
    assert_problem($res, 'commands');
});

test('POST /v3/admin/command-runs（无 token）→ 401', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class)->postApiV3AdminCommandRunsWithHttpInfo(new PostApiV3AdminCommandRunsRequest()));
    assert_status(401, $res, 'command-runs');
});

/* ---- 普通用户 → 403 ---- */

test('GET /v3/admin/command-runs（非管理员）→ 403', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class, required_token())->getApiV3AdminCommandRunsWithHttpInfo());
    assert_status(403, $res, 'command-runs');
    assert_problem($res, 'command-runs');
});

/* ---- 管理员：读 ---- */

test('GET /v3/admin/commands → 200 白名单', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class, admin_token())->getApiV3AdminCommandsWithHttpInfo());
    assert_status(200, $res, 'commands');
    $names = array_column($res['body']['data'], 'name');
    assert_eq(true, in_array('opensearch:index-term', $names, true), 'commands 含 opensearch:index-term');
    foreach ($res['body']['data'] as $row) {
        foreach (['name', 'description', 'group', 'arguments', 'options'] as $key) {
            assert_has_key($key, $row, 'commands.data[]');
        }
    }
});

test('GET /v3/admin/command-runs → 200 分页', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class, admin_token())->getApiV3AdminCommandRunsWithHttpInfo(per_page: 5));
    assert_status(200, $res, 'command-runs');
    assert_has_key('total', $res['body']['meta'], 'command-runs.meta');
    foreach ($res['body']['data'] as $row) {
        foreach (['id', 'command', 'arguments', 'options', 'status', 'exit_code', 'operator', 'created_at'] as $key) {
            assert_has_key($key, $row, 'command-runs.data[]');
        }
    }
});

test('GET /v3/admin/command-runs（非法状态）→ 422', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class, admin_token())->getApiV3AdminCommandRunsWithHttpInfo(filter_status: 'bogus'));
    assert_status(422, $res, 'command-runs');
    assert_field_error('filter.status', $res, 'command-runs');
});

test('GET /v3/admin/command-runs/{run}（不存在）→ 404', function () {
    admin_commands_local_only();
    $res = request(fn () => api(AdminApi::class, admin_token())->getApiV3AdminCommandRunsRunWithHttpInfo('00000000-0000-4000-8000-000000000000'));
    assert_status(404, $res, 'command-runs/{run}');
});

/* ---- 管理员：写（只测 422，不建行；只在 admin_write_servers 上跑） ---- */

test('POST /v3/admin/command-runs（不在白名单）→ 422', function () {
    admin_commands_local_only();
    $body = new PostApiV3AdminCommandRunsRequest();
    $body->setCommand('migrate:fresh');
    $res = request(fn () => api(AdminApi::class, admin_write_token())->postApiV3AdminCommandRunsWithHttpInfo($body));
    assert_status(422, $res, 'command-runs');
    assert_field_error('command', $res, 'command-runs');
});

test('POST /v3/admin/command-runs（缺必填位置参数）→ 422', function () {
    admin_commands_local_only();
    $body = new PostApiV3AdminCommandRunsRequest();
    $body->setCommand('opensearch:index-tipitaka');
    $res = request(fn () => api(AdminApi::class, admin_write_token())->postApiV3AdminCommandRunsWithHttpInfo($body));
    assert_status(422, $res, 'command-runs');
    assert_field_error('arguments.book', $res, 'command-runs');
});
