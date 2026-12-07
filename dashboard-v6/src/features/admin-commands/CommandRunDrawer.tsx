// src/features/admin-commands/CommandRunDrawer.tsx
/**
 * 一次启动的详情与命令输出（末尾 64KB）。还在排队 / 运行时每 5 分钟重取一次，也可以手动刷新。
 */
import { Alert, Button, Descriptions, Drawer, Space, Typography } from "antd";
import { ReloadOutlined } from "@ant-design/icons";
import dayjs from "dayjs";
import { useCommandRun } from "../../hooks/useAdminCommands";
import { useT } from "../admin-stats/helpers";
import { commandLine, duration } from "./helpers";
import StatusTag from "./StatusTag";

interface Props {
  run: string | null;
  onClose: () => void;
}

const time = (v?: string | null) => (v ? dayjs(v).format("YYYY-MM-DD HH:mm:ss") : "—");

const CommandRunDrawer = ({ run, onClose }: Props) => {
  const t = useT();
  const { data, loading, error, refresh } = useCommandRun(run);
  const detail = data && data.id === run ? data : null;

  return (
    <Drawer
      open={!!run}
      onClose={onClose}
      size="large"
      title={t("admin.commands.run.title")}
      extra={
        <Button icon={<ReloadOutlined />} loading={loading} onClick={refresh}>
          {t("admin.commands.refresh")}
        </Button>
      }
    >
      {!!error && <Alert type="error" showIcon message={t("admin.commands.load_failed")} style={{ marginBottom: 12 }} />}
      {detail && (
        <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
          <Descriptions size="small" column={1} bordered>
            <Descriptions.Item label={t("admin.commands.command")}>
              <Typography.Text code copyable>
                {commandLine(detail)}
              </Typography.Text>
            </Descriptions.Item>
            <Descriptions.Item label={t("admin.commands.status")}>
              <Space>
                <StatusTag status={detail.status} />
                {detail.exit_code !== null && detail.exit_code !== undefined && (
                  <Typography.Text type="secondary">{t("admin.commands.exit_code", { code: detail.exit_code })}</Typography.Text>
                )}
              </Space>
            </Descriptions.Item>
            <Descriptions.Item label={t("admin.commands.operator")}>{detail.operator?.nickName ?? "—"}</Descriptions.Item>
            <Descriptions.Item label={t("admin.commands.created_at")}>{time(detail.created_at)}</Descriptions.Item>
            <Descriptions.Item label={t("admin.commands.started_at")}>{time(detail.started_at)}</Descriptions.Item>
            <Descriptions.Item label={t("admin.commands.finished_at")}>{time(detail.finished_at)}</Descriptions.Item>
            <Descriptions.Item label={t("admin.commands.duration")}>{duration(detail) || "—"}</Descriptions.Item>
          </Descriptions>
          <div>
            <Typography.Title level={5}>{t("admin.commands.output")}</Typography.Title>
            <Typography.Paragraph type="secondary" style={{ fontSize: 12 }}>
              {t("admin.commands.output.tip")}
            </Typography.Paragraph>
            <pre
              style={{
                maxHeight: "60vh",
                overflow: "auto",
                padding: 12,
                margin: 0,
                fontSize: 12,
                whiteSpace: "pre-wrap",
                wordBreak: "break-all",
                background: "rgba(127,127,127,0.08)",
                borderRadius: 6,
              }}
            >
              {detail.output || t("admin.commands.output.empty")}
            </pre>
          </div>
        </Space>
      )}
    </Drawer>
  );
};

export default CommandRunDrawer;
