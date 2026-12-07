// src/features/admin-commands/StatusTag.tsx
// 启动记录的状态标签（表格与抽屉共用）。
import { Tag } from "antd";
import { CheckCircleOutlined, ClockCircleOutlined, CloseCircleOutlined, SyncOutlined } from "@ant-design/icons";
import type { CommandRunStatus } from "../../api/adminCommands";
import { useT } from "../admin-stats/helpers";

const STATUS_TAG: Record<CommandRunStatus, { color: string; icon: React.ReactNode }> = {
  queued: { color: "default", icon: <ClockCircleOutlined /> },
  running: { color: "processing", icon: <SyncOutlined spin /> },
  succeeded: { color: "success", icon: <CheckCircleOutlined /> },
  failed: { color: "error", icon: <CloseCircleOutlined /> },
};

const StatusTag = ({ status }: { status?: CommandRunStatus }) => {
  const t = useT();
  if (!status) return null;
  return (
    <Tag color={STATUS_TAG[status].color} icon={STATUS_TAG[status].icon}>
      {t(`admin.commands.status.${status}`)}
    </Tag>
  );
};

export default StatusTag;
