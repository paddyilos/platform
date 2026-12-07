<?php

use Phinx\Migration\AbstractMigration;

class LiberiaAddManageAlertRulesPermission extends AbstractMigration
{
    public function up()
    {
        $this->execute("INSERT INTO permissions (name, description)
            VALUES ('Manage alert rules', 'Change early warning rules and alert recipients in the Reporting module')");

        $this->execute("INSERT INTO `roles_permissions` (`role`, `permission`)
            VALUES ('admin', 'Manage alert rules')");
    }

    public function down()
    {
        $this->execute("DELETE FROM roles_permissions WHERE permission = 'Manage alert rules'");
        $this->execute("DELETE FROM permissions WHERE name = 'Manage alert rules'");
    }
}
