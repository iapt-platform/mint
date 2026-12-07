// src/features/admin-commands/helpers.ts
// 「运行命令」页的表格与抽屉共用：命令行摘要、用时。
import dayjs from "dayjs";
import type { CommandRun } from "../../api/adminCommands";

/** 照着 worker 拼的样子显示：选项在前，位置参数在后 */
export const commandLine = (run: Pick<CommandRun, "command" | "arguments" | "options">) =>
  [
    run.command,
    ...Object.entries(run.options ?? {}).map(([k, v]) => (v === true ? `--${k}` : `--${k}=${String(v)}`)),
    ...Object.values(run.arguments ?? {}),
  ].join(" ");

/** 用时：已结束的是结束 - 开始，运行中的是现在 - 开始；没开始为空 */
export const duration = (run: Pick<CommandRun, "started_at" | "finished_at">): string => {
  if (!run.started_at) return "";
  const seconds = dayjs(run.finished_at ?? undefined).diff(dayjs(run.started_at), "second");
  const h = Math.floor(seconds / 3600);
  const m = Math.floor((seconds % 3600) / 60);
  const s = seconds % 60;
  return h ? `${h}h ${m}m` : m ? `${m}m ${s}s` : `${s}s`;
};
