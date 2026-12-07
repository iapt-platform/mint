import { useIntl } from "react-intl";
import CommandAdmin from "../../features/admin-commands/CommandAdmin";

const Widget = () => {
  const intl = useIntl();
  return (
    <>
      <title>{intl.formatMessage({ id: "admin.menu.commands" })}</title>
      <CommandAdmin />
    </>
  );
};

export default Widget;
