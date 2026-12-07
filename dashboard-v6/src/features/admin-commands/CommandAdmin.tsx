// src/features/admin-commands/CommandAdmin.tsx
/**
 * 管理后台 · 运行命令：从白名单里启动 artisan 命令（每日 / 每周任务），看排队、运行状态与输出。
 * 数据来自 /v3/admin/commands 与 /v3/admin/command-runs（仅 root / administrator）。
 * 启动只是排队，由服务器上的 worker（mq:admin.command）依次执行；页面每 5 分钟刷新一次状态。
 */
import { useState } from "react";
import { Button, Card, Space, Typography } from "antd";
import { PlayCircleOutlined } from "@ant-design/icons";
import { useAdminCommands } from "../../hooks/useAdminCommands";
import { useT } from "../admin-stats/helpers";
import CommandRunDrawer from "./CommandRunDrawer";
import CommandRunTable from "./CommandRunTable";
import CommandStartModal from "./CommandStartModal";

const CommandAdmin = () => {
  const t = useT();
  const commands = useAdminCommands();
  const [version, setVersion] = useState(0);
  const [starting, setStarting] = useState(false);
  const [openRun, setOpenRun] = useState<string | null>(null);

  return (
    <Space orientation="vertical" size="middle" style={{ width: "100%" }}>
      <Space style={{ width: "100%", justifyContent: "space-between" }} wrap>
        <Typography.Title level={4} style={{ margin: 0 }}>
          {t("admin.menu.commands")}
        </Typography.Title>
        <Button
          type="primary"
          icon={<PlayCircleOutlined />}
          loading={commands.loading}
          disabled={!commands.data?.length}
          onClick={() => setStarting(true)}
        >
          {t("admin.commands.start.title")}
        </Button>
      </Space>

      <Card size="small">
        <CommandRunTable version={version} onOpen={setOpenRun} />
      </Card>

      <CommandStartModal
        open={starting}
        commands={commands.data ?? []}
        onClose={() => setStarting(false)}
        onStarted={(run) => {
          setVersion((v) => v + 1);
          if (run?.id) setOpenRun(run.id);
        }}
      />
      <CommandRunDrawer run={openRun} onClose={() => setOpenRun(null)} />
    </Space>
  );
};

export default CommandAdmin;
