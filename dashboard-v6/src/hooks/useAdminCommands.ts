// src/hooks/useAdminCommands.ts
/**
 * 管理后台「运行命令」页的数据 hook，共用 useAdminStats 的 useAsync（参数变了或调 refresh() 就重取）。
 * 另带轮询：数据里还有排队 / 运行中的任务时，每 POLL_MS 重取一次；都结束了就停。
 */
import { useEffect } from "react";
import {
  ACTIVE_STATUSES,
  getAdminCommands,
  getCommandRun,
  getCommandRuns,
  type AdminCommand,
  type CommandRunDetail,
  type CommandRunList,
  type CommandRunQuery,
  type CommandRunStatus,
} from "../api/adminCommands";
import { useAsync, type AsyncState } from "./useAdminStats";

/** 轮询间隔：5 分钟。命令多是几十分钟到几小时的批处理，没必要更勤 */
export const POLL_MS = 5 * 60 * 1000;

const isActive = (status?: CommandRunStatus) => !!status && ACTIVE_STATUSES.includes(status);

/** active 为真时每 POLL_MS 调一次 refresh */
const usePoll = (active: boolean, refresh: () => void) => {
  useEffect(() => {
    if (!active) return;
    const timer = window.setInterval(refresh, POLL_MS);
    return () => window.clearInterval(timer);
  }, [active, refresh]);
};

export const useAdminCommands = (): AsyncState<AdminCommand[]> => useAsync(() => getAdminCommands(), "commands");

/** version 变了就重取（启动了新命令之后由页面递增）。 */
export const useCommandRuns = (query: CommandRunQuery, version: number): AsyncState<CommandRunList> => {
  const state = useAsync(() => getCommandRuns(query), JSON.stringify(query) + version);
  usePoll(!!state.data?.data?.some((run) => isActive(run.status)), state.refresh);
  return state;
};

/** run 为 null 时不请求（抽屉关着）。 */
export const useCommandRun = (run: string | null): AsyncState<CommandRunDetail> => {
  const state = useAsync(run ? () => getCommandRun(run) : null, run ?? "");
  usePoll(!!run && isActive(state.data?.status), state.refresh);
  return state;
};
