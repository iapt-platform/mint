// src/features/admin-commands/CommandStartModal.tsx
/**
 * 启动命令：先选命令（按每日 / 每周分组），再按白名单声明的参数渲染表单。
 * 参数类型来自 GET /v3/admin/commands：integer 文本框（可写多值）、enum 下拉、boolean 开关（只有选项会是）、date 日期、其余文本。
 *
 * 整数参数可写「1-217」「3,4,5」或混写，展开成多组参数（几个参数都写了多值就做笛卡尔积，最多 MAX_RUNS 组），
 * 逐个调用 POST /v3/admin/command-runs——每组一个任务、一条 MQ 消息，worker 依次执行；两次调用之间隔 BATCH_INTERVAL_MS。
 * 逐个启动时：同参数的任务已在排队 / 运行（409）就跳过继续；参数不合规（422）或队列不可用（503）就停下，
 * 已经排上的不撤回。最后汇总成一条提示。
 */
import { useState } from "react";
import { Alert, DatePicker, Divider, Form, Input, Modal, Progress, Select, Switch, Typography, message } from "antd";
import type { Dayjs } from "dayjs";
import {
  startCommandRun,
  startCommandRunQuiet,
  type AdminCommand,
  type AdminCommandParam,
  type CommandRunBody,
  type CommandRunDetail,
} from "../../api/adminCommands";
import { ApiError, fieldErrorsOf } from "../../api/error";
import { useT } from "../admin-stats/helpers";
import { MAX_RUNS, countRuns, expandRuns, parseIntList } from "./expand";

type ParamValue = string | number | boolean | Dayjs | null | undefined;

interface Values {
  command: string;
  arguments?: Record<string, ParamValue>;
  options?: Record<string, ParamValue>;
}

interface Props {
  open: boolean;
  commands: AdminCommand[];
  onClose: () => void;
  /** 只启动了一个时给出它（页面打开详情）；批量时为 null */
  onStarted: (run: CommandRunDetail | null) => void;
}

const GROUPS = ["daily", "weekly", "other"] as const;

/** 批量启动时两次调用之间的间隔 */
const BATCH_INTERVAL_MS = 1000;

const sleep = (ms: number) => new Promise((resolve) => window.setTimeout(resolve, ms));

type Kind = "arguments" | "options";

/**
 * 表单值 → 若干组请求参数：去掉空值，日期转 Y-m-d，整数参数按多值写法展开（位置参数在后端都是字符串）。
 * 多值参数在展开时用「kind.name」做键，展开完再拆回 arguments / options。
 */
const plan = (values: Values, command: AdminCommand): { runs: Pick<CommandRunBody, "arguments" | "options">[]; multi: Record<string, number[]> } => {
  const single: Record<string, string | boolean> = {};
  const multi: Record<string, number[]> = {};
  for (const kind of ["arguments", "options"] as Kind[]) {
    for (const p of command[kind] ?? []) {
      const key = `${kind}.${p.name}`;
      const v = values[kind]?.[p.name ?? ""];
      if (v === null || v === undefined || v === "" || v === false) continue;
      if (p.type === "integer") {
        const list = parseIntList(String(v)) ?? [];
        if (list.length === 1) single[key] = String(list[0]);
        else if (list.length > 1) multi[key] = list;
        continue;
      }
      single[key] = typeof v === "boolean" ? v : typeof v === "object" ? v.format("YYYY-MM-DD") : String(v);
    }
  }
  if (countRuns(multi) > MAX_RUNS) return { runs: [], multi };
  const runs = expandRuns(single, multi).map((set) => {
    const body = { arguments: {} as Record<string, string>, options: {} as Record<string, string | boolean> };
    for (const [key, v] of Object.entries(set)) {
      const [kind, name] = key.split(".") as [Kind, string];
      if (kind === "arguments") body.arguments[name] = String(v);
      else body.options[name] = v;
    }
    return body;
  });
  return { runs, multi };
};

/**
 * Form.Item 把 value / checked、onChange、id 注入给它的直接子元素——也就是这个组件，
 * 所以要原样转给里面的控件，否则值进不了表单。
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Injected = Record<string, any>;

const ParamInput = ({ param, ...injected }: { param: AdminCommandParam } & Injected) => {
  const t = useT();
  const placeholder = param.default ? t("admin.commands.param.default", { value: param.default }) : undefined;
  switch (param.type) {
    case "boolean":
      return <Switch {...injected} />;
    case "integer":
      return (
        <Input
          {...injected}
          allowClear
          placeholder={[placeholder, t("admin.commands.param.multi")].filter(Boolean).join("；")}
        />
      );
    case "enum":
      return (
        <Select
          {...injected}
          allowClear
          placeholder={placeholder}
          options={(param.values ?? []).map((v) => ({ value: v, label: v }))}
        />
      );
    case "date":
      return <DatePicker {...injected} style={{ width: "100%" }} />;
    default:
      return <Input {...injected} allowClear placeholder={placeholder} />;
  }
};

const ParamFields = ({ kind, params }: { kind: Kind; params: AdminCommandParam[] }) => {
  const t = useT();
  if (params.length === 0) return null;
  return (
    <>
      <Divider plain titlePlacement="start" style={{ margin: "8px 0" }}>
        {t(`admin.commands.${kind}`)}
      </Divider>
      {params.map((p) => (
        <Form.Item
          key={p.name}
          name={[kind, p.name ?? ""]}
          label={<Typography.Text code>{kind === "options" ? `--${p.name}` : p.name}</Typography.Text>}
          extra={p.description || undefined}
          valuePropName={p.type === "boolean" ? "checked" : "value"}
          rules={[
            ...(p.required ? [{ required: true }] : []),
            ...(p.type === "integer"
              ? [
                  {
                    validator: (_: unknown, v?: string) =>
                      !v || parseIntList(v) !== null
                        ? Promise.resolve()
                        : Promise.reject(new Error(t("admin.commands.param.multi.invalid", { max: MAX_RUNS }))),
                  },
                ]
              : []),
          ]}
        >
          <ParamInput param={p} />
        </Form.Item>
      ))}
    </>
  );
};

const CommandStartModal = ({ open, commands, onClose, onStarted }: Props) => {
  const t = useT();
  const [form] = Form.useForm<Values>();
  const [saving, setSaving] = useState(false);
  const [progress, setProgress] = useState<{ done: number; total: number } | null>(null);
  const name = Form.useWatch("command", form);
  const watched = Form.useWatch([], form) as Values | undefined;
  const command = commands.find((c) => c.name === name);
  const preview = command && watched ? plan(watched, command) : null;
  const total = preview ? countRuns(preview.multi) : 0;

  /** 把 422 的字段错误标回表单（字段名是 "arguments.book" 这种点号路径） */
  const markFields = (e: unknown) => {
    const fields = fieldErrorsOf(e);
    if (fields) {
      form.setFields(
        Object.entries(fields).map(([key, errors]) => ({ name: key.split(".") as [Kind, string], errors })),
      );
    }
  };

  const submit = async () => {
    // 校验不过时 antd 已在表单上标出错误，这里吞掉 reject，免得成为未处理的 promise
    const values = await form.validateFields().catch(() => null);
    if (!values || !command) return;
    const { runs } = plan(values, command);
    if (runs.length === 0) return;
    setSaving(true);

    if (runs.length === 1) {
      try {
        const run = await startCommandRun({ command: command.name ?? "", ...runs[0] });
        message.success(t("admin.commands.start.done", { command: command.name }));
        onStarted(run);
        onClose();
      } catch (e) {
        markFields(e);
      } finally {
        setSaving(false);
      }
      return;
    }

    // 批量：逐个启动，一个任务一条 MQ 消息
    let queued = 0;
    let skipped = 0;
    let stopped: ApiError | null = null;
    setProgress({ done: 0, total: runs.length });
    for (const [i, run] of runs.entries()) {
      if (i > 0) await sleep(BATCH_INTERVAL_MS);
      try {
        await startCommandRunQuiet({ command: command.name ?? "", ...run });
        queued++;
      } catch (e) {
        if (e instanceof ApiError && e.status === 409) {
          skipped++;
        } else {
          stopped = e instanceof ApiError ? e : new ApiError(0, String(e));
          markFields(e);
          break;
        }
      }
      setProgress({ done: i + 1, total: runs.length });
    }
    setSaving(false);
    setProgress(null);

    const summary = [t("admin.commands.batch.queued", { n: queued })];
    if (skipped) summary.push(t("admin.commands.batch.skipped", { n: skipped }));
    if (stopped) summary.push(t("admin.commands.batch.stopped", { n: runs.length - queued - skipped, reason: stopped.message }));
    (stopped ? message.error : skipped ? message.warning : message.success)(summary.join("；"));
    if (queued) onStarted(null);
    if (!stopped) onClose();
  };

  return (
    <Modal
      open={open}
      title={t("admin.commands.start.title")}
      okText={total > 1 ? t("admin.commands.batch.submit", { n: total }) : t("admin.commands.start.submit")}
      confirmLoading={saving}
      okButtonProps={{ disabled: !command || total > MAX_RUNS }}
      onOk={submit}
      onCancel={onClose}
      cancelButtonProps={{ disabled: saving }}
      closable={!saving}
      mask={{ closable: !saving }}
      destroyOnHidden
      width={560}
    >
      <Form form={form} layout="vertical" preserve={false}>
        <Form.Item name="command" label={t("admin.commands.command")} rules={[{ required: true }]}>
          <Select
            showSearch
            placeholder={t("admin.commands.start.pick")}
            onChange={() => form.setFieldsValue({ arguments: undefined, options: undefined })}
            options={GROUPS.map((group) => ({
              label: t(`admin.commands.group.${group}`),
              options: commands.filter((c) => c.group === group).map((c) => ({ value: c.name, label: c.name })),
            })).filter((g) => g.options.length > 0)}
          />
        </Form.Item>
        {command && (
          <>
            {command.description && <Alert type="info" showIcon message={command.description} style={{ marginBottom: 8 }} />}
            <ParamFields kind="arguments" params={command.arguments ?? []} />
            <ParamFields kind="options" params={command.options ?? []} />
            {total > 1 && (
              <Alert
                type={total > MAX_RUNS ? "error" : "warning"}
                showIcon
                message={
                  total > MAX_RUNS
                    ? t("admin.commands.batch.too_many", { n: total, max: MAX_RUNS })
                    : t("admin.commands.batch.preview", { n: total })
                }
                style={{ marginTop: 8 }}
              />
            )}
            {progress && <Progress percent={Math.round((progress.done / progress.total) * 100)} format={() => `${progress.done} / ${progress.total}`} />}
            <Typography.Paragraph type="secondary" style={{ marginTop: 8, marginBottom: 0 }}>
              {t("admin.commands.start.tip")}
            </Typography.Paragraph>
          </>
        )}
      </Form>
    </Modal>
  );
};

export default CommandStartModal;
