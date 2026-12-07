// src/features/admin-commands/CommandRunTable.tsx
/**
 * 启动记录，最新的在前，可按状态筛选。还有排队 / 运行中的任务时每 5 分钟自动刷新（useCommandRuns）。
 */
import { useState } from "react";
import { Alert, Button, Space, Table, Tooltip, Typography } from "antd";
import type { ColumnsType } from "antd/es/table";
import { ReloadOutlined } from "@ant-design/icons";
import dayjs from "dayjs";
import type { CommandRun, CommandRunQuery, CommandRunStatus } from "../../api/adminCommands";
import { useCommandRuns } from "../../hooks/useAdminCommands";
import { useT } from "../admin-stats/helpers";
import { commandLine, duration } from "./helpers";
import StatusTag from "./StatusTag";

const STATUSES: CommandRunStatus[] = ["queued", "running", "succeeded", "failed"];

interface Props {
  version: number;
  onOpen: (run: string) => void;
}

const CommandRunTable = ({ version, onOpen }: Props) => {
  const t = useT();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState<CommandRunStatus>();
  const query: CommandRunQuery = { page, per_page: 20, ...(status ? { "filter[status]": status } : {}) };
  const { data, loading, error, refresh } = useCommandRuns(query, version);

  const columns: ColumnsType<CommandRun> = [
    {
      title: t("admin.commands.created_at"),
      dataIndex: "created_at",
      width: 130,
      render: (v: string) => <Tooltip title={dayjs(v).format("YYYY-MM-DD HH:mm:ss")}>{dayjs(v).format("MM-DD HH:mm")}</Tooltip>,
    },
    {
      title: t("admin.commands.command"),
      dataIndex: "command",
      ellipsis: true,
      render: (_: string, r) => <Typography.Text code>{commandLine(r)}</Typography.Text>,
    },
    {
      title: t("admin.commands.status"),
      dataIndex: "status",
      width: 120,
      filters: STATUSES.map((v) => ({ value: v, text: t(`admin.commands.status.${v}`) })),
      filterMultiple: false,
      filteredValue: status ? [status] : null,
      render: (v: CommandRunStatus) => <StatusTag status={v} />,
    },
    { title: t("admin.commands.duration"), key: "duration", width: 100, render: (_: unknown, r) => duration(r) },
    { title: t("admin.commands.operator"), key: "operator", width: 120, render: (_: unknown, r) => r.operator?.nickName ?? "—" },
    {
      key: "actions",
      width: 90,
      render: (_: unknown, r) => (
        <Button size="small" type="link" onClick={() => r.id && onOpen(r.id)}>
          {t("admin.commands.output")}
        </Button>
      ),
    },
  ];

  return (
    <>
      <Space style={{ marginBottom: 8 }} wrap>
        <Button icon={<ReloadOutlined />} loading={loading} onClick={refresh}>
          {t("admin.commands.refresh")}
        </Button>
        <Typography.Text type="secondary" style={{ fontSize: 12 }}>
          {t("admin.commands.poll.tip")}
        </Typography.Text>
      </Space>
      {!!error && <Alert type="error" showIcon message={t("admin.commands.load_failed")} style={{ marginBottom: 8 }} />}
      <Table<CommandRun>
        size="small"
        rowKey="id"
        loading={loading}
        columns={columns}
        dataSource={data?.data ?? []}
        scroll={{ x: 720 }}
        onChange={(pagination, filters) => {
          const next = (filters.status?.[0] as CommandRunStatus | undefined) ?? undefined;
          if (next !== status) {
            setStatus(next);
            setPage(1);
          } else {
            setPage(pagination.current ?? 1);
          }
        }}
        pagination={{ current: page, pageSize: 20, total: data?.meta?.total ?? 0, showSizeChanger: false }}
      />
    </>
  );
};

export default CommandRunTable;
