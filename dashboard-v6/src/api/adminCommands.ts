// src/api/adminCommands.ts
//
// 管理后台 · 启动 artisan 命令（v3，仅 root / administrator）：白名单、启动记录、启动。
// 类型全部从 OpenAPI 规格生成（schema.d.ts），这里不手写字段。
import { api, unwrap, unwrapQuiet } from "./client";
import type { paths } from "./schema";

type Json<P extends keyof paths, M extends "get" | "post", S extends 200 | 201 = 200> = paths[P][M] extends {
  responses: { [K in S]: { content: { "application/json": infer B } } };
}
  ? B
  : never;

export type AdminCommand = NonNullable<Json<"/v3/admin/commands", "get">["data"]>[number];
export type AdminCommandParam = NonNullable<AdminCommand["arguments"]>[number];
export type CommandRunList = Json<"/v3/admin/command-runs", "get">;
export type CommandRun = NonNullable<CommandRunList["data"]>[number];
export type CommandRunDetail = NonNullable<Json<"/v3/admin/command-runs/{run}", "get">["data"]>;
export type CommandRunStatus = NonNullable<CommandRun["status"]>;
export type CommandRunQuery = NonNullable<paths["/v3/admin/command-runs"]["get"]["parameters"]["query"]>;
export type CommandRunBody = NonNullable<
  paths["/v3/admin/command-runs"]["post"]["requestBody"]
>["content"]["application/json"];

/** 还没结束的状态：列表或详情里有这样的行才继续轮询 */
export const ACTIVE_STATUSES: readonly CommandRunStatus[] = ["queued", "running"];

export const getAdminCommands = async (): Promise<AdminCommand[]> =>
  unwrap(await api.GET("/v3/admin/commands")).data ?? [];

/** 列表与详情会被定时轮询，失败不弹提示（表格 / 抽屉里自己显示），否则断网时每 5 分钟弹一次。 */
export const getCommandRuns = async (query: CommandRunQuery): Promise<CommandRunList> =>
  unwrapQuiet(await api.GET("/v3/admin/command-runs", { params: { query } }));

export const getCommandRun = async (run: string): Promise<CommandRunDetail> =>
  unwrapQuiet(await api.GET("/v3/admin/command-runs/{run}", { params: { path: { run } } })).data as CommandRunDetail;

/** 启动一条命令。表单要字段级错误（参数不合规），调用方 catch 后用 fieldErrorsOf；409 / 503 由 unwrap 弹提示。 */
export const startCommandRun = async (body: CommandRunBody): Promise<CommandRunDetail> =>
  unwrap(await api.POST("/v3/admin/command-runs", { body })).data as CommandRunDetail;

/** 同上但不弹提示：批量逐个启动时用，结果由调用方汇总成一条提示。 */
export const startCommandRunQuiet = async (body: CommandRunBody): Promise<CommandRunDetail> =>
  unwrapQuiet(await api.POST("/v3/admin/command-runs", { body })).data as CommandRunDetail;
