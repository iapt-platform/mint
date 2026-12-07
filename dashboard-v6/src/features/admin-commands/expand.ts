// src/features/admin-commands/expand.ts
// 启动表单里整数参数的多值写法：「1-217」「3,4,5」，也可以混写「1-3,7,10-12」。
// 展开成多组参数，前端逐个调用 POST /v3/admin/command-runs，每组一个任务（一条 MQ 消息）。

/** 一次最多展开成多少个任务 */
export const MAX_RUNS = 500;

/** 整数参数输入框接受的写法（允许空格） */
const LIST_PATTERN = /^\s*\d+(\s*-\s*\d+)?(\s*,\s*\d+(\s*-\s*\d+)?)*\s*$/;

/**
 * 解析整数列表。空串返回 []；写法不对返回 null；区间倒写（9-3）返回 null。
 * 重复的值只留第一次出现的位置。
 */
export const parseIntList = (text: string): number[] | null => {
  if (text.trim() === "") return [];
  if (!LIST_PATTERN.test(text)) return null;
  const values: number[] = [];
  for (const part of text.split(",")) {
    const [from, to] = part.split("-").map((v) => Number(v.trim()));
    const end = to ?? from;
    if (end < from) return null;
    if (end - from >= MAX_RUNS) return null;
    for (let n = from; n <= end; n++) values.push(n);
  }
  return [...new Set(values)];
};

type Params = Record<string, string | boolean>;

/**
 * 多值参数做笛卡尔积，展开成多组参数（顺序：前面的参数变化得慢）。
 * multi 里每个参数的取值已解析好；single 是其余参数，原样带到每一组。
 */
export const expandRuns = (single: Params, multi: Record<string, number[]>): Params[] =>
  Object.entries(multi).reduce<Params[]>(
    (sets, [name, values]) => sets.flatMap((set) => values.map((v) => ({ ...set, [name]: String(v) }))),
    [single],
  );

/** 展开后的任务数（不真的展开，给表单提示用） */
export const countRuns = (multi: Record<string, number[]>): number =>
  Object.values(multi).reduce((n, values) => n * values.length, 1);
